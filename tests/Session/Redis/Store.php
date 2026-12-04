<?php
declare(strict_types=1);

namespace Tests\Session\Redis;

use Ovos\ArrayObject;
use Ovos\Cache\MemoLock\Redis as MemoLock;
use Ovos\Cache\Redis\Functions;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Exception;
use Ovos\Session\Redis\Store as SessionStore;
use Ovos\Session\Storable;
use Ovos\Test;
use Ovos\Test\Exception\SkipException;
use Ovos\Test\Internal;
use Closure;
use JsonSerializable;
use Override;
use Redis as RedisClient;
use RedisException;
use Throwable;

use function Ovos\container;

use function array_fill;
use function array_filter;
use function bin2hex;
use function count;
use function date;
use function file_get_contents;
use function hash;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function microtime;
use function random_bytes;
use function str_contains;
use function substr;
use function time;
use function unlink;
use function usleep;

use const INF;
use const LOGS_DIR;
use const NAN;
use const PHP_FLOAT_MAX;
use const PHP_INT_MAX;

/**
 * A Storable that holds another value, a box of its own kind included
 */
class StoreBox implements Storable
{
	public function __construct(
		public mixed $inner = null,
	)
	{
	}
	
	public function toSession(): array
	{
		return [
			'inner' => $this->inner,
		];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		return new static($data['inner'] ?? null);
	}
}

/**
 * A Storable whose fields hold the object itself
 */
class StoreSelfish implements Storable
{
	public function toSession(): array
	{
		return [
			'self' => $this,
		];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		return new static;
	}
}

/**
 * A JsonSerializable whose form is a new one of its kind, without end
 */
class StoreEndless implements JsonSerializable
{
	public function jsonSerialize(): mixed
	{
		return new static;
	}
}

/**
 * Store
 *
 * The Redis side of the json session driven directly, with explicit ids:
 * one store object serves several ids, each operation answers what it did,
 * an ended id answers every write as dropped, and rename(), copy() and
 * end() work between the ids they are given. The handler's semantics are
 * covered by tests/Session/Handler/RedisJson. Self-disables when redis or
 * the RedisJSON module is unavailable.
 */
class Store extends Test
{
	public const string PREFIX = 'tests:sessions:redis:store';
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	protected ?Connection $connection = null;
	
	protected ?Connection $queueConnection = null;
	
	protected ?ArrayObject $connectionConfig = null;
	
	/**
	 * @var SessionStore[]
	 */
	protected array $stores = [];
	
	public function __construct()
	{
		$connectionConfig = $this->config
			->getPath(['connections', 'redis']);
		if($connectionConfig === null)
		{
			$this->setDisabled(true,
				'"connections.redis" config is missing.');
			
			return;
		}
		
		$connection = new Connection($connectionConfig);
		if($connection->connect() === false)
		{
			$this->setDisabled(true,
				'redis is not available.');
			
			return;
		}
		
		// the store requires the RedisJSON module
		try
		{
			$client = $connection->getClient();
			$probe = $client->rawCommand('JSON.SET',
				self::PREFIX . ':probe', '$', '{}');
			if($probe === false)
			{
				$this->setDisabled(true,
					'RedisJSON module is not available.');
				
				return;
			}
			$client->del(self::PREFIX . ':probe');
		}
		catch(RedisException)
		{
			$this->setDisabled(true,
				'RedisJSON module is not available.');
			
			return;
		}
		
		$this->connection = $connection;
		$this->queueConnection = new Connection($connectionConfig);
		$this->connectionConfig = $connectionConfig;
	}
	
	/**
	 * A store under the test prefix, its locks released by finalize()
	 */
	protected function store(
		int $lifetime = 60,
		int $lockTtlMs = 3000,
		int $waitAttempts = 3,
		?Connection $connection = null,
	): SessionStore
	{
		$store = new SessionStore(
			$connection ?? $this->connection,
			$this->queueConnection,
			self::PREFIX,
			new ArrayObject([
				'lifetime' => $lifetime,
				'lock' => [
					'enabled' => true,
					'lock_ttl_ms' => $lockTtlMs,
					'wait_attempts' => $waitAttempts,
				],
			]),
		);
		
		$this->stores[] = $store;
		
		return $store;
	}
	
	/**
	 * A store whose lock waits run $beforeWait once, right before the first
	 * wait subscribes - after the call was refused. Its locks live 5 s
	 */
	protected function storeRunningBeforeTheWait(
		Closure $beforeWait,
	): SessionStore
	{
		$config = new ArrayObject([
			'lifetime' => 60,
			'lock' => [
				'enabled' => true,
				'lock_ttl_ms' => 5000,
				'wait_attempts' => 3,
			],
		]);
		
		$memoLock = new class(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			new ArrayObject(['queue' => $config->offsetGet('lock')]),
		) extends MemoLock
		{
			public ?Closure $beforeWait = null;
			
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
		};
		$memoLock->beforeWait = $beforeWait;
		
		$store = new class(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			$config,
		) extends SessionStore
		{
			public function useMemoLock(
				MemoLock $memoLock,
			): static
			{
				$this->memoLock = $memoLock;
				
				return $this;
			}
		};
		
		$this->stores[] = $store;
		
		return $store->useMemoLock($memoLock);
	}
	
	/**
	 * A store that sends values nested deeper than RedisJSON keeps, for the
	 * server's own answer to them
	 */
	protected function unguardedStore(): SessionStore
	{
		$store = new class(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			new ArrayObject([
				'lifetime' => 60,
			]),
		) extends SessionStore
		{
			protected const int DEPTH_LIMIT = 1000;
		};
		
		$this->stores[] = $store;
		
		return $store;
	}
	
	/**
	 * A connection of its own to the test server, for a rule that holds the
	 * server or fills its memory: skips the rule unless
	 * TESTS[EXCLUSIVE_SERVERS] allows it
	 */
	protected function exclusiveAdmin(): Connection
	{
		if($this->config->getPath(['tests_options', 'exclusive_servers']) !== true)
		{
			throw new SkipException('holds the server or fills its memory: set TESTS[EXCLUSIVE_SERVERS] = yes'
				. ' in ci/.env, only for a server nobody else uses');
		}
		
		$admin = new Connection($this->connectionConfig);
		if($admin->connect() === false)
		{
			throw new SkipException('redis is not available.');
		}
		
		return $admin;
	}
	
	/**
	 * A value of $containers maps, one inside the other
	 */
	protected function nested(
		int $containers,
	): array
	{
		$value = ['d' => 0];
		for($level = 1; $level < $containers; $level++)
		{
			$value = ['d' => $value];
		}
		
		return $value;
	}
	
	/**
	 * $containers boxes, one inside the other
	 */
	protected function boxes(
		int $containers,
	): StoreBox
	{
		$value = new StoreBox(0);
		for($level = 1; $level < $containers; $level++)
		{
			$value = new StoreBox($value);
		}
		
		return $value;
	}
	
	/**
	 * Runs each call and collects the message of every Exception it throws
	 *
	 * @param list<Closure> $calls
	 * @return list<string>
	 */
	protected function thrown(
		array $calls,
	): array
	{
		$messages = [];
		foreach($calls as $call)
		{
			try
			{
				$call();
			}
			catch(Exception $exception)
			{
				$messages[] = $exception->getMessage();
			}
		}
		
		return $messages;
	}
	
	/**
	 * How many of $messages contain $part
	 */
	protected function containing(
		array $messages,
		string $part,
	): int
	{
		return count(array_filter($messages,
			static fn(string $message): bool => str_contains($message, $part)));
	}
	
