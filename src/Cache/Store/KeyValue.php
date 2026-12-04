<?php
declare(strict_types=1);

namespace Ovos\Cache\Store;

use Ovos\ArrayObject;
use Ovos\Cache\Compressor;
use Ovos\Cache\Computed;
use Ovos\Invoker;
use Ovos\Cache\MemoLock;
use Ovos\Cache\Policy;
use Ovos\Cache\Prefixer;
use Ovos\Cache\Serializer;
use Ovos\Cache\Stale;
use Closure;
use Throwable;

use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_fill_keys;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_values;
use function count;
use function is_array;
use function is_bool;
use function is_scalar;
use function max;
use function microtime;
use function random_int;

/**
 * KeyValue
 *
 * @author Marcin Gil <mg@ovos.at>
 */
abstract class KeyValue
{
	protected Invoker $invoker;
	protected Prefixer $prefixer;
	protected Serializer $serializer;
	protected Compressor $compressor;
	protected ?MemoLock $memoLock = null;
	
	// Groups
	public const string GROUP_DEFAULT = 'core';
	public const string GROUP_TESTS = 'tests';
	public const string GROUP_BENCHMARKS = 'benchmarks';
	
	protected ?string $group = self::GROUP_DEFAULT;
	
	protected ?ArrayObject $config = null;
	
	/**
	 * How many misses an instance remembers, the oldest dropped first: a
	 * long-running worker misses keys it never writes
	 */
	public const int MISSES_MAX = 1000;
	
	/**
	 * The invalidation guard's window: how long a delete is remembered (a
	 * tombstone, the epoch a write leaves). A tag invalidation and a clear
	 * last longer: the versioned stores keep their rules, the tag-index stores
	 * their stamps for a day (see TagIndex::STAMP_TTL_MS). The Redis stores
	 * compare the store's own computation (its refreshes too) at any age, so a
	 * delete made within the window before its write is seen, and a tag
	 * invalidation or a clear made while it computed (see
	 * RedisVersioned::writeCall(), TagIndex::writeMiss()). A caller's own set()
	 * after a read older than the window is not checked against the epoch,
	 * unless a write after that read was refused or failed less than a window
	 * ago (see keepRefused()).
	 * 0 switches the guard off. Store option "invalidation_window_ms" (the
	 * tier's store_options)
	 * Unit: milliseconds
	 */
	protected int $invalidationWindowMs = 60000;
	
	/**
	 * How long after a computation failed the next one may start, for a value
	 * kept for errors (get(staleIfError:)): meanwhile every read is answered
	 * with the kept value at once and computes nothing (see serveKept()).
	 * 0: the next read may try again - one process at a time still. Store
	 * option "error_retry_ms" (the tier's store_options)
	 * Unit: milliseconds
	 */
	protected int $errorRetryMs = 1000;
	
	/**
	 * What each miss of this instance saw, by item id - the write that follows
	 * it is refused when the key was invalidated since (see rememberMiss()).
	 * "stamp" is taken right before the computation (stampMiss()), null until
	 * then or when it could not be read. "refusedAt": when the first write after
	 * it was refused or failed (microtime), null until then; it stays for the
	 * writes after that, for one window (see keepRefused())
	 *
	 * @var array<string, array{epoch: string, stamp: ?string, at: float, refusedAt: ?float}>
	 */
	protected array $misses = [];
	
	/**
	 * Runs a stale value's refresh later (see setDeferrer()); null: inline
	 */
	protected ?Closure $deferrer = null;
	
	/**
	 * The ids whose refresh is queued to run later and has not run yet. Another stale read of one of them
	 * queues no second refresh (see revalidate()).
	 *
	 * @var array<string, true>
	 */
	protected array $refreshQueued = [];
	
	/**
	 * A forced refresh's read is under way: what it finds is a miss (see
	 * forceMiss())
	 */
	protected bool $refreshing = false;
	
	/**
	 * The ids whose next write the store computes itself: true for get() and getMany() with a resolver and
	 * the set() after lockAndQueue(), false for a refresh (refresh: true, a stale value's, or one started
	 * with startComputing()). The write takes the id together with the miss; a release drops it, and so
	 * does the next read of the id (get(), getMany(), peek()). The Redis stores guard every one of them at
	 * any age (see RedisVersioned::writeCall(), TagIndex::writeMiss()). If nothing could check the value, a
	 * true one leaves the key as it is on a versioned store, because it may hold a valid item. Any other
	 * unchecked write (a refresh, which replaces a value, a caller's set() after its own read) deletes the
	 * key, so the value it would have replaced is not served (see KeyValue\Redis::refuseUnjudged()).
	 *
	 * @var array<string, bool>
	 */
	protected array $computingMisses = [];
	
	/**
	 * The ids whose read was a miss only because the store could not check the item: RedisVersioned with
	 * no copy of the rules while Redis does not answer or a reload hangs (and a read that gave up waiting
	 * for other workers' reloads, see RedisVersioned::readRules()). get() and getMany() compute them
	 * without the stampede lock. A worker waiting for the lock would read a miss as well, so the lock would
	 * only make it queue. A manual lockAndQueue() keeps its lock, because the caller asked for it.
	 *
	 * @var array<string, true>
	 */
	protected array $unlockedMisses = [];
	
	public function __construct(
		?string $prefix = null,
		?ArrayObject $config = null,
		?string $group = null,
	)
	{
		$this->config = $config;
		
		$this->invoker = new Invoker($this);
		$this->prefixer = new Prefixer(
			$prefix,
		);
		
		$this->serializer = new Serializer;
		$this->compressor = new Compressor(
			$config,
		);
		
		$this->setGroup($group);
		
		// the invalidation guard's window, any store's (see rememberMiss())
		$window = $config?->getPath(['store_options', 'invalidation_window_ms']);
		if($window !== null)
		{
			$this->setInvalidationWindowMs((int)$window);
		}
		
		// how soon a computation that failed is tried again (see serveKept())
		$retry = $config?->getPath(['store_options', 'error_retry_ms']);
		if($retry !== null)
		{
			$this->setErrorRetryMs((int)$retry);
		}
	}
	
	public function setGroup(
		?string $group,
	): static
	{
		$this->group = $group;
		
		return $this;
	}
	
	public function getGroup(): ?string
	{
		if($this->group !== null)
		{
			return $this->prefixer
				->prefix($this->group);
		}
		
		return null;
	}
	
	public function getPrefixer(): Prefixer
	{
		return $this->prefixer;
	}
	
	public function prefix(
		string $key,
		?string $prefix = null,
		string $separator = Prefixer::SEPARATOR_PREFIX,
	): string
	{
		return $this->prefixer
			->prefix($key, $prefix, $separator);
	}
	
	public function getInvalidationWindowMs(): int
	{
		return $this->invalidationWindowMs;
	}
	
	/**
	 * 0 switches the invalidation guard off: deletes remove, writes are not
	 * compared, nothing is stamped - the store as it was before the guard
	 */
	public function setInvalidationWindowMs(
		int $windowMs,
	): static
	{
		$this->invalidationWindowMs = max(0, $windowMs);
		
		return $this;
	}
	
	public function isGuarded(): bool
	{
		return $this->invalidationWindowMs > 0;
	}
	
	public function getErrorRetryMs(): int
	{
		return $this->errorRetryMs;
	}
	
	/**
	 * How long after a failed computation of a value kept for errors the next
	 * one may start (see errorRetryMs)
	 */
	public function setErrorRetryMs(
		int $retryMs,
	): static
	{
		$this->errorRetryMs = max(0, $retryMs);
		
		return $this;
	}
	
