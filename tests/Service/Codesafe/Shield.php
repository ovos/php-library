<?php
declare(strict_types=1);

namespace Tests\Service\Codesafe;

use Ovos\Application;
use Ovos\ArrayObject;
use Ovos\Client;
use Ovos\Codesafe\Shield\Facts;
use Ovos\Codesafe\Shield\Hold;
use Ovos\Codesafe\Shield\Kernel;
use Ovos\Codesafe\Shield\Platform;
use Ovos\Codesafe\Shield\Ruleset;
use Ovos\Codesafe\Shield\Verdict;
use Ovos\Codesafe\Shield\Wordpress;
use Ovos\Container;
use Ovos\Controller;
use Ovos\Plugins\Codesafe\Shield as Plugin;
use Ovos\Response;
use Ovos\Response\Html;
use Ovos\Service\Codesafe\Shield as Subject;
use Ovos\Service\Logger;
use Ovos\Test;
use Ovos\Test\Internal;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use function Ovos\container;
use function apcu_enabled;
use function array_fill;
use function array_filter;
use function array_map;
use function array_unique;
use function class_exists;
use function count;
use function dechex;
use function fclose;
use function fgets;
use function function_exists;
use function implode;
use function in_array;
use function intdiv;
use function is_file;
use function json_decode;
use function ksort;
use function ord;
use function preg_match;
use function preg_match_all;
use function proc_close;
use function proc_open;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function time;
use function uniqid;
use function unlink;

use const PHP_BINARY;

// the vendored kernel: guarded like every require of it, so a suite that
// already holds a copy (the console's own) does not declare it twice
if(class_exists(Kernel::class, false) === false)
{
	require_once __DIR__ . '/../../../src/Codesafe/Shield/Kernel.php';
}