	/**
	 * A store whose connection never has a client: Redis cannot be reached
	 */
	protected function unreachableStore(): SessionStore
	{
		$connection = new class($this->connectionConfig) extends Connection
		{
			#[Override]
			public function getClient(): ?RedisClient
			{
				return null;
			}
		};
		
		return new SessionStore(
			$connection,
			$connection,
			self::PREFIX,
			new ArrayObject([
				'lifetime' => 60,
			]),
		);
	}
	
	protected function id(): string
	{
		return bin2hex(random_bytes(16));
	}
	
	/**
	 * The text of today's log file of a base name in LOGS_DIR, which is
	 * deleted; '' when there is none
	 */
	protected function takeLog(
		string $filename,
	): string
	{
		$file = LOGS_DIR . $filename . '_' . date('Y_m_d') . '.txt';
		if(is_file($file) === false)
		{
			return '';
		}
		
		$log = (string)file_get_contents($file);
		unlink($file);
		
		return $log;
	}
	
	/**
	 * The activity sorted set end() is given
	 */
	protected function activityKey(): string
	{
		return self::PREFIX . ':activity';
	}
	
	/**
	 * A key of an id after the documented layout: the document, or one of
	 * its satellites ("retired", a value lock "<path>:lock")
	 */
	protected function key(
		string $sessionId,
		string ...$suffixes,
	): string
	{
		return implode(':', [self::PREFIX, $sessionId, ...$suffixes]);
	}
	
	protected function exists(
		string $key,
	): bool
	{
		return (int)$this->connection->getClient()->exists($key) === 1;
	}
	
	/**
	 * RULE: one store reads and writes two ids side by side, each under its
	 * own document, and every read answers for the id it is given.
	 * Falsify: build the document key without the session id.
	 */
	public function twoIdsOnOneStoreStayApart(): bool
	{
		$store = $this->store();
		$first = $this->id();
		$second = $this->id();
		
		$written = $store->set($first, ['basket', 'v'], 1) === true
			&& $store->set($second, ['basket', 'v'], 2) === true;
		
		return $written === true
			&& $store->get($first, ['basket', 'v']) === 1
			&& $store->get($second, ['basket', 'v']) === 2
			&& $store->read($second, ['basket']) === ['v' => 2]
			&& $store->getMany($first, [['basket', 'v'], ['nothing']]) === ['basket.v' => 1, 'nothing' => null]
			&& $store->type($first, ['basket']) === 'object'
			&& $store->type($first, ['basket', 'v']) === 'integer'
			&& $store->type($first, ['nothing']) === null
			&& $store->has($second, ['basket', 'v']) === true
			&& $store->has($second, ['nothing']) === false
			&& $store->exists($first) === true
			&& $store->exists($this->id()) === false;
	}
	
	/**
	 * RULE: increment() answers the new value, append() the length it
	 * kept, remove() that it went through - for the id each is given.
	 * Falsify: answer null from increment() for a value that is there.
	 */
	public function writesAnswerWhatTheyDid(): bool
	{
		$store = $this->store();
		$first = $this->id();
		$second = $this->id();
		
		return $store->increment($first, ['n'], 2) === 2
			&& $store->increment($first, ['n']) === 3
			&& $store->increment($second, ['n'], 1.5) === 1.5
			&& $store->append($first, ['log'], 'a', 2) === 1
			&& $store->append($first, ['log'], 'b', 2) === 2
			&& $store->append($first, ['log'], 'c', 2) === 2
			&& $store->get($first, ['log']) === ['b', 'c']
			&& $store->remove($first, ['log']) === true
			&& $store->has($first, ['log']) === false
			&& $store->get($second, ['n']) === 1.5;
	}
	
	/**
	 * RULE: a lock is held per id and path; a write by the holder neither
	 * waits for it nor gives it up, release() frees one lock of the holder
	 * and nothing else, releaseAll() frees every lock it holds, on any id.
	 * Falsify: let releaseAll() release nothing.
	 */
	public function aLockIsHeldPerIdAndPath(): bool
	{
		$store = $this->store();
		$first = $this->id();
		$second = $this->id();
		$store->set($first, ['v'], 'x');
		
		$read = $store->lock($first, ['v']);
		$heldAlone = $this->exists($this->key($first, 'v', 'lock')) === true
			&& $this->exists($this->key($second, 'v', 'lock')) === false;
		
		// the holder's own write goes through at once and keeps the lock
		$written = $store->set($first, ['v'], 'y');
		$stillHeld = $this->exists($this->key($first, 'v', 'lock'));
		
		// the same path on another id is not held: nothing is released
		$released = $store->release($second, ['v']) === false
			&& $this->exists($this->key($first, 'v', 'lock')) === true
			&& $store->release($first, ['v']) === true
			&& $store->release($first, ['v']) === false
			&& $this->exists($this->key($first, 'v', 'lock')) === false;
		
		$store->lock($first, ['a']);
		$store->lock($second, []);
		$store->releaseAll();
		
		return $read === 'x'
			&& $heldAlone === true
			&& $written === true
			&& $stillHeld === true
			&& $store->get($first, ['v']) === 'y'
			&& $released === true
			&& $this->exists($this->key($first, 'a', 'lock')) === false
			&& $this->exists($this->key($second, 'lock')) === false;
	}
	
	/**
	 * RULE: once an id is ended, every write to it answers that it was
	 * dropped and nothing comes back, a rename or copy of it answers -1;
	 * another id on the same store is untouched.
	 * Falsify: take no refusal for an ended id in ended().
	 */
	public function anEndedIdAnswersEveryWrite(): bool
	{
		$store = $this->store();
		$ended = $this->id();
		$other = $this->id();
		$target = $this->id();
		$store->set($ended, ['v'], 1);
		$store->set($other, ['v'], 1);
		
		$successor = $store->end($ended, $this->activityKey());
		
		return $successor === null
			&& $this->connection->getClient()->get($this->key($ended, 'retired')) === SessionStore::RETIRED_NO_SUCCESSOR
			&& $store->exists($ended) === false
			&& $store->set($ended, ['v'], 2) === false
			&& $store->remove($ended, ['v']) === false
			&& $store->increment($ended, ['n']) === false
			&& $store->append($ended, ['log'], 'a') === false
			&& $store->rename($ended, $target) === -1
			&& $store->copy($ended, $target) === -1
			&& $store->exists($ended) === false
			&& $store->exists($target) === false
			&& $store->get($ended, ['v']) === null
			&& $store->set($other, ['v'], 2) === true
			&& $store->get($other, ['v']) === 2;
	}
	
	/**
	 * RULE: a caller that has seen an id's document never creates it again:
	 * once the document is gone, with no mark left, every write answers that
	 * it was dropped, a rename or a copy answers -1, nothing is created and
	 * no mark is left; every read answers no value and sets $ended. Within
	 * the mark a read sets $ended for any caller. Without $seen a missing
	 * document is a new session: the first write creates it, nothing ends.
	 * Falsify: drop the document check from session_refused().
	 */
	public function aCallerThatSawTheDocumentNeverCreatesItAgain(): bool
	{
		$store = $this->store();
		$gone = $this->id();
		$target = $this->id();
		
		$dropped = $store->set($gone, ['v'], 1, seen: true) === false
			&& $store->remove($gone, ['v'], seen: true) === false
			&& $store->increment($gone, ['n'], seen: true) === false
			&& $store->append($gone, ['log'], 'a', seen: true) === false
			&& $store->rename($gone, $target, seen: true) === -1
			&& $store->copy($gone, $target, seen: true) === -1
			&& $store->exists($gone) === false
			&& $store->exists($target) === false
			&& $this->exists($this->key($gone, 'retired')) === false;
		
		$values = [
			$store->get($gone, ['v'], seen: true, ended: $get),
			$store->read($gone, ['v'], seen: true, ended: $read),
			$store->type($gone, ['v'], seen: true, ended: $type),
			$store->has($gone, ['v'], seen: true, ended: $has),
			$store->getMany($gone, [['v']], seen: true, ended: $many),
			$store->lock($gone, ['v'], seen: true, ended: $lock),
		];
		$readsEnded = [$get, $read, $type, $has, $many, $lock] === [true, true, true, true, true, true];
		
		// within the mark the read needs no $seen
		$marked = $this->id();
		$store->set($marked, ['v'], 1);
		$store->end($marked, $this->activityKey());
		$store->get($marked, ['v'], ended: $markedEnded);
		
		// a new session: no $seen, the first write creates the document
		$fresh = $this->id();
		$freshRead = $store->get($fresh, ['v'], ended: $freshEnded);
		$created = $store->set($fresh, ['v'], 1);
		$again = $store->set($fresh, ['v'], 2, seen: true);
		
		return $dropped === true
			&& $values === [null, null, null, false, ['v' => null], null]
			&& $readsEnded === true
			&& $markedEnded === true
			&& $freshRead === null
			&& $freshEnded === false
			&& $created === true
			&& $again === true
			&& $store->get($fresh, ['v'], seen: true, ended: $liveEnded) === 2
			&& $liveEnded === false;
	}
	