	/**
	 * The invalidation guard - a value computed before an invalidation never
	 * lands after it (a "stale set"; memcache's leases solve the same race).
	 * A reader misses, recomputes from its source and writes; a delete or an
	 * invalidation landing between the reader's source read and its write
	 * would otherwise leave the old value cached for its whole TTL, the
	 * stampede lock notwithstanding (it orders the readers, not the writer
	 * that invalidates). So an invalidation leaves a mark for the window -
	 * the Redis stores a tombstone (the key holds only the "epoch" token) or
	 * a stamp (a tag, a clear), APCu a token - the miss remembers what it
	 * saw, and the write that follows it compares: refusing a cache write is
	 * always safe, the next reader recomputes. A write-through marks the key
	 * in turn, so an older recomputation in flight is refused too.
	 *
	 * Called by fetch() on a miss: $epoch is the key's mark (false: none).
	 * The stamp is NOT read here - fetch() runs before the stampede lock is
	 * tried, and every read on that path widens the window in which a late
	 * miss finds the lock free again (see stampMiss())
	 */
	protected function rememberMiss(
		string $id,
		mixed $epoch,
	): void
	{
		unset($this->misses[$id]);
		
		if($this->isGuarded() === false)
		{
			return;
		}
		
		// re-inserted, so insertion order is age and the oldest goes first
		$this->misses[$id] = [
			'epoch' => is_scalar($epoch) && is_bool($epoch) === false ? (string)$epoch : '',
			'stamp' => null,
			'at' => microtime(true),
			'refusedAt' => null,
		];
		if(count($this->misses) > static::MISSES_MAX)
		{
			unset($this->misses[array_key_first($this->misses)]);
		}
	}
	
	/**
	 * Stamps the miss of $id right before its value is computed - after the
	 * stampede lock and its second look (get() calls it in the resolver it
	 * hands MemoLock), so no read sits between the miss and the lock attempt.
	 * A miss stamped already keeps its stamp
	 */
	protected function stampMiss(
		string $id,
	): void
	{
		if(isset($this->misses[$id]) && $this->misses[$id]['stamp'] === null)
		{
			$this->misses[$id]['stamp'] = $this->missStamp();
		}
	}
	
	/**
	 * What a miss records beside the epoch (its "stamp"), so that a tag invalidation, which leaves the
	 * key's epoch alone, is seen too. The versioned stores record the newest rule id of their copy of the
	 * rules; the tag-index stores record the Redis server time, to compare with their tags' invalidation
	 * times. '' when the store needs nothing. Null when it could not be read and the store's write refuses
	 * such a miss by itself (on the tag-index stores, any invalidation of its tags within the guard window
	 * refuses it, and past the window it is refused outright, see TagIndex::isUnjudged()).
	 */
	protected function missStamp(): ?string
	{
		return '';
	}
	
	/**
	 * The miss a write follows. It is taken out, so it guards one write only, unless that write is refused
	 * or fails: then the store puts it back (see keepRefused()). A miss older than the guard window is not
	 * returned, unless $late or a write after it was refused: then it comes back flagged 'late'. The Redis
	 * stores ask for it: a versioned store still stamps the write with its rule id then, and every Redis
	 * store compares the epoch, and the tag-index stores the stamps, when the store computed or refreshed
	 * the value itself (see RedisVersioned::writeCall(), TagIndex::writeMiss()). A refused miss comes back
	 * for one window from its first refusal and is gone after that. "own" says whether the store computed
	 * or refreshed the value itself, "computing" whether it computed it for a miss, not as a refresh (see
	 * computingMisses), "refused" whether a write after it was refused or failed.
	 *
	 * @return array{epoch: string, stamp: ?string, at: float, refusedAt: ?float, refused: bool, late: bool, computing: bool, own: bool}|null
	 */
	protected function takeMiss(
		string $id,
		bool $late = false,
	): ?array
	{
		$miss = $this->misses[$id] ?? null;
		unset($this->misses[$id]);
		$computing = $this->computingMisses[$id] ?? null;
		unset($this->computingMisses[$id]);
		
		if($miss === null)
		{
			return null;
		}
		
		$now = microtime(true);
		$miss['refused'] = $miss['refusedAt'] !== null;
		// a refused miss lasts one window from its first refusal: after that the write is a plain one again
		if($miss['refused']
			&& ($now - $miss['refusedAt']) * 1000 > $this->invalidationWindowMs)
		{
			return null;
		}
		
		$miss['late'] = ($now - $miss['at']) * 1000 > $this->invalidationWindowMs;
		$miss['computing'] = $computing === true;
		$miss['own'] = $computing !== null;
		
		// a refused miss guards every write after it within its window, however old its read is
		return $miss['late'] === true && $late === false && $miss['refused'] === false
			? null
			: $miss;
	}
	
	/**
	 * Puts back the miss a write took that did not land ($miss, see takeMiss()): refused, or failed (an
	 * error reply, an exception). A value computed before an invalidation and saved again is then refused
	 * again: every later write of $id by this instance follows the same read, judged as the first one was.
	 * For one window from the first such write: its time is kept, so writes refused after it do not make the
	 * miss last longer. The miss goes sooner with the next read of the key, this instance's own delete of
	 * it, MISSES_MAX newer misses, a versioned store's setGroup(), and the end of the store's own
	 * computation of it (see forgetRefused())
	 *
	 * @param array{epoch: string, stamp: ?string, at: float, refusedAt: ?float}|null $miss
	 */
	protected function keepRefused(
		string $id,
		?array $miss,
	): void
	{
		if($miss === null
			|| $this->isGuarded() === false)
		{
			return;
		}
		
		unset($this->misses[$id]);
		$this->misses[$id] = [
			'epoch' => $miss['epoch'],
			'stamp' => $miss['stamp'],
			'at' => $miss['at'],
			'refusedAt' => $miss['refusedAt'] ?? microtime(true),
		];
		if(count($this->misses) > static::MISSES_MAX)
		{
			unset($this->misses[array_key_first($this->misses)]);
		}
	}
	
	/**
	 * Forgets the refused misses of $ids (see keepRefused()) once the store's own computation of them is
	 * over: get() and getMany() with a resolver, and a stale value's refresh. The write they made is done,
	 * so a set() of such a key after that is a plain write, as after a write that landed. A miss whose
	 * computation wrote nothing (the resolver threw, or saved nothing) is no refused one: it stays, as any
	 * read's does
	 *
	 * @param list<string> $ids
	 */
	protected function forgetRefused(
		array $ids,
	): void
	{
		foreach($ids as $id)
		{
			if(($this->misses[$id]['refusedAt'] ?? null) !== null)
			{
				unset($this->misses[$id]);
			}
		}
	}
	
	/**
	 * Where a stale value's refresh runs (get(stale:), see revalidate()):
	 * the deferrer is handed the refresh as a closure to call later -
	 * Service\Cache gives an HTTP request's stores Application::afterResponse(),
	 * so it runs once the client has its response. Null (a CLI, a worker, a
	 * store built by hand): inline
	 */
	public function setDeferrer(
		?Closure $deferrer,
	): static
	{
		$this->deferrer = $deferrer;
		
		return $this;
	}
	
	public function getDeferrer(): ?Closure
	{
		return $this->deferrer;
	}
	
	/**
	 * Reads an item by its prefixed id: its value, or null for a miss
	 */
	abstract protected function fetch(
		string $id,
	): mixed;
	
	/**
	 * The prefixed id $key is stored - and locked (MemoLock) - under
	 */
	abstract public function itemId(
		string $key,
	): string;
	
