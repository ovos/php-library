<?php
declare(strict_types=1);

namespace Tests\Cache\MemoLock\Redis;

use Ovos\Application;
use Ovos\ArrayObject;
use Ovos\Cache\MemoLock\Redis as RedisMemoLock;
use Ovos\Container\Inject;
use Ovos\Controller;
use Ovos\Test\Cache\Store\TraitRedis;
use Redis as RedisClient;

use function Ovos\container;

use function define;
use function dirname;
use function hash;
use function is_dir;
use function usleep;

use const DIRECTORY_SEPARATOR;

/**
 * Tool for testing MemoLock's waiters across processes
 *
 * Launched by tests/Cache/MemoLock/Redis.php with two CLI arguments: a mode
 * and a lock id. Every mode takes the lock (5 s), raises the id's "flag" key
 * and waits until a waiter listens on the lock's release channel.
 *
 * - "noisy": publish five stray messages on the release channel, 50ms
 *   apart, keep the lock one more second, store "held" in the id's "value"
 *   key, then release the lock
 * - "twice": delete the lock and publish on its channel twice, in one
 *   transaction - a release followed at once by another message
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

class Holder extends Controller\Cli
{
	use TraitRedis;
	
	public const int LOCK_TTL_MS = 5000;
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	public function run(): void
	{
		$mode = $_SERVER['argv'][1] ?? null;
		$id = $_SERVER['argv'][2] ?? null;
		if($mode === null || $id === null)
		{
			return;
		}
		
		$this->config->system->profilers->enabled = false;
		
		$memoLock = $this->getMemoLock();
		if(($client = $memoLock->getClient()) === null
			|| $memoLock->tryLock($id, self::LOCK_TTL_MS) === false)
		{
			return;
		}
		
		$prefixer = $memoLock->getPrefixer();
		// the documented channel: a hash of the lock's prefixed id
		$channel = 'memolock:' . hash('sha256', $prefixer->prefix(RedisMemoLock::TYPE_CHANNEL, $id));
		
		$client->set($prefixer->prefix('flag', $id), '1', ['EX' => 30]);
		$this->waitForListener($client, $channel);
		
		if($mode === 'twice')
		{
			$client->multi();
			$client->del($prefixer->prefix(RedisMemoLock::TYPE_LOCK, $id));
			$client->publish($channel, '1');
			$client->publish($channel, '1');
			$client->exec();
			
			return;
		}
		
		for($stray = 0; $stray < 5; $stray++)
		{
			$client->publish($channel, 'stray');
			usleep(50000);
		}
		usleep(1000000);
		
		$client->set($prefixer->prefix('value', $id), 'held', ['EX' => 30]);
		$memoLock->releaseActiveLock($id);
	}
	
	/**
	 * Waits until a client listens on the channel, at most three seconds
	 */
	protected function waitForListener(
		RedisClient $client,
		string $channel,
	): void
	{
		for($attempt = 0; $attempt < 300; $attempt++)
		{
			// [channel, subscriber count]
			$subscribers = $client->rawCommand('PUBSUB', 'NUMSUB', $channel);
			if((int)($subscribers[1] ?? 0) > 0)
			{
				return;
			}
			usleep(10000);
		}
	}
}

$application = container()
	->getClass(Application::class); // register config before injecting
$holder = $application->getContainer()
	->injectClass(Holder::class);
$holder->run();
