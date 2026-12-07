<?php
declare(strict_types=1);

namespace Tests\Cache\Store;

use Closure;
use Ovos\Cache\MemoLock\Redis as RedisMemoLock;
use Ovos\Cache\Prefixer;
use Ovos\Cache\Redis\Functions;
use Ovos\Cache\Store\Redis as Store;
use Ovos\Cache\Store\KeyValue\Redis as KeyValueRedis;
use Ovos\Cache\Store\KeyValue\TagIndex;
use Ovos\Test;
use Ovos\Test\Internal;
use Ovos\Test\Cache\Store\MemoLock\Woken;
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
use RedisCluster as RedisClusterClient;
use ReflectionMethod;
use RuntimeException;

use function count;
use function array_diff;
use function array_map;
use function array_values;
use function bin2hex;
use function hrtime;
use function in_array;
use function is_array;
use function is_string;
use function microtime;
use function preg_match;
use function random_bytes;
use function random_int;
use function sprintf;
use function strval;

/**
 * Redis
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Redis extends Test
{
	use TraitRedis;
	use TraitInvalidationGuard;
	use TraitStaleWhileRevalidate;
	use TraitStoredStrings;
	use TraitCachePolicy;
	use TraitTagIndexMiss;
	use TraitBatch;
	
	public const string KEY_ITEM = 'item';
	
	/**
	 * How many fresh items inItsLastMillisecond() tries before it gives up: about one try in five finds the
	 * item in its last millisecond
	 */
	protected const int LAST_MILLISECOND_TRIES = 200;
	
	/**
	 * The invalidation window of the store whose call inItsLastMillisecond() looks at (ms)
	 */
	protected const int CALL_WINDOW_MS = 10000;
	
	protected ?Store $store = null;
	
	public function __construct()
	{
		$this->store = $this->getStore(Store::class);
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
		$array = [
			'stored' => true,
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
	
	public function getAllTags(): bool
	{
		$tags1 = ['tag1', 'tag2'];
		$tags2 = ['tag3'];
		
		$this->store->set('item1', 'test', tags: $tags1);
		$this->store->set('item2', 'test', tags: $tags2);
		$this->store->set('item3', 'test', tags: $tags1);
		
		$tags = $this->store->getAllTags();
		sort($tags);
		
		try
		{
			return $tags === ['tag1', 'tag2', 'tag3'];
		}
		finally
		{
			$this->store->delete('item1');
			$this->store->delete('item2');
			$this->store->delete('item3');
		}
	}
	
	public function getIdsMatchingAnyTags(): bool
	{
		$tags1 = ['tag1', 'tag2'];
		$tags2 = ['tag3'];
		
		$this->store->set('item1', 'test', tags: $tags1);
		$this->store->set('item2', 'test', tags: $tags2);
		$this->store->set('item3', 'test', tags: $tags1);
		
		// may return more ids (the list was not garbage collected
		$ids = $this->store->getIdsMatchingAnyTags(['tag1']);
		
		try
		{
			// all the items are present in $ids
			return count(array_diff(['item1', 'item3'], $ids)) === 0;
		}
		finally
		{
			$this->store->delete('item1');
			$this->store->delete('item2');
			$this->store->delete('item3');
		}
	}
	
	public function getIdsMatchingAllTags(): bool
	{
		$this->store->set('item1', 'test', tags: ['tag1', 'tag2']);
		$this->store->set('item2', 'test', tags: ['tag1']);
		$this->store->set('item3', 'test', tags: ['tag2', 'tag1']);
		
		// may return more ids (the list was not garbage collected)
		$ids = $this->store->getIdsMatchingAllTags(['tag1', 'tag2']);
		
		try
		{
			// items having all the tags are present in $ids, other items are not
			return count(array_diff(['item1', 'item3'], $ids)) === 0
				&& in_array('item2', $ids, true) === false;
		}
		finally
		{
			$this->store->delete('item1');
			$this->store->delete('item2');
			$this->store->delete('item3');
		}
	}
	
	public function addTags(): bool
	{
		$tags = ['tag1', 'tag2'];
		$newTags = ['tag1', 'tag2', 'tag3'];
		
		$this->store->set(self::KEY_ITEM, 'test', tags: $tags);
		$this->store->set(self::KEY_ITEM, 'test', tags: $newTags);
		
		$result = $this->store->getTags(self::KEY_ITEM);
		
		try
		{
			return $result === $newTags; // have the same key/value pairs in the same order and of the same types.
		}
		finally
		{
			$this->store->delete(self::KEY_ITEM);
		}
	}
	
	public function removeTags(): bool
	{
		$tags = ['tag1', 'tag2', 'tag3'];
		$newTags = ['tag1', 'tag2'];
		
		$this->store->set(self::KEY_ITEM, 'test', tags: $tags);
		$this->store->set(self::KEY_ITEM, 'test', tags: $newTags);
		
		$result = $this->store->getTags(self::KEY_ITEM);
		
		try
		{
			return $result === $newTags; // have the same key/value pairs in the same order and of the same types.
		}
		finally
		{
			$this->store->delete(self::KEY_ITEM);
		}
	}
	
	public function invalidateTags(): bool
	{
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
	 * Applications run the store with a prefix but NO group
	 * (Service\Cache\Persistent constructs it that way) - the trait's
	 * GROUP_TESTS store never exercises that path. set() keys tags via the
	 * Prefixer (which falls back to the prefix), so the read/invalidate
	 * paths must build the same base or invalidation silently no-ops.
	 */
	public function invalidateTagsWithoutGroup(): bool
	{
		$store = $this->getStore(Store::class);
		$store->setGroup(null);
		
		$store->set('nogroup-item', 'test', tags: ['nogroup-tag']);
		
		$ids = $store->getIdsMatchingAnyTags(['nogroup-tag']);
		$store->invalidateTags(['nogroup-tag']);
		
		$result = $store->get('nogroup-item', queue: false);
		
		try
		{
			return in_array('nogroup-item', $ids, true) === true
				&& $result === null;
		}
		finally
		{
			// the group-less keys live outside the trait store's namespace -
			// remove them directly instead of clear() (which would wipe the
			// application's whole prefix)
			$store->delete('nogroup-item');
			$store->getClient()->unlink(
				$store->prefix('nogroup-tag', $store->getType(Store::TYPE_TAGS)));
		}
	}
	
	public function invalidateTagsMatchingAll(): bool
	{
		$this->store->setCleanTags(false);
		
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
	
	public function cleanTags(): bool
	{
		$this->store->setCleanTags(true);
		
		$tags = ['tag1', 'tag2'];
		$this->store->set(self::KEY_ITEM, 'test', tags: $tags);
		$this->store->invalidateTags([$tags[0]]);
		
		// check if the ID still exists within the tag field
		$tagId = $this->store
			->prefix($tags[1], $this->store->getType($this->store::TYPE_TAGS));
		$exists = $this->store->getClient()
			->hGet($tagId, self::KEY_ITEM);
		
		try
		{
			return $exists === false;
		}
		finally
		{
			$this->store->delete(self::KEY_ITEM);
		}
	}
	
	/**
	 * With clean_tags on, an item a soft invalidation marked stays in its
	 * tags' index - a hard invalidation after it still reaches it
	 */
	public function cleanTagsKeepASoftValueForAHardInvalidation(): bool
	{
		$this->store->setCleanTags(true);
		$this->capture($this->store, $deferred);
		$key = 'soft-clean-tags';
		$tagId = $this->store
			->prefix('soft-tag', $this->store->getType($this->store::TYPE_TAGS));
		
		try
		{
			$this->store->get($key, fn() => 'old', 60, ['soft-tag'], stale: 60, soft: true);
			$this->store->invalidateTags(['soft-tag']);
			$kept = $this->store->getClient()
				->hExists($tagId, $key);
			$this->store->invalidateTags(['soft-tag'], hard: true);
			$read = $this->store->get($key, fn() => 'new', 60, ['soft-tag'], stale: 60, soft: true);
			
			return $kept === true
				&& $read === 'new'
				&& $deferred === [];
		}
		finally
		{
			$this->store->setCleanTags(false);
			$this->store->setDeferrer(null);
			$this->store->delete($key);
		}
	}
	
	public function cleanTagsMatchingAll(): bool
	{
		$this->store->setCleanTags(true);
		
		$tags = ['tag1', 'tag2', 'tag3'];
		$this->store->set(self::KEY_ITEM, 'test', tags: $tags);
		$this->store->invalidateTags(['tag1', 'tag2'], Store::MATCHING_ALL);
		
		// check if the ID was removed from the tag field,
		// also within the tag which was not a part of the invalidation
		$tagId = $this->store
			->prefix($tags[2], $this->store->getType($this->store::TYPE_TAGS));
		$exists = $this->store->getClient()
			->hGet($tagId, self::KEY_ITEM);
		
		try
		{
			return $exists === false;
		}
		finally
		{
			$this->store->delete(self::KEY_ITEM);
		}
	}
	
	public function collectGarbage(): bool
	{
		$tags = ['tag1'];
		
		$this->store->set(self::KEY_ITEM, 'test', tags: $tags);
		
		// unlink the ID, leaving only the tag field with the key of the item in it
		$id = $this->store
			->prefix(self::KEY_ITEM, $this->store->getType());
		$this->store->getClient()
			->unlink($id);
		
		$this->store->collectGarbage();
		
		// check if the ID still exists within the tag field
		$tagId = $this->store
			->prefix($tags[0], $this->store->getType($this->store::TYPE_TAGS));
		$exists = $this->store
			->getClient()
				->hGet($tagId, self::KEY_ITEM);
		
		try
		{
			return $exists === false;
		}
		finally
		{
			$this->store->delete(self::KEY_ITEM);
		}
	}
	
	public function clear(): bool
	{
		$array = [
			'stored' => true,
		];
		
		$this->store->set(self::KEY_ITEM, $array);
		$this->store->clear();
		$result = $this->store->get(self::KEY_ITEM, queue: false);
		
		return $result === null;
	}
	
	public function number(): bool
	{
		$this->store->set(self::KEY_ITEM, 1);
		
		try
		{
			return $this->store->get(self::KEY_ITEM, queue: false) === '1';
		}
		finally
		{
			$this->store->delete(self::KEY_ITEM);
		}
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
	{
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
	 * RULE: a batch that sees a lock go without getting its key (another process took the lock
	 * first) waits on, however often: the key is computed once its lock is gone, not beside a
	 * holder
	 */
	public function aBatchThatLosesALockToAnotherWaitsOn(): bool
	{
		$store = $this->staleStore();
		$holder = $this->staleStore();
		[$key] = $keys = $this->batchKeys('woken', 1);
		$id = $this->staleId($holder, $key);
		$woken = (fn(): Woken => $this->memoLock = new Woken(
			$this->connection,
			$this->queueConnection,
			$this->prefixer->getPrefix(),
			$this->config,
			$this,
		))->call($store);
		// held by another process for 300ms, never released
		$held = $holder->getMemoLock()->tryLock($id, 300);
		$started = microtime(true);
		$computedAfter = null;
		
		$resolver = function(KeyValueRedis $store, array $keys) use ($started, &$computedAfter): array
		{
			$computedAfter = microtime(true) - $started;
			
			return [$keys[0] => 'computed'];
		};
		$values = $store->getMany($keys, $resolver, 60);
		$holder->getMemoLock()->releaseActiveLock($id);
		$this->batchDelete($keys);
		
		return $held === true
			&& $values === ['computed']
			&& $woken->wakes === Woken::WAKES
			&& $computedAfter >= 0.25;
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
	 * RULE: a deleted item leaves the indexes of its tags - the field a tag
	 * hash holds is the item's key, as set() writes it (delete() dropped the
	 * prefixed id, which matched no field and left the reference to the
	 * garbage collector)
	 */
	public function aDeleteLeavesItsTags(): bool
	{
		$tag = 'guard-tag-index';
		$this->store->set(self::KEY_ITEM, 'tagged', 60, [$tag]);
		$before = $this->store->getIdsMatchingAnyTags([$tag]);
		$this->store->delete(self::KEY_ITEM);
		$after = $this->store->getIdsMatchingAnyTags([$tag]);
		
		return in_array(self::KEY_ITEM, $before, true)
			&& in_array(self::KEY_ITEM, $after, true) === false;
	}
	
	/**
	 * RULE: a caller of the tag functions from before the guard (no token, no
	 * window) still removes what it reaches - an UNLINK, no tombstone
	 */
	public function anOlderCallerOfTheTagFunctionsUnlinks(): bool
	{
		$tag = 'guard-tag-legacy';
		$this->store->set(self::KEY_ITEM, 'tagged', 60, [$tag]);
		$id = $this->store->prefix(self::KEY_ITEM, $this->store->getType());
		$keyBase = (new ReflectionMethod($this->store, 'getKeyBase'))->invoke($this->store);
		
		$this->store->getFunctions()->call('cache_unlink_by_tag', [], [
			$keyBase,
			$tag,
			Store::TYPE_ITEMS . Prefixer::SEPARATOR_PREFIX,
			Store::TYPE_TAGS . Prefixer::SEPARATOR_PREFIX,
			'0',
		]);
		
		return (int)$this->store->getClient()->exists($id) === 0;
	}
	
	/**
	 * RULE: a store whose connection has no client runs the resolver without
	 * the lock - get() and lockAndQueue() alike - instead of taking a lock its
	 * write could never release
	 */
	public function withoutAClientTheResolverRunsWithoutTheLock(): bool
	{
		$store = new class(...$this->storeArguments()) extends Store
		{
			#[Override]
			public function getClient(): RedisClient|RedisClusterClient|null
			{
				return null;
			}
		};
		$key = 'no-client-' . bin2hex(random_bytes(4));
		$lockKey = $store->getMemoLock()
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, $store->itemId($key));
		$client = $this->store->getClient();
		
		try
		{
			$value = $store->get($key, fn(): string => 'computed', 60);
			$lockedByGet = (int)$client->exists($lockKey);
			$section = $store->lockAndQueue($key, fn(): string => 'section');
			$lockedBySection = (int)$client->exists($lockKey);
			
			return $value === 'computed'
				&& $section === 'section'
				&& $lockedByGet === 0
				&& $lockedBySection === 0;
		}
		finally
		{
			$client->del($lockKey);
		}
	}
	
	/**
	 * RULE: an invalidation matching all of its tags walks no tag to unlink
	 * what it collected - each id is looked up in the tag, so the unlink
	 * costs the ids, never the size of a tag they share with thousands of
	 * other items (its HSCANs are the collection's alone)
	 */
	public function aMatchingAllInvalidationDoesNotWalkTheTag(): bool
	{
		$this->store->setCleanTags(false);
		$tags = ['walk-wide', 'walk-b', 'walk-c'];
		$this->store->set('walk-all', 'test', 60, $tags);
		for($i = 0; $i < 2000; $i++)
		{
			$this->store->set('walk-wide-' . $i, 'test', 60, [$tags[0]]);
		}
		
		$before = $this->commandCalls('hscan');
		$ids = $this->store->getIdsMatchingAllTags($tags);
		$collection = $this->commandCalls('hscan') - $before;
		$before = $this->commandCalls('hscan');
		$this->store->invalidateTags($tags, Store::MATCHING_ALL);
		$invalidation = $this->commandCalls('hscan') - $before;
		
		return array_values($ids) === ['walk-all']
			&& $this->store->get('walk-all', queue: false) === null
			&& $this->store->get('walk-wide-0', queue: false) === 'test'
			&& $this->store->get('walk-wide-1999', queue: false) === 'test'
			&& $collection >= count($tags)
			&& $invalidation === $collection;
	}
	
	/**
	 * RULE: a write re-links a tag whose index field is gone - the index is
	 * the proof, not the item's own tag list: a field evicted, deleted by
	 * hand or left by an older release kept the item out of every
	 * invalidation of that tag until its tags changed
	 */
	public function aWriteRelinksATagWhoseIndexFieldIsGone(): bool
	{
		$tag = 'relink-tag';
		$tagId = $this->store
			->prefix($tag, $this->store->getType(Store::TYPE_TAGS));
		$this->store->set(self::KEY_ITEM, 'first', 60, [$tag]);
		$this->store->getClient()
			->hDel($tagId, self::KEY_ITEM);
		
		$this->store->set(self::KEY_ITEM, 'second', 60, [$tag]);
		$relinked = (bool)$this->store->getClient()
			->hExists($tagId, self::KEY_ITEM);
		$this->store->invalidateTags([$tag]);
		
		return $relinked
			&& $this->store->get(self::KEY_ITEM, queue: false) === null;
	}
	
	/**
	 * RULE (probe): a null value is a delete, also after a failed read - set() deletes the key and answers
	 * what the delete answered (true: an item was there), and setMany() does the same for each of its keys
	 */
	public function aNullWriteAfterAFailedReadIsADelete(): bool
	{
		$probe = $this->batchProbe();
		$counter = $probe->getConnection()->counter();
		$other = $this->guardStore();
		$key = $this->guardKey('null-unread');
		[$a, $b] = $keys = [$this->guardKey('null-unread-a'), $this->guardKey('null-unread-b')];
		$other->set($key, 'old', 60);
		$other->set($a, 'old a', 60);
		
		// a read that fails, then a null value
		$counter->failingReads = 1;
		$missed = $probe->get($key, queue: false);
		$deleted = $probe->set($key, null);
		
		// the same for a batch: $a held an item, $b did not
		$counter->failingReads = 1;
		$probe->getMany($keys, queue: false);
		$stored = $probe->setMany([$a => null, $b => null]);
		
		$reader = $this->guardStore();
		
		return $missed === null
			&& $deleted === true
			&& $reader->get($key, queue: false) === null
			&& $stored === [$a => true, $b => false]
			&& $reader->get($a, queue: false) === null;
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
	 * RULE: a write-through without a TTL onto an item in its last millisecond (PTTL 0) keeps the key, and
	 * the new epoch it brings, a full window, so every guarded write within the window sees the epoch; the
	 * value keeps what the item had left, and the next read misses.
	 * Falsify: test rem_ms > 0 in the last branch of cache_write_expiry() (Cache.lua).
	 */
	public function aWriteThroughOntoAnItemInItsLastMillisecondKeepsItsEpochAWindow(): bool
	{
		return $this->inItsLastMillisecond(
			'cache_set',
			static function(Store $owner, string $key): void
			{
				$owner->set($key, 'old');
			},
			static fn(Store $writer, string $key): bool => $writer->set($key, 'new'),
			function(array $looks, Store $writer, string $key): bool
			{
				[, $written, $keptMs, $dataMs, $epoch] = $looks;
				$expired = $this->awaitServer(fn(): bool => $this->dataExpired($writer, [$key]), 1000);
				$kept = $writer->getClient()
					->hGet($writer->itemId($key), KeyValueRedis::KEY_EPOCH);
				
				// the HPTTL in the MULTI: the value keeps 1 ms, neither none nor 0 (gone at once)
				return $written === 1
					&& $keptMs > self::CALL_WINDOW_MS - 1000
					&& $keptMs <= self::CALL_WINDOW_MS
					&& is_array($dataMs)
					&& (int)$dataMs[0] >= 0
					&& (int)$dataMs[0] <= 1
					&& $expired
					&& is_string($epoch)
					&& $kept === $epoch
					&& $this->guardStore()->get($key, queue: false) === null;
			},
		);
	}
	
	/**
	 * RULE: a write-through without a TTL onto an item without an expiry (PTTL -1) leaves it without one: the
	 * key, the new epoch and the value alike.
	 * Falsify: drop rem_ms >= 0 from the last branch of cache_write_expiry() (Cache.lua).
	 */
	public function aWriteThroughOntoAnItemWithoutAnExpiryKeepsItWithoutOne(): bool
	{
		$owner = $this->guardStore();
		$writer = $this->guardStore(['invalidation_window_ms' => self::CALL_WINDOW_MS]);
		$client = $writer->getClient();
		$key = $this->guardKey('untimed-write-through');
		$id = $writer->itemId($key);
		$owner->set($key, 'old');
		$before = $client->hGet($id, KeyValueRedis::KEY_EPOCH);
		
		$writer->set($key, 'new');
		$keyMs = (int)$client->pTtl($id);
		$dataMs = $client->rawCommand('HPTTL', $id, 'FIELDS', 1, KeyValueRedis::KEY_DATA);
		$epoch = $client->hGet($id, KeyValueRedis::KEY_EPOCH);
		
		return $keyMs === -1
			&& is_array($dataMs)
			&& (int)$dataMs[0] === -1
			&& is_string($epoch)
			&& $epoch !== $before
			&& $this->guardStore()->get($key, queue: false) === 'new';
	}
	
	/**
	 * RULE: a tag invalidation that reaches a soft value in its last millisecond (PTTL 0) lets the value go
	 * with that millisecond instead of serving it aged for its stale time: the key, and the invalidation's
	 * epoch, stay the window, and the next read computes.
	 * Falsify: test ttl_ms > 0 in cache_soft_mark() (Cache.lua).
	 */
	public function aSoftValueInItsLastMillisecondIsNotKeptForItsStaleTime(): bool
	{
		$tag = '';
		
		return $this->inItsLastMillisecond(
			'cache_unlink_by_tag',
			function(Store $owner, string $key) use (&$tag): void
			{
				$tag = $this->guardTag();
				$owner->get($key, fn(): string => 'old', 60, [$tag], stale: 60, soft: true);
			},
			static function(Store $invalidator) use (&$tag): bool
			{
				return $invalidator->invalidateTags([$tag]);
			},
			function(array $looks, Store $invalidator, string $key) use (&$tag): bool
			{
				[, , $keptMs, $dataMs] = $looks;
				$expired = $this->awaitServer(fn(): bool => $this->dataExpired($invalidator, [$key]), 1000);
				$reader = $this->guardStore();
				$this->capture($reader, $deferred);
				$served = $reader->get($key, fn(): string => 'new', 60, [$tag], stale: 60, soft: true);
				
				// the HPTTL in the MULTI: the value keeps 1 ms, not its stale time
				return is_array($dataMs)
					&& (int)$dataMs[0] >= 0
					&& (int)$dataMs[0] <= 1
					&& $keptMs > self::CALL_WINDOW_MS - 1000
					&& $keptMs <= self::CALL_WINDOW_MS
					&& $expired
					&& $served === 'new'
					&& $deferred === [];
			},
		);
	}
	
	/**
	 * RULE: a tag invalidation that reaches a soft value without an expiry (PTTL -1) keeps the value its whole
	 * stale time, served aged meanwhile, and the key as long.
	 * Falsify: drop ttl_ms >= 0 from cache_soft_mark() (Cache.lua).
	 */
	public function aSoftValueWithoutAnExpiryIsKeptForItsStaleTime(): bool
	{
		$owner = $this->guardStore();
		$invalidator = $this->guardStore(['invalidation_window_ms' => self::CALL_WINDOW_MS]);
		$reader = $this->guardStore();
		$client = $owner->getClient();
		$tag = $this->guardTag();
		$key = $this->guardKey('untimed-soft');
		$id = $owner->itemId($key);
		$this->capture($reader, $deferred);
		
		$owner->get($key, fn(): string => 'old', 0, [$tag], stale: 60, soft: true);
		$untimed = (int)$client->pTtl($id);
		$invalidator->invalidateTags([$tag]);
		$keyMs = (int)$client->pTtl($id);
		$dataMs = $client->rawCommand('HPTTL', $id, 'FIELDS', 1, KeyValueRedis::KEY_DATA);
		$served = $reader->get($key, fn(): string => 'new', 0, [$tag], stale: 60, soft: true);
		
		return $untimed === -1
			&& $keyMs > 59000
			&& $keyMs <= 60000
			&& is_array($dataMs)
			&& (int)$dataMs[0] > 59000
			&& (int)$dataMs[0] <= 60000
			&& $served === 'old'
			&& count($deferred) === 1;
	}
	
	/**
	 * Runs $call against fresh items until one was in its last millisecond when the call reached it, and
	 * answers what $check answers then. Each try: $prepare writes the item through a fresh store, the item is
	 * set to expire in 30 ms, and after a busy wait of 25 to 31 ms $call runs through another fresh store
	 * (its window CALL_WINDOW_MS), which sends $function with its looks (see lookAround()). The round trip
	 * varies by milliseconds, so some tries find PTTL 0, which no script can fake; the others are dropped.
	 * Throws when none did: the rule was not checked
	 *
	 * @param Closure(Store, string): void $prepare
	 * @param Closure(Store, string): mixed $call
	 * @param Closure(array, Store, string): bool $check
	 */
	protected function inItsLastMillisecond(
		string $function,
		Closure $prepare,
		Closure $call,
		Closure $check,
	): bool
	{
		for($try = 0; $try < self::LAST_MILLISECOND_TRIES; $try++)
		{
			$key = $this->guardKey('last-millisecond');
			$caller = $this->guardStore(['invalidation_window_ms' => self::CALL_WINDOW_MS]);
			$id = $caller->itemId($key);
			$functions = $this->lookAround($caller, $function, $id);
			// loaded before the wait: the timed call sends nothing else first
			$functions->loadLibraries();
			$prepare($this->guardStore(), $key);
			
			$client = $caller->getClient();
			$client->pExpire($id, 30);
			$this->busyWait(random_int(25000, 31000) / 1000);
			$call($caller, $key);
			if(($functions->looks[0] ?? null) === 0)
			{
				return $check($functions->looks, $caller, $key);
			}
			
			$client->del($id);
		}
		
		throw new RuntimeException(sprintf(
			'none of %d tries reached its item in its last millisecond (PTTL 0): the rule was not checked',
			self::LAST_MILLISECOND_TRIES,
		));
	}
	
	/**
	 * Gives $store a Functions that sends each call of the Lua function $function in one MULTI with looks at
	 * the item $id, kept in its $looks: [the PTTL before the call, the call's reply, the PTTL after it, the
	 * HPTTL of the data, the epoch]. A MULTI runs on one reading of the server's clock, so the PTTL before is
	 * what the call saw
	 */
	protected function lookAround(
		KeyValueRedis $store,
		string $function,
		string $id,
	): Functions
	{
		$libraries = $store->getFunctions()->libraries;
		$functions = new class($libraries, $store->getConnection(), $this->cacheConfig->prefix) extends Functions
		{
			public string $looked = '';
			
			public string $id = '';
			
			public ?array $looks = null;
			
			#[Override]
			public function call(
				string $function,
				array $keys = [],
				array $args = [],
				bool $readOnly = false,
				bool $long = false,
			): mixed
			{
				if($function !== $this->looked)
				{
					return parent::call($function, $keys, $args, $readOnly, $long);
				}
				
				$this->loadLibraries();
				// strings, as call() sends them
				$args = array_map(strval(...), $args);
				$this->looks = $this->getClient()
					->multi()
					->pttl($this->id)
					->fcall($this->functionsPrefix($function), $keys, $args)
					->pttl($this->id)
					->rawCommand('HPTTL', $this->id, 'FIELDS', 1, KeyValueRedis::KEY_DATA)
					->hGet($this->id, KeyValueRedis::KEY_EPOCH)
					->exec();
				
				return $this->looks[1] ?? false;
			}
		};
		$functions->looked = $function;
		$functions->id = $id;
		(fn(): Functions => $this->functions = $functions)->call($store);
		
		return $functions;
	}
	
	/**
	 * Waits $ms on the clock: usleep() oversleeps by a millisecond or more
	 */
	protected function busyWait(
		float $ms,
	): void
	{
		$until = hrtime(true) + (int)($ms * 1e6);
		while(hrtime(true) < $until)
		{
			// spins
		}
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