	/**
	 * Reads $key as it is stored, without the stampede lock: a value written
	 * with a stale time comes back as its Stale, fresh or aged (get() unwraps
	 * it) - for a caller that serves an aged value itself while it refreshes
	 * it (Plugins\Cache\Page). An aged read is a miss to the invalidation
	 * guard, so the write that refreshes it is guarded
	 */
	public function peek(
		string $key,
	): mixed
	{
		$id = $this->itemId($key);
		// a flag a computation left without writing goes: this read starts afresh (see computingMisses)
		unset($this->computingMisses[$id]);
		
		try
		{
			return $this->fetch($id);
		}
		finally
		{
			unset($this->unlockedMisses[$id]);
			$this->afterRead($id);
		}
	}
	
	/**
	 * Called once a read of $id is over - the value served, the miss
	 * computed and written, or nothing written: what the read left to do
	 * last (RedisVersioned drops a stale item nothing overwrote)
	 */
	protected function afterRead(
		string $id,
	): void
	{
	}
	
	/**
	 * Says that this process computes $key's value now, outside get() - it
	 * holds the lock itself (the page cache's refresh): the read it made
	 * (peek()) is stamped as the miss its write follows, so an invalidation
	 * made while it computes reaches that write. The write counts as the
	 * store's own refresh (see computingMisses).
	 */
	public function startComputing(
		string $key,
	): void
	{
		$id = $this->itemId($key);
		$this->stampMiss($id);
		$this->computingMisses[$id] = false;
	}
	
	/**
	 * What fetch() found: a value past its fresh time (written with a stale
	 * time, see Stale) is a miss to the guard - the write that refreshes it
	 * follows this read - and so is a value that did not decode (null: its
	 * class gone in a deploy, a frame that does not decompress), recomputed
	 * as any miss; either is remembered with the epoch the item carries
	 * ($epoch, or a Closure reading it when that costs a read of its own);
	 * anything else is a hit
	 */
	protected function found(
		string $id,
		mixed $value,
		mixed $epoch,
	): mixed
	{
		if($value === null
			|| ($value instanceof Stale && $value->isFresh() === false)
			|| $this->refreshing)
		{
			$this->rememberMiss($id, $epoch instanceof Closure ? $epoch() : $epoch);
		}
		else
		{
			unset($this->misses[$id]);
		}
		
		return $value;
	}
	
	/**
	 * A read as a caller sees it: a value written with a stale time while it
	 * is fresh, nothing once it is not - a read that does not ask for stale
	 * values takes it for a miss
	 */
	protected function fresh(
		mixed $data,
	): mixed
	{
		if($data instanceof Stale)
		{
			return $data->isFresh()
				? $data->value
				: null;
		}
		
		return $data;
	}
	
	/**
	 * What get() serves from a read: a value, or a fresh one written with a
	 * stale time, as it is; one past its fresh time while it is refreshed,
	 * when the caller asked for it ($refresh, see revalidate()), the refresh
	 * holding its lock for $lockTtlMs (the call's queueLockTtlMs; null: the
	 * MemoLock's own). Null: a miss - a value past its fresh time to a read
	 * without stale: included
	 */
	protected function served(
		string $id,
		mixed $data,
		?Closure $refresh,
		?int $lockTtlMs = null,
	): mixed
	{
		if($data instanceof Stale === false || $data->isFresh())
		{
			return $this->fresh($data);
		}
		
		// past its stale time a value is a miss - one kept for errors waits
		// for a computation that fails (see computeOrFallback())
		if($data->isServable() === false)
		{
			return null;
		}
		
		return $refresh !== null
			? $this->revalidate($id, $data->value, $refresh, $lockTtlMs)
			: null;
	}
	
	/**
	 * A value kept for errors that the read found past its fresh time - the
	 * fallback of the miss's computation, when the caller asked for one
	 * (get(staleIfError:))
	 */
	protected function errorFallback(
		mixed $data,
		int $staleIfError,
	): ?Stale
	{
		return $staleIfError > 0
			&& $data instanceof Stale
			&& $data->isKeptForErrors()
				? $data
				: null;
	}
	
	/**
	 * The miss's computation: with a value kept for errors, one that throws
	 * hands that value back instead - the failure remembered (see
	 * rememberFailure()), the lock freed (nothing was written), the exception
	 * logged. Remembered before the lock goes: the processes that waited for
	 * this computation wake at the release and must find the failure, or each
	 * would compute in turn (see keptAfterFailure())
	 */
	protected function computeOrFallback(
		string $id,
		Closure $compute,
		?Stale $fallback,
		?int $lockTtlMs = null,
	): mixed
	{
		if($fallback === null)
		{
			return $compute();
		}
		
		try
		{
			return $compute();
		}
		catch(Throwable $throwable)
		{
			$this->rememberFailure($id, $lockTtlMs);
			$this->getMemoLock()
				->releaseActiveLock($id);
			$this->log($throwable);
			
			return $fallback->value;
		}
	}
	
	/**
	 * Remembers that computing $id failed just now, in the MemoLock (every
	 * process reads it there): for the retry time and as long as a lock may be
	 * held ($lockTtlMs, the call's queueLockTtlMs; null: the MemoLock's own) -
	 * the next attempt starts within that time and remembers itself as it
	 * starts (see serveKept()), so it never ends to find the failure
	 * forgotten. An attempt that succeeds deletes it (see serveKept());
	 * otherwise it stops counting when a new value is stored (see
	 * failedAt()), and expires
	 */
	protected function rememberFailure(
		string $id,
		?int $lockTtlMs = null,
	): void
	{
		$memoLock = $this->getMemoLock();
		$memoLock->rememberFailure($id, $this->errorRetryMs + ($lockTtlMs ?? $memoLock->getQueueLockTtlMs()));
	}
	
	/**
	 * When computing the value $kept last failed (microtime), null when no
	 * failure is remembered for it. A failure counts only if it happened
	 * after $kept stopped being fresh - that is when $kept is computed again
	 * (a refresh, a read past its stale time); an older one belongs to a value
	 * replaced since. Example: a refresh fails at 12:00:10, one succeeds at
	 * 12:00:12 and stores a value fresh until 12:05:12 - the failure of
	 * 12:00:10, still stored for a moment, never counts for the new value. A
	 * softly invalidated value keeps its fresh time (the invalidation is the
	 * read's verdict), so any remembered failure counts for it
	 */
	protected function failedAt(
		string $id,
		Stale $kept,
	): ?float
	{
		$failedAt = $this->getMemoLock()
			->failedAt($id);
		
		return $failedAt !== null && ($kept->invalidated || $failedAt >= $kept->freshUntil)
			? $failedAt
			: null;
	}
	
	/**
	 * What a process that waited for another's computation is answered when
	 * the value did not come ($data: what it read after the wait): the value
	 * kept for errors, if that computation failed (the holder remembered it
	 * before it released the lock) - null: nothing kept any more (a delete or
	 * an invalidation while it waited took it), or nothing failed, and the
	 * waiter takes the lock in turn
	 */
	protected function keptAfterFailure(
		string $id,
		mixed $data,
		int $staleIfError,
	): mixed
	{
		$kept = $this->errorFallback($data, $staleIfError);
		
		return $kept !== null && $this->failedAt($id, $kept) !== null
			? $kept->value
			: null;
	}
	
