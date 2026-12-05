<?php
declare(strict_types=1);

namespace Ovos\Session\Redis;

use Ovos\ArrayObject;
use Ovos\Cache\MemoLock\Redis as MemoLock;
use Ovos\Cache\Prefixer;
use Ovos\Cache\Redis\Functions;
use Ovos\Connection\RedisCommon as Connection;
use Ovos\Exception;
use Ovos\Session\Node;
use Ovos\Session\Storable;
use ArrayObject as BaseArrayObject;
use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JsonException;
use JsonSerializable;
use SensitiveParameter;
use stdClass;
use Throwable;
use UnitEnum;
use Redis as RedisClient;
use RedisCluster as RedisClusterClient;
use RedisClusterException;
use RedisException;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function array_search;
use function array_slice;
use function array_values;
use function base64_decode;
use function base64_encode;
use function count;
use function enum_exists;
use function get_debug_type;
use function get_object_vars;
use function implode;
use function ini_get;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_object;
use function is_scalar;
use function is_string;
use function is_subclass_of;
use function json_decode;
use function json_encode;
use function max;
use function mb_check_encoding;
use function ord;
use function preg_match;
use function preg_replace_callback;
use function random_int;
use function serialize;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function time;
use function unserialize;

use const DIRECTORY_SEPARATOR;
use const JSON_ERROR_DEPTH;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Store
 *
 * The Redis side of the json session: one RedisJSON document per session
 * id, read and written at nested paths through the Lua functions of
 * Functions/Session.lua, with per-value MemoLock locks and the retired mark
 * of an ended id beside the document. Every operation on a session names
 * its id, only releaseAll() covers the locks of every id; the only state
 * kept here is the set of value locks this store holds.
 *
 * Reads and writes honor foreign locks server-side: the Lua functions check
 * the lock keys atomically with the call and refuse while one is held - the
 * store waits while the value is locked, by its holder or by one that took
 * the lock meanwhile, within the budget of wait_attempts waits (see
 * untilFree()); then a read reads what is there and a write goes past the
 * other requests' locks. A lock counts as this store's only while its key
 * holds the token it was taken with: a lock that expired is not its own,
 * and a write under it is refused and throws (see write()).
 *
 * A write the retired mark refuses is dropped and answered as such: false
 * from set(), remove(), increment() and append(), -1 from rename() and
 * copy(). A read on a marked id reads nothing and sets its $ended. A caller
 * that has seen the id's document says so ($seen): for it a document that
 * is gone means the id was ended, also once the mark has expired - its
 * writes are dropped the same way and create nothing, its reads set
 * $ended. Without $seen a missing document is a new session, created by
 * the first write. A write that cannot be done as asked throws and changes
 * nothing: a list with entries in the way of its path, a value nested
 * deeper than RedisJSON keeps, an increment out of range or by an infinite
 * number, an error reply, a call that reached no server.
 *
 * A session id is as good as the sign-in it carries, and a trace keeps the
 * arguments of each call where zend.exception_ignore_args is off: every
 * parameter that holds an id, a key or a lock id made from one, or a
 * closure is a SensitiveParameter - a subclass that overrides such a method
 * marks it again - and a phpredis exception leaves the store as a copy made
 * here (see copied()).
 *
 * Values are stored as JSON (see normalize()): an object only as a
 * Storable's fields, a date or an enum case, each in a map that names its
 * class under KEY_CLASS, and built again on read (see denormalize()); any
 * other object is refused. No object is ever unserialized.
 */
class Store
{
	/**
	 * The key of a binary string's leaf, {"__php_serialized__": "<base64>"}:
	 * JSON carries no string that is not UTF-8, so the leaf holds the string
	 * as serialize() writes it
	 */
	public const string KEY_SERIALIZED = '__php_serialized__';
	
	/**
	 * The key of a stored object's map: it holds the class name, beside a
	 * Storable's fields, a date's "time" and "timezone" or an enum's "case"
	 */
	protected const string KEY_CLASS = '__class';
	
	/**
	 * Put in front of a key of the application that would read as one of the
	 * two keys above, so the application's data never takes their meaning
	 * (see escapeKey())
	 */
	protected const string ESCAPE = '~';
	
	/**
	 * A key, or a path segment, that is stored escaped: one of the two keys
	 * with any number of escapes in front
	 */
	protected const string ESCAPED_PATTERN = '/^' . self::ESCAPE . '*(?:'
		. self::KEY_CLASS . '|' . self::KEY_SERIALIZED . ')\z/';
	
	/**
	 * A class name a stored map may name: segments of letters, digits and
	 * underscores, none starting with a digit, without a leading backslash
	 */
	protected const string CLASS_PATTERN = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*'
		. '(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*\z/';
	
	/**
	 * A date's instant: ISO 8601 with microseconds and the offset ("x" writes
	 * a year past 9999 or before 1 with its sign, any other one as "Y" does)
	 */
	protected const string DATE_FORMAT = 'x-m-d\TH:i:s.uP';
	
	/**
	 * The reply marker of a refused write, followed by the 0-based index
	 * of the refusing key among the keys after the document: 0 is the
	 * retired mark, 1 and up the foreign value locks
	 */
	public const string LOCKED = '__locked__:';
	
	/**
	 * The reply marker of a write refused because a lock this store took
	 * has run out, followed by the index of that lock as LOCKED counts it
	 */
	protected const string LOST = '__lost__:';
	
	/**
	 * How many times a move is asked again when its reply was lost (a read
	 * timeout, a connection broken while it ran)
	 */
	protected const int MOVE_RETRIES = 2;
	
	/**
	 * The reply of a read on an ended id: the mark exists, or the document
	 * the caller has seen is gone
	 */
	protected const string ENDED = '__ended__';
	
	/**
	 * The reply marker of a write a list with entries is in the way of,
	 * followed by the number of path segments above that list
	 */
	protected const string CONFLICT = '__conflict__:';
	
	/**
	 * The reply marker of a write whose path names a reserved key of the
	 * application inside a stored object, followed by the number of path
	 * segments above the object
	 */
	protected const string RESERVED = '__reserved__:';
	
	// The reply markers of a write that did not land and of an increment out of range
	protected const string UNWRITTEN = '__unwritten__';
	
	protected const string OVERFLOW = '__overflow__';
	
	/**
	 * How many containers RedisJSON nests at most, the document's root map
	 * included
	 */
	protected const int DEPTH_LIMIT = 127;
	
	// Key types (prefixed like the MemoLock lock/channel keys)
	public const string TYPE_RETIRED = 'retired';
	
	/**
	 * How long an ended or renamed id refuses writes
	 * Unit: seconds
	 */
	public const int RETIRED_SECONDS = 300;
	
	/**
	 * The mark's value when no new id replaced the ended one; a rename
	 * stores the new id instead, and this value never matches
	 * SESSION_ID_PATTERN
	 */
	public const string RETIRED_NO_SUCCESSOR = '1';
	
	/**
	 * The session id format: 32 lowercase hex characters, as the service
	 * mints them; a mark's value is followed only when it matches (\z, not
	 * $: a trailing line break does not pass)
	 */
	public const string SESSION_ID_PATTERN = '/^[a-f0-9]{32}\z/';
	
	// Defaults
	public const int LIFETIME_DEFAULT = 1440;
	
	/**
	 * The longest lifetime: its milliseconds, added to the server's clock,
	 * still fit the expiration Redis keeps
	 * Unit: seconds
	 */
	protected const int LIFETIME_MAX = 1_000_000_000_000_000;
	
	/**
	 * An array of function libraries used by this class
	 * (full path: the library lives here, not in the cache defaults)
	 */
	public const array LIBRARIES = [
		'session' => __DIR__ . DIRECTORY_SEPARATOR
			. '..' . DIRECTORY_SEPARATOR
			. 'Functions' . DIRECTORY_SEPARATOR . 'Session.lua',
	];
	
	protected Connection $connection;
	
	protected MemoLock $memoLock;
	
	protected Functions $functions;
	
	protected Prefixer $prefixer;
	
	/**
	 * Session lifetime, slid by every write and by touch()
	 * Unit: seconds
	 */
	protected int $lifetime;
	
