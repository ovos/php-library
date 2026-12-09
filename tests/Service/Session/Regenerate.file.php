<?php
declare(strict_types=1);

namespace Tests\Service\Session;

use Ovos\ArrayObject;
use Ovos\Request;
use Ovos\Service\Session as SessionService;
use Override;

use function json_encode;
use function session_destroy;
use function session_id;
use function session_status;
use function set_error_handler;

use const PHP_SESSION_ACTIVE;

/**
 * A php-handler session on an HTTP request, in a process of its own: PHP
 * starts no native session once anything was printed, and the test runner
 * has printed. Run by Tests\Service\Session::thePhpHandlerStartsTheSessionItMoves()
 * with two arguments, the autoloader and the save path. Moves the session
 * before anything used it, as a login by a remember-me token does, and
 * prints {"moved": bool, "active": bool, "id": bool, "warnings": string[]}
 *
 * @author Marcin Gil <mg@ovos.at>
 */

require $argv[1];

$warnings = [];
set_error_handler(static function(
	int $level,
	string $message,
) use (&$warnings): bool
{
	$warnings[] = $message;
	
	return true;
});

$config = new ArrayObject([
	'cookies' => ['prefix' => null],
	'session' => [
		'handler' => SessionService::HANDLER_PHP,
		'cookie_name' => 'session',
		'ini' => [
			'save_handler' => 'files',
			'save_path' => $argv[2],
		],
	],
]);

$session = new class($config) extends SessionService
{
	public function __construct(
		ArrayObject $config,
	)
	{
		parent::__construct($config);
		
		$this->request = new class extends Request
		{
			#[Override]
			public function isCli(): bool
			{
				return false;
			}
		};
	}
	
	/**
	 * The cookie policy comes from the application's Cookies service, which
	 * this process has none of; the start itself is what is tested
	 */
	#[Override]
	protected function initialize(): void
	{
		$this->initialized = true;
	}
};

$moved = $session->regenerateId();

echo json_encode([
	'moved' => $moved,
	'active' => session_status() === PHP_SESSION_ACTIVE,
	'id' => session_id() !== '',
	'warnings' => $warnings,
]);

if(session_status() === PHP_SESSION_ACTIVE)
{
	session_destroy();
}
