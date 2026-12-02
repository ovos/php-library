<?php
declare(strict_types=1);

namespace Ovos\Cache\Store;

use Ovos\ArrayObject;
use Ovos\Cache\Stale;
use Ovos\Cache\Store\KeyValue\TagIndex;
use Override;
use Redis as RedisClient;
use RedisClusterException;
use RedisException;

use function array_chunk;
use function array_map;
use function array_search;
use function array_slice;
use function count;
use function hrtime;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function mb_strtolower;
use function min;
use function preg_replace;
use function sprintf;
use function trim;
use function usleep;

/**
 * Redisearch
 * 
 * The invalidation reads its matches through a cursor (FT.AGGREGATE), whose
 * results MAXAGGREGATERESULTS bounds: keep it unlimited, its default
 * https://redis.io/docs/latest/develop/interact/search-and-query/basic-constructs/configuration-parameters/#maxaggregateresults
 *
 * An invalidation searches an index whose background scan is over (see
 * indexReady()): within the scan a search misses the items the scan has
 * not reached yet, and FT.AGGREGATE can answer no rows for items written
 * after the FT.CREATE - the invalidation would leave them
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Redisearch extends TagIndex
{
	// Libraries
	/**
	 * An array of function libraries used by this class
	 */
	public const array LIBRARIES = [
		'cache' => 'Cache.lua',
	];
	
	/**
	 * Matches an invalidation reads per page of its cursor; each page is
	 * removed before the next is read (store option "invalidate_page")
	 */
	public const int INVALIDATE_PAGE = 2500;
	
	/**
	 * Items a removal call of an invalidation takes (cache_remove_items)
	 */
	public const int REMOVE_BATCH = 1000;
	
	/**
	 * The longest an invalidation waits for the background scan of its index,
	 * in ms (store option "index_scan_wait_ms"; 0: no wait)
	 */
	public const int INDEX_SCAN_WAIT_MS = 5000;
	
	/**
	 * The lock of the index (MemoLock): held by the process that creates it
	 * or waits for its scan
	 */
	public const string TYPE_INDEX_LOCK = 'index-lock';
	
	protected int $invalidatePage = self::INVALIDATE_PAGE;
	
	protected int $indexScanWaitMs = self::INDEX_SCAN_WAIT_MS;
	
	#[Override]
	public function setStoreOptions(
		ArrayObject $options,
	): static
	{
		parent::setStoreOptions($options);
		
		if(($page = $options->offsetGet('invalidate_page')) !== null)
		{
			$this->invalidatePage = max(1, (int)$page);
		}
		if(($wait = $options->offsetGet('index_scan_wait_ms')) !== null)
		{
			$this->indexScanWaitMs = max(0, (int)$wait);
		}
		
		return $this;
	}
	
	/**
	 * The write set() sends (see KeyValue\Redis::writeCall()): one step (Lua
	 * cache_guarded_hset) - refused when the key was invalidated, one of its
	 * tags stamped or the store cleared since the miss (a miss without its
	 * time: when any of them was stamped within the window); a write-through
	 * marks the key with a fresh epoch; a key that held no data (a tombstone)
	 * gets no expiry but the item's
	 */
	#[Override]
	protected function writeCall(
		string $id,
		string $key,
		mixed $value,
		int $ttl,
		array $tags,
		?array $miss,
	): array
	{
		// a soft value's item carries its stale time, so a tag invalidation
		// marks it instead of removing it (see KeyValue\Redis::KEY_SOFT)
		$soft = $value instanceof Stale && $value->isSoft()
			? [static::KEY_SOFT, $value->staleFor * 1000]
			: [];
		$value = $this->serializer
			->serialize($value);
		$value = $this->compressor
			->compress($value);
		
		$stampKeys = [$this->stampKey()];
		foreach($tags as $tag)
		{
			$stampKeys[] = $this->stampKey((string)$tag);
		}
		
		return ['cache_guarded_hset', [
			$id,
			...$stampKeys,
		], [
			$miss['epoch'] ?? static::UNGUARDED,
			$miss === null ? '' : ($miss['stamp'] ?? ''),
			$ttl,
			$miss === null ? $this->writeThroughEpoch() : '',
			$this->invalidationWindowMs,
			static::KEY_DATA,
			$value,
			static::KEY_TAGS,
			implode(', ', $tags),
			...$soft,
		]];
	}
	
	public function delete(
		string $key,
	): bool
	{
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		try
		{
			$id = $this->prefixer
				->prefix($key, $this->getType());
			
			// its tombstone (see KeyValue\Redis::rememberMiss())
			return $this->tombstone($id) > 0;
		}
		// RedisClusterException does not extend RedisException, catch both
		// (this method is inherited by the RedisCluster store)
		catch(RedisException|RedisClusterException $exception)
		{
			$this->log($exception);
		}
		
		return false;
	}
	
	/**
	 * Invalidates the items carrying the tags; $hard: a soft value is a miss at
	 * once too (see Redis::invalidateTags())
	 */
	public function invalidateTags(
		array $tags,
		string $matching = self::MATCHING_ANY,
		bool $hard = false,
	): bool
	{
		// a standalone client: the index, its cursor and the removals are one
		// server's - another one cannot invalidate, and the log says so
		if(($client = $this->getClient()) instanceof RedisClient === false)
		{
			if($client !== null)
			{
				$this->log(new RedisException(sprintf('Redisearch invalidation needs a standalone client, %s given',
					$client::class,
				)));
			}
			
			return false;
		}
		
		// no tags: nothing to invalidate
		if(count($tags) === 0)
		{
			return true;
		}
		
		$type = $this->getType();
		
		try
		{
			$client->clearLastError();
			
			/**
			 * Matching modes
			 * * any: @tags:{New York|Los Angeles|Barcelona}
			 * * all: @tags:{New York} @tags:{Los Angeles} @tags:{Barcelona}
			 */
			$queryTags = array_map($this->queryTag(...), $tags);
			$query = $matching === static::MATCHING_ALL
				? '@tags:{' . implode('} @tags:{', $queryTags) . '}' // matches all of the tags
				: '@tags:{' . implode('|', $queryTags) . '}' // matches any of the tags
			;
			
			// the stamps first: they refuse a value computed for the items
			// before this invalidation - also while it waits for the index;
			// the items found go, a soft one is marked
			$this->stamp($tags);
			
			// the index with its scan over: a search within the scan misses
			// items. Not ready within the bound: what is found goes, and the
			// invalidation answers false - it may have left items
			if(($ready = $this->indexReady($type)) === false)
			{
				$this->log(sprintf('Redisearch: the index "%s" is not ready after %d ms (there is none, or its background scan runs), the invalidation may have left items',
					$type,
					$this->indexScanWaitMs,
				));
			}
			
			return $this->removeMatches($client, $type, $query, $hard)
				&& $ready;
		}
		catch(RedisException $exception)
		{
			$this->log($exception);
		}
		
		return false;
	}
	
	/**
	 * Removes the items $query matches in the index $type, a page at a time:
	 * the matches are read through a cursor (FT.AGGREGATE ... WITHCURSOR,
	 * invalidatePage per page) and each page goes in calls of
	 * cache_remove_items (REMOVE_BATCH items each) before the next is read
	 * - so no single command holds the server for every match, and other
	 * clients run between the pages. An item the removal marked softly is
	 * delivered once more (the mark re-indexes it) and left as it is.
	 * Whether every page was read and removed
	 */
	protected function removeMatches(
		RedisClient $client,
		string $type,
		string $query,
		bool $hard,
	): bool
	{
		$epoch = $this->newEpoch();
		$cursor = 0;
		$complete = false;
		// the first error a step met: every call clears the client's last one
		$error = null;
		$client->clearLastError();
		
		try
		{
			$reply = $client->rawCommand('FT.AGGREGATE', $type, $query,
				'LOAD', 1, '@__key',
				'WITHCURSOR', 'COUNT', $this->invalidatePage,
			);
			// a page: [[count, row, ...], cursor] - an error reply ends the walk
			while(is_array($reply) && is_array($reply[0] ?? null))
			{
				$cursor = (int)($reply[1] ?? 0);
				$keys = [];
				foreach(array_slice($reply[0], 1) as $row)
				{
					// a row: the field LOAD asked for and its value
					if(is_array($row) && ($row[0] ?? null) === '__key' && is_string($row[1] ?? null))
					{
						$keys[] = $row[1];
					}
				}
				foreach(array_chunk($keys, static::REMOVE_BATCH) as $batch)
				{
					// each reply read at once: the next call clears the client's
					// error, and a failed batch would go unseen
					if($this->functions
						->call('cache_remove_items', $batch, [
							$epoch,
							$this->invalidationWindowMs,
							$hard ? '1' : '0',
						], long: true) === false)
					{
						$error ??= $client->getLastError() ?? 'cache_remove_items: no reply';
					}
				}
				
				if($cursor === 0)
				{
					$complete = true;
					
					break;
				}
				
				$reply = $client->rawCommand('FT.CURSOR', 'READ', $type, $cursor);
			}
		}
		finally
		{
			// a walk left before its end frees its cursor now, not at the
			// server's idle timeout
			if($complete === false && $cursor !== 0)
			{
				$error ??= $client->getLastError();
				try
				{
					$client->rawCommand('FT.CURSOR', 'DEL', $type, $cursor);
				}
				catch(RedisException)
				{
					// the server drops it at its idle timeout then
				}
			}
		}
		
		// an error reply: the query, a cursor the server dropped, a removal
		$error ??= $client->getLastError();
		if($error !== null)
		{
			$this->log($error);
			
			return false;
		}
		
		return $complete;
	}
	
	public function clear(): bool
	{
		// the wipe stamps "cleared" in the same step (see clearedStamp())
		$keysUnlinked = parent::clear();
		if($keysUnlinked === false)
		{
			return false;
		}
		
		return $this->indexRebuild();
	}
	
	/**
	 * A tag as the query syntax takes it (@tags:{...}): RediSearch reads
	 * punctuation and whitespace there as syntax - "user:42" or "a-b" made
	 * the whole FT.SEARCH a syntax error and the invalidation reached nothing
	 * - so every character but a letter, a digit or "_" is escaped
	 */
	protected function queryTag(
		string $tag,
	): string
	{
		return preg_replace('/[^\p{L}\p{N}_]/u', '\\\\$0', $tag) ?? $tag;
	}
	
	/**
	 * A tag's stamp as the index matches it: the TAG field is case-insensitive
	 * and trims its values, so invalidating "Foo" reaches "foo " - and must
	 * refuse a write tagged that way too
	 */
	#[Override]
	public function stampKey(
		?string $tag = null,
	): string
	{
		return parent::stampKey($tag === null
			? null
			: mb_strtolower(trim($tag)),
		);
	}
	
	/**
	 * Drops the index with its items and creates it again. An invalidation
	 * of another process that falls between the two creates the index itself
	 * (see indexReady()), and the create here fails on it: the index is there
	 * all the same, and that is what is answered
	 */
	public function indexRebuild(): bool
	{
		$type = $this->getType();
		
		try
		{
			// check if the index exists
			if($this->indexExists($type))
			{
				// drop the index
				$this->indexDrop($type);
			}
			
			// create index again
			return $this->indexCreate($type)
				|| $this->indexScanOver($type) !== null;
		}
		catch(RedisException $exception)
		{
			$this->log($exception);
		}
		
		return false;
	}
	
	public function indexExists(
		string $type,
	): bool
	{
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		try
		{
			// check if the index exists
			$indices = $client->rawCommand('FT._LIST');
			return in_array($type, $indices, true);
		}
		catch(RedisException $exception)
		{
			$this->log($exception);
		}
		
		return false;
	}
	
	public function indexDrop(
		string $type,
	): bool
	{
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		try
		{
			// throws exception if index does not exist
			return $client->rawCommand('FT.DROPINDEX',
				$type,
				'DD',
			) === static::STATUS_OK;
		}
		catch(RedisException $exception)
		{
			$this->log($exception);
		}
		
		return false;
	}
	
	/**
	 * Creates the index. RediSearch scans the keyspace for it on a thread of
	 * its own: the index exists at once, and finds everything once that scan
	 * is over (see indexReady())
	 */
	public function indexCreate(
		string $type,
	): bool
	{
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		try
		{
			// create index again
			return $client->rawCommand('FT.CREATE', ...[
				$type,
				'ON',
				'HASH',
				'PREFIX',
				1,
				$type,
				'SCHEMA',
				static::KEY_TAGS,
				'TAG',
			]) === static::STATUS_OK;
		}
		catch(RedisException $exception)
		{
			$this->log($exception);
		}
		
		return false;
	}
	
	/**
	 * The index $type for a search that must find every item: it exists and
	 * its background scan is over. Until that scan ends a search misses the
	 * items the scan has not reached (those written before the FT.CREATE:
	 * of 2000, about 20 right after it on Redis 8.12), and FT.AGGREGATE can
	 * answer no rows for items written after it.
	 *
	 * Ready, the common case: one round trip (FT.INFO). Otherwise under the
	 * lock of the index (MemoLock): its holder creates the index when there
	 * is none and polls until the scan is over, then releases the lock -
	 * the release is published and wakes the processes waiting for it, which
	 * look once and go on; one process creates and polls, and a holder that
	 * died is replaced when its lock expires. Without a queue each process
	 * polls by itself.
	 *
	 * Whether the index is ready - false when indexScanWaitMs passed first (a
	 * request cannot wait for a scan of any length; the scan goes on by
	 * itself). A process that waits for the lock looks at the bound each time
	 * it wakes, and its waits are no longer than the bound, so it answers
	 * within about twice the bound. A store told not to wait (0) creates a
	 * missing index and answers true.
	 *
	 * The lock is one of the store's keys: a clear() of another process
	 * removes it, and a second process may then create or poll as well - the
	 * create that loses fails, and its index is waited for all the same
	 *
	 * @throws RedisException
	 */
	protected function indexReady(
		string $type,
	): bool
	{
		if(($over = $this->indexScanOver($type)) === true)
		{
			return true;
		}
		if($this->indexScanWaitMs === 0)
		{
			return $over !== null
				|| $this->indexCreateUnlimited($type)
				|| $this->indexScanOver($type) !== null;
		}
		
		$deadline = hrtime(true) + $this->indexScanWaitMs * 1000000;
		$lockId = $this->getType(static::TYPE_INDEX_LOCK);
		$memoLock = $this->getMemoLock();
		// the lock's TTL is also how long a wait for it lasts
		$lockTtlMs = max(100, min($memoLock->getQueueLockTtlMs(), $this->indexScanWaitMs));
		
		return $memoLock->lockAndQueue(
			$lockId,
			// what a waiter looks for each time it wakes: the index ready
			// (true), the bound passed (false), or neither yet (null)
			fn(): ?bool => match(true)
			{
				$this->indexScanOver($type) === true => true,
				hrtime(true) >= $deadline => false,
				default => null,
			},
			function() use ($type, $deadline, $lockId, $lockTtlMs, $memoLock): bool
			{
				try
				{
					if($this->indexScanOver($type) === null)
					{
						// lost to another process (no queue): its index is waited for
						$this->indexCreateUnlimited($type);
					}
					
					return $this->awaitIndexScan($type, $deadline, $lockId, $lockTtlMs);
				}
				finally
				{
					// tells the waiters
					$memoLock->releaseActiveLock($lockId);
				}
			},
			null,
			$lockTtlMs,
		) === true;
	}
	
	/**
	 * Creates the index for an invalidation, and lifts the bound of
	 * FT.SEARCH for a query on the index (the invalidation itself reads
	 * through FT.AGGREGATE)
	 *
	 * @throws RedisException
	 */
	protected function indexCreateUnlimited(
		string $type,
	): bool
	{
		if($this->indexCreate($type) === false)
		{
			return false;
		}
		
		$this->getClient()
			?->rawCommand('FT.CONFIG', 'SET', 'MAXSEARCHRESULTS', -1);
		
		return true;
	}
	
	/**
	 * The background scan of the index $type: null - there is no such index,
	 * false - the scan runs (FT.INFO "indexing" 1), true - it is over, or the
	 * reply does not say. One round trip for an index that exists; an error
	 * reply is read against the list of indices, as its wording for a missing
	 * index differs between versions
	 *
	 * @throws RedisException
	 */
	protected function indexScanOver(
		string $type,
	): ?bool
	{
		if(($client = $this->getClient()) === null)
		{
			return null;
		}
		
		$info = $error = null;
		try
		{
			$info = $client->rawCommand('FT.INFO', $type);
		}
		catch(RedisException $exception)
		{
			$error = $exception;
		}
		if(is_array($info) === false)
		{
			$indices = $client->rawCommand('FT._LIST');
			if(is_array($indices) === false
				|| in_array($type, $indices, true) === false)
			{
				return null;
			}
			if($error !== null)
			{
				throw $error;
			}
			// listed, and FT.INFO answered an error: nothing to wait on
			$this->log(sprintf('Redisearch: FT.INFO of the index "%s" failed: %s',
				$type,
				$client->getLastError() ?? 'no reply',
			));
			
			return true;
		}
		
		// RESP3 answers a map, RESP2 a flat list of names and values
		$indexing = $info['indexing'] ?? null;
		if($indexing === null
			&& is_int($at = array_search('indexing', $info, true)))
		{
			$indexing = $info[$at + 1] ?? null;
		}
		
		return $indexing === null
			|| (int)$indexing === 0;
	}
	
	/**
	 * Polls until the background scan of the index $type is over, or
	 * $deadline (hrtime) passed: every 1 ms at first, every 20 ms at most,
	 * renewing the lock $lockId this process holds meanwhile (taken for
	 * $lockTtlMs), so that it outlives a long scan. Whether the scan is over;
	 * an index that vanished (dropped by a clear()) is not
	 *
	 * @throws RedisException
	 */
	protected function awaitIndexScan(
		string $type,
		int|float $deadline,
		string $lockId,
		int $lockTtlMs,
	): bool
	{
		$memoLock = $this->getMemoLock();
		// a renewal gives the lock the MemoLock's own TTL, never less
		$renewNs = $lockTtlMs * 1000000 / 3;
		$renewedAt = hrtime(true);
		$sleepUs = 1000;
		
		while(true)
		{
			if(($over = $this->indexScanOver($type)) !== false)
			{
				return $over === true;
			}
			if(($now = hrtime(true)) >= $deadline)
			{
				return false;
			}
			if($now - $renewedAt >= $renewNs)
			{
				$memoLock->renewLock($lockId);
				$renewedAt = $now;
			}
			
			usleep($sleepUs);
			$sleepUs = min($sleepUs * 2, 20000);
		}
	}
}