	/**
	 * RULE: the lock debug file names a session lock by its path, never by
	 * the session id, and holds no stack trace that would carry the id as an
	 * argument.
	 * Falsify: let the store build a plain MemoLock\Redis.
	 */
	public function theLockDebugLogNamesThePathNotTheId(): bool
	{
		$filename = 'tests_session_lock_' . bin2hex(random_bytes(4));
		$store = new SessionStore(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			new ArrayObject([
				'lifetime' => 60,
				'lock' => [
					'enabled' => true,
					'lock_ttl_ms' => 3000,
					'wait_attempts' => 3,
					'debug' => [
						'enabled' => true,
						'filename' => $filename,
					],
				],
			]),
		);
		$this->stores[] = $store;
		
		$sessionId = $this->id();
		$store->set($sessionId, ['basket', 'items'], [1]);
		$store->lock($sessionId, ['basket', 'items']);
		$store->release($sessionId, ['basket', 'items']);
		$store->lock($sessionId, []);
		$store->release($sessionId, []);
		
		$log = $this->takeLog($filename);
		
		return str_contains($log, '"basket.items"') === true
			&& str_contains($log, 'the root') === true
			&& str_contains($log, substr($sessionId, 0, 12)) === false
			&& str_contains($log, '#0 ') === false;
	}
	
	/**
	 * RULE: the slow log of the session's calls names the function and its
	 * time, not its keys and arguments: no session id, no stored value; a
	 * call of another library on the same connection still lists them.
	 * Falsify: send the session store's keys and arguments to the slow log.
	 */
	public function theSlowLogLeavesOutTheSessionsKeysAndValues(): bool
	{
		$filename = 'tests_session_slow_' . bin2hex(random_bytes(4));
		// in place of the configured slow log: every call is slow enough
		$config = $this->connectionConfig->getArrayCopy();
		$config['slow_log'] = [
			'enabled' => true,
			'threshold' => 0.000001,
			'filename' => $filename,
		];
		$connection = new Connection(new ArrayObject($config));
		container()->injectObject($connection);
		$connection->connect();
		
		$store = $this->store(connection: $connection);
		$sessionId = $this->id();
		$store->set($sessionId, ['user'], ['email' => 'visitor@example.test']);
		$store->get($sessionId, ['user']);
		$store->lock($sessionId, ['user']);
		$store->release($sessionId, ['user']);
		
		// another library's call: its keys stay in the log
		$functions = new Functions(MemoLock::LIBRARIES, $connection, self::PREFIX);
		$functions->call('memolock_renew_lock', [self::PREFIX . ':other-key'], ['token', 1000]);
		
		$log = $this->takeLog($filename);
		
		return str_contains($log, 'session_set') === true
			&& str_contains($log, 'memolock_release_lock_and_publish') === true
			&& str_contains($log, $sessionId) === false
			&& str_contains($log, 'visitor@example.test') === false
			&& str_contains($log, self::PREFIX . ':other-key') === true;
	}
	
	/**
	 * RULE: copy() keeps the old id writable, rename() moves the document
	 * and marks the old id with the new one, and both answer 0 for an id
	 * without a document.
	 * Falsify: call session_copy from rename().
	 */
	public function renameAndCopyBetweenExplicitIds(): bool
	{
		$store = $this->store();
		$first = $this->id();
		$copied = $this->id();
		$renamed = $this->id();
		$empty = $this->id();
		$store->set($first, ['v'], 1);
		
		$copy = $store->copy($first, $copied);
		$keptWritable = $store->set($first, ['w'], 2);
		$rename = $store->rename($first, $renamed);
		
		return $copy === 1
			&& $keptWritable === true
			&& $store->get($copied, ['v']) === 1
			&& $store->get($copied, ['w']) === null
			&& $rename === 1
			&& $store->exists($first) === false
			&& $store->get($renamed, ['w']) === 2
			&& $this->connection->getClient()->get($this->key($first, 'retired')) === $renamed
			&& $store->copy($empty, $this->id()) === 0
			&& $store->rename($empty, $this->id()) === 0;
	}
	
	/**
	 * RULE: end() ends the id it is given and answers the new id its mark
	 * names, without ending that one; ending the new id answers null; each
	 * leaves the activity set given.
	 * Falsify: answer null from end() for a mark that holds an id.
	 */
	public function endAnswersTheSuccessorAndEndsOneId(): bool
	{
		$store = $this->store();
		$client = $this->connection->getClient();
		$first = $this->id();
		$second = $this->id();
		$store->set($first, ['v'], 1);
		$store->rename($first, $second);
		$client->zAdd($this->activityKey(), 1, $first);
		$client->zAdd($this->activityKey(), 1, $second);
		
		$fromFirst = $store->end($first, $this->activityKey());
		$secondKept = $store->exists($second) === true
			&& $client->zScore($this->activityKey(), $second) !== false;
		$fromSecond = $store->end($second, $this->activityKey());
		
		return $fromFirst === $second
			&& $secondKept === true
			&& $client->zScore($this->activityKey(), $first) === false
			&& $fromSecond === null
			&& $store->exists($second) === false
			&& $client->zScore($this->activityKey(), $second) === false;
	}
	
	/**
	 * RULE: without a connection rename(), copy() and end() throw: a call
	 * that did not reach Redis never answers as if it had moved or ended
	 * nothing.
	 * Falsify: cast the reply to an integer in rename() and copy().
	 */
	public function withoutAConnectionNoIdChangePassesForDone(): bool
	{
		$store = $this->unreachableStore();
		
		$thrown = 0;
		foreach([
			fn(): mixed => $store->rename($this->id(), $this->id()),
			fn(): mixed => $store->copy($this->id(), $this->id()),
			fn(): mixed => $store->end($this->id(), $this->activityKey()),
		] as $call)
		{
			try
			{
				$call();
			}
			catch(Exception)
			{
				$thrown++;
			}
		}
		
		return $thrown === 3;
	}
	
	/**
	 * RULE: touch() slides the document's expiration and sends the
	 * caller's commands after it.
	 * Falsify: leave out the caller's commands.
	 */
	public function touchSlidesTheDocumentAndSendsTheCallersCommands(): bool
	{
		$store = $this->store();
		$client = $this->connection->getClient();
		$sessionId = $this->id();
		$store->set($sessionId, ['v'], 1);
		$client->pExpire($this->key($sessionId), 5000);
		$marker = self::PREFIX . ':touched:' . $sessionId;
		
		$store->touch($sessionId,
			static function(RedisClient $pipeline) use ($marker): void
			{
				$pipeline->set($marker, '1');
			});
		
		return $client->pTtl($this->key($sessionId)) > 50000
			&& $client->get($marker) === '1';
	}
	
