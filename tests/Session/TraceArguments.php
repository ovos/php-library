<?php
declare(strict_types=1);

namespace Tests\Session;

use Ovos\ArrayObject;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Service\Session as SessionService;
use Ovos\Session\Handler\RedisJson as Handler;
use Ovos\Session\Redis\Lock;
use Ovos\Session\Redis\Store as RedisStore;
use Ovos\Test;
use Ovos\Test\Internal;
use Closure;
use Override;
use Redis as RedisClient;
use RedisCluster as RedisClusterClient;
use RedisException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

use function array_filter;
use function bin2hex;
use function count;
use function in_array;
use function ini_get;
use function ini_set;
use function print_r;
use function random_bytes;
use function str_contains;
use function str_starts_with;

/**
 * TraceArguments
 *
 * With zend.exception_ignore_args off, a trace keeps the arguments of each
 * call, and a session id is as good as the sign-in it carries: no exception
 * the session handler or its store throws, nor one chained to it, nor one
 * its lock logs, holds a session id in its message or in the arguments of a
 * frame of the library or of the Redis client. Self-disables when redis or
 * the RedisJSON module is unavailable.
 */
class TraceArguments extends Test
{
	public const string PREFIX = 'tests:sessions:trace';
	
	/**
	 * The parameters, by name, that hold a session id, a key or a lock id
	 * made from one, or the arguments of a call that may carry one
	 */
	public const array ID_PARAMETERS = [
		'sessionId',
		'newSessionId',
		'lockId',
		'lockIds',
		'keys',
		'args',
		'arguments',
		'id',
	];
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	protected ?ArrayObject $connectionConfig = null;
	
	protected ?Connection $connection = null;
	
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
		
		// the json handler requires the RedisJSON module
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
		
