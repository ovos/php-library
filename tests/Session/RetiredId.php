<?php
declare(strict_types=1);

namespace Tests\Session;

use Ovos\ArrayObject;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Service\Session as SessionService;
use Ovos\Session\Handler\RedisJson as Handler;
use Ovos\Session\Store\Json;
use Ovos\Test;
use Ovos\Test\Internal;
use Override;
use RedisException;
use Throwable;

use function Ovos\container;

use function bin2hex;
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
	 * takes the json branch)
	 */
	protected function service(
		string $handler = SessionService::HANDLER_JSON,
	): SessionService
	{
		$config = new ArrayObject([
			'cookies' => ['prefix' => null],
			'session' => [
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
			
			public function bindJson(
				string $sessionId,
			): Handler
			{
				$this->jsonHandler = $this->createJsonHandler();
				$this->jsonHandler->open($sessionId);
				$this->store = new Json($this->jsonHandler);
				$this->started = true;
				
				return $this->jsonHandler;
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