	/**
	 * RULE: an id with nothing stored grows nothing: touch() answers whether
	 * the document exists and stamps the activity set only then, end() of
	 * an id with neither a document nor a mark writes no mark. An id named
	 * as a successor is marked all the same, and an id ended before keeps
	 * its mark with a fresh lifetime.
	 * Falsify: stamp the activity set in session_touch whether or not the
	 * document exists; write the mark in session_end whether or not there
	 * was a document; leave a named id unmarked.
	 */
	public function anIdWithNothingStoredGrowsNothing(): bool
	{
		$store = $this->store();
		$client = $this->connection->getClient();
		$written = $this->id();
		$unknown = $this->id();
		$named = $this->id();
		$store->set($written, ['v'], 1);
		
		$touchedWritten = $store->touch($written, activityKey: $this->activityKey());
		$touchedUnknown = $store->touch($unknown, activityKey: $this->activityKey());
		$stamps = [
			$client->zScore($this->activityKey(), $written) !== false,
			$client->zScore($this->activityKey(), $unknown) !== false,
		];
		
		$endedUnknown = $store->end($unknown, $this->activityKey());
		$unknownMarked = $this->exists($this->key($unknown, 'retired'));
		$endedNamed = $store->end($named, $this->activityKey(), named: true);
		
		// a second end of an id with its mark only
		$store->end($written, $this->activityKey());
		$client->pExpire($this->key($written, 'retired'), 5000);
		$endedAgain = $store->end($written, $this->activityKey());
		
		return $touchedWritten === true
			&& $touchedUnknown === false
			&& $stamps === [true, false]
			&& $endedUnknown === null
			&& $unknownMarked === false
			&& $endedNamed === null
			&& $client->get($this->key($named, 'retired')) === SessionStore::RETIRED_NO_SUCCESSOR
			&& $endedAgain === null
			&& $client->get($this->key($written, 'retired')) === SessionStore::RETIRED_NO_SUCCESSOR
			&& $client->pTtl($this->key($written, 'retired')) > 5000;
	}
	
	/**
	 * RULE: with the activity set given, rename() takes the old id out of it
	 * and stamps the new id of a moved document in, in the step that moves
	 * it; a move of nothing stamps nothing and a refused one changes
	 * nothing. copy() stamps the new id of a copied document and leaves the
	 * old one in.
	 * Falsify: leave the stamp out of session_rename.
	 */
	public function aMoveStampsTheNewIdInTheSameStep(): bool
	{
		$store = $this->store();
		$client = $this->connection->getClient();
		$activityKey = $this->activityKey();
		$first = $this->id();
		$copied = $this->id();
		$renamed = $this->id();
		$empty = $this->id();
		$emptyTarget = $this->id();
		$ended = $this->id();
		$endedTarget = $this->id();
		$store->set($first, ['v'], 1);
		$store->set($ended, ['v'], 1);
		$client->zAdd($activityKey, 1, $first);
		$client->zAdd($activityKey, 1, $empty);
		$store->end($ended, $activityKey);
		
		$score = static fn(string $sessionId): mixed => $client->zScore($activityKey, $sessionId);
		
		$copy = $store->copy($first, $copied, $activityKey);
		$keptAfterCopy = $score($first);
		$rename = $store->rename($first, $renamed, $activityKey);
		$nothing = $store->rename($empty, $emptyTarget, $activityKey);
		$refused = $store->rename($ended, $endedTarget, $activityKey);
		
		return $copy === 1
			&& $score($copied) >= time() - 60
			&& $keptAfterCopy === 1.0
			&& $rename === 1
			&& $score($first) === false
			&& $score($renamed) >= time() - 60
			&& $nothing === 0
			&& $score($empty) === false
			&& $score($emptyTarget) === false
			&& $refused === -1
			&& $score($endedTarget) === false;
	}
	
	/**
	 * RULE: a root write that would leave no document to write into is
	 * refused before anything is sent.
	 * Falsify: drop the root check from set().
	 */
	public function rootWritesAreRefused(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		
		$refused = 0;
		foreach([
			static fn(): mixed => $store->set($sessionId, [], 'scalar'),
			static fn(): mixed => $store->increment($sessionId, []),
			static fn(): mixed => $store->append($sessionId, [], 'a'),
		] as $call)
		{
			try
			{
				$call();
			}
			catch(Exception)
			{
				$refused++;
			}
		}
		
		return $refused === 3
			&& $store->exists($sessionId) === false;
	}
	
	/**
	 * RULE: a lifetime past 2^31 milliseconds (30 days) keeps the document
	 * like any other: every write, touch(), copy() and rename() leave it
	 * with the whole lifetime to live.
	 * Falsify: slide the expiration in touch() with a typed pExpire() of the
	 * milliseconds as well.
	 */
	public function aLongLifetimeKeepsTheDocument(): bool
	{
		$store = $this->store(lifetime: 30 * 86400);
		$client = $this->connection->getClient();
		$first = $this->id();
		$copied = $this->id();
		$renamed = $this->id();
		
		// 30 days are 2.59e9 ms; a reply cut to 2^31 - 1 still reads past 2e9
		$kept = fn(string $sessionId): bool => (float)$client->pTtl($this->key($sessionId)) > 2.0e9;
		
		$steps = [];
		$store->set($first, ['v'], 1);
		$steps[] = $kept($first);
		$store->increment($first, ['n']);
		$steps[] = $kept($first);
		$store->append($first, ['log'], 'a');
		$steps[] = $kept($first);
		$store->remove($first, ['v']);
		$steps[] = $kept($first);
		$store->touch($first);
		$steps[] = $kept($first);
		$store->copy($first, $copied);
		$steps[] = $kept($copied);
		$store->rename($first, $renamed);
		$steps[] = $kept($renamed);
		
		return $steps === [true, true, true, true, true, true, true]
			&& $store->get($renamed, ['n']) === 1;
	}
	
	/**
	 * RULE: a value that would nest deeper than RedisJSON keeps - 127
	 * containers, the document's root and the maps of the path included -
	 * is refused with an exception that says so before anything is sent:
	 * nothing is created and an existing value stays; the deepest value
	 * and the deepest path that fit are written and read back.
	 * Falsify: let encodeWithin() encode without the depth limit.
	 */
	public function aValueNestedTooDeepIsRefusedBeforeAnythingIsSent(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$fresh = $this->id();
		$fits = $this->nested(126);
		$tooDeep = $this->nested(127);
		$deepPath = array_fill(0, 127, 'd');
		
		$messages = $this->thrown([
			static fn(): mixed => $store->set($fresh, ['v'], $tooDeep),
			static fn(): mixed => $store->set($fresh, [], ['v' => $tooDeep]),
			static fn(): mixed => $store->set($fresh, [...$deepPath, 'x'], 1),
			static fn(): mixed => $store->increment($fresh, [...$deepPath, 'x']),
			static fn(): mixed => $store->append($fresh, $deepPath, 1),
		]);
		
		$store->set($sessionId, ['v'], 'kept');
		$messages = [...$messages, ...$this->thrown([
			static fn(): mixed => $store->set($sessionId, ['v'], $tooDeep),
		])];
		
		return $this->containing($messages, 'deeper than 127 levels') === 6
			&& $store->exists($fresh) === false
			&& $store->get($sessionId, ['v']) === 'kept'
			&& $store->set($sessionId, ['w'], $fits) === true
			&& $store->get($sessionId, ['w']) === $fits
			&& $store->set($sessionId, $deepPath, 1) === true
			&& $store->get($sessionId, $deepPath) === 1;
	}
	