	/**
	 * A value kept for errors whose computation failed a moment ago, here or
	 * in another process: served at once, as a stale one is - nobody computes
	 * what just failed, nobody waits. Once the retry time has passed since the
	 * failure (errorRetryMs), one process tries again, elected and run as a
	 * stale value's refresh is (see revalidate(): after the response where
	 * there is a deferrer, inline otherwise - the caller then gets the new
	 * value); the others keep serving the kept value. The attempt reads the
	 * failure once more with the lock (another process may have tried and
	 * failed meanwhile) and remembers itself as it starts, so the failure
	 * outlives it; once it succeeds it forgets the failure, so a value it did
	 * not store (null, save: false) leaves the next read to compute, as with
	 * no failure. Without a resolver there is nothing to try again with
	 */
	protected function serveKept(
		string $id,
		Stale $kept,
		float $failedAt,
		?Closure $refresh,
		?int $lockTtlMs = null,
	): mixed
	{
		if($refresh === null
			|| (microtime(true) - $failedAt) * 1000 < $this->errorRetryMs)
		{
			return $kept->value;
		}
		
		return $this->revalidate($id, $kept->value, function() use ($id, $kept, $refresh, $lockTtlMs): mixed
		{
			$failedAt = $this->failedAt($id, $kept);
			if($failedAt !== null
				&& (microtime(true) - $failedAt) * 1000 < $this->errorRetryMs)
			{
				// another process tried again and failed since this read
				return null;
			}
			
			$this->rememberFailure($id, $lockTtlMs);
			$value = $refresh();
			// the attempt succeeded, so the failure is over: forgotten, or a value
			// the resolver did not store (null, save: false) would leave the kept
			// value served until the next attempt
			$this->getMemoLock()
				->forgetFailure($id);
			
			return $value;
		}, $lockTtlMs);
	}
	
	/**
	 * rememberFailure() for the keys of a batch whose one computation failed
	 * (getMany()) - in one round trip where the MemoLock can
	 *
	 * @param list<string> $ids
	 */
	protected function rememberFailureMany(
		array $ids,
		?int $lockTtlMs = null,
	): void
	{
		if($ids === [])
		{
			return;
		}
		
		$memoLock = $this->getMemoLock();
		$memoLock->rememberFailureMany($ids, $this->errorRetryMs + ($lockTtlMs ?? $memoLock->getQueueLockTtlMs()));
	}
	
	/**
	 * failedAt() for the values of a batch kept for errors ($kept, by id): one
	 * look for them all (see MemoLock::failedAtMany()), none when there is no
	 * such value. By id, when computing it last failed - only the failures
	 * that count for the value, as failedAt() counts them
	 *
	 * @param array<string, Stale> $kept
	 * @return array<string, float>
	 */
	protected function failedAtMany(
		array $kept,
	): array
	{
		if($kept === [])
		{
			return [];
		}
		
		$failed = [];
		foreach($this->getMemoLock()->failedAtMany(array_keys($kept)) as $id => $failedAt)
		{
			if(isset($kept[$id])
				&& ($kept[$id]->invalidated || $failedAt >= $kept[$id]->freshUntil))
			{
				$failed[$id] = $failedAt;
			}
		}
		
		return $failed;
	}
	
	/**
	 * Whether the retry time has passed since a failure (errorRetryMs): one
	 * process may try again (see serveKept())
	 */
	protected function isRetryDue(
		float $failedAt,
	): bool
	{
		return (microtime(true) - $failedAt) * 1000 >= $this->errorRetryMs;
	}
	
	/**
	 * Reads $id for a forced refresh (get(refresh:)): whatever it finds is
	 * remembered as a miss, so the write that refreshes it is guarded like a
	 * miss's - a delete or an invalidation while it computes refuses it
	 */
	protected function forceMiss(
		string $id,
	): void
	{
		$this->refreshing = true;
		try
		{
			$this->fetch($id);
		}
		finally
		{
			$this->refreshing = false;
		}
	}
	
	/**
	 * Stale-while-revalidate: returns the stale value at once and refreshes the item. Where there is a
	 * response, the refresh runs after it (the deferrer, queued once per id until it runs). Otherwise it
	 * runs inline, and the caller gets the new value. One process refreshes: when the refresh runs,
	 * MemoLock picks it without waiting (tryLock()). It reads the item once more first, because another
	 * process may have refreshed it meanwhile, or an invalidation removed it (then the next read computes).
	 * That read remembers the item's epoch, so the refresh's write is guarded like a miss's write: an
	 * invalidation during the refresh refuses it.
	 */
	protected function revalidate(
		string $id,
		mixed $stale,
		Closure $refresh,
		?int $lockTtlMs = null,
	): mixed
	{
		$run = function() use ($id, $refresh, $lockTtlMs): mixed
		{
			// running: a stale read from now on queues the next refresh
			unset($this->refreshQueued[$id]);
			$memoLock = $this->getMemoLock();
			// held as long as the call said a computation may take - a lock
			// gone before the refresh ends would elect a second one
			if($memoLock->tryLock($id, $lockTtlMs) === false)
			{
				// another process refreshes it
				return null;
			}
			
			$keptForErrors = false;
			try
			{
				$data = $this->fetch($id);
				if($data instanceof Stale === false || $data->isFresh())
				{
					// refreshed meanwhile, or gone: nothing to refresh
					return $this->fresh($data);
				}
				
				$this->stampMiss($id);
				// the store refreshes the value itself (see computingMisses)
				$this->computingMisses[$id] = false;
				$keptForErrors = $data->errorFor > 0;
				
				return $refresh();
			}
			catch(Throwable $throwable)
			{
				// the stale value stays: the next read past its fresh time tries again. A value kept for
				// errors remembers the failure, so a read past its stale time serves it without computing
				// (see serveKept())
				if($keptForErrors)
				{
					$this->rememberFailure($id, $lockTtlMs);
				}
				$this->log($throwable);
				
				return null;
			}
			finally
			{
				unset($this->unlockedMisses[$id]);
				// dropped once the value is written, or the refresh failed
				unset($this->computingMisses[$id]);
				$this->forgetRefused([$id]);
				// set() releases it when it writes, a refused write too; twice is a no-op
				$memoLock->releaseActiveLock($id);
			}
		};
		
		if($this->deferrer !== null)
		{
			// Queued once per id until it runs. A second refresh queued now would not run any sooner.
			if(isset($this->refreshQueued[$id]) === false)
			{
				$this->refreshQueued[$id] = true;
				($this->deferrer)($run);
			}
			
			return $stale;
		}
		
		return $run() ?? $stale;
	}
	
	/**
	 * Logs events (messages/errors/exceptions) - a store with no connection
	 * to log through drops them
	 */
	public function log(
		...$event,
	): static
	{
		return $this;
	}
	
	abstract public function getMemoLock(): MemoLock;
	
	public function setQueueEnabled(
		bool $enabled,
	): static
	{
		$this->getMemoLock()
			->setQueueEnabled($enabled);
		
		return $this;
	}
	
	public function isQueueEnabled(): bool
	{
		return $this->getMemoLock()
			->isQueueEnabled();
	}
	
	/**
	 * Whether the store reaches what it stores in - a Redis store without a
	 * connection computes every get() and runs a lockAndQueue() resolver
	 * without the lock (KeyValue\Redis)
	 */
	protected function isConnected(): bool
	{
		return true;
	}
	