	/**
	 * The tokens of the value locks this store took, by lock id: recorded
	 * by lock() only when the lock key holds the token MemoLock took it
	 * with, given up by release()/releaseAll(), and forgotten when a write
	 * finds the lock run out. A token stays while the lock has run out, so
	 * that a write under it is refused rather than sent without it
	 *
	 * @var array<string, string>
	 */
	protected array $lockTokens = [];
	
	/**
	 * @throws Exception for a lifetime below 1 second or past LIFETIME_MAX
	 */
	public function __construct(
		Connection $connection,
		Connection $queueConnection,
		?string $prefix = null,
		?ArrayObject $config = null,
		?object $context = null,
	)
	{
		$this->connection = $connection;
		
		$this->prefixer = new Prefixer(
			$prefix,
		);
		
		// the keys name the session id and the arguments hold the values: the
		// slow log keeps the function and its time only
		$this->functions = new Functions(
			static::LIBRARIES,
			$connection,
			$prefix,
		);
		$this->functions->setSlowLogArguments(false);
		
		$lock = $config?->offsetGet('lock');
		$this->memoLock = new Lock(
			$connection,
			$queueConnection,
			$prefix,
			$lock !== null
				? new ArrayObject(['queue' => $lock])
				: null,
			$context,
		);
		
		$this->lifetime = (int)($config?->offsetGet('lifetime')
			?? (int)ini_get('session.gc_maxlifetime')
			?: self::LIFETIME_DEFAULT);
		
		// an expiration the server refuses would fail after a write landed and
		// leave the document without one; a negative one deletes it at once
		if($this->lifetime < 1
			|| $this->lifetime > static::LIFETIME_MAX)
		{
			throw new Exception(sprintf(
				'The session lifetime must be between 1 and %d seconds.',
				static::LIFETIME_MAX));
		}
	}
	
	public function getClient(): RedisClient|RedisClusterClient|null
	{
		return $this->connection->getClient();
	}
	
	public function getMemoLock(): MemoLock
	{
		return $this->memoLock;
	}
	
	public function getLifetime(): int
	{
		return $this->lifetime;
	}
	
	/**
	 * The session document exists only after the first write
	 */
	public function exists(
		#[SensitiveParameter]
		string $sessionId,
	): bool
	{
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		return (int)$this->sendOrClose($client,
			fn(): mixed => $client->exists($this->key($sessionId))) === 1;
	}
	
	/**
	 * Reads the value at a nested path - only this value travels over
	 * the wire; while the value is locked by another request, waits for
	 * the lock to go (see untilFree()) before reading. On an ended id (see
	 * the class) nothing is read and $ended turns true
	 */
	public function get(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		bool $seen = false,
		?bool &$ended = null,
	): mixed
	{
		$path = static::segments($path);
		
		// one round trip: the hierarchical lock checks ride with the read
		$matches = $this->fetch($sessionId, [$path], $this->lockScope($sessionId, $path), $seen, $ended);
		
		return $this->decode($matches[0], $path);
	}
	
	/**
	 * Reads the value at a path without the lock check (used under an
	 * already-held lock and after a check); an ended id as get() reads it
	 */
	public function read(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		bool $seen = false,
		?bool &$ended = null,
	): mixed
	{
		$path = static::segments($path);
		
		return $this->decode(
			$this->fetch($sessionId, [$path], [], $seen, $ended)[0], $path);
	}
	
	/**
	 * The JSON.TYPE of the value at a nested path ("object", "array",
	 * "string", "integer", "number", "boolean" or "null"), null when there
	 * is no value; the lock checks ride with it as with get(), and so does
	 * the check for an ended id
	 */
	public function type(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		bool $seen = false,
		?bool &$ended = null,
	): ?string
	{
		$path = static::segments($path);
		
		$type = $this->checkedCall('session_type', $sessionId, $this->lockScope($sessionId, $path),
			[$this->encodePath($path), $this->flag($seen)]);
		
		$ended = $type === self::ENDED;
		if($ended === true
			|| is_string($type) === false
			|| $type === '')
		{
			return null;
		}
		
		return $type;
	}
	
	/**
	 * Reads several paths in ONE round trip with the lock scopes of all
	 * paths checked alongside; the values are returned keyed by the
	 * dot-joined path. Read once no path is covered by another request's
	 * lock, or once the wait budget of a single get() is used up - one
	 * budget for the call, not one per path. An ended id as get() reads it
	 *
	 * @throws Exception when two different paths would share a key (a
	 *         segment with a dot in it), before anything is read
	 */
	public function getMany(
		#[SensitiveParameter]
		string $sessionId,
		array $paths,
		bool $seen = false,
		?bool &$ended = null,
	): array
	{
		$ended = false;
		if($paths === [])
		{
			return [];
		}
		
		$keyed = [];
		foreach($paths as $path)
		{
			$path = static::segments($path);
			$key = implode('.', $path);
			
			// one key must not stand for two values
			if(array_key_exists($key, $keyed) === true
				&& $keyed[$key] !== $path)
			{
				throw new Exception(sprintf(
					'Two session paths would share the key "%s" of the answer.', $key));
			}
			$keyed[$key] = $path;
		}
		
		// the union of every path's lock scope, deduplicated
		$lockIds = [];
		foreach($keyed as $path)
		{
			foreach($this->lockScope($sessionId, $path) as $lockId)
			{
				$lockIds[$lockId] = $lockId;
			}
		}
		
		$matches = $this->fetch($sessionId, array_values($keyed), array_values($lockIds), $seen, $ended);
		
		$values = [];
		foreach(array_keys($keyed) as $index => $key)
		{
			$values[$key] = $this->decode($matches[$index], $keyed[$key]);
		}
		
		return $values;
	}
	
	/**
	 * Whether there is a value at a nested path; the lock checks do not
	 * apply, the check for an ended id does (see get())
	 */
	public function has(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		bool $seen = false,
		?bool &$ended = null,
	): bool
	{
		$type = $this->call('session_type',
			[$this->key($sessionId), $this->retiredKey($sessionId)],
			[$this->encodePath(static::segments($path)), $this->flag($seen)],
			readOnly: true,
		);
		
		$ended = $type === self::ENDED;
		
		return is_string($type) === true
			&& $type !== ''
			&& $ended === false;
	}
	
	/**
	 * Reads the value at a nested path and LOCKS it, announcing the
	 * intention to modify it: parallel readers of this value wait until
	 * the lock is released (release(), releaseAll()) or expires. A lock
	 * this store could not take is not held: the value is read all the
	 * same, and a write to it waits for the holder as any other. An ended id
	 * as get() reads it; the lock is taken all the same
	 */
	public function lock(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		bool $seen = false,
		?bool &$ended = null,
	): mixed
	{
		$path = static::segments($path);
		$ended = false;
		
		// a lock anywhere above this value covers it: wait for foreign
		// ancestor locks first (best-effort - the check and the acquisition
		// are not atomic; the lock TTLs bound the remaining races)
		$this->waitForForeignLocks($sessionId, $this->ancestorLockIds($sessionId, $path));
		
		$lockId = $this->lockId($sessionId, $path);
		
		return $this->memoLock->lockAndQueue($lockId,
			// never resolved by waiting - we want to end up holding the lock
			fetcher: static fn(): mixed => null,
			resolver: function() use ($sessionId, $path, $lockId, $seen, &$ended): mixed
			{
				return $this->readHeld($sessionId, $path, $lockId, $seen, $ended);
			},
		);
	}
	
	/**
	 * Releases the lock lock() took on the path, waking the waiters; false
	 * when this store does not hold it
	 */
	public function release(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
	): bool
	{
		$lockId = $this->lockId($sessionId, static::segments($path));
		
		if(array_key_exists($lockId, $this->lockTokens) === false)
		{
			return false;
		}
		
		unset($this->lockTokens[$lockId]);
		
		return $this->memoLock->releaseActiveLock($lockId);
	}
	
	/**
	 * Releases every lock this store holds, whatever id it is on, waking
	 * all waiters; an unreleased lock would only expire on its TTL and keep
	 * waiters blocked until then
	 */
	public function releaseAll(): void
	{
		foreach(array_keys($this->lockTokens) as $lockId)
		{
			unset($this->lockTokens[$lockId]);
			
			$this->memoLock->releaseActiveLock($lockId);
		}
	}
	