	/**
	 * RULE: a value that never ends is refused as too deep before anything
	 * is sent, without the memory it would take: a Storable whose fields
	 * hold itself, an array that holds a reference to itself, a
	 * JsonSerializable whose form is a new one of its kind; a Storable
	 * counts as one container: 126 boxes, one inside the other, are written
	 * and read back, 127 are refused.
	 * Falsify: drop the depth test in normalizeArray(), or the count of the
	 * forms in jsonForm().
	 */
	public function aValueThatNeverEndsIsRefusedAsTooDeep(): bool
	{
		$store = $this->store();
		$fresh = $this->id();
		$sessionId = $this->id();
		$fits = $this->boxes(126);
		$tooDeep = $this->boxes(127);
		
		$loop = ['n' => 1];
		$loop['self'] = &$loop;
		
		$messages = $this->thrown([
			static fn(): mixed => $store->set($fresh, ['v'], new StoreSelfish),
			static fn(): mixed => $store->append($fresh, ['list'], new StoreSelfish),
			static fn(): mixed => $store->set($fresh, ['v'], $loop),
			static fn(): mixed => $store->set($fresh, ['v'], new StoreEndless),
			static fn(): mixed => $store->set($fresh, ['v'], $tooDeep),
		]);
		
		return $this->containing($messages, 'deeper than 127 levels') === 5
			&& $store->exists($fresh) === false
			&& $store->set($sessionId, ['v'], $fits) === true
			&& $store->get($sessionId, ['v']) == $fits;
	}
	
	/**
	 * RULE: a write RedisJSON does not do throws and changes nothing - a
	 * JSON.SET that answers nil (one map more below the deepest one) and an
	 * error reply (a value past the parser's depth) alike; it never passes
	 * for written. The values reach the server past a lifted depth check.
	 * Falsify: let written() answer the "__unwritten__" marker as it is.
	 */
	public function aWriteThatDoesNotLandThrows(): bool
	{
		$store = $this->unguardedStore();
		$sessionId = $this->id();
		$deepPath = array_fill(0, 127, 'd');
		$store->set($sessionId, $deepPath, 'kept');
		
		$thrown = 0;
		foreach([
			static fn(): mixed => $store->set($sessionId, [...$deepPath, 'x'], 1),
			fn(): mixed => $store->set($sessionId, ['v'], $this->nested(200)),
			static fn(): mixed => $store->increment($sessionId, [...$deepPath, 'x', 'y']),
			static fn(): mixed => $store->append($sessionId, [...$deepPath, 'x'], 1),
		] as $call)
		{
			try
			{
				$call();
			}
			catch(Exception|RedisException)
			{
				$thrown++;
			}
		}
		
		return $thrown === 4
			&& $store->get($sessionId, $deepPath) === 'kept'
			&& $store->has($sessionId, ['v']) === false;
	}
	
	/**
	 * RULE: a write that creates the document gives it its expiration in
	 * the same call - a nested set, an increment, an append and a root
	 * write; a write the server refuses creates no document.
	 * Falsify: leave out the PEXPIRE of session_write.
	 */
	public function everyCreatedDocumentExpires(): bool
	{
		$store = $this->store();
		$unguarded = $this->unguardedStore();
		$client = $this->connection->getClient();
		$expires = fn(string $sessionId): bool => (int)$client->pTtl($this->key($sessionId)) > 0;
		
		[$set, $incremented, $appended, $root, $refused] = [$this->id(), $this->id(), $this->id(), $this->id(), $this->id()];
		$store->set($set, ['a', 'b'], 1);
		$store->increment($incremented, ['a', 'n']);
		$store->append($appended, ['a', 'log'], 'x');
		$store->set($root, [], ['a' => 1]);
		
		// the server refuses a value past its parser's depth: in one step,
		// before a document exists
		$thrown = 0;
		foreach([
			fn(): mixed => $unguarded->set($refused, ['v'], $this->nested(200)),
			static fn(): mixed => $unguarded->increment($refused, array_fill(0, 130, 'd')),
		] as $call)
		{
			try
			{
				$call();
			}
			catch(Exception|RedisException)
			{
				$thrown++;
			}
		}
		
		return $expires($set) === true
			&& $expires($incremented) === true
			&& $expires($appended) === true
			&& $expires($root) === true
			&& $thrown === 2
			&& $store->exists($refused) === false;
	}
	
	/**
	 * RULE: an increment by an infinite or undefined number is refused
	 * before anything is sent: no value is created.
	 * Falsify: drop the is_finite() check from increment().
	 */
	public function anIncrementByAnInfiniteOrUndefinedNumberIsRefused(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$store->set($sessionId, ['v'], 1);
		
		$messages = $this->thrown([
			static fn(): mixed => $store->increment($sessionId, ['n'], INF),
			static fn(): mixed => $store->increment($sessionId, ['n'], -INF),
			static fn(): mixed => $store->increment($sessionId, ['n'], NAN),
		]);
		
		return $this->containing($messages, 'infinite or undefined') === 3
			&& $store->has($sessionId, ['n']) === false;
	}
	
	/**
	 * RULE: an increment past the range of numbers throws an exception
	 * that says so and leaves the value as it was - an integer past
	 * 2^63 - 1 and a float past its largest value alike.
	 * Falsify: let written() answer the "__overflow__" marker as it is.
	 */
	public function anIncrementPastTheRangeOfNumbersThrowsAndKeepsTheValue(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$store->set($sessionId, ['i'], PHP_INT_MAX);
		$store->set($sessionId, ['f'], PHP_FLOAT_MAX);
		
		$messages = $this->thrown([
			static fn(): mixed => $store->increment($sessionId, ['i']),
			static fn(): mixed => $store->increment($sessionId, ['f'], PHP_FLOAT_MAX),
		]);
		
		return $this->containing($messages, 'range of numbers') === 2
			&& $store->get($sessionId, ['i']) === PHP_INT_MAX
			&& $store->get($sessionId, ['f']) === PHP_FLOAT_MAX;
	}
	
	/**
	 * RULE: a path segment that starts with a space is refused with an
	 * exception that says so wherever a path is given: RedisJSON drops the
	 * leading spaces of a bracketed key, so the path would address another
	 * key - nothing is read from, written to or locked on that one.
	 * Falsify: let segments() take a segment that starts with a space.
	 */
	public function aSegmentStartingWithASpaceIsRefused(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$store->set($sessionId, ['a'], 'another key');
		
		$messages = $this->thrown([
			static fn(): mixed => $store->set($sessionId, [' a'], 'x'),
			static fn(): mixed => $store->get($sessionId, [' a']),
			static fn(): mixed => $store->read($sessionId, ['  a']),
			static fn(): mixed => $store->type($sessionId, [' a']),
			static fn(): mixed => $store->has($sessionId, [' a']),
			static fn(): mixed => $store->getMany($sessionId, [['b'], [' a']]),
			static fn(): mixed => $store->lock($sessionId, [' a']),
			static fn(): mixed => $store->remove($sessionId, [' a']),
			static fn(): mixed => $store->increment($sessionId, [' a']),
			static fn(): mixed => $store->append($sessionId, ['b', ' a'], 'x'),
			static fn(): mixed => SessionStore::jsonPath([' a']),
		]);
		
		return $this->containing($messages, 'cannot start with a space') === 11
			&& $store->get($sessionId, ['a']) === 'another key'
			&& $store->has($sessionId, ['b']) === false
			&& $this->exists($this->key($sessionId, 'a', 'lock')) === false;
	}
	
