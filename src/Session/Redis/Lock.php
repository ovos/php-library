<?php
declare(strict_types=1);

namespace Ovos\Session\Redis;

use Ovos\ArrayObject;
use Ovos\Cache\MemoLock\Redis as MemoLock;
use Ovos\Connection\RedisCommon as Connection;
use Override;

use function preg_match;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Lock
 *
 * The value locks of the json session. A lock id holds the session id (see
 * Store::lockId()), and a session id is as good as the sign-in it carries:
 * the debug log names the lock by its path, without a backtrace, and the
 * slow log keeps a lock call's function and time only.
 */
class Lock extends MemoLock
{
	/**
	 * The rest of a lock id after the store's prefix: the session id, then
	 * the path when the lock is not the root's
	 */
	protected const string ID_PATTERN = '/^[a-f0-9]{32}(?::(.*))?\z/s';
	
	public function __construct(
		Connection $connection,
		Connection $queueConnection,
		?string $prefix = null,
		?ArrayObject $config = null,
		?object $context = null,
	)
	{
		parent::__construct(
			$connection,
			$queueConnection,
			$prefix,
			$config,
			$context,
		);
		
		// the keys name the session id
		$this->functions->setSlowLogArguments(false);
	}
	
	/**
	 * A backtrace would show the session id among the arguments
	 */
	#[Override]
	public function debug(
		string $message,
		bool $trace = false,
		bool $timeout = false,
	): static
	{
		return parent::debug($message, false, $timeout);
	}
	
	/**
	 * The lock by its path: the session lock of "basket.items", of the root,
	 * or only "a session lock" for an id of another shape
	 */
	#[Override]
	protected function describe(
		string $id,
	): string
	{
		// the prefix with its separator, '' without a prefix
		$prefix = $this->prefixer->prefix('');
		if(str_starts_with($id, $prefix) === false
			|| preg_match(self::ID_PATTERN, substr($id, strlen($prefix)), $match) !== 1)
		{
			return 'a session lock';
		}
		
		return isset($match[1]) === true
			? sprintf('the session lock of "%s"', $match[1])
			: 'the session lock of the root';
	}
}