	/**
	 * The value under $key - on a miss computed by $resolver (one process
	 * computes, the others wait for its result: MemoLock) and stored for $ttl
	 * seconds with $tags (a store with tags). The resolver is called as
	 * function(KeyValue $store, string $key) and returns the value or a
	 * Computed (see setFromResolver()). The options come by name after $tags,
	 * read into a Policy - queue:, queueLockTtlMs:, stale:, soft:, refresh:,
	 * staleIfError: - and an unknown one throws. The one signature of every
	 * store: an override copies it once, a new option never changes it
	 */
	public function get(
		string $key,
		?Closure $resolver = null,
		int $ttl = 0,
		array $tags = [],
		mixed ...$options,
	): mixed
	{
		$policy = Policy::from($options);
		if($this->isConnected() === false)
		{
			// no connection (fast path)
			return $this->setFromResolver($key, $resolver, $ttl, $tags, $policy);
		}
		
		$id = $this->itemId($key);
		// A flag a computation left without writing (a manual lockAndQueue() that threw, or was never
		// released) goes: this read starts afresh (see computingMisses).
		unset($this->computingMisses[$id]);
		$compute = function() use ($id, $key, $resolver, $ttl, $tags, $policy): mixed
		{
			// The miss takes its "stamp" now, right before the value is computed (see stampMiss()). This
			// covers the caller's own computation too, when there is no resolver.
			$this->stampMiss($id);
			// The store computes this miss itself (see computingMisses). A forced refresh is marked as a
			// refresh, because it replaces a value.
			$this->computingMisses[$id] = $policy->refresh === false;
			
			try
			{
				return $this->setFromResolver($key, $resolver, $ttl, $tags, $policy);
			}
			// dropped once the value is written, or the computation failed
			finally
			{
				unset($this->computingMisses[$id]);
			}
		};
		
		try
		{
			// a forced refresh: no hit, and no second look at the lock - a
			// refresh in flight is waited for, then this one computes too
			// (lock-only)
			if($policy->refresh)
			{
				$this->forceMiss($id);
				
				return $this->getMemoLock()
					->lockAndQueue($id, null, $compute, $this->lockQueue($id, $policy->queue), $policy->queueLockTtlMs);
			}
			
			// initial hit check (fast path); past its ttl, a value written with
			// a stale time is served while it is refreshed (see revalidate())
			$revalidate = $policy->stale > 0 && $resolver !== null
				? fn() => $this->setFromResolver($key, $resolver, $ttl, $tags, $policy)
				: null;
			$data = $this->fetch($id);
			if(($served = $this->served($id, $data, $revalidate, $policy->queueLockTtlMs)) !== null)
			{
				return $served;
			}
			
			$fallback = $this->errorFallback($data, $policy->staleIfError);
			// kept for errors, and computing it failed a moment ago: the kept
			// value at once, one process trying again (see serveKept())
			if($fallback !== null
				&& ($failedAt = $this->failedAt($id, $fallback)) !== null)
			{
				return $this->serveKept(
					$id,
					$fallback,
					$failedAt,
					$resolver !== null
						? fn() => $this->setFromResolver($key, $resolver, $ttl, $tags, $policy)
						: null,
					$policy->queueLockTtlMs,
				);
			}
			
			return $this->getMemoLock()
				->lockAndQueue(
					$id,
					// a process that waited reads the value - or, with a value
					// kept for errors, that the computation it waited for failed
					function() use ($id, $policy): mixed
					{
						$data = $this->fetch($id);
						
						return $this->fresh($data)
							?? $this->keptAfterFailure($id, $data, $policy->staleIfError);
					},
					fn() => $this->computeOrFallback($id, $compute, $fallback, $policy->queueLockTtlMs),
					$this->lockQueue($id, $policy->queue),
					$policy->queueLockTtlMs,
					$this->lockAndLook($id),
				);
		}
		finally
		{
			unset($this->unlockedMisses[$id]);
			// a resolver computed the value here: a write of it that was refused or failed is over (see
			// forgetRefused())
			if($resolver !== null)
			{
				$this->forgetRefused([$id]);
			}
			// what the read left to do (see afterRead())
			$this->afterRead($id);
		}
	}
	
	/**
	 * Whether the miss of $id waits for a computation that is already running: the call's $queue, but
	 * false for a miss the store could not check (see unlockedMisses)
	 */
	protected function lockQueue(
		string $id,
		?bool $queue,
	): ?bool
	{
		return isset($this->unlockedMisses[$id])
			? false
			: $queue;
	}
	
	/**
	 * Manual lock control: returns the cached value when another process
	 * produced it meanwhile (this one holds NO lock then), otherwise what the
	 * resolver returns - null without one - while this process holds the
	 * lock: compute, then set() (or releaseActiveLock()). The cache is read
	 * after waiting and once more right after the lock is taken, as in get().
	 * A key that is never set (a critical section) reads as nothing, so every
	 * caller takes the lock in turn
	 */
	public function lockAndQueue(
		string $key,
		?Closure $resolver = null,
		?int $queueLockTtlMs = null, // override of the config value
	): mixed
	{
		if($this->isConnected() === false)
		{
			// no connection (fast path)
			return $this->invoker
				->invoke($resolver);
		}
		
		$id = $this->itemId($key);
		
		return $this->getMemoLock()
			->lockAndQueue(
				$id,
				fn() => $this->fresh($this->fetch($id)),
				function() use ($id, $resolver): mixed
				{
					// The miss takes its "stamp" now, right before this process computes (see get()). The
					// set() that follows writes the store's own computation (see computingMisses), unless
					// the lock is released first.
					$this->stampMiss($id);
					$this->computingMisses[$id] = true;
					
					return $this->invoker
						->invoke($resolver);
				},
				true,
				$queueLockTtlMs,
				$this->lockAndLook($id),
			);
	}
	
	/**
	 * The lock and the second look in one round trip, for the MemoLock (see
	 * MemoLock::lockAndQueue()) - none here: a store that can pipeline its
	 * read with the lock says so (RedisVersioned)
	 */
	protected function lockAndLook(
		string $id,
	): ?Closure
	{
		return null;
	}
	
	/**
	 * The values under $keys, in their order (a miss without a resolver:
	 * null). The misses are computed by ONE call of the resolver, called as
	 * function(KeyValue $store, array $keys): array - key => value, or a
	 * Computed (see setFromResolver()); a key it does not answer is a miss:
	 * nothing stored, its lock freed, null. One process computes a key, the
	 * others wait for it (a lock per key); every write is guarded like a
	 * miss's; the options are get()'s (stale:, soft:, staleIfError:,
	 * refresh:, queue:, queueLockTtlMs:) and judge each item on its own. A key
	 * given twice is computed once and answered at both places. A computation
	 * that throws is remembered for its keys kept for errors, as get()
	 * remembers it: those are answered with the kept value - by the batches
	 * that waited for them and by the reads after - and tried again once per
	 * retry time, with the batch's refresh (see readMany())
	 *
	 * @return list<mixed>
	 */
	public function getMany(
		array $keys,
		?Closure $resolver = null,
		int $ttl = 0,
		array $tags = [],
		mixed ...$options,
	): array
	{
		$policy = Policy::from($options);
		
		// each key once, by its id; the answer follows the keys' order
		$keyOf = [];
		$positions = [];
		foreach($keys as $key)
		{
			$key = (string)$key;
			$id = $this->itemId($key);
			$keyOf[$id] = $key;
			$positions[] = $id;
			// a flag a computation left without writing goes: this read starts afresh (see computingMisses)
			unset($this->computingMisses[$id]);
		}
		if($keyOf === [])
		{
			return [];
		}
		
		$values = $this->isConnected()
			? $this->readMany($keyOf, $resolver, $ttl, $tags, $policy)
			// no connection (fast path): computed, as get() does
			: ($resolver === null ? [] : $this->resolveLocked(array_keys($keyOf), $keyOf, [], $resolver, $ttl, $tags, $policy));
		
		$answer = [];
		foreach($positions as $id)
		{
			$answer[] = $values[$id] ?? null;
		}
		
		return $answer;
	}
	
	/**
	 * Stores several values - key => value - in one round trip where the
	 * store can, each as set() stores it (null removes); key => whether it
	 * was stored
	 *
	 * @return array<string, bool>
	 */
	public function setMany(
		array $values,
		int $ttl = 0,
		array $tags = [],
	): array
	{
		$entries = [];
		foreach($values as $key => $value)
		{
			$key = (string)$key;
			$entries[$this->itemId($key)] = [$key, $value, $ttl, $tags];
		}
		
		return $entries === []
			? []
			: $this->storeMany($entries);
	}
	
