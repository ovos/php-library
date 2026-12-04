<?php
declare(strict_types=1);

namespace Tests\Session\Handler\RedisJson;

use Ovos\Application;
use Ovos\ArrayObject;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Session\Handler\RedisJson;
use Redis as RedisClient;
use RedisException;

use function Ovos\container;

use function define;
use function dirname;
use function hash;
use function is_dir;
use function usleep;

use const DIRECTORY_SEPARATOR;

/**
 * Tool for testing the json session handler across processes
 *
 * Launched by tests/Session/Handler/RedisJson.php (see Parallel::run and
 * proc_open there) with two CLI arguments: a mode and a session id.
 *
 * - "writer": lock the "v" value, raise a flag key, keep the lock for
 *   700ms, raise a "releasing" key, then write "new" (which releases the
 *   lock and notifies)
 * - "parent": the same with a lock on "basket", writing
 *   {"products": ["new"]} there
 * - "root": the same with a lock on the whole session, writing
 *   {"basket": {"products": ["new"]}} as the document
 * - "blind": write "late" to "v" without a lock, then store in a
 *   "reported" key whether the handler reports a refusal by the mark
 * - "blind-remove", "blind-increment", "blind-append": the same with
 *   remove(), increment() or append() on "v"
 * - "increment": increment the "counter" value 20 times
 * - "first": lock the "a" value, raise a "flag-first" key, keep the lock
 *   for 600ms, then write "new"
 * - "second": the same on the "b" value with a "flag-second" key, keeping
 *   the lock for 2500ms
 * - "noisy": lock the "v" value, raise the flag key, wait until a request
 *   listens on the lock's release channel, publish five stray messages on
 *   it 50ms apart, keep the lock one more second, raise the "releasing"
 *   key, then write "new"
 * - "listen": listen to every channel and push the name of each channel
 *   a message comes on into a "heard" list, until a message on the
 *   "stop" channel (or ten quiet seconds)
 *
 * @author Marcin Gil <mg@ovos.at>
 */

// define base dir
define('BASE_DIR', dirname(__DIR__, 7) . DIRECTORY_SEPARATOR);

// include bootstrap initialization
require_once BASE_DIR . 'init.php';

// define custom configs dir for cases where the tests are not run
// within the application, but, for example, in the CI
if(is_dir(Application::CONFIGS_DIR) === false)
{
	define('CONFIGS_DIR', BASE_DIR);
}

class Client
{
	public const string PREFIX = 'tests:sessions';
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	public function run(): void
	{
		$mode = $_SERVER['argv'][1] ?? null;
		$sessionId = $_SERVER['argv'][2] ?? null;
		if($mode === null || $sessionId === null)
		{
			return;
		}
		
		$this->config->system->profilers->enabled = false;
		
		$connectionConfig = $this->config
			->getPath(['connections', 'redis']);
		$connection = new Connection($connectionConfig);
		if($connection->connect() === false)
		{
			return;
		}
		$queueConnection = new Connection($connectionConfig);
		
		// the lock ttl must match tests/Session/Handler/RedisJson.php
		$session = new RedisJson(
			$connection,
			$queueConnection,
			self::PREFIX,
			new ArrayObject([
				'lifetime' => 60,
				'lock' => [
					'enabled' => true,
					'lock_ttl_ms' => 3000,
					'wait_attempts' => 3,
				],
			]),
		);
		$session->open($sessionId);
		
		match($mode)
		{
			'writer' => $this->write($session, $connection, ['v'], 'new'),
			'parent' => $this->write($session, $connection, ['basket'],
				['products' => ['new']]),
			'root' => $this->write($session, $connection, [],
				['basket' => ['products' => ['new']]]),
			'blind' => $this->blind($session, $connection, 'set'),
			'blind-remove' => $this->blind($session, $connection, 'remove'),
			'blind-increment' => $this->blind($session, $connection, 'increment'),
			'blind-append' => $this->blind($session, $connection, 'append'),
			'increment' => $this->increment($session),
			'first' => $this->hold($session, $connection, ['a'], 'first', 600),
			'second' => $this->hold($session, $connection, ['b'], 'second', 2500),
			'noisy' => $this->noisy($session, $connection),
			'listen' => $this->listen($connectionConfig, $connection, $sessionId),
			default => null,
		};
	}
	
