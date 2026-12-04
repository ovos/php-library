<?php
declare(strict_types=1);

namespace Tests\Cache\Store;

use Ovos\Cache\MemoLock\Redis as RedisMemoLock;
use Ovos\Cache\Prefixer;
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

use function count;
use function array_diff;
use function array_values;
use function bin2hex;
use function in_array;
use function microtime;
use function preg_match;
use function random_bytes;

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