	/**
	 * RULE: keys that start with a space inside a value written whole keep
	 * their spaces: the value reads back as written, below a path and as
	 * the root.
	 * Falsify: trim the keys of a map in normalizeArray().
	 */
	public function keysStartingWithASpaceSurviveInAWholeValue(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$root = $this->id();
		$value = [' a' => 1, '  b' => [' c' => 'x'], 'd' => 2];
		
		$store->set($sessionId, ['m'], $value);
		$store->set($root, [], $value);
		
		return $store->get($sessionId, ['m']) === $value
			&& $store->get($root, []) === $value;
	}
	
	/**
	 * RULE: a lock lock() went ahead without - its wait ran out while
	 * another request held it - is not the store's own: a read of the value
	 * waits for the holder again, release() answers false and the holder's
	 * lock stays.
	 * Falsify: keep MemoLock's record of a lock readHeld() did not find
	 * held.
	 */
	public function aLockThisStoreDidNotTakeIsNotItsOwn(): bool
	{
		$store = $this->store(lockTtlMs: 200, waitAttempts: 1);
		$client = $this->connection->getClient();
		$sessionId = $this->id();
		$lockKey = $this->key($sessionId, 'v', 'lock');
		$store->set($sessionId, ['v'], 'x');
		$client->set($lockKey, 'another request', ['PX' => 10000]);
		
		// the wait runs out and lock() reads all the same
		$read = $store->lock($sessionId, ['v']);
		
		$startedAt = microtime(true);
		$again = $store->get($sessionId, ['v']);
		$waited = microtime(true) - $startedAt;
		
		return $read === 'x'
			&& $again === 'x'
			&& $waited >= 0.15
			&& $store->release($sessionId, ['v']) === false
			&& $client->get($lockKey) === 'another request';
	}
	
	/**
	 * RULE: a lock this store took is its own only while the lock's key
	 * holds the store's token: once another request holds it (the lock
	 * expired and was taken), a write and a read wait for that request,
	 * and the store neither releases nor counts that lock.
	 * Falsify: take any lock a token is sent for as the caller's own in
	 * session_foreign.
	 */
	public function anOwnLockTakenOverByAnotherRequestIsWaitedFor(): bool
	{
		$store = $this->store(lockTtlMs: 200, waitAttempts: 1);
		$client = $this->connection->getClient();
		$sessionId = $this->id();
		$lockKey = $this->key($sessionId, 'v', 'lock');
		$readKey = $this->key($sessionId, 'r', 'lock');
		$store->set($sessionId, ['v'], 'x');
		$store->set($sessionId, ['r'], 'z');
		
		$store->lock($sessionId, ['v']);
		$store->lock($sessionId, ['r']);
		$own = $client->get($lockKey);
		$client->set($lockKey, 'another request', ['PX' => 10000]);
		$client->set($readKey, 'another request', ['PX' => 10000]);
		
		$startedAt = microtime(true);
		$written = $store->set($sessionId, ['v'], 'y');
		$waited = microtime(true) - $startedAt;
		
		$startedAt = microtime(true);
		$read = $store->get($sessionId, ['r']);
		$readWaited = microtime(true) - $startedAt;
		
		return is_string($own) === true
			&& $own !== 'another request'
			&& $written === true
			&& $waited >= 0.15
			&& $read === 'z'
			&& $readWaited >= 0.15
			&& $store->read($sessionId, ['v']) === 'y'
			&& $store->release($sessionId, ['v']) === false
			&& $store->release($sessionId, ['r']) === false
			&& $client->get($lockKey) === 'another request'
			&& $client->get($readKey) === 'another request';
	}
	
	/**
	 * RULE: a list with entries in the way of a path is not replaced: a
	 * string segment below it or a number outside its elements throws for
	 * set(), increment() and append() alike, naming where the list is, and
	 * the document stays as it was; remove() of such a path removes
	 * nothing and answers as for any missing value.
	 * Falsify: walk past a list in session_plan as past a scalar.
	 */
	public function aListWithEntriesInTheWayIsNotReplaced(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$store->set($sessionId, ['l'], ['a', 'b']);
		$store->set($sessionId, ['m'], ['inner' => ['x']]);
		
		$messages = $this->thrown([
			static fn(): mixed => $store->set($sessionId, ['l', 'k'], 1),
			static fn(): mixed => $store->set($sessionId, ['l', 2], 1),
			static fn(): mixed => $store->set($sessionId, ['l', -1], 1),
			static fn(): mixed => $store->increment($sessionId, ['l', 'k']),
			static fn(): mixed => $store->append($sessionId, ['l', 5], 'c'),
			static fn(): mixed => $store->set($sessionId, ['m', 'inner', 'k', 'deeper'], 1),
		]);
		
		return count($messages) === 6
			&& $messages[5] === 'A list with entries is in the way of the session path "m.inner.k.deeper" at "m.inner".'
			&& $store->get($sessionId, ['l']) === ['a', 'b']
			&& $store->get($sessionId, ['m']) === ['inner' => ['x']]
			&& $store->remove($sessionId, ['l', 'k']) === true
			&& $store->remove($sessionId, ['l', 7]) === true
			&& $store->get($sessionId, ['l']) === ['a', 'b'];
	}
	
	/**
	 * RULE: what a write replaces in the way of its path is a missing
	 * value, a scalar or an empty list; a number within a list addresses
	 * its element.
	 * Falsify: answer a conflict for an empty list in session_plan.
	 */
	public function anEmptyListOrAScalarInTheWayIsReplaced(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$store->set($sessionId, ['e'], []);
		$store->set($sessionId, ['s'], 'scalar');
		$store->set($sessionId, ['l'], ['a', 'b']);
		
		$store->set($sessionId, ['e', 'k'], 1);
		$store->set($sessionId, ['s', 'k'], 2);
		$store->set($sessionId, ['l', 1], 'B');
		$store->set($sessionId, ['l', 0, 'k'], 3);
		
		return $store->get($sessionId, ['e']) === ['k' => 1]
			&& $store->get($sessionId, ['s']) === ['k' => 2]
			&& $store->get($sessionId, ['l']) === [['k' => 3], 'B'];
	}
	
	/**
	 * RULE: lists are never created by index: a number segment below a
	 * missing value or an empty list makes the map key of its digits, for
	 * set() and increment() alike, and reads find it under the number and
	 * its digits.
	 * Falsify: encode a number segment of a created map as a bare number in
	 * session_key_json.
	 */
	public function anIntegerSegmentBelowNothingIsAMapKey(): bool
	{
		$store = $this->store();
		$client = $this->connection->getClient();
		$sessionId = $this->id();
		
		$store->set($sessionId, ['m', 5, 'k'], 1);
		$counted = $store->increment($sessionId, ['c', 7]);
		$store->set($sessionId, ['e'], []);
		$store->set($sessionId, ['e', 0], 'x');
		
		return $store->get($sessionId, ['m']) === [5 => ['k' => 1]]
			&& $store->get($sessionId, ['m', '5', 'k']) === 1
			&& $counted === 1
			&& $store->get($sessionId, ['c', '7']) === 1
			&& $client->rawCommand('JSON.TYPE', $this->key($sessionId), '$["e"]') === ['object']
			&& $store->get($sessionId, ['e', 0]) === 'x';
	}
	
	/**
	 * RULE: a lock blocks no read of the store that holds it: get(),
	 * type() and getMany() below its own locks - on the value and on the
	 * whole session - answer at once.
	 * Falsify: read the tokens of session_type one argument later.
	 */
	public function ownLocksBlockNoReadOfTheirHolder(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$store->set($sessionId, ['v'], 'x');
		$store->set($sessionId, ['w'], 'y');
		
		$store->lock($sessionId, ['v']);
		$store->lock($sessionId, []);
		
		$startedAt = microtime(true);
		$answers = [
			$store->get($sessionId, ['v']),
			$store->type($sessionId, ['v']),
			$store->getMany($sessionId, [['v'], ['w']]),
			$store->type($sessionId, ['w']),
		];
		$elapsed = microtime(true) - $startedAt;
		
		return $answers === ['x', 'string', ['v' => 'x', 'w' => 'y'], 'string']
			&& $elapsed < 0.15
			&& $store->release($sessionId, ['v']) === true
			&& $store->release($sessionId, []) === true;
	}
	
