<?php
declare(strict_types=1);

namespace Tests\Session\Handler;

use Ovos\ArrayObject;
use Ovos\Cache\Redis\Functions;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Exception;
use Ovos\Session\Handler\RedisJson as Handler;
use Ovos\Session\Node;
use Ovos\Session\Redis\Store as RedisStore;
use Ovos\Test;
use Ovos\Test\Internal;
use Ovos\Test\Parallel;
use Ovos\Url;
use Closure;
use DateTime;
use Override;
use stdClass;
use Redis as RedisClient;
use RedisCluster as RedisClusterClient;
use RedisException;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionUnionType;
use RuntimeException;
use Throwable;

use function array_filter;
use function bin2hex;
use function count;
use function hash;
use function implode;
use function in_array;
use function is_int;
use function ksort;
use function microtime;
use function preg_match;
use function random_bytes;
use function sprintf;
use function str_contains;
use function substr;
use function time;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * RedisJson
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class RedisJson extends Test
{
	public const string PREFIX = 'tests:sessions';
	
	public const int CLIENTS = 3;
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	protected ?Connection $connection = null;
	
	protected ?Connection $queueConnection = null;
	
	/**
	 * @var Handler[]
	 */
	protected array $sessions = [];
	
	/**
	 * The prefix and the first id of each of $sessions, by the same index -
	 * a renamed session's old id carries a retired mark too
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	protected array $opened = [];
	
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
		
		// the handler requires the RedisJSON module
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
	}
	
	protected function handlerConfig(): ArrayObject
	{
		// the lock ttl must match tests/Session/Handler/RedisJson/Client.file.php
		return new ArrayObject([
			'lifetime' => 60,
			'lock' => [
				'enabled' => true,
				'lock_ttl_ms' => 3000,
				'wait_attempts' => 3,
			],
			'journey' => [
				'limit' => 5,
			],
		]);
	}
	
	/**
	 * A fresh session bound to a random id, cleaned up by finalize()
	 */
	protected function session(
		?string $prefix = null,
	): Handler
	{
		return $this->bind(bin2hex(random_bytes(16)), $prefix);
	}
	
	/**
	 * A handler bound to the given id, cleaned up by finalize() - bound to
	 * an id in use, it stands for a request that was already running
	 */
	protected function bind(
		string $sessionId,
		?string $prefix = null,
		?ArrayObject $config = null,
	): Handler
	{
		$prefix ??= self::PREFIX;
		
		$session = new Handler(
			$this->connection,
			$this->queueConnection,
			$prefix,
			$config ?? $this->handlerConfig(),
		);
		$session->open($sessionId);
		
		$this->sessions[] = $session;
		$this->opened[] = [$prefix, $sessionId];
		
		return $session;
	}
	
	/**
	 * A store that runs its $afterMove step right after its rename() has
	 * run, before it answers
	 */
	protected function movingStore(): RedisStore
	{
		return new class(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			$this->handlerConfig(),
		) extends RedisStore
		{
			public ?Closure $afterMove = null;
			
			#[Override]
			public function rename(
				string $sessionId,
				string $newSessionId,
				?string $activityKey = null,
				bool $seen = false,
			): int
			{
				$moved = parent::rename($sessionId, $newSessionId, $activityKey, $seen);
				if($this->afterMove !== null)
				{
					($this->afterMove)();
				}
				
				return $moved;
			}
		};
	}
	
	/**
	 * A fresh session whose Redis work goes through the given store, cleaned
	 * up by finalize()
	 */
	protected function onStore(
		RedisStore $store,
	): Handler
	{
		$session = new class(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			$this->handlerConfig(),
		) extends Handler
		{
			public function useStore(
				RedisStore $store,
			): static
			{
				$this->store = $store;
				
				return $this;
			}
		};
		$sessionId = bin2hex(random_bytes(16));
		$session->useStore($store)->open($sessionId);
		
		$this->sessions[] = $session;
		$this->opened[] = [self::PREFIX, $sessionId];
		
		return $session;
	}
	
	/**
	 * The retired mark of an id, after the documented key layout
	 */
	protected function markKey(
		string $sessionId,
		string $prefix = self::PREFIX,
	): string
	{
		return $prefix . ':' . $sessionId . ':retired';
	}
	
	/**
	 * Waits until a client process raised its flag (it holds its lock) -
	 * "flag", or the one named
	 */
	protected function waitForFlag(
		Handler $session,
		string $name = 'flag',
	): bool
	{
		$flagKey = $this->clientKey($name, $session);
		$client = $this->connection->getClient();
		
		for($attempt = 0; $attempt < 200; $attempt++)
		{
			if((int)$client->exists($flagKey) === 1)
			{
				return true;
			}
			usleep(50000);
		}
		
		return false;
	}
	
	/**
	 * Waits until a request listens on the release channel of a value
	 * lock - a write refused by that lock is then waiting for it
	 */
	protected function waitForWaiter(
		Handler $session,
		array $path,
	): bool
	{
		// the documented channel name: a hash of the lock's prefixed id
		$channel = 'memolock:' . hash('sha256', self::PREFIX . ':' . $session->getSessionId()
			. ':' . implode('.', $path) . ':channel');
		$client = $this->connection->getClient();
		
		for($attempt = 0; $attempt < 300; $attempt++)
		{
			// [channel, subscriber count]
			$subscribers = $client->rawCommand('PUBSUB', 'NUMSUB', $channel);
			if((int)($subscribers[1] ?? 0) > 0)
			{
				return true;
			}
			usleep(10000);
		}
		
		return false;
	}
	
	/**
	 * Whether a lock key on the path exists right now (the root lock for
	 * the [] path), after the documented key layout
	 */
	protected function isLocked(
		Handler $session,
		array $path,
	): bool
	{
		$lockKey = self::PREFIX . ':' . $session->getSessionId()
			. ($path === [] ? '' : ':' . implode('.', $path)) . ':lock';
		
		return (int)$this->connection->getClient()->exists($lockKey) === 1;
	}
	
	/**
	 * Whether a client process is about to release its lock: it raises
	 * this key right before the write that releases it
	 */
	protected function isReleasing(
		Handler $session,
	): bool
	{
		return (int)$this->connection->getClient()
			->exists($this->clientKey('releasing', $session)) === 1;
	}
	
	/**
	 * A key a client process raises for the test, by name and session id
	 * (tests/Session/Handler/RedisJson/Client.file.php builds the same)
	 */
	protected function clientKey(
		string $name,
		Handler $session,
	): string
	{
		return self::PREFIX . ':' . $name . ':' . $session->getSessionId();
	}
	
	/**
	 * Deletes the keys a client process raised for a session
	 */
	protected function clearClientKeys(
		Handler $session,
	): void
	{
		$this->connection->getClient()->del(
			$this->clientKey('flag', $session),
			$this->clientKey('releasing', $session),
			$this->clientKey('reported', $session),
		);
	}
	
	public function roundTrip(): bool
	{
		$session = $this->session();
		$session->set(['basket', 'products'], ['a' => 1, 'b' => 2]);
		
		return $session->get(['basket', 'products']) === ['a' => 1, 'b' => 2];
	}
	
	public function typesSurviveTheRoundTrip(): bool
	{
		$values = [
			'int' => 42,
			'float' => 1.5,
			'bool' => true,
			'string' => 'täxt',
			'list' => [1, 2, 3],
			'map' => ['x' => 'y'],
		];
		
		$session = $this->session();
		$session->set(['types'], $values);
		
		return $session->get(['types']) === $values;
	}
	
	public function nestedSetCreatesParents(): bool
	{
		$session = $this->session();
		$session->set(['a', 'b', 'c'], 1);
		
		return $session->get(['a']) === ['b' => ['c' => 1]];
	}
	
	public function scalarParentIsOverwritten(): bool
	{
		$session = $this->session();
		$session->set(['a'], 5);
		$session->set(['a', 'b'], 1);
		
		return $session->get(['a', 'b']) === 1;
	}
	
	public function specialCharactersInKeys(): bool
	{
		$session = $this->session();
		$session->set(['we"ird', 'do.t\\ted'], 'x');
		
		return $session->get(['we"ird', 'do.t\\ted']) === 'x'
			&& $session->has(['we"ird', 'do.t\\ted']) === true;
	}
	
	/**
	 * INTEGER segments address json array elements; numeric STRINGS
	 * stay object keys - only the array path form carries real indices
	 */
	public function integerSegmentsAddressArrayElements(): bool
	{
		$session = $this->session();
		$session->set(['items'], ['a', 'b', 'c']);
		
		$read = $session->get(['items', 1]);
		$session->set(['items', 1], 'B');
		$session->increment(['nums', 'list']); // creates nums.list = 1
		
		$stringKey = $this->session();
		$stringKey->set(['map', '0'], 'zero'); // an object key, not an index
		
		return $read === 'b'
			&& $session->get(['items', 1]) === 'B'
			&& $session->get(['items']) === ['a', 'B', 'c']
			&& $session->node(['items'])[2] === 'c'
			&& $stringKey->get(['map']) === ['0' => 'zero'];
	}
	
	public function missingValueIsNull(): bool
	{
		$session = $this->session();
		
		return $session->get(['nothing', 'here']) === null
			&& $session->has(['nothing']) === false;
	}
	
	public function hasAndRemove(): bool
	{
		$session = $this->session();
		$session->set(['a', 'b'], null);
		
		$had = $session->has(['a', 'b']); // null value still exists
		$session->remove(['a', 'b']);
		
		return $had === true
			&& $session->has(['a', 'b']) === false
			&& $session->has(['a']) === true;
	}
	
	/**
	 * remove() takes a path, a namespace, the root or a missing path, and
	 * never creates the document it removes from
	 */
	public function removeNeverCreatesTheDocument(): bool
	{
		$session = $this->session();
		$session->set(['a', 'b'], 1);
		$session->set(['ns'], ['x' => 1, 'y' => 2]);
		
		$session->remove(['a', 'b']);
		$session->remove(['ns']);
		$session->remove(['missing', 'path']);
		$kept = $session->get(['a']) === []
			&& $session->has(['ns']) === false
			&& $session->exists() === true;
		
		$session->remove([]);
		$rootRemoved = $session->exists() === false;
		
		$unwritten = $this->session();
		$unwritten->remove(['x']);
		$pathOnNothing = $unwritten->exists() === false;
		$unwritten->remove([]);
		
		return $kept === true
			&& $rootRemoved === true
			&& $pathOnNothing === true
			&& $unwritten->exists() === false;
	}
	
	public function removeOfAValueLockedByThisRequestReleasesTheLock(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		$session->getLocked(['v']);
		
		$session->remove(['v']);
		
		$lockKey = self::PREFIX . ':'
			. $session->getSessionId() . ':v:lock';
		
		return $session->has(['v']) === false
			&& (int)$this->connection->getClient()->exists($lockKey) === 0;
	}
	
	public function documentIsCreatedLazily(): bool
	{
		$session = $this->session();
		
		$before = $session->exists();
		$session->get(['anything']); // reads do not create the document
		$beforeWrite = $session->exists();
		$session->set(['anything'], 1);
		
		return $before === false
			&& $beforeWrite === false
			&& $session->exists() === true;
	}
	
	public function metaCreatedIsStamped(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		
		$all = $session->all();
		
		return ($all['a'] ?? null) === 1
			&& is_int($all[Handler::KEY_META]['created'] ?? null);
	}
	
	public function rootWriteReplacesTheDocument(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$session->set([], ['only' => 1]);
		
		return $session->all() === ['only' => 1]
			&& $session->get(['only']) === 1;
	}
	
	public function increments(): bool
	{
		$session = $this->session();
		
		return $session->increment(['counter']) === 1
			&& $session->increment(['counter'], 2) === 3
			&& $session->increment(['stats', 'ratio'], 0.5) == 0.5
			&& $session->get(['counter']) === 3;
	}
	
	public function expirationIsApplied(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		
		$ttl = $this->connection->getClient()
			->pttl(self::PREFIX . ':' . $session->getSessionId());
		
		return $ttl > 0 && $ttl <= 60000;
	}
	
	public function renameMovesTheDocument(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		
		$oldSessionId = $session->getSessionId();
		$newSessionId = bin2hex(random_bytes(16));
		
		$renamed = $session->rename($newSessionId);
		
		return $renamed === true
			&& $session->getSessionId() === $newSessionId
			&& (int)$this->connection->getClient()
				->exists(self::PREFIX . ':' . $oldSessionId) === 0
			&& $session->get(['a']) === 1;
	}
	
	public function renameCanKeepTheOldDocument(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		
		$oldSessionId = $session->getSessionId();
		$renamed = $session->rename(bin2hex(random_bytes(16)), false);
		
		$oldExists = (int)$this->connection->getClient()
			->exists(self::PREFIX . ':' . $oldSessionId) === 1;
		$this->connection->getClient()
			->del(self::PREFIX . ':' . $oldSessionId);
		
		return $renamed === true
			&& $oldExists === true
			&& $session->get(['a']) === 1;
	}
	
	public function destroyDeletesTheDocument(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$session->destroy();
		
		return $session->exists() === false;
	}
	
	/**
	 * A request that was already running when another one logged out
	 * must not bring the destroyed id back with its next write
	 */
	public function aWriteAfterDestroyIsDropped(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$other = $this->bind((string)$session->getSessionId());
		
		$session->destroy();
		$other->set(['b'], 2);
		
		return $other->exists() === false;
	}
	
	public function everyWriteAfterDestroyIsDropped(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$other = $this->bind((string)$session->getSessionId());
		
		$session->destroy();
		
		$other->increment(['counter']);
		$afterIncrement = $other->exists();
		$other->append(['log'], 'entry');
		$afterAppend = $other->exists();
		$other->update(['v'], static fn(mixed $value): int => 7);
		$afterUpdate = $other->exists();
		
		// a removal from a destroyed id finds nothing to remove either way:
		// a document that still carries a value next to its mark shows that
		// remove() is refused by the mark
		$marked = $this->session();
		$marked->set(['a'], 1);
		$markedId = (string)$marked->getSessionId();
		$this->connection->getClient()
			->set($this->markKey($markedId), '1', ['EX' => 60]);
		$late = $this->bind($markedId);
		$late->remove(['a']);
		
		// a read of the marked id reads nothing: the document itself shows the value
		$kept = $this->connection->getClient()
			->rawCommand('JSON.GET', self::PREFIX . ':' . $markedId, '$.a');
		
		return $afterIncrement === false
			&& $afterAppend === false
			&& $afterUpdate === false
			&& $other->exists() === false
			&& $kept === '[1]';
	}
	
	/**
	 * A late write to the old id after an id regeneration is dropped,
	 * and the moved document does not receive it either
	 */
	public function aWriteToTheOldIdAfterRenameIsDropped(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$other = $this->bind((string)$session->getSessionId());
		
		$session->rename(bin2hex(random_bytes(16)));
		$other->set(['b'], 2);
		
		return $other->exists() === false
			&& $session->get(['b']) === null
			&& $session->get(['a']) === 1;
	}
	
	/**
	 * The old id is retired even when there was no document to move
	 */
	public function aWriteToTheOldIdOfAnUnwrittenSessionAfterRenameIsDropped(): bool
	{
		$session = $this->session();
		$other = $this->bind((string)$session->getSessionId());
		
		$renamed = $session->rename(bin2hex(random_bytes(16)));
		$other->set(['b'], 2);
		
		return $renamed === false
			&& $other->exists() === false
			&& $session->exists() === false;
	}
	
	public function renameThatKeepsTheOldDocumentDoesNotRetireTheOldId(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$oldSessionId = (string)$session->getSessionId();
		$other = $this->bind($oldSessionId);
		
		$session->rename(bin2hex(random_bytes(16)), false);
		$other->set(['b'], 2);
		
		return $other->get(['b']) === 2
			&& $session->get(['b']) === null
			&& (int)$this->connection->getClient()
				->exists($this->markKey($oldSessionId)) === 0;
	}
	
	/**
	 * The request that destroyed or renamed goes on under its new id - the
	 * service opens a fresh id after destroy()
	 */
	public function theRequestThatRetiredAnIdWritesUnderItsNewOne(): bool
	{
		$destroyed = $this->session();
		$destroyed->set(['a'], 1);
		$destroyed->destroy();
		$destroyed->open(bin2hex(random_bytes(16)));
		$destroyed->set(['b'], 2);
		
		$renamed = $this->session();
		$renamed->set(['a'], 1);
		$renamed->rename(bin2hex(random_bytes(16)));
		$renamed->set(['b'], 2);
		
		return $destroyed->get(['a']) === null
			&& $destroyed->get(['b']) === 2
			&& $renamed->get(['a']) === 1
			&& $renamed->get(['b']) === 2;
	}
	
	/**
	 * A dropped write answers like a write to nothing: increment() and
	 * append() return null, update() returns the updater's value without
	 * storing it, and releases its lock
	 */
	public function aDroppedWriteReturnsNothing(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$other = $this->bind((string)$session->getSessionId());
		
		$session->destroy();
		
		$incremented = $other->increment(['counter']);
		$appended = $other->append(['log'], 'entry');
		$updated = $other->update(['v'], static fn(mixed $value): int => 7);
		
		$lockKey = self::PREFIX . ':'
			. $other->getSessionId() . ':v:lock';
		
		return $incremented === null
			&& $appended === null
			&& $updated === 7
			&& $other->get(['v']) === null
			&& (int)$this->connection->getClient()->exists($lockKey) === 0;
	}
	
	/**
	 * destroy() and rename() leave a mark that expires by itself; once it
	 * is gone, the id takes a first write like any unused id
	 */
	public function theRetiredMarkExpiresByItself(): bool
	{
		$client = $this->connection->getClient();
		
		$destroyed = $this->session();
		$destroyed->set(['a'], 1);
		$destroyedId = (string)$destroyed->getSessionId();
		$destroyed->destroy();
		$destroyedTtl = (int)$client->pttl($this->markKey($destroyedId));
		
		$renamed = $this->session();
		$renamed->set(['a'], 1);
		$renamedId = (string)$renamed->getSessionId();
		$renamed->rename(bin2hex(random_bytes(16)));
		$renamedTtl = (int)$client->pttl($this->markKey($renamedId));
		
		// the mark gone, as after its lifetime
		$client->del($this->markKey($destroyedId));
		$late = $this->bind($destroyedId);
		$late->set(['b'], 2);
		
		return $destroyedTtl > 0
			&& $renamedTtl > 0
			&& $destroyedTtl > (Handler::RETIRED_SECONDS - 10) * 1000
			&& $destroyedTtl <= Handler::RETIRED_SECONDS * 1000
			&& $renamedTtl > (Handler::RETIRED_SECONDS - 10) * 1000
			&& $renamedTtl <= Handler::RETIRED_SECONDS * 1000
			&& $late->get(['b']) === 2;
	}
	
	public function readsOfARetiredIdFindNothing(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$other = $this->bind((string)$session->getSessionId());
		
		$session->destroy();
		
		return $other->get(['a']) === null
			&& $other->has(['a']) === false
			&& $other->getMany([['a'], ['b']]) === ['a' => null, 'b' => null]
			&& $other->peek(['a']) instanceof Node
			&& $other->all() === []
			&& $other->exists() === false;
	}
	
	/**
	 * session_rename called with two keys moves the document and sets
	 * no mark
	 */
	public function renameStillTakesTwoKeys(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$oldSessionId = (string)$session->getSessionId();
		$newSessionId = bin2hex(random_bytes(16));
		
		$functions = new Functions(
			Handler::LIBRARIES,
			$this->connection,
			self::PREFIX,
		);
		$renamed = $functions->call('session_rename', [
			self::PREFIX . ':' . $oldSessionId,
			self::PREFIX . ':' . $newSessionId,
		], [60000]);
		
		$moved = $this->bind($newSessionId);
		$client = $this->connection->getClient();
		
		return (int)$renamed === 1
			&& (int)$client->exists(self::PREFIX . ':' . $oldSessionId) === 0
			&& $moved->get(['a']) === 1
			&& (int)$client->exists($this->markKey($oldSessionId)) === 0;
	}
	
	/**
	 * session_rename on an id whose mark already exists answers -1 and
	 * does nothing: no move, no new document, the mark keeps its lifetime
	 */
	public function renameOfAnIdThatIsAlreadyRetiredDoesNothing(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$oldSessionId = (string)$session->getSessionId();
		$newSessionId = bin2hex(random_bytes(16));
		$client = $this->connection->getClient();
		
		// a mark with a lifetime the function would not give it
		$client->set($this->markKey($oldSessionId), '1', ['PX' => 100000]);
		
		$functions = new Functions(
			Handler::LIBRARIES,
			$this->connection,
			self::PREFIX,
		);
		$renamed = $functions->call('session_rename', [
			self::PREFIX . ':' . $oldSessionId,
			self::PREFIX . ':' . $newSessionId,
			$this->markKey($oldSessionId),
		], [60000, Handler::RETIRED_SECONDS * 1000]);
		
		$markTtl = (int)$client->pttl($this->markKey($oldSessionId));
		$newExists = (int)$client->exists(self::PREFIX . ':' . $newSessionId);
		$client->del(self::PREFIX . ':' . $newSessionId);
		
		// a read of the marked id reads nothing: the document itself shows it stayed
		$kept = $client->rawCommand('JSON.GET', self::PREFIX . ':' . $oldSessionId, '$.a');
		
		return (int)$renamed === -1
			&& $kept === '[1]'
			&& $newExists === 0
			&& $markTtl > 0
			&& $markTtl <= 100000;
	}
	
	/**
	 * A request on an id that another request destroyed or renamed cannot
	 * take a new id: rename() answers false, the handler keeps the old id,
	 * no document and no activity entry appear under the new one, and its
	 * writes are still dropped; keeping the old document changes nothing
	 */
	public function aRequestOnAnEndedIdCannotTakeANewId(): bool
	{
		$client = $this->connection->getClient();
		$activityKey = self::PREFIX . ':' . Handler::TYPE_ACTIVITY;
		
		$destroyed = $this->session();
		$destroyed->set(['a'], 1);
		$destroyedId = (string)$destroyed->getSessionId();
		$afterDestroy = $this->bind($destroyedId);
		$destroyed->destroy();
		
		$newAfterDestroy = bin2hex(random_bytes(16));
		$renamedAfterDestroy = $afterDestroy->rename($newAfterDestroy);
		$afterDestroy->set(['b'], 2);
		
		$renamed = $this->session();
		$renamed->set(['a'], 1);
		$renamedId = (string)$renamed->getSessionId();
		$afterRename = $this->bind($renamedId);
		$keeping = $this->bind($renamedId);
		$renamed->rename(bin2hex(random_bytes(16)));
		
		$newAfterRename = bin2hex(random_bytes(16));
		$renamedAfterRename = $afterRename->rename($newAfterRename);
		$newKeeping = bin2hex(random_bytes(16));
		$renamedKeeping = $keeping->rename($newKeeping, false);
		
		$created = (int)$client->exists(
			self::PREFIX . ':' . $newAfterDestroy,
			self::PREFIX . ':' . $newAfterRename,
			self::PREFIX . ':' . $newKeeping,
		);
		$active = $client->zScore($activityKey, $newAfterDestroy) !== false
			|| $client->zScore($activityKey, $newAfterRename) !== false
			|| $client->zScore($activityKey, $newKeeping) !== false;
		
		return $renamedAfterDestroy === false
			&& $afterDestroy->getSessionId() === $destroyedId
			&& $afterDestroy->exists() === false
			&& $renamedAfterRename === false
			&& $afterRename->getSessionId() === $renamedId
			&& $renamedKeeping === false
			&& $keeping->getSessionId() === $renamedId
			&& $created === 0
			&& $active === false
			&& $renamed->get(['a']) === 1;
	}
	
	/**
	 * The handler remembers a refusal by the retired mark that this request
	 * met - a dropped write, a refused rename or a read that read nothing:
	 * a request that only read reports it too
	 */
	public function theHandlerRemembersARefusalByTheMark(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$sessionId = (string)$session->getSessionId();
		$reader = $this->bind($sessionId);
		$writer = $this->bind($sessionId);
		$renamer = $this->bind($sessionId);
		
		$live = $session->isRetired();
		$session->destroy();
		
		$reader->get(['a']);
		$reader->has(['a']);
		$reader->getMany([['a'], ['b']]);
		$reader->peek(['a']);
		$writer->set(['b'], 2);
		$renamer->rename(bin2hex(random_bytes(16)));
		
		return $live === false
			&& $reader->isRetired() === true
			&& $writer->isRetired() === true
			&& $renamer->isRetired() === true;
	}
	
	/**
	 * A write held back by another request's value lock lands after the
	 * wait, and that refusal is not one by the retired mark
	 */
	public function aWriteThatWaitedForALockIsNoRefusalByTheMark(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		
		// a lock of another request, gone after 300ms
		$this->connection->getClient()->set(self::PREFIX . ':'
			. $session->getSessionId() . ':v:lock', 'foreign', ['PX' => 300]);
		
		$start = microtime(true);
		$session->set(['v'], 'new');
		$elapsed = microtime(true) - $start;
		
		return $elapsed >= 0.2
			&& $session->get(['v']) === 'new'
			&& $session->isRetired() === false;
	}
	
	/**
	 * A write to an ended id is dropped at once, also while a third request
	 * holds a lock on the value or on the whole session: the mark is checked
	 * first and is never waited for
	 */
	public function aWriteToAnEndedIdIsDroppedWithoutWaitingForALock(): bool
	{
		$client = $this->connection->getClient();
		
		foreach([['v'], []] as $lockedPath)
		{
			$session = $this->session();
			$session->set(['v'], 'old');
			$late = $this->bind((string)$session->getSessionId());
			$session->destroy();
			
			// held longer than the write may take
			$lockKey = self::PREFIX . ':' . $late->getSessionId()
				. ($lockedPath === [] ? '' : ':' . implode('.', $lockedPath)) . ':lock';
			$client->set($lockKey, 'foreign', ['PX' => 1500]);
			
			$start = microtime(true);
			$late->set(['v'], 'late');
			$elapsed = microtime(true) - $start;
			
			$held = $this->isLocked($late, $lockedPath);
			$client->del($lockKey);
			
			if($elapsed >= 0.5
				|| $held === false
				|| $late->isRetired() === false
				|| $late->exists() === true)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * destroy() and a fresh id give a request on an ended id a new start:
	 * its writes land again and it no longer reports the refusal
	 */
	public function destroyGivesARequestOnAnEndedIdAFreshStart(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$other = $this->bind((string)$session->getSessionId());
		
		$session->destroy();
		$other->set(['b'], 2);
		$refused = $other->isRetired();
		
		$other->destroy();
		$other->open(bin2hex(random_bytes(16)));
		$other->set(['c'], 3);
		
		return $refused === true
			&& $other->isRetired() === false
			&& $other->get(['c']) === 3
			&& $other->get(['b']) === null
			&& $other->get(['a']) === null;
	}
	
	/**
	 * Once the mark has expired, a rename of the old id lands and the
	 * handler, now on a fresh id, no longer reports the refusal it met
	 */
	public function aRenameThatLandsClearsTheRefusal(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$sessionId = (string)$session->getSessionId();
		$other = $this->bind($sessionId);
		
		$session->destroy();
		$other->set(['b'], 2);
		$refused = $other->isRetired();
		
		// the mark gone, as after its lifetime
		$this->connection->getClient()->del($this->markKey($sessionId));
		$newSessionId = bin2hex(random_bytes(16));
		$other->rename($newSessionId);
		$other->set(['c'], 3);
		
		return $refused === true
			&& $other->getSessionId() === $newSessionId
			&& $other->isRetired() === false
			&& $other->get(['c']) === 3;
	}
	
	/**
	 * A regeneration marks the old id with the new one, also when there was
	 * no document to move: the new id may be written right after
	 */
	public function aRegenerationMarksTheOldIdWithTheNewOne(): bool
	{
		$client = $this->connection->getClient();
		
		$written = $this->session();
		$written->set(['a'], 1);
		$writtenId = (string)$written->getSessionId();
		$writtenNewId = bin2hex(random_bytes(16));
		$written->rename($writtenNewId);
		
		$unwritten = $this->session();
		$unwrittenId = (string)$unwritten->getSessionId();
		$unwrittenNewId = bin2hex(random_bytes(16));
		$unwritten->rename($unwrittenNewId);
		
		return $client->get($this->markKey($writtenId)) === $writtenNewId
			&& $client->get($this->markKey($unwrittenId)) === $unwrittenNewId;
	}
	
	/**
	 * A logout from a request still on the old id, after another request
	 * moved the session to a new id, ends the new id too: its document and
	 * activity entry are gone, its mark refuses writes and renames, and the
	 * old id's mark still names it
	 */
	public function aLogoutThatLostToARegenerationEndsTheNewIdToo(): bool
	{
		$client = $this->connection->getClient();
		$activityKey = self::PREFIX . ':' . Handler::TYPE_ACTIVITY;
		
		$session = $this->session();
		$session->set(['a'], 1);
		$oldSessionId = (string)$session->getSessionId();
		$late = $this->bind($oldSessionId);
		$newSessionId = bin2hex(random_bytes(16));
		$session->rename($newSessionId);
		
		$late->destroy();
		
		$gone = (int)$client->exists(self::PREFIX . ':' . $newSessionId) === 0;
		$marked = (int)$client->exists($this->markKey($newSessionId)) === 1;
		$inactive = $client->zScore($activityKey, $newSessionId) === false;
		$pointer = $client->get($this->markKey($oldSessionId));
		
		// a third request on the new id, then the request that moved the session
		$third = $this->bind($newSessionId);
		$third->set(['b'], 2);
		$renamedAgain = $session->rename(bin2hex(random_bytes(16)));
		
		return $gone === true
			&& $marked === true
			&& $inactive === true
			&& $pointer === $newSessionId
			&& $third->exists() === false
			&& $third->isRetired() === true
			&& $renamedAgain === false
			&& $session->getSessionId() === $newSessionId;
	}
	
	/**
	 * Two regenerations, then a logout from a request still on the first id:
	 * every id the session was moved through is ended, the last one included
	 */
	public function aLogoutEndsEveryIdTheSessionWasMovedThrough(): bool
	{
		$client = $this->connection->getClient();
		
		$session = $this->session();
		$session->set(['a'], 1);
		$late = $this->bind((string)$session->getSessionId());
		$secondId = bin2hex(random_bytes(16));
		$thirdId = bin2hex(random_bytes(16));
		$session->rename($secondId);
		$session->rename($thirdId);
		
		$late->destroy();
		$session->set(['b'], 2);
		
		return (int)$client->exists(self::PREFIX . ':' . $thirdId) === 0
			&& (int)$client->exists($this->markKey($secondId)) === 1
			&& (int)$client->exists($this->markKey($thirdId)) === 1
			&& $session->exists() === false
			&& $session->isRetired() === true;
	}
	
	/**
	 * Another request moves the session on while a logout goes from id to
	 * id: each step reads and sets one mark in one atomic call, so a move
	 * either lands before the step that reads it or is refused after it
	 */
	public function aRegenerationDuringALogoutIsFollowed(): bool
	{
		$client = $this->connection->getClient();
		
		$session = $this->session();
		$session->set(['a'], 1);
		$firstId = (string)$session->getSessionId();
		$secondId = bin2hex(random_bytes(16));
		$thirdId = bin2hex(random_bytes(16));
		$session->rename($secondId);
		
		// a request still on the first id that pauses after its first step
		$late = new class(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			$this->handlerConfig(),
		) extends Handler
		{
			public ?Closure $afterFirstStep = null;
			
			#[Override]
			protected function retire(
				string $sessionId,
			): ?string
			{
				$movedTo = parent::retire($sessionId);
				
				$hook = $this->afterFirstStep;
				$this->afterFirstStep = null;
				if($hook !== null)
				{
					$hook();
				}
				
				return $movedTo;
			}
		};
		$late->open($firstId);
		$this->sessions[] = $late;
		$this->opened[] = [self::PREFIX, $firstId];
		
		// the first id is ended by then, the second not yet
		$movedOn = null;
		$late->afterFirstStep = static function() use ($session, $thirdId, &$movedOn): void
		{
			$movedOn = $session->rename($thirdId);
		};
		$late->destroy();
		
		return $movedOn === true
			&& (int)$client->exists(self::PREFIX . ':' . $thirdId) === 0
			&& (int)$client->exists($this->markKey($secondId)) === 1
			&& (int)$client->exists($this->markKey($thirdId)) === 1;
	}
	
	/**
	 * destroy() marks with a value that is no session id, so a second
	 * logout on that id follows nothing: a document stored under that value
	 * stays
	 */
	public function aLogoutOfAnEndedIdFollowsNothing(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$sessionId = (string)$session->getSessionId();
		$late = $this->bind($sessionId);
		$session->destroy();
		
		$value = (string)$this->connection->getClient()
			->get($this->markKey($sessionId));
		$planted = $this->bind($value);
		$planted->set(['p'], 1);
		
		$late->destroy();
		
		return $value !== ''
			&& preg_match(Handler::SESSION_ID_PATTERN, $value) === 0
			&& $planted->get(['p']) === 1;
	}
	
	/**
	 * A mark whose value is no session id is not followed: no key is built
	 * from it, so a document stored under that name stays
	 */
	public function aMarkThatHoldsNoSessionIdIsNotFollowed(): bool
	{
		$client = $this->connection->getClient();
		$id = bin2hex(random_bytes(16));
		$values = [
			substr($id, 1),
			$id . 'a',
			'g' . substr($id, 1),
			$id . "\n",
			'{' . substr($id, 2) . '}',
		];
		
		foreach($values as $value)
		{
			$session = $this->session();
			$session->set(['a'], 1);
			$client->set($this->markKey((string)$session->getSessionId()),
				$value, ['EX' => 60]);
			$plantedKey = self::PREFIX . ':' . $value;
			$client->rawCommand('JSON.SET', $plantedKey, '$', '{"p":1}');
			
			$session->destroy();
			
			$kept = (int)$client->exists($plantedKey) === 1;
			$client->del($plantedKey);
			if($kept === false)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * destroy() ends its own id and at most SUCCESSOR_STEPS ids after it:
	 * the last id inside the limit is ended, the first one beyond it stays
	 */
	public function aLogoutFollowsAtMostTheStepLimit(): bool
	{
		$client = $this->connection->getClient();
		
		// one id more than a logout may reach, each with a document
		$sessions = [];
		for($step = 0; $step <= Handler::SUCCESSOR_STEPS + 1; $step++)
		{
			$sessions[$step] = $this->session();
			$sessions[$step]->set(['a'], $step);
		}
		
		// each mark names the next id, as a chain of regenerations leaves them
		for($step = 0; $step <= Handler::SUCCESSOR_STEPS; $step++)
		{
			$client->set($this->markKey((string)$sessions[$step]->getSessionId()),
				(string)$sessions[$step + 1]->getSessionId(), ['EX' => 60]);
		}
		
		$sessions[0]->destroy();
		
		$lastReached = (string)$sessions[Handler::SUCCESSOR_STEPS]->getSessionId();
		$beyond = (string)$sessions[Handler::SUCCESSOR_STEPS + 1]->getSessionId();
		
		return (int)$client->exists(self::PREFIX . ':' . $lastReached) === 0
			&& (int)$client->exists($this->markKey($lastReached)) === 1
			&& (int)$client->exists(self::PREFIX . ':' . $beyond) === 1
			&& (int)$client->exists($this->markKey($beyond)) === 0;
	}
	
	/**
	 * A caller that passes the mark without the new id: the move works and
	 * the mark names no successor
	 */
	public function renameWithTheMarkButWithoutTheNewIdNamesNoSuccessor(): bool
	{
		$session = $this->session();
		$session->set(['a'], 1);
		$oldSessionId = (string)$session->getSessionId();
		$newSessionId = bin2hex(random_bytes(16));
		
		$functions = new Functions(
			Handler::LIBRARIES,
			$this->connection,
			self::PREFIX,
		);
		$renamed = $functions->call('session_rename', [
			self::PREFIX . ':' . $oldSessionId,
			self::PREFIX . ':' . $newSessionId,
			$this->markKey($oldSessionId),
		], [60000, Handler::RETIRED_SECONDS * 1000]);
		
		$moved = $this->bind($newSessionId);
		
		return (int)$renamed === 1
			&& $moved->get(['a']) === 1
			&& $this->connection->getClient()
				->get($this->markKey($oldSessionId)) === Handler::RETIRED_NO_SUCCESSOR;
	}
	
	/**
	 * A regeneration that keeps the old document still switches a session
	 * that was never written to the new id, and marks nothing
	 */
	public function aRegenerationThatKeepsTheOldIdSwitchesAnUnwrittenSession(): bool
	{
		$client = $this->connection->getClient();
		
		$session = $this->session();
		$oldSessionId = (string)$session->getSessionId();
		$newSessionId = bin2hex(random_bytes(16));
		
		$renamed = $session->rename($newSessionId, false);
		
		return $renamed === false
			&& $session->getSessionId() === $newSessionId
			&& $session->isRetired() === false
			&& (int)$client->exists(self::PREFIX . ':' . $newSessionId) === 0
			&& (int)$client->exists($this->markKey($oldSessionId)) === 0;
	}
	
	/**
	 * session_copy checks the mark and copies in one atomic step: -1 and
	 * nothing created on an ended id, 0 without a document, 1 for a copy
	 * with the session lifetime beside the kept old document
	 */
	public function theCopyIsRefusedOnAnEndedIdInTheSameStep(): bool
	{
		$client = $this->connection->getClient();
		$functions = new Functions(
			Handler::LIBRARIES,
			$this->connection,
			self::PREFIX,
		);
		
		$session = $this->session();
		$session->set(['a'], 1);
		$sessionId = (string)$session->getSessionId();
		$copyKey = self::PREFIX . ':' . bin2hex(random_bytes(16));
		$refusedKey = self::PREFIX . ':' . bin2hex(random_bytes(16));
		$emptyKey = self::PREFIX . ':' . bin2hex(random_bytes(16));
		
		$copied = $functions->call('session_copy', [
			self::PREFIX . ':' . $sessionId,
			$copyKey,
			$this->markKey($sessionId),
		], [60000]);
		$copyTtl = (int)$client->pttl($copyKey);
		
		$unwrittenId = bin2hex(random_bytes(16));
		$nothing = $functions->call('session_copy', [
			self::PREFIX . ':' . $unwrittenId,
			$emptyKey,
			$this->markKey($unwrittenId),
		], [60000]);
		
		$client->set($this->markKey($sessionId), '1', ['EX' => 60]);
		$refused = $functions->call('session_copy', [
			self::PREFIX . ':' . $sessionId,
			$refusedKey,
			$this->markKey($sessionId),
		], [60000]);
		
		$created = (int)$client->exists($refusedKey, $emptyKey);
		$kept = (int)$client->exists(self::PREFIX . ':' . $sessionId) === 1;
		$client->del($copyKey, $refusedKey, $emptyKey);
		
		return (int)$copied === 1
			&& $copyTtl > 0
			&& $copyTtl <= 60000
			&& (int)$nothing === 0
			&& (int)$refused === -1
			&& $created === 0
			&& $kept === true;
	}
	
	/**
	 * stdClass is plain json data (Model::export() produces it) - it is
	 * stored per-path addressable and comes back as an array, exactly
	 * what Model::restore() takes
	 */
	public function stdClassBecomesAddressableJson(): bool
	{
		$export = new stdClass;
		$export->id = 18;
		$export->username = 'neo';
		$export->nested = new stdClass;
		$export->nested->deep = true;
		
		$session = $this->session();
		$session->set(['auth', 'user'], $export);
		
		return $session->get(['auth', 'user', 'username']) === 'neo'
			&& $session->get(['auth', 'user', 'nested']) === ['deep' => true]
			&& $session->get(['auth', 'user']) === [
				'id' => 18,
				'username' => 'neo',
				'nested' => ['deep' => true],
			];
	}
	
	/**
	 * A date is stored as readable data and comes back as a date
	 */
	public function datesSurviveAsReadableData(): bool
	{
		$date = new DateTime('2026-07-06 12:00:00');
		
		$session = $this->session();
		$session->set(['auth', 'return'], $date);
		
		$read = $session->get(['auth', 'return']);
		
		return $read instanceof DateTime
			&& $read == $date;
	}
	
	/**
	 * Ovos\Url, what an application stores as the return_url after a login,
	 * implements Storable: it is stored as its fields and comes back as a
	 * real instance
	 */
	public function storableObjectsSurviveAsReadableData(): bool
	{
		$url = new Url('account', 'orders');
		
		$session = $this->session();
		$session->set(['auth', 'return_url'], $url);
		
		$read = $session->get(['auth', 'return_url']);
		
		return $read instanceof Url
			&& $read == $url;
	}
	
	public function arrayObjectsBecomeAddressableJson(): bool
	{
		$session = $this->session();
		$session->set(['ns'], new ArrayObject([
			'a' => 1,
			'b' => ['c' => 2],
		]));
		
		// the whole point: nested path access INTO the stored object
		return $session->get(['ns', 'b', 'c']) === 2
			&& $session->get(['ns']) === ['a' => 1, 'b' => ['c' => 2]];
	}
	
	/**
	 * An ArrayObject is deep-normalized although it is JsonSerializable: a
	 * nested date round-trips as a date and a nested binary string survives
	 * - the reason the ArrayObject branch is checked before the
	 * JsonSerializable one
	 */
	public function arrayObjectIsDeepNormalized(): bool
	{
		$session = $this->session();
		$session->set(['ns'], new ArrayObject([
			'when' => new DateTime('2026-07-06 12:00:00'),
			'token' => "\x00\x01\xff\xfe",
		]));
		
		$when = $session->get(['ns', 'when']);
		
		return $when instanceof DateTime
			&& $when == new DateTime('2026-07-06 12:00:00')
			&& $session->get(['ns', 'token']) === "\x00\x01\xff\xfe";
	}
	
	public function lockedValueIsHeldAndReleasedBySet(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		
		$value = $session->getLocked(['v']);
		
		$lockKey = self::PREFIX . ':'
			. $session->getSessionId() . ':v:lock';
		$client = $this->connection->getClient();
		
		$lockedExists = (int)$client->exists($lockKey) === 1;
		$ownRead = $session->get(['v']); // own locks never block
		
		$session->set(['v'], 'new');
		$releasedBySet = (int)$client->exists($lockKey) === 0;
		
		return $value === 'old'
			&& $lockedExists === true
			&& $ownRead === 'old'
			&& $releasedBySet === true
			&& $session->get(['v']) === 'new';
	}
	
	public function lockCanBeReleasedWithoutWriting(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		$session->getLocked(['v']);
		
		$released = $session->releaseLock(['v']);
		
		$lockKey = self::PREFIX . ':'
			. $session->getSessionId() . ':v:lock';
		
		return $released === true
			&& (int)$this->connection->getClient()
				->exists($lockKey) === 0
			&& $session->get(['v']) === 'old';
	}
	
	public function journeyTimeline(): bool
	{
		$session = $this->session();
		$session->addAction('ticket bought', ['ticket' => 42]);
		$session->addRequest('GET', '/tickets');
		
		$journey = $session->getJourney();
		
		return count($journey) === 2
			&& $journey[0]['type'] === Handler::JOURNEY_ACTION
			&& $journey[0]['action'] === 'ticket bought'
			&& $journey[0]['data']['ticket'] === 42
			&& is_int($journey[0]['t'])
			&& $journey[1]['type'] === Handler::JOURNEY_REQUEST
			&& $journey[1]['method'] === 'GET'
			&& $journey[1]['url'] === '/tickets';
	}
	
	public function journeyIsTrimmedToTheLimit(): bool
	{
		$session = $this->session();
		for($action = 0; $action < 7; $action++)
		{
			$session->addAction('a' . $action);
		}
		
		$journey = $session->getJourney();
		
		// config limit is 5 - the two oldest entries were dropped
		return count($journey) === 5
			&& $journey[0]['action'] === 'a2'
			&& $journey[4]['action'] === 'a6';
	}
	
	public function activeSessionsAreCounted(): bool
	{
		// an isolated (but fixed - each prefix loads its own function
		// library) prefix keeps the activity set deterministic
		$prefix = self::PREFIX . ':count';
		
		try
		{
			$first = $this->session($prefix);
			$first->set(['a'], 1); // touches
			$one = $first->countActive() === 1;
			
			// a session with a document stored by an earlier request
			$second = $this->session($prefix);
			$this->connection->getClient()->rawCommand('JSON.SET',
				$prefix . ':' . $second->getSessionId(), '$', '{"a":1}');
			$second->get(['a']); // reads touch too
			$two = $second->countActive() === 2;
			
			return $one && $two;
		}
		finally
		{
			$client = $this->connection->getClient();
			if($keys = $client->keys($prefix . '*'))
			{
				$client->del($keys);
			}
		}
	}
	
	public function peekMaterializesScalarsOnly(): bool
	{
		$session = $this->session();
		$session->set(['flag'], true);
		$session->set(['count'], 42);
		$session->set(['nothing'], null);
		$session->set(['ns'], ['a' => 1]);
		$session->set(['when'], new DateTime('2026-07-06'));
		
		return $session->peek(['flag']) === true
			&& $session->peek(['count']) === 42
			&& $session->peek(['nothing']) === null
			&& $session->peek(['ns']) instanceof Node
			&& $session->peek(['missing']) instanceof Node
			&& $session->peek(['when']) instanceof Node; // a stored date is a map: it stays lazy
	}
	
	public function appendsToLists(): bool
	{
		$session = $this->session();
		
		$first = $session->append(['basket', 'products'], 'a');
		$second = $session->append(['basket', 'products'], 'b');
		
		// a scalar in the way is replaced by a fresh list
		$session->set(['x'], 5);
		$overwritten = $session->append(['x'], 'a');
		
		return $first === 1
			&& $second === 2
			&& $session->get(['basket', 'products']) === ['a', 'b']
			&& $overwritten === 1
			&& $session->get(['x']) === ['a'];
	}
	
	public function appendTrimsToTheLimit(): bool
	{
		$session = $this->session();
		
		$length = null;
		for($entry = 0; $entry < 5; $entry++)
		{
			$length = $session->append(['log'], 'e' . $entry, 3);
		}
		
		return $length === 3
			&& $session->get(['log']) === ['e2', 'e3', 'e4'];
	}
	
	public function updateAppliesAndReleases(): bool
	{
		$session = $this->session();
		$session->set(['counter'], 1);
		
		$result = $session->update(['counter'],
			fn(mixed $value): mixed => $value + 1);
		
		$lockKey = self::PREFIX . ':'
			. $session->getSessionId() . ':counter:lock';
		
		return $result === 2
			&& $session->get(['counter']) === 2
			&& (int)$this->connection->getClient()->exists($lockKey) === 0;
	}
	
	public function updateReleasesTheLockOnFailure(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'kept');
		
		try
		{
			$session->update(['v'], function(): void
			{
				throw new RuntimeException('updater failed');
			});
			
			return false;
		}
		catch(RuntimeException)
		{
		}
		
		$lockKey = self::PREFIX . ':'
			. $session->getSessionId() . ':v:lock';
		
		return (int)$this->connection->getClient()->exists($lockKey) === 0
			&& $session->get(['v']) === 'kept';
	}
	
	/**
	 * RULE: an update() whose lock ran out while its updater worked writes
	 * nothing: it throws, the value another request wrote meanwhile stays,
	 * and the lock that request took since stays held.
	 * Falsify: let the Lua guard of a write skip the look for a lock that
	 * ran out.
	 */
	public function anUpdateWhoseLockRanOutWritesNothing(): bool
	{
		$sessionId = bin2hex(random_bytes(16));
		$session = $this->bind($sessionId, config: new ArrayObject([
			'lifetime' => 60,
			'lock' => [
				'enabled' => true,
				'lock_ttl_ms' => 200,
				'wait_attempts' => 1,
			],
		]));
		// another request on the same session
		$other = $this->bind($sessionId);
		$session->set(['v'], 'before');
		
		$thrown = null;
		try
		{
			$session->update(['v'], static function() use ($other): mixed
			{
				// the updater outlives the lock; meanwhile the other request writes and locks
				usleep(300000);
				$other->set(['v'], 'other');
				$other->getLocked(['v']);
				
				return 'mine';
			});
		}
		catch(Exception $exception)
		{
			$thrown = $exception->getMessage();
		}
		
		return $thrown === 'The session lock of "v" ran out before the write to "v": nothing was written.'
			&& $other->get(['v']) === 'other'
			&& $other->releaseLock(['v']) === true;
	}
	
	public function getManyReadsSeveralPathsAtOnce(): bool
	{
		$session = $this->session();
		$session->set(['a', 'b'], 1);
		$session->set(['c'], 'two');
		
		$values = $session->getMany([['a', 'b'], ['c'], ['missing']]);
		
		return $values === [
			'a.b' => 1,
			'c' => 'two',
			'missing' => null,
		];
	}
	
	public function ancestorLockCoversDescendants(): bool
	{
		$session = $this->session();
		$session->set(['basket', 'products'], ['a']);
		
		// a lock on the PARENT held by another request, expiring shortly
		$lockKey = self::PREFIX . ':'
			. $session->getSessionId() . ':basket:lock';
		$this->connection->getClient()
			->set($lockKey, 'foreign', ['PX' => 400]);
		
		$start = microtime(true);
		$value = $session->get(['basket', 'products']);
		$elapsed = microtime(true) - $start;
		
		// the child read waited for the foreign parent lock to go away
		return $value === ['a']
			&& $elapsed >= 0.3;
	}
	
	public function ownAncestorLockDoesNotBlock(): bool
	{
		$session = $this->session();
		$session->set(['basket', 'products'], ['a']);
		$session->getLocked(['basket']);
		
		$start = microtime(true);
		$value = $session->get(['basket', 'products']);
		$elapsed = microtime(true) - $start;
		
		$session->set(['basket'], ['products' => ['a', 'b']]);
		
		return $value === ['a']
			&& $elapsed < 0.2
			&& $session->get(['basket', 'products']) === ['a', 'b'];
	}
	
	public function binaryStringsSurvive(): bool
	{
		$binary = "\x00\x01\xff\xfe";
		
		$session = $this->session();
		$session->set(['token'], $binary);
		
		return $session->get(['token']) === $binary;
	}
	
	public function garbageCollectsStaleActivity(): bool
	{
		// an isolated (fixed, see activeSessionsAreCounted) prefix
		$prefix = self::PREFIX . ':gc';
		
		try
		{
			$session = $this->session($prefix);
			$session->set(['a'], 1); // touches: a fresh activity member
			
			// a member whose session expired long ago (lifetime is 60)
			$this->connection->getClient()->zAdd($prefix . ':activity',
				time() - 3600, 'stalestalestale');
			
			return $session->gc() === 1
				&& $session->countActive() === 1;
		}
		finally
		{
			$client = $this->connection->getClient();
			if($keys = $client->keys($prefix . '*'))
			{
				$client->del($keys);
			}
		}
	}
	
	/**
	 * A writer process locks the value and writes it after a pause; a
	 * plain get() in this process must wait for that write and return
	 * the NEW value instead of the stale one
	 */
	public function parallelReaderWaitsForTheLockedValue(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		
		$process = Parallel::spawn($this->clientCommand('writer', $session));
		if($process === null)
		{
			return false;
		}
		
		try
		{
			// wait until the writer process actually holds the value lock
			$flagKey = self::PREFIX . ':flag:' . $session->getSessionId();
			$client = $this->connection->getClient();
			
			$locked = false;
			for($attempt = 0; $attempt < 200; $attempt++)
			{
				if((int)$client->exists($flagKey) === 1)
				{
					$locked = true;
					
					break;
				}
				usleep(50000);
			}
			if($locked === false)
			{
				return false;
			}
			
			$start = microtime(true);
			$value = $session->get(['v']);
			$elapsed = microtime(true) - $start;
			
			// the writer sleeps 700ms while holding the lock: a correct
			// reader waited for the release and saw the new value
			return $value === 'new'
				&& $elapsed >= 0.2;
		}
		finally
		{
			Parallel::close($process);
			$this->connection->getClient()
				->del(self::PREFIX . ':flag:' . $session->getSessionId());
		}
	}
	
	/**
	 * A blind write must not sail past a value lock held by another
	 * process: the Lua side refuses atomically, the writer waits for
	 * the release and retries - the write lands AFTER the holder's own
	 */
	public function parallelWriterWaitsForTheLockedValue(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		
		$process = Parallel::spawn($this->clientCommand('writer', $session));
		if($process === null)
		{
			return false;
		}
		
		try
		{
			// wait until the writer process actually holds the value lock
			$flagKey = self::PREFIX . ':flag:' . $session->getSessionId();
			$client = $this->connection->getClient();
			
			$locked = false;
			for($attempt = 0; $attempt < 200; $attempt++)
			{
				if((int)$client->exists($flagKey) === 1)
				{
					$locked = true;
					
					break;
				}
				usleep(50000);
			}
			if($locked === false)
			{
				return false;
			}
			
			$start = microtime(true);
			$session->set(['v'], 'mine');
			$elapsed = microtime(true) - $start;
			
			// the holder keeps the lock for 700ms and writes "new" on
			// release: a guarded write waited and won as the LAST writer
			return $session->get(['v']) === 'mine'
				&& $elapsed >= 0.2;
		}
		finally
		{
			Parallel::close($process);
			$this->connection->getClient()
				->del(self::PREFIX . ':flag:' . $session->getSessionId());
		}
	}
	
	/**
	 * RULE: getMany() reads once none of its paths is covered by another
	 * request's lock: with two values locked by two other processes, it
	 * waits for both releases and answers both written values.
	 * Falsify: let Store::untilFree() send the call past the locks after
	 * its first wait.
	 */
	public function getManyWaitsUntilNoPathIsLocked(): bool
	{
		$session = $this->session();
		$session->set(['a'], 'old');
		$session->set(['b'], 'old');
		
		// "b" is held for 2500ms, "a" for 600ms from a later start: "a" goes first
		$second = Parallel::spawn($this->clientCommand('second', $session));
		$first = null;
		
		try
		{
			if($second === null
				|| $this->waitForFlag($session, 'flag-second') === false)
			{
				return false;
			}
			
			$first = Parallel::spawn($this->clientCommand('first', $session));
			if($first === null
				|| $this->waitForFlag($session, 'flag-first') === false)
			{
				return false;
			}
			
			return $session->getMany([['a'], ['b']]) === ['a' => 'new', 'b' => 'new'];
		}
		finally
		{
			Parallel::close($first);
			Parallel::close($second);
			$this->connection->getClient()->del(
				$this->clientKey('flag-first', $session),
				$this->clientKey('flag-second', $session),
			);
		}
	}
	
	/**
	 * RULE: a stray message on a value lock's release channel does not end
	 * a read's wait: get() answers the value the holder writes with its
	 * release.
	 * Falsify: answer a release from the subscription callback of
	 * MemoLock\Redis::awaitRelease() whatever the locks say.
	 */
	public function aStrayMessageDoesNotEndARead(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		
		$process = Parallel::spawn($this->clientCommand('noisy', $session));
		
		try
		{
			if($process === null
				|| $this->waitForFlag($session) === false)
			{
				return false;
			}
			
			return $session->get(['v']) === 'new';
		}
		finally
		{
			Parallel::close($process);
			$this->clearClientKeys($session);
		}
	}
	
	/**
	 * RULE: nor does it let a write through: the write waits for the
	 * holder's release, and its value is the one that stays.
	 * Falsify: answer a release from the subscription callback of
	 * MemoLock\Redis::awaitRelease() whatever the locks say.
	 */
	public function aStrayMessageDoesNotLetAWriteThrough(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		
		$process = Parallel::spawn($this->clientCommand('noisy', $session));
		
		try
		{
			if($process === null
				|| $this->waitForFlag($session) === false)
			{
				return false;
			}
			
			$session->set(['v'], 'mine');
			$releasing = $this->isReleasing($session);
			
			// the holder's write is done once it has ended
			Parallel::close($process);
			$process = null;
			
			return $releasing === true
				&& $session->get(['v']) === 'mine';
		}
		finally
		{
			Parallel::close($process);
			$this->clearClientKeys($session);
		}
	}
	
	/**
	 * A write refused by a value lock waits for the release; when the
	 * session is destroyed during that wait, its second attempt is
	 * dropped as well, and that request reports the refusal
	 */
	public function aWriteWaitingForALockIsDroppedWhenTheSessionIsDestroyedMeanwhile(): bool
	{
		return $this->droppedAfterTheWait('blind');
	}
	
	/**
	 * The same for a removal, an increment and an append: their second
	 * attempt after the wait is dropped on the ended id too
	 */
	public function everyKindOfWriteWaitingForALockIsDroppedWhenTheSessionIsDestroyedMeanwhile(): bool
	{
		foreach(['blind-remove', 'blind-increment', 'blind-append'] as $mode)
		{
			if($this->droppedAfterTheWait($mode) === false)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * Starts a client process whose blind write ($mode) waits for a lock of
	 * a third request, destroys the session during that wait, then releases
	 * the lock: true when the second attempt was dropped and the client's
	 * handler reported it
	 */
	protected function droppedAfterTheWait(
		string $mode,
	): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		
		// a third request on the same id holds the lock
		$holder = $this->bind((string)$session->getSessionId());
		$holder->getLocked(['v']);
		
		$process = Parallel::spawn($this->clientCommand($mode, $session));
		if($process === null)
		{
			return false;
		}
		
		try
		{
			$waited = $this->waitForWaiter($session, ['v']);
			
			$session->destroy();
			$holder->releaseLock(['v']);
			
			// the client's second attempt comes after the release
			Parallel::close($process);
			$process = null;
			
			// what the client's handler reported after its write
			$reported = $this->connection->getClient()
				->get($this->clientKey('reported', $session));
			
			return $waited === true
				&& $session->exists() === false
				&& $reported === '1';
		}
		finally
		{
			Parallel::close($process);
			$this->clearClientKeys($session);
		}
	}
	
	/**
	 * remove() honors a value lock of another request the way set() does:
	 * it waits for the release and removes what the holder wrote
	 */
	public function removeWaitsForAValueLockedByAnotherRequest(): bool
	{
		$session = $this->session();
		$session->set(['v'], 'old');
		
		$process = Parallel::spawn($this->clientCommand('writer', $session));
		if($process === null)
		{
			return false;
		}
		
		try
		{
			if($this->waitForFlag($session) === false)
			{
				return false;
			}
			
			// the two requests overlap: the lock is held when remove() starts,
			// and remove() returns only after the holder was about to release
			$heldBefore = $this->isLocked($session, ['v']);
			$session->remove(['v']);
			$releasingAfter = $this->isReleasing($session);
			
			// the holder writes "new" on its release: the value is gone
			// only when the removal came after that write
			Parallel::close($process);
			$process = null;
			
			return $heldBefore === true
				&& $releasingAfter === true
				&& $session->has(['v']) === false;
		}
		finally
		{
			Parallel::close($process);
			$this->clearClientKeys($session);
		}
	}
	
	/**
	 * A lock above the value, on a parent or on the whole session, holds
	 * a removal back the same way
	 */
	public function removeWaitsForALockAboveTheValue(): bool
	{
		foreach(['parent' => ['basket'], 'root' => []] as $mode => $lockedPath)
		{
			$session = $this->session();
			$session->set(['basket', 'products'], ['old']);
			
			$process = Parallel::spawn($this->clientCommand($mode, $session));
			if($process === null)
			{
				return false;
			}
			
			try
			{
				if($this->waitForFlag($session) === false)
				{
					return false;
				}
				
				// the overlap, as in removeWaitsForAValueLockedByAnotherRequest
				$heldBefore = $this->isLocked($session, $lockedPath);
				$session->remove(['basket', 'products']);
				$releasingAfter = $this->isReleasing($session);
				
				// the holder writes basket.products on its release
				Parallel::close($process);
				$process = null;
				
				if($heldBefore === false
					|| $releasingAfter === false
					|| $session->has(['basket', 'products']) === true
					|| $session->has(['basket']) === false)
				{
					return false;
				}
			}
			finally
			{
				Parallel::close($process);
				$this->clearClientKeys($session);
			}
		}
		
		return true;
	}
	
	/**
	 * Parallel increments from multiple processes must never lose an
	 * update - the increment is a single atomic server-side function
	 */
	public function parallelIncrementsAreAtomic(): bool
	{
		$session = $this->session();
		
		Parallel::run(
			$this->clientCommand('increment', $session),
			self::CLIENTS,
		);
		
		// each client increments 20 times
		return $session->get(['counter']) === self::CLIENTS * 20;
	}
	
	/**
	 * RULE: a number segment whose parent is a map addresses the key of its
	 * digits - for get(), getMany(), has(), set(), remove(), increment(),
	 * append(), getLocked() and a node's offsets alike; a PHP array keyed
	 * by numbers is such a map.
	 * Falsify: address a number segment as a list index whatever its
	 * parent in session_resolve.
	 */
	public function integerSegmentsOnAMapAddressItsKeys(): bool
	{
		$session = $this->session();
		$session->set(['ids'], [10 => 'ten', 20 => 'twenty', 30 => 'thirty']);
		$node = $session->node(['ids']);
		
		$read = $session->get(['ids', 10]) === 'ten'
			&& $session->get(['ids', '10']) === 'ten'
			&& $session->getMany([['ids', 20]]) === ['ids.20' => 'twenty']
			&& $session->has(['ids', 20]) === true
			&& $node[30] === 'thirty'
			&& isset($node[10]) === true
			&& isset($node[11]) === false;
		
		$locked = $session->getLocked(['ids', 10]);
		$session->set(['ids', 10], 'TEN');
		$counted = $session->increment(['ids', 40]);
		$appended = $session->append(['ids', 50], 'x');
		$session->remove(['ids', 20]);
		unset($node[30]);
		$node[60] = 'sixty';
		
		$ids = $session->get(['ids']);
		ksort($ids);
		
		return $read === true
			&& $locked === 'ten'
			&& $counted === 1
			&& $appended === 1
			&& $ids === [10 => 'TEN', 40 => 1, 50 => ['x'], 60 => 'sixty'];
	}
	
	/**
	 * RULE: an integer segment keeps every digit over the whole integer range.
	 * On a map 2^53, 2^53 + 1, PHP_INT_MAX and PHP_INT_MIN are keys of their
	 * own for set(), get(), increment(), remove() and getLocked(), and a lock
	 * on one of them holds back a write to it and to no other; on a list none
	 * of them is an element: reads find nothing, writes throw as for any index
	 * outside the list and a removal removes nothing.
	 * Falsify: send an integer segment as a bare number in encodePath().
	 */
	public function integerSegmentsKeepEveryDigit(): bool
	{
		$session = $this->session();
		$client = $this->connection->getClient();
		$integers = [9007199254740992, 9007199254740993, PHP_INT_MAX, PHP_INT_MIN];
		
		$session->set(['m'], ['x' => 0]);
		$session->set(['l'], ['a', 'b']);
		foreach($integers as $step => $integer)
		{
			$session->set(['m', $integer], 'v' . $integer);
			$session->increment(['n', $integer], $step + 1);
		}
		
		$read = [];
		foreach($integers as $integer)
		{
			$read[] = $session->get(['m', $integer]);
		}
		$locked = $session->getLocked(['m', 9007199254740993]);
		$session->releaseLock(['m', 9007199254740993]);
		$session->remove(['m', PHP_INT_MIN]);
		
		// another request's lock on 2^53 + 1, after the documented key layout
		$client->set(self::PREFIX . ':' . $session->getSessionId() . ':m.9007199254740993:lock',
			'foreign', ['PX' => 400]);
		$startedAt = microtime(true);
		$session->set(['m', 9007199254740992], 'beside the lock');
		$besideTook = microtime(true) - $startedAt;
		$heldValue = $session->get(['m', 9007199254740993]);
		$session->set(['m', 9007199254740993], 'after the lock');
		$heldTook = microtime(true) - $startedAt;
		
		// on a list no such integer is an element
		$listed = [];
		$messages = [];
		foreach($integers as $integer)
		{
			$listed[] = $session->get(['l', $integer]);
			$listed[] = $session->has(['l', $integer]);
			$listed[] = $session->getLocked(['l', $integer]);
			$session->releaseLock(['l', $integer]);
			$session->remove(['l', $integer]);
			foreach([
				static fn(): mixed => $session->set(['l', $integer], 'x'),
				static fn(): mixed => $session->increment(['l', $integer]),
			] as $call)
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
		}
		
		$map = $session->get(['m']);
		$counted = $session->get(['n']);
		ksort($counted);
		
		return $read === ['v9007199254740992', 'v9007199254740993', 'v' . PHP_INT_MAX, 'v' . PHP_INT_MIN]
			&& $locked === 'v9007199254740993'
			&& $counted === [PHP_INT_MIN => 4, 9007199254740992 => 1, 9007199254740993 => 2, PHP_INT_MAX => 3]
			&& $besideTook < 0.2
			&& $heldValue === 'v9007199254740993'
			&& $heldTook >= 0.3
			&& count($map) === 4
			&& $map['x'] === 0
			&& $map[9007199254740992] === 'beside the lock'
			&& $map[9007199254740993] === 'after the lock'
			&& $map[PHP_INT_MAX] === 'v' . PHP_INT_MAX
			&& $listed === [null, false, null, null, false, null, null, false, null, null, false, null]
			&& count($messages) === 8
			&& count(array_filter($messages, static fn(string $message): bool
				=> str_contains($message, 'A list with entries is in the way'))) === 8
			&& $session->get(['l']) === ['a', 'b'];
	}
	
	/**
	 * RULE: getJourney() answers a list whatever the journey key holds:
	 * nothing and a scalar are the empty list, a map its values.
	 * Falsify: answer what the journey key holds as it is.
	 */
	public function getJourneyAnswersAList(): bool
	{
		$session = $this->session();
		$nothing = $session->getJourney();
		$session->set([Handler::KEY_JOURNEY], 'no timeline');
		$scalar = $session->getJourney();
		$session->set([Handler::KEY_JOURNEY], ['a' => ['t' => 1]]);
		$map = $session->getJourney();
		
		return $nothing === []
			&& $scalar === []
			&& $map === [['t' => 1]];
	}
	
	/**
	 * RULE: a request on an ended id stamps it into the activity set no
	 * more: its touch puts nothing back into the count of active sessions.
	 * Falsify: stamp the id in session_touch whether or not its retired
	 * mark exists.
	 */
	public function aRequestOnAnEndedIdStaysOutOfTheActivitySet(): bool
	{
		$client = $this->connection->getClient();
		$activityKey = self::PREFIX . ':activity';
		$session = $this->session();
		$session->set(['v'], 1);
		$sessionId = (string)$session->getSessionId();
		$stamped = $client->zScore($activityKey, $sessionId) !== false;
		
		// a request that was already running on the id touches after the logout
		$late = $this->bind($sessionId);
		$session->destroy();
		$late->get(['v']);
		
		return $stamped === true
			&& $client->zScore($activityKey, $sessionId) === false;
	}
	
	/**
	 * RULE: an id with nothing stored stays out of the activity set: a read,
	 * has() and a remove() of nothing stamp nothing. The first write that
	 * creates the document stamps it - set(), increment() and append() -
	 * also when this request's touch found nothing, and so does the first
	 * write on an id bound after the touch and on the new id of a move that
	 * found no document.
	 * Falsify: stamp the activity set in session_touch whether or not the
	 * document exists; leave out the stamp after a write that landed; keep
	 * the touch state in open(); keep the stamp state in rename() when
	 * nothing moved.
	 */
	public function anIdThatHoldsNothingIsNotCounted(): bool
	{
		$client = $this->connection->getClient();
		$activityKey = self::PREFIX . ':' . Handler::TYPE_ACTIVITY;
		$counted = static fn(?string $sessionId): bool => $client->zScore($activityKey, (string)$sessionId) !== false;
		
		// a request that only looks
		$reader = $this->session();
		$reader->get(['a']);
		$reader->has(['a']);
		$reader->remove(['a']);
		$read = $counted($reader->getSessionId());
		
		// a request whose touch found nothing, then writes
		$writers = [];
		foreach(['set', 'increment', 'append'] as $write)
		{
			$writer = $this->session();
			$writer->get(['a']);
			$before = $counted($writer->getSessionId());
			match($write)
			{
				'set' => $writer->set(['a'], 1),
				'increment' => $writer->increment(['a']),
				'append' => $writer->append(['a'], 'x'),
			};
			$writers[$write] = $before === false
				&& $counted($writer->getSessionId()) === true;
		}
		
		// an id bound after this request's touch, as the service binds a fresh one
		$fresh = $this->session();
		$fresh->set(['a'], 1);
		$this->bind((string)$fresh->getSessionId());
		$freshId = bin2hex(random_bytes(16));
		$fresh->open($freshId);
		$fresh->set(['b'], 1);
		
		// a move that finds no document: this request removed it after the touch
		$moved = $this->session();
		$moved->set(['a'], 1);
		$moved->remove([]);
		$movedId = bin2hex(random_bytes(16));
		$movedAnything = $moved->rename($movedId);
		$movedBefore = $counted($movedId);
		$moved->set(['b'], 1);
		
		return $read === false
			&& $writers === ['set' => true, 'increment' => true, 'append' => true]
			&& $counted($freshId) === true
			&& $movedAnything === false
			&& $movedBefore === false
			&& $counted($movedId) === true;
	}
	
	/**
	 * RULE: the commands the handler hands its store take either client the
	 * store accepts, a cluster's included: no parameter type refuses one;
	 * rename() hands it none.
	 * Falsify: type the closure of countActive() for the single-server
	 * client only.
	 */
	public function theCommandsTakeEitherClient(): bool
	{
		$store = new class(
			$this->connection,
			$this->queueConnection,
			self::PREFIX,
			$this->handlerConfig(),
		) extends RedisStore
		{
			/**
			 * @var Closure[]
			 */
			public array $sent = [];
			
			#[Override]
			public function send(
				Closure $commands,
			): mixed
			{
				$this->sent[] = $commands;
				
				return null;
			}
		};
		$session = $this->onStore($store);
		$session->countActive();
		$session->gc();
		$session->rename(bin2hex(random_bytes(16)));
		
		$accepting = 0;
		foreach($store->sent as $commands)
		{
			$type = (new ReflectionFunction($commands))->getParameters()[0]->getType();
			$names = [];
			foreach($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $named)
			{
				$names[] = $named instanceof ReflectionNamedType
					? $named->getName()
					: 'mixed';
			}
			
			if(in_array('mixed', $names, true) === true
				|| in_array(RedisClusterClient::class, $names, true) === true)
			{
				$accepting++;
			}
		}
		
		return count($store->sent) === 2
			&& $accepting === 2;
	}
	
	/**
	 * RULE: a logout of an id that holds nothing leaves no mark, nothing of
	 * it could come back. The id a mark names is marked all the same: after
	 * another request moved a session not yet written to a new id, a logout
	 * on the old id refuses that request's writes on the new one.
	 * Falsify: write the mark in session_end whether or not there was a
	 * document; leave a named id unmarked when it holds nothing.
	 */
	public function aLogoutOfAnIdThatHoldsNothingLeavesNoMark(): bool
	{
		$client = $this->connection->getClient();
		
		$nothing = $this->session();
		$nothing->destroy();
		$unmarked = (int)$client->exists($this->markKey((string)$nothing->getSessionId())) === 0;
		
		// a login moves an unwritten session on, a logout on its old id follows
		$session = $this->session();
		$late = $this->bind((string)$session->getSessionId());
		$newSessionId = bin2hex(random_bytes(16));
		$session->rename($newSessionId);
		$late->destroy();
		$session->set(['user'], 1);
		
		return $unmarked === true
			&& (int)$client->exists($this->markKey($newSessionId)) === 1
			&& $session->isRetired() === true
			&& $session->exists() === false;
	}
	
	/**
	 * RULE: the new id of a move enters the activity set in the step that
	 * moves the document, and the old id leaves it there: a logout of the
	 * new id that comes right after the move leaves it out of the count,
	 * while a move nobody follows counts the new id.
	 * Falsify: stamp the activity set from PHP after the move in rename().
	 */
	public function anIdEndedRightAfterItsMoveStaysOutOfTheActivitySet(): bool
	{
		$client = $this->connection->getClient();
		$activityKey = self::PREFIX . ':' . Handler::TYPE_ACTIVITY;
		
		$control = $this->session();
		$control->set(['a'], 1);
		$controlId = bin2hex(random_bytes(16));
		$control->rename($controlId);
		
		$store = $this->movingStore();
		$session = $this->onStore($store);
		$session->set(['a'], 1);
		$oldSessionId = (string)$session->getSessionId();
		$stamped = $client->zScore($activityKey, $oldSessionId) !== false;
		
		// another request logs the new id out as soon as the move has run
		$newSessionId = bin2hex(random_bytes(16));
		$store->afterMove = function() use ($newSessionId): void
		{
			$this->bind($newSessionId)->destroy();
		};
		$moved = $session->rename($newSessionId);
		
		return $client->zScore($activityKey, $controlId) !== false
			&& $stamped === true
			&& $moved === true
			&& (int)$client->exists(self::PREFIX . ':' . $newSessionId) === 0
			&& $client->zScore($activityKey, $newSessionId) === false
			&& $client->zScore($activityKey, $oldSessionId) === false;
	}
	
	/**
	 * RULE: a handler bound to no id asks Redis nothing: exists() and
	 * releaseLock() answer false without taking the client.
	 * Falsify: drop the unbound check from exists().
	 */
	public function anUnboundHandlerAsksNothing(): bool
	{
		$connection = new class($this->config->getPath(['connections', 'redis'])) extends Connection
		{
			public int $clients = 0;
			
			#[Override]
			public function getClient(): ?RedisClient
			{
				$this->clients++;
				
				return parent::getClient();
			}
		};
		$session = new Handler(
			$connection,
			$this->queueConnection,
			self::PREFIX,
			$this->handlerConfig(),
		);
		$connection->clients = 0;
		
		return $session->exists() === false
			&& $session->releaseLock(['v']) === false
			&& $connection->clients === 0;
	}
	
	/**
	 * RULE: the channel a lock's release is published on names neither the
	 * session nor the path: this test's own listener to every channel hears
	 * the release of its update() on the documented channel, and no channel
	 * it hears carries the session id or a path segment. The listener counts
	 * as there once it has heard the test's own message, so a pattern
	 * listener of another client on the server proves nothing.
	 * Falsify: name the channel after the lock's prefixed id in
	 * MemoLock\Redis::channelName(); publish the release on another channel.
	 */
	public function theReleaseChannelNamesNoSessionOrPath(): bool
	{
		$session = $this->session();
		$session->set(['basket', 'items'], ['a']);
		$client = $this->connection->getClient();
		$sessionId = (string)$session->getSessionId();
		$stopChannel = $this->clientKey('stop', $session);
		$readyChannel = $this->clientKey('ready', $session);
		$heardKey = $this->clientKey('heard', $session);
		
		// the documented channel: a hash of the lock's prefixed id
		$releaseChannel = 'memolock:' . hash('sha256', self::PREFIX . ':' . $sessionId . ':basket.items:channel');
		
		$process = Parallel::spawn($this->clientCommand('listen', $session));
		if($process === null)
		{
			return false;
		}
		
		try
		{
			// the listener is there once it has heard this test's own message
			$listening = false;
			for($attempt = 0; $attempt < 200 && $listening === false; $attempt++)
			{
				$client->publish($readyChannel, '1');
				usleep(25000);
				$listening = in_array($readyChannel, $client->lRange($heardKey, 0, -1), true);
			}
			
			$session->update(['basket', 'items'],
				static fn(array $items): array => [...$items, 'b']);
			
			// ends the listener
			$client->publish($stopChannel, '1');
			Parallel::close($process);
			$process = null;
			
			$heard = $client->lRange($heardKey, 0, -1);
		}
		finally
		{
			Parallel::close($process);
			$client->del($heardKey);
		}
		
		$releases = 0;
		foreach($heard as $channel)
		{
			if($channel === $stopChannel
				|| $channel === $readyChannel)
			{
				continue;
			}
			
			if(str_contains($channel, $sessionId) === true
				|| str_contains($channel, 'basket') === true
				|| str_contains($channel, 'items') === true)
			{
				return false;
			}
			
			if($channel === $releaseChannel)
			{
				$releases++;
			}
		}
		
		return $listening === true
			&& $releases > 0;
	}
	
	protected function clientCommand(
		string $mode,
		Handler $session,
	): string
	{
		$phpBinary = $this->config->getPath(['cli', 'executable']) ?? 'php';
		
		return sprintf('%s %s %s %s', $phpBinary,
			__DIR__
			. DIRECTORY_SEPARATOR . 'RedisJson'
			. DIRECTORY_SEPARATOR . 'Client.file.php',
			$mode,
			$session->getSessionId(),
		);
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
	{
		$marks = [];
		foreach($this->sessions as $index => $session)
		{
			try
			{
				$session->destroy();
			}
			catch(Throwable)
			{
				// cleanup only
			}
			
			// destroy() marks the id it ends on, rename() the first one
			[$prefix, $sessionId] = $this->opened[$index];
			$marks[] = $this->markKey($sessionId, $prefix);
			$marks[] = $this->markKey((string)$session->getSessionId(), $prefix);
		}
		$this->sessions = [];
		$this->opened = [];
		
		if($marks !== [])
		{
			$this->connection->getClient()->del($marks);
		}
	}
	
	/**
	 * Called by the runner after all test methods have been invoked
	 */
	#[Internal]
	#[Override]
	public function deconstruct(): void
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
