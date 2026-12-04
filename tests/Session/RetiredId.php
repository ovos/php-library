<?php
declare(strict_types=1);

namespace Tests\Session;

use Ovos\ArrayObject;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Exception;
use Ovos\Request;
use Ovos\Service\Session as SessionService;
use Ovos\Session\Handler\RedisJson as Handler;
use Ovos\Session\Redis\Store as RedisStore;
use Ovos\Session\Store\Json;
use Ovos\Test;
use Ovos\Test\Exception\SkipException;
use Ovos\Test\Internal;
use Closure;
use Override;
use Redis as RedisClient;
use RedisException;
use Throwable;

use function Ovos\container;

use function bin2hex;
use function count;
use function is_array;
use function preg_match;
use function random_bytes;

/**
 * RetiredId
 *
 * The session service on an id that another request ended (logout or id
 * regeneration) while this request was still running: it takes no new id
 * and sends no cookie, it reports the refusal, and only destroy() gives it
 * a fresh, usable id. A second RedisJson handler bound to the same id
 * stands for the request that ended it.
 */
class RetiredId extends Test
{
	public const string PREFIX = 'tests:sessions';
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	protected ?ArrayObject $connectionConfig = null;
	
	protected ?Connection $connection = null;
	
	/**
	 * Every session id a test touched, for the cleanup
	 *
	 * @var string[]
	 */
	protected array $ids = [];
	
	/**
	 * @var SessionService[]
	 */
	protected array $services = [];
	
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
	 * RULE: on a live id regenerateId() answers true, sends the new id in
	 * the cookie and carries the data along; a never-written id switches
	 * too. This is the control for the refusals below: it fails when the
	 * test process cannot send cookies at all.
	 * Falsify: compare the handler's id with the old one instead of the new
	 * one in regenerateId() - a live id then answers false.
	 */
	public function aLiveIdIsRegenerated(): bool
	{
		$written = $this->service();
		$writtenId = $this->sessionId();
		$written->bindJson($writtenId);
		$written->set('a', 1);
		
		$regenerated = $written->regenerateId();
		
		$unwritten = $this->service();
		$unwrittenId = $this->sessionId();
		$unwritten->bindJson($unwrittenId);
		
		$switched = $unwritten->regenerateId();
		
		return $regenerated === true
			&& $written->getId() !== $writtenId
			&& $written->cookies === [$written->getId()]
			&& $written->get('a') === 1
			&& $written->isRetired() === false
			&& $switched === true
			&& $unwritten->getId() !== $unwrittenId
			&& $unwritten->cookies === [$unwritten->getId()];
	}
	
	/**
	 * RULE: a request whose id was ended by another request takes no new
	 * id: regenerateId() answers false, the id stays, no cookie is sent,
	 * and isRetired() says why - after a dropped write, and also when the
	 * refused id change is the first thing the request tried.
	 * Falsify: send the cookie and return true whatever rename() did.
	 */
	public function aRequestOnAnEndedIdTakesNoNewId(): bool
	{
		// another request logs out while this one still runs
		$afterWrite = $this->service();
		$afterWriteId = $this->sessionId();
		$afterWrite->bindJson($afterWriteId);
		$afterWrite->set('a', 1);
		$this->handler($afterWriteId)->destroy();
		
		$afterWrite->set('b', 2);
		$refusedWrite = $afterWrite->isRetired();
		$regenerated = $afterWrite->regenerateId();
		
		// another request takes a new id while this one still runs
		$first = $this->service();
		$firstId = $this->sessionId();
		$first->bindJson($firstId);
		$this->handler($firstId)->rename($this->sessionId());
		
		$notYet = $first->isRetired();
		$firstRegenerated = $first->regenerateId();
		
		return $refusedWrite === true
			&& $regenerated === false
			&& $afterWrite->getId() === $afterWriteId
			&& $afterWrite->cookies === []
			&& $afterWrite->isRetired() === true
			&& $notYet === false
			&& $firstRegenerated === false
			&& $first->getId() === $firstId
			&& $first->cookies === []
			&& $first->isRetired() === true;
	}
	