	/**
	 * RULE: a segment with a dot in it and the segments it would join hold
	 * locks of their own: a lock on ['a.b'] keeps no request from
	 * ['a', 'b'], and the other way round.
	 * Falsify: join the segments in lockId() without escaping them.
	 */
	public function pathsWithADotKeepLocksOfTheirOwn(): bool
	{
		$dotted = $this->store();
		$nested = $this->store();
		$sessionId = $this->id();
		
		$dotted->lock($sessionId, ['a.b']);
		$startedAt = microtime(true);
		$nested->set($sessionId, ['a', 'b'], 1);
		$nested->lock($sessionId, ['a', 'b']);
		$dotted->set($sessionId, ['a.b'], 2);
		$elapsed = microtime(true) - $startedAt;
		
		return $elapsed < 0.15
			&& $this->exists($this->key($sessionId, 'a\\.b', 'lock')) === true
			&& $this->exists($this->key($sessionId, 'a.b', 'lock')) === true
			&& $nested->read($sessionId, ['a', 'b']) === 1
			&& $nested->read($sessionId, ['a.b']) === 2;
	}
	
	/**
	 * RULE: getMany() answers each path under its dot-joined key: two
	 * different paths that would share a key are refused before anything
	 * is read, the same path twice is one key, and ordinary paths keep
	 * their keys.
	 * Falsify: drop the shared-key check from getMany().
	 */
	public function getManyRefusesTwoPathsWithOneKey(): bool
	{
		$store = $this->store();
		$sessionId = $this->id();
		$store->set($sessionId, ['a.b'], 'dotted');
		$store->set($sessionId, ['a', 'b'], 'nested');
		
		$messages = $this->thrown([
			static fn(): mixed => $store->getMany($sessionId, [['a.b'], ['a', 'b']]),
		]);
		
		return $this->containing($messages, 'share the key "a.b"') === 1
			&& $store->getMany($sessionId, [['a', 'b'], ['a', 'b']]) === ['a.b' => 'nested']
			&& $store->getMany($sessionId, [['a.b']]) === ['a.b' => 'dotted']
			&& $store->getMany($sessionId, [['a', 'b'], ['missing']]) === ['a.b' => 'nested', 'missing' => null];
	}
	
	/**
	 * RULE: getMany() has the wait budget of one read, not one per path:
	 * with one path under a lock that goes unreleased after 1 s and another
	 * under a lock that outlives every wait, it waits wait_attempts times in
	 * all, the window halved after each that ran out, and then reads.
	 * Falsify: give each lock Store::checkedCallUntilFree() waits for a
	 * fresh window and attempts of its own.
	 */
	public function getManyHasTheWaitBudgetOfOneRead(): bool
	{
		$store = $this->store(lockTtlMs: 2000, waitAttempts: 2);
		$client = $this->connection->getClient();
		$sessionId = $this->id();
		$store->set($sessionId, ['a'], 'x');
		$store->set($sessionId, ['b'], 'y');
		$client->set($this->key($sessionId, 'a', 'lock'), 'another request', ['PX' => 1000]);
		$client->set($this->key($sessionId, 'b', 'lock'), 'another request', ['PX' => 30000]);
		
		$startedAt = microtime(true);
		$values = $store->getMany($sessionId, [['a'], ['b']]);
		$waited = microtime(true) - $startedAt;
		
		// one budget: 1 s for "a", then 1 to 1.5 s for "b"; a budget per
		// path would give "b" 2 s and 1 to 1.5 s more
		return $values === ['a' => 'x', 'b' => 'y']
			&& $waited >= 1.5
			&& $waited < 3.2;
	}
	
	/**
	 * RULE: a release published after a read was refused and before its
	 * wait subscribed is not missed: the read answers the value written
	 * with the release at once, not after the lock's lifetime.
	 * Falsify: drop the look after the SUBSCRIBE in
	 * MemoLock\Redis::awaitRelease().
	 */
	public function aReleaseBeforeTheReadSubscribesIsNotMissed(): bool
	{
		$client = $this->connection->getClient();
		$sessionId = $this->id();
		$lockKey = $this->key($sessionId, 'v', 'lock');
		
		$released = false;
		$store = $this->storeRunningBeforeTheWait(
			function() use ($client, $sessionId, $lockKey, &$released): void
			{
				$client->rawCommand('JSON.SET', $this->key($sessionId), '$.v', '"new"');
				$client->del($lockKey);
				// the documented channel: a hash of the lock's prefixed id
				$client->publish('memolock:' . hash('sha256', self::PREFIX . ':' . $sessionId . ':v:channel'), '1');
				$released = true;
			},
		);
		$store->set($sessionId, ['v'], 'old');
		$client->set($lockKey, 'another request', ['PX' => 5000]);
		
		$startedAt = microtime(true);
		$value = $store->get($sessionId, ['v']);
		$waited = microtime(true) - $startedAt;
		
		// missed, the release would be noticed after the lock's 5 s
		return $value === 'new'
			&& $released === true
			&& $waited < 1.0;
	}
	
	/**
	 * RULE: the document's root is always a map: an empty array or an
	 * empty ArrayObject written to the root is the empty map, which later
	 * writes land in; a list with entries is refused there and nothing is
	 * created.
	 * Falsify: encode an empty root as it is, the empty list.
	 */
	public function anEmptyRootIsTheEmptyMap(): bool
	{
		$store = $this->store();
		$client = $this->connection->getClient();
		[$empty, $object, $list] = [$this->id(), $this->id(), $this->id()];
		
		$written = $store->set($empty, [], []) === true
			&& $store->set($object, [], new ArrayObject([])) === true;
		$types = [
			$client->rawCommand('JSON.TYPE', $this->key($empty), '$'),
			$client->rawCommand('JSON.TYPE', $this->key($object), '$'),
		];
		
		$messages = $this->thrown([
			static fn(): mixed => $store->set($list, [], ['a', 'b']),
		]);
		
		$store->set($empty, ['a'], 1);
		
		return $written === true
			&& $types === [['object'], ['object']]
			&& $store->get($empty, ['a']) === 1
			&& $this->containing($messages, 'not a list') === 1
			&& $store->exists($list) === false;
	}
	
	/**
	 * RULE: a lifetime the server cannot apply as an expiration is refused
	 * when the store is built: below 1 second, or with milliseconds past
	 * what Redis keeps; the longest one taken gives the document its
	 * expiration.
	 * Falsify: drop the lifetime check from the constructor.
	 */
	public function aLifetimeTheServerCannotApplyIsRefused(): bool
	{
		$messages = $this->thrown([
			fn(): mixed => $this->store(lifetime: -1),
			fn(): mixed => $this->store(lifetime: 1_000_000_000_000_001),
			fn(): mixed => $this->store(lifetime: PHP_INT_MAX),
		]);
		
		$store = $this->store(lifetime: 1_000_000_000_000_000);
		$sessionId = $this->id();
		$store->set($sessionId, ['v'], 1);
		
		return $this->containing($messages, 'lifetime must be between') === 3
			&& (float)$this->connection->getClient()->pTtl($this->key($sessionId)) > 9.0e17;
	}
	
