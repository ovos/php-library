<?php
declare(strict_types=1);

namespace Ovos\Test\Cache\Store\MemoLock;

use Ovos\Cache\MemoLock\Redis as RedisMemoLock;
use Override;

/**
 * Woken
 *
 * A Redis MemoLock whose first waits end at once and say a lock went, as
 * when a holder let go and another waiter took the lock first. More of
 * them than the lock has wait attempts; the waits after are real
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Woken extends RedisMemoLock
{
	public const int WAKES = 5;
	
	public int $wakes = 0;
	
	#[Override]
	protected function awaitRelease(
		array $lockKeys,
		float|int $waitMs,
	): bool
	{
		if($this->wakes < self::WAKES)
		{
			$this->wakes++;
			
			return true;
		}
		
		return parent::awaitRelease($lockKeys, $waitMs);
	}
}
