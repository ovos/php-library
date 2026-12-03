<?php
declare(strict_types=1);

namespace Tests\Cache\Store;

use Closure;
use LogicException;
use Ovos\Cache\Redis\Functions;
use Ovos\Cache\Stale;
use Ovos\Cache\Store\Redisearch as Store;
use Ovos\Cache\Store\KeyValue\Redis as KeyValueRedis;
use Ovos\Cache\Store\KeyValue\TagIndex;
use Ovos\Test;
use Ovos\Test\Internal;
use Ovos\Test\Cache\Store\TraitBatch;
use Ovos\Test\Cache\Store\TraitInvalidationGuard;
use Ovos\Test\Cache\Store\TraitStaleWhileRevalidate;
use Ovos\Test\Cache\Store\TraitCachePolicy;
use Ovos\Test\Cache\Store\TraitStoredStrings;
use Ovos\Test\Cache\Store\TraitRedis;
use Ovos\Test\Cache\Store\TraitTagIndexMiss;
use Ovos\Test\Cache\Store\TagIndexCounting;
use Override;
use Redis as RedisClient;
use RedisException;

use function array_fill_keys;
use function array_filter;
use function array_map;
use function bin2hex;
use function count;
use function hrtime;
use function implode;
use function is_array;
use function preg_match;
use function random_bytes;
use function str_contains;
use function substr_count;

