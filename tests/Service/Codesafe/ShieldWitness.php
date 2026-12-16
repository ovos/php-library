<?php
declare(strict_types=1);

namespace Tests\Service\Codesafe;

use Ovos\ArrayObject;
use Ovos\Codesafe\Shield\Armed;
use Ovos\Codesafe\Shield\Facts;
use Ovos\Codesafe\Shield\Hold;
use Ovos\Codesafe\Shield\Kernel;
use Ovos\Codesafe\Shield\Ruleset;
use Ovos\Codesafe\Shield\Verdict;
use Ovos\Measurement;
use Ovos\Pdo\Profiler\Collector;
use Ovos\Plugins\Codesafe\Shield as Plugin;
use Ovos\Response;
use Ovos\Response\Html;
use Ovos\Response\Json;
use Ovos\Service\Codesafe\Sender;
use Ovos\Service\Codesafe\Shield as Subject;
use Ovos\Test;
use Ovos\Test\Internal;

use function array_column;
use function class_exists;
use function count;
use function in_array;
use function is_file;
use function json_encode;
use function microtime;
use function preg_match;
use function sys_get_temp_dir;
use function time;
use function uniqid;
use function unlink;

// the vendored kernel: guarded like every require of it, so a suite that
// already holds a copy does not declare it twice
if(class_exists(Kernel::class, false) === false)
{
	require_once __DIR__ . '/../../../src/Codesafe/Shield/Kernel.php';
}

