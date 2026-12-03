<?php
declare(strict_types=1);

namespace Tests\Service;

use Ovos\Application;
use Ovos\Cache\Store\KeyValue;
use Ovos\Cache\Store\Redis as StoreRedis;
use Ovos\Cache\Store\Redisearch;
use Ovos\Cache\Store\RedisVersioned;
use Ovos\Exception\InvalidException\InvalidConfigException;
use Ovos\Service\Cache as CacheService;
use Ovos\Service\Cache\Persistent;
use Ovos\Test;
use Ovos\Test\Exception\SkipException;
use Override;
use ReflectionMethod;
use ReflectionProperty;

use function array_filter;
use function array_slice;
use function array_values;
use function count;
use function in_array;

/**
 * Cache
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Cache extends Test
{
	/**
	 * RULE: a bare store name is one of the library's stores - "Redis" is
	 * Ovos\Cache\Store\Redis, never phpredis' own \Redis - and a name with a
	 * namespace separator is that class, with or without the leading backslash
	 */
	public function aStoreIsNamedBareOrByItsClass(): bool
	{
		return Persistent::storeClass('Redis') === StoreRedis::class
			&& Persistent::storeClass('RedisVersioned') === RedisVersioned::class
			&& Persistent::storeClass('\Ovos\Cache\Store\Redisearch') === Redisearch::class
			&& Persistent::storeClass('Ovos\Cache\Store\Redisearch') === Redisearch::class;
	}
	
	/**
	 * RULE: a name that is no store is refused with the configuration's own
	 * exception before anything is built - a class that does not exist, an
	 * abstract one (KeyValue), one that is no KeyValue store (phpredis' \Redis,
	 * \ArrayObject)
	 */
	public function aNameThatIsNoStoreIsRefused(): bool
	{
		foreach(['Nope', '\Nope\Missing', 'KeyValue', '\Redis', '\ArrayObject'] as $name)
		{
			try
			{
				Persistent::storeClass($name);
				
				return false;
			}
			catch(InvalidConfigException)
			{
				// refused, as it should be
			}
		}
		
		return true;
	}
	
	/**
	 * RULE: every store answers collectGarbage(), not only the Redis ones -
	 * the cache maintenance cron calls it on whatever store the persistent
	 * tier is configured to - and the default answers true, nothing to collect
	 */
	public function everyStoreCanBeAskedToCollectGarbage(): bool
	{
		$method = new ReflectionMethod(KeyValue::class, 'collectGarbage');
		
		return $method->getDeclaringClass()->getName() === KeyValue::class
			&& $method->isAbstract() === false;
	}
	
	/**
	 * RULE: a stale value's refresh (get(stale:)) waits for the response over
	 * HTTP - the service hands its store Application::afterResponse() - and
	 * runs inline in a CLI, whose shutdown a worker may not reach for hours
	 */
	public function aRefreshWaitsForTheResponseOverHttpOnly(): bool
	{
		$app = Application::$instance;
		$cache = $app?->getServices()->cache;
		if($cache instanceof CacheService === false)
		{
			throw new SkipException('the cache service is not enabled');
		}
		
		$store = $cache->getStore();
		$deferrer = $store->getDeferrer();
		$interface = $app->getInterface();
		$queue = new ReflectionProperty(Application::class, 'afterResponse');
		$ran = false;
		$refresh = function() use (&$ran): void
		{
			$ran = true;
		};
		
		try
		{
			$store->setDeferrer(null);
			$app->setInterface(Application::INT_CLI);
			$inline = $cache->getStore()->getDeferrer() === null;
			
			$app->setInterface(Application::INT_HTTP);
			$deferred = $cache->getStore()->getDeferrer();
			$deferred?->__invoke($refresh);
			$queued = in_array($refresh, $queue->getValue($app), true);
			
			return $inline
				&& $deferred !== null
				&& $queued
				&& $ran === false;
		}
		finally
		{
			$queue->setValue($app, array_values(array_filter(
				$queue->getValue($app),
				fn($callback) => $callback !== $refresh,
			)));
			$app->setInterface($interface);
			$store->setDeferrer($deferrer);
		}
	}
	
	/**
	 * RULE: an invalidation of the Redisearch store that meets an index not
	 * ready finishes after the response only where the client is released
	 * before that work (HTTP under FastCGI): the service hands the store its
	 * deferrer there and nowhere else. The deferrer queues the work for
	 * Application::afterResponse() - and runs it at once when the request is
	 * being wound up, as a callback queued then is not called any more.
	 * Either way the session is closed first: the wait for a scan would hold
	 * it, and the visitor's next request with it
	 */
	public function anInvalidationWaitsForTheResponseWhereTheClientIsReleased(): bool
	{
		$app = Application::$instance;
		$cache = $app?->getServices()->cache;
		if($cache instanceof CacheService === false)
		{
			throw new SkipException('the cache service is not enabled');
		}
		
		$tier = $cache->getPersistent();
		$store = new Redisearch(
			$tier->getConnection(),
			$tier->getQueueConnection(),
			$tier->getConfig()->prefix,
			$tier->getConfig()->persistent,
		);
		$persistent = new class($tier->getConfig()) extends Persistent
		{
			public function give(
				KeyValue $store,
			): static
			{
				$this->store = $store;
				
				return $this;
			}
		};
		$service = new class($tier->getConfig()) extends CacheService
		{
			public bool $releases = false;
			
			/** what ran, in its order */
			public array $ran = [];
			
			public function with(
				Application $app,
				Persistent $persistent,
			): static
			{
				$this->app = $app;
				$this->persistent = $persistent;
				
				return $this;
			}
			
			#[Override]
			protected function closeSession(): void
			{
				$this->ran[] = 'session closed';
			}
			
			#[Override]
			protected function releasesClient(): bool
			{
				return $this->releases;
			}
			
			public function releasesClientByItself(): bool
			{
				return parent::releasesClient();
			}
		};
		$service->with($app, $persistent->give($store));
		
		$interface = $app->getInterface();
		$queue = new ReflectionProperty(Application::class, 'afterResponse');
		$finished = new ReflectionProperty(Application::class, 'terminating');
		$wasFinished = $finished->getValue($app);
		$pass = function() use ($service): void
		{
			$service->ran[] = 'rest';
		};
		$before = $queue->getValue($app);
		
		try
		{
			$app->setInterface(Application::INT_CLI);
			$cli = $service->releasesClientByItself() === false;
			
			$app->setInterface(Application::INT_HTTP);
			$finished->setValue($app, false);
			$inline = $service->getStore()->getInvalidationDeferrer() === null;
			
			$service->releases = true;
			$deferrer = $service->getStore()->getInvalidationDeferrer();
			$deferrer?->__invoke($pass);
			$added = array_slice($queue->getValue($app), count($before));
			$queued = count($added) === 1
				&& $service->ran === [];
			$queue->setValue($app, $before);
			// what the application calls after the response
			($added[0] ?? null)?->__invoke();
			$later = $service->ran === ['session closed', 'rest'];
			
			$service->ran = [];
			$finished->setValue($app, true);
			$deferrer?->__invoke($pass);
			$atOnce = $service->ran === ['session closed', 'rest']
				&& $queue->getValue($app) === $before;
			
			return $cli
				&& $inline
				&& $deferrer !== null
				&& $queued
				&& $later
				&& $atOnce;
		}
		finally
		{
			$queue->setValue($app, $before);
			$finished->setValue($app, $wasFinished);
			$app->setInterface($interface);
		}
	}
}