	/**
	 * getMany() on a store it reaches: the read, the stale values' refresh,
	 * the misses' computation, by id. A miss kept for errors whose computation
	 * failed a moment ago, here or in another process, is no miss: the kept
	 * value at once, as get() serves it (see serveKept()) - one look for all
	 * such keys of the batch, none for a batch without one. Once the retry time
	 * has passed since its failure, the key is tried again with the stale
	 * values, by the one refresh of the batch (see revalidateMany())
	 *
	 * @param array<string, string> $keyOf key by id
	 * @return array<string, mixed>
	 */
	protected function readMany(
		array $keyOf,
		?Closure $resolver,
		int $ttl,
		array $tags,
		Policy $policy,
	): array
	{
		$ids = array_keys($keyOf);
		$values = [];
		// by id, the value kept for errors a miss falls back to (or null)
		$misses = [];
		// by id, the key of a value served while it is refreshed
		$stale = [];
		// by id, the key of a value kept for errors that is tried again
		$retry = [];
		
		try
		{
			if($policy->refresh)
			{
				// a forced refresh: no hit, every key a miss whose write is
				// guarded (see forceMiss())
				$this->forceMissMany($ids);
				$misses = array_fill_keys($ids, null);
			}
			else
			{
				$revalidates = $policy->stale > 0 && $resolver !== null;
				foreach($this->fetchMany($ids) as $id => $data)
				{
					// a value, or a fresh one written with a stale time
					if($data instanceof Stale === false || $data->isFresh())
					{
						if(($value = $this->fresh($data)) !== null)
						{
							$values[$id] = $value;
							
							continue;
						}
					}
					// past its fresh time, inside its stale time: served while
					// it is refreshed (see served())
					else if($revalidates && $data->isServable())
					{
						$values[$id] = $data->value;
						$stale[$id] = $keyOf[$id];
						
						continue;
					}
					
					$misses[$id] = $this->errorFallback($data, $policy->staleIfError);
				}
				
				// kept for errors, and computing them failed a moment ago: the
				// kept values at once - nobody computes what just failed - and
				// one process trying again once the retry time has passed
				foreach($this->failedAtMany(array_filter($misses)) as $id => $failedAt)
				{
					$values[$id] = $misses[$id]->value;
					unset($misses[$id]);
					if($resolver !== null && $this->isRetryDue($failedAt))
					{
						$retry[$id] = $keyOf[$id];
					}
				}
			}
			
			if($stale !== [] || $retry !== [])
			{
				// one refresh for both, its keys in the batch's order
				$refresh = array_intersect_key($keyOf, $stale + $retry);
				foreach($this->revalidateMany($refresh, $values, $resolver, $ttl, $tags, $policy, $retry) as $id => $value)
				{
					$values[$id] = $value;
				}
			}
			
			// without a resolver a batch only reads: no lock, nothing computed
			if($misses === [] || $resolver === null)
			{
				return $values;
			}
			
			foreach($this->computeMisses($misses, $keyOf, $resolver, $ttl, $tags, $policy) as $id => $value)
			{
				$values[$id] = $value;
			}
			
			return $values;
		}
		finally
		{
			foreach($ids as $id)
			{
				unset($this->unlockedMisses[$id]);
			}
			// a resolver computed the values here: the writes of them that were refused or failed are over
			// (see forgetRefused())
			if($resolver !== null)
			{
				$this->forgetRefused($ids);
			}
			// what the reads left to do (see afterRead())
			$this->afterReadMany($ids);
		}
	}
	
	/**
	 * The values a batch serves past their fresh time, refreshed together
	 * (see revalidate()): ONE closure - after the response where there is a
	 * deferrer, inline otherwise - takes their locks without waiting, reads
	 * them once more, and computes the ones still stale by one resolver call.
	 * Inline the caller gets what was computed or what another process
	 * refreshed meanwhile (as revalidate() answers it), else the stale value.
	 * The values kept for errors that are tried again after a failure ($retry,
	 * part of $stale) go the same way, as serveKept() tries one: their
	 * failures are read once more with the locks (another process may have
	 * tried and failed meanwhile - those are left out) and remembered anew as
	 * the attempt starts, so the failure outlives it. A refresh that throws is
	 * remembered for every value of it kept for errors, so a read past their
	 * stale time serves them without computing
	 *
	 * @param array<string, string> $stale key by id
	 * @param array<string, mixed> $served the stale values, by id
	 * @param array<string, string> $retry key by id, the values kept for errors tried again
	 * @return array<string, mixed>
	 */
	protected function revalidateMany(
		array $stale,
		array $served,
		Closure $resolver,
		int $ttl,
		array $tags,
		Policy $policy,
		array $retry = [],
	): array
	{
		// Queued once per id until it runs (see revalidate()). Ids already queued are left out, and if none
		// is left, nothing is queued.
		if($this->deferrer !== null)
		{
			$stale = array_diff_key($stale, $this->refreshQueued);
			if($stale === [])
			{
				return [];
			}
		}
		
		$run = function() use ($stale, $retry, $resolver, $ttl, $tags, $policy): array
		{
			// running: a stale read from now on queues the next refresh
			foreach($stale as $id => $key)
			{
				unset($this->refreshQueued[$id]);
			}
			$memoLock = $this->getMemoLock();
			// one process refreshes each: the locks it does not get are another's
			[$locked] = $memoLock->lockMany(array_keys($stale), $policy->queueLockTtlMs);
			// by id, what the look found refreshed meanwhile (null: gone)
			$refreshed = [];
			// the ids computed whose values are kept for errors
			$keptForErrors = [];
			
			try
			{
				$due = [];
				// by id, the values kept for errors tried again, as the look found them
				$again = [];
				foreach($this->fetchMany($locked) as $id => $data)
				{
					if($data instanceof Stale && $data->isFresh() === false)
					{
						$due[$id] = $stale[$id];
						if($data->errorFor > 0)
						{
							$keptForErrors[$id] = $id;
						}
						if(isset($retry[$id]))
						{
							$again[$id] = $data;
						}
						
						continue;
					}
					
					// refreshed meanwhile, or gone: nothing to refresh
					$refreshed[$id] = $this->fresh($data);
				}
				if($again !== [])
				{
					foreach($this->failedAtMany($again) as $id => $failedAt)
					{
						if($this->isRetryDue($failedAt) === false)
						{
							// another process tried again and failed since this batch's read
							unset($due[$id], $again[$id], $keptForErrors[$id]);
						}
					}
					// the attempt remembers itself as it starts (see serveKept())
					$this->rememberFailureMany(array_keys($again), $policy->queueLockTtlMs);
				}
				if($due === [])
				{
					return $refreshed;
				}
				
				$this->stampMany(array_keys($due));
				// the store refreshes these values itself (see computingMisses)
				$this->computingMisses+= array_fill_keys(array_keys($due), false);
				
				$computed = $this->resolveMany($due, $resolver, $ttl, $tags, $policy);
				// the attempt succeeded: the failures it tried again are over (see serveKept())
				$memoLock->forgetFailureMany(array_keys($again));
				
				return $refreshed + $computed;
			}
			catch(Throwable $throwable)
			{
				// the stale values stay: the next read past their fresh time tries again. The values kept
				// for errors remember the failure, so a read past their stale time serves them without
				// computing (see readMany())
				$this->rememberFailureMany(array_values($keptForErrors), $policy->queueLockTtlMs);
				$this->log($throwable);
				
				return $refreshed;
			}
			finally
			{
				foreach($locked as $id)
				{
					unset($this->unlockedMisses[$id]);
					// dropped once the value is written, or the refresh failed
					unset($this->computingMisses[$id]);
				}
				$this->forgetRefused($locked);
				// a write releases its lock, a refused one too; the rest go here
				$memoLock->releaseMany($locked);
			}
		};
		
		if($this->deferrer !== null)
		{
			// these ids count as queued until the refresh runs
			$this->refreshQueued+= array_fill_keys(array_keys($stale), true);
			($this->deferrer)($run);
			
			return [];
		}
		
		$computed = $run();
		$values = [];
		foreach($stale as $id => $key)
		{
			$values[$id] = $computed[$id] ?? $served[$id];
		}
		
		return $values;
	}
	