/**
 * Redisearch
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Redisearch extends Test
{
	use TraitRedis;
	use TraitInvalidationGuard;
	use TraitStaleWhileRevalidate;
	use TraitStoredStrings;
	use TraitCachePolicy;
	use TraitTagIndexMiss;
	use TraitBatch;
	
	public const string KEY_ITEM = 'item';
	
	protected ?Store $store = null;
	
	public function __construct()
	{
		$this->store = $this->getStore(Store::class);
		
		// RediSearch only indexes database 0; skip when the cache connection
		// is configured for another database (the index cannot live there)
		if($this->store->getConnection()->getConfig()->database !== 0)
		{
			$this->setDisabled(true,
				'RediSearch requires database 0; cache connection is not on db0.');
			
			return;
		}
	}
	
	public function delete(): bool
	{
		$this->store->set(self::KEY_ITEM, 'test');
		$this->store->delete(self::KEY_ITEM);
		
		$exists = $this->store->get(self::KEY_ITEM, queue: false);
		
		return $exists === null;
	}
	
	public function storeArray(): bool
	{
		$this->store->indexRebuild();
		
		$array = [
			'stored' => true
		];
		
		$this->store->set(self::KEY_ITEM, $array);
		$array = $this->store->get(self::KEY_ITEM, queue: false);
		
		try
		{
			return $array['stored'] === true;
		}
		finally
		{
			$this->store->delete(self::KEY_ITEM);
		}
	}
	
	public function invalidateTags(): bool
	{
		$this->store->indexRebuild();
		
		$tags = ['tag1', 'tag2'];
		
		$this->store->set(self::KEY_ITEM, 'test', tags: $tags);
		$this->store->invalidateTags([$tags[0]]);
		
		$result = $this->store->get(self::KEY_ITEM, queue: false);
		
		try
		{
			return $result === null;
		}
		finally
		{
			$this->store->delete(self::KEY_ITEM);
		}
	}
	
	/**
	 * RULE: a tag with punctuation or a space is invalidated like any other -
	 * unescaped, "user:42" made the whole FT.SEARCH a syntax error, and every
	 * item it should have reached stayed
	 */
	public function aTagWithPunctuationIsInvalidated(): bool
	{
		$this->store->indexRebuild();
		
		$this->store->set('item1', 'test', tags: ['user:42', 'a-b c']);
		$this->store->set('item2', 'test', tags: ['a-b c', 'x.y@z']);
		
		$this->store->invalidateTags(['user:42']);
		$this->store->invalidateTags(['a-b c', 'x.y@z'], Store::MATCHING_ALL);
		
		$item1 = $this->store->get('item1', queue: false);
		$item2 = $this->store->get('item2', queue: false);
		
		try
		{
			return $item1 === null
				&& $item2 === null;
		}
		finally
		{
			$this->store->delete('item1');
			$this->store->delete('item2');
		}
	}
	
	public function invalidateTagsMatchingAll(): bool
	{
		$this->store->indexRebuild();
		
		$this->store->set('item1', 'test', tags: ['tag1', 'tag2']);
		$this->store->set('item2', 'test', tags: ['tag1']);
		
		$this->store->invalidateTags(['tag1', 'tag2'], Store::MATCHING_ALL);
		
		$item1 = $this->store->get('item1', queue: false);
		$item2 = $this->store->get('item2', queue: false);
		
		try
		{
			// only the item having all the tags is invalidated
			return $item1 === null
				&& $item2 === 'test';
		}
		finally
		{
			$this->store->delete('item1');
			$this->store->delete('item2');
		}
	}
	
	/**
	 * RULE: a large invalidation removes its matches in bounded calls - read
	 * a page at a time through a cursor, each page removed by calls of its
	 * own, so no single command holds the server for every match; and it
	 * answers that it did
	 */
	public function aLargeInvalidationRemovesItsMatchesInBoundedCalls(): bool
	{
		$store = $this->getStore(Store::class, ['invalidate_page' => 100]);
		$tag = 'boundedtag';
		for($i = 0; $i < 350; $i++)
		{
			$store->set('bounded-' . $i, 'test', 60, [$tag]);
		}
		
		$fcalls = $this->commandCalls('fcall');
		$reads = $this->commandCalls('FT.CURSOR|READ');
		$invalidated = $store->invalidateTags([$tag]);
		$fcalls = $this->commandCalls('fcall') - $fcalls;
		$reads = $this->commandCalls('FT.CURSOR|READ') - $reads;
		$left = $store->getClient()
			->rawCommand('FT.SEARCH', $store->getType(), '@tags:{' . $tag . '}', 'NOCONTENT', 'LIMIT', 0, 0);
		
		return $invalidated === true
			&& $store->get('bounded-0', queue: false) === null
			&& $store->get('bounded-175', queue: false) === null
			&& $store->get('bounded-349', queue: false) === null
			&& is_array($left) && (int)$left[0] === 0
			// the stamp, then a removal per page of 100
			&& $fcalls >= 1 + 4
			&& $reads >= 3;
	}
	
	/**
	 * RULE: an invalidation finds the items written before its index
	 * existed. RediSearch fills a new index by a background scan of the
	 * keyspace, and a search within that scan misses what the scan has not
	 * reached (of 2000 items about 20 were found right after the create):
	 * the invalidation waits for the scan (see Store::indexReady()). The
	 * index is dropped without its items, as on a cache filled before its
	 * first invalidation; keys of no index give the scan more to walk
	 */
	public function anInvalidationFindsTheItemsWrittenBeforeItsIndex(): bool
	{
		$store = $this->getStore(Store::class, ['index_scan_wait_ms' => 30000]);
		$tag = 'beforeindextag';
		$strays = $this->itemsWithoutIndex($store, 'before-index-', $tag);
		
		try
		{
			$invalidated = $store->invalidateTags([$tag]);
		}
		finally
		{
			$store->getClient()->unlink($strays);
		}
		
		return $invalidated === true
			&& $this->itemsTagged($store, $tag) === 0
			&& $store->get('before-index-0', queue: false) === null
			&& $store->get('before-index-999', queue: false) === null;
	}
	
	/**
	 * RULE: an invalidation whose index is not ready within its bound
	 * (index_scan_wait_ms) answers false - a request cannot wait for a scan
	 * of any length - and has removed what it found. The store here sees a
	 * scan that never ends
	 */
	public function anInvalidationWithinTheScanAnswersFalse(): bool
	{
		$scanning = new class(...$this->storeArguments(['index_scan_wait_ms' => 50])) extends Store
		{
			#[Override]
			protected function indexScanOver(
				string $type,
			): ?bool
			{
				return false;
			}
		};
		$tag = 'shortboundtag';
		$this->store->set('short-bound', 'test', 60, [$tag]);
		
		$start = hrtime(true);
		$invalidated = $scanning->invalidateTags([$tag]);
		$waitedMs = (hrtime(true) - $start) / 1000000;
		
		return $invalidated === false
			&& $this->store->get('short-bound', queue: false) === null
			// the bound, and not much more
			&& $waitedMs >= 50
			&& $waitedMs < 2000;
	}
	
	/**
	 * RULE: a store told not to wait (index_scan_wait_ms: 0) still creates
	 * the index its invalidation needs, and answers true
	 */
	public function aStoreToldNotToWaitStillCreatesItsIndex(): bool
	{
		$store = $this->getStore(Store::class, ['index_scan_wait_ms' => 0]);
		$store->getClient()
			->rawCommand('FT.DROPINDEX', $store->getType());
		
		return $store->indexExists($store->getType()) === false
			&& $store->invalidateTags(['nowaittag']) === true
			&& $store->indexExists($store->getType()) === true;
	}
	
	/**
	 * RULE: one process makes the index ready and the others wait for it
	 * (the lock of the index, a MemoLock). Another process holds the lock
	 * here and never releases it, as one that died: the invalidation waits
	 * until the lock expired, takes it, creates the index and removes every
	 * item
	 */
	public function anInvalidationWaitsForTheLockOfTheIndex(): bool
	{
		$store = $this->getStore(Store::class, ['index_scan_wait_ms' => 30000]);
		$tag = 'indexlocktag';
		$strays = $this->itemsWithoutIndex($store, 'index-lock-', $tag);
		$queues = $store->getMemoLock()->isQueueEnabled();
		
		try
		{
			$held = $this->getStore(Store::class)
				->getMemoLock()
				->tryLock($store->getType(Store::TYPE_INDEX_LOCK), 300);
			$start = hrtime(true);
			$invalidated = $store->invalidateTags([$tag]);
			$waitedMs = (hrtime(true) - $start) / 1000000;
		}
		finally
		{
			$store->getClient()->unlink($strays);
		}
		
		return $held === true
			&& $invalidated === true
			&& $this->itemsTagged($store, $tag) === 0
			// without a queue nobody waits for a lock: each process polls
			&& ($queues === false || $waitedMs >= 250);
	}
	
	/**
	 * RULE: where the client can be answered first (a deferrer for
	 * invalidations), an invalidation whose index is not ready does not wait:
	 * it hands the rest to the deferrer, once, and answers. The rest, run
	 * later, waits for the scan and removes every item - also those written
	 * before the index existed
	 */
	public function anInvalidationWithinTheScanFinishesAfterTheResponse(): bool
	{
		$store = $this->scanningStore(['index_scan_wait_ms' => 30000]);
		$passes = [];
		$store->setInvalidationDeferrer(function(Closure $pass) use (&$passes): void
		{
			$passes[] = $pass;
		});
		$tag = 'deferredtag';
		$strays = $this->itemsWithoutIndex($store, 'deferred-', $tag);
		
		try
		{
			$start = hrtime(true);
			$invalidated = $store->invalidateTags([$tag]);
			$waitedMs = (hrtime(true) - $start) / 1000000;
			
			// an item the rest has to remove, whatever went already
			$this->store->set('deferred-late', 'test', 60, [$tag]);
			$late = $this->store->get('deferred-late', queue: false) === 'test';
			
			// the response is out: the scan is waited for now
			$store->scanning = false;
			$finished = count($passes) === 1
				&& $passes[0]() === true;
		}
		finally
		{
			$store->getClient()->unlink($strays);
		}
		
		return $invalidated === true
			// far from the bound it would wait inline
			&& $waitedMs < 5000
			&& $late
			&& $finished
			&& $this->store->get('deferred-late', queue: false) === null
			&& $this->itemsTagged($store, $tag) === 0
			&& $store->get('deferred-0', queue: false) === null
			&& $store->get('deferred-999', queue: false) === null;
	}
	
	/**
	 * RULE: an invalidation whose index is ready hands nothing to the
	 * deferrer - its items are gone when it answers
	 */
	public function anInvalidationOnAReadyIndexDefersNothing(): bool
	{
		$store = $this->getStore(Store::class, ['index_scan_wait_ms' => 30000]);
		// leaves the index ready, whatever the rules before left
		$store->invalidateTags(['readytag']);
		$passes = [];
		$store->setInvalidationDeferrer(function(Closure $pass) use (&$passes): void
		{
			$passes[] = $pass;
		});
		$store->set('ready-index', 'test', 60, ['readytag']);
		
		return $store->invalidateTags(['readytag']) === true
			&& $passes === []
			&& $store->get('ready-index', queue: false) === null;
	}
	
	/**
	 * RULE: the invalidations finished after the response wait for the scan
	 * together (index_scan_deferred_wait_ms), not each for itself - the
	 * process is held meanwhile. A scan that never ends: the first waits the
	 * bound, the second does not wait; both answer false and log, neither
	 * throws, and what the index knows is removed
	 */
	public function theInvalidationsFinishedLaterShareOneBound(): bool
	{
		$store = $this->scanningStore([
			'index_scan_wait_ms' => 30000,
			'index_scan_deferred_wait_ms' => 400,
		]);
		$passes = [];
		$store->setInvalidationDeferrer(function(Closure $pass) use (&$passes): void
		{
			$passes[] = $pass;
		});
		$this->store->set('shared-bound-1', 'test', 60, ['sharedboundtag1']);
		$this->store->set('shared-bound-2', 'test', 60, ['sharedboundtag2']);
		$store->invalidateTags(['sharedboundtag1']);
		$store->invalidateTags(['sharedboundtag2']);
		if(count($passes) !== 2)
		{
			return false;
		}
		// items the rest has to remove, whatever went already
		$this->store->set('shared-bound-1', 'test', 60, ['sharedboundtag1']);
		$this->store->set('shared-bound-2', 'test', 60, ['sharedboundtag2']);
		$late = $this->store->get('shared-bound-1', queue: false) === 'test'
			&& $this->store->get('shared-bound-2', queue: false) === 'test';
		$store->logged = [];
		
		$start = hrtime(true);
		$first = $passes[0]();
		$firstMs = (hrtime(true) - $start) / 1000000;
		$start = hrtime(true);
		$second = $passes[1]();
		$secondMs = (hrtime(true) - $start) / 1000000;
		$logged = implode(' ', array_map(static fn(array $event): string => (string)($event[0] ?? ''), $store->logged));
		
		return $late
			&& $first === false
			&& $second === false
			&& $firstMs >= 400
			&& $firstMs < 2000
			// the bound is not waited twice
			&& $secondMs < 400
			&& substr_count($logged, 'is not ready within 400 ms') === 2
			&& $this->store->get('shared-bound-1', queue: false) === null
			&& $this->store->get('shared-bound-2', queue: false) === null;
	}
	
	/**
	 * RULE: a store told to finish no invalidation later
	 * (index_scan_deferred_wait_ms: 0) waits for its index itself, deferrer
	 * or not
	 */
	public function aStoreToldNotToDeferWaitsItself(): bool
	{
		$store = $this->scanningStore([
			'index_scan_wait_ms' => 50,
			'index_scan_deferred_wait_ms' => 0,
		]);
		$passes = [];
		$store->setInvalidationDeferrer(function(Closure $pass) use (&$passes): void
		{
			$passes[] = $pass;
		});
		
		$start = hrtime(true);
		$invalidated = $store->invalidateTags(['nodeferraltag']);
		$waitedMs = (hrtime(true) - $start) / 1000000;
		
		return $invalidated === false
			&& $passes === []
			&& $waitedMs >= 50
			&& $waitedMs < 2000;
	}
	
	/**
	 * RULE: a deferrer that runs the rest at once (the request is being
	 * wound up) gets it after the invalidation removed what the index knows,
	 * and what the rest throws does not reach the caller of the invalidation
	 */
	public function aRestRunAtOnceThrowsNothing(): bool
	{
		$store = new class(...$this->storeArguments(['index_scan_deferred_wait_ms' => 50])) extends Store
		{
			public array $calls = [];
			
			public bool $throws = false;
			
			public array $logged = [];
			
			#[Override]
			protected function indexScanOver(
				string $type,
			): ?bool
			{
				$over = parent::indexScanOver($type);
				
				return $over === true
					? false
					: $over;
			}
			
			#[Override]
			protected function removeMatches(
				RedisClient $client,
				string $type,
				string $query,
				bool $hard,
			): bool
			{
				$this->calls[] = 'remove';
				if($this->throws)
				{
					throw new LogicException('the rest failed');
				}
				
				return parent::removeMatches($client, $type, $query, $hard);
			}
			
			#[Override]
			public function log(
				...$event,
			): static
			{
				$this->logged[] = $event;
				
				return $this;
			}
		};
		$results = [];
		$store->setInvalidationDeferrer(function(Closure $pass) use ($store, &$results): void
		{
			$store->calls[] = 'rest';
			// the rest of the second one throws
			$store->throws = count($results) === 1;
			$results[] = $pass();
			$store->throws = false;
		});
		// the index is there for both
		$this->store->invalidateTags(['atoncetag']);
		
		$first = $store->invalidateTags(['atoncetag']);
		$second = $store->invalidateTags(['atoncetag']);
		$thrown = array_filter($store->logged, static fn(array $event): bool => ($event[0] ?? null) instanceof LogicException);
		
		return $first === true
			&& $second === true
			&& $store->calls === ['remove', 'rest', 'remove', 'remove', 'rest', 'remove']
			&& $results === [false, false]
			&& count($thrown) === 1;
	}
	
	/**
	 * A store that sees the background scan of its index running until told
	 * otherwise ($scanning) - a real scan can be over before anything asks -
	 * and keeps what it logs ($logged)
	 */
	protected function scanningStore(
		array $storeOptions,
	): Store
	{
		return new class(...$this->storeArguments($storeOptions)) extends Store
		{
			public bool $scanning = true;
			
			public array $logged = [];
			
			#[Override]
			protected function indexScanOver(
				string $type,
			): ?bool
			{
				$over = parent::indexScanOver($type);
				
				return $this->scanning && $over === true
					? false
					: $over;
			}
			
			#[Override]
			public function log(
				...$event,
			): static
			{
				$this->logged[] = $event;
				
				return $this;
			}
		};
	}
	
	/**
	 * 1000 items tagged $tag and 5000 keys of no index, then the index
	 * dropped without its items: the state of a cache filled before its
	 * first invalidation. The keys of no index, for the caller to unlink
	 *
	 * @return list<string>
	 */
	protected function itemsWithoutIndex(
		Store $store,
		string $key,
		string $tag,
	): array
	{
		for($i = 0; $i < 1000; $i++)
		{
			$store->set($key . $i, 'test', 60, [$tag]);
		}
		$prefix = 'no-index:' . bin2hex(random_bytes(4)) . ':';
		$strays = [];
		for($i = 0; $i < 5000; $i++)
		{
			$strays[] = $prefix . $i;
		}
		$client = $store->getClient();
		try
		{
			$client->mSet(array_fill_keys($strays, 'x'));
			// the index only: no DD, the items stay
			$client->rawCommand('FT.DROPINDEX', $store->getType());
		}
		catch(RedisException $exception)
		{
			// the caller never gets them to unlink
			$client->unlink($strays);
			
			throw $exception;
		}
		
		return $strays;
	}
	
	/**
	 * The items the index knows under $tag
	 */
	protected function itemsTagged(
		Store $store,
		string $tag,
	): ?int
	{
		$found = $store->getClient()
			->rawCommand('FT.SEARCH', $store->getType(), '@tags:{' . $tag . '}', 'NOCONTENT', 'LIMIT', 0, 0);
		
		return is_array($found)
			? (int)$found[0]
			: null;
	}
	
	/**
	 * RULE: a soft invalidation marks each item once, and its walk ends - the
	 * mark re-indexes an item, so the cursor delivers it again, and that
	 * delivery leaves it as it is (marked again, it would be delivered again,
	 * and the walk would only end once the marks expired)
	 */
	public function aSoftInvalidationMarksEachItemOnce(): bool
	{
		$store = $this->getStore(Store::class, ['invalidate_page' => 100]);
		$tag = 'softwalktag';
		for($i = 0; $i < 350; $i++)
		{
			$store->get('soft-walk-' . $i, fn(): string => 'value', 60, [$tag], stale: 60, soft: true, queue: false);
		}
		
		$hsets = $this->commandCalls('hset');
		$reads = $this->commandCalls('FT.CURSOR|READ');
		$invalidated = $store->invalidateTags([$tag]);
		$hsets = $this->commandCalls('hset') - $hsets;
		$reads = $this->commandCalls('FT.CURSOR|READ') - $reads;
		$first = $this->getStore(Store::class)->peek('soft-walk-0');
		$last = $this->getStore(Store::class)->peek('soft-walk-349');
		
		return $invalidated === true
			// one mark per item
			&& $hsets >= 350 && $hsets <= 351
			// every page twice at most: once found, once re-indexed by its mark
			&& $reads <= 2 * 4 + 1
			&& $first instanceof Stale && $first->invalidated === true
			&& $last instanceof Stale && $last->invalidated === true;
	}
	
	/**
	 * RULE (probe): an invalidation of no tags answers true and sends nothing, whatever the matching
	 */
	public function anEmptyInvalidationAnswersTrueAndSendsNothing(): bool
	{
		$probe = $this->batchProbe();
		$counter = $probe->getConnection()->counter();
		$counter->resetCount();
		
		return $probe->invalidateTags([]) === true
			&& $probe->invalidateTags([], Store::MATCHING_ALL) === true
			&& $counter->sent === [];
	}
	
	/**
	 * RULE: a removal call that fails is reported though the calls after it
	 * succeed - the invalidation answers false and logs the error (each call
	 * clears the client's last error, so read once per page it was gone)
	 */
	public function aFailedRemovalCallIsReported(): bool
	{
		$store = new class(...$this->storeArguments(['invalidate_page' => 100])) extends Store
		{
			// three removal calls for a page of 30
			public const int REMOVE_BATCH = 10;
			
			public array $logged = [];
			
			/**
			 * The first removal call asks for a function the server does not
			 * have: an error reply
			 */
			public function failFirstRemoval(): void
			{
				$this->functions = new class(static::LIBRARIES, $this->connection, $this->prefixer->getPrefix()) extends Functions
				{
					protected bool $failed = false;
					
					#[Override]
					public function call(
						string $function,
						array $keys = [],
						array $args = [],
						bool $readOnly = false,
						bool $long = false,
					): mixed
					{
						if($function === 'cache_remove_items' && $this->failed === false)
						{
							$this->failed = true;
							$function = 'cache_remove_items_gone';
						}
						
						return parent::call($function, $keys, $args, $readOnly, $long);
					}
				};
			}
			
			/**
			 * Kept, not reported: the test reads what was logged
			 */
			#[Override]
			public function log(
				...$event,
			): static
			{
				$this->logged[] = $event;
				
				return $this;
			}
		};
		$tag = 'failedtag';
		for($i = 0; $i < 30; $i++)
		{
			$store->set('failed-' . $i, 'test', 60, [$tag]);
		}
		
		$store->failFirstRemoval();
		$invalidated = $store->invalidateTags([$tag]);
		$left = $store->getClient()
			->rawCommand('FT.SEARCH', $store->getType(), '@tags:{' . $tag . '}', 'NOCONTENT', 'LIMIT', 0, 0);
		$logged = implode(' ', array_map(static fn(array $event): string => (string)($event[0] ?? ''), $store->logged));
		
		return $invalidated === false
			&& str_contains($logged, 'Function not found')
			// the calls after the failed one removed theirs
			&& is_array($left) && (int)$left[0] === 10;
	}
	
	public function clear(): bool
	{
		$this->store->indexRebuild();
		
		$array = [
			'stored' => true
		];
		
		$this->store->set(self::KEY_ITEM, $array);
		$this->store->clear();
		$result = $this->store->get(self::KEY_ITEM, queue: false);
		
		return $result === null;
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
	{
		// the wipe leaves a fresh, empty index (clear() rebuilds it), so the
		// next rule's items are indexed as they are written - dropped, the
		// rule's first invalidation would create it and wait for RediSearch's
		// background scan to reach the items written before it
		$this->store->clear();
		// a fresh store for the next rule: this one remembers its misses
		// (the invalidation guard - see KeyValue::rememberMiss())
		$this->store = $this->getStore(Store::class);
	}
	
	/**
	 * Called by the runner after all test methods have been invoked
	 */
	#[Internal]
	#[Override]
	public function deconstruct(): void
	{
		$this->store->getConnection()
			->disconnect();
	}
	
	/**
	 * A fresh store whose client counts its round trips (TraitBatch)
	 */
	protected function batchProbe(): ?KeyValueRedis
	{
		return $this->roundTripStore(Store::class);
	}
	
	/**
	 * A fresh store - another process (TraitStaleWhileRevalidate)
	 */
	protected function staleStore(): KeyValueRedis
	{
		return $this->guardStore();
	}
	
	/**
	 * A fresh store - another process (TraitInvalidationGuard)
	 */
	protected function guardStore(
		array $storeOptions = [],
	): KeyValueRedis
	{
		return $this->getStore(Store::class, $storeOptions);
	}
	
	/**
	 * How often the server ran $command so far (INFO commandstats - a command
	 * a Lua function runs is counted too)
	 */
	protected function commandCalls(
		string $command,
	): int
	{
		$stats = $this->store->getClient()
			->info('commandstats');
		
		return preg_match('/calls=(\d+)/', (string)($stats['cmdstat_' . $command] ?? ''), $match) === 1
			? (int)$match[1]
			: 0;
	}
	
	/**
	 * A fresh store that counts its round trips (TraitTagIndexMiss)
	 */
	protected function countingStore(): TagIndex
	{
		return new class(...$this->storeArguments()) extends Store
		{
			use TagIndexCounting;
		};
	}
}
