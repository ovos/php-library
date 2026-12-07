<?php
declare(strict_types=1);

namespace Ovos\Cache\MemoLock;

use Ovos\ArrayObject;
use Ovos\Invoker;
use Ovos\Cache\MemoLock;
use Ovos\Cache\Prefixer;
use Ovos\Cache\Redis\Functions;
use Ovos\Connection\RedisCommon as Connection;
use Closure;
use Override;
use Redis as RedisClient;
use RedisCluster as RedisClusterClient;
use RedisException;
use RedisClusterException;
use Throwable;

use function bin2hex;
use function hash;
use function hrtime;
use function implode;
use function is_numeric;
use function microtime;
use function random_bytes;
use function max;
use function min;
use function random_int;
use function array_key_exists;
use function array_keys;
use function array_values;
use function is_array;
use function is_int;
use function sprintf;

use const PHP_EOL;

/**
 * Redis
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Redis extends MemoLock
{
	public const string TYPE_LOCK = 'lock';
	public const string TYPE_CHANNEL = 'channel';
	public const string TYPE_FAILED = 'failed';
	
	/**
	 * The fixed start of every release channel's name (see channelName())
	 */
	protected const string CHANNEL_PREFIX = 'memolock:';
	
	// Libraries
	/**
	 * An array of function libraries used by this class
	 */
	public const array LIBRARIES = [
		'memolock' => 'MemoLock.lua',
	];
	
	protected Connection $connection;
	
	protected Connection $queueConnection;
	
	protected Functions $functions;
	
	// queue
	protected int $queueLockTtlMs = 2000;
	
	protected int $queueWaitAttempts = 3;
	
	public function __construct(
		Connection $connection,
		Connection $queueConnection,
		?string $prefix = null,
		?ArrayObject $config = null,
		?object $context = null,
	)
	{
		$this->connection = $connection;
		$this->queueConnection = $queueConnection;
		
		$this->invoker = new Invoker($context ?? $this);
		$this->prefixer = new Prefixer(
			$prefix,
		);
		
		$this->functions = new Functions(
			static::LIBRARIES,
			$connection,
			$prefix,
		);
		
		parent::__construct($config);
	}
	
	public function setQueue(
		ArrayObject $config,
	): static
	{
		if(($enabled = $config->offsetGet('enabled')) !== null)
		{
			$this->queueEnabled = $enabled;
		}
		if(($lockTtlMs = $config->offsetGet('lock_ttl_ms')) !== null)
		{
			$this->queueLockTtlMs = $lockTtlMs;
		}
		if(($waitAttempts = $config->offsetGet('wait_attempts')) !== null)
		{
			$this->queueWaitAttempts = $waitAttempts;
		}
		
		return $this;
	}
	
	public function getClient(): RedisClient|RedisClusterClient|null
	{
		return $this->connection->getClient();
	}
	
	/**
	 * The release channel of a lock: a hash of the prefixed id behind a fixed
	 * prefix. A channel name is seen by every client that may PSUBSCRIBE, in
	 * every database, so it must not carry the id - a session's lock id holds
	 * its session id
	 */
	protected function channelName(
		string $id,
	): string
	{
		return static::CHANNEL_PREFIX
			. hash('sha256', $this->prefixer->prefix(static::TYPE_CHANNEL, $id));
	}
	
	/**
	 * How the debug log names a lock: its id here; a subclass whose ids carry
	 * what must not be written to a file names the lock another way
	 */
	protected function describe(
		string $id,
	): string
	{
		return $id;
	}
	
	/**
	 * Logs a lock call that failed, on the connection's logger; a subclass
	 * whose ids carry what must not reach a log logs another form of it
	 */
	protected function logFailure(
		Throwable $throwable,
	): void
	{
		$this->connection->log($throwable);
	}
	
	#[Override]
	public function getQueueLockTtlMs(): int
	{
		return $this->queueLockTtlMs;
	}
	
	#[Override]
	public function getQueueWaitAttempts(): int
	{
		return $this->queueWaitAttempts;
	}
	
	/**
	 * Takes the free locks of $ids (see MemoLock::lockMany()): with their
	 * look where the store sends both ($lockAndLookMany), else SET NX each -
	 * pipelined on a standalone client, one by one on a cluster (the lock
	 * keys are of different slots)
	 */
	#[Override]
	public function lockMany(
		array $ids,
		?int $queueLockTtlMs = null,
		?Closure $lockAndLookMany = null,
	): array
	{
		if($ids === [])
		{
			return [[], []];
		}
		
		if(($client = $this->getClient()) === null)
		{
			// no server to lock on: computed here, as lockAndQueue() does
			return [$ids, []];
		}
		
		$ttlMs = $queueLockTtlMs ?? $this->queueLockTtlMs;
		$lockKeys = [];
		$lockValues = [];
		foreach($ids as $id)
		{
			$lockKeys[$id] = $this->prefixer
				->prefix(static::TYPE_LOCK, $id);
			$lockValues[$id] = bin2hex(random_bytes(16));
		}
		
		try
		{
			$taken = $this->functions->sendOrClose($client, fn(): array => $lockAndLookMany !== null
				? $lockAndLookMany($lockKeys, $lockValues, $ttlMs)
				: $this->setMany($client, $lockKeys, $lockValues, $ttlMs));
		}
		catch(RedisException|RedisClusterException $exception)
		{
			// a failure to lock must not break the host application: the keys
			// are computed here, unlocked
			$this->logFailure($exception);
			
			return [$ids, []];
		}
		
		$acquired = [];
		$looks = [];
		foreach($ids as $id)
		{
			if((($taken[$id] ?? [false])[0] ?? false) !== true)
			{
				continue;
			}
			
			$this->queueLocks[$id] = $lockValues[$id];
			$acquired[] = $id;
			if($lockAndLookMany !== null)
			{
				$looks[$id] = $taken[$id][1] ?? null;
			}
		}
		
		return [$acquired, $looks];
	}
	
	/**
	 * SET NX of every lock - one pipeline on a standalone client, one by one
	 * on a cluster; by id, whether it was taken
	 *
	 * @param array<string, string> $lockKeys
	 * @param array<string, string> $lockValues
	 * @return array<string, array{0: bool, 1: null}>
	 */
	protected function setMany(
		RedisClient|RedisClusterClient $client,
		array $lockKeys,
		array $lockValues,
		int $ttlMs,
	): array
	{
		$taken = [];
		if($client instanceof RedisClient)
		{
			$pipeline = $client->pipeline();
			foreach($lockKeys as $id => $lockKey)
			{
				$pipeline->set($lockKey, $lockValues[$id], ['NX', 'PX' => $ttlMs]);
			}
			$replies = $pipeline->exec();
			$index = 0;
			foreach($lockKeys as $id => $lockKey)
			{
				$taken[$id] = [($replies[$index] ?? false) === true, null];
				$index++;
			}
			
			return $taken;
		}
		
		foreach($lockKeys as $id => $lockKey)
		{
			$taken[$id] = [(bool)$client->set($lockKey, $lockValues[$id], ['NX', 'PX' => $ttlMs]), null];
		}
		
		return $taken;
	}
	
	/**
	 * Waits for a release of any lock of $ids another process holds (see
	 * MemoLock::waitForAny()): their PTTLs first - a lock gone needs no wait -
	 * then one wait on all of their channels (see awaitRelease()). $heard is
	 * true only when that wait saw a lock go
	 */
	#[Override]
	public function waitForAny(
		array $ids,
		float|int $waitMs,
		?bool &$heard = null,
	): bool
	{
		$heard = false;
		
		if($ids === []
			|| ($client = $this->getClient()) === null
			|| $this->getQueueClient() === null)
		{
			return true;
		}
		
		$lockKeys = [];
		foreach($ids as $id)
		{
			$lockKeys[$id] = $this->prefixer
				->prefix(static::TYPE_LOCK, $id);
		}
		
		try
		{
			$remaining = $this->functions->sendOrClose($client, fn(): array => $this->pttlMany($client, $lockKeys));
		}
		catch(RedisException|RedisClusterException $exception)
		{
			$this->logFailure($exception);
			
			return true;
		}
		
		$held = [];
		foreach($remaining as $id => $remainingMs)
		{
			// gone: no publication will come, nothing to wait for
			if($remainingMs === -2 || $remainingMs === false)
			{
				continue;
			}
			
			$held[$this->channelName($id)] = $lockKeys[$id];
		}
		if($held === [])
		{
			return true;
		}
		
		$heard = $this->awaitRelease($held, $waitMs);
		
		return $heard;
	}
	
	/**
	 * The PTTL of every lock - one pipeline on a standalone client, one by
	 * one on a cluster
	 *
	 * @param array<string, string> $lockKeys
	 * @return array<string, int|false>
	 */
	protected function pttlMany(
		RedisClient|RedisClusterClient $client,
		array $lockKeys,
	): array
	{
		$remaining = [];
		if($client instanceof RedisClient)
		{
			$pipeline = $client->pipeline();
			foreach($lockKeys as $lockKey)
			{
				$pipeline->pttl($lockKey);
			}
			$replies = $pipeline->exec();
			$index = 0;
			foreach($lockKeys as $id => $lockKey)
			{
				$remaining[$id] = $replies[$index] ?? false;
				$index++;
			}
			
			return $remaining;
		}
		
		foreach($lockKeys as $id => $lockKey)
		{
			$remaining[$id] = $client->pttl($lockKey);
		}
		
		return $remaining;
	}
	
	/**
	 * Releases this process's locks of $ids (see MemoLock::releaseMany()):
	 * their releases in one round trip on a standalone client, one by one
	 * otherwise
	 */
	#[Override]
	public function releaseMany(
		array $ids,
	): void
	{
		$calls = [];
		$held = [];
		foreach($ids as $id)
		{
			if(($call = $this->releaseCall($id)) !== null)
			{
				$calls[] = $call;
				$held[] = $id;
			}
		}
		if($calls === [])
		{
			return;
		}
		
		try
		{
			$replies = $this->functions
				->callAll($calls);
		}
		catch(Throwable $throwable)
		{
			// as releaseActiveLock(): the locks expire on their PX TTL anyway
			$this->logFailure($throwable);
			$replies = null;
		}
		
		foreach($held as $index => $id)
		{
			if($replies !== null
				&& ($replies[$index] ?? false) !== false)
			{
				$this->released($id);
				
				continue;
			}
			
			$this->releaseActiveLock($id);
		}
	}
	
	/**
	 * Pub/sub should use a standalone (non-cluster) connection,
	 * a classic PUBLISH is broadcast cluster-wide anyway
	 * Connects on demand - the queue connection is only ever needed
	 * under contention, so it must not cost anything on other requests
	 */
	public function getQueueClient(): ?RedisClient
	{
		$client = $this->queueConnection->getClient();
		if($client === null)
		{
			$this->queueConnection->connect();
			$client = $this->queueConnection->getClient();
		}
		
		return $client;
	}
	
	public function lockAndQueue(
		string $id,
		?Closure $fetcher = null, // no fetcher = lock-only mode
		?Closure $resolver = null,
		?bool $queue = null,
		?int $queueLockTtlMs = null,
		?Closure $lockAndLook = null,
	): mixed
	{
		if(($this->queueEnabled === false && $queue !== true)
			|| ($this->queueEnabled === true && $queue === false)
		)
		{
			// queue disabled globally or explicitly disabled for this call
			return $this->invoker
				->invoke($resolver);
		}
		
		if(($client = $this->getClient()) === null)
		{
			return $this->invoker
				->invoke($resolver);
		}
		
		$lockKey = $this->prefixer
			->prefix(static::TYPE_LOCK, $id);
		$channelName = $this->channelName($id);
		$lockValue = bin2hex(random_bytes(16));
		$queueLockTtlMs = $queueLockTtlMs ?? $this->queueLockTtlMs;
		
		$this->debug('queue: ' . $this->describe($id));
		
		// try to acquire a distributed lock; a Redis failure here must not
		// break the host application - degrade to resolving the value directly
		try
		{
			// with the second look in the same round trip when the store can
			// (a pipeline of SET NX and its read)
			$look = null;
			if($lockAndLook !== null
				&& $fetcher !== null)
			{
				[$lockAcquired, $look] = $this->functions->sendOrClose($client,
					static fn(): array => $lockAndLook($lockKey, $lockValue, $queueLockTtlMs));
			}
			else
			{
				$lockAcquired = $this->functions->sendOrClose($client, static fn(): mixed => $client->set($lockKey, $lockValue, [
					'NX',
					'PX' => $queueLockTtlMs,
				]));
			}
		}
		catch(RedisException|RedisClusterException $exception)
		{
			$this->logFailure($exception);
			
			return $this->invoker->invoke($resolver);
		}
		
		if($lockAcquired)
		{
			$this->debug('lock acquired: ' . $this->describe($id));
			
			// lock acquired, store it internally for releaseActiveLock()
			return $this->lockAcquired(
				$id,
				$lockValue,
				$resolver,
				$fetcher,
				$lockAndLook !== null && $fetcher !== null,
				$look,
			);
		}
		
		if($this->getQueueClient() === null)
		{
			return $this->invoker
				->invoke($resolver);
		}
		
		// lock was not acquired, wait for a publication result from another request
		$waitTimeMs = $waitTimeJitterMs = $queueLockTtlMs;
		$attempt = 0;
		while($attempt < $this->queueWaitAttempts)
		{
			$remainingMs = 0;
			try
			{
				$remainingMs = $this->functions->sendOrClose($client, static fn(): mixed => $client->pttl($lockKey));
			}
			catch(RedisException|RedisClusterException $exception)
			{
				$this->logFailure($exception);
			}
			
			if($remainingMs === -2 || $remainingMs === false)
			{
				// the lock is gone: no publication will come - skip the
				// subscribe and check the value / race for the lock now
				$success = false;
			}
			else
			{
				$success = $this->awaitRelease([$channelName => $lockKey], $waitTimeJitterMs);
			}
			if($success === false)
			{
				// shorten the wait time on the next attempt
				$waitTimeMs/= 2;
				// add jitter to the wait time (0-50%)
				$waitTimeJitterMs = $waitTimeMs
					+ random_int(0, (int)($waitTimeMs * 0.5));
			}
			
			// either we got the message or we timed-out
			
			// check if the result was produced while we were waiting; with
			// no fetcher (lock-only) there is nothing to read, and the waiter
			// races for the lock below like any other - it used to return on
			// the release without the lock, so every waiter ran at once
			if(($result = $this->invoker
				->invoke($fetcher)) !== null)
			{
				return $result;
			}
			
			$lockExists = null;
			try
			{
				// check if the lock still exists
				$lockExists = $this->functions->sendOrClose($client, static fn(): mixed => $client->exists($lockKey));
				if($lockExists === 0)
				{
					// try to acquire a distributed lock
					$lockAcquired = $this->functions->sendOrClose($client, static fn(): mixed => $client->set($lockKey, $lockValue, [
						'NX',
						'PX' => $queueLockTtlMs,
					]));
					
					if($lockAcquired)
					{
						$this->debug('timeout & lock acquired: ' . $this->describe($id));
						
						// lock acquired, store it internally for releaseActiveLock()
						return $this->lockAcquired(
							$id,
							$lockValue,
							$resolver,
							$fetcher,
						);
					}
				}
				else
				{
					$this->debug('lock still exists for: ' . $this->describe($id));
				}
			}
			catch(RedisException|RedisClusterException $exception)
			{
				$this->logFailure($exception);
				
				return $this->invoker->invoke($resolver);
			}
			// if the lock still exists, or we failed to acquire it, loop to wait again
			
			// Only a round without news spends an attempt: the wait ran its whole time with the lock
			// held, or Redis could not say. A round that saw the lock gone and lost it to another
			// waiter waited for nothing: it is free, and each such round means a holder finished, so
			// a queue longer than the attempts is served in turn and nobody runs beside a holder
			$lockGone = $success === true
				|| $remainingMs === -2;
			if($lockGone === false || is_int($lockExists) === false)
			{
				$attempt++;
			}
		}
		
		$this->debug('queue, timeout & returning value: ' . $this->describe($id));
		
		// we tried, time to fetch the data ourselves
		// even if we timed out, we proceed as if we acquired the lock,
		// this allows the process to work and notify other waiters when it's finished
		return $this->lockAcquired(
			$id,
			$lockValue,
			$resolver,
			$fetcher,
		);
	}
	
	/**
	 * Waits until a lock of $lockKeys (keyed by release channel) is gone, at
	 * most $waitMs and never much longer than the longest of them lives at
	 * the last look (a crashed holder never publishes). Subscribes first and
	 * looks at the locks after: a release before the subscription is seen,
	 * one after it is heard. A message only wakes the wait: the locks are
	 * looked at again, and while all are held - by their holder, or by one
	 * that took a lock over - it goes on for what is left of $waitMs. True
	 * when a lock is gone or cannot be looked at, false when the time ran
	 * out. The queue connection is closed after every wait: one that may hold
	 * an unread reply is never used again
	 *
	 * @param array<string, string> $lockKeys
	 */
	protected function awaitRelease(
		array $lockKeys,
		float|int $waitMs,
	): bool
	{
		if(($client = $this->getClient()) === null)
		{
			return true;
		}
		
		$channels = array_keys($lockKeys);
		$endMs = hrtime(true) / 1e6 + $waitMs;
		$released = null;
		$queueClient = null;
		
		try
		{
			while(($leftMs = $endMs - hrtime(true) / 1e6) > 0)
			{
				if(($queueClient = $this->getQueueClient()) === null)
				{
					return false;
				}
				$queueClient->setOption(RedisClient::OPT_READ_TIMEOUT, $leftMs / 1000);
				
				$this->debug('subscribe: ' . implode(', ', $channels));
				
				// an error reply (no Pub/Sub rights) is no subscription
				if(is_array($queueClient->rawCommand('SUBSCRIBE', ...$channels)) === false)
				{
					return false;
				}
				
				// looked at once subscribed: nothing published before is missed
				if(($longestMs = $this->heldFor($client, $lockKeys)) === null)
				{
					return true;
				}
				if(($leftMs = $this->waitLeftMs($endMs, $longestMs)) <= 0)
				{
					break;
				}
				$queueClient->setOption(RedisClient::OPT_READ_TIMEOUT, $leftMs / 1000);
				
				$queueClient->subscribe($channels,
					function(RedisClient $queueClient) use ($client, $lockKeys, $endMs, &$released): void
					{
						// whoever published, only the locks tell a release
						if(($longestMs = $this->heldFor($client, $lockKeys)) === null)
						{
							$released = true;
						}
						else if(($leftMs = $this->waitLeftMs($endMs, $longestMs)) <= 0)
						{
							$released = false;
						}
						else
						{
							$queueClient->setOption(RedisClient::OPT_READ_TIMEOUT, $leftMs / 1000);
							
							return;
						}
						
						// ends the subscription loop with an exception
						$queueClient->close();
					},
				);
				
				// a message came before the subscription's own confirmation,
				// which stays unread: a new connection looks again
				$this->queueConnection->disconnect();
			}
			
			return false;
		}
		// the read timed out, or the callback closed the connection
		catch(RedisException $exception)
		{
			if($released === null)
			{
				$this->debug('timeout: ' . implode(', ', $channels)
					. PHP_EOL . $exception->getMessage(), timeout: true);
			}
			
			return $released ?? false;
		}
		finally
		{
			// subscribed, or holding a reply nobody read: never used again; a
			// client already closed is replaced by the next getQueueClient(),
			// closing it once more would open a connection
			if($queueClient?->isConnected() === true)
			{
				$this->queueConnection->disconnect();
			}
		}
	}
	
	/**
	 * What is left of a wait that ends at $endMs (hrtime milliseconds), and
	 * no later than shortly after the longest lock held expires: its holder
	 * may have crashed and never publish
	 */
	protected function waitLeftMs(
		float $endMs,
		int $longestMs,
	): float
	{
		$nowMs = hrtime(true) / 1e6;
		
		return ($longestMs > 0
			? min($endMs, $nowMs + $longestMs + 25)
			: $endMs) - $nowMs;
	}
	
	/**
	 * How long the longest of the locks still lives: 0 for one without an
	 * expiration, at least 1 for one with (PTTL rounds down and answers 0 in a
	 * lock's last millisecond); null when one of them is gone or they cannot
	 * be looked at - a failure must not block the host application
	 *
	 * @param array<string, string> $lockKeys
	 */
	protected function heldFor(
		RedisClient|RedisClusterClient $client,
		array $lockKeys,
	): ?int
	{
		try
		{
			$remaining = $this->functions->sendOrClose($client, fn(): array => $this->pttlMany($client, $lockKeys));
		}
		catch(RedisException|RedisClusterException $exception)
		{
			$this->logFailure($exception);
			
			return null;
		}
		
		$longestMs = 0;
		foreach($remaining as $remainingMs)
		{
			if($remainingMs === -2 || $remainingMs === false)
			{
				return null;
			}
			
			// -1: no expiration; 0: the lock's last millisecond, which waitLeftMs()
			// must not read as none
			$leftMs = $remainingMs === -1
				? 0
				: max(1, (int)$remainingMs);
			$longestMs = max($longestMs, $leftMs);
		}
		
		return $longestMs;
	}
	
	/**
	 * Waits for a lock (typically held by another request) to be released
	 * WITHOUT acquiring it: subscribes to the lock's channel and returns once
	 * the holder publishes the release, or the lock expires or vanishes
	 * Returns true when the lock is gone (or held by this very request),
	 * false when it still exists after all wait attempts
	 */
	public function waitForRelease(
		string $id,
		?int $queueLockTtlMs = null,
	): bool
	{
		// a lock held by this very request never blocks it
		if(array_key_exists($id, $this->queueLocks))
		{
			return true;
		}
		
		if(($client = $this->getClient()) === null)
		{
			return true;
		}
		
		$lockKey = $this->prefixer
			->prefix(static::TYPE_LOCK, $id);
		$channelName = $this->channelName($id);
		$queueLockTtlMs = $queueLockTtlMs ?? $this->queueLockTtlMs;
		
		$waitTimeMs = $waitTimeJitterMs = $queueLockTtlMs;
		for($attempt = 0; $attempt <= $this->queueWaitAttempts; $attempt++)
		{
			// a redis failure while checking must not block the host application
			try
			{
				$remainingMs = $this->functions->sendOrClose($client, static fn(): mixed => $client->pttl($lockKey));
			}
			catch(RedisException|RedisClusterException $exception)
			{
				$this->logFailure($exception);
				
				return true;
			}
			
			if($remainingMs === -2 || $remainingMs === false)
			{
				// the lock is gone
				return true;
			}
			
			// the last iteration only re-checks the lock, it does not wait again
			if($attempt === $this->queueWaitAttempts)
			{
				break;
			}
			
			$this->debug('wait for release: ' . $this->describe($id));
			
			// true: the wait saw the lock gone, or could not look at it
			if($this->awaitRelease([$channelName => $lockKey], $waitTimeJitterMs) === true)
			{
				return true;
			}
			
			// shorten the wait time on the next attempt
			$waitTimeMs/= 2;
			// add jitter to the wait time (0-50%)
			$waitTimeJitterMs = $waitTimeMs
				+ random_int(0, (int)($waitTimeMs * 0.5));
		}
		
		$this->debug('wait for release timed out: ' . $this->describe($id), timeout: true);
		
		return false;
	}
	
	/**
	 * This function can be used to release a lock acquired by
	 * the get(), for example, when an exception is caught,
	 * and we know that save() won't be called
	 * This will enable other processes to acquire the lock faster
	 */
	public function releaseActiveLock(
		string $id,
	): bool
	{
		$this->debug('release lock: ' . $this->describe($id), true);
		
		if(array_key_exists($id, $this->queueLocks) === false)
		{
			return false;
		}
		
		$lockValue = $this->queueLocks[$id];
		unset($this->queueLocks[$id]);
		
		$lockKey = $this->prefixer
			->prefix(static::TYPE_LOCK, $id);
		$channelName = $this->channelName($id);
		
		// atomically release the lock and notify any waiters using the Lua script;
		// the channel is passed as an ARG (not a KEY) so the call stays single-slot
		// and works on Redis Cluster (see memolock_release_lock_and_publish)
		try
		{
			// repeatable: it deletes the lock only while it still holds this process's token
			$released = (bool)$this->functions
				->callRepeatable('memolock_release_lock_and_publish',
					[$lockKey],
					[$lockValue, $channelName],
			);
			// sent twice: the first run may have released the lock, and the second found it gone. Gone either
			// way (also when it had expired before), so the release is not reported as failed - unless the second
			// run answered an error, whose last error call() leaves as it is
			$released = $released
				|| ($this->functions->wasSentAgain() && $this->functions->getClient()?->getLastError() === null);
		}
		catch(Throwable $throwable)
		{
			// a release failure must not break a request whose write
			// succeeded, whatever threw (a converted warning too); the lock
			// expires on its PX TTL anyway
			$this->logFailure($throwable);
			
			return false;
		}
		
		$this->debug(
			$released
				? 'lock released: ' . $this->describe($id)
				: 'lock release failed: ' . $this->describe($id)
		);
		
		return $released;
	}
	
	/**
	 * The call that releases this process's lock on $id and tells its
	 * waiters, for a caller that sends it with its own write in one round trip
	 * (see RedisVersioned::set()): [function name with its prefix, keys, args]
	 * - this library loaded first; null when no lock is held, or the library
	 * does not load (the caller releases with releaseActiveLock() then). The
	 * lock stays this process's until released() says the call went out
	 *
	 * @return array{0: string, 1: list<string>, 2: list<string>}|null
	 */
	public function releaseCall(
		string $id,
	): ?array
	{
		if(array_key_exists($id, $this->queueLocks) === false)
		{
			return null;
		}
		
		try
		{
			if($this->functions->loadLibraries() === false)
			{
				return null;
			}
		}
		catch(Throwable $throwable)
		{
			// any failure to load leaves the release to releaseActiveLock(),
			// never fails the caller's write
			$this->logFailure($throwable);
			
			return null;
		}
		
		return [
			$this->functions->functionsPrefix('memolock_release_lock_and_publish'),
			[$this->prefixer->prefix(static::TYPE_LOCK, $id)],
			[$this->queueLocks[$id], $this->channelName($id)],
		];
	}
	
	/**
	 * The release releaseCall() handed out went out with the caller's write:
	 * the lock is no longer this process's to release
	 */
	public function released(
		string $id,
	): void
	{
		unset($this->queueLocks[$id]);
		
		$this->debug('lock released with the write: ' . $this->describe($id));
	}
	
	/**
	 * Takes the lock when it is free, without waiting - false as well when
	 * Redis cannot be reached (see MemoLock::tryLock())
	 */
	public function tryLock(
		string $id,
		?int $queueLockTtlMs = null,
	): bool
	{
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		$lockValue = bin2hex(random_bytes(16));
		
		try
		{
			$lockKey = $this->prefixer
				->prefix(static::TYPE_LOCK, $id);
			$lockAcquired = $this->functions->sendOrClose($client, fn(): mixed => $client->set(
				$lockKey,
				$lockValue,
				[
					'NX',
					'PX' => $queueLockTtlMs ?? $this->queueLockTtlMs,
				],
			));
		}
		catch(RedisException|RedisClusterException $exception)
		{
			$this->logFailure($exception);
			
			return false;
		}
		
		if($lockAcquired)
		{
			$this->queueLocks[$id] = $lockValue;
		}
		
		return (bool)$lockAcquired;
	}
	
	/**
	 * Remembers the failure beside the lock, in a key of its own with $ttlMs
	 * to live (see MemoLock::rememberFailure()) - one SET; a Redis that does
	 * not answer remembers nothing
	 */
	#[Override]
	public function rememberFailure(
		string $id,
		int $ttlMs,
	): void
	{
		if(($client = $this->getClient()) === null)
		{
			return;
		}
		
		try
		{
			$failedKey = $this->prefixer
				->prefix(static::TYPE_FAILED, $id);
			$this->functions->sendOrClose($client, static fn(): mixed => $client->set(
				$failedKey,
				sprintf('%.6F', microtime(true)),
				[
					'PX' => max(1, $ttlMs),
				],
			));
		}
		catch(RedisException|RedisClusterException $exception)
		{
			$this->logFailure($exception);
		}
	}
	
	/**
	 * When computing $id last failed (see MemoLock::failedAt()) - one GET
	 */
	#[Override]
	public function failedAt(
		string $id,
	): ?float
	{
		if(($client = $this->getClient()) === null)
		{
			return null;
		}
		
		try
		{
			$failedKey = $this->prefixer
				->prefix(static::TYPE_FAILED, $id);
			$failedAt = $this->functions->sendOrClose($client, static fn(): mixed => $client->get($failedKey));
		}
		catch(RedisException|RedisClusterException $exception)
		{
			$this->logFailure($exception);
			
			return null;
		}
		
		return is_numeric($failedAt)
			? (float)$failedAt
			: null;
	}
	
	/**
	 * Remembers the failure of every id (see MemoLock::rememberFailureMany())
	 * - their SETs in one pipeline on a standalone client, one by one on a
	 * cluster (the keys are of different slots)
	 */
	#[Override]
	public function rememberFailureMany(
		array $ids,
		int $ttlMs,
	): void
	{
		if($ids === []
			|| ($client = $this->getClient()) === null)
		{
			return;
		}
		
		if($client instanceof RedisClient === false)
		{
			parent::rememberFailureMany($ids, $ttlMs);
			
			return;
		}
		
		try
		{
			$failedAt = sprintf('%.6F', microtime(true));
			$pipeline = $client->pipeline();
			foreach($ids as $id)
			{
				$pipeline->set(
					$this->prefixer
						->prefix(static::TYPE_FAILED, $id),
					$failedAt,
					[
						'PX' => max(1, $ttlMs),
					],
				);
			}
			$this->functions->sendOrClose($client, static fn(): mixed => $pipeline->exec());
		}
		catch(RedisException $exception)
		{
			$this->logFailure($exception);
		}
	}
	
	/**
	 * Forgets the failure of $id (see MemoLock::forgetFailure()) - one DEL
	 */
	#[Override]
	public function forgetFailure(
		string $id,
	): void
	{
		if(($client = $this->getClient()) === null)
		{
			return;
		}
		
		try
		{
			$failedKey = $this->prefixer
				->prefix(static::TYPE_FAILED, $id);
			$this->functions->sendOrClose($client, static fn(): mixed => $client->del($failedKey));
		}
		catch(RedisException|RedisClusterException $exception)
		{
			$this->logFailure($exception);
		}
	}
	
	/**
	 * Forgets the failure of every id (see MemoLock::forgetFailureMany()) -
	 * one DEL of all their keys on a standalone client, one each on a cluster
	 * (the keys are of different slots)
	 */
	#[Override]
	public function forgetFailureMany(
		array $ids,
	): void
	{
		if($ids === []
			|| ($client = $this->getClient()) === null)
		{
			return;
		}
		
		if($client instanceof RedisClient === false)
		{
			parent::forgetFailureMany($ids);
			
			return;
		}
		
		$keys = [];
		foreach($ids as $id)
		{
			$keys[] = $this->prefixer
				->prefix(static::TYPE_FAILED, $id);
		}
		
		try
		{
			$this->functions->sendOrClose($client, static fn(): mixed => $client->del($keys));
		}
		catch(RedisException $exception)
		{
			$this->logFailure($exception);
		}
	}
	
	/**
	 * When computing each of $ids last failed (see MemoLock::failedAtMany())
	 * - one MGET on a standalone client, a GET each on a cluster (the keys
	 * are of different slots, and an MGET may not cross slots)
	 */
	#[Override]
	public function failedAtMany(
		array $ids,
	): array
	{
		if($ids === []
			|| ($client = $this->getClient()) === null)
		{
			return [];
		}
		
		if($client instanceof RedisClient === false)
		{
			return parent::failedAtMany($ids);
		}
		
		$ids = array_values($ids);
		$keys = [];
		foreach($ids as $id)
		{
			$keys[] = $this->prefixer
				->prefix(static::TYPE_FAILED, $id);
		}
		
		try
		{
			$replies = $this->functions->sendOrClose($client, static fn(): mixed => $client->mGet($keys));
		}
		catch(RedisException $exception)
		{
			$this->logFailure($exception);
			
			return [];
		}
		
		$failed = [];
		foreach($ids as $index => $id)
		{
			$failedAt = is_array($replies) ? ($replies[$index] ?? false) : false;
			if(is_numeric($failedAt))
			{
				$failed[$id] = (float)$failedAt;
			}
		}
		
		return $failed;
	}
	
	/**
	 * This function should be used for long-running processes
	 * which hold the lock for longer than default lock TTL
	 */
	public function renewLock(
		string $id,
		?int $ttlMs = null,
	): bool
	{
		if(array_key_exists($id, $this->queueLocks) === false)
		{
			return false;
		}
		
		$lockKey = $this->prefixer
			->prefix(self::TYPE_LOCK, $id);
		$lockValue = $this->queueLocks[$id];
		$ttlMs = $ttlMs ?? $this->queueLockTtlMs;
		
		try
		{
			// repeatable: it extends the lock only while it still holds this process's token
			return (bool)$this->functions
				->callRepeatable('memolock_renew_lock',
					[$lockKey],
					[$lockValue, $ttlMs],
			);
		}
		catch(RedisException|RedisClusterException $exception)
		{
			$this->logFailure($exception);
			
			return false;
		}
	}
}
