<?php
declare(strict_types=1);

namespace Tests\Cache\MemoLock;

use Ovos\ArrayObject;
use Ovos\Container\Inject;
use Ovos\Cache\MemoLock\Redis as RedisMemoLock;
use Ovos\Cache\Redis\Functions;
use Ovos\Service\Cache\Persistent;
use Ovos\Test;
use Ovos\Test\Internal;
use Ovos\Test\Parallel;
use Ovos\Test\Cache\Store\MemoLock\Woken;
use Ovos\Test\Cache\Store\TraitRedis;
use Closure;
use ErrorException;
use Override;
use Redis as RedisClient;
use RedisCluster as RedisClusterClient;
use Throwable;

use function bin2hex;
use function hash;
use function hrtime;
use function microtime;
use function random_bytes;
use function sprintf;
use function usleep;

use const DIRECTORY_SEPARATOR;

/**
 * Redis
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Redis extends Test
{
	use TraitRedis;
	
	public const string KEY_ITEM = 'item';
	
	/**
	 * The lifetime of the lock tests/Cache/MemoLock/Redis/Holder.file.php
	 * takes (its LOCK_TTL_MS)
	 */
	public const int HOLDER_LOCK_TTL_MS = 5000;
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	protected ?RedisMemoLock $memoLock = null;
	
	public function __construct()
	{
		if($this->cacheConfig->getPath(['persistent', 'queue', 'enabled']) !== true)
		{
			$this->setDisabled(true,
				sprintf('"queue" is not enabled in cache config.')
			);
			
			return;
		}
		
		$this->memoLock = $this->getMemoLock();
	}
	
	public function disabledCallsResolver(): bool
	{
		$this->memoLock->setQueueEnabled(false);
		
		$called = 0;
		$result = $this->memoLock
			->lockAndQueue(self::KEY_ITEM,
				resolver: function() use (&$called)
				{
					$called++;
					return 'ok';
				},
			);
		
		return $called === 1 && $result === 'ok';
	}
	
	public function releaseActiveLockNoActive(): bool
	{
		return $this->memoLock
			->releaseActiveLock(self::KEY_ITEM) === false;
	}
	
	public function renewLockNoActive(): bool
	{
		return $this->memoLock
			->renewLock(self::KEY_ITEM) === false;
	}
	
	public function acquireAndReleaseLock(): bool
	{
		try
		{
			$this->memoLock
				->lockAndQueue(self::KEY_ITEM,
					resolver: fn() => 'ok',
					queue: true,
				);
			
			$lockKey = $this->memoLock
				->getPrefixer()
				->prefix(RedisMemoLock::TYPE_LOCK, self::KEY_ITEM);
			
			$existsBefore = $this->memoLock->getClient()
				->exists($lockKey) === 1;
			$released = $this->memoLock
				->releaseActiveLock(self::KEY_ITEM);
			$existsAfter = $this->memoLock->getClient()
				->exists($lockKey) === 0;
			
			return $existsBefore && $released && $existsAfter;
		}
		finally
		{
			$this->memoLock->getClient()
				->del(self::KEY_ITEM);
		}
	}
	
	/**
	 * RULE: a release whose call throws anything (a warning the error handler
	 * turned into an ErrorException) answers false - a request whose write
	 * succeeded never fails on its release, the lock goes with its TTL
	 */
	public function aReleaseThatThrowsIsLoggedNotThrown(): bool
	{
		return $this->withThrowingFunctions(
			fn(): bool => $this->memoLock->releaseActiveLock(self::KEY_ITEM) === false,
		);
	}
	
	/**
	 * RULE: a library that throws while loading for a write's own release
	 * hands out no call - the caller writes alone and releases after, its
	 * write never fails on the lock
	 */
	public function aReleaseCallWhoseLibraryThrowsIsNull(): bool
	{
		return $this->withThrowingFunctions(
			fn(): bool => $this->memoLock->releaseCall(self::KEY_ITEM) === null,
		);
	}
	
	/**
	 * Runs $check with the lock on KEY_ITEM held and a Functions that throws
	 * as a converted warning does; a throw out of $check fails it
	 */
	protected function withThrowingFunctions(
		Closure $check,
	): bool
	{
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, self::KEY_ITEM);
		[$functions, $connection] = (fn(): array => [$this->functions, $this->connection])->call($this->memoLock);
		$throwing = new class([], $connection) extends Functions
		{
			#[Override]
			public function loadLibraries(
				bool $replace = false,
			): bool
			{
				throw new ErrorException('is_file(): open_basedir restriction in effect');
			}
			
			#[Override]
			public function call(
				string $function,
				array $keys = [],
				array $args = [],
				bool $readOnly = false,
				bool $long = false,
			): mixed
			{
				throw new ErrorException('is_file(): open_basedir restriction in effect');
			}
		};
		
		try
		{
			$this->memoLock->tryLock(self::KEY_ITEM);
			(fn() => $this->functions = $throwing)->call($this->memoLock);
			
			return $check();
		}
		catch(Throwable)
		{
			return false;
		}
		finally
		{
			(fn() => $this->functions = $functions)->call($this->memoLock);
			// a lock the check left held goes, in this process and on the server
			$this->memoLock->releaseActiveLock(self::KEY_ITEM);
			$this->memoLock->getClient()->del($lockKey);
		}
	}
	
	/**
	 * RULE: a waiter that sees the lock go and finds another waiter holding it lost a race,
	 * not an attempt, however often: it computes once the lock is free, not beside a holder
	 */
	public function aWaiterThatLosesTheLockToAnotherSpendsNoAttempt(): bool
	{
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, self::KEY_ITEM);
		$client = $this->memoLock->getClient();
		$memoLock = $this->wokenLock();
		
		try
		{
			// a lock held by another process, gone after 300ms
			$client->set($lockKey, 'foreign', ['PX' => 300]);
			
			$heldWhenComputed = null;
			$result = $memoLock->lockAndQueue(self::KEY_ITEM,
				fetcher: fn() => null,
				resolver: function() use ($client, $lockKey, &$heldWhenComputed)
				{
					$heldWhenComputed = $client->get($lockKey) === 'foreign';
					
					return 'ok';
				},
				queue: true,
				queueLockTtlMs: 300,
			);
			
			return $result === 'ok'
				&& $memoLock->wakes === Woken::WAKES
				&& $heldWhenComputed === false;
		}
		finally
		{
			$memoLock->releaseActiveLock(self::KEY_ITEM);
			$client->del($lockKey);
		}
	}
	
	/**
	 * RULE: a wait for any of several locks says whether it saw a lock go - not when it ran
	 * out, and not when no lock was held
	 */
	public function aWaitForAnySaysWhetherItSawALockGo(): bool
	{
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, self::KEY_ITEM);
		$client = $this->memoLock->getClient();
		
		try
		{
			$heardFree = true;
			$free = $this->memoLock->waitForAny([self::KEY_ITEM], 100, $heardFree);
			
			$client->set($lockKey, 'foreign', ['PX' => 30000]);
			$heardHeld = true;
			$held = $this->memoLock->waitForAny([self::KEY_ITEM], 100, $heardHeld);
			
			$heardWoken = false;
			$woken = $this->wokenLock()->waitForAny([self::KEY_ITEM], 100, $heardWoken);
			
			return $free === true && $heardFree === false
				&& $held === false && $heardHeld === false
				&& $woken === true && $heardWoken === true;
		}
		finally
		{
			$client->del($lockKey);
		}
	}
	
	public function waitForReleaseWithoutLock(): bool
	{
		return $this->memoLock
			->waitForRelease(self::KEY_ITEM) === true;
	}
	
	public function waitForReleaseOwnLock(): bool
	{
		try
		{
			$this->memoLock
				->lockAndQueue(self::KEY_ITEM,
					resolver: fn() => 'ok',
					queue: true,
				);
			
			// a lock held by this very request never blocks it
			return $this->memoLock
				->waitForRelease(self::KEY_ITEM) === true;
		}
		finally
		{
			$this->memoLock->releaseActiveLock(self::KEY_ITEM);
			$this->memoLock->getClient()->del(self::KEY_ITEM);
		}
	}
	
	public function waitForReleaseForeignLockExpires(): bool
	{
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, self::KEY_ITEM);
		$client = $this->memoLock->getClient();
		
		try
		{
			// a lock held by another process, gone after 300ms
			$client->set($lockKey, 'foreign', ['PX' => 300]);
			
			$start = microtime(true);
			$released = $this->memoLock
				->waitForRelease(self::KEY_ITEM, 300);
			$elapsed = microtime(true) - $start;
			
			return $released === true
				&& $elapsed >= 0.1;
		}
		finally
		{
			$client->del($lockKey);
		}
	}
	
	public function waitForReleaseForeignLockHeld(): bool
	{
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, self::KEY_ITEM);
		$client = $this->memoLock->getClient();
		
		try
		{
			// a lock that outlives every wait attempt
			$client->set($lockKey, 'foreign', ['PX' => 30000]);
			
			return $this->memoLock
				->waitForRelease(self::KEY_ITEM, 100) === false;
		}
		finally
		{
			$client->del($lockKey);
		}
	}
	
	/**
	 * RULE: a message on a lock's release channel only wakes its waiter: the
	 * waiter looks at the lock again and, while another holds it, waits on
	 * within the same time - waitForRelease() returns once the holder
	 * released it, whoever else published.
	 * Falsify: answer a release from the subscription callback of
	 * MemoLock\Redis::awaitRelease() whatever the locks say.
	 */
	public function aStrayMessageDoesNotEndAWaitForRelease(): bool
	{
		$id = 'stray:' . bin2hex(random_bytes(4));
		$process = $this->holder('noisy', $id);
		if($process === null)
		{
			return false;
		}
		
		try
		{
			if($this->waitForFlag($id) === false)
			{
				return false;
			}
			
			$released = $this->memoLock
				->waitForRelease($id, self::HOLDER_LOCK_TTL_MS);
			
			// the holder stores its value before it releases
			return $released === true
				&& $this->memoLock->getClient()->get($this->holderKey('value', $id)) === 'held';
		}
		finally
		{
			Parallel::close($process);
			$this->deleteHolderKeys($id);
		}
	}
	
	/**
	 * RULE: the same for a cache waiter: stray messages neither end its wait
	 * nor let it compute; it returns what the holder stored.
	 * Falsify: answer a release from the subscription callback of
	 * MemoLock\Redis::awaitRelease() whatever the locks say.
	 */
	public function aStrayMessageDoesNotLetACacheWaiterCompute(): bool
	{
		$id = 'stray:' . bin2hex(random_bytes(4));
		$client = $this->memoLock->getClient();
		$valueKey = $this->holderKey('value', $id);
		$process = $this->holder('noisy', $id);
		if($process === null)
		{
			return false;
		}
		
		try
		{
			if($this->waitForFlag($id) === false)
			{
				return false;
			}
			
			$computed = false;
			$result = $this->memoLock->lockAndQueue($id,
				fetcher: static fn(): ?string => ($value = $client->get($valueKey)) === false
					? null
					: $value,
				resolver: function() use (&$computed): string
				{
					$computed = true;
					
					return 'computed';
				},
				queue: true,
				queueLockTtlMs: self::HOLDER_LOCK_TTL_MS,
			);
			
			return $result === 'held'
				&& $computed === false;
		}
		finally
		{
			Parallel::close($process);
			$this->memoLock->releaseActiveLock($id);
			$this->deleteHolderKeys($id);
		}
	}
	
	/**
	 * RULE: a release published after the waiter looked at the lock and
	 * before its subscription is not missed: the wait looks again once
	 * subscribed, and waitForRelease() returns at once instead of after the
	 * lock's lifetime.
	 * Falsify: drop the look after the SUBSCRIBE in
	 * MemoLock\Redis::awaitRelease().
	 */
	public function aReleaseBeforeTheSubscriptionIsNotMissed(): bool
	{
		return $this->releasedBeforeTheSubscription(
			static fn(RedisMemoLock $memoLock, string $id, Closure $fetcher): bool => $memoLock
				->waitForRelease($id, self::HOLDER_LOCK_TTL_MS) === true,
		);
	}
	
	/**
	 * RULE: the same for a cache waiter: it returns the value stored with
	 * the release at once, and computes nothing.
	 * Falsify: drop the look after the SUBSCRIBE in
	 * MemoLock\Redis::awaitRelease().
	 */
	public function aReleaseBeforeTheSubscriptionIsNotMissedByACacheWaiter(): bool
	{
		return $this->releasedBeforeTheSubscription(
			static function(RedisMemoLock $memoLock, string $id, Closure $fetcher): bool
			{
				$computed = false;
				$result = $memoLock->lockAndQueue($id,
					fetcher: $fetcher,
					resolver: function() use (&$computed): string
					{
						$computed = true;
						
						return 'computed';
					},
					queue: true,
					queueLockTtlMs: self::HOLDER_LOCK_TTL_MS,
				);
				$memoLock->releaseActiveLock($id);
				
				return $result === 'held'
					&& $computed === false;
			},
		);
	}
	
	/**
	 * RULE: the same for a batch's wait for any of its locks.
	 * Falsify: drop the look after the SUBSCRIBE in
	 * MemoLock\Redis::awaitRelease().
	 */
	public function aReleaseBeforeTheSubscriptionIsNotMissedByABatch(): bool
	{
		return $this->releasedBeforeTheSubscription(
			static fn(RedisMemoLock $memoLock, string $id, Closure $fetcher): bool => $memoLock
				->waitForAny([$id], self::HOLDER_LOCK_TTL_MS) === true,
		);
	}
	
	/**
	 * RULE: a wait leaves no unread reply on the queue connection: after a
	 * release followed at once by another message, the next command on the
	 * queue client gets its own answer.
	 * Falsify: unsubscribe instead of closing in the subscription callback
	 * of MemoLock\Redis::awaitRelease(), and keep the connection after the
	 * wait.
	 */
	public function aWaitLeavesNoUnreadReplyOnTheQueueConnection(): bool
	{
		$id = 'twice:' . bin2hex(random_bytes(4));
		$process = $this->holder('twice', $id);
		if($process === null)
		{
			return false;
		}
		
		try
		{
			if($this->waitForFlag($id) === false)
			{
				return false;
			}
			
			$released = $this->memoLock
				->waitForRelease($id, self::HOLDER_LOCK_TTL_MS);
			
			return $released === true
				&& $this->memoLock->getQueueClient()?->rawCommand('PING', 'own') === 'own';
		}
		finally
		{
			Parallel::close($process);
			$this->deleteHolderKeys($id);
		}
	}
	
	/**
	 * RULE: a stray message that comes after the waiter subscribed and
	 * looked, before it listens, does not end the wait either: the waiter
	 * looks again on a new connection, and returns once the lock is gone -
	 * here when it expires, unreleased, after 700ms.
	 * Falsify: answer a release in MemoLock\Redis::awaitRelease() as soon
	 * as subscribe() returns.
	 */
	public function aStrayMessageBeforeTheListeningStartsDoesNotEndTheWait(): bool
	{
		$id = 'early:' . bin2hex(random_bytes(4));
		$client = $this->memoLock->getClient();
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, $id);
		
		$published = false;
		$memoLock = $this->hookedMemoLock();
		$memoLock->afterLook = function() use ($client, $id, &$published): void
		{
			$client->publish($this->channel($id), 'stray');
			$published = true;
		};
		
		try
		{
			$client->set($lockKey, 'another request', ['PX' => 700]);
			
			$start = microtime(true);
			$released = $memoLock->waitForRelease($id, self::HOLDER_LOCK_TTL_MS);
			$elapsed = microtime(true) - $start;
			
			// woken at once by the stray message, it would be back in a few ms
			return $released === true
				&& $published === true
				&& $elapsed >= 0.5;
		}
		finally
		{
			$client->del($lockKey);
		}
	}
	
	/**
	 * RULE: a wait that ends at its first look leaves no unread reply on the
	 * queue connection either: the lock released once the waiter subscribed,
	 * its publication not read yet, the next command on the queue client
	 * gets its own answer.
	 * Falsify: in MemoLock\Redis::awaitRelease(), close nothing after a wait
	 * that saw the lock gone.
	 */
	public function aWaitEndedByTheLookLeavesNoUnreadReply(): bool
	{
		$id = 'look:' . bin2hex(random_bytes(4));
		$client = $this->memoLock->getClient();
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, $id);
		
		$published = false;
		$memoLock = $this->hookedMemoLock();
		$memoLock->beforeLook = function() use ($client, $id, $lockKey, &$published): void
		{
			$client->del($lockKey);
			$client->publish($this->channel($id), '1');
			$published = true;
		};
		
		try
		{
			$client->set($lockKey, 'another request', ['PX' => self::HOLDER_LOCK_TTL_MS]);
			
			$released = $memoLock->waitForRelease($id, self::HOLDER_LOCK_TTL_MS);
			
			return $released === true
				&& $published === true
				&& $memoLock->getQueueClient()?->rawCommand('PING', 'own') === 'own';
		}
		finally
		{
			$client->del($lockKey);
		}
	}
	
	/**
	 * RULE: a lock whose look answers PTTL 0 is in its last millisecond, not
	 * one without an expiration: Redis rounds what is left down, and a lock
	 * that expires publishes nothing, so waitForRelease() returns shortly
	 * after the lock went, not at the end of its wait.
	 * Falsify: count a PTTL of 0 as no expiration in
	 * MemoLock\Redis::heldFor().
	 */
	public function aLockInItsLastMillisecondIsWaitedForBriefly(): bool
	{
		return $this->lookedAtInItsLastMillisecond(
			static fn(RedisMemoLock $memoLock, string $id): bool => $memoLock
				->waitForRelease($id, self::HOLDER_LOCK_TTL_MS) === true,
		);
	}
	
	/**
	 * RULE: the same for a cache waiter: it takes the lock its holder left to
	 * expire and computes, shortly after.
	 * Falsify: count a PTTL of 0 as no expiration in
	 * MemoLock\Redis::heldFor().
	 */
	public function aLockInItsLastMillisecondIsWaitedForBrieflyByACacheWaiter(): bool
	{
		return $this->lookedAtInItsLastMillisecond(
			static function(RedisMemoLock $memoLock, string $id): bool
			{
				$result = $memoLock->lockAndQueue($id,
					fetcher: static fn(): ?string => null,
					resolver: static fn(): string => 'computed',
					queue: true,
					queueLockTtlMs: self::HOLDER_LOCK_TTL_MS,
				);
				
				return $result === 'computed';
			},
		);
	}
	
	/**
	 * RULE: the same for a batch's wait for any of its locks: the wait runs
	 * out with the lock, having heard nothing.
	 * Falsify: count a PTTL of 0 as no expiration in
	 * MemoLock\Redis::heldFor().
	 */
	public function aLockInItsLastMillisecondIsWaitedForBrieflyByABatch(): bool
	{
		return $this->lookedAtInItsLastMillisecond(
			static function(RedisMemoLock $memoLock, string $id): bool
			{
				$heard = true;
				$free = $memoLock->waitForAny([$id], self::HOLDER_LOCK_TTL_MS, $heard);
				
				return $free === false
					&& $heard === false;
			},
		);
	}
	
	/**
	 * RULE: a lock without an expiration is waited for until its holder
	 * releases it, however long that takes: here after five stray messages
	 * and a second, and the waiter finds the value stored with the release.
	 * Falsify: count a lock without an expiration as one millisecond left in
	 * MemoLock\Redis::heldFor().
	 */
	public function aLockWithoutAnExpirationIsWaitedForUntilItsRelease(): bool
	{
		$id = 'endless:' . bin2hex(random_bytes(4));
		$client = $this->memoLock->getClient();
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, $id);
		$process = $this->holder('noisy', $id);
		if($process === null)
		{
			return false;
		}
		
		try
		{
			if($this->waitForFlag($id) === false)
			{
				return false;
			}
			
			// the holder's lock loses its expiration before the waiter looks at it
			$persisted = $client->persist($lockKey);
			
			$released = $this->memoLock
				->waitForRelease($id, self::HOLDER_LOCK_TTL_MS);
			
			// the holder stores its value before it releases
			return $persisted === true
				&& $released === true
				&& $client->get($this->holderKey('value', $id)) === 'held';
		}
		finally
		{
			Parallel::close($process);
			$this->deleteHolderKeys($id);
		}
	}
	
	/**
	 * RULE: a lock without an expiration that nobody releases is waited for
	 * the whole wait: a batch's wait of 500 ms runs out after it, having
	 * heard nothing.
	 * Falsify: count a lock without an expiration as one millisecond left in
	 * MemoLock\Redis::heldFor().
	 */
	public function aLockWithoutAnExpirationIsWaitedForTheWholeWait(): bool
	{
		$id = 'kept:' . bin2hex(random_bytes(4));
		$client = $this->memoLock->getClient();
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, $id);
		
		try
		{
			$client->set($lockKey, 'another request');
			
			$heard = true;
			$startedAt = hrtime(true);
			$free = $this->memoLock->waitForAny([$id], 500, $heard);
			$elapsedMs = (hrtime(true) - $startedAt) / 1e6;
			
			// read as a lock in its last millisecond, the wait would end after about 25 ms
			return $free === false
				&& $heard === false
				&& $elapsedMs >= 450;
		}
		finally
		{
			$client->del($lockKey);
		}
	}
	
	/**
	 * Holds a lock as another process would, and releases it - its value
	 * stored first - after $wait looked at the lock and before its wait
	 * subscribes: true when $wait passes and was over well within the
	 * lock's lifetime
	 *
	 * @param Closure(RedisMemoLock, string, Closure): bool $wait
	 */
	protected function releasedBeforeTheSubscription(
		Closure $wait,
	): bool
	{
		$id = 'gap:' . bin2hex(random_bytes(4));
		$client = $this->memoLock->getClient();
		$prefixer = $this->memoLock->getPrefixer();
		$lockKey = $prefixer->prefix(RedisMemoLock::TYPE_LOCK, $id);
		$valueKey = $this->holderKey('value', $id);
		
		$released = false;
		$memoLock = $this->memoLockRunningBeforeTheWait(
			function() use ($client, $id, $lockKey, $valueKey, &$released): void
			{
				$client->set($valueKey, 'held', ['EX' => 30]);
				$client->del($lockKey);
				$client->publish($this->channel($id), '1');
				$released = true;
			},
		);
		$fetcher = static fn(): ?string => ($value = $client->get($valueKey)) === false
			? null
			: $value;
		
		try
		{
			$client->set($lockKey, 'another request', ['PX' => self::HOLDER_LOCK_TTL_MS]);
			
			$start = microtime(true);
			$passed = $wait($memoLock, $id, $fetcher);
			$elapsed = microtime(true) - $start;
			
			// missed, the release would be noticed after the lock's 5 s
			return $passed === true
				&& $released === true
				&& $elapsed < 1.0;
		}
		finally
		{
			$client->del($lockKey, $valueKey);
		}
	}
	
	/**
	 * A MemoLock on the test's configuration that runs $beforeWait once,
	 * right before its first wait subscribes - after the caller looked at
	 * the lock
	 */
	protected function memoLockRunningBeforeTheWait(
		Closure $beforeWait,
	): RedisMemoLock
	{
		$memoLock = $this->hookedMemoLock();
		$memoLock->beforeWait = $beforeWait;
		
		return $memoLock;
	}
	
	/**
	 * A MemoLock on the test's configuration whose first waits say at once that a lock went,
	 * more often than it has wait attempts
	 */
	protected function wokenLock(): Woken
	{
		$persistent = $this->container
			->getClass(Persistent::class, parameters: [
				'config' => $this->cacheConfig,
			]);
		
		return new Woken(
			$persistent->getConnection(),
			$persistent->getQueueConnection(),
			$this->cacheConfig->prefix,
			$this->cacheConfig->persistent,
			$this,
		);
	}
	
	/**
	 * A MemoLock on the test's configuration with three hooks, each run once:
	 * $beforeWait right before its first wait subscribes, $beforeLook and
	 * $afterLook right before and after its first look at the locks once
	 * subscribed
	 */
	protected function hookedMemoLock(): RedisMemoLock
	{
		$persistent = $this->container
			->getClass(Persistent::class, parameters: [
				'config' => $this->cacheConfig,
			]);
		
		return new class(
			$persistent->getConnection(),
			$persistent->getQueueConnection(),
			$this->cacheConfig->prefix,
			$this->cacheConfig->persistent,
			$this,
		) extends RedisMemoLock
		{
			public ?Closure $beforeWait = null;
			
			public ?Closure $beforeLook = null;
			
			public ?Closure $afterLook = null;
			
			#[Override]
			protected function awaitRelease(
				array $lockKeys,
				float|int $waitMs,
			): bool
			{
				if(($beforeWait = $this->beforeWait) !== null)
				{
					$this->beforeWait = null;
					$beforeWait();
				}
				
				return parent::awaitRelease($lockKeys, $waitMs);
			}
			
			#[Override]
			protected function heldFor(
				RedisClient|RedisClusterClient $client,
				array $lockKeys,
			): ?int
			{
				if(($beforeLook = $this->beforeLook) !== null)
				{
					$this->beforeLook = null;
					$beforeLook();
				}
				
				$longestMs = parent::heldFor($client, $lockKeys);
				if(($afterLook = $this->afterLook) !== null)
				{
					$this->afterLook = null;
					$afterLook();
				}
				
				return $longestMs;
			}
		};
	}
	
	/**
	 * Holds a lock as another process would, for 5 s, and has $wait look at
	 * it in its last millisecond: the first look from within a wait answers
	 * PTTL 0, and the lock is gone right after, unreleased. True when $wait
	 * passes, the look was made, and the wait was over well within its 5 s
	 *
	 * @param Closure(RedisMemoLock, string): bool $wait
	 */
	protected function lookedAtInItsLastMillisecond(
		Closure $wait,
	): bool
	{
		$id = 'last:' . bin2hex(random_bytes(4));
		$client = $this->memoLock->getClient();
		$lockKey = $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_LOCK, $id);
		$memoLock = $this->lastMillisecondLock();
		
		try
		{
			$client->set($lockKey, 'another request', ['PX' => self::HOLDER_LOCK_TTL_MS]);
			
			$startedAt = hrtime(true);
			$passed = $wait($memoLock, $id);
			$elapsedMs = (hrtime(true) - $startedAt) / 1e6;
			
			// read as a lock without an expiration, the wait would run its 5 s
			return $passed === true
				&& $memoLock->lastMillisecond === false
				&& $elapsedMs < 1000;
		}
		finally
		{
			$memoLock->releaseActiveLock($id);
			$client->del($lockKey);
		}
	}
	
	/**
	 * A MemoLock on the test's configuration whose first look at the locks
	 * from within a wait finds them as Redis does in their last millisecond:
	 * PTTL 0, and each lock gone right after
	 */
	protected function lastMillisecondLock(): RedisMemoLock
	{
		$persistent = $this->container
			->getClass(Persistent::class, parameters: [
				'config' => $this->cacheConfig,
			]);
		
		return new class(
			$persistent->getConnection(),
			$persistent->getQueueConnection(),
			$this->cacheConfig->prefix,
			$this->cacheConfig->persistent,
			$this,
		) extends RedisMemoLock
		{
			public bool $lastMillisecond = true;
			
			protected bool $waiting = false;
			
			#[Override]
			protected function awaitRelease(
				array $lockKeys,
				float|int $waitMs,
			): bool
			{
				$this->waiting = true;
				try
				{
					return parent::awaitRelease($lockKeys, $waitMs);
				}
				finally
				{
					$this->waiting = false;
				}
			}
			
			#[Override]
			protected function pttlMany(
				RedisClient|RedisClusterClient $client,
				array $lockKeys,
			): array
			{
				$remaining = parent::pttlMany($client, $lockKeys);
				if($this->waiting === false
					|| $this->lastMillisecond === false)
				{
					return $remaining;
				}
				
				// what is left rounds down to 0 ms, and the lock expires after the look
				$this->lastMillisecond = false;
				foreach($lockKeys as $id => $lockKey)
				{
					$client->del($lockKey);
					$remaining[$id] = 0;
				}
				
				return $remaining;
			}
		};
	}
	
	/**
	 * Starts tests/Cache/MemoLock/Redis/Holder.file.php in $mode on the
	 * lock $id, null when it could not start
	 *
	 * @return resource|null
	 */
	protected function holder(
		string $mode,
		string $id,
	): mixed
	{
		$phpBinary = $this->config->getPath(['cli', 'executable']) ?? 'php';
		
		return Parallel::spawn(sprintf('%s %s %s %s', $phpBinary,
			__DIR__
			. DIRECTORY_SEPARATOR . 'Redis'
			. DIRECTORY_SEPARATOR . 'Holder.file.php',
			$mode,
			$id,
		));
	}
	
	/**
	 * Waits until the holder process holds its lock, at most ten seconds
	 */
	protected function waitForFlag(
		string $id,
	): bool
	{
		$client = $this->memoLock->getClient();
		for($attempt = 0; $attempt < 200; $attempt++)
		{
			if((int)$client->exists($this->holderKey('flag', $id)) === 1)
			{
				return true;
			}
			usleep(50000);
		}
		
		return false;
	}
	
	/**
	 * A key the holder process raises for the test, by name and lock id
	 * (Holder.file.php builds the same)
	 */
	protected function holderKey(
		string $name,
		string $id,
	): string
	{
		return $this->memoLock
			->getPrefixer()
			->prefix($name, $id);
	}
	
	/**
	 * The documented release channel of a lock: a hash of its prefixed id
	 */
	protected function channel(
		string $id,
	): string
	{
		return 'memolock:' . hash('sha256', $this->memoLock
			->getPrefixer()
			->prefix(RedisMemoLock::TYPE_CHANNEL, $id));
	}
	
	protected function deleteHolderKeys(
		string $id,
	): void
	{
		$this->memoLock->getClient()->del(
			$this->holderKey('flag', $id),
			$this->holderKey('value', $id),
			$this->memoLock->getPrefixer()->prefix(RedisMemoLock::TYPE_LOCK, $id),
		);
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
	{
	}
	
	/**
	 * Called by the runner after all test methods have been invoked
	 */
	#[Internal]
	#[Override]
	public function deconstruct(): void
	{
	}
}