	/**
	 * Writes the value at a nested path, creating missing parents; while
	 * the value is locked by another request, the write waits for the lock
	 * to go (see write(), checked atomically with the write on the Lua
	 * side). A lock this store holds on the path stays held. False when the
	 * id is ended and the write was dropped (see the class, $seen among it).
	 * The root is always a map: an empty value writes the empty map.
	 * $beforeSend runs once the value is encoded, right before the write is
	 * sent
	 *
	 * @throws Exception for a root that is no map, a value the session
	 *         cannot store (see normalize()) - both before anything is sent -
	 *         a list with entries in the way of the path (nothing is
	 *         changed), a value nested deeper than RedisJSON keeps, a lock of
	 *         this store on the path or above it that ran out (nothing is
	 *         written), and a write that failed
	 */
	public function set(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		mixed $value,
		#[SensitiveParameter]
		?Closure $beforeSend = null,
		bool $seen = false,
	): bool
	{
		$path = static::segments($path);
		
		$encoded = $path === []
			? $this->encodeRoot($value)
			: $this->encode($value, $path, count($path));
		
		if($beforeSend !== null)
		{
			$beforeSend();
		}
		
		$result = $this->write('session_set', $sessionId, $path, [
			$this->lifetime * 1000,
			time(),
			$encoded,
			$this->encodePath($path),
			$this->flag($seen),
		]);
		
		return $this->ended($result) === false;
	}
	
	/**
	 * Deletes the value at a nested path, never creating the document; a
	 * foreign lock is honored the way set() honors it. False when the id is
	 * ended (as set() takes it) and nothing was deleted
	 */
	public function remove(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		bool $seen = false,
	): bool
	{
		$path = static::segments($path);
		
		$result = $this->write('session_remove', $sessionId, $path, [
			$this->lifetime * 1000,
			$this->encodePath($path),
			$this->flag($seen),
		]);
		
		return $this->ended($result) === false;
	}
	
	/**
	 * Atomically increments a numeric value (creating it when missing); a
	 * foreign lock is honored the way set() honors it. Returns the new
	 * value, false when the id is ended (as set() takes it) and the write was
	 * dropped, null when the reply holds no value
	 *
	 * @throws Exception for an infinite or undefined $by, an increment past
	 *         the range of numbers (the value stays), and what set() throws
	 *         for its path
	 */
	public function increment(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		int|float $by = 1,
		bool $seen = false,
	): int|float|false|null
	{
		$path = static::segments($path);
		
		if(count($path) === 0)
		{
			throw new Exception(
				'The session document root cannot be incremented.');
		}
		
		if(is_float($by) === true
			&& is_finite($by) === false)
		{
			throw new Exception(
				'A session value cannot be incremented by an infinite or undefined number.');
		}
		
		// the number's own depth check: a path deeper than RedisJSON keeps
		$this->encode(0, $path, count($path));
		
		$result = $this->write('session_increment', $sessionId, $path, [
			$this->lifetime * 1000,
			time(),
			$by,
			$this->encodePath($path),
			$this->flag($seen),
		]);
		
		if($this->ended($result) === true)
		{
			return false;
		}
		
		if(is_string($result) === false)
		{
			return null;
		}
		
		return json_decode($result, true)[0] ?? null;
	}
	
	/**
	 * Atomically appends a value to an array at a nested path, creating
	 * the array (and missing parents) when necessary; with a limit the
	 * array keeps only its last "limit" entries; a foreign lock is honored
	 * the way set() honors it. Returns the resulting array length, false
	 * when the id is ended (as set() takes it) and the write was dropped,
	 * null when the reply holds no length. $beforeSend runs as set() runs it
	 *
	 * @throws Exception for what set() throws for its path and value
	 */
	public function append(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		mixed $value,
		int $limit = 0,
		#[SensitiveParameter]
		?Closure $beforeSend = null,
		bool $seen = false,
	): int|false|null
	{
		$path = static::segments($path);
		
		if(count($path) === 0)
		{
			throw new Exception(
				'The session document root cannot be appended to.');
		}
		
		// the entry sits one level below the list
		$encoded = $this->encode($value, $path, count($path) + 1);
		
		if($beforeSend !== null)
		{
			$beforeSend();
		}
		
		$length = $this->write('session_append', $sessionId, $path, [
			$this->lifetime * 1000,
			time(),
			$limit,
			$encoded,
			$this->encodePath($path),
			$this->flag($seen),
		]);
		
		if($this->ended($length) === true)
		{
			return false;
		}
		
		return is_int($length) === true
			? $length
			: null;
	}
	
	/**
	 * Moves the document to a new session id in one atomic step, document
	 * or not: the old id is retired, its mark holding the new id. With an
	 * activity sorted set given, the same step takes the old id out of it
	 * and stamps the new id of a moved document in. Returns 1 when a
	 * document moved, 0 when there was none and -1 when the old id was
	 * already ended (its mark exists, or the document the caller has seen is
	 * gone): then nothing moves and nothing is marked. A call whose reply
	 * was lost is asked again, up to MOVE_RETRIES times, with the same new
	 * id: the move answers a second run as it answered the first, so it is
	 * sent as a repeatable call too (see Functions::callRepeatable()). An
	 * error reply that phpredis raises itself, OOM at the memory limit, is
	 * an answer: the server refused the move as a whole
	 *
	 * @throws Exception when the call failed, also without a connection:
	 *         the id did not change
	 * @throws RedisException|RedisClusterException for an error reply that
	 *         phpredis raises, before any reply was lost: the id did not
	 *         change; and when no try got a reply: the move may have run, and
	 *         then the old id is ended
	 */
	public function rename(
		#[SensitiveParameter]
		string $sessionId,
		#[SensitiveParameter]
		string $newSessionId,
		?string $activityKey = null,
		bool $seen = false,
	): int
	{
		$keys = [$this->key($sessionId), $this->key($newSessionId), $this->retiredKey($sessionId)];
		if($activityKey !== null)
		{
			$keys[] = $activityKey;
		}
		
		// the time and the old id serve the activity set only
		$args = [
			$this->lifetime * 1000,
			self::RETIRED_SECONDS * 1000,
			$newSessionId,
			time(),
			$sessionId,
			$this->flag($seen),
		];
		
		// a reply that never came may hide a move that ran: until a try answers with the move's own
		// answer, it is asked again
		$lost = null;
		for($try = 0; $try <= static::MOVE_RETRIES; $try++)
		{
			// a connect that failed holds getClient() back for a while: a retry connects all the same
			if($lost !== null && $this->connection->isConnected() === false)
			{
				$this->connection->connect();
			}
			
			// the client the call goes out on, to tell an error reply from a lost one afterwards
			$client = $this->getClient();
			try
			{
				$reply = $this->call('session_rename', $keys, $args, repeatable: true);
			}
			catch(RedisException|RedisClusterException $exception)
			{
				// an error reply the client raised is the server's answer: the move did not run. After a lost
				// reply it is not, the lost try may have moved the session
				if($lost === null
					&& $client?->getLastError() === $exception->getMessage())
				{
					throw $exception;
				}
				
				$lost??= $exception;
				
				continue;
			}
			
			// before a lost reply an error or a missing connection is the answer; after one it is not
			if($lost === null || is_int($reply) === true)
			{
				return $this->moved($reply);
			}
		}
		
		throw $lost;
	}
	
	/**
	 * Copies the document to a new session id and leaves the old id
	 * unmarked, the mark check and the copy in one atomic step; with an
	 * activity sorted set given, the same step stamps the new id of a
	 * copied document in. Returns what rename() returns, $seen read as there
	 *
	 * @throws Exception when the call failed, also without a connection
	 */
	public function copy(
		#[SensitiveParameter]
		string $sessionId,
		#[SensitiveParameter]
		string $newSessionId,
		?string $activityKey = null,
		bool $seen = false,
	): int
	{
		$keys = [$this->key($sessionId), $this->key($newSessionId), $this->retiredKey($sessionId)];
		if($activityKey !== null)
		{
			$keys[] = $activityKey;
		}
		
		// the time and the new id serve the activity set only
		$args = [
			$this->lifetime * 1000,
			time(),
			$newSessionId,
			$this->flag($seen),
		];
		
		return $this->moved($this->call('session_copy', $keys, $args));
	}
	