	/**
	 * RULE: a write the server answers with an error throws and never
	 * passes for written. Shown with an expiration the server refuses,
	 * past a lifted lifetime check.
	 * Falsify: let written() pass an error reply on as false.
	 */
	public function anErrorReplyThrows(): bool
	{
		$store = new class(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			new ArrayObject([
				'lifetime' => PHP_INT_MAX,
			]),
		) extends SessionStore
		{
			protected const int LIFETIME_MAX = PHP_INT_MAX;
		};
		$sessionId = $this->id();
		
		$messages = $this->thrown([
			static fn(): mixed => $store->set($sessionId, ['v'], 1),
			static fn(): mixed => $store->increment($sessionId, ['n']),
			static fn(): mixed => $store->append($sessionId, ['log'], 'a'),
			static fn(): mixed => $store->remove($sessionId, ['v']),
		]);
		
		return $this->containing($messages, 'could not be written: ERR') === 4;
	}
	
	/**
	 * RULE: a write that reached no server never passes for done: without a
	 * connection the call answers false with no error, and set(), remove(),
	 * increment() and append() throw for it.
	 * Falsify: let written() pass a false reply without an error on as it is.
	 */
	public function aWriteThatReachedNoServerThrows(): bool
	{
		$store = $this->unreachableStore();
		$sessionId = $this->id();
		
		$messages = $this->thrown([
			static fn(): mixed => $store->set($sessionId, ['v'], 1),
			static fn(): mixed => $store->remove($sessionId, ['v']),
			static fn(): mixed => $store->increment($sessionId, ['n']),
			static fn(): mixed => $store->append($sessionId, ['log'], 'a'),
		]);
		
		return $this->containing($messages, 'could not be written') === 4;
	}
	
	/**
	 * RULE: a call that timed out leaves no late reply for the next one:
	 * the store's client is closed and connects again, so every later call
	 * answers its own question. The server is paused past the client's
	 * read timeout; only where TESTS[EXCLUSIVE_SERVERS] allows it.
	 * Falsify: let Functions::mayHoldAReply() answer false.
	 */
	public function aTimedOutCallLeavesNoLateReplyForTheNextCall(): bool
	{
		$admin = $this->exclusiveAdmin()->getClient();
		$config = new ArrayObject($this->connectionConfig->getArrayCopy());
		$config->read_timeout = 0.2;
		$store = $this->store(connection: new Connection($config));
		$sessionId = $this->id();
		$store->set($sessionId, ['v'], 'value of v');
		$store->set($sessionId, ['w'], 'value of w');
		
		try
		{
			try
			{
				$paused = $admin->rawCommand('CLIENT', 'PAUSE', '500', 'ALL');
			}
			catch(RedisException)
			{
				$paused = false;
			}
			if($paused === false)
			{
				throw new SkipException('the server refuses CLIENT PAUSE');
			}
			
			$timedOut = false;
			try
			{
				$store->lock($sessionId, ['v']);
			}
			catch(Throwable)
			{
				$timedOut = true;
			}
			
			// the late replies arrive while nothing is asked
			usleep(700000);
			
			$read = $store->get($sessionId, ['w']);
			$missing = $store->has($sessionId, ['missing']);
			$counted = $store->increment($sessionId, ['n']);
		}
		finally
		{
			try
			{
				$admin->rawCommand('CLIENT', 'UNPAUSE');
			}
			finally
			{
				$admin->close();
			}
		}
		
		return $timedOut === true
			&& $read === 'value of w'
			&& $missing === false
			&& $counted === 1;
	}
	
	/**
	 * RULE: at the memory limit a logout still gets through: remove(),
	 * end() and the release of a held lock run, and so do a request's
	 * touch() with the activity set and its reads - also from a store built
	 * at the limit - while a write that adds a value is refused. An id with
	 * nothing stored grows nothing there: its touch stamps no activity and
	 * its end writes no mark. Fills the server's memory limit; only where
	 * TESTS[EXCLUSIVE_SERVERS] allows it.
	 * Falsify: register session_end without the allow-oom flag; stamp the
	 * activity in session_touch whether or not the document exists; write
	 * the mark in session_end whether or not there was a document.
	 */
	public function aLogoutGetsThroughAtTheMemoryLimit(): bool
	{
		$admin = $this->exclusiveAdmin()->getClient();
		$store = $this->store();
		$client = $this->connection->getClient();
		$sessionId = $this->id();
		$store->set($sessionId, ['v'], 1);
		$store->set($sessionId, ['w'], 1);
		
		// both libraries are loaded before the memory is full
		$store->lock($sessionId, ['x']);
		$store->release($sessionId, ['x']);
		$store->lock($sessionId, ['held']);
		
		try
		{
			$limit = $admin->config('GET', 'maxmemory');
			$policy = $admin->config('GET', 'maxmemory-policy');
		}
		catch(RedisException)
		{
			$limit = $policy = false;
		}
		if(is_array($limit) === false
			|| is_array($policy) === false)
		{
			throw new SkipException('the server refuses CONFIG');
		}
		
		try
		{
			if($admin->config('SET', 'maxmemory-policy', 'noeviction') !== true
				|| $admin->config('SET', 'maxmemory', '1') !== true)
			{
				throw new SkipException('the server refuses CONFIG SET');
			}
			
			$refused = false;
			try
			{
				$store->set($sessionId, ['added'], 1);
			}
			catch(Throwable)
			{
				$refused = true;
			}
			
			$removed = $store->remove($sessionId, ['w']);
			$released = $store->release($sessionId, ['held']);
			
			// a request that starts at the limit: a store of its own
			$fresh = $this->store();
			$touched = $fresh->touch($sessionId, activityKey: $this->activityKey());
			$stamped = $client->zScore($this->activityKey(), $sessionId) !== false;
			
			// an id nothing was stored under, as any cookie can name one
			$unknown = $this->id();
			$unknownTouched = $fresh->touch($unknown, activityKey: $this->activityKey());
			$unknownStamped = $client->zScore($this->activityKey(), $unknown) !== false;
			$unknownEnded = $fresh->end($unknown, $this->activityKey());
			
			$read = $fresh->get($sessionId, ['v']);
			$ended = $fresh->end($sessionId, $this->activityKey());
		}
		// each step is restored also when the one before it threw
		finally
		{
			try
			{
				$admin->config('SET', 'maxmemory', (string)($limit['maxmemory'] ?? '0'));
			}
			finally
			{
				try
				{
					$admin->config('SET', 'maxmemory-policy', (string)($policy['maxmemory-policy'] ?? 'noeviction'));
				}
				finally
				{
					$admin->close();
				}
			}
		}
		
		return $refused === true
			&& $removed === true
			&& $released === true
			&& $touched === true
			&& $stamped === true
			&& $unknownTouched === false
			&& $unknownStamped === false
			&& $unknownEnded === null
			&& $this->exists($this->key($unknown, 'retired')) === false
			&& $read === 1
			&& $ended === null
			&& $client->zScore($this->activityKey(), $sessionId) === false
			&& $this->exists($this->key($sessionId, 'held', 'lock')) === false
			&& $store->exists($sessionId) === false
			&& $client->get($this->key($sessionId, 'retired')) === SessionStore::RETIRED_NO_SUCCESSOR;
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
	{
		foreach($this->stores as $store)
		{
			$store->releaseAll();
		}
		$this->stores = [];
		
		$this->deleteKeys();
	}
	
	/**
	 * Called by the runner after all test methods have been invoked
	 */
	#[Internal]
	#[Override]
	public function deconstruct(): void
	{
		$this->deleteKeys();
	}
	
	protected function deleteKeys(): void
	{
		if($this->connection === null)
		{
			return;
		}
		
		$client = $this->connection->getClient();
		if($keys = $client->keys(self::PREFIX . ':*'))
		{
			$client->del($keys);
		}
	}
}