	/**
	 * Computes the misses of a batch, by id ($misses: the value kept for errors each falls back to). Each
	 * key is locked and read a second time with its lock. The keys this process locked are computed by one
	 * resolver call, together with the misses the store could not check (see unlockedMisses), which take
	 * no lock. The keys another process holds are waited for, as lockAndQueue() waits (attempts, halving,
	 * jitter, bounded by the locks' TTL), and read again - a key still not fresh but kept for errors is
	 * answered with the kept value when the computation it waited for failed (its holder remembered that
	 * before it released the lock, see keptAfterFailure()). What the wait did not bring is computed by a
	 * second call, locked where its lock is free by then. Without a queue every miss is computed at once,
	 * without locks. A forced refresh takes the locks without the second read and computes every key,
	 * after the wait too.
	 *
	 * @param array<string, ?Stale> $misses
	 * @param array<string, string> $keyOf
	 * @return array<string, mixed>
	 */
	protected function computeMisses(
		array $misses,
		array $keyOf,
		Closure $resolver,
		int $ttl,
		array $tags,
		Policy $policy,
	): array
	{
		$ids = array_keys($misses);
		// the misses the store could not check: computed without a lock
		$unlocked = array_keys(array_intersect_key($misses, $this->unlockedMisses));
		$memoLock = $this->getMemoLock();
		// no queue, or no key that needs a lock: all computed at once
		if($memoLock->queues($policy->queue) === false
			|| count($unlocked) === count($ids))
		{
			return $this->resolveLocked($ids, $keyOf, $misses, $resolver, $ttl, $tags, $policy);
		}
		
		$lockTtlMs = $policy->queueLockTtlMs ?? $memoLock->getQueueLockTtlMs();
		$look = $policy->refresh === false;
		[$own, $values, $held] = $this->lockBatch(array_values(array_diff($ids, $unlocked)), $lockTtlMs, $look);
		foreach($this->resolveLocked([...$unlocked, ...$own], $keyOf, $misses, $resolver, $ttl, $tags, $policy) as $id => $value)
		{
			$values[$id] = $value;
		}
		
		// the keys another process computes: waited for, read again
		$attempt = 0;
		$waitMs = $waitJitterMs = $lockTtlMs;
		while($held !== [] && $attempt < $memoLock->getQueueWaitAttempts())
		{
			$heard = false;
			if($memoLock->waitForAny($held, $waitJitterMs, $heard) === false)
			{
				// shorten the wait on the next attempt, with jitter (0-50%)
				$waitMs/= 2;
				$waitJitterMs = $waitMs + random_int(0, (int)($waitMs * 0.5));
			}
			if($look)
			{
				// by id, the values kept for errors the wait did not replace
				$kept = [];
				foreach($this->fetchMany($held) as $id => $data)
				{
					if(($value = $this->fresh($data)) !== null)
					{
						$values[$id] = $value;
						
						continue;
					}
					
					if(($fallback = $this->errorFallback($data, $policy->staleIfError)) !== null)
					{
						$kept[$id] = $fallback;
					}
				}
				// the computation they waited for failed: the kept values, nothing computed in turn
				foreach($this->failedAtMany($kept) as $id => $failedAt)
				{
					$values[$id] = $kept[$id]->value;
				}
				$held = array_values(array_diff($held, array_keys($values)));
			}
			// a round that saw a lock go is free, as in MemoLock\Redis::lockAndQueue(); one that
			// found no lock held is not: nothing is left to wait for
			if($heard === false)
			{
				$attempt++;
			}
		}
		if($held === [])
		{
			return $values;
		}
		
		// what the wait did not bring: computed here, locked where the lock is
		// free now - one held still is computed unlocked, as lockAndQueue()
		// does after its attempts
		[$own, $found, $stillHeld] = $this->lockBatch($held, $lockTtlMs, $look);
		foreach($found as $id => $value)
		{
			$values[$id] = $value;
		}
		foreach($this->resolveLocked([...$own, ...$stillHeld], $keyOf, $misses, $resolver, $ttl, $tags, $policy) as $id => $value)
		{
			$values[$id] = $value;
		}
		
		return $values;
	}
	
	/**
	 * Locks $ids for this process where they are free - with their second
	 * look ($look) in the round trip a store can make of both (see
	 * lockAndLookMany()), else read right after. The ids to compute (locked,
	 * the look found nothing), by id what the look found (their locks
	 * released, so the waiters read it), the ids another process holds
	 *
	 * @param list<string> $ids
	 * @return array{0: list<string>, 1: array<string, mixed>, 2: list<string>}
	 */
	protected function lockBatch(
		array $ids,
		int $lockTtlMs,
		bool $look,
	): array
	{
		$memoLock = $this->getMemoLock();
		[$acquired, $looks] = $memoLock->lockMany($ids, $lockTtlMs, $look ? $this->lockAndLookMany() : null);
		$held = array_values(array_diff($ids, $acquired));
		if($look === false)
		{
			return [$acquired, [], $held];
		}
		
		// the second look of the locks taken without one
		$unlooked = array_values(array_diff($acquired, array_keys($looks)));
		foreach($this->fetchMany($unlooked) as $id => $data)
		{
			$looks[$id] = $this->fresh($data);
		}
		
		$compute = [];
		$found = [];
		foreach($acquired as $id)
		{
			if(($looks[$id] ?? null) !== null)
			{
				$found[$id] = $looks[$id];
				
				continue;
			}
			
			$compute[] = $id;
		}
		$memoLock->releaseMany(array_keys($found));
		
		return [$compute, $found, $held];
	}
	
	/**
	 * Computes $ids by one resolver call (see resolveMany()), their misses
	 * stamped first. A resolver that throws releases every lock of $ids; with
	 * a value kept for errors for every one of them (get(staleIfError:)) those
	 * are answered, else it is rethrown. Either way the failure is remembered
	 * for the keys that have such a value, before the locks go (see
	 * computeOrFallback()): the batches that waited for them wake at the
	 * release and must find it
	 *
	 * @param list<string> $ids
	 * @param array<string, string> $keyOf
	 * @param array<string, ?Stale> $fallbacks
	 * @return array<string, mixed>
	 */
	protected function resolveLocked(
		array $ids,
		array $keyOf,
		array $fallbacks,
		Closure $resolver,
		int $ttl,
		array $tags,
		Policy $policy,
	): array
	{
		if($ids === [])
		{
			return [];
		}
		
		// the misses take their "stamp" now, right before the values are computed
		$this->stampMany($ids);
		$keys = array_intersect_key($keyOf, array_flip($ids));
		// The store computes these misses itself (see computingMisses). A forced refresh is marked as a
		// refresh, because it replaces values.
		$this->computingMisses+= array_fill_keys($ids, $policy->refresh === false);
		
		try
		{
			return $this->resolveMany($keys, $resolver, $ttl, $tags, $policy);
		}
		catch(Throwable $throwable)
		{
			$this->rememberFailureMany(
				array_keys(array_filter(array_intersect_key($fallbacks, array_flip($ids)))),
				$policy->queueLockTtlMs,
			);
			// nothing was written: every lock goes now, not at its TTL
			$this->getMemoLock()
				->releaseMany($ids);
			
			$kept = [];
			foreach($ids as $id)
			{
				if(($fallbacks[$id] ?? null) === null)
				{
					throw $throwable;
				}
				
				$kept[$id] = $fallbacks[$id]->value;
			}
			$this->log($throwable);
			
			return $kept;
		}
		// dropped once the values are written, or the computation failed
		finally
		{
			foreach($ids as $id)
			{
				unset($this->computingMisses[$id]);
			}
		}
	}
	