	/**
	 * Ends one id in one atomic call: deletes its document and its member of
	 * the given activity sorted set and marks it retired. A mark that is
	 * already there keeps its value, the new id a rename wrote into it,
	 * which is returned; null when the id was not moved. An id with neither
	 * a document nor a mark gets no mark, nothing of it could come back -
	 * unless it is $named: the id a mark named, which a request that moved
	 * there may still write to
	 *
	 * @throws Exception when the call failed: the id may not be ended
	 */
	public function end(
		#[SensitiveParameter]
		string $sessionId,
		string $activityKey,
		bool $named = false,
	): ?string
	{
		$movedTo = $this->call('session_end',
			[
				$this->key($sessionId),
				$this->retiredKey($sessionId),
				$activityKey,
			],
			[
				self::RETIRED_SECONDS * 1000,
				self::RETIRED_NO_SUCCESSOR,
				$sessionId,
				$named === true ? '1' : '',
			],
		);
		
		// the function always answers the mark's value: anything else is a
		// failed call, and a logout must not pass for done then
		if(is_string($movedTo) === false)
		{
			throw new Exception(
				'The session could not be ended.');
		}
		
		// keys are built only from a value that is a session id
		return preg_match(self::SESSION_ID_PATTERN, $movedTo) === 1
			? $movedTo
			: null;
	}
	
	/**
	 * Slides the expiration of the session document in one call; with an
	 * activity sorted set given, the same call stamps the id into it - only
	 * while the document exists and the id is not ended, so an id without a
	 * document adds nothing and a late request cannot put an ended id
	 * back - and with $trimBefore (unix time) drops the members not stamped
	 * since. The commands the caller adds to the given pipeline follow in a
	 * round trip of their own. Returns whether the document exists; false
	 * also without a connection. $ended turns true when the id is ended: its
	 * retired mark exists
	 */
	public function touch(
		#[SensitiveParameter]
		string $sessionId,
		#[SensitiveParameter]
		?Closure $alongside = null,
		?string $activityKey = null,
		?int $trimBefore = null,
		?bool &$ended = null,
	): bool
	{
		$ended = false;
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		$keys = [$this->key($sessionId), $this->retiredKey($sessionId)];
		if($activityKey !== null)
		{
			$keys[] = $activityKey;
		}
		
		// the lifetime goes as a string: a typed millisecond value past 2^31
		// is cut to a negative one where a C long has 32 bits, and that
		// deletes the document
		$exists = $this->call('session_touch', $keys, [
			(string)($this->lifetime * 1000),
			(string)time(),
			$sessionId,
			$trimBefore !== null ? (string)$trimBefore : '',
		]);
		$ended = $exists === -1;
		
		if($alongside !== null)
		{
			$pipeline = $client->pipeline();
			$alongside($pipeline);
			
			$this->sendOrClose($client, static fn(): mixed => $pipeline->exec());
		}
		
		return $exists === 1;
	}
	
	/**
	 * Runs the caller's commands on this store's client, which is closed
	 * when a failure may have left a reply on its connection (see
	 * Functions::sendOrClose()); the commands' answer, null without a
	 * connection
	 */
	public function send(
		#[SensitiveParameter]
		Closure $commands,
	): mixed
	{
		if(($client = $this->getClient()) === null)
		{
			return null;
		}
		
		return $this->sendOrClose($client, static fn(): mixed => $commands($client));
	}
	
	/**
	 * Calls a function of the session library (see Functions::call()), sent
	 * as Functions::callRepeatable() sends one when $repeatable. A phpredis
	 * exception is thrown as a copy (see copied())
	 */
	protected function call(
		string $function,
		#[SensitiveParameter]
		array $keys = [],
		#[SensitiveParameter]
		array $args = [],
		bool $readOnly = false,
		bool $repeatable = false,
	): mixed
	{
		try
		{
			return $repeatable === true
				? $this->functions->callRepeatable($function, $keys, $args)
				: $this->functions->call($function, $keys, $args, $readOnly);
		}
		catch(RedisException|RedisClusterException $exception)
		{
			throw $this->copied($exception);
		}
	}
	
	/**
	 * Runs $send, a command of $client, as Functions::sendOrClose() does; a
	 * phpredis exception is thrown as a copy (see copied())
	 */
	protected function sendOrClose(
		RedisClient|RedisClusterClient $client,
		#[SensitiveParameter]
		Closure $send,
	): mixed
	{
		try
		{
			return $this->functions->sendOrClose($client, $send);
		}
		catch(RedisException|RedisClusterException $exception)
		{
			throw $this->copied($exception);
		}
	}
	
	/**
	 * A phpredis exception as the store throws it: the client's own frame and
	 * the frames below the store hold the keys, and with them the session id,
	 * among their arguments, so it is a new one of the same class, message and
	 * code, made here, where every id is a SensitiveParameter, without the
	 * original as its previous
	 */
	protected function copied(
		#[SensitiveParameter]
		RedisException|RedisClusterException $exception,
	): RedisException|RedisClusterException
	{
		return new ($exception::class)($exception->getMessage(), $exception->getCode());
	}
	
	/**
	 * RedisJSON bracket notation allows any character in a key; an
	 * INTEGER segment addresses a json array element instead - numeric
	 * STRINGS stay object keys, so only the array path form can carry
	 * real indices ("a.5.b" splits into strings). The store's own reads and
	 * writes resolve an integer segment where the parent's type is known:
	 * on a map it is the key of its digits. A segment that would read as
	 * one of the reserved keys addresses the key as it is stored, escaped
	 * (see escapeKey())
	 *
	 * @throws Exception for a segment that starts with a space (see segments())
	 */
	public static function jsonPath(
		array $path,
	): string
	{
		$jsonPath = '$';
		foreach(static::segments($path) as $segment)
		{
			if(is_int($segment) === true)
			{
				$jsonPath.= '[' . $segment . ']';
				
				continue;
			}
			
			$jsonPath.= '["'
				. str_replace(['\\', '"'], ['\\\\', '\\"'], static::escapeKey($segment))
				. '"]';
		}
		
		return $jsonPath;
	}
	
	/**
	 * The path's segments as the store addresses them, the one place every
	 * path passes: an integer stays an integer, anything else becomes a
	 * string. The handler checks a path here before its first call, so a
	 * refused path sends nothing
	 *
	 * @return list<int|string>
	 * @throws Exception for a string that starts with a space: RedisJSON
	 *         drops leading spaces from a bracketed key, so the path would
	 *         address another key than the one named; and for a string that
	 *         is not UTF-8, which JSON cannot carry
	 */
	public static function segments(
		array $path,
	): array
	{
		$segments = [];
		foreach($path as $segment)
		{
			if(is_int($segment) === false)
			{
				$segment = (string)$segment;
				if(str_starts_with($segment, ' ') === true)
				{
					throw new Exception(
						'A session path segment cannot start with a space.');
				}
				
				if(mb_check_encoding($segment, 'UTF-8') === false)
				{
					throw new Exception(sprintf(
						'The session path %s holds a segment that is not UTF-8.',
						static::where($path)));
				}
			}
			$segments[] = $segment;
		}
		
		return $segments;
	}
	
	/**
	 * Reads the paths in one call with the lock checks of $lockIds riding
	 * along (see checkedCall()). The matches of each path, in order: empty
	 * for a path that holds no value, for every path of an ended id -
	 * $ended turns true then - and for every path without a connection
	 *
	 * @param list<list<int|string>> $paths
	 * @return list<array>
	 */
	protected function fetch(
		#[SensitiveParameter]
		string $sessionId,
		array $paths,
		#[SensitiveParameter]
		array $lockIds,
		bool $seen = false,
		?bool &$ended = null,
	): array
	{
		$arguments = [count($paths), $this->flag($seen), ...array_map($this->encodePath(...), $paths)];
		$reply = $this->checkedCall('session_get', $sessionId, $lockIds, $arguments);
		
		$ended = $reply === self::ENDED;
		$matches = is_string($reply) === true && $ended === false
			? json_decode($reply, true, flags: JSON_THROW_ON_ERROR)
			: [];
		
		$lists = [];
		foreach(array_keys($paths) as $index)
		{
			$lists[] = $matches[$index] ?? [];
		}
		
		return $lists;
	}
	
