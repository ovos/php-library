<?php
declare(strict_types=1);

namespace Ovos\Cache\Redis;

use Closure;
use Ovos\Cache\Prefixer;
use Ovos\Connection\RedisCommon as Connection;
use Redis as RedisClient;
use RedisCluster as RedisClusterClient;
use RedisClusterException;
use RedisException;

use function apcu_add;
use function apcu_delete;
use function apcu_enabled;
use function apcu_fetch;
use function apcu_store;
use function array_slice;
use function basename;
use function ceil;
use function count;
use function file_get_contents;
use function filemtime;
use function function_exists;
use function hash;
use function hrtime;
use function is_array;
use function is_int;
use function is_numeric;
use function microtime;
use function min;
use function str_contains;
use function str_replace;

use const PHP_EOL;
use const DIRECTORY_SEPARATOR;

/**
 * Functions
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Functions
{
	public const string SEPARATOR_FUNCTION = '_';
	
	/**
	 * How long a library confirmed on a server counts as loaded there for
	 * every process of this host (APCu) before it is listed again
	 */
	public const int CONFIRMED_TTL_S = 60;
	
	/**
	 * How long after a typed read that failed (see sendByKey()) a failed call sends none: with a master down
	 * phpredis keeps trying such a read for about two seconds (measured, connect and read timeout 1 s), and
	 * every call of that master would pay it
	 * Unit: milliseconds
	 */
	public const int TYPED_READ_PAUSE_MS = 5000;
	
	/**
	 * The APCu prefix of a connection's typed read after a failed call, under way or failed lately: every
	 * process of this host sees it (see claimTypedRead())
	 */
	public const string KEY_TYPED_READ_FAILED = 'ovos:cache:functions:typed-read-failed:';
	
	/**
	 * The confirmations' APCu prefix (see isConfirmed())
	 */
	public const string KEY_CONFIRMED = 'ovos:cache:functions:';
	
	public array $libraries;
	
	protected array $librariesLoaded = [];
	
	// cluster libraries are tracked per master node, not just per library: the
	// topology can gain or replace masters within a process lifetime and each
	// new master needs its own FUNCTION LOAD ([library][host:port] => true)
	protected array $clusterLibrariesLoaded = [];
	
	protected Connection $connection;
	
	protected ?string $functionsPrefix = null;
	
	/**
	 * Whether the last call() was sent a second time (see wasSentAgain())
	 */
	protected bool $sentAgain = false;
	
	/**
	 * Whether the next call() is safe to run twice (see callRepeatable())
	 */
	protected bool $repeatNext = false;
	
	/**
	 * Whether the connection's slow log writes a call's keys and arguments
	 * beside its function and time (see setSlowLogArguments())
	 */
	protected bool $slowLogArguments = true;
	
	/**
	 * When a typed read after a failed call last failed (hrtime, ns), by connection (see claimTypedRead())
	 *
	 * @var array<string, int>
	 */
	protected static array $typedReadFailedAt = [];
	
	public function __construct(
		array $libraries,
		Connection $connection,
		?string $prefix = null,
	)
	{
		$this->libraries = $libraries;
		$this->connection = $connection;
		
		$this->functionsPrefix = static::createFunctionsPrefix($prefix);
	}
	
	/**
	 * Whether a slow call's keys and arguments go to the slow log; false for
	 * a library whose keys or values must not be written to a file (a session
	 * id, what a session holds): the log keeps the function and its time
	 */
	public function setSlowLogArguments(
		bool $log,
	): static
	{
		$this->slowLogArguments = $log;
		
		return $this;
	}
	
	public function functionsPrefix(
		string $key,
		?string $prefix = null,
		string $separator = self::SEPARATOR_FUNCTION,
	): string
	{
		$prefix = $prefix ?? $this->functionsPrefix;
		
		return $prefix !== null
			? $prefix . $separator . $key
			: $key;
	}
	
	public static function createFunctionsPrefix(
		?string $prefix = null,
	): ?string
	{
		if($prefix === null)
		{
			return null;
		}
		
		return str_replace
		(
			[Prefixer::SEPARATOR_PREFIX, '-'],
			[self::SEPARATOR_FUNCTION, static::SEPARATOR_FUNCTION],
			$prefix,
		);
	}
	
	public function getClient(): RedisClient|RedisClusterClient|null
	{
		return $this->connection->getClient();
	}
	
	/**
	 * Ensures that all the libraries of scripts are loaded into redis
	 */
	public function loadLibraries(
		bool $replace = false,
	): bool
	{
		foreach($this->libraries as $libraryName => $libraryFile)
		{
			if($this->loadLibrary($libraryName, $libraryFile, $replace) === false)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * Ensures that a library of scripts is loaded into redis
	 * Library name and functions cannot use ":" character in their names (this includes also the prefix):
	 * "ERR Library names can only contain letters, numbers, or underscores(_) and must be at least one character"
	 */
	public function loadLibrary(
		string $libraryName,
		string $libraryFile,
		bool $replace = false,
	): bool
	{
		$libraryName = $this->functionsPrefix($libraryName);
		
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		// a cluster requires the library on every master node, and the topology
		// can change within a process lifetime (failover, resharding, scale-out);
		// a single per-library flag would skip the new masters, so the cluster
		// path tracks each master and tops up whoever is missing the library
		if($client instanceof RedisClusterClient)
		{
			return $this->loadLibraryCluster($client, $libraryName, $libraryFile, $replace);
		}
		
		// standalone is a single node - the per-library flag is enough
		if(isset($this->librariesLoaded[$libraryName])
			&& $this->librariesLoaded[$libraryName] === true
			&& $replace === false)
		{
			return true;
		}
		
		// another process of this host confirmed it on this server lately: no
		// LIST, no build - every request paid them before (see isConfirmed())
		$server = $client->getHost() . ':' . $client->getPort();
		if($replace === false
			&& $this->isConfirmed($libraryName, $libraryFile, $server))
		{
			$this->librariesLoaded[$libraryName] = true;
			
			return true;
		}
		
		// if we force a replacement, no need to detect if a library is loaded
		if($replace === false)
		{
			$list = $this->sendOrClose($client,
				static fn(): mixed => $client->function('list', 'libraryname', $libraryName));
			
			if($list !== false
				&& isset($list[0])
				&& $list[0]['library_name'] === $libraryName
			)
			{
				// loaded, but from THIS source? a missing source-hash
				// marker means the file has changed since - fall through
				// to a forced replacement instead of trusting the name
				if($this->libraryHasFunction((array)$list[0],
					$this->sourceMarker($libraryName,
						$this->buildSource($libraryFile))) === true)
				{
					$this->librariesLoaded[$libraryName] = true;
					$this->confirm($libraryName, $libraryFile, $server);
					
					return true;
				}
				
				$replace = true;
			}
		}
		
		$client->clearLastError();
		
		$library = $this->buildLibrary($libraryName, $libraryFile);
		
		// always REPLACE: on a missing library it loads, and a process that
		// loaded the same library since this one looked is no error ("already
		// exists" would fail this call - and a lock release riding on it)
		$libraryLoaded = $this->sendOrClose($client,
			static fn(): mixed => $client->function('load', 'replace', $library));
		
		if($error = $client->getLastError())
		{
			throw new RedisException($error);
		}
		
		if($libraryLoaded === $libraryName)
		{
			$this->librariesLoaded[$libraryName] = true;
			$this->confirm($libraryName, $libraryFile, $server);
			
			return true;
		}
		
		return false;
	}
	
	/**
	 * Loads a library of scripts on every master node of a cluster,
	 * FUNCTION LOAD only affects the node it is sent to
	 */
	protected function loadLibraryCluster(
		RedisClusterClient $client,
		string $libraryName, // already prefixed
		string $libraryFile,
		bool $replace = false,
	): bool
	{
		$library = null;
		$marker = null;
		$loaded = true;
		
		foreach($client->_masters() as $master)
		{
			$masterKey = $master[0] . ':' . $master[1];
			
			// already loaded on this master in this process, or confirmed on it
			// lately by another process of this host: skip the network round
			// trip (a forced replacement always re-uploads)
			if($replace === false
				&& (isset($this->clusterLibrariesLoaded[$libraryName][$masterKey])
					|| $this->isConfirmed($libraryName, $libraryFile, $masterKey)))
			{
				$this->clusterLibrariesLoaded[$libraryName][$masterKey] = true;
				
				continue;
			}
			
			// a master we have not loaded yet (first seen, or new to the
			// topology): only upload when it is actually missing the library
			// or holds one built from an outdated source (no hash marker)
			if($replace === false
				&& $this->isLibraryOnNode($client, $master, $libraryName,
					$marker ??= $this->sourceMarker($libraryName,
						$this->buildSource($libraryFile))))
			{
				$this->clusterLibrariesLoaded[$libraryName][$masterKey] = true;
				$this->confirm($libraryName, $libraryFile, $masterKey);
				
				continue;
			}
			
			// build the library source only when a node needs it
			$library ??= $this->buildLibrary($libraryName, $libraryFile);
			
			$client->clearLastError();
			
			// always REPLACE: the detection above already established the
			// node is missing the library or holds a stale build (present
			// by name, no source-hash marker) - a plain LOAD would throw
			// "Library already exists" on the stale case
			$libraryLoaded = $this->sendOrClose($client,
				static fn(): mixed => $client->rawCommand($master, 'FUNCTION', 'LOAD', 'REPLACE', $library));
			
			if($error = $client->getLastError())
			{
				throw new RedisException($error);
			}
			
			if($libraryLoaded !== $libraryName)
			{
				// this master did not confirm the load; keep going so the rest
				// still get the library, but report the partial result - callers
				// (Functions::call) bail rather than FCALL a node still missing it
				$loaded = false;
				
				continue;
			}
			
			$this->clusterLibrariesLoaded[$libraryName][$masterKey] = true;
			$this->confirm($libraryName, $libraryFile, $masterKey);
		}
		
		return $loaded;
	}
	
	/**
	 * Detects if a library of scripts is loaded on a cluster node
	 *
	 * The shape of the FUNCTION LIST reply depends on who parsed it:
	 * rawCommand returns the RESP2 wire format, where a map arrives as a
	 * flat [field, value, field, value, ...] array; a command-aware parser
	 * returns an associative array instead - that is what the dedicated
	 * function() method produces on the standalone client, and what
	 * rawCommand itself would produce under RESP3 or the Relay client.
	 * Detection accepts both shapes on purpose: phpredis 6.3 only speaks
	 * RESP2 (flat), but a shape change after a client upgrade would not
	 * error here - it would silently fail the detection and re-upload the
	 * library on every request (or throw "Library already exists").
	 */
	protected function isLibraryOnNode(
		RedisClusterClient $client,
		array $master,
		string $libraryName, // already prefixed
		string $markerName, // the expected source-hash marker function
	): bool
	{
		$list = $this->sendOrClose($client,
			static fn(): mixed => $client->rawCommand($master, 'FUNCTION', 'LIST', 'LIBRARYNAME', $libraryName));
		
		if(is_array($list) === false)
		{
			return false;
		}
		
		foreach($list as $library)
		{
			if(is_array($library) === false)
			{
				continue;
			}
			
			// shape 1: an associative array (command-aware parsed reply) -
			// unreachable with phpredis 6.3 rawCommand, see the docblock
			if(isset($library['library_name']))
			{
				if($library['library_name'] === $libraryName)
				{
					// present by name, but only a current build carries
					// the marker - a stale one must be replaced
					return $this->libraryHasFunction($library, $markerName);
				}
				
				continue;
			}
			
			// shape 2: the raw RESP2 flat map - the value at $index + 1
			// follows its field name; is_int() keeps the index arithmetic
			// away from string keys, should an associative reply without
			// a "library_name" field ever fall through to this loop
			foreach($library as $index => $field)
			{
				if(is_int($index)
					&& $field === 'library_name'
					&& ($library[$index + 1] ?? null) === $libraryName)
				{
					return $this->libraryHasFunction($library, $markerName);
				}
			}
		}
		
		return false;
	}
	
	/**
	 * The library file's path - a bare name is one of this class's own
	 * libraries (Functions/*.lua), anything with a directory is the caller's
	 */
	protected function libraryPath(
		string $libraryFile,
	): string
	{
		// decided by the spelling: a file probe resolves a bare name against
		// the working directory, which open_basedir refuses in a shutdown callback
		return basename($libraryFile) === $libraryFile
			? __DIR__ . DIRECTORY_SEPARATOR . 'Functions' . DIRECTORY_SEPARATOR . $libraryFile
			: $libraryFile;
	}
	
	/**
	 * Whether a process of this host confirmed $libraryName, built from
	 * $libraryFile as it is now (its mtime), on $server within
	 * CONFIRMED_TTL_S: its LIST and its build are skipped then. A library that
	 * vanished since (a FUNCTION FLUSH, a failover, a restart without
	 * persistence) is reloaded by call()'s "Function not found" self-heal
	 */
	protected function isConfirmed(
		string $libraryName,
		string $libraryFile,
		string $server,
	): bool
	{
		$key = $this->confirmedKey($libraryName, $libraryFile, $server);
		
		return $key !== null
			&& apcu_fetch($key) === true;
	}
	
	/**
	 * Records that $libraryName is loaded on $server, from $libraryFile as it
	 * is now (see isConfirmed())
	 */
	protected function confirm(
		string $libraryName,
		string $libraryFile,
		string $server,
	): void
	{
		if(($key = $this->confirmedKey($libraryName, $libraryFile, $server)) !== null)
		{
			apcu_store($key, true, static::CONFIRMED_TTL_S);
		}
	}
	
	/**
	 * The confirmation's APCu key - null without APCu (every process checks,
	 * as before)
	 */
	protected function confirmedKey(
		string $libraryName,
		string $libraryFile,
		string $server,
	): ?string
	{
		if(function_exists('apcu_enabled') === false
			|| apcu_enabled() === false)
		{
			return null;
		}
		
		$path = $this->libraryPath($libraryFile);
		
		return static::KEY_CONFIRMED . hash('xxh64', $server . '|' . $libraryName . '|' . $path . '|' . (string)filemtime($path));
	}
	
	/**
	 * Builds the prefixed source of a library from a file
	 * A bare filename is resolved against this directory's "Functions";
	 * callers outside the cache (e.g. the json session handler) pass a
	 * full path to their own library file instead
	 */
	protected function buildSource(
		string $libraryFile,
	): string
	{
		$functions = file_get_contents($this->libraryPath($libraryFile));
		
		return str_replace('[prefix]',
			$this->functionsPrefix
				? $this->functionsPrefix . static::SEPARATOR_FUNCTION
				: '',
			$functions,
		);
	}
	
	/**
	 * Builds a library of scripts from a file, appending a source-hash
	 * marker function: its presence in FUNCTION LIST reveals whether the
	 * loaded library was built from this very source, so an edited file
	 * self-heals through FUNCTION LOAD REPLACE instead of silently
	 * leaving stale functions behind
	 */
	protected function buildLibrary(
		string $libraryName, // already prefixed
		string $libraryFile,
	): string
	{
		$functions = $this->buildSource($libraryFile);
		
		return "#!lua name=" . $libraryName . PHP_EOL . PHP_EOL
			. $functions . PHP_EOL
			. "redis.register_function('"
			. $this->sourceMarker($libraryName, $functions)
			. "', function() return 1 end)" . PHP_EOL;
	}
	
	/**
	 * The name of a library's source-hash marker function
	 */
	public function sourceMarker(
		string $libraryName, // already prefixed
		string $source,
	): string
	{
		return $libraryName . '_src_' . hash('crc32b', $source);
	}
	
	/**
	 * Detects if a listed library entry contains a function by name,
	 * accepting both the associative and the flat RESP2 reply shapes
	 * (see isLibraryOnNode for why both exist)
	 */
	protected function libraryHasFunction(
		array $library,
		string $functionName,
	): bool
	{
		$functions = $library['functions'] ?? null;
		if($functions === null)
		{
			foreach($library as $index => $field)
			{
				if(is_int($index) === true
					&& $field === 'functions')
				{
					$functions = $library[$index + 1] ?? null;
					
					break;
				}
			}
		}
		
		if(is_array($functions) === false)
		{
			return false;
		}
		
		foreach($functions as $function)
		{
			if(is_array($function) === false)
			{
				continue;
			}
			
			if(($function['name'] ?? null) === $functionName)
			{
				return true;
			}
			
			foreach($function as $index => $field)
			{
				if(is_int($index) === true
					&& $field === 'name'
					&& ($function[$index + 1] ?? null) === $functionName)
				{
					return true;
				}
			}
		}
		
		return false;
	}
	
	/**
	 * Detects the "ERR Function not found" reply, which means the target node is
	 * missing the function - the trigger for a reload-and-retry in call()
	 */
	protected function isFunctionMissing(
		?string $error,
	): bool
	{
		return $error !== null
			&& str_contains($error, 'Function not found');
	}
	
	/**
	 * Several calls in one round trip - FCALLs pipelined on a standalone
	 * client, each [function name with its prefix, keys, args] (a call of
	 * another Functions' library is loaded by it). The replies in their
	 * order, false for an error reply: no self-heal here, the caller sends a
	 * failed one again through call(). Null on a cluster (the keys may be of
	 * different slots) or without a connection: the caller calls one by one
	 *
	 * @param list<array{0: string, 1: list<string>, 2: list<mixed>}> $calls
	 * @return list<mixed>|null
	 */
	public function callAll(
		array $calls,
	): ?array
	{
		if(($client = $this->getClient()) instanceof RedisClient === false
			|| $this->loadLibraries() === false)
		{
			return null;
		}
		
		$client->clearLastError();
		$pipeline = $client->pipeline();
		foreach($calls as [$function, $keys, $args])
		{
			// strings, as call() sends them (a platform "long" truncates)
			foreach($args as $index => $arg)
			{
				$args[$index] = (string)$arg;
			}
			$pipeline->fcall($function, $keys, $args);
		}
		
		$replies = $this->connection
			->slowLog(fn(): mixed => $this->sendOrClose($client, static fn(): mixed => $pipeline->exec()),
				'fcall pipeline', [], []);
		
		return is_array($replies)
			? $replies
			: null;
	}
	
	public function call(
		string $function,
		array $keys = [],
		array $args = [],
		bool $readOnly = false,
		bool $long = false,
	): mixed
	{
		// set by callRepeatable() for this call alone
		$repeatable = $this->repeatNext;
		$this->repeatNext = false;
		$this->sentAgain = false;
		
		if(($client = $this->getClient()) === null)
		{
			return false;
		}
		
		// ensure the library of scripts is loaded; bail out if a node could not
		// be (re)loaded rather than issue an FCALL against one that is missing it
		if($this->loadLibraries() === false)
		{
			return false;
		}
		
		if($long)
		{
			// an extended timeout will be valid through all calls of the batch
			$this->connection
				->toggleReadTimeout(Connection::TIMEOUT_READ_LONG);
		}
		
		try
		{
			$functionName = $this->functionsPrefix($function);
			
			// phpredis marshals integer arguments through a platform "long"
			// (32 bits on Windows) on both the cluster rawCommand and the
			// standalone fcall paths - a value like a 30-day millisecond
			// retention silently truncates to a negative number; the protocol
			// is strings anyway, so send strings on either path
			foreach($args as $index => $arg)
			{
				$args[$index] = (string)$arg;
			}
			
			// phpredis RedisCluster has no fcall()/fcall_ro() methods,
			// route the call by the first key instead (a single-key call
			// is executed by the node owning the key's hash slot)
			if($client instanceof RedisClusterClient)
			{
				$call = function(string $function, array $keys, array $args)
					use ($client, $readOnly, $repeatable): mixed
				{
					$command = [
						$readOnly ? 'FCALL_RO' : 'FCALL',
						$function,
						(string)count($keys),
						...$keys,
						...$args,
					];
					
					// a call without keys goes to a master as it is: there is no slot to follow
					return isset($keys[0])
						? $this->sendByKey($client, (string)$keys[0], $command, $repeatable)
						: $this->sendOrClose($client,
							static fn(): mixed => $client->rawCommand($client->_masters()[0], ...$command));
				};
			}
			else
			{
				$call = fn(string $function, array $keys, array $args): mixed => $this->sendOrClose($client,
					static fn(): mixed => $readOnly
						? $client->fcall_ro($function, $keys, $args)
						: $client->fcall($function, $keys, $args));
			}
			
			// clear any stale error so getLastError() after the call reflects only this
			// FCALL - the reload-and-retry below keys off it
			$client->clearLastError();
			
			// the slow log gets the keys and arguments only when it may write them
			$send = static fn(): mixed => $call($functionName, $keys, $args);
			[$loggedKeys, $loggedArgs] = $this->slowLogArguments === true
				? [$keys, $args]
				: [[], []];
			
			$result = $this->connection
				->slowLog(
					$send,
					$functionName,
					$loggedKeys,
					$loggedArgs,
				);
			
			// self-heal: a function/library can vanish from a node mid-process (a server
			// FUNCTION FLUSH, a restart without function persistence, a failover or a new
			// master, or an FCALL_RO served by a lagging replica); the in-process
			// "loaded" flag then masks the gap and the call fails with "Function not
			// found". Force a full reload (replace bypasses the stale flag) and retry
			// once so the miss never surfaces; a failed reload throws RedisException
			if($this->isFunctionMissing($client->getLastError())
				&& $this->loadLibraries(true))
			{
				$client->clearLastError();
				
				$result = $this->connection
					->slowLog(
						$send,
						$functionName,
						$loggedKeys,
						$loggedArgs,
					);
			}
			
			return $result;
		}
		finally
		{
			// restored on a throw too: the long timeout must not outlive this
			// call
			if($long)
			{
				$this->connection
					->toggleReadTimeout();
			}
		}
	}
	
	/**
	 * Whether the last call() was sent a second time after a failure (see sendByKey()): its first run may have
	 * taken effect, and the answer is the second run's
	 */
	public function wasSentAgain(): bool
	{
		return $this->sentAgain;
	}
	
	/**
	 * Calls $function as call() does, for a function that is safe to run twice with the same arguments, also
	 * when the first run took effect: on a cluster it is sent again after a failure (see sendByKey()). It goes
	 * through call(), so a subclass that overrides call() sees it too
	 */
	public function callRepeatable(
		string $function,
		array $keys = [],
		array $args = [],
		bool $long = false,
	): mixed
	{
		$this->repeatNext = true;
		// a call() overridden without the parent's must not answer with an earlier call's value
		$this->sentAgain = false;
		try
		{
			return $this->call($function, $keys, $args, long: $long);
		}
		finally
		{
			// a call() overridden without the parent's still leaves the next call plain
			$this->repeatNext = false;
		}
	}
	
	/**
	 * Sends a raw command routed by $key on a cluster. phpredis follows neither MOVED nor ASK for a raw command,
	 * so after a failure one typed read of the key (EXISTS) brings the slot map up to date, and a repeatable
	 * command (see callRepeatable()) is sent once more. Any other is not: phpredis throws the same for a
	 * redirect as for a connection that broke after the command ran. Nothing follows a failure that took the
	 * read timeout (the command may still run), nor one while another typed read is under way or failed lately
	 * (see claimTypedRead()). A key the old master does not hold while its slot migrates fails twice: ASK
	 * changes no map.
	 *
	 * @param list<string> $command
	 */
	protected function sendByKey(
		RedisClusterClient $client,
		string $key,
		array $command,
		bool $repeatable,
	): mixed
	{
		$startedAt = hrtime(true);
		try
		{
			return $this->sendOrClose($client, static fn(): mixed => $client->rawCommand($key, ...$command));
		}
		// a reply cut off midway throws RedisException on a cluster too
		catch(RedisException|RedisClusterException $exception)
		{
			if($this->tookReadTimeout($client, hrtime(true) - $startedAt)
				|| $this->claimTypedRead() === false)
			{
				throw $exception;
			}
			
			try
			{
				$this->sendOrClose($client, static fn(): mixed => $client->exists($key));
			}
			// the typed read did not get through either: the call fails as it did
			catch(RedisException|RedisClusterException)
			{
				$this->endTypedRead(true);
				
				throw $exception;
			}
			$this->endTypedRead(false);
			
			if($repeatable === false)
			{
				throw $exception;
			}
		}
		
		$this->sentAgain = true;
		
		return $this->sendOrClose($client, static fn(): mixed => $client->rawCommand($key, ...$command));
	}
	
	/**
	 * Claims the typed read after a failed call on this connection. False while another one is under way in a
	 * process of this host, or one failed within TYPED_READ_PAUSE_MS: the master is likely down, and against
	 * refused connections such a read waits about two seconds, which every FPM worker would pay. With APCu the
	 * claim and the pause hold for every process of the host, without it for every Functions of the connection
	 * in this process (a store and its MemoLock hold one each)
	 */
	protected function claimTypedRead(): bool
	{
		$connection = $this->connectionId();
		if(isset(static::$typedReadFailedAt[$connection])
			&& hrtime(true) - static::$typedReadFailedAt[$connection] < static::TYPED_READ_PAUSE_MS * 1000000)
		{
			return false;
		}
		
		$key = $this->typedReadKey();
		
		return $key === null
			|| apcu_add($key, microtime(true), (int)ceil(static::TYPED_READ_PAUSE_MS / 1000));
	}
	
	/**
	 * Ends the typed read claimTypedRead() claimed: one that $failed starts the pause, else the claim goes
	 */
	protected function endTypedRead(
		bool $failed,
	): void
	{
		if($failed)
		{
			static::$typedReadFailedAt[$this->connectionId()] = hrtime(true);
		}
		if(($key = $this->typedReadKey()) === null)
		{
			return;
		}
		
		if($failed)
		{
			apcu_store($key, microtime(true), (int)ceil(static::TYPED_READ_PAUSE_MS / 1000));
			
			return;
		}
		
		apcu_delete($key);
	}
	
	/**
	 * The connection's identity (its seeds on a cluster), hashed
	 */
	protected function connectionId(): string
	{
		return hash('xxh64', $this->connection::getId($this->connection->getConfig()));
	}
	
	/**
	 * The APCu key of the typed read's claim and pause, one per connection; null without APCu
	 */
	protected function typedReadKey(): ?string
	{
		if(function_exists('apcu_enabled') === false
			|| apcu_enabled() === false)
		{
			return null;
		}
		
		return static::KEY_TYPED_READ_FAILED . $this->connectionId();
	}
	
	/**
	 * Runs $send, a command of $client, and closes $client when the failure may have left a reply on its
	 * connection: phpredis 6.3 leaves a timed-out call's late reply there for the next command to read as its
	 * own. Not closed: an error reply (the server answered; phpredis keeps it as the last error), a cluster's
	 * failure that came at once (a redirect: closing would drop the connection to every master), a client no
	 * longer connected (closing would connect it first). The client connects again at its next command.
	 *
	 * @template T
	 * @param Closure(): T $send
	 * @return T
	 */
	public function sendOrClose(
		RedisClient|RedisClusterClient $client,
		Closure $send,
	): mixed
	{
		// the last error tells an error reply: one an earlier command left must not pass for it
		$client->clearLastError();
		$startedAt = hrtime(true);
		try
		{
			return $send();
		}
		catch(RedisException|RedisClusterException $exception)
		{
			if($this->mayHoldAReply($client, $exception, hrtime(true) - $startedAt))
			{
				try
				{
					$client->close();
				}
				catch(RedisException|RedisClusterException)
				{
					// a client that cannot close has no connection left to close
				}
			}
			
			throw $exception;
		}
	}
	
	/**
	 * Whether a call of $client that threw $exception after $elapsedNs may have left a reply on the
	 * connection (see sendOrClose())
	 */
	protected function mayHoldAReply(
		RedisClient|RedisClusterClient $client,
		RedisException|RedisClusterException $exception,
		int|float $elapsedNs,
	): bool
	{
		if($client->getLastError() === $exception->getMessage()
			|| ($client instanceof RedisClient && $client->isConnected() === false))
		{
			return false;
		}
		
		return $exception instanceof RedisException
			|| $this->shortestReadTimeout($client) === null
			|| $this->tookReadTimeout($client, $elapsedNs);
	}
	
	/**
	 * Whether a call of $client that failed after $elapsedNs took the client's read timeout, so that it may
	 * have run on the server, its reply still to come. A failure from nine tenths of the timeout on counts, as
	 * timers and the socket do not measure alike (see shortestReadTimeout()). Without any timeout no call is
	 * taken for a timed-out one
	 */
	public function tookReadTimeout(
		RedisClient|RedisClusterClient $client,
		int|float $elapsedNs,
	): bool
	{
		$timeout = $this->shortestReadTimeout($client);
		
		return $timeout !== null
			&& $elapsedNs >= $timeout * 0.9 * 1e9;
	}
	
	/**
	 * The shorter of the connection's read timeout and $client's current option (seconds); null where neither
	 * is set. On a cluster phpredis 6.3 applies a changed option (the long timeout, see
	 * Connection\RedisCommon::toggleReadTimeout()) to new connections only, the open ones keep the first
	 */
	protected function shortestReadTimeout(
		RedisClient|RedisClusterClient $client,
	): ?float
	{
		$option = $client->getOption(RedisClient::OPT_READ_TIMEOUT);
		$timeouts = [];
		foreach([$this->connection->getReadTimeout(), is_numeric($option) ? (float)$option : 0.0] as $timeout)
		{
			if($timeout > 0)
			{
				$timeouts[] = $timeout;
			}
		}
		
		return $timeouts === []
			? null
			: min($timeouts);
	}
	
	public function batchCall(
		string $function,
		array $keys = [],
		array $args = [],
		bool $readOnly = false,
		bool $long = false,
		int $batchSize = 1000,
	): void
	{
		if($long)
		{
			// an extended timeout will be valid through all calls of the batch
			$this->connection
				->toggleReadTimeout(Connection::TIMEOUT_READ_LONG);
		}
		
		$countKeys = count($keys);
		$totalBatches = (int)ceil($countKeys / $batchSize);
		
		try
		{
			for($batch = 0; $batch < $totalBatches; $batch++)
			{
				$keysBatch = array_slice($keys, $batch * $batchSize, $batchSize);
				$this->call($function, $keysBatch, $args, $readOnly);
			}
		}
		finally
		{
			if($long)
			{
				$this->connection
					->toggleReadTimeout();
			}
		}
	}
}
