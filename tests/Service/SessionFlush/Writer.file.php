<?php
declare(strict_types=1);

namespace Tests\Service\SessionFlush;

use function base64_decode;
use function ini_set;
use function session_id;
use function session_start;
use function session_write_close;
use function usleep;

/**
 * Tool for testing Session::flush() under the php handler: writes one
 * session through the phpredis save handler, as a request does
 *
 * Launched by tests/Service/SessionFlush.php with three CLI arguments: the
 * save path (base64), the session id and how long the session stays open
 * in milliseconds. Above 0 the save handler's locking is on, so its lock key
 * exists while the session is open.
 */

[, $savePath, $sessionId, $holdMs] = $argv + [3 => '0'];
$hold = (int)$holdMs;

ini_set('session.save_handler', 'redis');
ini_set('session.save_path', (string)base64_decode($savePath, true));

// the command line sends no cookie and takes the given id as it is
ini_set('session.use_cookies', '0');
ini_set('session.use_strict_mode', '0');

if($hold > 0)
{
	ini_set('redis.session.locking_enabled', '1');
	ini_set('redis.session.lock_expire', '30');
}

session_id($sessionId);
if(session_start() === false)
{
	exit(1);
}

$_SESSION['written'] = true;
usleep($hold * 1000);

exit(session_write_close() === true ? 0 : 1);