	/**
	 * Reads the value lock() is after and checks that the lock is this
	 * store's: what its key holds must be the token MemoLock took it with.
	 * Only then is it recorded as held. A lock MemoLock went ahead without
	 * (its wait ran out, or Redis failed) is forgotten there too, so it
	 * never counts as this request's, and a wait for it waits. On an ended id
	 * the lock is recorded the same way, nothing is read and $ended turns
	 * true
	 */
	protected function readHeld(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		#[SensitiveParameter]
		string $lockId,
		bool $seen,
		?bool &$ended,
	): mixed
	{
		// MemoLock's record of the lock: the token of its release
		$token = $this->memoLock->releaseCall($lockId)[2][0] ?? null;
		
		$reply = $this->call('session_get_held',
			[$this->key($sessionId), $this->retiredKey($sessionId), $this->lockKey($lockId)],
			[$this->encodePath($path), $token ?? '', $this->flag($seen)],
			readOnly: true,
		);
		$ended = is_array($reply) === true && ($reply[1] ?? null) === self::ENDED;
		
		if($token !== null
			&& is_array($reply) === true
			&& (int)($reply[0] ?? 0) === 1)
		{
			$this->lockTokens[$lockId] = $token;
		}
		else
		{
			// a token that could not be read is no proof either
			$this->memoLock->released($lockId);
		}
		
		// the value read, unless the id was ended
		$found = is_array($reply) === true
			&& is_string($reply[1] ?? null) === true
			&& $ended === false;
		
		return $this->decode($found === true
			? json_decode($reply[1], true, flags: JSON_THROW_ON_ERROR)
			: [], $path);
	}
	
	/**
	 * Forgets a lock of this store that has run out: it is not released,
	 * and MemoLock forgets it too
	 */
	protected function forget(
		#[SensitiveParameter]
		string $lockId,
	): void
	{
		if(array_key_exists($lockId, $this->lockTokens) === false)
		{
			return;
		}
		
		unset($this->lockTokens[$lockId]);
		
		$this->memoLock->released($lockId);
	}
	
	/**
	 * The lock keys of $lockIds and the tokens this store holds them with
	 * ('' for a lock it does not hold), for a function's KEYS and ARGV
	 *
	 * @return array{0: list<string>, 1: list<string>}
	 */
	protected function lockArguments(
		#[SensitiveParameter]
		array $lockIds,
	): array
	{
		$lockKeys = [];
		$tokens = [];
		foreach($lockIds as $lockId)
		{
			$lockKeys[] = $this->lockKey($lockId);
			$tokens[] = $this->lockTokens[$lockId] ?? '';
		}
		
		return [$lockKeys, $tokens];
	}
	
	/**
	 * The ids among $lockIds of the locks this store took
	 *
	 * @return list<string>
	 */
	protected function ownLockIds(
		#[SensitiveParameter]
		array $lockIds,
	): array
	{
		return array_values(array_filter($lockIds,
			fn(string $lockId): bool => array_key_exists($lockId, $this->lockTokens)));
	}
	
	/**
	 * Calls a read function with the id's retired mark and the lock keys of
	 * $lockIds, each with the token this store took it with ('' for none):
	 * the Lua side answers an ended id at once, and a refusal for a lock
	 * another request holds, which is waited for (see untilFree()). Once the
	 * waits are used up, the function is called without the lock checks.
	 * Returns the function's reply
	 */
	protected function checkedCall(
		string $function,
		#[SensitiveParameter]
		string $sessionId,
		#[SensitiveParameter]
		array $lockIds,
		#[SensitiveParameter]
		array $arguments,
	): mixed
	{
		return $this->untilFree(function(bool $past) use ($function, $sessionId, $lockIds, $arguments): array
		{
			// past the locks the value is read as it is
			$checked = $past === true ? [] : $lockIds;
			[$lockKeys, $tokens] = $this->lockArguments($checked);
			
			$reply = $this->call($function,
				[$this->key($sessionId), $this->retiredKey($sessionId), ...$lockKeys],
				[...$arguments, ...$tokens],
				readOnly: true,
			);
			
			// a read's refusal counts the lock keys from 0
			$refused = $this->refusedAt($reply);
			$lockId = $refused !== null
				? $checked[$refused] ?? $checked[0]
				: null;
			
			// a lock of this store that another request holds now: MemoLock
			// stops counting it as this request's, while the store keeps its
			// token, so a write under it is refused
			if($lockId !== null
				&& array_key_exists($lockId, $this->lockTokens) === true)
			{
				$this->memoLock->released($lockId);
			}
			
			return [$reply, $lockId];
		});
	}
	
	/**
	 * Runs $call until no lock another request holds is in its way: $call
	 * sends the call with the lock checks ($past false) and answers its
	 * reply with the id of the lock that held it up, null when none did.
	 * That lock is waited for while it is held, by its holder or by one that
	 * took it meanwhile, and the call is sent again. The waits share one
	 * budget: wait_attempts of them, one that ended with a release included,
	 * the window halved after one that ran out. Once it is used up, $call
	 * sends the call past the other requests' locks ($past true). Returns the
	 * reply
	 *
	 * @param Closure(bool): array{0: mixed, 1: ?string} $call
	 */
	protected function untilFree(
		#[SensitiveParameter]
		Closure $call,
	): mixed
	{
		$attempts = $this->memoLock->getQueueWaitAttempts();
		$windowMs = $windowJitterMs = $this->memoLock->getQueueLockTtlMs();
		for($attempt = 0; $attempt <= $attempts; $attempt++)
		{
			[$reply, $lockId] = $call(false);
			if($lockId === null)
			{
				return $reply;
			}
			
			// the last check only looks, it does not wait again
			if($attempt === $attempts)
			{
				break;
			}
			
			if($this->memoLock->waitForAny([$lockId], $windowJitterMs) === false)
			{
				// a shorter window after one that ran out
				$windowMs/= 2;
				$windowJitterMs = $windowMs + random_int(0, (int)($windowMs * 0.5));
			}
		}
		
		return $call(true)[0];
	}
	
	/**
	 * Calls a write function with the id's retired mark and the path's
	 * lock keys passed as extra KEYS, each with the token this store took it
	 * with as extra ARGV - the Lua side refuses, in the same step as the
	 * write, to write to an ended id, under a lock of this store that ran
	 * out, or over a value locked by another request. An ended id drops the
	 * write; another request's lock is waited for (see untilFree()), and
	 * once the waits are used up the write goes past the other requests'
	 * locks, the store's own still checked. Returns the function's reply, a
	 * refusal (see ended()) for a dropped write
	 *
	 * @throws Exception for a lock of this store on the path or above it
	 *         that ran out - nothing is written, as the value may have
	 *         changed since it was read under the lock - and for a write
	 *         that cannot be done (see written())
	 */
	protected function write(
		string $function,
		#[SensitiveParameter]
		string $sessionId,
		array $path,
		#[SensitiveParameter]
		array $arguments,
	): mixed
	{
		$lockIds = $this->lockScope($sessionId, $path);
		
		return $this->untilFree(function(bool $past) use ($function, $sessionId, $path, $arguments, $lockIds): array
		{
			// past the other requests' locks the store's own still ride along
			$checked = $past === true ? $this->ownLockIds($lockIds) : $lockIds;
			[$lockKeys, $tokens] = $this->lockArguments($checked);
			
			// the mark first: an ended id is refused at 0 and never waits
			$result = $this->written($path, $this->call($function,
				[$this->key($sessionId), $this->retiredKey($sessionId), ...$lockKeys],
				[...$arguments, ...$tokens],
			));
			
			$lost = $this->lostAt($result);
			if($lost !== null)
			{
				$this->throwLost($checked[$lost - 1] ?? $checked[0], $lockIds, $path);
			}
			
			$refused = $this->refusedAt($result);
			$lockId = $refused !== null && $refused > 0
				? $checked[$refused - 1] ?? $checked[0]
				: null;
			
			return [$result, $lockId];
		});
	}
	