	/**
	 * Calls the resolver once with the keys of $keys (key by id) and stores
	 * what it answers, as setFromResolver() does per key: a Computed is
	 * unwrapped (its TTL, its tags, save: false), a value stored as a Stale
	 * record with the policy's times; null, save: false and a key it does not
	 * answer store nothing and free their locks at once. The values by id
	 *
	 * @param array<string, string> $keys
	 * @return array<string, mixed>
	 */
	protected function resolveMany(
		array $keys,
		Closure $resolver,
		int $ttl,
		array $tags,
		Policy $policy,
	): array
	{
		$answer = $resolver($this, array_values($keys));
		$answer = is_array($answer) ? $answer : [];
		$values = [];
		$entries = [];
		$free = [];
		foreach($keys as $id => $key)
		{
			// a key the resolver did not answer is a miss: nothing stored
			if(array_key_exists($key, $answer) === false)
			{
				$values[$id] = null;
				$free[] = $id;
				
				continue;
			}
			
			$value = $answer[$key];
			$keyTtl = $ttl;
			$keyTags = $tags;
			$save = true;
			if($value instanceof Computed)
			{
				$keyTtl = $value->ttl ?? $ttl;
				$keyTags = $value->tags ?? $tags;
				$save = $value->save;
				$value = $value->value;
			}
			$values[$id] = $value;
			
			if($save === false || $value === null)
			{
				$free[] = $id;
				
				continue;
			}
			
			[$stored, $storedTtl] = Stale::wrap($value, $keyTtl, $policy->stale, $policy->soft, $policy->staleIfError);
			$entries[$id] = [$key, $stored, $storedTtl, $keyTags];
		}
		
		// nothing written: the locks go now, not at their TTL - the waiters
		// compute instead of waiting
		$this->getMemoLock()
			->releaseMany($free);
		if($entries !== [])
		{
			$this->storeMany($entries);
		}
		
		return $values;
	}
	
	/**
	 * Stamps the misses of $ids right before their values are computed (see
	 * stampMiss()) - one stamp read for them all; a miss stamped already
	 * keeps its stamp
	 *
	 * @param list<string> $ids
	 */
	protected function stampMany(
		array $ids,
	): void
	{
		$read = false;
		$stamp = null;
		foreach($ids as $id)
		{
			if(isset($this->misses[$id]) === false
				|| $this->misses[$id]['stamp'] !== null)
			{
				continue;
			}
			
			if($read === false)
			{
				$stamp = $this->missStamp();
				$read = true;
			}
			$this->misses[$id]['stamp'] = $stamp;
		}
	}
	
	/**
	 * Reads several items by their prefixed ids - by id, what fetch() finds
	 * for each; a store that can reads them in one round trip
	 *
	 * @param list<string> $ids
	 * @return array<string, mixed>
	 */
	protected function fetchMany(
		array $ids,
	): array
	{
		$found = [];
		foreach($ids as $id)
		{
			$found[$id] = $this->fetch($id);
		}
		
		return $found;
	}
	
	/**
	 * Reads $ids for a forced refresh (see forceMiss())
	 *
	 * @param list<string> $ids
	 */
	protected function forceMissMany(
		array $ids,
	): void
	{
		$this->refreshing = true;
		try
		{
			$this->fetchMany($ids);
		}
		finally
		{
			$this->refreshing = false;
		}
	}
	
	/**
	 * Called once the reads of $ids are over (see afterRead())
	 *
	 * @param list<string> $ids
	 */
	protected function afterReadMany(
		array $ids,
	): void
	{
		foreach($ids as $id)
		{
			$this->afterRead($id);
		}
	}
	
	/**
	 * The locks of a batch and their second look in one round trip, for the
	 * MemoLock (see MemoLock::lockMany()) - none here: a store that can
	 * pipeline its reads with the locks says so
	 */
	protected function lockAndLookMany(): ?Closure
	{
		return null;
	}
	
	/**
	 * Stores what a batch computed - by id, [key, value, ttl, tags] each, as
	 * storeComputed() stores one; key => whether it was stored. A store that
	 * can sends the writes in one round trip, with the releases of the locks
	 *
	 * @param array<string, array{0: string, 1: mixed, 2: int, 3: array}> $entries
	 * @return array<string, bool>
	 */
	protected function storeMany(
		array $entries,
	): array
	{
		$stored = [];
		foreach($entries as [$key, $value, $ttl, $tags])
		{
			$stored[$key] = $this->storeComputed($key, $value, $ttl, $tags);
		}
		
		return $stored;
	}
	
	public function releaseActiveLock(
		string $key,
	): bool
	{
		$id = $this->itemId($key);
		// Released without a write, so a set() after this is the caller's own write, not the store's
		// computation (see computingMisses).
		unset($this->computingMisses[$id]);
		
		return $this->getMemoLock()
			->releaseActiveLock($id);
	}
	
	public function renewLock(
		string $key,
	): bool
	{
		$id = $this->itemId($key);
		
		return $this->getMemoLock()
			->renewLock($id);
	}
	
	/**
	 * Computes and stores: the resolver is called as
	 * function(KeyValue $store, string $key) and returns the value - stored
	 * as the call says - or a Computed: its own TTL, its own tags, or nothing
	 * to store (save: false hands the value back, nothing is written and the
	 * lock is freed at once). With the policy's stale time or time kept for
	 * errors the value is stored as a Stale record (Stale::wrap())
	 */
	public function setFromResolver(
		string $key,
		?Closure $resolver,
		int $ttl = 0,
		array $tags = [],
		?Policy $policy = null,
	): mixed
	{
		if($resolver === null)
		{
			return null;
		}
		
		$value = $resolver($this, $key);
		$save = true;
		if($value instanceof Computed)
		{
			$ttl = $value->ttl ?? $ttl;
			$tags = $value->tags ?? $tags;
			$save = $value->save;
			$value = $value->value;
		}
		
		if($save === false || $value === null)
		{
			// nothing written (save: false, or nothing to keep): the lock goes
			// now, not at its TTL - the waiters compute instead of waiting
			$this->releaseActiveLock($key);
		}
		else
		{
			$policy ??= new Policy();
			[$stored, $storedTtl] = Stale::wrap($value, $ttl, $policy->stale, $policy->soft, $policy->staleIfError);
			$this->storeComputed($key, $stored, $storedTtl, $tags);
		}
		
		return $value;
	}
	
	/**
	 * Stores what setFromResolver() computed - a store with tags stores the
	 * tags with it (see Tags)
	 */
	protected function storeComputed(
		string $key,
		mixed $value,
		int $ttl,
		array $tags,
	): bool
	{
		return $this->set($key, $value, $ttl);
	}
	
	/**
	 * Reclaims what a store keeps that nothing needs any more, ahead of its
	 * expiry. The default is a no-op: items carry a TTL and there is no side
	 * index to sweep. The tag-hash store overrides this to prune dangling tag
	 * -> id references; the versioned stores drop the items their rules made
	 * outdated that no read has removed (see RedisVersioned::collectGarbage()).
	 * Defined on every store, not only the Redis ones, so the cache
	 * maintenance cron can call collectGarbage() on whatever store the
	 * persistent tier is configured to: the number of items removed, true
	 * when there is nothing to collect, false on an error.
	 */
	public function collectGarbage(): bool|int
	{
		return true;
	}
	
	/**
	 * Stores $value under $key. set() with a null value removes the item, as
	 * delete() does, and answers what the delete answers (true when an item
	 * was there): null is what a reader gets for a miss, so a stored null
	 * could never be read back - and the value before it must not be served
	 * either
	 */
	abstract public function set(
		string $key,
		mixed $value,
		int $ttl = 0,
	): bool;
}