	protected function listen(
		ArrayObject $connectionConfig,
		Connection $connection,
		string $sessionId,
	): void
	{
		// a listening client sends no commands: the names go through another one
		$recorder = new Connection($connectionConfig);
		$heardKey = self::PREFIX . ':heard:' . $sessionId;
		$stopChannel = self::PREFIX . ':stop:' . $sessionId;
		
		$listener = $connection->getClient();
		$listener->setOption(RedisClient::OPT_READ_TIMEOUT, 10);
		
		try
		{
			$listener->psubscribe(['*'],
				static function(RedisClient $client, string $pattern, string $channel) use ($recorder, $heardKey, $stopChannel): void
				{
					$recorder->getClient()->rPush($heardKey, $channel);
					
					if($channel === $stopChannel)
					{
						$client->punsubscribe(['*']);
					}
				});
		}
		catch(RedisException)
		{
			// ten quiet seconds: the test is gone
		}
	}
	
	protected function write(
		RedisJson $session,
		Connection $connection,
		array $path,
		mixed $value,
	): void
	{
		$session->getLocked($path);
		
		// signal the parent test that the lock is held
		$connection->getClient()->set(
			self::PREFIX . ':flag:' . $session->getSessionId(),
			'1',
			['EX' => 30],
		);
		
		// keep readers waiting, then write - set() releases and notifies
		usleep(700000);
		
		// raised before the release: a request that waited for it finds
		// the key once its wait is over
		$connection->getClient()->set(
			self::PREFIX . ':releasing:' . $session->getSessionId(),
			'1',
			['EX' => 30],
		);
		$session->set($path, $value);
	}
	
	protected function blind(
		RedisJson $session,
		Connection $connection,
		string $write,
	): void
	{
		match($write)
		{
			'remove' => $session->remove(['v']),
			'increment' => $session->increment(['v']),
			'append' => $session->append(['v'], 'late'),
			default => $session->set(['v'], 'late'),
		};
		
		$connection->getClient()->set(
			self::PREFIX . ':reported:' . $session->getSessionId(),
			$session->isRetired() === true ? '1' : '0',
			['EX' => 30],
		);
	}
	
	protected function increment(
		RedisJson $session,
	): void
	{
		for($i = 0; $i < 20; $i++)
		{
			$session->increment(['counter']);
		}
	}
	
	protected function hold(
		RedisJson $session,
		Connection $connection,
		array $path,
		string $name,
		int $holdMs,
	): void
	{
		$session->getLocked($path);
		
		$connection->getClient()->set(
			self::PREFIX . ':flag-' . $name . ':' . $session->getSessionId(),
			'1',
			['EX' => 30],
		);
		
		usleep($holdMs * 1000);
		
		$session->set($path, 'new');
	}
	
	protected function noisy(
		RedisJson $session,
		Connection $connection,
	): void
	{
		$session->getLocked(['v']);
		
		$client = $connection->getClient();
		$client->set(
			self::PREFIX . ':flag:' . $session->getSessionId(),
			'1',
			['EX' => 30],
		);
		
		// the documented channel: a hash of the lock's prefixed id
		$channel = 'memolock:' . hash('sha256',
			self::PREFIX . ':' . $session->getSessionId() . ':v:channel');
		for($attempt = 0; $attempt < 300; $attempt++)
		{
			// [channel, subscriber count]
			$subscribers = $client->rawCommand('PUBSUB', 'NUMSUB', $channel);
			if((int)($subscribers[1] ?? 0) > 0)
			{
				break;
			}
			usleep(10000);
		}
		
		for($stray = 0; $stray < 5; $stray++)
		{
			$client->publish($channel, 'stray');
			usleep(50000);
		}
		usleep(1000000);
		
		$client->set(
			self::PREFIX . ':releasing:' . $session->getSessionId(),
			'1',
			['EX' => 30],
		);
		$session->set(['v'], 'new');
	}
}

$application = container()
	->getClass(Application::class); // register config before injecting
$client = $application->getContainer()
	->injectClass(Client::class);
$client->run();