	/**
	 * Throws for a write refused under the lock $lockId of this store, which
	 * has run out: the lock is forgotten, and the message names the lock and
	 * the write by their paths
	 *
	 * @throws Exception always
	 */
	protected function throwLost(
		#[SensitiveParameter]
		string $lockId,
		#[SensitiveParameter]
		array $lockIds,
		array $path,
	): never
	{
		$this->forget($lockId);
		
		// a lock's place in the scope is the number of segments it covers
		$level = (int)array_search($lockId, $lockIds, true);
		
		throw new Exception(sprintf(
			'The session lock of %s ran out before the write to %s: nothing was written.',
			static::where(array_slice($path, 0, $level)),
			static::where($path),
		));
	}
	
	/**
	 * A write function's reply, when the write was done or refused (see
	 * ended()); a write that did not happen never passes for one that did.
	 * No write function answers false: false is an error reply, or a call
	 * that reached no server (no connection, no library loaded)
	 *
	 * @throws Exception for an error reply, a call that reached no server, a
	 *         list with entries in the way of the path, a path that names a
	 *         reserved key inside a stored object, a write that did not land
	 *         and an increment past the range of numbers - nothing was changed
	 */
	protected function written(
		array $path,
		mixed $result,
	): mixed
	{
		if($result === false)
		{
			$error = $this->getClient()?->getLastError();
			
			throw new Exception($error !== null
				? 'The session value could not be written: ' . $error
				: 'The session value could not be written.');
		}
		
		if(is_string($result) === false)
		{
			return $result;
		}
		
		if(str_starts_with($result, self::CONFLICT) === true)
		{
			$above = (int)substr($result, strlen(self::CONFLICT));
			
			throw new Exception(sprintf(
				'A list with entries is in the way of the session path "%s" at %s.',
				implode('.', $path),
				$above === 0
					? 'the root'
					: '"' . implode('.', array_slice($path, 0, $above)) . '"',
			));
		}
		
		// a stored object's map holds no reserved key of the application: a
		// read of the object would never show it
		if(str_starts_with($result, self::RESERVED) === true)
		{
			$above = (int)substr($result, strlen(self::RESERVED));
			
			throw new Exception(sprintf(
				'The session path %s cannot write the key "%s" into the stored object at %s.',
				static::where($path),
				$path[$above] ?? '',
				static::where(array_slice($path, 0, $above))));
		}
		
		return match($result)
		{
			self::UNWRITTEN => throw new Exception(
				'The session value could not be written.'),
			self::OVERFLOW => throw new Exception(
				'The session value would leave the range of numbers.'),
			default => $result,
		};
	}
	
	/**
	 * Whether a write's reply is a refusal: write() only returns one when
	 * the id is ended (see the class), and the write was dropped
	 */
	protected function ended(
		mixed $result,
	): bool
	{
		return $this->refusedAt($result) !== null;
	}
	
	/**
	 * The answer of a rename or a copy: an integer, or the call failed and
	 * the id switch must not go ahead as if it had happened
	 *
	 * @throws Exception for any other reply
	 */
	protected function moved(
		mixed $result,
	): int
	{
		if(is_int($result) === false)
		{
			throw new Exception(
				'The session id could not be changed.');
		}
		
		return $result;
	}
	
	/**
	 * The index of the key that refused a write (see LOCKED), null for a
	 * write that went through
	 */
	protected function refusedAt(
		mixed $result,
	): ?int
	{
		if(is_string($result) === false
			|| str_starts_with($result, self::LOCKED) === false)
		{
			return null;
		}
		
		return (int)substr($result, strlen(self::LOCKED));
	}
	
	/**
	 * The index of the lock whose running out refused a write (see LOST),
	 * null for any other reply
	 */
	protected function lostAt(
		mixed $result,
	): ?int
	{
		if(is_string($result) === false
			|| str_starts_with($result, self::LOST) === false)
		{
			return null;
		}
		
		return (int)substr($result, strlen(self::LOST));
	}
	
	/**
	 * A flag as the session functions take it: '1' for true, '' for false
	 */
	protected function flag(
		bool $value,
	): string
	{
		return $value === true ? '1' : '';
	}
	
	/**
	 * The lock ids guarding a path, broadest first: the whole-session
	 * lock (the [] root), every ancestor, and the path itself - a lock
	 * taken anywhere above a value also covers it
	 */
	protected function lockScope(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
	): array
	{
		$lockIds = [$this->lockId($sessionId, [])];
		
		$ancestor = [];
		foreach($path as $segment)
		{
			$ancestor[] = $segment;
			$lockIds[] = $this->lockId($sessionId, $ancestor);
		}
		
		return $lockIds;
	}
	
	protected function ancestorLockIds(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
	): array
	{
		$lockIds = $this->lockScope($sessionId, $path);
		array_pop($lockIds); // the path's own lock is not an ancestor
		
		return $lockIds;
	}
	
	/**
	 * Waits for the broadest foreign lock among the given ids, if any
	 */
	protected function waitForForeignLocks(
		#[SensitiveParameter]
		string $sessionId,
		#[SensitiveParameter]
		array $lockIds,
	): void
	{
		if($lockIds === [])
		{
			return;
		}
		
		$this->fetch($sessionId, [], $lockIds);
	}
	
	protected function key(
		#[SensitiveParameter]
		string $sessionId,
	): string
	{
		return $this->prefixer
			->prefix($sessionId);
	}
	
	/**
	 * The retired mark beside the document of an id, under the same prefix
	 * (and so the same cluster slot)
	 */
	protected function retiredKey(
		#[SensitiveParameter]
		string $sessionId,
	): string
	{
		return $this->prefixer->prefix($sessionId)
			. ':' . self::TYPE_RETIRED;
	}
	
	/**
	 * A value lock is scoped to the exact path within a session; MemoLock
	 * suffixes the id (":lock"), so basing it on the prefixed document key
	 * keeps all session keys under one prefix - the root lock id is the
	 * document key itself. The segments are joined with dots, a dot or a
	 * backslash inside a segment escaped with a backslash: ['a.b'] and
	 * ['a', 'b'] never share a lock, an ordinary path reads as before
	 */
	protected function lockId(
		#[SensitiveParameter]
		string $sessionId,
		array $path,
	): string
	{
		if($path === [])
		{
			return $this->key($sessionId);
		}
		
		$escaped = [];
		foreach($path as $segment)
		{
			$escaped[] = str_replace(['\\', '.'], ['\\\\', '\\.'], (string)$segment);
		}
		
		return $this->key($sessionId) . ':' . implode('.', $escaped);
	}
	
	/**
	 * The redis key of a value lock (the MemoLock prefixer puts the
	 * ":lock" type suffix last)
	 */
	protected function lockKey(
		#[SensitiveParameter]
		string $lockId,
	): string
	{
		return $this->memoLock->getPrefixer()
			->prefix(MemoLock::TYPE_LOCK, $lockId);
	}
	
	/**
	 * The value as JSON for the path $at, a place $above containers deep
	 * (see normalize() and encodeWithin())
	 */
	protected function encode(
		mixed $value,
		array $at,
		int $above,
	): string
	{
		return $this->encodeWithin($this->normalize($value, $at, $above), $above);
	}
	
	/**
	 * The document root as JSON: always a map, so every path can be written
	 * into it - an empty value is the empty map (PHP's [] would be a list)
	 *
	 * @throws Exception for a value that is no array, and for a list with
	 *         entries
	 */
	protected function encodeRoot(
		mixed $value,
	): string
	{
		$array = $value instanceof BaseArrayObject
			? $value->getArrayCopy()
			: $value;
		
		if(is_array($array) === false)
		{
			throw new Exception(
				'The session document root must be an array.');
		}
		
		if($array === [])
		{
			return '{}';
		}
		
		if(array_is_list($array) === true)
		{
			throw new Exception(
				'The session document root must be a map, not a list.');
		}
		
		return $this->encode($array, [], 0);
	}
	
