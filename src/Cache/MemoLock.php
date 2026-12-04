<?php
declare(strict_types=1);

namespace Ovos\Cache;

use Ovos\ArrayObject;
use Ovos\Client;
use Ovos\Invoker;
use Closure;
use DateTime;
use Exception;
use Throwable;

use function date;
use function file_put_contents;
use function sprintf;
use function substr;
use function bin2hex;
use function random_bytes;

use const LOGS_DIR;

/**
 * MemoLock
 *
 * @author Marcin Gil <mg@ovos.at>
 */
abstract class MemoLock
{
	protected Invoker $invoker;
	protected Prefixer $prefixer;
	
	// queue
	protected bool $queueEnabled = true;
	
	// queue debug
	protected bool $debugEnabled = false;
	protected bool $debugTimeouts = false;
	protected string $debugFilename = 'memolock_debug';
	
	/**
	 * An array of unique values for any active locks,
	 * indexed by the prefixed cache id
	 */
	protected array $queueLocks = [];
	
	public function __construct(
		?ArrayObject $config = null,
	)
	{
		$this->configure($config);
	}
	
	public function configure(?ArrayObject $config = null): static
	{
		if($config === null)
		{
			return $this;
		}
		
		if(($queue = $config->offsetGet('queue')) !== null)
		{
			$this->setQueue($queue);
			
			if(($debug = $queue->offsetGet('debug')) !== null)
			{
				$this->setDebug($debug);
			}
		}
		
		return $this;
	}
	
	abstract public function setQueue(
		ArrayObject $config,
	): static;
	
	public function setDebug(
		ArrayObject $config,
	): static
	{
		if(($enabled = $config->offsetGet('enabled')) !== null)
		{
			$this->debugEnabled = $enabled;
		}
		if(($timeouts = $config->offsetGet('timeouts')) !== null)
		{
			$this->debugTimeouts = $timeouts;
		}
		if(($filename = $config->offsetGet('filename')) !== null)
		{
			$this->debugFilename = $filename;
		}
		
		return $this;
	}
	
	public function setQueueEnabled(
		bool $enabled,
	): static
	{
		$this->queueEnabled = $enabled;
		
		return $this;
	}
	
	public function isQueueEnabled(): bool
	{
		return $this->queueEnabled;
	}
	
	public function setDebugEnabled(
		bool $enabled,
	): static
	{
		$this->debugEnabled = $enabled;
		
		return $this;
	}
	
	public function isDebugEnabled(): bool
	{
		return $this->debugEnabled;
	}
	
	public function getPrefixer(): Prefixer
	{
		return $this->prefixer;
	}
	
	/**
	 * $lockAndLook takes the lock and makes the second look in one round
	 * trip - fn(string $lockKey, string $lockValue, int $ttlMs):
	 * array{0: bool, 1: mixed}, whether the lock was taken and, when it was,
	 * what the look found; the first attempt uses it instead of a plain lock
	 * and the $fetcher (a store that can pipeline its read with the lock)
	 */
	abstract public function lockAndQueue(
		string $id,
		?Closure $fetcher = null,
		?Closure $resolver = null,
		?bool $queue = null,
		?int $queueLockTtlMs = null,
		?Closure $lockAndLook = null,
	): mixed;
	
	abstract public function releaseActiveLock(
		string $id,
	): bool;
	
	abstract public function renewLock(
		string $id,
	): bool;
	
	/**
	 * Whether a call waits for a computation in flight: the queue's setting,
	 * unless the call says otherwise (get(queue:))
	 */
	public function queues(
		?bool $queue = null,
	): bool
	{
		return $queue ?? $this->queueEnabled;
	}
	
	/**
	 * The lock's TTL a call takes when it names none
	 * Unit: milliseconds
	 */
	abstract public function getQueueLockTtlMs(): int;
	
	/**
	 * How many times a batch waits for the keys another process computes
	 * before it computes them itself (see KeyValue::getMany())
	 */
	public function getQueueWaitAttempts(): int
	{
		return 3;
	}
	
	/**
	 * Takes the locks of $ids that are free, without waiting - in one round
	 * trip where the store can: $lockAndLookMany takes them and makes their
	 * second look with them, fn(array<string, string> $lockKeys,
	 * array<string, string> $lockValues, int $ttlMs): array<string,
	 * array{0: bool, 1: mixed}> (both by id: whether the lock was taken, what
	 * the look found). The ids locked - this process's to release - and, by
	 * id, what a look made with the lock found; an id without a look was
	 * locked without one. A lock that cannot be tried (the server
	 * unreachable) is answered as taken, unrecorded: the caller computes, as
	 * lockAndQueue() does then
	 *
	 * @param list<string> $ids
	 * @return array{0: list<string>, 1: array<string, mixed>}
	 */
	abstract public function lockMany(
		array $ids,
		?int $queueLockTtlMs = null,
		?Closure $lockAndLookMany = null,
	): array;
	
	/**
	 * Waits until a lock of $ids that another process holds is released, at
	 * most $waitMs - and never much longer than such a lock can live (a
	 * crashed holder never publishes). Whether one was released, or none is
	 * held any more. $heard: whether the wait saw a lock go that was held
	 * when it began - such a round the caller does not count as an attempt;
	 * false where no lock was held, the time ran out, or the locks are polled
	 *
	 * @param list<string> $ids
	 */
	abstract public function waitForAny(
		array $ids,
		float|int $waitMs,
		?bool &$heard = null,
	): bool;
	
	/**
	 * Releases this process's locks of $ids, telling their waiters - in one
	 * round trip where it can; an id it does not hold is skipped
	 *
	 * @param list<string> $ids
	 */
	abstract public function releaseMany(
		array $ids,
	): void;
	
