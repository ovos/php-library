<?php
declare(strict_types=1);

namespace Ovos\Session\Handler;

use Ovos\ArrayObject;
use Ovos\Cache\MemoLock\Redis as MemoLock;
use Ovos\Cache\Prefixer;
use Ovos\Connection\RedisCommon as Connection;
use Ovos\Exception;
use Ovos\Session\Index;
use Ovos\Session\Node;
use Ovos\Session\Redis\Store as RedisStore;
use Ovos\Session\Store;
use ArrayObject as BaseArrayObject;
use Closure;
use SensitiveParameter;
use Throwable;
use Redis as RedisClient;
use RedisCluster as RedisClusterClient;
use RedisClusterException;
use RedisException;

use function array_filter;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function random_int;
use function time;

/**
 * RedisJson
 *
 * Lazy session storage: one RedisJSON document per session, read and
 * written at nested paths, so nothing is loaded up front and parallel
 * requests sharing a session never block each other on a session-wide
 * lock. Writes are write-through - there is no request-end write-back,
 * mutating a fetched value does not persist it, set it back instead.
 *
 * Individual values are lockable: getLocked() takes a per-value MemoLock
 * lock, set() releases it and notifies the waiters; a plain get() on a
 * value locked by another request waits for that release. Writes honor
 * foreign locks server-side: the Lua functions check the lock keys
 * atomically with the write and refuse while one is held - the caller
 * waits while the value is locked, within the wait budget, and then goes
 * ahead (availability over strictness, the lock TTL bounds each wait). A
 * write under a lock of this request that ran out throws, nothing written.
 *
 * destroy() and rename() leave a retired mark on the old id for
 * RETIRED_SECONDS: a write to that id from a request still running on
 * it is dropped, so the document does not come back, and that request
 * cannot rename the id either; a read on it reads nothing. destroy()
 * leaves no mark on an id that held nothing, neither a document nor a
 * mark, unless a rename's mark named it. Once this request has seen the
 * document of its id (its touch found it, a read found a value, or its own
 * write landed), a document that is gone means the id was ended, also
 * after the mark expired: its writes are dropped and its reads read
 * nothing the same way. Only an id this request issued itself (a new
 * session's first write, a rename's new id, a fresh id) creates a
 * document. isRetired() tells such a request what it met; only open()
 * with a fresh id (destroy() in the service) ends that.
 * A rename's mark holds the new id: a destroy() from a request still on
 * the old id ends the new id too, so a logout cannot lose to an id
 * regeneration that came first.
 * An id that was ended before the request came is not the request's to
 * use: arrive() tells it apart from one ended while the request runs, and
 * replaceEnded() puts a fresh id in its place, as the service does while it
 * can still send the cookie; the cookie goes out with the first write.
 *
 * The Redis work - keys, the Lua functions, the value locks and the value
 * encoding - is done by Session\Redis\Store for an explicit id; this class
 * binds it to the request's session id and keeps what belongs to the
 * request: the retired state, the once-per-request touch, the journey, the
 * activity sorted set and the index.
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class RedisJson
{
	// Reserved document keys
	public const string KEY_META = '__meta';
	public const string KEY_JOURNEY = Store::KEY_JOURNEY;
	
	/**
	 * The key of a serialized leaf (see the store)
	 */
	public const string KEY_SERIALIZED = RedisStore::KEY_SERIALIZED;
	
	// Journey entries
	public const string JOURNEY_REQUEST = Store::JOURNEY_REQUEST;
	public const string JOURNEY_ACTION = Store::JOURNEY_ACTION;
	
	/**
	 * The reply marker of a refused write (see the store)
	 */
	public const string LOCKED = RedisStore::LOCKED;
	
	// Key types (prefixed like the MemoLock lock/channel keys)
	public const string TYPE_ACTIVITY = 'activity';
	
	public const string TYPE_RETIRED = RedisStore::TYPE_RETIRED;
	
	/**
	 * How long a destroyed or renamed id refuses writes
	 * Unit: seconds
	 */
	public const int RETIRED_SECONDS = RedisStore::RETIRED_SECONDS;
	
	/**
	 * The mark's value when no new id replaced the ended one (see the store)
	 */
	public const string RETIRED_NO_SUCCESSOR = RedisStore::RETIRED_NO_SUCCESSOR;
	
	/**
	 * How many new ids destroy() ends after its own, following the marks
	 * of the renames between them; bounds the work when the marks form a
	 * long chain or a loop
	 */
	public const int SUCCESSOR_STEPS = 5;
	
	/**
	 * The session id format (see the store)
	 */
	public const string SESSION_ID_PATTERN = RedisStore::SESSION_ID_PATTERN;
	
	/**
	 * JSON.TYPE results that peek() materializes as plain values
	 */
	public const array SCALAR_TYPES = [
		'string',
		'integer',
		'number',
		'boolean',
		'null',
	];
	
	// Defaults
	public const int LIFETIME_DEFAULT = RedisStore::LIFETIME_DEFAULT;
	
	public const int JOURNEY_LIMIT_DEFAULT = 200;
	
	public const int ACTIVE_WITHIN_DEFAULT = 300;
	
	/**
	 * The function libraries the store calls
	 */
	public const array LIBRARIES = RedisStore::LIBRARIES;
	
	protected RedisStore $store;
	
	protected Connection $connection;
	
	protected Prefixer $prefixer;
	
	protected ?ArrayObject $indexConfig = null;
	
	protected ?Index $index = null;
	
	protected ?string $sessionId = null;
	
	/**
	 * Maximum kept journey entries (0 = unlimited)
	 */
	protected int $journeyLimit = self::JOURNEY_LIMIT_DEFAULT;
	
	/**
	 * The expiration slide and the activity stamp happen once per request
	 */
	protected bool $touched = false;
	
	/**
	 * The bound id has no member in the activity sorted set from this
	 * request: its touch found no document. The first write that lands
	 * stamps it
	 */
	protected bool $unstamped = false;
	
	/**
	 * The bound id refused a write, a rename or a read of this request
	 * because another request had ended it: its retired mark exists, or the
	 * document this request has seen is gone
	 */
	protected bool $retired = false;
	
	/**
	 * This request has seen the bound id's document: its touch found it, a
	 * read found a value in it, or a write of this request landed. From then
	 * on, a document that is gone means the id was ended (see the store)
	 */
	protected bool $seen = false;
	
	/**
	 * This request's touch found the bound id ended before the request had
	 * seen its document: another request ended it before this one came (see
	 * arrive())
	 */
	protected bool $endedBefore = false;
	
	/**
	 * The ended id this request came with, when a fresh id took its place
	 * (see replaceEnded()): destroy() ends what replaced it, as for a request
	 * still on it
	 */
	protected ?string $replacedId = null;
	
	/**
	 * Sends the cookie of the fresh id replaceEnded() bound, with the first
	 * write of this request: true when it went out (see adopt())
	 */
	protected ?Closure $sendCookie = null;
	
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
		
		// the store reads "lifetime" and "lock"
		$this->store = new RedisStore(
			$connection,
			$queueConnection,
			$prefix,
			$config,
			$context,
		);
		
		if(($journey = $config?->offsetGet('journey')) !== null
			&& $journey->offsetGet('limit') !== null)
		{
			$this->journeyLimit = (int)$journey->offsetGet('limit');
		}
		
		$this->indexConfig = $config?->offsetGet('index');
	}
	
	/**
	 * Binds the handler to a session id - no I/O happens here; that the
	 * previous id was ended by another request does not carry over, nor does
	 * what this request saw of it: the touch runs again for the new id,
	 * riding on its first session operation
	 */
	public function open(
		#[SensitiveParameter]
		string $sessionId,
	): static
	{
		$this->sessionId = $sessionId;
		$this->retired = false;
		$this->seen = false;
		$this->touched = false;
		$this->unstamped = false;
		$this->endedBefore = false;
		$this->replacedId = null;
		$this->sendCookie = null;
		
		return $this;
	}
	
	/**
	 * Runs this request's touch now instead of with its first session
	 * operation, and answers whether the bound id was ended before this
	 * request came: the touch found its retired mark while this request had
	 * not seen its document. An id ended while the request runs is not: the
	 * touch saw its document first. False without a connection
	 */
	public function arrive(): bool
	{
		$this->ensureOpen();
		$this->touch();
		
		return $this->endedBefore;
	}
	
	/**
	 * Binds a fresh id in place of an id that arrive() found ended before
	 * this request came, without I/O: the fresh id holds nothing yet and is
	 * this request's own, so its first write creates the document. Nothing
	 * leads from the ended id to the one that replaced it; only destroy()
	 * still ends that one, as a logout from a request on the ended id does.
	 * $sendCookie sends the fresh id's cookie and is called with the first
	 * write (set(), increment(), append()), so a request that only reads
	 * leaves the browser's cookie alone: a read sent alongside a login does
	 * not put an empty id in place of the signed-in one
	 */
	public function replaceEnded(
		#[SensitiveParameter]
		string $sessionId,
		#[SensitiveParameter]
		?Closure $sendCookie = null,
	): static
	{
		$this->ensureOpen();
		$replacedId = (string)$this->sessionId;
		
		$this->open($sessionId);
		$this->replacedId = $replacedId;
		$this->sendCookie = $sendCookie;
		
		// a fresh id has no document to slide or stamp: its first write stamps it
		$this->touched = true;
		$this->unstamped = true;
		
		return $this;
	}
	
	public function isOpen(): bool
	{
		return $this->sessionId !== null;
	}
	
	/**
	 * Whether another request has ended the bound id while this one ran
	 * on it, as far as this request has seen: true after its first write
	 * that was dropped, rename that was refused or read that read nothing
	 * because the id was ended (its retired mark exists, or the document
	 * this request had seen is gone); asking does no I/O
	 */
	public function isRetired(): bool
	{
		return $this->retired;
	}
	
	public function getSessionId(): ?string
	{
		return $this->sessionId;
	}
	
	public function getLifetime(): int
	{
		return $this->store->getLifetime();
	}
	
	public function getMemoLock(): MemoLock
	{
		return $this->store->getMemoLock();
	}
	
	public function getClient(): RedisClient|RedisClusterClient|null
	{
		return $this->store->getClient();
	}
	
	/**
	 * A lazy accessor object for a nested path - traversal is free,
	 * I/O happens only on its terminal calls
	 */
	public function node(
		array $path = [],
	): Node
	{
		return new Node($this, $path);
	}
	
	/**
	 * The RediSearch index over the session documents, when configured
	 * ("index.enabled" with an "index.fields" schema) - null otherwise
	 */
	public function index(): ?Index
	{
		if($this->indexConfig === null
			|| $this->indexConfig->offsetGet('enabled') !== true)
		{
			return null;
		}
		
		return $this->index ??= new Index(
			$this->connection,
			(string)$this->prefixer->getPrefix(),
			$this->indexConfig,
		);
	}
	
	/**
	 * The session document exists only after the first write; a handler
	 * bound to no id has none and asks nothing
	 */
	public function exists(): bool
	{
		if($this->sessionId === null)
		{
			return false;
		}
		
		$exists = $this->store->exists($this->sessionId);
		$this->seen = $this->seen || $exists;
		
		return $exists;
	}
	
	/**
	 * Reads the value at a nested path - only this value travels over
	 * the wire; when the value is locked by ANOTHER request, waits for
	 * the lock holder to write (or the lock to expire) before reading
	 */
	public function get(
		array $path,
	): mixed
	{
		$this->ensureOpen();
		$this->checkPaths([$path]);
		$this->touch();
		
		$value = $this->store->get((string)$this->sessionId, $path, $this->seen, $ended);
		
		return $this->observe($value, $ended);
	}
	
	/**
	 * Reads a value "the magic accessor way": a SCALAR materializes as
	 * itself (a type peek plus a read), while a container or a missing
	 * value stays a lazy Node - legacy code reading flags and ids through
	 * the magic accessors keeps working, and traversal never transfers a
	 * container payload
	 */
	public function peek(
		array $path,
	): mixed
	{
		$this->ensureOpen();
		$this->checkPaths([$path]);
		$this->touch();
		
		// the hierarchical lock checks ride with the type peek
		$type = $this->store->type((string)$this->sessionId, $path, $this->seen, $ended);
		$this->observe($type, $ended);
		
		// containers and missing values stay lazy
		if($type === null
			|| in_array($type, self::SCALAR_TYPES, true) === false)
		{
			return $this->node($path);
		}
		
		$value = $this->store->read((string)$this->sessionId, $path, $this->seen, $ended);
		
		return $this->observe($value, $ended);
	}
	
	/**
	 * Reads several paths in ONE round trip (a multi-path JSON.GET) with
	 * the lock scopes of all paths checked alongside; the values are
	 * returned keyed by the dot-joined path
	 */
	public function getMany(
		array $paths,
	): array
	{
		$this->ensureOpen();
		
		if($paths === [])
		{
			return [];
		}
		
		$this->checkPaths($paths);
		$this->touch();
		
		$values = $this->store->getMany((string)$this->sessionId, $paths, $this->seen, $ended);
		
		// one value found is enough to have seen the document
		$found = array_filter($values, static fn(mixed $value): bool => $value !== null) !== [];
		
		return $this->observe($values, $ended, $found);
	}
	
	/**
	 * Reads the value at a nested path and LOCKS it, announcing the
	 * intention to modify it within this request: parallel readers of
	 * this value wait until set() (or releaseLock()/close()) is called
	 */
	public function getLocked(
		array $path,
	): mixed
	{
		$this->ensureOpen();
		$this->checkPaths([$path]);
		$this->touch();
		
		$value = $this->store->lock((string)$this->sessionId, $path, $this->seen, $ended);
		
		return $this->observe($value, $ended);
	}
	
	/**
	 * Locks the value, applies the updater to it and writes the result
	 * back (which releases the lock and wakes the waiters) - the safe
	 * form of read-modify-write: neither the lock nor the release can
	 * be forgotten, and an updater exception or a write that throws
	 * releases the lock too
	 */
	public function update(
		array $path,
		#[SensitiveParameter]
		Closure $updater,
	): mixed
	{
		$value = $this->getLocked($path);
		
		try
		{
			$value = $updater($value);
			
			$this->set($path, $value);
		}
		catch(Throwable $throwable)
		{
			$this->releaseLock($path);
			
			throw $throwable;
		}
		
		return $value;
	}
	
	/**
	 * Writes the value at a nested path (creating missing parents) and
	 * releases the lock taken by getLocked(), waking any waiting readers;
	 * while the value is locked by ANOTHER request, the write waits for the
	 * lock to go, within the wait budget (checked atomically with the write
	 * on the Lua side)
	 *
	 * @throws Exception for a value the session cannot store, before
	 *         anything is sent (see the store's normalize()), and for a lock
	 *         of this request on the path or above it that ran out: another
	 *         request may have changed the value since, nothing is written
	 */
	public function set(
		array $path,
		mixed $value,
	): void
	{
		$this->ensureOpen();
		
		// a scalar root would leave a document no path can write into;
		// refused before the touch, so a refused call sends nothing
		if($path === []
			&& is_array($value) === false
			&& $value instanceof BaseArrayObject === false)
		{
			throw new Exception(
				'The session document root must be an array.');
		}
		
		$this->adopt();
		
		// the touch runs once the value is encoded: a value the session cannot
		// store is refused before anything is sent
		if($this->store->set((string)$this->sessionId, $path, $value, $this->touch(...), $this->seen) === false)
		{
			$this->retired = true;
		}
		else
		{
			$this->seen = true;
			$this->stamp();
		}
		
		$this->releaseLock($path);
	}
	
	public function has(
		array $path,
	): bool
	{
		$this->ensureOpen();
		$this->checkPaths([$path]);
		$this->touch();
		
		$has = $this->store->has((string)$this->sessionId, $path, $this->seen, $ended);
		
		return $this->observe($has, $ended, $has);
	}
	
	/**
	 * Deletes the value at a nested path, never creating the document; a
	 * lock held by another request is honored the way set() honors it,
	 * and a lock this request holds on the path is released
	 */
	public function remove(
		array $path,
	): void
	{
		$this->ensureOpen();
		$this->checkPaths([$path]);
		$this->touch();
		
		if($this->store->remove((string)$this->sessionId, $path, $this->seen) === false)
		{
			$this->retired = true;
		}
		elseif($path === [])
		{
			// the document is gone by this request's own hand: the id is not
			// ended, its next write starts the document again
			$this->seen = false;
		}
		
		$this->releaseLock($path);
	}
	
	/**
	 * Atomically increments a numeric value (creating it when missing) -
	 * parallel-safe counters that need no explicit locking; a lock held
	 * by another request is honored the same way set() honors it, and a
	 * lock this request holds on the path is released
	 */
	public function increment(
		array $path,
		int|float $by = 1,
	): int|float|null
	{
		$this->ensureOpen();
		
		// refused before the touch, so a refused call sends nothing
		if(count($path) === 0)
		{
			throw new Exception(
				'The session document root cannot be incremented.');
		}
		
		$this->checkPaths([$path]);
		$this->adopt();
		$this->touch();
		
		$result = $this->store->increment((string)$this->sessionId, $path, $by, $this->seen);
		if($result === false)
		{
			$this->retired = true;
		}
		else
		{
			$this->seen = true;
			$this->stamp();
		}
		
		$this->releaseLock($path);
		
		return $result === false
			? null
			: $result;
	}
	
	/**
	 * Atomically appends a value to an array at a nested path, creating
	 * the array (and missing parents) when necessary - lock-free list
	 * writes in one round trip; with a limit the array keeps only its
	 * last "limit" entries; returns the resulting array length
	 */
	public function append(
		array $path,
		mixed $value,
		int $limit = 0,
	): ?int
	{
		$this->ensureOpen();
		
		// refused before the touch, so a refused call sends nothing
		if(count($path) === 0)
		{
			throw new Exception(
				'The session document root cannot be appended to.');
		}
		
		$this->adopt();
		
		// the touch runs once the entry is encoded, as in set()
		$length = $this->store->append((string)$this->sessionId, $path, $value, $limit, $this->touch(...), $this->seen);
		if($length === false)
		{
			$this->retired = true;
		}
		else
		{
			$this->seen = true;
			$this->stamp();
		}
		
		$this->releaseLock($path);
		
		return $length === false
			? null
			: $length;
	}
	
	/**
	 * The whole document, including the reserved "__meta"/"__journey" keys
	 */
	public function all(): array
	{
		return $this->get([]) ?? [];
	}
	
	/**
	 * Releases the lock taken by getLocked() without writing; a handler
	 * bound to no id holds none
	 */
	public function releaseLock(
		array $path,
	): bool
	{
		return $this->store->release((string)$this->sessionId, $path);
	}
	
	/**
	 * Releases every lock still held by this request, waking all waiters -
	 * called at the end of the request; an unreleased lock would only
	 * expire on its TTL and keep waiters blocked until then
	 */
	public function releaseLocks(): void
	{
		$this->store->releaseAll();
	}
	
	/**
	 * Records a manual user action (for example "ticket bought") into the
	 * journey timeline
	 */
	public function addAction(
		string $action,
		array $data = [],
	): void
	{
		$this->appendJourney([
			't' => time(),
			'type' => self::JOURNEY_ACTION,
			'action' => $action,
		] + ($data !== [] ? ['data' => $data] : []));
	}
	
	/**
	 * Records a request into the journey timeline (the navigation path)
	 */
	public function addRequest(
		string $method,
		string $url,
		array $data = [],
	): void
	{
		$this->appendJourney([
			't' => time(),
			'type' => self::JOURNEY_REQUEST,
			'method' => $method,
			'url' => $url,
		] + ($data !== [] ? ['data' => $data] : []));
	}
	
	/**
	 * The recorded requests and actions, oldest first - a timeline of the
	 * navigation path the user has taken
	 */
	public function getJourney(): array
	{
		$journey = $this->get([self::KEY_JOURNEY]);
		
		// a list whatever the key holds: something else written there is no timeline
		return is_array($journey) === true
			? array_values($journey)
			: [];
	}
	
	/**
	 * How many sessions were active within the given time window - every
	 * touched request on a session with a document stamps it into the
	 * activity sorted set
	 */
	public function countActive(
		int $withinSeconds = self::ACTIVE_WITHIN_DEFAULT,
	): int
	{
		$now = time();
		$activityKey = $this->activityKey();
		
		// expired sessions cannot be active - trim them while counting
		$results = $this->store->send(fn(RedisClient|RedisClusterClient $client): mixed => $client->pipeline()
			->zRemRangeByScore($activityKey, '0', (string)($now - $this->store->getLifetime()))
			->zCount($activityKey, (string)($now - $withinSeconds), '+inf')
			->exec());
		
		return (int)($results[1] ?? 0);
	}
	
	/**
	 * Deterministic collection of the one thing that does not self-expire:
	 * stale members of the activity sorted set (documents and locks carry
	 * TTLs and are collected by redis itself) - safe to run from a cron,
	 * needs no bound session; returns the number of removed entries
	 */
	public function gc(): int
	{
		return (int)$this->store->send(fn(RedisClient|RedisClusterClient $client): mixed => $client->zRemRangeByScore(
			$this->activityKey(), '0', (string)(time() - $this->store->getLifetime())));
	}
	
	/**
	 * Deletes the session document and retires its id: writes from a
	 * request still running on it are dropped for RETIRED_SECONDS. An id
	 * that held nothing, neither a document nor a mark, is not marked. When
	 * another request had already moved the session to a new id, that id
	 * is ended the same way, marked even while it holds nothing, and the id
	 * after it, up to SUCCESSOR_STEPS; so are the ids that replaced the
	 * ended id this request came with, when a fresh id took its place (see
	 * replaceEnded()). Without $followSuccessors only the own id ends
	 *
	 * @throws Exception when the own id could not be ended, also when Redis
	 *         cannot be reached
	 */
	public function destroy(
		bool $followSuccessors = true,
	): void
	{
		$this->ensureOpen();
		$this->releaseLocks();
		
		// the own id first: once it is marked, no rename of it can succeed,
		// so the new id its mark names now is the only one there will be
		$successors = [$this->retire((string)$this->sessionId)];
		if($followSuccessors === false)
		{
			return;
		}
		
		// the ended id this request came with names where its session went
		if($this->replacedId !== null)
		{
			$successors[] = $this->retire($this->replacedId);
		}
		
		// each step marks the next id and reads where it went in one call: a
		// rename of that id either came first and is followed, or is refused
		foreach($successors as $successor)
		{
			for($step = 0; $step < self::SUCCESSOR_STEPS && $successor !== null; $step++)
			{
				$successor = $this->retire($successor);
			}
		}
	}
	
	/**
	 * Moves the document to a new session id (id regeneration); held
	 * locks are released first - they belong to the old id; unless the
	 * old document is kept, the old id is retired as by destroy(), its
	 * mark holding the new id. The activity sorted set changes in the same
	 * step: the old id leaves it (unless kept), the new id of a moved
	 * document enters it
	 * Returns false when there was no document to move (a session that
	 * was never written) - the id switch is still performed - and when
	 * another request has already ended the old id: then nothing moves,
	 * the handler keeps the old id and isRetired() turns true
	 *
	 * @throws Exception when the call failed, also when Redis cannot be
	 *         reached: the handler keeps the old id. A move whose reply was
	 *         lost is asked again (see the store's rename()); only when no
	 *         try got a reply does it throw, and then the move may still have
	 *         run and the old id be ended
	 */
	public function rename(
		#[SensitiveParameter]
		string $newSessionId,
		bool $deleteOld = true,
	): bool
	{
		$this->ensureOpen();
		$this->releaseLocks();
		
		$oldSessionId = (string)$this->sessionId;
		
		// one atomic step either way, document or not: the move marks the
		// old id with the new one, the copy keeps the old id unmarked; a mark
		// that is already there, or a document this request saw that is gone,
		// refuses both with -1. Nothing follows the step: once it ran, the id
		// change is done
		$moved = $deleteOld === true
			? $this->store->rename($oldSessionId, $newSessionId, $this->activityKey(), $this->seen)
			: $this->store->copy($oldSessionId, $newSessionId, $this->activityKey(), $this->seen);
		if($moved === -1)
		{
			$this->retired = true;
			
			return false;
		}
		
		// the new id has refused nothing yet; without a document it is
		// stamped by its first write, which also creates it
		$this->sessionId = $newSessionId;
		$this->retired = false;
		$this->seen = $moved === 1;
		$this->unstamped = $moved === 0;
		// the caller sends the new id's cookie
		$this->sendCookie = null;
		
		return $moved === 1;
	}
	
	/**
	 * Ends the request's session work: releases all held locks
	 * There is deliberately no write-back - writes already happened
	 */
	public function close(): void
	{
		$this->releaseLocks();
	}
	
	/**
	 * Ends one id in one atomic call, its member of the activity sorted set
	 * included (see the store's end()): the new id a rename wrote into its
	 * mark, null when the id was not moved
	 *
	 * @throws Exception when the call failed: the id may not be ended
	 */
	protected function retire(
		#[SensitiveParameter]
		string $sessionId,
	): ?string
	{
		// an id other than the bound one was named by a mark: it is marked even
		// while it holds nothing, the request that moved there may still write
		return $this->store->end($sessionId, $this->activityKey(),
			named: $sessionId !== $this->sessionId);
	}
	
	/**
	 * Slides the session expiration and stamps the activity sorted set,
	 * once per request, riding on the first session operation or on
	 * arrive(); a retired mark it meets before this request saw the document
	 * was set before the request came
	 */
	protected function touch(): void
	{
		if($this->touched === true)
		{
			return;
		}
		
		if($this->getClient() === null)
		{
			return;
		}
		
		$this->touched = true;
		
		// the activity stamp rides in the call of the expiration slide, and so
		// does the opportunistic cleanup of long-gone sessions; an id with no
		// document is not stamped
		$exists = $this->store->touch((string)$this->sessionId,
			activityKey: $this->activityKey(),
			trimBefore: random_int(1, 100) === 100
				? time() - $this->store->getLifetime()
				: null,
			ended: $ended,
		);
		$this->endedBefore = $ended === true && $this->seen === false;
		$this->unstamped = $exists === false;
		$this->seen = $this->seen || $exists;
	}
	
	/**
	 * Takes in what a read learned: an ended id retires the bound id, and a
	 * value found ($found, by default a result other than null) shows the
	 * document. Returns the result
	 */
	protected function observe(
		mixed $result,
		?bool $ended,
		?bool $found = null,
	): mixed
	{
		if($ended === true)
		{
			$this->retired = true;
		}
		elseif(($found ?? $result !== null) === true)
		{
			$this->seen = true;
		}
		
		return $result;
	}
	
	/**
	 * Stamps the bound id into the activity sorted set after a write that
	 * landed, when this request's touch found no document; the stamp keeps
	 * an ended id out as the touch does
	 */
	protected function stamp(): void
	{
		if($this->unstamped === false)
		{
			return;
		}
		
		$this->unstamped = false;
		try
		{
			$this->store->touch((string)$this->sessionId,
				activityKey: $this->activityKey(),
			);
		}
		catch(RedisException|RedisClusterException)
		{
			// the write is done: a failed stamp must not report it as failed
		}
	}
	
	/**
	 * Appends a raw entry to the journey timeline, trimmed to the
	 * configured limit (addAction()/addRequest() build the usual shapes)
	 */
	public function appendJourney(
		array $entry,
	): void
	{
		$this->append([self::KEY_JOURNEY], $entry, $this->journeyLimit);
	}
	
	/**
	 * Before the first write on the fresh id replaceEnded() bound: its cookie
	 * goes out now. When it cannot, the headers being sent, the browser would
	 * never learn the fresh id, so the request goes back to the ended id it
	 * came with, where its writes are dropped
	 */
	protected function adopt(): void
	{
		if($this->sendCookie === null)
		{
			return;
		}
		
		$sendCookie = $this->sendCookie;
		$this->sendCookie = null;
		if($sendCookie() === true)
		{
			return;
		}
		
		$this->open((string)$this->replacedId);
	}
	
	protected function ensureOpen(): void
	{
		if($this->sessionId === null)
		{
			throw new Exception(
				'Session handler is not bound to a session id, call open() first.');
		}
	}
	
	/**
	 * Checks the paths as the store reads them, before the request's touch:
	 * a path the store refuses sends nothing
	 *
	 * @param list<array> $paths
	 * @throws Exception for a path the store refuses (see the store's
	 *         segments())
	 */
	protected function checkPaths(
		array $paths,
	): void
	{
		foreach($paths as $path)
		{
			RedisStore::segments($path);
		}
	}
	
	protected function activityKey(): string
	{
		return $this->prefixer
			->prefix(self::TYPE_ACTIVITY);
	}
	
	/**
	 * The RedisJSON path of a path's segments (see the store)
	 */
	public static function jsonPath(
		array $path,
	): string
	{
		return RedisStore::jsonPath($path);
	}
}
