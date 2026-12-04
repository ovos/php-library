<?php
declare(strict_types=1);

namespace Tests\Session\StorableObjects;

/**
 * A class that is no Storable and that no file loads up front; it records
 * every instance it gets
 */
class LateRecorder
{
	/**
	 * @var string[]
	 */
	public static array $events = [];
	
	public function __construct()
	{
		static::$events[] = 'construct';
	}
	
	public function __wakeup(): void
	{
		static::$events[] = 'wakeup';
	}
	
	public function __destruct()
	{
		static::$events[] = 'destruct';
	}
}