		$this->connectionConfig = $connectionConfig;
		$this->connection = $connection;
	}
	
	/**
	 * RULE: every parameter of the session store, the handler and the lock
	 * that holds a session id, a key or a lock id made from one, the
	 * arguments of a call, or a closure - which may hold an id, or the
	 * handler it is bound to - is a #[\SensitiveParameter], and so is the
	 * id the service sends in the cookie: a trace shows none of them.
	 * Falsify: drop the attribute from the $sessionId of the store's write().
	 */
	public function everyParameterThatHoldsASessionIdIsHidden(): bool
	{
		$methods = [new ReflectionMethod(SessionService::class, 'sendCookie')];
		foreach([RedisStore::class, Handler::class, Lock::class] as $class)
		{
			foreach((new ReflectionClass($class))->getMethods() as $method)
			{
				// what a class inherits is the cache's
				if($method->getDeclaringClass()->getName() === $class)
				{
					$methods[] = $method;
				}
			}
		}
		
		$bare = [];
		foreach($methods as $method)
		{
			foreach($method->getParameters() as $parameter)
			{
				$type = $parameter->getType();
				$holds = in_array($parameter->getName(), self::ID_PARAMETERS, true) === true
					|| ($type instanceof ReflectionNamedType && $type->getName() === Closure::class);
				if($holds === true
					&& $parameter->getAttributes(SensitiveParameter::class) === [])
				{
					$bare[] = $method->class . '::' . $method->getName() . '($' . $parameter->getName() . ')';
				}
			}
		}
		
		return $bare === [];
	}
	
	/**
	 * RULE: no exception the handler and its store throw carries a session
	 * id, nor one chained to it: not a write's error reply, which phpredis
	 * raises in its own frame, nor a write under a lock of this request that
	 * ran out, an id change or a logout whose call failed, nor what the
	 * client throws for a write or an id change that got no reply. The
	 * client's frame keeps the keys among its arguments, so the store throws
	 * a copy of the client's exception made where every id is hidden.
	 * Falsify: let the store's call() throw the client's exception itself.
	 */
	public function noThrownExceptionCarriesTheSessionId(): bool
	{
		$client = $this->connection->getClient();
		$failures = [];
		$ignoreArgs = ini_get('zend.exception_ignore_args');
		ini_set('zend.exception_ignore_args', '0');
		try
		{
			// a write's error reply: the document key holds a string
			$sessionId = $this->sessionId();
			$client->set(self::PREFIX . ':' . $sessionId, 'no document');
			$written = $this->handler($sessionId);
			$failures['written'] = [
				$this->thrown(static fn(): mixed => $written->set(['a'], 1)),
				[$sessionId],
			];
			
			// a write under a lock of this request that ran out
			$sessionId = $this->sessionId();
			$locked = $this->handler($sessionId);
			$locked->set(['v'], 1);
			$locked->getLocked(['v']);
			$client->set(self::PREFIX . ':' . $sessionId . ':v:lock', 'another');
			$failures['lost lock'] = [
				$this->thrown(static fn(): mixed => $locked->set(['v'], 2)),
				[$sessionId],
			];
			
			// an id change and a logout whose calls fail: the mark is no string
			$sessionId = $this->sessionId();
			$newId = $this->sessionId();
			$client->hSet(self::PREFIX . ':' . $sessionId . ':retired', 'f', 'v');
			$failing = $this->handler($sessionId);
			$failures['id change'] = [
				$this->thrown(static fn(): mixed => $failing->rename($newId)),
				[$sessionId, $newId],
			];
			$failures['logout'] = [
				$this->thrown(static fn(): mixed => $failing->destroy()),
				[$sessionId],
			];
			
			// the client throws for a call that got no reply
			$sessionId = $this->sessionId();
			$newId = $this->sessionId();
			$unanswered = $this->unansweredHandler($sessionId);
			$failures['no reply'] = [
				$this->thrown(static fn(): mixed => $unanswered->set(['a'], 1)),
				[$sessionId],
			];
			$failures['id change, no reply'] = [
				$this->thrown(static fn(): mixed => $unanswered->rename($newId)),
				[$sessionId, $newId],
			];
		}
		finally
		{
			ini_set('zend.exception_ignore_args', $ignoreArgs === false ? '1' : $ignoreArgs);
		}
		
		foreach($failures as [$thrown, $ids])
		{
			if($thrown === null
				|| $this->carries($thrown, $ids) === true)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * RULE: a lock call that fails is logged, not thrown, and what is logged
	 * carries no session id either: not the lock that could not be taken, nor
	 * the release that got no reply. The client raises the exception in its
	 * own frame, whose arguments hold the lock key, so the lock logs a copy
	 * whose frames keep no arguments.
	 * Falsify: let Session\Redis\Lock log the client's exception itself.
	 */
	public function noLoggedLockFailureCarriesTheSessionId(): bool
	{
		$sessionId = $this->sessionId();
		$connection = $this->unansweredConnection();
		$handler = $this->unansweredHandler($sessionId, $connection);
		$ignoreArgs = ini_get('zend.exception_ignore_args');
		ini_set('zend.exception_ignore_args', '0');
		try
		{
			$kept = ini_get('zend.exception_ignore_args') === '0';
			
			// the lock cannot be taken: the value is read without it
			$connection->refused = ['set'];
			$handler->getLocked(['v']);
			
			// a lock taken whose release gets no reply
			$connection->refused = [];
			$handler->getLocked(['w']);
			$connection->refused = ['fcall'];
			$handler->releaseLock(['w']);
		}
		finally
		{
			ini_set('zend.exception_ignore_args', $ignoreArgs === false ? '1' : $ignoreArgs);
		}
		
		$logged = array_filter($connection->logged, static fn(mixed $event): bool => $event instanceof Throwable);
		if($kept === false
			|| count($logged) < 2)
		{
			return false;
		}
		
		foreach($logged as $failure)
		{
			if($this->holds($failure, [$sessionId]) === true)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * Whether $thrown, or one chained to it, holds one of $ids (see holds());
	 * true also when no frame of the library hid an argument, as when the
	 * trace leaves the arguments out
	 */
	protected function carries(
		Throwable $thrown,
		array $ids,
	): bool
	{
		return $this->holds($thrown, $ids) === true
			|| $this->hidden($thrown) === 0;
	}
	
	/**
	 * Whether $thrown, or one chained to it, holds one of $ids in its message
	 * or in the arguments of a frame of the library or of the Redis client
	 */
	protected function holds(
		Throwable $thrown,
		array $ids,
	): bool
	{
		for($failure = $thrown; $failure !== null; $failure = $failure->getPrevious())
		{
			$printed = $failure->getMessage();
			foreach($this->libraryFrames($failure) as $frame)
			{
				$printed.= print_r($frame['args'] ?? [], true);
			}
			
			foreach($ids as $id)
			{
				if(str_contains($printed, $id) === true)
				{
					return true;
				}
			}
		}
		
		return false;
	}
	
	/**
	 * How many arguments the frames of the library hide in $thrown and in
	 * the ones chained to it
	 */
	protected function hidden(
		Throwable $thrown,
	): int
	{
		$hidden = 0;
		for($failure = $thrown; $failure !== null; $failure = $failure->getPrevious())
		{
			foreach($this->libraryFrames($failure) as $frame)
			{
				foreach($frame['args'] ?? [] as $argument)
				{
					$hidden+= $argument instanceof SensitiveParameterValue ? 1 : 0;
				}
			}
		}
		
		return $hidden;
	}
	
	/**
	 * The frames of the library and of the Redis client in $failure's trace,
	 * up to the test's own call: from there outwards the frames are the
	 * runner's, and their objects need not print
	 */
	protected function libraryFrames(
		Throwable $failure,
	): array
	{
		$frames = [];
		foreach($failure->getTrace() as $frame)
		{
			if(($frame['class'] ?? '') === static::class)
			{
				break;
			}
			
			if($this->isLibraryFrame($frame['class'] ?? '') === true)
			{
				$frames[] = $frame;
			}
		}
		
		return $frames;
	}
	
	/**
	 * A frame of the library or of the Redis client, a subclass included;
	 * the test's own frames hold the ids by design
	 */
	protected function isLibraryFrame(
		string $class,
	): bool
	{
		if(str_starts_with($class, 'Ovos\\') === true)
		{
			return str_starts_with($class, 'Ovos\\Test') === false;
		}
		
		return in_array($class, [RedisClient::class, RedisClusterClient::class], true) === true
			|| str_starts_with($class, RedisClient::class . '@anonymous') === true
			|| str_starts_with($class, RedisClusterClient::class . '@anonymous') === true;
	}
	
	/**
	 * What $call throws, null when it throws nothing
	 */
	protected function thrown(
		Closure $call,
	): ?Throwable
	{
		try
		{
			$call();
		}
		catch(Throwable $throwable)
		{
			return $throwable;
		}
		
		return null;
	}
	
	protected function handler(
		string $sessionId,
	): Handler
	{
		$handler = new Handler(
			$this->connection,
			new Connection($this->connectionConfig),
			self::PREFIX,
			new ArrayObject([
				'lifetime' => 60,
			]),
		);
		
		return $handler->open($sessionId);
	}
	
	/**
	 * A connection whose client throws for the commands named in $refused
	 * (every function call unless set otherwise), as phpredis does for a call
	 * whose reply never came: the exception is made in the client's own frame,
	 * which holds the keys among its arguments. What is logged on it is kept
	 * in $logged
	 */
	protected function unansweredConnection(): Connection
	{
		$connection = new class($this->connectionConfig) extends Connection
		{
			public array $refused = ['fcall'];
			
			public array $logged = [];
			
			#[Override]
			public function connect(): bool
			{
				$client = new class extends RedisClient
				{
					public array $refused = [];
					
					#[Override]
					public function fcall(
						string $fn,
						array $keys = [],
						array $args = [],
					): mixed
					{
						if(in_array('fcall', $this->refused, true) === true)
						{
							throw new RedisException('read error on connection');
						}
						
						return parent::fcall($fn, $keys, $args);
					}
					
					#[Override]
					public function set(
						string $key,
						mixed $value,
						mixed $options = null,
					): RedisClient|string|bool
					{
						if(in_array('set', $this->refused, true) === true)
						{
							throw new RedisException('read error on connection');
						}
						
						return parent::set($key, $value, $options);
					}
				};
				// a client made anew after a close refuses what the connection says
				$client->refused = &$this->refused;
				$client->connect((string)$this->config->host, (int)($this->config->port ?? 6379), 2.0);
				$client->select((int)$this->config->database);
				$this->client = $client;
				
				return true;
			}
			
			#[Override]
			public function log(
				...$event,
			): static
			{
				$this->logged[] = $event[0] ?? null;
				
				return $this;
			}
		};
		$connection->connect();
		
		return $connection;
	}
	
	/**
	 * A handler on an unanswered connection (see unansweredConnection())
	 */
	protected function unansweredHandler(
		string $sessionId,
		?Connection $connection = null,
	): Handler
	{
		$handler = new Handler(
			$connection ?? $this->unansweredConnection(),
			new Connection($this->connectionConfig),
			self::PREFIX,
			new ArrayObject([
				'lifetime' => 60,
			]),
		);
		
		return $handler->open($sessionId);
	}
	
	protected function sessionId(): string
	{
		return bin2hex(random_bytes(16));
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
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
