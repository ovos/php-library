<?php
declare(strict_types=1);

namespace Ovos\Service\Codesafe;

use Closure;
use Ovos\Application;
use Ovos\ArrayObject;
use Ovos\Cache\Prefixer;
use Ovos\Client;
use Ovos\Codesafe\Shield\Armed;
use Ovos\Codesafe\Shield\Consent;
use Ovos\Codesafe\Shield\Facts;
use Ovos\Codesafe\Shield\Kernel;
use Ovos\Codesafe\Shield\Platform;
use Ovos\Codesafe\Shield\Store;
use Ovos\Codesafe\Shield\Verdict;
use Ovos\Codesafe\Shield\Wordpress;
use Ovos\Service\Auth;
use Ovos\Stream\Request;
use Throwable;

use function array_values;
use function class_exists;
use function explode;
use function file_get_contents;
use function hash;
use function is_array;
use function is_bool;
use function is_dir;
use function is_scalar;
use function is_string;
use function is_writable;
use function max;
use function mkdir;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;
use function sys_get_temp_dir;
use function trim;

// the kernel is one vendored multi-class file (ovos/codesafe client-php/Shield.php,
// byte-identical here); a plain class binds at compile time, so the guard has
// to sit at the require, never inside the file. A platform module is required
// after it, and only when the config names it (platforms())
if(class_exists(Kernel::class, false) === false)
{
	require_once __DIR__ . '/../../Codesafe/Shield/Kernel.php';
}

