<?php
declare(strict_types=1);

namespace Ovos\Service;

use Ovos\Application;
use Ovos\ArrayObject;
use Ovos\Cache\MemoLock\Apcu as MemoLockApcu;
use Ovos\Cache\MemoLock\Redis as MemoLockRedis;
use Ovos\Cache\Store\KeyValue;
use Ovos\Cache\Store\Redisearch;
use Ovos\Container;
use Ovos\Exception\MissingException\MissingConfigException;
use Ovos\Service;
use Ovos\Service\Cache\Perishable;
use Ovos\Service\Cache\Persistent;
use Closure;

use function function_exists;

/**
 * Cache
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Cache extends Service
{
	public const string SYMBOL = 'cache';
	
	protected ArrayObject $config;
	
	protected ?Persistent $persistent = null;
	protected ?Perishable $perishable = null;
	
	public function __construct(
		ArrayObject $config,
	)
	{
		$this->config = $config;
	}
	
	public static function register(
		string $key,
		Container $container,
	): void
	{
		$class = static::class;
		
		$config = $container->get(Application::CONTAINER_KEY_CONFIG);
		if($config->cache === null)
		{
			throw new MissingConfigException('"cache" config section is missing.');
		}
		
		if($config->cache->enabled === false)
		{
			$class = Disabled::class;
		}
		
		$container->registerClass($key, $class, [
			'config' => $config->cache,
		]);
	}
	
	public function getPersistent(): Persistent
	{
		if($this->persistent === null)
		{
			$this->persistent = $this->container
				->getClass(Persistent::class, parameters: [
					'config' => $this->config,
				]);
		}
		
		return $this->persistent;
	}
	
	public function getPerishable(): Perishable
	{
		if($this->perishable === null)
		{
			$this->perishable = $this->container
				->getClass(Perishable::class, parameters: [
					'config' => $this->config,
				]);
		}
		
		return $this->perishable;
	}
	
	public function getStore(
		bool $persistent = true,
	): KeyValue
	{
		// the common base of every configurable store - an enumerated
		// union broke the first project using the RedisVersioned store
		$store = $persistent
			? $this->getPersistent()->getStore()
			: $this->getPerishable()->getStore();
		
		// a stale value's refresh (get(stale:)) runs once the client has its
		// response; a CLI or a worker has none to wait for - inline there
		if($store->getDeferrer() === null && $this->app->isInterfaceHttp())
		{
			$store->setDeferrer(fn(Closure $refresh) => $this->app->afterResponse($refresh));
		}
		
		// an invalidation whose index is not ready (RediSearch scans the
		// keyspace for a new one) finishes once the client has its response
		// - only where the client is released before that work: elsewhere
		// it would wait for it all the same, and the store waits its short
		// bound instead
		if($store instanceof Redisearch
			&& $store->getInvalidationDeferrer() === null
			&& $this->releasesClient())
		{
			$store->setInvalidationDeferrer(function(Closure $pass): void
			{
				// the wait for the scan would hold the session meanwhile, and
				// the visitor's next request with it
				$rest = function() use ($pass): void
				{
					try
					{
						$this->closeSession();
					}
					finally
					{
						$pass();
					}
				};
				// the callbacks after the response run already: one queued
				// now would not, and nobody waits any more
				if($this->app->isTerminating() === true)
				{
					$rest();
					
					return;
				}
				
				$this->app->afterResponse($rest);
			});
		}
		
		return $store;
	}
	
	/**
	 * Ends the request's session work (Session::close()): the native store
	 * writes the session back and gives up its lock, the json store releases
	 * the value locks it holds - before work that keeps the process long
	 * after its response. A request that never asked for the session
	 * service has none to close, and a session not started is left alone;
	 * what is written to a native session after this is not kept
	 */
	protected function closeSession(): void
	{
		// not built for this: its constructor sets up what a response
		// already sent can no longer take
		if($this->container->isResolved(Session::SYMBOL) === false)
		{
			return;
		}
		
		$session = $this->container->resolve(Session::SYMBOL);
		if($session instanceof Session)
		{
			$session->close();
		}
	}
	
	/**
	 * Whether the client gets its response before the callbacks of
	 * Application::afterResponse() run: an HTTP request under FastCGI
	 */
	protected function releasesClient(): bool
	{
		return $this->app->isInterfaceHttp()
			&& function_exists('fastcgi_finish_request');
	}
	
	public function getQueue(
		bool $persistent = true,
	): MemoLockApcu|MemoLockRedis
	{
		return $persistent
			? $this->getPersistent()->getQueue()
			: $this->getPerishable()->getQueue();
	}
}