	/**
	 * RULE: keeping the old document does not open a way out either:
	 * regenerateId(false) on an ended id answers false and sends nothing.
	 * Falsify: drop the mark check from the keep-old branch of rename().
	 */
	public function aRegenerationThatKeepsTheOldIdIsRefusedToo(): bool
	{
		$service = $this->service();
		$sessionId = $this->sessionId();
		$service->bindJson($sessionId);
		$service->set('a', 1);
		$this->handler($sessionId)->destroy();
		
		$regenerated = $service->regenerateId(false);
		
		return $regenerated === false
			&& $service->getId() === $sessionId
			&& $service->cookies === []
			&& $service->isRetired() === true;
	}
	
	/**
	 * RULE: destroy() gives a request on an ended id a fresh, empty id: the
	 * cookie carries it, isRetired() is false again and writes land there.
	 * Falsify: leave the handler's refusal in place when it is bound to the
	 * new id.
	 */
	public function destroyGivesARequestOnAnEndedIdAFreshId(): bool
	{
		$service = $this->service();
		$sessionId = $this->sessionId();
		$service->bindJson($sessionId);
		$service->set('a', 1);
		$this->handler($sessionId)->destroy();
		$service->set('b', 2);
		$refused = $service->isRetired();
		
		$service->destroy();
		$freshId = (string)$service->getId();
		$this->ids[] = $freshId;
		$service->set('c', 3);
		
		$reader = $this->handler($freshId);
		
		return $refused === true
			&& $freshId !== $sessionId
			&& preg_match(SessionService::SESSION_ID_PATTERN, $freshId) === 1
			&& $service->cookies === [$freshId]
			&& $service->isRetired() === false
			&& $service->get('c') === 3
			&& $service->get('a') === null
			&& $reader->get(['c']) === 3
			&& $this->handler($sessionId)->exists() === false;
	}
	
	/**
	 * RULE: destroy() on an id that another request has already moved to a
	 * new id ends that new id too: its document is gone and its writes are
	 * dropped, while this request goes on on a fresh id of its own.
	 * Falsify: stop destroy() in the handler after its own id.
	 */
	public function destroyAlsoEndsTheIdThatReplacedIt(): bool
	{
		$service = $this->service();
		$sessionId = $this->sessionId();
		$service->bindJson($sessionId);
		$service->set('a', 1);
		$movedId = $this->sessionId();
		$this->handler($sessionId)->rename($movedId);
		
		$service->destroy();
		$freshId = (string)$service->getId();
		$this->ids[] = $freshId;
		
		$moved = $this->handler($movedId);
		$moved->set(['b'], 2);
		
		return $moved->exists() === false
			&& $moved->isRetired() === true
			&& $freshId !== $sessionId
			&& $freshId !== $movedId
			&& $service->cookies === [$freshId];
	}
	
	/**
	 * RULE: startFresh() on an id that another request has moved gives this
	 * request a fresh id and leaves the new id of the other request alive.
	 * Falsify: follow the successors in startFresh() as destroy() does.
	 */
	public function aFreshStartLeavesTheIdThatReplacedItAlone(): bool
	{
		$service = $this->service();
		$sessionId = $this->sessionId();
		$service->bindJson($sessionId);
		$service->set('a', 1);
		$movedId = $this->sessionId();
		$this->handler($sessionId)->rename($movedId);
		$refused = $service->regenerateId();
		
		$service->startFresh();
		$freshId = (string)$service->getId();
		$this->ids[] = $freshId;
		$service->set('c', 3);
		
		$moved = $this->handler($movedId);
		$moved->set(['b'], 2);
		
		return $refused === false
			&& $freshId !== $sessionId
			&& $freshId !== $movedId
			&& $service->cookies === [$freshId]
			&& $service->isRetired() === false
			&& $service->get('c') === 3
			&& $service->get('a') === null
			&& $moved->get(['a']) === 1
			&& $moved->get(['b']) === 2
			&& $moved->isRetired() === false
			&& $this->handler($sessionId)->exists() === false;
	}
	
	/**
	 * RULE: startFresh() on a live id ends that id: its document is gone
	 * and a request still on it has its writes dropped.
	 * Falsify: only bind the new id in startFresh(), ending nothing.
	 */
	public function aFreshStartEndsItsOwnId(): bool
	{
		$service = $this->service();
		$sessionId = $this->sessionId();
		$service->bindJson($sessionId);
		$service->set('a', 1);
		
		$service->startFresh();
		$this->ids[] = (string)$service->getId();
		
		$late = $this->handler($sessionId);
		$late->set(['b'], 2);
		
		return $late->exists() === false
			&& $late->isRetired() === true
			&& $service->getId() !== $sessionId;
	}
	