	/**
	 * A normalized value as JSON for a place $above containers deep (the
	 * document's root map and the maps of the path above the value): what
	 * RedisJSON would refuse midway is refused here, before anything is sent
	 *
	 * @throws Exception when the value and its path would nest deeper than
	 *         DEPTH_LIMIT containers
	 */
	protected function encodeWithin(
		mixed $normalized,
		int $above,
	): string
	{
		$depth = static::DEPTH_LIMIT - $above;
		
		// json_encode() takes no depth below 1: a scalar needs none
		if($depth < 0
			|| ($depth === 0 && (is_array($normalized) === true || is_object($normalized) === true)))
		{
			throw $this->tooDeep();
		}
		
		try
		{
			return json_encode($normalized,
				JSON_THROW_ON_ERROR
					| JSON_UNESCAPED_UNICODE
					| JSON_UNESCAPED_SLASHES,
				max(1, $depth),
			);
		}
		catch(JsonException $exception)
		{
			if($exception->getCode() === JSON_ERROR_DEPTH)
			{
				throw $this->tooDeep();
			}
			
			throw $exception;
		}
	}
	
	/**
	 * The refusal of a value that would nest deeper than DEPTH_LIMIT
	 * containers
	 */
	protected function tooDeep(): Exception
	{
		return new Exception(sprintf(
			'The session value would nest deeper than %d levels, its path included.',
			static::DEPTH_LIMIT));
	}
	
	/**
	 * The path as ONE cjson argument for the functions - a json array
	 * survives the wire with the integer/string distinction intact (loose
	 * protocol arguments are stringified). An integer goes as a list that
	 * holds its digits: Lua reads a JSON number as a double, which keeps the
	 * digits only up to 2^53, and two integers would then share one key. A
	 * string goes escaped, as the key is stored (see escapeKey())
	 */
	protected function encodePath(
		array $path,
	): string
	{
		$segments = [];
		foreach(static::segments($path) as $segment)
		{
			$segments[] = is_int($segment) === true
				? [(string)$segment]
				: static::escapeKey($segment);
		}
		
		return json_encode($segments,
			JSON_THROW_ON_ERROR
				| JSON_UNESCAPED_UNICODE
				| JSON_UNESCAPED_SLASHES,
		);
	}
	
	/**
	 * The value of a path's matches ("$"-path JSON.GET replies are lists of
	 * matches), null for none. The document's root is the application's
	 * map: it is never built into an object or read as a leaf, only its
	 * entries are
	 */
	protected function decode(
		array $matches,
		array $path,
	): mixed
	{
		$value = $matches[0] ?? null;
		
		return $path === [] && is_array($value) === true
			? $this->entries($value)
			: $this->denormalize($value);
	}
	
	/**
	 * Prepares a value for JSON storage, $at being where it goes (the
	 * write's path and the keys inside the value) and $above the containers
	 * above it: an array's entries one by one, its keys escaped; a binary
	 * string as a leaf; a Node as its value; a Storable as its fields beside
	 * its class name; a date and an enum case in their stored form; stdClass
	 * and ArrayObject as maps (read back as arrays); a JsonSerializable as
	 * the value its jsonSerialize() gives. $forms counts the JsonSerializable
	 * objects in a row whose form was the next one (see jsonForm())
	 *
	 * @throws Exception for a resource and any other object, naming $at and
	 *         its class, for a Storable whose fields hold KEY_CLASS, for a key
	 *         that is not UTF-8, and for a value nested deeper than
	 *         DEPTH_LIMIT containers
	 */
	protected function normalize(
		mixed $value,
		array $at,
		int $above,
		int $forms = 0,
	): mixed
	{
		if(is_array($value) === true)
		{
			return $this->normalizeArray($value, $at, $above);
		}
		
		// json requires UTF-8 - a binary string round-trips as a leaf
		if(is_string($value) === true
			&& mb_check_encoding($value, 'UTF-8') === false)
		{
			return [
				self::KEY_SERIALIZED => base64_encode(serialize($value)),
			];
		}
		
		if(is_scalar($value) === true
			|| $value === null)
		{
			return $value;
		}
		
		if(is_object($value) === false)
		{
			throw new Exception(sprintf(
				'The session cannot store a %s at %s.',
				get_debug_type($value),
				static::where($at)));
		}
		
		return match(true)
		{
			// a value of the session itself: what its read gives, objects included
			$value instanceof Node => $this->normalize($value->get(), $at, $above),
			$value instanceof Storable => $this->storable($value, $at, $above),
			$value instanceof DateTimeInterface => $this->date($value),
			$value instanceof UnitEnum => [
				self::KEY_CLASS => $value::class,
				'case' => $value->name,
			],
			// plain json data by nature (Model::export() and json_decode both
			// produce it) - read back as an array, which Model::restore() takes
			$value instanceof stdClass => $this->normalizeArray(get_object_vars($value), $at, $above),
			// checked before JsonSerializable, which Ovos\ArrayObject implements:
			// its entries are normalized one by one, and a list stays a list
			$value instanceof BaseArrayObject => $this->normalizeArray($value->getArrayCopy(), $at, $above),
			$value instanceof JsonSerializable => $this->jsonForm($value, $at, $above, $forms),
			default => throw $this->refused($value, $at),
		};
	}
	
	/**
	 * The entries of a list or a map, normalized, each key escaped (see
	 * escapeKey()); the list or map is a container $above others deep
	 *
	 * @throws Exception for a key that is not UTF-8, and for a container past
	 *         DEPTH_LIMIT: a value that holds itself, a Storable among its own
	 *         fields or an array that holds a reference to itself, ends there
	 */
	protected function normalizeArray(
		array $value,
		array $at,
		int $above,
	): array
	{
		if($above >= static::DEPTH_LIMIT)
		{
			throw $this->tooDeep();
		}
		
		$normalized = [];
		foreach($value as $key => $entry)
		{
			// JSON carries no key that is not UTF-8
			if(is_string($key) === true
				&& mb_check_encoding($key, 'UTF-8') === false)
			{
				throw new Exception(sprintf(
					'The session cannot store a key that is not UTF-8 at %s.',
					static::where([...$at, $key])));
			}
			
			$normalized[static::escapeKey($key)] = $this->normalize($entry, [...$at, $key], $above + 1);
		}
		
		return $normalized;
	}
	
	/**
	 * A Storable as its fields with its class name under KEY_CLASS, a map
	 * $above containers deep
	 *
	 * @throws Exception for fields that hold KEY_CLASS themselves, and for a
	 *         class without a name to build it by again (an anonymous one)
	 */
	protected function storable(
		Storable $value,
		array $at,
		int $above,
	): array
	{
		$class = $value::class;
		if(preg_match(static::CLASS_PATTERN, $class) !== 1)
		{
			throw $this->refused($value, $at);
		}
		
		$fields = $value->toSession();
		if(array_key_exists(self::KEY_CLASS, $fields) === true)
		{
			throw new Exception(sprintf(
				'The session form of an object of class "%s" at %s cannot hold the key "%s".',
				$class,
				static::where($at),
				self::KEY_CLASS));
		}
		
		return [self::KEY_CLASS => $class] + $this->normalizeArray($fields, $at, $above);
	}
	
	/**
	 * A date as its instant and its time zone; a subclass is stored as the
	 * one of the two classes it extends
	 */
	protected function date(
		DateTimeInterface $value,
	): array
	{
		return [
			self::KEY_CLASS => $value instanceof DateTimeImmutable
				? DateTimeImmutable::class
				: DateTime::class,
			'time' => $value->format(static::DATE_FORMAT),
			'timezone' => $value->format('e'),
		];
	}
	
	/**
	 * A JsonSerializable as the value its jsonSerialize() gives, asked once
	 * and stored by the rules of any value at its place: its keys escaped,
	 * the objects in it stored by their own rules or refused, so what was
	 * checked is what is stored. A form that is the object itself is refused
	 * as an object the session cannot store; a form that is again a
	 * JsonSerializable is asked in turn, at most DEPTH_LIMIT of them in a row
	 *
	 * @throws Exception for what normalize() throws for the form, for the
	 *         object as its own form and for a chain of forms past the limit
	 */
	protected function jsonForm(
		JsonSerializable $value,
		array $at,
		int $above,
		int $forms,
	): mixed
	{
		// each form may hand on a new object: a chain of them ends here
		if($forms >= static::DEPTH_LIMIT)
		{
			throw $this->tooDeep();
		}
		
		$form = $value->jsonSerialize();
		if($form === $value)
		{
			throw $this->refused($value, $at);
		}
		
		return $this->normalize($form, $at, $above, $forms + 1);
	}
	