/**
 * The Shield in a php-library application — the adapter around the
 * codesafe's request-side kernel (Ovos\Codesafe\Shield\Kernel, vendored as
 * src/Codesafe/Shield/Kernel.php; ovos/codesafe docs/SENDER.md §10). The
 * kernel pulls this project's LIVE rules from the codesafe instance it already
 * reports to, judges every request against them and reports a match as a
 * `shield_observe` / `shield_block` security event; this class reads the
 * three consent switches and the store's place from `codesafe.shield.*`,
 * builds the Facts off the request, hands a match to the Sender and pulls
 * on the Sender's shutdown tick. The controller plugin
 * Ovos\Plugins\Codesafe\Shield turns `block` into the application's 403.
 *
 * The pull travels over the framework's own HTTP client (Ovos\Stream\Request:
 * the timeout on both phases, redirects off, a response cap, best-effort —
 * a codesafe instance that does not answer is a null response, never a warning in
 * the host's log) unless a transport was injected; the kernel's own curl
 * stays the default for a host with nothing better (MG 2026-09-23).
 *
 *   codesafe:
 *     shield:
 *       detect: yes   # pull the rules and OBSERVE every request: a match is reported, nothing is blocked
 *       enforce: yes  # answer 403 to a request a PROVEN rule matches — inert without detect
 *       kill: no      # off entirely, no network — the switch that needs no instance
 *       dir: ''       # where shield.json (the durable tier) lives; '' = the system temp dir
 *       platforms: [] # the kernel's platform modules (MODULES), e.g. [wordpress]; none = the core alone
 *       rest_prefix: '' # WordPress's REST prefix (rest_get_url_prefix()) for its module; '' = wp-json
 *       authed: yes   # whether the app tells who is signed in (callerTold()); absent says nothing
 *       staff: yes    # whether the app tells which signed-in users run it (staffTold()); absent says nothing
 *       roles: []     # the roles that carry an administrator's rights, e.g. [admin, owner]; none = none is watched
 *
 * Who is signed in: the request is signed in when the app's Ovos\Service\Auth
 * holds a user by the time the plugin runs (isAuthed()) — register the
 * plugin after the one that sets it — or as the plugin's authed() says, an
 * app's own sign-in overriding it. `authed: yes` says that answer holds (or
 * nobody signs in), `authed: no` that the app cannot tell: codesafe then
 * serves the threat addresses to be counted, never refused, since a
 * signed-in visitor behind a listed address could not be told apart.
 * Absent, the pull names neither, and codesafe serves them as before.
 * What that user may do is the plugin's can(), unanswered unless an app
 * says: only a user it answers true for, on a request the browser says
 * came from the site itself, lets a block the machine set through.
 *
 * Who runs the app: `staff: yes` says the plugin's staff() answers whether
 * the signed-in user is one of the people who run the app. A user it
 * answers false for only has an account (a member): the request is judged,
 * watched and held as one that is not signed in, and a rule for everybody
 * but staff refuses it. The pull names the word, and codesafe then serves
 * such a rule as it is written; without it the rule is served for callers
 * who are not signed in, staff() is not asked and every signed-in user is
 * trusted. `roles` names the roles that carry an administrator's rights
 * here: a request that asks for one is watched for what the app does with
 * it.
 *
 * detect and enforce are on unless set to no (codesafe docs/plans/shield-auto-deploy.md
 * D8): a site is protected without anyone opting in, and codesafe — the
 * project's Shield off, a rule switched off for it — is where it is stopped.
 *
 * The kernel runs its platform-neutral core alone unless `platforms` names a
 * module: an application is no WordPress, and a rule in WordPress's words (a
 * REST route under /wp-json, a shortcode or block attribute) is left out at
 * the pull and never read. A host in front of WordPress names `wordpress`;
 * the kernel and the request's Facts are then given its module, and the pull
 * says so in X-Shield-Platforms, which codesafe serves by. In front of a
 * WordPress whose REST prefix is not wp-json, `rest_prefix` names it: the
 * module reads a `rest` route under that prefix alone.
 *
 * Fails open on everything, like the kernel. A rule exists only while a
 * live CVE finding on this project justifies it, or a person wrote it with
 * an expiry or a name — codesafe lifts the rest by itself.
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Shield
{
	/** the install's APCu namespace, beneath the configured cache prefix like the rollups */
	public const string PREFIX = 'ovos:codesafe:shield:';
	
	/** the temp-dir folder the durable tier falls back to */
	public const string DIR = 'ovos-codesafe-shield';
	
	/** the most a pull reads: the door caps a payload at 25 rules of 600 bytes — a megabyte is a wrong door */
	public const int RESPONSE_LIMIT = 1_048_576;
	
	/**
	 * The rollup field prefix of each outcome the kernel store counts: the
	 * verdicts, then a vpatch's evidence (Kernel::tallied()). Closed: an
	 * outcome it does not name is not sent, and one the kernel does not count
	 * sends nothing
	 */
	public const array HIT_FIELDS = ['so:' => 'observe', 'sb:' => 'block', 'se:' => 'entry', 'sm:' => 'match', 'sa:' => 'authed', 'sp:' => 'spared'];
	
	/**
	 * The platform modules `codesafe.shield.platforms` may name, by the word
	 * X-Shield-Platforms names each by, with the vendored file beside
	 * Kernel.php that declares it
	 */
	public const array MODULES = ['wordpress' => [Wordpress::class, 'Wordpress.php']];
	
	protected ?Kernel $kernel = null;
	
	/** @var ?list<Platform> the modules the config names, built once */
	protected ?array $platforms = null;
	
	protected ?Closure $http;
	
	protected ?Closure $report;
	
	/** the transport of a held request's question (hold()); null leaves it to the kernel */
	protected ?Closure $ask;
	
	/** the patterns the app added to its Logger, read when a question is written; null for none */
	protected ?Closure $own;
	
	/** the request being served, where the kernel armed it (arm()); null for none */
	protected static ?Armed $armed = null;
	
	/**
	 * @param ?ArrayObject $config the `codesafe` config block (Sender::configOf)
	 * @param ?string $prefix the install's cache prefix (Sender::cachePrefix)
	 * @param ?callable $http a transport for tests; null = the framework's stream client (transport())
	 * @param ?callable $report where a match goes — the Sender's reportRefusal; null = counted, not reported
	 * @param ?callable $ask a transport of a held request's question for tests; null leaves it to the kernel
	 * @param ?callable(): array $own what the app added to its Logger (Logger::added()), which a held request's
	 *     question is reduced by as a report is; null = nothing
	 */
	public function __construct(
		protected ?ArrayObject $config,
		protected ?string $prefix = null,
		?callable $http = null,
		?callable $report = null,
		?callable $ask = null,
		?callable $own = null,
	)
	{
		$this->http = $http === null ? null : Closure::fromCallable($http);
		$this->ask = $ask === null ? null : Closure::fromCallable($ask);
		$this->own = $own === null ? null : Closure::fromCallable($own);
		$this->report = $report === null ? null : Closure::fromCallable($report);
	}
	
	/**
	 * The Rollup's transport contract — enabled, url and key — plus
	 * detect on and kill off. Without it nothing runs and nothing is pulled
	 */
	public function isEnabled(): bool
	{
		if($this->config === null || $this->config->enabled !== true
			|| (string)$this->config->url === '' || (string)$this->config->key === '')
		{
			return false;
		}
		
		return $this->consent()->active();
	}
	
	/**
	 * The three switches, read from the config on every call — never cached in
	 * the ruleset. detect and enforce default to on: absent is consent, an
	 * explicit no (or anything but true) is not
	 */
	public function consent(): Consent
	{
		$shield = $this->shieldConfig();
		
		return new Consent(
			($shield['detect'] ?? true) === true,
			($shield['enforce'] ?? true) === true,
			($shield['kill'] ?? null) === true,
		);
	}
	
	/**
	 * codesafe's answer said the project's ruleset version (an ingest answer's
	 * `shield`, codesafe docs/plans/shield-auto-deploy.md P7.d): the kernel
	 * forces its next pull when it differs. Nothing while the shield is off
	 */
	public function nudge(
		string $version,
	): bool
	{
		try
		{
			return $this->isEnabled() && $this->kernel()->nudge($version);
		}
		catch(Throwable)
		{
			return false;
		}
	}
	
	/** this install's APCu key prefix, through the same Prefixer the cache stores use */
	public function keyPrefix(): string
	{
		return (new Prefixer($this->prefix !== '' ? $this->prefix : null))->prefix(self::PREFIX);
	}
	
	/**
	 * The durable tier: `codesafe.shield.dir`, or the system temp dir's own
	 * folder, else the temp dir itself; the file is named by the install
	 * prefix and the key, so two installs on one box never read each other's
	 * rules. Never APCu alone: an idle eviction (apc.ttl) empties it, and past
	 * the kernel's ceiling a site cut off from codesafe holds its blocking
	 * rules only while there is a record to hold them
	 */
	public function file(): string
	{
		return $this->beside('shield');
	}
	
	/**
	 * A record of this install kept beside the kernel's: file()'s folder, made where it is missing, and its
	 * name under another first word
	 */
	public function beside(
		string $word,
	): string
	{
		$dir = $this->places('')[0];
		// a folder that cannot be made or written (a file in its place, one another user of a shared temp dir made) falls
		// back to the temp dir itself
		if((is_dir($dir) === false && @mkdir($dir, 0700, true) === false) || is_writable($dir) === false)
		{
			$dir = rtrim(sys_get_temp_dir(), '/\\');
		}
		
		return rtrim($dir, '/\\') . '/' . $this->named($word);
	}
	
	/**
	 * Where beside() may have put a record, the folder it tries first and the one it falls back to, and
	 * nothing made: the command line reads what the web's PHP wrote, and a folder it made would be its
	 * user's, which the web's cannot write. With '' the folders themselves
	 *
	 * @return list<string>
	 */
	public function places(
		string $word,
	): array
	{
		$temp = rtrim(sys_get_temp_dir(), '/\\');
		$dir = trim((string)($this->shieldConfig()['dir'] ?? ''));
		$dir = $dir === '' ? $temp . '/' . self::DIR : rtrim($dir, '/\\');
		$name = $word === '' ? '' : '/' . $this->named($word);
		
		return [$dir . $name, $temp . $name];
	}
	
	/** a record's file name: its first word, then the install's prefix and key as 16 hex characters */
	protected function named(
		string $word,
	): string
	{
		$install = hash('sha256', $this->keyPrefix() . '|' . (string)$this->config?->key);
		
		return $word . '-' . substr($install, 0, 16) . '.json';
	}
	
	public function kernel(): Kernel
	{
		// both caller words are the config's: every pull names them, the Sender's shutdown pull among them
		return $this->kernel ??= (new Kernel(
			(string)$this->config?->url,
			(string)$this->config?->key,
			new Store($this->file(), $this->keyPrefix()),
			$this->http ?? $this->transport(...),
			$this->report,
			platforms: $this->platforms(),
			callerTold: $this->callerTold(),
			ask: $this->ask,
			own: $this->own,
		))->staffTold($this->staffTold());
	}
	
	/**
	 * Whether the app tells who is signed in, as `codesafe.shield.authed`
	 * says: yes true, no false, anything else — absent included — null, and
	 * the pull names neither (Kernel::callerTold()). The config's word, never
	 * the request's: the Sender's shutdown pull runs in a Service of its own,
	 * and a word that changed with each request would change what codesafe
	 * serves
	 */
	public function callerTold(): ?bool
	{
		$authed = $this->shieldConfig()['authed'] ?? null;
		
		return is_bool($authed) ? $authed : null;
	}
	
	/**
	 * Whether the app tells which signed-in users run it, as
	 * `codesafe.shield.staff` says: only yes. The pull then names it
	 * (Kernel::staffTold()) and codesafe serves a rule for everybody but
	 * staff as it is written; without the word such a rule is served for
	 * callers who are not signed in, and no answer of the app is read
	 * (facts()). The config's word, never the request's, as callerTold()
	 */
	public function staffTold(): bool
	{
		return ($this->shieldConfig()['staff'] ?? null) === true;
	}
	
	/**
	 * The roles that carry an administrator's rights in this app, as
	 * `codesafe.shield.roles` names them — a list or a comma list, as a
	 * request spells them: one that asks for a role named here carries a
	 * mark (Facts::$roles, which keeps what is a role's name, ROLES_MAX at
	 * most). Null where the config names none
	 *
	 * @return ?list<string>
	 */
	public function roles(): ?array
	{
		$named = $this->shieldConfig()['roles'] ?? [];
		if($named instanceof ArrayObject)
		{
			$named = $named->getArrayCopy();
		}
		$words = is_string($named) ? explode(',', $named) : (is_array($named) ? $named : []);
		$roles = [];
		foreach($words as $word)
		{
			$role = is_string($word) ? trim($word) : '';
			if($role !== '')
			{
				$roles[] = $role;
			}
		}
		
		return $roles === [] ? null : $roles;
	}
	
	/**
	 * The platform modules `codesafe.shield.platforms` names — a list or a
	 * comma list, any case; a word MODULES does not know is ignored — each
	 * required after the kernel the first time: none unless named, so an
	 * application runs the core alone
	 *
	 * @return list<Platform>
	 */
	public function platforms(): array
	{
		if($this->platforms !== null)
		{
			return $this->platforms;
		}
		$named = $this->shieldConfig()['platforms'] ?? [];
		if($named instanceof ArrayObject)
		{
			$named = $named->getArrayCopy();
		}
		$words = is_string($named) ? explode(',', $named) : (is_array($named) ? $named : []);
		$platforms = [];
		foreach($words as $word)
		{
			$module = is_string($word) ? (self::MODULES[strtolower(trim($word))] ?? null) : null;
			if($module === null || isset($platforms[$module[0]]))
			{
				continue;
			}
			// by path behind its guard, as the kernel: autoloaded before Kernel.php, its interface would not be found
			if(class_exists($module[0], false) === false)
			{
				require_once __DIR__ . '/../../Codesafe/Shield/' . $module[1];
			}
			$platforms[$module[0]] = new $module[0];
		}
		
		return $this->platforms = array_values($platforms);
	}
	
	/**
	 * The kernel's transport contract over Ovos\Stream\Request — GET, the
	 * kernel's headers and user agent, the timeout on the connection and the
	 * read alike, no redirect (the door answers where it is asked), the body
	 * capped, best-effort: a failure of any kind is `status 0`, which the
	 * kernel reads as `failed` and keeps the rules it has. `address` is where
	 * the stream connected, codesafe's own address as no proxy is set here:
	 * a held request's question goes there (Kernel::learn()), so no name is
	 * resolved for it. Never throws
	 *
	 * @param list<string> $headers `Name: value` lines
	 * @return array{status: int, headers: array<string, string>, body: string, address?: string}
	 */
	public function transport(
		string $url,
		array $headers,
		int $timeoutMs,
	): array
	{
		try
		{
			$request = (new Request($url))
				->setMethod(Request::METHOD_GET)
				->setTimeout(max(1, $timeoutMs) / 1000)
				->setIgnoreErrors()
				->setFollowRedirects(0)
				->setBestEffort()
				->setResponseLimit(self::RESPONSE_LIMIT)
				->setUserAgent(Kernel::USER_AGENT);
			foreach($headers as $header)
			{
				$request->addHeader((string)$header);
			}
			$request->invoke();
			$status = $request->getResponseStatusCode();
			if($status === null)
			{
				return ['status' => 0, 'headers' => [], 'body' => ''];
			}
			
			$answer = [
				'status' => $status,
				'headers' => self::headersOf($request->getResponseMetaData()),
				'body' => (string)$request->getResponse(),
			];
			$address = $request->getPeerAddress();
			
			return $address === null ? $answer : $answer + ['address' => $address];
		}
		catch(Throwable)
		{
			return ['status' => 0, 'headers' => [], 'body' => ''];
		}
	}
	
	/**
	 * The response headers as the kernel reads them — lowercase names, the
	 * last hop's values — off the stream's meta data (`wrapper_data`: one
	 * status line per hop, then the headers)
	 *
	 * @return array<string, string>
	 */
	public static function headersOf(
		?array $meta,
	): array
	{
		$headers = [];
		foreach((array)($meta['wrapper_data'] ?? []) as $line)
		{
			if(is_string($line) === false)
			{
				continue;
			}
			if(str_starts_with($line, 'HTTP/'))
			{
				// a new hop: what the hop before said no longer applies
				$headers = [];
				
				continue;
			}
			if(str_contains($line, ':'))
			{
				[$name, $value] = explode(':', $line, 2);
				$headers[strtolower(trim($name))] = trim($value);
			}
		}
		
		return $headers;
	}
	
	/**
	 * The request as the kernel reads it — the adapter reads the superglobals,
	 * the kernel never does; signed in as $authed says (the plugin's authed()),
	 * or without an answer as the app's Auth does (isAuthed()); what that user
	 * may do as $can answers (the plugin's can()), no answer without it;
	 * whether a browser session proved that user as $session says (the
	 * plugin's session()), no word without it; whether that user is one of
	 * the people who run the app as $staff says (the plugin's staff()), read
	 * only of a signed-in request and only where the config says the app
	 * tells its staff (staffTold()), so the kernel knows no member the pull
	 * did not say it can tell; the administrators' roles as the config names
	 * them (roles()). The headers ride along, the browser's Sec-Fetch-Site
	 * among them
	 *
	 * @param ?callable(string): ?bool $can
	 */
	public function facts(
		?Application $app = null,
		?bool $authed = null,
		?callable $can = null,
		?bool $session = null,
		?bool $staff = null,
	): Facts
	{
		$signedIn = ($authed ?? self::isAuthed($app)) === true;
		// the parsed bags a virtual patch reads; `can` only as the app answers it: an app's roles are not the
		// capabilities a vpatch names unless the app says so, and without an answer a signed-in request to a
		// `lacks:` rule observes. No browser session is named (Facts::$who): every match of a block refuses and
		// keeps no offer; $session is the word a person confirming a step back gives (Kernel::stepBack()).
		// Read with the kernel's modules, in whose words its rules were kept
		return Facts::fromServer(
			$_SERVER,
			$_POST,
			static fn(): string => (string)file_get_contents('php://input'),
			$signedIn,
			// the visitor's address as the app reads it: behind a configured
			// proxy the forwarded chain walked right to left, never a header a
			// peer that is no proxy wrote
			ip: Client::getIp(),
			user: self::identity($app),
			get: $_GET,
			cookies: $_COOKIE,
			files: $_FILES,
			can: $can,
			platforms: $this->platforms(),
			options: $this->options(),
			session: $session,
			roles: $this->roles(),
			staff: $signedIn && $this->staffTold() ? $staff : null,
		);
	}
	
	/**
	 * What the kernel's modules read of the host, by each module's own key:
	 * WordPress's REST prefix from `codesafe.shield.rest_prefix`. None when it
	 * is unset or WordPress's module is not named, and the module reads wp-json
	 *
	 * @return array<string, string>
	 */
	public function options(): array
	{
		$prefix = $this->shieldConfig()['rest_prefix'] ?? '';
		// without its slashes, as WordPress's plugin hands it over
		$prefix = is_string($prefix) ? trim(trim($prefix), '/') : '';
		if($prefix === '')
		{
			return [];
		}
		foreach($this->platforms() as $platform)
		{
			// the module's own constant only once it is loaded: unnamed, nothing required it
			if($platform instanceof Wordpress)
			{
				return [Wordpress::OPTION_REST_PREFIX => $prefix];
			}
		}
		
		return [];
	}
	
	/**
	 * judge, count, report — `pass` with the word `off` when the shield is not
	 * enabled. With $observe the request is judged as if enforce were off,
	 * this call alone: a match is counted and reported, nothing is refused,
	 * and the config, which the hello reads, stays as it is
	 */
	public function judge(
		Facts $facts,
		bool $observe = false,
	): Verdict
	{
		if($this->isEnabled() === false)
		{
			return Verdict::pass('off');
		}
		
		$consent = $this->consent();
		if($observe)
		{
			// every refusal in the kernel asks Consent::blocks(); detect alone keeps the judging and the counts
			$consent = new Consent($consent->detect, false, $consent->kill);
		}
		
		return $this->kernel()->handle($facts, $consent);
	}
	
	/**
	 * The request armed, after judge() let it pass (Kernel::arm()): what the
	 * app's witnesses speak to until landed(). null where the kernel arms
	 * nothing, and while the shield is not enabled. $started is when the
	 * request began, in seconds
	 */
	public function arm(
		Facts $facts,
		Verdict $verdict,
		?float $started = null,
	): ?Armed
	{
		self::$armed = $this->isEnabled() ? $this->kernel()->arm($facts, $this->consent(), $verdict, $started) : null;
		
		return self::$armed;
	}
	
	/**
	 * The armed request being served, for the witnesses only the app has: a
	 * statement it sends (Armed::statement()), a URL it asks for
	 * (fetched()), a change of its users or its sign-up (user()). null while
	 * nothing is armed: `Shield::witness()?->fetched($url)` costs nothing then
	 */
	public static function witness(): ?Armed
	{
		return self::$armed;
	}
	
	/**
	 * The armed request held before the app runs it (Kernel::hold()): the
	 * refusal where codesafe's signed answer refuses it, and the request is
	 * armed no longer; null to let it run — also where the ruleset's hold
	 * is off and the request is only reported
	 */
	public function hold(
		Armed $armed,
		Facts $facts,
	): ?Verdict
	{
		$refusal = $this->isEnabled() ? $this->kernel()->hold($armed, $facts, $this->consent()) : null;
		if($refusal !== null)
		{
			self::$armed = null;
		}
		
		return $refusal;
	}
	
	/**
	 * What the witnesses of an armed request saw, reported once through the
	 * Sender (Kernel::landed()); the request is armed no longer. Whether a
	 * report went out
	 */
	public function landed(
		Armed $armed,
		Facts $facts,
	): bool
	{
		self::$armed = null;
		
		return $this->isEnabled() && $this->kernel()->landed($armed, $facts);
	}
	
	/**
	 * The decoy's path to hand the caller of $facts in the response header
	 * Kernel::HEADER_BAIT, at the answer's $status (Kernel::bait()): a path
	 * the app does not serve, which codesafe watches for — the caller's own,
	 * or on a GET's or a HEAD's error the one every reader gets. null where
	 * none is handed, and while the shield is not enabled
	 */
	public function bait(
		Facts $facts,
		?int $status = null,
	): ?string
	{
		return $this->isEnabled() ? $this->kernel()->bait($facts, $this->consent(), $status) : null;
	}
	
	/**
	 * The decoy's path for the app's robots answer, as `Disallow: <path>`:
	 * the same for every reader. An app served under a folder puts the
	 * folder before it; '' while the shield is not enabled
	 */
	public function decoyPath(): string
	{
		return $this->isEnabled() ? Kernel::decoyPath((string)$this->config?->key) : '';
	}
	
	/**
	 * The rules' hits of one minute as rollup fields — `so:<id>` observed,
	 * `sb:<id>` blocked, and a vpatch's evidence: `se:<id>` reached,
	 * `sm:<id>` matched, `sa:<id>` matched signed in, `sp:<id>` let through
	 * by its test with the fields it tests sent (`sp:0` beside `se:0` says
	 * the kernel counts them) — taken from the kernel store (APCu; once), for
	 * the Rollup's flush hook. Nothing while the shield is not enabled
	 *
	 * @return array<string, int>
	 */
	public function hits(
		int $minute,
	): array
	{
		if($this->isEnabled() === false)
		{
			return [];
		}
		
		return self::hitFields($this->kernel()->store()->takeHits($minute));
	}
	
	/**
	 * The kernel store's taken hits ({rule id: {outcome: count}}) as rollup
	 * fields by HIT_FIELDS: a zero, an outcome the row lacks and one the map
	 * does not name send nothing
	 *
	 * @param array<int, array<string, int>> $hits
	 * @return array<string, int>
	 */
	public static function hitFields(
		array $hits,
	): array
	{
		$fields = [];
		foreach($hits as $id => $counts)
		{
			foreach(self::HIT_FIELDS as $prefix => $outcome)
			{
				if(($counts[$outcome] ?? 0) > 0)
				{
					$fields[$prefix . $id] = $counts[$outcome];
				}
			}
		}
		
		return $fields;
	}
	
	/** the conditional GET on the host's tick; `off` when the shield is not enabled */
	public function pull(): string
	{
		if($this->isEnabled() === false)
		{
			return Kernel::PULL_OFF;
		}
		
		return $this->kernel()->pull($this->consent());
	}
	
	/**
	 * Whether the request is a signed-in one — the way the Rollup reads it:
	 * the Auth service, only if something already resolved it; null when the
	 * application has no such notion
	 */
	public static function isAuthed(
		?Application $app,
	): ?bool
	{
		if($app === null)
		{
			return null;
		}
		try
		{
			$container = $app->getContainer();
			if($container->isResolved(Auth::SYMBOL) === false)
			{
				return null;
			}
			$auth = $container->resolve(Auth::SYMBOL);
			
			return $auth instanceof Auth ? $auth->getUser() !== null : null;
		}
		catch(Throwable)
		{
			return null;
		}
	}
	
	/**
	 * Who a `user`-keyed rate rule counts: the signed-in user's id, '' when
	 * nobody is signed in or the app has no Auth — the rule is then skipped
	 * for the request, never charged to one shared anonymous bucket
	 */
	public static function identity(
		?Application $app,
	): string
	{
		if($app === null)
		{
			return '';
		}
		try
		{
			$container = $app->getContainer();
			if($container->isResolved(Auth::SYMBOL) === false)
			{
				return '';
			}
			$auth = $container->resolve(Auth::SYMBOL);
			$user = $auth instanceof Auth ? $auth->getUser() : null;
			$id = $user?->id;
			
			return is_scalar($id) ? (string)$id : '';
		}
		catch(Throwable)
		{
			return '';
		}
	}
	
	/** the `shield` block as a plain array, whatever the config object hands back */
	protected function shieldConfig(): array
	{
		$shield = $this->config?->shield;
		if($shield instanceof ArrayObject)
		{
			$shield = $shield->getArrayCopy();
		}
		
		return is_array($shield) ? $shield : [];
	}
}