	/**
	 * RULE: a destroy() that could not end the session throws; it does not
	 * pass for a logout while the document is still there.
	 * Falsify: read a failed call in retire() as "ended, not moved".
	 */
	public function aLogoutThatCouldNotEndTheSessionThrows(): bool
	{
		$service = $this->service();
		$sessionId = $this->sessionId();
		$service->bindJson($sessionId);
		$service->set('a', 1);
		
		// a mark of the wrong type makes the ending call fail
		$client = $this->connection->getClient();
		$client->hSet(self::PREFIX . ':' . $sessionId . ':retired', 'x', '1');
		
		$thrown = false;
		try
		{
			$service->destroy();
		}
		catch(Throwable)
		{
			$thrown = true;
		}
		
		return $thrown === true
			&& $service->getId() === $sessionId
			&& $service->cookies === [];
	}
	
	/**
	 * RULE: without a reachable session Redis a logout throws, and so does
	 * startFresh(): neither passes for done, the request keeps its id and no
	 * cookie is sent.
	 * Falsify: return from the handler's destroy() when it has no client.
	 */
	public function aLogoutWithoutRedisThrows(): bool
	{
		$thrown = 0;
		$services = [];
		foreach(['destroy', 'startFresh'] as $method)
		{
			$service = $this->service();
			$sessionId = $this->sessionId();
			$service->bindJson($sessionId, $this->unreachableHandler());
			$services[$sessionId] = $service;
			
			try
			{
				$service->{$method}();
			}
			catch(Exception)
			{
				$thrown++;
			}
		}
		
		foreach($services as $sessionId => $service)
		{
			if($service->getId() !== $sessionId
				|| $service->cookies !== [])
			{
				return false;
			}
		}
		
		return $thrown === 2;
	}
	
	/**
	 * RULE: without a reachable session Redis regenerateId() throws, with
	 * the old document kept or not: the request keeps its id, is not taken
	 * for retired, and no cookie is sent.
	 * Falsify: cast the rename reply to an integer in the store.
	 */
	public function anIdChangeWithoutRedisThrows(): bool
	{
		$thrown = 0;
		$services = [];
		foreach([true, false] as $deleteOld)
		{
			$service = $this->service();
			$sessionId = $this->sessionId();
			$service->bindJson($sessionId, $this->unreachableHandler());
			$services[$sessionId] = $service;
			
			try
			{
				$service->regenerateId($deleteOld);
			}
			catch(Exception)
			{
				$thrown++;
			}
		}
		
		foreach($services as $sessionId => $service)
		{
			if($service->getId() !== $sessionId
				|| $service->cookies !== []
				|| $service->isRetired() === true)
			{
				return false;
			}
		}
		
		return $thrown === 2;
	}
	
	/**
	 * RULE: once the move has run, the id change is done: regenerateId()
	 * answers true, the cookie carries the new id and the data is there,
	 * the new id is counted active and the old one not - also when the
	 * connection is lost right after the move, because the activity set
	 * changes in the step that moves the document and nothing follows it.
	 * Falsify: stamp the activity set from PHP after the move in rename().
	 */
	public function anIdChangeThatLandedIsDoneWhateverFollows(): bool
	{
		$service = $this->service();
		$sessionId = $this->sessionId();
		$handler = $this->breakingHandler();
		$service->bindJson($sessionId, $handler);
		$service->set('a', 1);
		
		try
		{
			$regenerated = $service->regenerateId();
		}
		catch(Throwable)
		{
			$regenerated = null;
		}
		finally
		{
			$handler->mend();
		}
		
		$newId = (string)$service->getId();
		$this->ids[] = $newId;
		$client = $this->connection->getClient();
		$activityKey = self::PREFIX . ':activity';
		$counted = [
			$client->zScore($activityKey, $newId) !== false,
			$client->zScore($activityKey, $sessionId) !== false,
		];
		
		return $regenerated === true
			&& $newId !== $sessionId
			&& $service->cookies === [$newId]
			&& $service->isRetired() === false
			&& $counted === [true, false]
			&& $client->get(self::PREFIX . ':' . $sessionId . ':retired') === $newId
			&& $this->handler($newId)->get(['a']) === 1;
	}
	