/**
 * The armed request in an application of the library
 * (Ovos\Service\Codesafe\Shield::arm(), witness(), landed() and the
 * plugin's witnessed()): which requests the plugin arms, what it tells the
 * witnesses on the way out, that the response goes out as the app made it,
 * and the one report through the Sender's channel.
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class ShieldWitness extends Test
{
	protected const string SQL = "1' or '1'='1";
	
	/** @var list<string> */
	protected array $paths = [];
	
	/** @var list<array{0: string, 1: string, 2: array}> */
	protected array $reports = [];
	
	/** @var list<array{0: string, 1: string, 2: array}> what the hold reported of the requests served */
	protected array $holds = [];
	
	#[Internal]
	public function prepare(): void
	{
		$this->reports = [];
	}
	
	#[Internal]
	public function deconstruct(): void
	{
		foreach($this->paths as $path)
		{
			foreach([$path, $path . '.failed'] as $file)
			{
				if(is_file($file))
				{
					unlink($file);
				}
			}
		}
	}
	
	/**
	 * RULE: the service arms what the kernel arms and hands it to the app
	 * until it landed: witness() is the request's Armed, null for a request
	 * without a mark and while the shield is off; landed() reports once
	 * through the reporter as `shield_landed`, a kind the Sender takes, and
	 * nothing where no witness spoke. Falsify: keep the Armed after
	 * landed() — the next request of a worker that serves several speaks to
	 * the witnesses of the one before.
	 */
	public function theServiceArmsARequestAndHandsItToTheAppUntilItLanded(): bool
	{
		$subject = $this->subject();
		$facts = $this->facts(['id' => self::SQL]);
		$pass = Verdict::pass('none');
		$armed = $subject->arm($facts, $pass);
		$handed = Subject::witness();
		Subject::witness()?->user(Armed::ADMIN_CREATED);
		$sent = $armed !== null && $subject->landed($armed, $facts);
		$after = Subject::witness();
		$plain = $subject->arm($this->facts(['q' => 'hello world']), $pass);
		$none = Subject::witness();
		$quiet = $subject->arm($facts, $pass);
		// the next request of the same process is not armed: the one before is the app's no longer
		$subject->arm($this->facts(['q' => 'hello world']), $pass);
		$left = Subject::witness();
		$silent = $quiet !== null && $subject->landed($quiet, $facts);
		$off = $this->subject(['detect' => false]);
		$unarmed = $off->arm($facts, $pass);
		[$kind, $message, $extra] = $this->reports[0] ?? ['', '', []];
		
		return $armed instanceof Armed
			&& $handed === $armed
			&& $sent
			&& $after === null
			&& $plain === null
			&& $none === null
			&& $left === null
			&& $silent === false
			&& $unarmed === null
			&& Subject::witness() === null
			&& count($this->reports) === 1
			&& $kind === 'shield_landed'
			&& $message === Armed::MESSAGE
			&& $extra['signs'] === ['users' => ['admin_created']]
			&& in_array('shield_landed', Sender::SECURITY_KINDS, true);
	}
	
	/**
	 * RULE: on the way out the plugin tells the witnesses what the app did
	 * with an armed request: the statements the profiler kept, an HTML
	 * response's content and what the app itself said through witness(),
	 * as one report of names and kinds; the response goes out as the app
	 * made it. Falsify: read the response by casting it — an app whose
	 * response renders on the cast renders twice.
	 */
	public function thePluginTellsTheWitnessesWhatTheAppDidAndLeavesTheResponse(): bool
	{
		$value = "hidden' or '1'='1";
		$content = "<p>root:x:0:0:root:/root:/bin/bash</p>\n";
		$sql = "SELECT * FROM users WHERE name = '" . $value . "'";
		$run = function() use ($sql): void
		{
			Collector::getInstance()->setQuery($sql, [], new Measurement);
			Subject::witness()?->user(Armed::ROLE_RAISED);
		};
		$query = ['name' => $value, 'f' => '../../etc/passwd'];
		[$response, $made] = $this->served($query, new Html($content), false, $run);
		[$kind, , $extra] = $this->reports[0] ?? ['', '', []];
		$text = (string)json_encode($this->reports);
		
		return count($this->reports) === 1
			&& $kind === 'shield_landed'
			&& $extra['witnesses'] === ['database', 'users', 'content']
			&& $extra['signs'] === ['database' => ['query:name'], 'users' => ['role_raised'], 'content' => ['passwd']]
			&& $extra['armed']['marks'] === [
				['param' => 'query:name', 'kinds' => ['sql']],
				['param' => 'query:f', 'kinds' => ['path']],
			]
			&& $response->get() === $content
			&& [$response->getHeaders(), $response->getHttpCode()] === $made
			&& Subject::witness() === null
			&& preg_match('~hidden|root:x|SELECT~', $text) === 0;
	}
	
	/**
	 * RULE: only a request of a caller the app says is not signed in is
	 * armed: a signed-in caller's, one of an app that cannot say who is
	 * signed in, a refused one and one without a mark are not watched, and
	 * the way out reports nothing for them. Falsify: arm where authed() has
	 * no answer — an app with its own sign-in reports its signed-in
	 * editors' work as a landed attack by no one.
	 */
	public function onlyARequestTheAppSaysIsNoOnesIsWatched(): bool
	{
		$passwd = new Html('root:x:0:0:root:/root:/bin/bash');
		$get = ['f' => '../../etc/passwd'];
		$this->served($get, $passwd, true);
		$this->served($get, $passwd, null);
		$this->served(['q' => 'hello world'], $passwd, false);
		$this->served($get, $passwd, false, null, '/evil');
		// the refusal's own report is no landing
		$before = array_column($this->reports, 0);
		$this->served($get, $passwd, false);
		
		return $before === ['shield_block']
			&& array_column($this->reports, 0) === ['shield_block', 'shield_landed'];
	}
	
	/**
	 * RULE: the content witness reads an HTML response's own text: markup
	 * the request sent counts as come back only where the response goes out
	 * as HTML, and a response of another class is not read at all. The time
	 * witness speaks where the request asked for a sleep and took as long.
	 * Falsify: count the request's markup in a plain-text answer — an API
	 * that repeats its input as text is reported for a script no browser
	 * runs.
	 */
	public function theAnswerIsReadAsWhatItGoesOutAs(): bool
	{
		$script = '<script>alert(1)</script>';
		$said = function(array $get, Response $response, ?float $began = null): array
		{
			$this->reports = [];
			$this->served($get, $response, false, null, '/form', $began);
			
			return $this->reports[0][2]['signs'] ?? [];
		};
		$page = $said(['q' => $script], new Html('<p>' . $script . '</p>'));
		$plain = $said(['q' => $script], (new Html($script))->setHeader('Content-Type', 'text/plain; charset=utf-8'));
		$lower = $said(['q' => $script], (new Html($script))->setHeader('content-type', 'text/plain'));
		$json = $said(['f' => '../../etc/passwd'], new Json(['line' => 'root:x:0:0:']));
		$text = $said(['f' => '../../etc/passwd'], (new Html('root:x:0:0:'))->setHeader('Content-Type', 'text/plain'));
		$slow = $said(['id' => '1 and sleep(2)'], new Html('ok'), microtime(true) - 3);
		$fast = $said(['id' => '1 and sleep(2)'], new Html('ok'), microtime(true));
		
		return $page === ['content' => ['echo']]
			&& $plain === []
			&& $lower === []
			&& $json === []
			&& $text === ['content' => ['passwd']]
			&& ($slow['time']['asked'] ?? 0) === 2
			&& ($slow['time']['took_ms'] ?? 0) >= 3000
			&& $fast === [];
	}
	
	/**
	 * RULE: a request the kernel holds is refused only where codesafe's
	 * signed answer says so, before the action runs, with the plugin's 403
	 * and rule 0, and that answer is neither baited nor witnessed; a pass,
	 * a failure and a hold that is off let the action run, and the Sender
	 * takes the kind `shield_hold`. Falsify: witness the refused request —
	 * a refusal's own text is read as what the app answered.
	 */
	public function aHeldRequestIsRefusedBeforeTheActionOnlyOnCodesafesWord(): bool
	{
		$asked = 0;
		$answers = static function(string $verdict, int $status = 200) use (&$asked): callable
		{
			return static function(string $url, array $headers, string $body) use ($verdict, $status, &$asked): array
			{
				$asked++;
				$sig = Hold::sign(Hold::key('test-key'), $body, $verdict);
				
				return ['status' => $status, 'body' => (string)json_encode(['verdict' => $verdict, 'sig' => $sig])];
			};
		};
		$run = function(array $limits, callable $ask, ?bool $authed = false): array
		{
			$this->reports = [];
			$this->holds = [];
			$query = ['id' => self::SQL, 'f' => '../../etc/passwd'];
			$page = new Html("root:x:0:0:root:/root:/bin/bash\n");
			[, , $refusal] = $this->served($query, $page, $authed, null, '/form', null, $limits, $ask);
			$states = array_column(array_column($this->holds, 2), 'state');
			$rule = $refusal?->getHeaders()[Plugin::HEADER_RULE]['value'] ?? null;
			
			$kinds = array_column($this->reports, 0);
			
			return [$refusal?->getHttpCode(), $rule, $states, $kinds, Subject::witness() === null];
		};
		$refused = $run(['hold' => true], $answers('refuse'));
		$passed = $run(['hold' => true], $answers('pass'));
		$failed = $run(['hold' => true], $answers('refuse', 500));
		$before = $asked;
		$off = $run([], $answers('refuse'));
		$member = $run(['hold' => true], $answers('refuse'), true);
		
		return $refused === [403, '0', ['refused'], [], true]
			&& $passed === [null, null, ['passed'], ['shield_landed'], true]
			&& $failed === [null, null, ['failed'], ['shield_landed'], true]
			&& $before === 3 && $asked === 3
			&& $off[0] === null && $off[2] === ['would']
			&& $member === [null, null, [], [], true]
			&& in_array('shield_hold', Sender::SECURITY_KINDS, true);
	}
	
	/**
	 * One request through the plugin: judged as a caller authed() answers
	 * for, $between run where the action would, then the way out over
	 * $response. The response and what its headers and code were before
	 *
	 * @return array{0: Response, 1: array, 2: ?Response}
	 */
	protected function served(
		array $get,
		Response $response,
		?bool $authed,
		?callable $between = null,
		string $uri = '/form',
		?float $began = null,
		array $limits = [],
		?callable $ask = null,
	): array
	{
		$subject = $this->subject(['detect' => true, 'enforce' => true], 'install-witness-' . uniqid(), $ask);
		$blocking = ['id' => 5, 'origin' => 'manual', 'finding' => '', 'cve' => '', 'field' => 'uri',
			'op' => 'contains', 'value' => '/evil',
			'ci' => true, 'mode' => Ruleset::MODE_PROVEN, 'expires_at' => null];
		$payload = [
			'contract' => Ruleset::CONTRACT,
			'dialect' => Ruleset::DIALECT,
			'project' => 'p',
			'rules' => [$blocking],
		];
		$payload+= $limits === [] ? [] : ['limits' => $limits];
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
		$plugin->answer = $authed;
		$saved = [$_SERVER, $_GET, $_POST];
		$server = [
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI' => $uri,
			'HTTP_HOST' => 'site.test',
			'HTTP_USER_AGENT' => 'Mozilla/5.0',
			'REMOTE_ADDR' => '203.0.113.9',
			'REQUEST_TIME_FLOAT' => $began ?? microtime(true),
		];
		$_SERVER = $server + $_SERVER;
		$_GET = $get;
		$_POST = [];
		$refusal = null;
		try
		{
			$refusal = (fn(): ?Response => $this->judged($subject))->call($plugin);
		}
		finally
		{
			[$_SERVER, $_GET, $_POST] = $saved;
		}
		if($between !== null)
		{
			$between();
		}
		$made = [$response->getHeaders(), $response->getHttpCode()];
		(fn() => $this->witnessed($response))->call($plugin);
		
		return [$response, $made, $refusal];
	}
	
	protected function facts(
		array $get,
	): Facts
	{
		return new Facts('POST', '/x', 'Mozilla/5.0', '203.0.113.9', query: $get, headers: ['host' => 'site.test']);
	}
	
	protected function subject(
		array $shield = ['detect' => true],
		string $prefix = 'install-witness',
		?callable $ask = null,
	): Subject
	{
		$config = new ArrayObject([
			'enabled' => true,
			'url' => 'https://console.invalid',
			'key' => 'test-key',
			'shield' => new ArrayObject($shield + ['dir' => sys_get_temp_dir()]),
		]);
		$subject = new Subject($config, $prefix,
			static fn(): array => ['status' => 304, 'headers' => [], 'body' => ''],
			function(string $kind, string $message, array $extra): void
			{
				// what the hold says of a request is kept apart from what the witnesses say
				if($kind === Hold::KIND)
				{
					$this->holds[] = [$kind, $message, $extra];
					
					return;
				}
				$this->reports[] = [$kind, $message, $extra];
			}, $ask);
		$this->paths[] = $subject->file();
		
		return $subject;
	}
}