	/**
	 * Takes the lock when it is free, without waiting: true when this
	 * process holds it now (release it with releaseActiveLock()), false when
	 * another holds it. Elects the one process that refreshes a stale value
	 * (KeyValue::get(stale:)) while the others serve it; nobody waits, so a
	 * queue switched off does not change it
	 */
	abstract public function tryLock(
		string $id,
		?int $queueLockTtlMs = null,
	): bool;
	
	/**
	 * Remembers for $ttlMs that computing $id failed just now, for every
	 * process to read (failedAt()): the store's note that a value kept for
	 * errors (KeyValue::get(staleIfError:)) could not be computed, so the
	 * processes that waited for the computation, and the reads after it, serve
	 * the kept value without computing again. Written before the lock is
	 * released, so a waiter that wakes finds it. Nothing to remember it in:
	 * a no-op, and every read computes as before
	 */
	public function rememberFailure(
		string $id,
		int $ttlMs,
	): void
	{
	}
	
	/**
	 * When computing $id last failed (microtime), as rememberFailure() left
	 * it - null: nothing remembered, or it cannot be read
	 */
	public function failedAt(
		string $id,
	): ?float
	{
		return null;
	}
	
	/**
	 * Remembers for $ttlMs that computing each of $ids failed just now (see
	 * rememberFailure()): the keys of a batch whose one computation threw
	 * (KeyValue::getMany(staleIfError:)) - in one round trip where the store
	 * can; here one by one
	 *
	 * @param list<string> $ids
	 */
	public function rememberFailureMany(
		array $ids,
		int $ttlMs,
	): void
	{
		foreach($ids as $id)
		{
			$this->rememberFailure($id, $ttlMs);
		}
	}
	
	/**
	 * When computing each of $ids last failed (see failedAt()), by id - an id
	 * with nothing remembered is left out. One look for a batch, in one round
	 * trip where the store can; here one by one, so a MemoLock that remembers
	 * nothing answers []
	 *
	 * @param list<string> $ids
	 * @return array<string, float>
	 */
	public function failedAtMany(
		array $ids,
	): array
	{
		$failed = [];
		foreach($ids as $id)
		{
			if(($failedAt = $this->failedAt($id)) !== null)
			{
				$failed[$id] = $failedAt;
			}
		}
		
		return $failed;
	}
	
	/**
	 * Forgets the failure remembered for $id (see rememberFailure()): an
	 * attempt after it succeeded. A value it stored makes the failure stop
	 * counting anyway; one it did not store (null, save: false) would
	 * otherwise leave the kept value served until the next attempt, though the
	 * origin answers. Nothing to forget it in: a no-op
	 */
	public function forgetFailure(
		string $id,
	): void
	{
	}
	
	/**
	 * forgetFailure() for each of $ids - in one round trip where the store
	 * can; here one by one
	 *
	 * @param list<string> $ids
	 */
	public function forgetFailureMany(
		array $ids,
	): void
	{
		foreach($ids as $id)
		{
			$this->forgetFailure($id);
		}
	}
	
	/**
	 * The lock is this process's: it computes - unless the value landed
	 * meanwhile (double-checked locking). A process whose miss came just
	 * before the holder wrote and released, and whose subscription missed the
	 * publication, takes the free lock next; without the second look it
	 * computes the value again (the lock orders the computing, not the
	 * reading - Benchmarks\Cache\Store\MemoLock\RedisCluster counted two
	 * resolutions). One read more, for the holder only - made with the lock,
	 * in its round trip, when the store could ($looked: $look is what it
	 * found); a lock-only call (no fetcher) computes as before
	 */
	protected function lockAcquired(
		string $id,
		string $lockValue,
		?Closure $resolver = null,
		?Closure $fetcher = null,
		bool $looked = false,
		mixed $look = null,
	): mixed
	{
		$this->queueLocks[$id] = $lockValue;
		
		// inside the try: a fetcher that throws releases the lock at once, not at
		// its TTL (the waiters would stall until then)
		try
		{
			// the second look: the value may have landed between this process's
			// miss and its lock - the holder wrote and released just before, and
			// its publication came before our subscription; computing now would
			// duplicate the work the lock exists to save
			$result = $looked
				? $look
				: ($fetcher === null ? null : $this->invoker->invoke($fetcher));
			if($result !== null)
			{
				// released, so the waiters are told (and read it)
				$this->releaseActiveLock($id);
				
				return $result;
			}
			
			return $this->invoker
				->invoke($resolver);
		}
		catch(Throwable $throwable)
		{
			$this->releaseActiveLock($id);
			
			throw $throwable;
		}
	}
	
	public function debug(
		string $message,
		bool $trace = false,
		bool $timeout = false,
	): static
	{
		if($this->debugEnabled === false
			&& ($this->debugTimeouts === true
				&& $timeout === true) === false
		)
		{
			return $this;
		}
		
		$filename = sprintf('%s_%s.txt',
			$this->debugFilename,
			date('Y_m_d'),
		);
		
		static $requestId = null;
		if($requestId === null)
		{
			$requestId = substr(bin2hex(
				random_bytes(4)
			), 0, 8);
		}
		
		$message = sprintf(
			'%s [%s] %s: %s' . PHP_EOL,
			Client::getIp(),
			$requestId,
			(new DateTime)->format('Y-m-d H:i:s.u'),
			$message,
		);
		
		if($trace)
		{
			$backtrace = new Exception;
			$message.= $backtrace->getTraceAsString() . PHP_EOL;
		}
		
		file_put_contents(LOGS_DIR . $filename,
			$message
		, FILE_APPEND);
		
		return $this;
	}
}
