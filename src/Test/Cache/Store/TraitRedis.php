<?php
declare(strict_types=1);

namespace Ovos\Test\Cache\Store;

use Ovos\Application;
use Ovos\ArrayObject;
use Ovos\Cache\MemoLock\Redis as RedisMemoLock;
use Ovos\Cache\Store\KeyValue\Redis as KeyValueRedis;
use Ovos\Container\ArrayObject as InjectArrayObject;
use Ovos\Container\Inject;
use Ovos\Cache\Store\KeyValue;
use Ovos\Service\Cache\Persistent;

use function array_merge;
use function count;
use function json_decode;
use function json_encode;

/**
 * TraitRedis
 *
 * @author Marcin Gil <mg@ovos.at>
 */
trait TraitRedis
{
	#[Inject(Application::CONTAINER_KEY_CONFIG)]
	#[InjectArrayObject('cache')]
	protected ArrayObject $cacheConfig;
	
	protected string $group = KeyValue::GROUP_TESTS;
	
	/**
	 * Builds a store on the persistent tier's connections; $storeOptions
	 * override single "store_options" entries of the configured tier (see
	 * storeConfig())
	 */
	protected function getStore(
		string $storeClass,
		array $storeOptions = [],
	): KeyValueRedis
	{
		/** @var KeyValueRedis $storeClass */
		return new $storeClass(...$this->storeArguments($storeOptions));
	}
	
	/**
	 * What getStore() builds a store with - for a test that builds a
	 * subclass of its own
	 *
	 * @return list<mixed>
	 */
	protected function storeArguments(
		array $storeOptions = [],
	): array
	{
		$persistent = $this->container
			->getClass(Persistent::class, parameters: [
				'config' => $this->cacheConfig,
			]);
		
		return [
			$persistent->getConnection(),
			$persistent->getQueueConnection(),
			$this->cacheConfig->prefix,
			$this->storeConfig($storeOptions),
			$this->group,
		];
	}
	
	/**
	 * The persistent tier's config, with $storeOptions merged into its
	 * "store_options" - on a deep copy, so the shared config is left as it is
	 */
	protected function storeConfig(
		array $storeOptions = [],
	): ArrayObject
	{
		if(count($storeOptions) === 0)
		{
			return $this->cacheConfig->persistent;
		}
		
		$config = new ArrayObject(
			json_decode(json_encode($this->cacheConfig->persistent), true),
		);
		$config->store_options = array_merge(
			$config->getArray('store_options'),
			$storeOptions,
		);
		
		return $config;
	}
	
	/**
	 * A store of $storeClass on the persistent tier whose client counts its
	 * round trips (CountingConnection) - for a probe of what a call sends
	 */
	protected function roundTripStore(
		string $storeClass,
		array $storeOptions = [],
	): KeyValueRedis
	{
		$arguments = $this->storeArguments($storeOptions);
		$arguments[0] = new CountingConnection($arguments[0]->getConfig());
		
		/** @var KeyValueRedis $storeClass */
		return new $storeClass(...$arguments);
	}
	
	protected function getMemoLock(): RedisMemoLock
	{
		$persistent = $this->container
			->getClass(Persistent::class, parameters: [
				'config' => $this->cacheConfig,
			]);
		
		return new RedisMemoLock(
			$persistent->getConnection(),
			$persistent->getQueueConnection(),
			$this->cacheConfig->prefix,
			$this->cacheConfig->persistent,
			$this,
		);
	}
}
