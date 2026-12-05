<?php
declare(strict_types=1);

namespace Ovos\Session\Redis;

use Ovos\ArrayObject;
use Ovos\Cache\MemoLock\Redis as MemoLock;
use Ovos\Connection\RedisCommon as Connection;
use Override;
use RedisClusterException;
use RedisException;
use SensitiveParameter;
use Throwable;

use function ini_get;
use function ini_set;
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
 * the debug log names the lock by its path, without a backtrace, the slow
 * log keeps a lock call's function and time only, and a failed call is
 * logged as a copy whose frames keep no arguments.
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
	 * The client raises its exception in its own frame, whose arguments hold
	 * the lock key and so the session id, and the frames above it hold the
	 * lock id: the log gets a copy of the same class, message and code made
	 * with no frame's arguments, without the original as previous. Any other
	 * throwable is logged as it is
	 */
	#[Override]
	protected function logFailure(
		#[SensitiveParameter]
		Throwable $throwable,
	): void
	{
		if(($throwable instanceof RedisException || $throwable instanceof RedisClusterException) === false)
		{
			parent::logFailure($throwable);
			
			return;
		}
		
		// a trace takes the arguments as this setting stands when it is made
		$ignoreArgs = ini_get('zend.exception_ignore_args');
		ini_set('zend.exception_ignore_args', '1');
		try
		{
			$copy = new ($throwable::class)($throwable->getMessage(), $throwable->getCode());
		}
		finally
		{
			ini_set('zend.exception_ignore_args', $ignoreArgs === false ? '0' : $ignoreArgs);
		}
		
		parent::logFailure($copy);
	}
	
	/**
	 * The lock by its path: the session lock of "basket.items", of the root,
	 * or only "a session lock" for an id of another shape
	 */
	#[Override]
	protected function describe(
		#[SensitiveParameter]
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
