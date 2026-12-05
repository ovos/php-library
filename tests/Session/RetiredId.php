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
use function is_int;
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
	 * RULE: a request that opened a session never brings its document back
	 * once another request ended it, also after the retired mark is gone:
	 * every write route is dropped, the request reads the id as retired,
	 * and a later request with the old cookie finds nothing. An id change is
	 * refused the same way, so no new id carries the ended session on.
	 * Falsify: send the "seen" flag as '' from the store's writes.
	 */
	public function aWriteAfterTheMarkNeverBringsBackTheSessionItOpened(): bool
	{
		$routes = [
			'set' => static fn(SessionService $service): mixed => $service->set('user', ['id' => 42]),
			'set root' => static fn(SessionService $service): mixed => $service->set('', ['user' => ['id' => 42]]),
			'remove' => static fn(SessionService $service): mixed => $service->remove('flash'),
			'increment' => static fn(SessionService $service): mixed => $service->increment('count'),
			'append' => static fn(SessionService $service): mixed => $service->append('recent', 7),
			'update' => static function(SessionService $service): mixed
			{
				$service->update('user', static fn(mixed $user): array => ['id' => 42]);
				
				return null;
			},
			'getLocked' => static function(SessionService $service): mixed
			{
				$service->getLocked('user');
				$service->set('user', ['id' => 42]);
				
				return null;
			},
			'addAction' => static fn(SessionService $service): mixed => $service->addAction('bought'),
			'addRequest' => static fn(SessionService $service): mixed => $service->addRequest('GET', '/'),
			'magic' => static function(SessionService $service): mixed
			{
				$service->user = ['id' => 42];
				
				return null;
			},
			'node' => static function(SessionService $service): mixed
			{
				$service->basket->items = [1];
				
				return null;
			},
			'regenerateId' => static fn(SessionService $service): mixed => $service->regenerateId(),
			'regenerateId(false)' => static fn(SessionService $service): mixed => $service->regenerateId(false),
		];
		
		$client = $this->connection->getClient();
		foreach($routes as $route)
		{
			[$service, $sessionId] = $this->openedThenEnded(expired: true);
			
			$answer = $route($service);
			
			if((int)$client->exists(self::PREFIX . ':' . $sessionId) !== 0
				|| $service->isRetired() === false
				|| $service->getId() !== $sessionId
				|| $service->cookies !== []
				|| ($answer !== null && $answer !== false)
				|| $service->get('user') !== null
				|| $this->handler($sessionId)->get(['user']) !== null)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * RULE: a session this request started itself is not started twice: once
	 * its first write created the document, a write after another request
	 * ended it, the mark gone, is dropped as well.
	 * Falsify: leave the handler's "seen" flag as it was after a write that
	 * landed.
	 */
	public function aSessionThisRequestStartedDoesNotComeBackEither(): bool
	{
		$service = $this->service();
		$sessionId = $this->sessionId();
		$service->bindJson($sessionId);
		$service->set('cart', 1);
		$created = $this->handler($sessionId)->exists();
		
		$this->handler($sessionId)->destroy();
		$this->expireMark($sessionId);
		$service->set('cart', 2);
		
		return $created === true
			&& $this->handler($sessionId)->exists() === false
			&& $service->isRetired() === true;
	}
	
	/**
	 * RULE: a request that only reads learns that another request ended its
	 * id: within the mark's five minutes and, when the request had opened
	 * the session, after it. Every read route reads nothing then and turns
	 * isRetired() true.
	 * Falsify: answer the values in session_get without looking at the mark.
	 */
	public function aReadThatMeetsAnEndedIdSaysSo(): bool
	{
		$routes = [
			'get' => static fn(SessionService $service): mixed => $service->get('user'),
			'getMany' => static fn(SessionService $service): mixed => $service->getMany(['user', 'cart'])['user'],
			'has' => static fn(SessionService $service): mixed => $service->has('user') === true ? true : null,
			'magic' => static fn(SessionService $service): mixed => isset($service->user) === true ? true : null,
			'peek' => static fn(SessionService $service): mixed => is_int($service->level) === true ? true : null,
			'getLocked' => static function(SessionService $service): mixed
			{
				$user = $service->getLocked('user');
				$service->releaseLock('user');
				
				return $user;
			},
			'getJourney' => static fn(SessionService $service): mixed => $service->getJourney() !== [] ? true : null,
		];
		
		foreach([false, true] as $expired)
		{
			foreach($routes as $route)
			{
				[$service] = $this->openedThenEnded(expired: $expired);
				
				if($route($service) !== null
					|| $service->isRetired() === false)
				{
					return false;
				}
			}
		}
		
		return true;
	}
	
	/**
	 * RULE: an id with no document still starts a session at its first
	 * write: a new visitor's cookie id, a session that expired before the
	 * request came, an id that held a session the request removed itself.
	 * Such writes land, and nothing is taken for retired. The control for the
	 * rules above.
	 * Falsify: refuse a write in session_set whenever the document is missing.
	 */
	public function anIdWithNoDocumentStillStartsASession(): bool
	{
		$client = $this->connection->getClient();
		
		// a new visitor: the cookie names an id with nothing stored
		$visitor = $this->service();
		$visitorId = $this->sessionId();
		$visitor->bindJson($visitorId);
		$visitorRead = $visitor->get('user');
		$visitor->set('user', ['id' => 7]);
		$visitor->increment('count');
		
		// the session expired before the request came
		$expiredId = $this->sessionId();
		$this->handler($expiredId)->set(['user'], ['id' => 7]);
		$client->del(self::PREFIX . ':' . $expiredId);
		$expired = $this->service();
		$expired->bindJson($expiredId);
		$expiredRead = $expired->get('user');
		$expired->set('cart', 1);
		
		// the request empties its own session by the root and writes again
		$own = $this->service();
		$ownId = $this->sessionId();
		$own->bindJson($ownId);
		$own->set('user', ['id' => 7]);
		$own->remove('');
		$emptied = $this->handler($ownId)->exists();
		$own->set('cart', 1);
		
		return $visitorRead === null
			&& $visitor->isRetired() === false
			&& $this->handler($visitorId)->get(['user']) === ['id' => 7]
			&& $this->handler($visitorId)->get(['count']) === 1
			&& $expiredRead === null
			&& $expired->isRetired() === false
			&& $this->handler($expiredId)->get(['cart']) === 1
			&& $emptied === false
			&& $own->isRetired() === false
			&& $this->handler($ownId)->get(['cart']) === 1;
	}
	
	/**
	 * RULE: a handler bound to another id - a long-running process that
	 * serves one session after another - learns that id's document from its
	 * first call there, as it does for the first id: a write after that
	 * session was ended, the mark gone, is dropped.
	 * Falsify: keep the touch once per handler in open().
	 */
	public function aHandlerBoundToAnotherIdLearnsItsDocument(): bool
	{
		$firstId = $this->sessionId();
		$secondId = $this->sessionId();
		$this->handler($firstId)->set(['user'], ['id' => 1]);
		$this->handler($secondId)->set(['user'], ['id' => 2]);
		
		$worker = $this->handler($firstId);
		$worker->get(['user']);
		$worker->open($secondId);
		$missing = $worker->get(['nothing']);
		
		$this->handler($secondId)->destroy();
		$this->expireMark($secondId);
		$worker->set(['user'], ['id' => 2]);
		
		return $missing === null
			&& $this->handler($secondId)->exists() === false
			&& $worker->isRetired() === true;
	}
	
	/**
	 * RULE: a request that comes with an id another request ended before it
	 * - a logout, or an id change whose response never reached the browser -
	 * goes on on a fresh, empty id: the response's cookie carries it, its
	 * writes land there and isRetired() stays false, whether its first call
	 * reads, writes or appends; with the journey on, its record lands there
	 * too. Nothing leads to the id that replaced the ended one: the request
	 * reads none of that session and writes nothing into it, and the ended id
	 * stays as it was. The control: a request whose id is ended while it
	 * runs has its writes dropped and takes no new id.
	 * Falsify: leave the ended id bound in startJson().
	 */
	public function aRequestThatComesWithAnEndedIdGoesOnOnAFreshOne(): bool
	{
		$client = $this->connection->getClient();
		$firstCalls = [
			'get' => static fn(SessionService $service): mixed => $service->get('user'),
			'set' => static fn(SessionService $service): mixed => $service->set('csrf', 't'),
			'append' => static fn(SessionService $service): mixed => $service->append('recent', 7),
		];
		
		foreach(['logout', 'moved'] as $ending)
		{
			foreach($firstCalls as $first => $call)
			{
				foreach([false, true] as $journey)
				{
					$endedId = $this->sessionId();
					$this->handler($endedId)->set(['user'], ['id' => 42]);
					$movedId = null;
					if($ending === 'logout')
					{
						$this->handler($endedId)->destroy();
					}
					else
					{
						$movedId = $this->sessionId();
						$this->handler($endedId)->rename($movedId);
					}
					$mark = $client->get(self::PREFIX . ':' . $endedId . ':retired');
					
					$session = $journey === true
						? ['journey' => ['requests' => true]]
						: [];
					$service = $this->service(session: $session)->asHttp($endedId);
					$call($service);
					$service->set('csrf', 't');
					$freshId = (string)$service->getId();
					$this->ids[] = $freshId;
					$fresh = $this->handler($freshId);
					
					// the session the ended id moved to holds what it held and nothing more
					$movedKept = $movedId === null
						|| ($this->handler($movedId)->get(['user']) === ['id' => 42]
							&& $this->handler($movedId)->get(['csrf']) === null);
					
					if($freshId === $endedId
						|| $freshId === $movedId
						|| $service->cookies !== [$freshId]
						|| $service->isRetired() === true
						|| $service->get('user') !== null
						|| $fresh->get(['csrf']) !== 't'
						|| ($first === 'append' && $fresh->get(['recent']) !== [7])
						|| count($fresh->getJourney()) !== ($journey === true ? 1 : 0)
						|| $this->handler($endedId)->exists() === true
						|| $client->get(self::PREFIX . ':' . $endedId . ':retired') !== $mark
						|| $movedKept === false)
					{
						return false;
					}
				}
			}
		}
		
		// the control: the id ends while the request runs
		$runningId = $this->sessionId();
		$this->handler($runningId)->set(['user'], ['id' => 42]);
		$running = $this->service()->asHttp($runningId);
		$read = $running->get('user');
		$this->handler($runningId)->destroy();
		$running->set('csrf', 't');
		
		return $read === ['id' => 42]
			&& $running->getId() === $runningId
			&& $running->cookies === []
			&& $running->isRetired() === true
			&& $this->handler($runningId)->exists() === false;
	}
	
	/**
	 * RULE: a browser that never got the response of its login still holds
	 * the old cookie, and the login form it loads signs in on the first
	 * submit: the form's token lands on a fresh id, the submit comes with
	 * that id's cookie, finds the token and takes a new id for the sign-in.
	 * The session the lost response carried stays as it was.
	 * Falsify: leave the ended id bound in startJson().
	 */
	public function aLoginFormLoadedWithAnEndedCookieSignsInOnTheFirstTry(): bool
	{
		// the login whose response was lost moved the session to a new id
		$oldId = $this->sessionId();
		$this->handler($oldId)->set(['csrf'], 'first');
		$lostId = $this->sessionId();
		$this->handler($oldId)->rename($lostId);
		$this->handler($lostId)->set(['user'], ['id' => 42]);
		
		$form = $this->service()->asHttp($oldId);
		$form->set('csrf', 'second');
		$formId = (string)$form->getId();
		
		$submit = $this->service()->asHttp($formId);
		$token = $submit->get('csrf');
		$signedIn = $submit->regenerateId();
		$submit->set('user', ['id' => 7]);
		$signedInId = (string)$submit->getId();
		
		return $token === 'second'
			&& $form->cookies === [$formId]
			&& $signedIn === true
			&& $signedInId !== $formId
			&& $submit->cookies === [$signedInId]
			&& $this->handler($signedInId)->get(['user']) === ['id' => 7]
			&& $this->handler($lostId)->get(['user']) === ['id' => 42]
			&& $this->handler($lostId)->get(['csrf']) === 'first';
	}
	
	/**
	 * RULE: a request that comes with an ended id and only reads sends no
	 * cookie: it reads nothing, isRetired() stays false and the browser keeps
	 * the cookie it has. A poll the browser sent with the old cookie while
	 * the response of its login was on its way, and that came after the login
	 * moved the session, cannot put an empty id in place of the signed-in
	 * one. A request on that cookie that writes sends the fresh id's cookie
	 * with its first write.
	 * Falsify: send the fresh id's cookie in startJson(), not with the first
	 * write.
	 */
	public function aReadWithAnEndedCookieLeavesTheCookieAlone(): bool
	{
		// the login moved the session; its response, with the new id, is on its way
		$oldId = $this->sessionId();
		$this->handler($oldId)->set(['csrf'], 't');
		$signedInId = $this->sessionId();
		$this->handler($oldId)->rename($signedInId);
		$this->handler($signedInId)->set(['user'], ['id' => 42]);
		
		$poll = $this->service()->asHttp($oldId);
		$user = $poll->get('user');
		$token = $poll->has('csrf');
		
		$writer = $this->service()->asHttp($oldId);
		$read = $writer->get('user');
		$beforeTheWrite = $writer->cookies;
		$writer->set('seen', 1);
		$freshId = (string)$writer->getId();
		$this->ids[] = $freshId;
		
		return $user === null
			&& $token === false
			&& $poll->cookies === []
			&& $poll->isRetired() === false
			&& $read === null
			&& $beforeTheWrite === []
			&& $freshId !== $oldId
			&& $freshId !== $signedInId
			&& $writer->cookies === [$freshId]
			&& $this->handler($freshId)->get(['seen']) === 1
			&& $this->handler($signedInId)->get(['user']) === ['id' => 42]
			&& $this->handler($signedInId)->get(['seen']) === null;
	}
	
	/**
	 * RULE: a login that comes with an ended cookie reads nothing, takes a
	 * new id with regenerateId() and stores the user there: the response
	 * carries the new id's cookie alone, never the one of the fresh id the
	 * request was bound to before, which would put an empty id in its place.
	 * Falsify: keep the fresh id's cookie due in the handler's rename().
	 */
	public function aLoginThatComesWithAnEndedCookieSendsOnlyItsNewId(): bool
	{
		$oldId = $this->sessionId();
		$this->handler($oldId)->set(['user'], ['id' => 42]);
		$this->handler($oldId)->destroy();
		
		$login = $this->service()->asHttp($oldId);
		$token = $login->get('csrf');
		$signedIn = $login->regenerateId();
		$login->set('user', ['id' => 7]);
		$signedInId = (string)$login->getId();
		$this->ids[] = $signedInId;
		
		return $token === null
			&& $signedIn === true
			&& $signedInId !== $oldId
			&& $login->cookies === [$signedInId]
			&& $login->isRetired() === false
			&& $this->handler($signedInId)->get(['user']) === ['id' => 7];
	}
	
	/**
	 * RULE: a logout that comes with the old cookie of an id change still
	 * ends the session the old id moved to, within the mark's five minutes,
	 * as one from a request still on the old id does: the request goes on on
	 * a fresh id of its own, and the moved session's document is gone and its
	 * writes are dropped.
	 * Falsify: leave out the id this request came with in the handler's
	 * destroy().
	 */
	public function aLogoutWithAnEndedCookieEndsTheIdThatReplacedIt(): bool
	{
		$oldId = $this->sessionId();
		$this->handler($oldId)->set(['user'], ['id' => 42]);
		$movedId = $this->sessionId();
		$this->handler($oldId)->rename($movedId);
		
		$service = $this->service()->asHttp($oldId);
		$read = $service->get('user');
		$service->destroy();
		$freshId = (string)$service->getId();
		
		$moved = $this->handler($movedId);
		$moved->set(['b'], 2);
		
		return $read === null
			&& $freshId !== $oldId
			&& $freshId !== $movedId
			&& ($service->cookies[count($service->cookies) - 1] ?? null) === $freshId
			&& $moved->exists() === false
			&& $moved->isRetired() === true;
	}
	
	/**
	 * A logged-in session that a service opened by a read, then ended by
	 * another request; with $expired its retired mark is gone too, as after
	 * its five minutes: [the service, the id]
	 *
	 * @return array{0: SessionService, 1: string}
	 */
	protected function openedThenEnded(
		bool $expired,
	): array
	{
		$sessionId = $this->sessionId();
		$this->handler($sessionId)->set(['user'], ['id' => 42]);
		$this->handler($sessionId)->set(['level'], 3);
		$this->handler($sessionId)->appendJourney(['t' => 1]);
		
		$service = $this->service();
		$service->bindJson($sessionId);
		$service->get('cart');
		
		$this->handler($sessionId)->destroy();
		if($expired === true)
		{
			$this->expireMark($sessionId);
		}
		
		return [$service, $sessionId];
	}
	
	/**
	 * Deletes an id's retired mark, as its lifetime would
	 */
	protected function expireMark(
		string $sessionId,
	): void
	{
		$this->connection->getClient()
			->del(self::PREFIX . ':' . $sessionId . ':retired');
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