	/**
	 * RULE: at the memory limit a logout gets through the service with the
	 * journey on: start() records the request where it can and goes on
	 * where it cannot, so destroy() ends the session - as the first call of
	 * the request or after a read - and startFresh() ends its own id; each
	 * goes on on a fresh id. Below the limit the request is recorded, the
	 * control that the journey is on. Fills the server's memory limit; only
	 * where TESTS[EXCLUSIVE_SERVERS] allows it.
	 * Falsify: let a failed journey record in startJson() throw.
	 */
	public function aLogoutGetsThroughAtTheMemoryLimitWithTheJourneyOn(): bool
	{
		$admin = $this->exclusiveAdmin()->getClient();
		$client = $this->connection->getClient();
		$journey = ['journey' => ['requests' => true]];
		
		// logged-in sessions; the control loads the function libraries before the limit
		$ids = [];
		foreach(['control', 'destroy', 'readThenDestroy', 'startFresh'] as $case)
		{
			$ids[$case] = $this->sessionId();
			$this->handler($ids[$case])->set(['user'], ['id' => 42]);
		}
		$control = $this->service(session: $journey)->asHttp($ids['control']);
		$controlRead = $control->get('user');
		$recorded = count($this->handler($ids['control'])->getJourney());
		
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
		
		$services = [];
		$read = null;
		$failed = [];
		try
		{
			if($admin->config('SET', 'maxmemory-policy', 'noeviction') !== true
				|| $admin->config('SET', 'maxmemory', '1') !== true)
			{
				throw new SkipException('the server refuses CONFIG SET');
			}
			
			foreach(['destroy', 'readThenDestroy', 'startFresh'] as $case)
			{
				$service = $services[$case] = $this->service(session: $journey)->asHttp($ids[$case]);
				try
				{
					if($case === 'readThenDestroy')
					{
						$read = $service->get('user');
					}
					
					if($case === 'startFresh')
					{
						$service->startFresh();
					}
					else
					{
						$service->destroy();
					}
				}
				catch(Throwable $exception)
				{
					$failed[$case] = $exception->getMessage();
				}
			}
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
		
		foreach($services as $case => $service)
		{
			$freshId = (string)$service->getId();
			if($freshId === $ids[$case]
				|| $service->cookies !== [$freshId]
				|| (int)$client->exists(self::PREFIX . ':' . $ids[$case]) !== 0
				|| (int)$client->exists(self::PREFIX . ':' . $ids[$case] . ':retired') !== 1)
			{
				return false;
			}
		}
		
		return $controlRead === ['id' => 42]
			&& $recorded === 1
			&& $failed === []
			&& count($services) === 3
			&& $read === ['id' => 42];
	}
	
	/**
	 * RULE: isRetired() answers from what the request has seen and starts
	 * nothing; under the php handler it is always false.
	 * Falsify: start the session in isRetired().
	 */
	public function askingStartsNothingAndThePhpHandlerIsNeverRetired(): bool
	{
		$json = $this->service();
		$jsonAnswer = $json->isRetired();
		
		$php = $this->service(SessionService::HANDLER_PHP);
		$phpBefore = $php->isRetired();
		$php->set('a', 1);
		
		return $jsonAnswer === false
			&& $json->exists() === false
			&& $phpBefore === false
			&& $php->isRetired() === false;
	}
	
	/**
	 * A session service whose sent cookies are recorded instead of sent;
	 * bindJson() starts the json store on a given id the way startJson()
	 * does for an id from the request's cookie (on the CLI start() never
	 * takes the json branch), asHttp() lets start() run as for an http
	 * request that presents the given id
	 */
	protected function service(
		string $handler = SessionService::HANDLER_JSON,
		array $session = [],
	): SessionService
	{
		$config = new ArrayObject([
			'cookies' => ['prefix' => null],
			'session' => $session + [
				'handler' => $handler,
				'cookie_name' => 'session',
				'prefix' => self::PREFIX,
				'lifetime' => 60,
				'connection' => $this->connectionConfig,
			],
		]);
		
		$service = new class($config) extends SessionService
		{
			/**
			 * The ids sent in a session cookie, in order
			 *
			 * @var string[]
			 */
			public array $cookies = [];
			
			/**
			 * The id the request presents, see asHttp()
			 */
			protected ?string $cookieId = null;
			
			public function bindJson(
				string $sessionId,
				?Handler $handler = null,
			): Handler
			{
				$this->jsonHandler = $handler ?? $this->createJsonHandler();
				$this->jsonHandler->open($sessionId);
				$this->store = new Json($this->jsonHandler);
				$this->started = true;
				
				return $this->jsonHandler;
			}
			
			public function asHttp(
				string $cookieId,
			): static
			{
				$this->cookieId = $cookieId;
				$this->request = new class extends Request
				{
					#[Override]
					public function isCli(): bool
					{
						return false;
					}
				};
				
				return $this;
			}
			
			#[Override]
			protected function readSessionId(): ?string
			{
				return $this->cookieId;
			}
			
			#[Override]
			protected function sendCookie(
				string $sessionId,
				bool $required = true,
			): void
			{
				$this->cookies[] = $sessionId;
			}
		};
		container()->injectObject($service);
		
		$this->services[] = $service;
		
		return $service;
	}
	
	/**
	 * A handler bound to an id - on an id in use it stands for another
	 * request of the same browser
	 */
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
	 * A handler whose connection never has a client: the session Redis
	 * cannot be reached
	 */
	protected function unreachableHandler(): Handler
	{
		$connection = new class($this->connectionConfig) extends Connection
		{
			#[Override]
			public function getClient(): ?RedisClient
			{
				return null;
			}
		};
		
		return new Handler(
			$connection,
			$connection,
			self::PREFIX,
			new ArrayObject([
				'lifetime' => 60,
			]),
		);
	}
	
	/**
	 * A handler on a connection that the store's $afterMove step can break
	 * right after its rename() has run: the connection's getClient() then
	 * throws as a lost connection does
	 */
	protected function breakingHandler(): Handler
	{
		$connection = new class($this->connectionConfig) extends Connection
		{
			public bool $broken = false;
			
			#[Override]
			public function getClient(): ?RedisClient
			{
				if($this->broken === true)
				{
					throw new RedisException('Connection lost');
				}
				
				return parent::getClient();
			}
		};
		$connection->connect();
		
		$config = new ArrayObject([
			'lifetime' => 60,
		]);
		
		$store = new class($connection, $connection, self::PREFIX, $config) extends RedisStore
		{
			public ?Closure $afterMove = null;
			
			#[Override]
			public function rename(
				string $sessionId,
				string $newSessionId,
				?string $activityKey = null,
			): int
			{
				$moved = parent::rename($sessionId, $newSessionId, $activityKey);
				if($this->afterMove !== null)
				{
					($this->afterMove)();
				}
				
				return $moved;
			}
		};
		$store->afterMove = static function() use ($connection): void
		{
			$connection->broken = true;
		};
		
		$handler = new class($connection, $connection, self::PREFIX, $config) extends Handler
		{
			public function useStore(
				RedisStore $store,
			): static
			{
				$this->store = $store;
				
				return $this;
			}
			
			/**
			 * Mends the connection the store broke
			 */
			public function mend(): void
			{
				$this->connection->broken = false;
			}
		};
		
		return $handler->useStore($store);
	}
	
	/**
	 * A connection of its own to the test server, for a rule that fills its
	 * memory: skips the rule unless TESTS[EXCLUSIVE_SERVERS] allows it
	 */
	protected function exclusiveAdmin(): Connection
	{
		if($this->config->getPath(['tests_options', 'exclusive_servers']) !== true)
		{
			throw new SkipException('fills the server\'s memory: set TESTS[EXCLUSIVE_SERVERS] = yes'
				. ' in ci/.env, only for a server nobody else uses');
		}
		
		$admin = new Connection($this->connectionConfig);
		if($admin->connect() === false)
		{
			throw new SkipException('redis is not available.');
		}
		
		return $admin;
	}
	
	protected function sessionId(): string
	{
		return $this->ids[] = bin2hex(random_bytes(16));
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
	{
		foreach($this->services as $service)
		{
			$service->close();
			if(($sessionId = $service->getId()) !== null)
			{
				$this->ids[] = $sessionId;
			}
		}
		$this->services = [];
		
		if($this->ids === [])
		{
			return;
		}
		
		// the documents, their retired marks and their activity entries
		$keys = [];
		foreach($this->ids as $sessionId)
		{
			$keys[] = self::PREFIX . ':' . $sessionId;
			$keys[] = self::PREFIX . ':' . $sessionId . ':retired';
		}
		
		$client = $this->connection->getClient();
		$client->del($keys);
		$client->zRem(self::PREFIX . ':activity', ...$this->ids);
		
		$this->ids = [];
	}
}