	/**
	 * The refusal of an object the session cannot store
	 */
	protected function refused(
		object $value,
		array $at,
	): Exception
	{
		return new Exception(sprintf(
			'The session cannot store an object of class "%s" at %s: store its data, or let the class implement %s.',
			get_debug_type($value),
			static::where($at),
			Storable::class));
	}
	
	/**
	 * A path for a message; a segment that is not UTF-8 shows its bytes past
	 * ASCII as \xNN, so the message itself stays UTF-8
	 */
	protected static function where(
		array $at,
	): string
	{
		if($at === [])
		{
			return 'the root';
		}
		
		$segments = [];
		foreach($at as $segment)
		{
			$segment = (string)$segment;
			$segments[] = mb_check_encoding($segment, 'UTF-8') === true
				? $segment
				: preg_replace_callback('/[\x80-\xff]/',
					static fn(array $byte): string => sprintf('\x%02x', ord($byte[0])),
					$segment);
		}
		
		return '"' . implode('.', $segments) . '"';
	}
	
	/**
	 * A key of the application, or a path segment, as it is stored: one that
	 * would read as a reserved key, with or without escapes in front, gets
	 * one more escape. Every other key is stored as it is, and no key of the
	 * application is ever stored as a reserved key itself, so two keys never
	 * share a stored key and unescapeKey() gives each one back
	 */
	protected static function escapeKey(
		int|string $key,
	): int|string
	{
		return is_string($key) === true
			&& preg_match(static::ESCAPED_PATTERN, $key) === 1
			? self::ESCAPE . $key
			: $key;
	}
	
	/**
	 * A stored key as the application wrote it (see escapeKey()); a reserved
	 * key itself stays as it is
	 */
	protected static function unescapeKey(
		int|string $key,
	): int|string
	{
		return is_string($key) === true
			&& str_starts_with($key, self::ESCAPE) === true
			&& preg_match(static::ESCAPED_PATTERN, $key) === 1
			? substr($key, strlen(self::ESCAPE))
			: $key;
	}
	
	/**
	 * A stored value as PHP: entries first, then the value itself - a leaf
	 * as its string, a map with KEY_CLASS as the object it names (see
	 * build()). A map that builds nothing, and a leaf that holds no string,
	 * read back as the stored map
	 */
	protected function denormalize(
		mixed $value,
	): mixed
	{
		if(is_array($value) === false)
		{
			return $value;
		}
		
		if(count($value) === 1
			&& is_string($value[self::KEY_SERIALIZED] ?? null) === true)
		{
			return $this->leafString($value[self::KEY_SERIALIZED]) ?? $value;
		}
		
		// a map that holds the class key beside its escaped twin is no form the
		// library writes: it builds nothing (see entries())
		$entries = $this->entries($value);
		if(array_key_exists(self::KEY_CLASS, $value) === false
			|| static::holdsTwins($value) === true)
		{
			return $entries;
		}
		
		$fields = $entries;
		unset($fields[self::KEY_CLASS]);
		
		return $this->build($value[self::KEY_CLASS], $fields) ?? $entries;
	}
	
	/**
	 * The entries of a stored list or map, each value read back and each
	 * key unescaped. A map that holds a reserved key both bare and with one
	 * escape in front keeps its keys as stored: unescaped, the two would
	 * share one key, and neither may be lost
	 */
	protected function entries(
		array $value,
	): array
	{
		$asStored = static::holdsTwins($value);
		
		$entries = [];
		foreach($value as $key => $entry)
		{
			$entries[$asStored === true ? $key : static::unescapeKey($key)] = $this->denormalize($entry);
		}
		
		return $entries;
	}
	
	/**
	 * Whether a stored map holds a reserved key both bare and with one escape
	 * in front: a planted map, or a leaf a write by path reached into
	 */
	protected static function holdsTwins(
		array $value,
	): bool
	{
		foreach([self::KEY_CLASS, self::KEY_SERIALIZED] as $reserved)
		{
			if(array_key_exists($reserved, $value) === true
				&& array_key_exists(self::ESCAPE . $reserved, $value) === true)
			{
				return true;
			}
		}
		
		return false;
	}
	
	/**
	 * The object a stored map names, built from its other entries; null when
	 * it names none: a name that is no string or no class name, a class
	 * that implements no Storable, a class whose loading fails, fields its
	 * fromSession() throws for, a date or an enum case whose stored form does
	 * not hold. A valid class name may load its class, as a Storable stored
	 * by another request is built in one that has not loaded it yet; only a
	 * Storable is built
	 */
	protected function build(
		mixed $class,
		array $fields,
	): ?object
	{
		if(is_string($class) === false)
		{
			return null;
		}
		
		if($class === DateTimeImmutable::class
			|| $class === DateTime::class)
		{
			return $this->buildDate($class, $fields);
		}
		
		// a name that is no class name never reaches the autoloader
		if(preg_match(static::CLASS_PATTERN, $class) !== 1)
		{
			return null;
		}
		
		try
		{
			// the lookup may run an autoloader: what it throws, or the file it
			// includes, builds nothing
			if(is_subclass_of($class, Storable::class) === true)
			{
				// the "static" return type makes PHP check that the object is of the class
				return $class::fromSession($fields);
			}
		}
		catch(Throwable)
		{
			// never a half-built object
			return null;
		}
		
		// loaded by the check above, if it exists
		return enum_exists($class, false) === true
			? $this->buildCase($class, $fields)
			: null;
	}
	
	/**
	 * A stored date as the class it names: its instant in exactly the form
	 * a write gives, set to its time zone
	 */
	protected function buildDate(
		string $class,
		array $fields,
	): ?DateTimeInterface
	{
		$time = $fields['time'] ?? null;
		$timezone = $fields['timezone'] ?? null;
		if(count($fields) !== 2
			|| is_string($time) === false
			|| is_string($timezone) === false)
		{
			return null;
		}
		
		// a day or a month past its end, or anything after the offset, is
		// not the form a write gives
		$date = DateTimeImmutable::createFromFormat(static::DATE_FORMAT, $time);
		if($date === false
			|| $date->format(static::DATE_FORMAT) !== $time)
		{
			return null;
		}
		
		try
		{
			$date = $date->setTimezone(new DateTimeZone($timezone));
		}
		catch(Throwable)
		{
			// a time zone PHP does not know
			return null;
		}
		
		return $class === DateTime::class
			? DateTime::createFromImmutable($date)
			: $date;
	}
	
	/**
	 * A stored enum case by its name
	 */
	protected function buildCase(
		string $class,
		array $fields,
	): ?UnitEnum
	{
		$name = $fields['case'] ?? null;
		if(count($fields) !== 1
			|| is_string($name) === false)
		{
			return null;
		}
		
		foreach($class::cases() as $case)
		{
			if($case->name === $name)
			{
				return $case;
			}
		}
		
		return null;
	}
	
	/**
	 * The string a leaf's payload holds; null for a payload that is no
	 * serialized string. Only a payload that starts as a serialized string
	 * reaches unserialize(), which reads that one string and stops (anything
	 * after it makes the payload no value): unserialize() builds an enum case
	 * even with no class allowed, loading its class, so no other payload
	 * reaches it
	 */
	protected function leafString(
		string $payload,
	): ?string
	{
		$serialized = base64_decode($payload, true);
		if($serialized === false
			|| str_starts_with($serialized, 's:') === false)
		{
			return null;
		}
		
		// a payload that does not decode raises a warning: here it is only no value
		$string = @unserialize($serialized, [
			'allowed_classes' => false,
		]);
		
		// one string and nothing after it, exactly as serialize() writes it
		// (false, the answer for a payload that does not decode, never is)
		return serialize($string) === $serialized
			? $string
			: null;
	}
}