/**
 * The Shield adapter (Ovos\Service\Codesafe\Shield) and its controller
 * plugin: what switches it on, how the three consent keys read, where the
 * store lives per install, and the verdict path from a request to the
 * Sender's security channel and to the 403 — over an injected transport
 * and a temp-dir store, no network and no application.
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Shield extends Test
{
	/** a JWT, a UUID, a hash and a generated key, as a path carries them */
	protected const array TOKENS = [
		'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dBjftJeZ4CVPmB92K27uhbUJU1p1r_wW1gFWFOEjXk',
		'3f2504e0-4f89-11d3-9a0c-0305e82c3301',
		'9a7da2719ac2b3c12f911ef821fcfcbfc317914b',
		'NCK4HYFTDw11vpCJTGU1FRXmGvAXFcYd',
	];
	
	/** @var list<string> */
	protected array $paths = [];
	
	/** @var list<array{0: string, 1: string, 2: array}> */
	protected array $reports = [];
	
	#[Internal]
	public function deconstruct(): void
	{
		foreach($this->paths as $path)
		{
			// a failed pull leaves its time beside the store (`<file>.failed`): a rerun within Kernel::RETRY would pull nothing
			foreach([$path, $path . '.failed'] as $file)
			{
				if(is_file($file))
				{
					unlink($file);
				}
			}
		}
	}
	
	protected function dir(): string
	{
		return sys_get_temp_dir();
	}
	
	protected function config(
		array $shield = ['detect' => true],
		array $over = [],
	): ArrayObject
	{
		return new ArrayObject($over + [
			'enabled' => true,
			'url' => 'https://console.invalid',
			'key' => 'test-key',
			'shield' => new ArrayObject($shield + ['dir' => $this->dir()]),
		]);
	}
	
	protected function subject(
		array $shield = ['detect' => true],
		string $prefix = 'install-a',
		int $status = 304,
		array $over = [],
	): Subject
	{
		$subject = new Subject($this->config($shield, $over), $prefix,
			static fn(): array => ['status' => $status, 'headers' => [], 'body' => ''],
			function(string $kind, string $message, array $extra): void
			{
				$this->reports[] = [$kind, $message, $extra];
			});
		$this->paths[] = $subject->file();
		
		return $subject;
	}
	
	protected function rule(
		int $id,
		string $field,
		string $op,
		string $value,
		string $mode = Ruleset::MODE_OBSERVE,
	): array
	{
		return ['id' => $id, 'origin' => 'manual', 'finding' => '', 'cve' => '', 'field' => $field, 'op' => $op, 'value' => $value, 'ci' => true, 'mode' => $mode, 'expires_at' => null];
	}
	
	/**
	 * RULE: without an injected transport the adapter hands the kernel the
	 * framework's stream client, in the kernel's contract — a host that does
	 * not answer is `status 0` with nothing thrown (best-effort), and the
	 * headers come back as the kernel reads them: lowercase names, the last
	 * hop's values, the status lines dropped. Falsify: keep the kernel's
	 * curl as the default — a host without ext-curl and with allow_url_fopen
	 * off pulls nothing and nobody is told why.
	 */
	public function theFrameworksStreamClientIsTheDefaultTransport(): bool
	{
		$subject = new Subject($this->config(['detect' => true]), 'install-t');
		$this->paths[] = $subject->file();
		$unreachable = $subject->transport('https://console.invalid/api/v1/shield', ['X-Console-Key: k'], 300);
		$headers = Subject::headersOf(['wrapper_data' => ['HTTP/1.1 302 Found', 'Location: /elsewhere', 'HTTP/1.1 200 OK',
			'X-Shield-Sha256: abc123', 'Content-Type: application/json', 'not a header line']]);
		
		return $unreachable === ['status' => 0, 'headers' => [], 'body' => '']
			&& $headers === ['x-shield-sha256' => 'abc123', 'content-type' => 'application/json']
			&& Subject::headersOf(null) === []
			// the pull through the default transport on an unreachable console: failed, nothing thrown, the rules kept
			&& $subject->pull() === Kernel::PULL_FAILED;
	}
	
	/**
	 * RULE: the default transport says where it connected: the address of
	 * the stream's own connection, which the kernel keeps for a held
	 * request's question, so no name is resolved for it. A request that
	 * reached nothing says none. Falsify: say no address — with the hold on
	 * an app on the framework's transport never asks codesafe.
	 */
	public function theDefaultTransportSaysWhereItConnected(): bool
	{
		$subject = new Subject($this->config(['detect' => true]), 'install-a');
		$this->paths[] = $subject->file();
		// a server in a process of its own: it prints its port and answers one request
		$code = '$server = stream_socket_server("tcp://127.0.0.1:0");'
			. ' echo substr(strrchr(stream_socket_get_name($server, false), ":"), 1), "\n";'
			. ' $peer = stream_socket_accept($server, 20); $head = "";'
			. ' while(str_contains($head, "\r\n\r\n") === false) { $piece = fread($peer, 2048); if($piece === "" || $piece === false) { break; } $head.= $piece; }'
			. ' fwrite($peer, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok"); fclose($peer);';
		$server = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
		if($server === false)
		{
			return false;
		}
		try
		{
			$port = (int)fgets($pipes[1]);
			$reached = $subject->transport('http://127.0.0.1:' . $port . '/api/v1/shield', ['X-Console-Key: k'], 5000);
			// the server answered its one request: the next reaches nothing
			$after = $subject->transport('http://127.0.0.1:' . $port . '/api/v1/shield', ['X-Console-Key: k'], 1000);
		}
		finally
		{
			foreach($pipes as $pipe)
			{
				fclose($pipe);
			}
			proc_close($server);
		}
		
		return $reached === ['status' => 200, 'headers' => ['content-length' => '2', 'connection' => 'close'], 'body' => 'ok', 'address' => '127.0.0.1']
			&& $after === ['status' => 0, 'headers' => [], 'body' => ''];
	}
	
	/**
	 * RULE: the shield runs only with the Sender's direct transport (console
	 * enabled, url, key) AND `shield.detect` not switched off AND
	 * `shield.kill` off; an absent `shield` block is ON (codesafe
	 * docs/plans/shield-auto-deploy.md D8: no site waits for someone to opt
	 * in). Falsify: read detect as an opt-in again — every php-library app
	 * stays unprotected until someone edits its environments.yml.
	 */
	public function theShieldNeedsTheTransportDetectAndNoKill(): bool
	{
		$enabled = fn(array $shield, array $over = []): bool => (new Subject($this->config($shield, $over)))->isEnabled();
		
		return $enabled(['detect' => true])
			&& $enabled(['detect' => true, 'enforce' => true])
			&& $enabled(['detect' => false]) === false
			&& $enabled([])
			&& $enabled(['detect' => true, 'kill' => true]) === false
			&& $enabled(['enforce' => true])
			&& $enabled(['detect' => false, 'enforce' => true]) === false
			&& $enabled(['detect' => true], ['enabled' => false]) === false
			&& $enabled(['detect' => true], ['url' => '']) === false
			&& $enabled(['detect' => true], ['key' => '']) === false
			&& (new Subject(new ArrayObject(['enabled' => true, 'url' => 'https://console.invalid', 'key' => 'k'])))->isEnabled()
			&& (new Subject(null))->isEnabled() === false;
	}
	
	/**
	 * RULE: consent reads the three keys as booleans and nothing else (a
	 * string "yes" is not consent), detect and enforce on when absent and
	 * kill off; the APCu prefix sits beneath the
	 * install's cache prefix like the rollups'; the durable file is named
	 * by the install and the key, so two installs — or one install with two
	 * keys — never share it, and `shield.dir` decides where it lives.
	 * Falsify: name the file `shield.json` alone — two sites on one box read
	 * each other's rules.
	 */
	public function consentReadsTheThreeSwitchesAndTheStoreIsPerInstall(): bool
	{
		$consent = (new Subject($this->config(['detect' => true, 'enforce' => true, 'kill' => false])))->consent();
		$loose = (new Subject($this->config(['detect' => 'yes', 'enforce' => 1])))->consent();
		$none = (new Subject(new ArrayObject(['enabled' => true])))->consent();
		$a = new Subject($this->config(), 'install-a');
		$b = new Subject($this->config(), 'install-b');
		$otherKey = new Subject($this->config([], ['key' => 'other-key']), 'install-a');
		$elsewhere = new Subject($this->config(['dir' => $this->dir() . '/elsewhere']), 'install-a');
		
		return $consent->detect && $consent->enforce && $consent->kill === false && $consent->active() && $consent->blocks()
			&& $loose->detect === false && $loose->enforce === false
			&& $none->detect && $none->enforce && $none->kill === false
			&& str_starts_with($a->keyPrefix(), 'install-a') && str_contains($a->keyPrefix(), Subject::PREFIX)
			&& $a->keyPrefix() !== $b->keyPrefix()
			&& $a->file() !== $b->file() && $a->file() !== $otherKey->file()
			&& str_starts_with($a->file(), $this->dir()) && str_contains($a->file(), '/shield-')
			&& str_starts_with($elsewhere->file(), $this->dir() . '/elsewhere/shield-')
			&& str_contains((new Subject($this->config([])))->file(), Subject::DIR) === false;
	}
	
	/**
	 * RULE: hits() hands the Rollup's hook the kernel store's counters of one
	 * minute as `so:<id>` / `sb:<id>` fields, a vpatch's evidence as `se:` /
	 * `sm:` / `sa:` — taken once, zero outcomes left out — and nothing while
	 * the shield is not enabled. Skipped without APCu
	 * (the counters live there alone). Falsify: read without taking — every
	 * minute's fragment re-ships the same hits and the overview doubles.
	 */
	public function theHitsLeaveTheStoreOnceAsRollupFields(): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return true;
		}
		$subject = $this->subject(['detect' => true], 'install-hits-' . uniqid());
		$store = $subject->kernel()->store();
		$minute = 29833333;
		$store->hit($minute, 5, 'observe');
		$store->hit($minute, 5, 'observe');
		$store->hit($minute, 5, 'block');
		$store->hit($minute, 6, 'observe');
		$store->hit($minute, 6, 'entry');
		$store->hit($minute, 6, 'match');
		$store->hit($minute, 6, 'authed');
		$store->hit($minute + 1, 5, 'observe');
		$taken = $subject->hits($minute);
		ksort($taken);
		$off = new Subject($this->config(['detect' => false]), 'install-hits-off');
		
		return $taken === ['sa:6' => 1, 'sb:5' => 1, 'se:6' => 1, 'sm:6' => 1, 'so:5' => 2, 'so:6' => 1]
			&& $subject->hits($minute) === []
			&& $subject->hits($minute + 1) === ['so:5' => 1]
			&& $off->hits($minute) === [];
	}
	
	/**
	 * RULE: a rule's spared requests leave as `sp:<id>`, the heartbeat's
	 * twin as `sp:0` beside `se:0`; a row without `spared` (a kernel that
	 * does not count it) sends no such field and raises no notice, and an
	 * outcome HIT_FIELDS does not name (a newer kernel's) is dropped.
	 * Falsify: leave `sp:` out of HIT_FIELDS — no site sends the count and
	 * no rule earns its block by evidence.
	 */
	public function theSparedCountLeavesAsItsFieldAndAKernelWithoutItSendsNone(): bool
	{
		$counting = Subject::hitFields([
			0 => ['observe' => 0, 'block' => 0, 'entry' => 7, 'match' => 0, 'authed' => 0, 'spared' => 7],
			6 => ['observe' => 0, 'block' => 0, 'entry' => 5, 'match' => 1, 'authed' => 0, 'spared' => 3],
			8 => ['observe' => 1, 'block' => 0, 'entry' => 2, 'match' => 0, 'authed' => 0, 'spared' => 0],
		]);
		ksort($counting);
		$older = Subject::hitFields([
			0 => ['observe' => 0, 'block' => 0, 'entry' => 7, 'match' => 0, 'authed' => 0],
			6 => ['observe' => 0, 'block' => 0, 'entry' => 5, 'match' => 1, 'authed' => 0],
		]);
		ksort($older);
		$newer = Subject::hitFields([6 => ['entry' => 5, 'spared' => 3, 'later' => 9]]);
		
		return $counting === ['se:0' => 7, 'se:6' => 5, 'se:8' => 2, 'sm:6' => 1, 'so:8' => 1, 'sp:0' => 7, 'sp:6' => 3]
			&& $older === ['se:0' => 7, 'se:6' => 5, 'sm:6' => 1]
			&& $newer === ['se:6' => 5, 'sp:6' => 3]
			&& Subject::hitFields([]) === [];
	}
	
	/**
	 * RULE: nudge() hands codesafe's version to the kernel, which forces the
	 * next pull when it differs from the stored one (codesafe
	 * docs/plans/shield-auto-deploy.md P7.d) — and does nothing while the
	 * shield is off. Skipped without APCu (the forced flag lives there for
	 * the pool). Falsify: nudge a switched-off shield — a site with detect: no
	 * pulls on every answer.
	 */
	public function aNudgeForcesThePullOnlyWhileTheShieldIsOn(): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return true;
		}
		$one = str_repeat('a', 64);
		$two = str_repeat('b', 64);
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p', 'rules' => []];
		$subject = $this->subject(['detect' => true], 'install-nudge-' . uniqid());
		$store = $subject->kernel()->store();
		$store->write(Ruleset::fromPayload($payload, time(), '', $one)->toRecord(Kernel::sealKey('test-key')));
		$off = new Subject($this->config(['detect' => false]), 'install-nudge-off-' . uniqid());
		
		try
		{
			return $subject->nudge($one) === false && $store->pullForced() === false
				&& $subject->nudge($two) && $store->pullForced()
				&& $off->nudge($two) === false;
		}
		finally
		{
			$store->forcePull(false);
		}
	}
	
	/**
	 * RULE: a request an observe rule matches passes and is reported as
	 * shield_observe through the callable; a PROVEN rule under enforce is
	 * `block`, reported as shield_block, and the plugin's response is a
	 * plain-text 403 naming the rule; without enforce the same rule only
	 * observes; under kill — and without the transport — judge() and pull()
	 * answer `off` and nothing is reported or pulled; the pull runs through
	 * the adapter's transport. Falsify: let
	 * the adapter hand the kernel `enforce` without `detect` — the four
	 * gates collapse to one checkbox.
	 */
	public function aMatchIsReportedAndAProvenRuleUnderEnforceIsA403(): bool
	{
		$rules = [
			$this->rule(2, 'ua', 'prefix', 'python-requests', Ruleset::MODE_PROVEN),
			$this->rule(1, 'uri', 'contains', '/xmlrpc.php'),
		];
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p', 'rules' => $rules];
		$enforcing = $this->subject(['detect' => true, 'enforce' => true]);
		$enforcing->kernel()->store()->write(Ruleset::fromPayload($payload, time())->toRecord(Kernel::sealKey('test-key')));
		$observing = $this->subject(['detect' => true, 'enforce' => false]);
		$killed = $this->subject(['detect' => true, 'enforce' => true, 'kill' => true]);
		
		$bot = Facts::fromServer(['REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'python-requests/2.31', 'REMOTE_ADDR' => '203.0.113.9']);
		$probe = Facts::fromServer(['REQUEST_URI' => '/xmlrpc.php?rsd', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '203.0.113.9']);
		$plain = Facts::fromServer(['REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '203.0.113.9']);
		
		$blocked = $enforcing->judge($bot);
		$observed = $enforcing->judge($probe);
		$passed = $enforcing->judge($plain);
		$softened = $observing->judge($bot);
		$silenced = $killed->judge($bot);
		$response = Plugin::response(2);
		
		return $blocked->outcome === Verdict::BLOCK && $this->reports[0][0] === Verdict::KIND_BLOCK
			&& $this->reports[0][2]['rule'] === 2 && $this->reports[0][2]['mode'] === 'proven'
			&& $observed->outcome === Verdict::OBSERVE && $this->reports[1][0] === Verdict::KIND_OBSERVE && $this->reports[1][2]['rule'] === 1
			&& $passed->isPass() && $passed->reason === 'no match'
			&& $softened->outcome === Verdict::OBSERVE && $this->reports[2][0] === Verdict::KIND_OBSERVE
			&& $silenced->isPass() && $silenced->reason === 'off' && count($this->reports) === 3
			&& $killed->pull() === Kernel::PULL_OFF
			// not enabled for want of a key: the adapter answers off before the kernel could try the transport
			&& $this->subject(['detect' => true], 'install-d', 304, ['key' => ''])->pull() === Kernel::PULL_OFF
			&& $enforcing->pull() === Kernel::PULL_SKIPPED
			&& $this->subject(['detect' => true], 'install-c')->pull() === Kernel::PULL_FAILED
			&& $response->getHttpCode() === 403
			&& ($response->getHeaders()[Plugin::HEADER_RULE]['value'] ?? null) === '2'
			&& Subject::isAuthed(null) === null;
	}
	
	/**
	 * RULE: judge() with observe judges an enforcing install's request as if
	 * enforce were off, for that call alone: a PROVEN rule's match and a
	 * listed address are observed, the match reported as shield_observe and
	 * counted `observe`, while the same requests without it are refused and
	 * counted `block`; the config still says enforce, so the hello does not
	 * change. The plugin's handle(), the step preDispatch() takes, judges
	 * with its observes(): a door an app answers true for runs its action,
	 * any other gets the 403. Falsify: drop $observe in judge(), observes()
	 * in verdict(), or verdict() in handle() — a door the app keeps open
	 * answers 403.
	 */
	public function anObservedRequestIsJudgedAndCountedButNeverRefused(): bool
	{
		$this->reports = [];
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p',
			'rules' => [$this->rule(2, 'ua', 'prefix', 'python-requests', Ruleset::MODE_PROVEN)],
			'threats' => ['mode' => Ruleset::MODE_BLOCK, 'pass' => [], 'addresses' => ['198.51.100.7']]];
		$subject = $this->subject(['detect' => true, 'enforce' => true], 'install-observes-' . uniqid());
		$seal = Kernel::sealKey('test-key');
		$record = Ruleset::fromPayload($payload, time())->toRecord($seal);
		$subject->kernel()
			->store()
			->write($record);
		$bot = [
			'REQUEST_METHOD' => 'GET',
			'REQUEST_URI' => '/',
			'HTTP_USER_AGENT' => 'python-requests/2.31',
			'REMOTE_ADDR' => '203.0.113.9',
		];
		$listed = ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0'] + $bot;
		$minute = intdiv(time(), 60);
		
		$refused = $subject->judge(Facts::fromServer($bot));
		$observed = $subject->judge(Facts::fromServer($bot), true);
		$threat = $subject->judge(Facts::fromServer($listed));
		$threatObserved = $subject->judge(Facts::fromServer($listed), true);
		$reported = array_map(static fn(array $report): array => [$report[0], $report[2]['rule']], $this->reports);
		// the minute may turn between the judging and here: both minutes' counters, rule 2's alone
		$hits = $subject->hits($minute) + $subject->hits($minute + 1);
		$counted = [$hits['sb:2'] ?? 0, $hits['so:2'] ?? 0];
		
		// the plugin as an app builds it, its observes() answered by the test
		$plugin = new class extends Plugin
		{
			public bool $door = false;
			
			protected function observes(): bool
			{
				return $this->door;
			}
		};
		// handle() sets a refusal as the app's response: the runner's own is put back afterwards
		$response = new ReflectionProperty(Application::class, 'response');
		$app = (fn(): Application => $this->app)->call($plugin);
		$kept = $response->getValue($app);
		// the plugin's step of preDispatch() on one request to a controller of its own: whether the action was kept
		// from running, and the status of the app's response then
		$handled = function(bool $door) use ($plugin, $subject, $app): array
		{
			$controller = (new ReflectionClass(Controller::class))->newInstanceWithoutConstructor();
			$plugin->door = $door;
			$plugin->setController($controller);
			(fn() => $this->handle($subject))->call($plugin);
			
			return $controller->isDispatched() ? [true, $app->getResponse()->getHttpCode()] : [false, null];
		};
		$saved = [$_SERVER, $_GET, $_POST];
		$_SERVER = $bot + $_SERVER;
		$_GET = [];
		$_POST = [];
		try
		{
			$atDoor = $handled(true);
			$elsewhere = $handled(false);
		}
		finally
		{
			[$_SERVER, $_GET, $_POST] = $saved;
			$response->setValue($app, $kept);
		}
		$apcu = function_exists('apcu_enabled') && apcu_enabled();
		
		return $refused->isBlock() && (int)$refused->rule['id'] === 2
			&& $observed->outcome === Verdict::OBSERVE && (int)$observed->rule['id'] === 2
			&& $threat->isBlock() && (int)$threat->rule['id'] === Ruleset::THREAT_RULE
			&& $threatObserved->outcome === Verdict::OBSERVE
			&& $reported === [[Verdict::KIND_BLOCK, 2], [Verdict::KIND_OBSERVE, 2]]
			// the counters live in APCu alone
			&& ($apcu === false || $counted === [1, 1])
			&& $subject->consent()->enforce === true
			&& $atDoor === [false, null] && $elsewhere === [true, 403];
	}
	
	/**
	 * RULE: a request two observing rules match reaches the Sender's
	 * security channel once for each rule, the first served first: the
	 * kernel's judgement goes on after a match that only observes. Falsify:
	 * report the verdict alone — the second rule's match is counted on the
	 * site and never reaches codesafe, which reads its evidence as sampled.
	 */
	public function everyObservingRuleReachesTheSender(): bool
	{
		$this->reports = [];
		$rules = [
			$this->rule(4, 'uri', 'contains', '/xmlrpc.php'),
			$this->rule(3, 'ua', 'prefix', 'python-requests'),
		];
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p', 'rules' => $rules];
		$subject = $this->subject(['detect' => true, 'enforce' => true], 'install-observe-' . uniqid());
		$subject->kernel()->store()->write(Ruleset::fromPayload($payload, time())->toRecord(Kernel::sealKey('test-key')));
		$verdict = $subject->judge(Facts::fromServer(['REQUEST_URI' => '/xmlrpc.php', 'HTTP_USER_AGENT' => 'python-requests/2.31', 'REMOTE_ADDR' => '203.0.113.9']));
		
		return $verdict->outcome === Verdict::OBSERVE && (int)$verdict->rule['id'] === 4
			&& array_map(static fn(array $report): array => [$report[0], $report[2]['rule']], $this->reports)
				=== [[Verdict::KIND_OBSERVE, 4], [Verdict::KIND_OBSERVE, 3]];
	}
	
	/**
	 * RULE: the adapter runs the kernel's core alone unless
	 * `codesafe.shield.platforms` names a module: with none the kernel and
	 * the request's Facts carry no module, the pull names `core`, and a
	 * vpatch on WordPress's REST route is left out at the pull and never
	 * judged; with `wordpress` (a list or a comma list, any case; a word
	 * without a module ignored, each module once) both carry WordPress's
	 * module, the pull names `core,wordpress,wordpress-xmlrpc`, and the request to the route
	 * is refused. Falsify: load the module whatever the config says — every
	 * application reads `/wp-json/…` as WordPress's REST route.
	 */
	public function theCoreRunsAloneUnlessTheConfigNamesAModule(): bool
	{
		$vpatch = ['id' => 9, 'kind' => 'vpatch', 'origin' => 'manual', 'finding' => '', 'cve' => '', 'mode' => Ruleset::MODE_PROVEN,
			'expires_at' => null, 'who' => 'anyone', 'conditions' => [['target' => 'rest', 'test' => 'equals', 'value' => '/fx/v1/items']]];
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p', 'rules' => [$vpatch]];
		$sent = [];
		$transport = static function(string $url, array $headers) use (&$sent): array
		{
			$sent = [...$sent, ...$headers];
			
			return ['status' => 0, 'headers' => [], 'body' => ''];
		};
		$core = new Subject($this->config(['detect' => true, 'enforce' => true]), 'install-core-' . uniqid(), $transport);
		$wordpress = new Subject($this->config(['detect' => true, 'enforce' => true, 'platforms' => new ArrayObject(['WordPress', 'drupal', 'WORDPRESS'])]),
			'install-wordpress-' . uniqid(), $transport);
		$listed = new Subject($this->config(['platforms' => ' wordpress ,typo3']), 'install-listed-' . uniqid());
		$verdicts = [];
		$pulls = [];
		foreach([$core, $wordpress] as $subject)
		{
			$this->paths[] = $subject->file();
			// fetched past the interval, so the pull goes out and names the platforms; it fails, and the rules stay
			$subject->kernel()->store()->write(Ruleset::fromPayload($payload, time() - Kernel::INTERVAL - 1, platforms: $subject->platforms())->toRecord(Kernel::sealKey('test-key')));
			$pulls[] = $subject->pull();
			$verdicts[] = $this->judgedAt('/wp-json/fx/v1/items', $subject);
		}
		$names = static fn(array $platforms): array => array_map(static fn(Platform $platform): string => $platform->name(), $platforms);
		
		return $core->platforms() === [] && $core->kernel()->platforms() === []
			&& $names($wordpress->platforms()) === ['wordpress'] && $wordpress->kernel()->platforms() === $wordpress->platforms()
			&& $names($listed->platforms()) === ['wordpress']
			&& $pulls === [Kernel::PULL_FAILED, Kernel::PULL_FAILED] && in_array('X-Shield-Platforms: core', $sent, true) && in_array('X-Shield-Platforms: core,wordpress,wordpress-xmlrpc', $sent, true)
			&& $verdicts[0]->isPass() && $verdicts[1]->isBlock() && ($verdicts[1]->rule['id'] ?? null) === 9;
	}
	
	/**
	 * RULE: in front of a WordPress whose REST prefix is not wp-json,
	 * `codesafe.shield.rest_prefix` names it and the request's Facts hand it
	 * to WordPress's module: a `rest` rule matches its route under that
	 * prefix and not under /wp-json; unset, the module reads wp-json; the
	 * core alone is handed no option. Falsify: build facts() without the
	 * option — the rule is kept and never matches the site's REST API.
	 */
	public function aRestRuleMatchesUnderTheConfiguredRestPrefix(): bool
	{
		$vpatch = ['id' => 9, 'kind' => 'vpatch', 'origin' => 'manual', 'finding' => '', 'cve' => '', 'mode' => Ruleset::MODE_PROVEN,
			'expires_at' => null, 'who' => 'anyone', 'conditions' => [['target' => 'rest', 'test' => 'equals', 'value' => '/fx/v1/items']]];
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p', 'rules' => [$vpatch]];
		$moved = $this->subject(['detect' => true, 'enforce' => true, 'platforms' => 'wordpress', 'rest_prefix' => ' /custom-prefix/ '], 'install-moved-' . uniqid());
		$default = $this->subject(['detect' => true, 'enforce' => true, 'platforms' => 'wordpress'], 'install-default-' . uniqid());
		$core = $this->subject(['detect' => true, 'enforce' => true, 'rest_prefix' => 'custom-prefix'], 'install-core-' . uniqid());
		$verdicts = [];
		foreach([$moved, $default] as $subject)
		{
			$subject->kernel()->store()->write(Ruleset::fromPayload($payload, time(), platforms: $subject->platforms())->toRecord(Kernel::sealKey('test-key')));
			$verdicts[] = $this->judgedAt('/custom-prefix/fx/v1/items', $subject);
			$verdicts[] = $this->judgedAt('/wp-json/fx/v1/items', $subject);
		}
		
		return $verdicts[0]->isBlock() && ($verdicts[0]->rule['id'] ?? null) === 9 && $verdicts[1]->isPass()
			&& $verdicts[2]->isPass() && $verdicts[3]->isBlock() && ($verdicts[3]->rule['id'] ?? null) === 9
			&& $moved->options() === [Wordpress::OPTION_REST_PREFIX => 'custom-prefix'] && $default->options() === [] && $core->options() === [];
	}
	
	/**
	 * RULE: the kernel judges the address Ovos\Client::getIp() names — the
	 * connection's own, REMOTE_ADDR — and never a forwarded header, which the
	 * visitor writes. Falsify: hand the kernel X-Forwarded-For — anyone walks
	 * away from an ip rule, a threat address or an ip-keyed rate rule by
	 * naming another address.
	 */
	public function theKernelJudgesTheConnectionNeverAForwardedHeader(): bool
	{
		$subject = $this->subject(['detect' => true, 'enforce' => true], 'install-proxy-' . uniqid());
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p',
			'rules' => [$this->rule(4, 'ip', 'equals', '198.51.100.7', Ruleset::MODE_PROVEN)]];
		$subject->kernel()->store()->write(Ruleset::fromPayload($payload, time())->toRecord(Kernel::sealKey('test-key')));
		$saved = $_SERVER;
		try
		{
			Client::reset();
			$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'] + $saved;
			$connection = $subject->judge($subject->facts());
			Client::reset();
			$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'] + $saved;
			$forwarded = $subject->judge($subject->facts());
		}
		finally
		{
			$_SERVER = $saved;
			Client::reset();
		}
		
		return $connection->isBlock() && ($connection->rule['id'] ?? null) === 4 && $forwarded->isPass();
	}
	
	/** a GET to the path as the adapter's own facts() reads it off the superglobals, judged; the superglobals put back after */
	protected function judgedAt(
		string $uri,
		Subject $subject,
	): Verdict
	{
		$saved = [$_SERVER, $_GET, $_POST];
		$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '203.0.113.9'] + $_SERVER;
		$_GET = [];
		$_POST = [];
		
		try
		{
			return $subject->judge($subject->facts());
		}
		finally
		{
			[$_SERVER, $_GET, $_POST] = $saved;
		}
	}
	
	/**
	 * RULE: a proven rate rule under enforce is a 429 past its limit — the
	 * plugin's response carries the status, `Retry-After` (at least 1) and
	 * the rule, "Too Many Requests" — reported once as shield_rate; a match
	 * block stays a 403 with no Retry-After; the service passes no user when
	 * the app has none. Falsify: answer every block with 403 — a rate rule on
	 * the search turns a busy minute into "Forbidden", and every client that
	 * would have backed off and retried gives up instead.
	 */
	public function aProvenRateRuleUnderEnforceIsA429WithRetryAfter(): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return true;
		}
		$this->reports = [];
		$rate = ['kind' => 'rate', 'rate' => ['key' => 'ip', 'limit' => 1, 'window' => 60]] + $this->rule(7, 'uri', 'prefix', '/search', Ruleset::MODE_PROVEN);
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p', 'rules' => [$rate]];
		$enforcing = $this->subject(['detect' => true, 'enforce' => true], 'install-rate-' . uniqid());
		$enforcing->kernel()->store()->write(Ruleset::fromPayload($payload, time())->toRecord(Kernel::sealKey('test-key')));
		$search = Facts::fromServer(['REQUEST_URI' => '/search?q=x', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '203.0.113.9']);
		
		$first = $enforcing->judge($search);
		$second = $enforcing->judge($search);
		$third = $enforcing->judge($search);
		$limited = Plugin::response(7, $second->status(), $second->retryAfter);
		$refused = Plugin::response(2);
		
		return $first->isPass()
			&& $second->isBlock() && $second->status() === 429 && $second->retryAfter >= 1 && $second->retryAfter <= 60
			&& $third->status() === 429
			&& count($this->reports) === 1 && $this->reports[0][0] === Verdict::KIND_RATE && ($this->reports[0][2]['rule'] ?? 0) === 7
			&& $limited->getHttpCode() === 429
			&& ($limited->getHeaders()['Retry-After']['value'] ?? null) === (string)$second->retryAfter
			&& ($limited->getHeaders()[Plugin::HEADER_RULE]['value'] ?? null) === '7'
			&& $refused->getHttpCode() === 403 && isset($refused->getHeaders()['Retry-After']) === false
			&& Plugin::response(7, 429, 0)->getHeaders()['Retry-After']['value'] === '1'
			&& Subject::identity(null) === ''
			&& in_array('shield_rate', \Ovos\Service\Codesafe\Sender::SECURITY_KINDS, true);
	}
	
	/**
	 * RULE: `codesafe.shield.authed` says whether the app tells who is signed
	 * in, and the pull names it after the kernel's kinds: yes `caller`, no
	 * `caller-unknown` — codesafe then serves the threat addresses to count,
	 * never to refuse —, absent or any other value nothing, as before the
	 * key. Falsify: read absent as no — every php-library site stops
	 * refusing the threat addresses at the library update; or build the
	 * kernel without the word — a host's `authed: no` never reaches codesafe
	 */
	public function theConfigSaysWhetherTheAppTellsWhoIsSignedIn(): bool
	{
		$kinds = function(array $shield): array
		{
			$sent = [];
			$subject = new Subject($this->config($shield + ['detect' => true]), 'install-caller-' . uniqid(),
				static function(string $url, array $headers) use (&$sent): array
				{
					$sent = $headers;
					
					return ['status' => 0, 'headers' => [], 'body' => ''];
				});
			$this->paths[] = $subject->file();
			$subject->pull();
			foreach($sent as $line)
			{
				if(str_starts_with((string)$line, Kernel::HEADER_KINDS . ': '))
				{
					return [$subject->callerTold(), substr((string)$line, strlen(Kernel::HEADER_KINDS) + 2)];
				}
			}
			
			return [$subject->callerTold(), ''];
		};
		
		return $kinds(['authed' => true]) === [true, Kernel::KINDS . ',' . Kernel::KIND_CALLER]
			&& $kinds(['authed' => false]) === [false, Kernel::KINDS . ',' . Kernel::KIND_CALLER_UNKNOWN]
			&& $kinds([]) === [null, Kernel::KINDS]
			&& $kinds(['authed' => 'maybe']) === [null, Kernel::KINDS];
	}
	
	/**
	 * RULE: `codesafe.shield.staff: yes` says the app tells which signed-in
	 * users run it, and the pull names `staff` after the kernel's kinds and
	 * the caller word; no, absent or any other value names nothing. The word
	 * is the config's: a service no plugin was built around, as the Sender's
	 * shutdown pull builds one, names it. Falsify: build the kernel without
	 * the word — codesafe serves a rule for everybody but staff for callers
	 * who are not signed in, and a member of an app that tells its staff
	 * passes every payload guard.
	 */
	public function theConfigSaysWhetherTheAppTellsItsStaff(): bool
	{
		$kinds = function(array $shield): array
		{
			$sent = [];
			$subject = new Subject($this->config($shield + ['detect' => true]), 'install-staff-' . uniqid(),
				static function(string $url, array $headers) use (&$sent): array
				{
					$sent = $headers;
					
					return ['status' => 0, 'headers' => [], 'body' => ''];
				});
			$this->paths[] = $subject->file();
			$subject->pull();
			foreach($sent as $line)
			{
				if(str_starts_with((string)$line, Kernel::HEADER_KINDS . ': '))
				{
					return [$subject->staffTold(), substr((string)$line, strlen(Kernel::HEADER_KINDS) + 2)];
				}
			}
			
			return [$subject->staffTold(), ''];
		};
		$both = Kernel::KINDS . ',' . Kernel::KIND_CALLER . ',' . Kernel::KIND_STAFF;
		
		return $kinds(['staff' => true]) === [true, Kernel::KINDS . ',' . Kernel::KIND_STAFF]
			&& $kinds(['authed' => true, 'staff' => true]) === [true, $both]
			&& $kinds(['authed' => true]) === [false, Kernel::KINDS . ',' . Kernel::KIND_CALLER]
			&& $kinds(['staff' => false]) === [false, Kernel::KINDS]
			&& $kinds([]) === [false, Kernel::KINDS]
			&& $kinds(['staff' => 'yes']) === [false, Kernel::KINDS];
	}
	
	/**
	 * RULE: the roles `codesafe.shield.roles` names reach the kernel with
	 * every request, a list or a comma list, and the kernel keeps what is a
	 * role's name, in lower case and each once; none where the config names
	 * none, or nothing that is a name. Falsify: build the Facts without the
	 * config's roles — a request that asks for `admin` is watched no closer
	 * than any other.
	 */
	public function theConfigsRolesReachTheKernel(): bool
	{
		// the roles as the service reads them off the config, and as the kernel keeps them of a request
		$roles = function(array $shield): array
		{
			$subject = $this->subject($shield + ['detect' => true], 'install-roles-' . uniqid());
			
			return [$subject->roles(), $subject->facts(null, false)->roles['names'] ?? null];
		};
		$saved = [$_SERVER, $_GET, $_POST];
		$server = [
			'REQUEST_METHOD' => 'GET',
			'REQUEST_URI' => '/',
			'HTTP_USER_AGENT' => 'Mozilla/5.0',
			'REMOTE_ADDR' => '203.0.113.9',
		];
		$_SERVER = $server + $_SERVER;
		$_GET = [];
		$_POST = [];
		try
		{
			$listed = $roles(['roles' => ['Admin', 'owner']]);
			$object = $roles(['roles' => new ArrayObject(['Admin', 'owner'])]);
			$comma = $roles(['roles' => ' Admin , owner,admin,']);
			$absent = $roles([]);
			$empty = $roles(['roles' => []]);
			$noNames = $roles(['roles' => [7, 'x', '', null]]);
		}
		finally
		{
			[$_SERVER, $_GET, $_POST] = $saved;
		}
		
		return $listed === [['Admin', 'owner'], ['admin', 'owner']]
			&& $object === $listed
			&& $comma === [['Admin', 'owner', 'admin'], ['admin', 'owner']]
			&& $absent === [null, null]
			&& $empty === [null, null]
			&& $noNames === [['x'], null];
	}
	
	/**
	 * RULE: the service hands codesafe's decoy only while the shield is on:
	 * the path for the app's robots answer is the kernel's for the project's
	 * key, the same for every reader, and a caller's path holds it and this
	 * hour's suffix for the caller's address; with detect off, under kill or
	 * with the transport off both are nothing. Falsify: hand the path with the shield off — an app
	 * whose owner switched it off still shows a path no rule watches.
	 */
	public function theServiceHandsTheDecoyOnlyWhileTheShieldIsOn(): bool
	{
		$post = new Facts('POST', '/x', 'Mozilla/5.0', '203.0.113.9');
		$on = $this->subject(['detect' => true], 'install-decoy-' . uniqid());
		$off = $this->subject(['detect' => false], 'install-decoy-' . uniqid());
		$killed = $this->subject(['detect' => true, 'kill' => true], 'install-decoy-' . uniqid());
		// the transport switched off: nothing is reported, so nothing is shown
		$unplugged = $this->subject(['detect' => true], 'install-decoy-' . uniqid(), 304, ['enabled' => false]);
		$word = Kernel::decoyWord('test-key');
		$handed = (string)$on->bait($post, 200);
		// this hour's, or the one before where the test began at an hour's last moment
		$suffixes = [
			Kernel::decoySuffix('test-key', '203.0.113.9', time()),
			Kernel::decoySuffix('test-key', '203.0.113.9', time() - 3600),
		];
		
		return strlen($word) === 16
			&& $on->decoyPath() === '/_debug/' . $word
			&& str_starts_with($handed, '/_debug/' . $word)
			&& in_array(substr($handed, strlen('/_debug/' . $word)), $suffixes, true)
			&& $on->bait(new Facts('GET', '/x', 'Mozilla/5.0', '203.0.113.9'), 200) === null
			&& $off->decoyPath() === ''
			&& $off->bait($post, 200) === null
			&& $killed->decoyPath() === ''
			&& $killed->bait($post, 200) === null
			&& $unplugged->decoyPath() === ''
			&& $unplugged->bait($post, 200) === null;
	}
	
	/**
	 * RULE: on the way out the plugin puts the decoy's path into
	 * X-Debug-Link for a caller the app says is not signed in: the caller's
	 * own path on a POST's answer, the path every reader gets on a GET's
	 * from status 400 on, which a cache may keep. A GET
	 * answered 200, a redirect, a caller who is signed in by the time the
	 * action ended, an app that cannot say who is signed in, a request the
	 * shield refused and one it never judged get none, and the response is
	 * otherwise as the app made it. Falsify: hand it where authed() has no
	 * answer — an app with its own sign-in shows every signed-in person a
	 * path whose touch lists their address.
	 */
	public function thePluginHandsTheDecoyOnTheWayOutToACallerTheAppSaysIsNoOne(): bool
	{
		$blocking = $this->rule(5, 'uri', 'contains', '/evil', Ruleset::MODE_PROVEN);
		$payload = [
			'contract' => Ruleset::CONTRACT,
			'dialect' => Ruleset::DIALECT,
			'project' => 'p',
			'rules' => [$blocking],
		];
		// one request through a plugin whose authed() answers $before at the judgement and $after on the way out,
		// answered with $status: the header it was handed ('' for none), the refusal's status (0 for none), and
		// whether the response's other headers and its code stayed
		$sent = function(
			string $method,
			string $uri,
			int $status,
			?bool $before,
			?bool $after,
			bool $judge = true,
		) use ($payload): array
		{
			$subject = $this->subject(['detect' => true, 'enforce' => true], 'install-bait-' . uniqid());
			$record = Ruleset::fromPayload($payload, time())->toRecord(Kernel::sealKey('test-key'));
			$subject->kernel()->store()->write($record);
			$plugin = new class extends Plugin
			{
				public ?bool $answer = null;
				
				protected function authed(): ?bool
				{
					return $this->answer;
				}
			};
			$plugin->answer = $before;
			$saved = [$_SERVER, $_GET, $_POST];
			$server = [
				'REQUEST_METHOD' => $method,
				'REQUEST_URI' => $uri,
				'HTTP_USER_AGENT' => 'Mozilla/5.0',
				'REMOTE_ADDR' => '203.0.113.9',
			];
			$_SERVER = $server + $_SERVER;
			$_GET = [];
			$_POST = [];
			try
			{
				$refusal = $judge ? (fn(): ?Response => $this->judged($subject))->call($plugin) : null;
			}
			finally
			{
				[$_SERVER, $_GET, $_POST] = $saved;
			}
			$plugin->answer = $after;
			$response = (new Html('made by the app'))->setHttpCode($status)->setHeader('X-App', 'kept');
			$made = $response->getHeaders();
			(fn() => $this->baited($response))->call($plugin);
			$headers = $response->getHeaders();
			$bait = (string)($headers[Kernel::HEADER_BAIT]['value'] ?? '');
			unset($headers[Kernel::HEADER_BAIT]);
			$untouched = $headers === $made && isset($made['X-App']) && $response->getHttpCode() === $status;
			// the hook itself, on the app's own response, which may be this one
			$own = (fn(): Response => $this->app->getResponse())->call($plugin);
			$own->clearHeader(Kernel::HEADER_BAIT);
			$plugin->postDispatch();
			$hooked = (string)($own->getHeaders()[Kernel::HEADER_BAIT]['value'] ?? '');
			$own->clearHeader(Kernel::HEADER_BAIT);
			
			return [$bait, $refusal?->getHttpCode() ?? 0, $untouched, $hooked];
		};
		$path = '~^/_debug/' . Kernel::decoyWord('test-key') . '[0-9a-f]{7}\z~';
		[$posted, , $kept, $hooked] = $sent('POST', '/form', 200, false, false);
		[$missing] = $sent('GET', '/nothing', 404, false, false);
		$none = [
			'a page' => $sent('GET', '/page', 200, false, false),
			'a redirect' => $sent('POST', '/form', 302, false, false),
			'signed in' => $sent('POST', '/form', 200, true, true),
			'signed in by the action' => $sent('POST', '/login', 200, false, true),
			'an app that cannot say' => $sent('POST', '/form', 200, null, null),
			'refused' => $sent('POST', '/evil', 403, false, false),
			'never judged' => $sent('POST', '/form', 200, false, false, false),
		];
		foreach($none as [$bait, , $untouched])
		{
			if($bait !== '' || $untouched === false)
			{
				return false;
			}
		}
		
		return preg_match($path, $posted) === 1
			&& $kept
			&& $hooked === $posted
			&& $none['signed in'][3] === ''
			&& $missing === Kernel::decoyPath('test-key')
			&& $none['refused'][1] === 403
			&& $none['a page'][1] === 0;
	}
	
	/**
	 * RULE: the plugin hands the request to the kernel signed in as its
	 * authed() says — the seam an app whose sign-in is not Ovos\Service\Auth
	 * overrides —, and the service reads an answer given as it is and none
	 * as the app's Auth does (not signed in without one). Falsify: build the
	 * plugin's Facts without authed() — an app's own sign-in never reaches
	 * the kernel, and its signed-in visitors behind a listed address are
	 * refused
	 */
	public function thePluginsAnswerOfWhoIsSignedInReachesTheKernel(): bool
	{
		$subject = $this->subject(['detect' => true], 'install-authed-' . uniqid());
		// the plugin with its answer of who is signed in set by the test
		$plugin = static function(?bool $answer): Plugin
		{
			$plugin = new class extends Plugin
			{
				public ?bool $answer = null;
				
				protected function authed(): ?bool
				{
					return $this->answer;
				}
			};
			$plugin->answer = $answer;
			
			return $plugin;
		};
		$facts = fn(Plugin $plugin): Facts => (fn(): Facts => $this->facts($subject))->call($plugin);
		$saved = [$_SERVER, $_GET, $_POST];
		$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '203.0.113.9'] + $_SERVER;
		$_GET = [];
		$_POST = [];
		try
		{
			$signedIn = $facts($plugin(true))->authed;
			$signedOut = $facts($plugin(false))->authed;
			$unknown = $facts($plugin(null))->authed;
			$service = [$subject->facts(null, true)->authed, $subject->facts(null, false)->authed, $subject->facts(null)->authed];
		}
		finally
		{
			[$_SERVER, $_GET, $_POST] = $saved;
		}
		
		return $signedIn === true && $signedOut === false && $unknown === false && $service === [true, false, false];
	}
	
	/**
	 * RULE: the plugin hands the kernel the app's answer of whether the
	 * signed-in user is one of the people who run the app (staff()): true,
	 * false or none as given, asked only of a request the app says is signed
	 * in and only where `codesafe.shield.staff` is yes. A staff() that
	 * throws is no answer, and the request is read all the same. The service
	 * hands on what it is given by the same two conditions. Falsify: hand
	 * the answer on without the config's word — the kernel knows a member
	 * its pull never told codesafe it can tell, and judges them by rules
	 * served for callers who are not signed in; or ask staff() of a request
	 * that is not signed in — an app's staff() that reads its user fails
	 * there.
	 */
	public function thePluginsAnswerOfWhoRunsTheAppReachesTheKernel(): bool
	{
		$told = $this->subject(['detect' => true, 'staff' => true], 'install-staff-' . uniqid());
		$untold = $this->subject(['detect' => true], 'install-staff-' . uniqid());
		// the plugin as an app builds it: signed in as $authed says, its staff() answering $runs or throwing
		$plugin = static function(?bool $authed, ?bool $runs, bool $throws = false): Plugin
		{
			$plugin = new class extends Plugin
			{
				public ?bool $authed = null;
				
				public ?bool $runs = null;
				
				public bool $throws = false;
				
				public int $asked = 0;
				
				protected function authed(): ?bool
				{
					return $this->authed;
				}
				
				protected function staff(): ?bool
				{
					$this->asked++;
					if($this->throws)
					{
						throw new RuntimeException('no user');
					}
					
					return $this->runs;
				}
			};
			$plugin->authed = $authed;
			$plugin->runs = $runs;
			$plugin->throws = $throws;
			
			return $plugin;
		};
		// what the kernel reads of a plugin's request over $subject, and how often its staff() was asked
		$read = function(Plugin $plugin, Subject $subject): array
		{
			$facts = (fn(): Facts => $this->facts($subject))->call($plugin);
			
			return [$facts->authed, $facts->staff, $plugin->asked];
		};
		$saved = [$_SERVER, $_GET, $_POST];
		$server = [
			'REQUEST_METHOD' => 'GET',
			'REQUEST_URI' => '/',
			'HTTP_USER_AGENT' => 'Mozilla/5.0',
			'REMOTE_ADDR' => '203.0.113.9',
		];
		$_SERVER = $server + $_SERVER;
		$_GET = [];
		$_POST = [];
		try
		{
			$member = $read($plugin(true, false), $told);
			$staff = $read($plugin(true, true), $told);
			$unsaid = $read($plugin(true, null), $told);
			$visitor = $read($plugin(false, false), $told);
			$unknown = $read($plugin(null, false), $told);
			$thrown = $read($plugin(true, false, true), $told);
			$unasked = $read($plugin(true, false), $untold);
			$service = [
				$told->facts(null, true, null, null, false)->staff,
				$told->facts(null, true, null, null, true)->staff,
				$told->facts(null, true)->staff,
				$told->facts(null, false, null, null, false)->staff,
				$told->facts(null, null, null, null, false)->staff,
				$untold->facts(null, true, null, null, false)->staff,
			];
		}
		finally
		{
			[$_SERVER, $_GET, $_POST] = $saved;
		}
		
		return $member === [true, false, 1]
			&& $staff === [true, true, 1]
			&& $unsaid === [true, null, 1]
			&& $visitor === [false, null, 0]
			&& $unknown === [false, null, 0]
			&& $thrown === [true, null, 1]
			&& $unasked === [true, null, 0]
			&& $service === [false, true, null, null, null, null];
	}
	
	/**
	 * RULE: with `codesafe.shield.staff: yes` a blocking rule for everybody
	 * but staff (`who: lacks:staff`) refuses a caller who is not signed in
	 * and a signed-in user the app's staff() answers false for, each
	 * reported as a block, and lets a user it answers true for pass with
	 * nothing reported. A signed-in user it has no answer for is observed,
	 * never refused, and so is the same member where the config does not
	 * say the app tells its staff: there codesafe serves the rule for
	 * callers who are not signed in. Falsify: read no answer as a member —
	 * an app whose staff() cannot say refuses its own administrators.
	 */
	public function aRuleForEverybodyButStaffRefusesAMemberAndLetsStaffPass(): bool
	{
		$rule = [
			'id' => 21,
			'kind' => 'vpatch',
			'origin' => 'finding',
			'finding' => '',
			'cve' => '',
			'mode' => Ruleset::MODE_PROVEN,
			'expires_at' => null,
			'who' => 'lacks:staff',
			'conditions' => [['target' => 'query:action', 'test' => 'equals', 'value' => 'fx_settings']],
		];
		$payload = [
			'contract' => Ruleset::CONTRACT,
			'dialect' => Ruleset::DIALECT,
			'project' => 'p',
			'rules' => [$rule],
		];
		// one request to the patched action through the plugin, on a store of its own: the refusal's status and
		// the rule it names (null for none), and the kinds reported
		$sent = function(?bool $authed, ?bool $runs, array $shield = ['staff' => true]) use ($payload): array
		{
			$this->reports = [];
			$subject = $this->subject($shield + ['detect' => true, 'enforce' => true], 'install-member-' . uniqid());
			$record = Ruleset::fromPayload($payload, time())->toRecord(Kernel::sealKey('test-key'));
			$subject->kernel()->store()->write($record);
			$plugin = new class extends Plugin
			{
				public ?bool $authed = null;
				
				public ?bool $runs = null;
				
				protected function authed(): ?bool
				{
					return $this->authed;
				}
				
				protected function staff(): ?bool
				{
					return $this->runs;
				}
			};
			$plugin->authed = $authed;
			$plugin->runs = $runs;
			$saved = [$_SERVER, $_GET, $_POST];
			$server = [
				'REQUEST_METHOD' => 'POST',
				'REQUEST_URI' => '/?action=fx_settings',
				'HTTP_USER_AGENT' => 'Mozilla/5.0',
				'REMOTE_ADDR' => '203.0.113.9',
			];
			$_SERVER = $server + $_SERVER;
			$_GET = ['action' => 'fx_settings'];
			$_POST = [];
			try
			{
				$refusal = (fn(): ?Response => $this->judged($subject))->call($plugin);
			}
			finally
			{
				[$_SERVER, $_GET, $_POST] = $saved;
			}
			$named = $refusal?->getHeaders()[Plugin::HEADER_RULE]['value'] ?? null;
			$kinds = array_map(static fn(array $report): string => $report[0], $this->reports);
			
			return [$refusal?->getHttpCode(), $named, $kinds];
		};
		$refused = [403, '21', [Verdict::KIND_BLOCK]];
		$observed = [null, null, [Verdict::KIND_OBSERVE]];
		
		return $sent(false, null) === $refused
			&& $sent(true, false) === $refused
			&& $sent(true, true) === [null, null, []]
			&& $sent(true, null) === $observed
			&& $sent(true, false, []) === $observed
			&& $sent(false, null, []) === $refused;
	}
	
	/**
	 * RULE: the plugin hands the kernel the app's answer of what the
	 * signed-in user may do (can()), whether a browser session proved them
	 * (session()) and the browser's Sec-Fetch-Site, and names no browser
	 * session (Facts::$who). A block the machine set that names `edit_posts`
	 * refuses whoever sends a matching request: a signed-in user the app
	 * says holds it and its session cookie proved, on a POST from the site's
	 * own page, reported as a block; that user through the plugin's own can()
	 * and session(), one the app says lacks it, one a token signed in, one
	 * whose session the app does not say, a request another site's page
	 * sent, one with no Sec-Fetch-Site and a link on the site's own page
	 * alike. No offer and no step back is stored, and the kernel's
	 * confirmation with the plugin's request answers false. Falsify: let a
	 * request step the block back by itself — a token client that writes
	 * Sec-Fetch-Site: same-origin switches the block off.
	 */
	public function thePluginsAnswersReachTheKernelAndAMatchingRequestIsRefusedWhoeverSendsIt(): bool
	{
		$at = 1789990000;
		$vpatch = ['id' => 11, 'kind' => 'vpatch', 'origin' => 'finding', 'finding' => '', 'cve' => '', 'mode' => Ruleset::MODE_PROVEN,
			'expires_at' => null, 'who' => 'anyone', 'trial' => ['at' => $at, 'can' => 'edit_posts'],
			'conditions' => [['target' => 'query:action', 'test' => 'equals', 'value' => 'fx_settings']]];
		$payload = ['contract' => Ruleset::CONTRACT, 'dialect' => Ruleset::DIALECT, 'project' => 'p', 'rules' => [$vpatch]];
		// the plugin as the app builds it: signed in as $authed says, its can() and session() its own unless $can and $session answer for them
		$plugin = static function(?bool $authed, ?bool $can = null, bool $own = false, ?bool $session = true): Plugin
		{
			$plugin = $own ? new class extends Plugin
			{
				public ?bool $authed = null;
				
				protected function authed(): ?bool
				{
					return $this->authed;
				}
			} : new class extends Plugin
			{
				public ?bool $authed = null;
				
				public ?bool $can = null;
				
				public ?bool $session = null;
				
				protected function authed(): ?bool
				{
					return $this->authed;
				}
				
				protected function can(
					string $capability,
				): ?bool
				{
					return $capability === 'edit_posts' ? $this->can : false;
				}
				
				protected function session(): ?bool
				{
					return $this->session;
				}
			};
			$plugin->authed = $authed;
			if($own === false)
			{
				$plugin->can = $can;
				$plugin->session = $session;
			}
			
			return $plugin;
		};
		// one request to the patched action through a plugin, sent as $method, on a store of its own unless one is given: the verdict, the
		// reports, the store
		$judged = function(Plugin $plugin, string $site, ?Subject $subject = null, string $method = 'POST') use ($payload): array
		{
			$this->reports = [];
			if($subject === null)
			{
				$subject = $this->subject(['detect' => true, 'enforce' => true], 'install-can-' . uniqid());
				$subject->kernel()->store()->write(Ruleset::fromPayload($payload, time())->toRecord(Kernel::sealKey('test-key')));
			}
			$saved = [$_SERVER, $_GET, $_POST];
			$_SERVER = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/?action=fx_settings', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '203.0.113.9'] + $_SERVER;
			// the browser's word on where the request came from, or none
			unset($_SERVER['HTTP_SEC_FETCH_SITE']);
			if($site !== '')
			{
				$_SERVER['HTTP_SEC_FETCH_SITE'] = $site;
			}
			$_GET = ['action' => 'fx_settings'];
			$_POST = [];
			try
			{
				$facts = (fn(): Facts => $this->facts($subject))->call($plugin);
				$verdict = $subject->judge($facts);
			}
			finally
			{
				[$_SERVER, $_GET, $_POST] = $saved;
			}
			
			return [$verdict, $this->reports, $subject, $facts];
		};
		[$capable, $capableReports, $store, $capableFacts] = $judged($plugin(true, true), 'same-origin');
		// the kernel's confirmation with the plugin's own request: it names no browser session the offer could be kept for
		$confirmed = $store->kernel()->stepBack(11, $at, $capableFacts);
		$refused = [];
		$stores = [$store];
		foreach([[$plugin(true, null, true), 'same-origin', 'POST'], [$plugin(true, false), 'same-origin', 'POST'], [$plugin(true, true), 'cross-site', 'POST'],
			[$plugin(true, true), '', 'POST'], [$plugin(true, true), 'same-origin', 'GET'], [$plugin(true, true, false, false), 'same-origin', 'POST'],
			[$plugin(true, true, false, null), 'same-origin', 'POST']] as [$one, $site, $method])
		{
			[$verdict, , $stores[]] = $judged($one, $site, null, $method);
			$refused[] = $verdict->isBlock() && ($verdict->rule['id'] ?? null) === 11;
		}
		$kept = array_map(static fn(Subject $subject): array => [$subject->kernel()->store()->read()['stepped'] ?? null,
			$subject->kernel()->store()->read()['offers'] ?? null], $stores);
		
		return $capableFacts->headers['sec-fetch-site'] === 'same-origin' && $capableFacts->session === true && $capableFacts->who === null
			&& $capableFacts->can('edit_posts') === true && $capable->isBlock() && ($capable->rule['id'] ?? null) === 11
			&& count($capableReports) === 1 && $capableReports[0][0] === Verdict::KIND_BLOCK && $confirmed === false
			&& $refused === [true, true, true, true, true, true, true] && $kept === array_fill(0, 8, [[], []]);
	}
	
	/**
	 * RULE: the question the kernel puts about a held request keeps
	 * nothing in its URI that the Logger takes out of a report's URL
	 * (removeFromUrl()): under every name the Logger's lists hold, in each
	 * place a URL carries a named secret (secretShapes()), and for a token
	 * in the path. The names are read from the Logger's own lists, so a
	 * name added there is asked of the question here. Falsify: add a
	 * pattern to the Logger's list alone — its value leaves the site in
	 * the question.
	 */
	public function theQuestionKeepsNothingTheLoggerTakesOutOfAUrl(): bool
	{
		$logger = new Logger;
		$patterns = new ReflectionProperty(Logger::class, 'remove');
		$queryNames = new ReflectionProperty(Logger::class, 'queryNames');
		$rule = implode(' ', $patterns->getValue($logger)) . ' ' . implode(' ', $queryNames->getValue($logger));
		preg_match_all('~[A-Za-z0-9]{2,}~', $rule, $found);
		$words = $found[0];
		// each word of the rule, and each with the next: `api` and `key` make `apikey`, `api_key` and `api-key`;
		// each without a last `s` too, as `codes?` names `code`
		$names = $words;
		foreach($words as $at => $word)
		{
			foreach(['', '_', '-'] as $glue)
			{
				$names[] = $word . $glue . ($words[$at + 1] ?? '');
			}
		}
		foreach($names as $name)
		{
			$names[] = rtrim($name, 's');
		}
		$names = array_filter($names, static fn(string $name): bool => strlen($name) > 1);
		$names = array_unique($names);
		$secret = 'm4815162342q';
		$cases = [];
		foreach($names as $name)
		{
			foreach(self::secretShapes($name, $secret) as $uri)
			{
				$cases[] = [$uri, $secret];
			}
		}
		foreach(self::TOKENS as $token)
		{
			foreach(['/x/' . $token . '/y', '/x/' . $token, '/x/' . $token . '?a=1', '/x/' . $token . '#top'] as $uri)
			{
				$cases[] = [$uri, $token];
			}
		}
		$taken = 0;
		$kept = [];
		foreach($cases as [$uri, $hidden])
		{
			$report = $logger->removeFromUrl($uri);
			if(str_contains($report, $hidden))
			{
				continue;
			}
			$taken++;
			if(str_contains(Hold::reduced($uri), $hidden))
			{
				$kept[] = $uri;
			}
		}
		
		return $kept === []
			&& $taken > 500
			&& in_array('token', $names, true)
			&& in_array('api_key', $names, true);
	}
	
	/**
	 * RULE: what the app added to its Logger reduces the question as it
	 * reduces a report: the Shield hands the kernel the Logger's added
	 * patterns, read when a question is written, so under a name the app
	 * added the value goes from the question's URI wherever the Logger
	 * takes it out of a report's URL, and a mark under such a name carries
	 * no value. Falsify: build the kernel without them — an app's own token
	 * parameter leaves the site in the question; read them when the Shield
	 * is built — a pattern added by a later service is not applied.
	 */
	public function theAppsOwnPatternsReduceTheQuestion(): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return true;
		}
		$logger = new Logger;
		$questions = [];
		$ask = static function(string $url, array $headers, string $body) use (&$questions): array
		{
			$questions[] = (array)json_decode($body, true);
			
			return ['status' => 0, 'body' => ''];
		};
		$subject = new Subject(
			$this->config(['detect' => true, 'enforce' => true]),
			'install-own-' . uniqid(),
			static fn(): array => ['status' => 304, 'headers' => [], 'body' => ''],
			static fn(): bool => true,
			$ask,
			static fn(): array => $logger->added(),
		);
		$this->paths[] = $subject->file();
		// added after the Shield and its kernel are built
		$kernel = $subject->kernel();
		$logger->addRemove(['~^shop_~i'])->addQueryNames(['ref']);
		$secret = 'm4815162342q';
		$uri = '/x.php?shop_id=' . $secret . '&ref=' . $secret . '&page=2';
		$facts = new Facts(
			'POST',
			$uri,
			'ua',
			'203.0.113.7',
			authed: false,
			form: ['id' => "1' OR 1=1", 'shop_ref' => $secret . "' OR 1=1"],
			headers: ['host' => 'site.test'],
			callerKnown: true,
		);
		$facts->limitWith(['hold' => true] + Ruleset::LIMITS);
		$armed = $kernel->arm($facts, $subject->consent(), Verdict::pass('none'), 100.0);
		$kernel->hold($armed, $facts, $subject->consent());
		$question = $questions[0] ?? [];
		// the same names over the places a URL carries a secret: nothing the Logger takes out stays
		$own = Hold::own($logger->added());
		$taken = 0;
		$kept = [];
		foreach(['shop_id', 'SHOP_token2', 'ref'] as $name)
		{
			foreach(self::secretShapes($name, $secret) as $shaped)
			{
				if(str_contains($logger->removeFromUrl($shaped), $secret))
				{
					continue;
				}
				$taken++;
				if(str_contains(Hold::reduced($shaped, $own), $secret))
				{
					$kept[] = $shaped;
				}
			}
		}
		
		return ($question['uri'] ?? null) === '/x.php?shop_id=[redacted]&ref=[redacted]&page=2'
			&& ($question['armed']['marks'] ?? null) === [
				['param' => 'form:id', 'kinds' => ['sql'], 'value' => "1' OR 1=1"],
				['param' => 'form:shop_ref', 'kinds' => ['sql']],
			]
			&& $kept === []
			&& $taken >= 12;
	}
	
	/**
	 * RULE: the controller plugin builds its Shield with the patterns the
	 * app's Logger service holds beyond the defaults, read at each call.
	 * Without a Logger service nothing is handed over; one that is
	 * registered and cannot be built throws, so the kernel asks nothing.
	 * Falsify: build the Shield without them — the plugin's questions are
	 * reduced by the kernel's rule alone; answer nothing for a Logger that
	 * fails — the question leaves without the app's patterns.
	 */
	public function thePluginHandsTheLoggersPatternsToTheShield(): bool
	{
		$plugin = new class extends Plugin
		{
		};
		$service = (fn(): Subject => $this->service())->call($plugin);
		$own = (new ReflectionProperty(Subject::class, 'own'))->getValue($service);
		$broken = (new Container)->registerCallable(Logger::SYMBOL, static fn() => throw new RuntimeException('down'));
		$handed = [];
		foreach(['none' => new Container, 'broken' => $broken] as $what => $container)
		{
			$other = new class extends Plugin
			{
			};
			(new ReflectionProperty(Plugin::class, 'container'))->setValue($other, $container);
			$patterns = (fn(): callable => $this->patterns())->call($other);
			try
			{
				$handed[$what] = $patterns();
			}
			catch(Throwable $thrown)
			{
				$handed[$what] = $thrown->getMessage();
			}
		}
		if($handed !== ['none' => [], 'broken' => 'down'])
		{
			return false;
		}
		try
		{
			$logger = container()->get(Logger::SYMBOL);
		}
		catch(Throwable)
		{
			// an application without a Logger service scrubs with the defaults: nothing is handed over
			return $own !== null && $own() === [];
		}
		$before = $own();
		$logger->addRemove(['~^codesafe_test_own_~']);
		
		return in_array('~^codesafe_test_own_~', $before['names'], true) === false
			&& in_array('~^codesafe_test_own_~', $own()['names'], true);
	}
	
	/**
	 * Where a URL carries a secret under a name: as a parameter, behind a
	 * `#`, a second `?` or an `&` in the path, with a line end or an escape
	 * in the name, in a URL, a path or a pair inside a value or a name, as
	 * a path's segment, also behind a `#` or an `&`
	 *
	 * @return list<string>
	 */
	protected static function secretShapes(
		string $name,
		string $secret,
	): array
	{
		$escaped = '%' . dechex(ord($name[0])) . substr($name, 1);
		
		return [
			'/?' . $name . '=' . $secret,
			'/?a=1&' . $name . '=' . $secret . '&b=2',
			'/x#' . $name . '=' . $secret,
			'/?a#' . $name . '=' . $secret,
			'/?a?' . $name . '=' . $secret,
			'/x&' . $name . '=' . $secret . '/z?b=2',
			'/?' . $name . '%0A=' . $secret,
			'/?' . $escaped . '=' . $secret,
			'/?next=' . rawurlencode('https://x.example/?' . $name . '=' . $secret),
			'/?next=' . rawurlencode('/x/' . $name . '/' . $secret),
			'/x/' . $name . '/' . $secret . '/y',
			'/x#a/' . $name . '/' . $secret . '/y',
			'/x&a/' . $name . '/' . $secret . '/y',
			'/?' . rawurlencode($name . '=' . $secret) . '=1',
			'/?a=1&' . $name . '=' . $secret . '#x&b=2',
			'/x?next=' . rawurlencode($name . '=' . $secret),
		];
	}
}
