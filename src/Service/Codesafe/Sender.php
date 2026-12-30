<?php
declare(strict_types=1);

namespace Ovos\Service\Codesafe;

use Composer\InstalledVersions;
use Ovos\Application;
use Ovos\ArrayObject;
use Ovos\Cache\Prefixer;
use Ovos\Client;
use Ovos\Container\ArrayObject as InjectArrayObject;
use Ovos\Container\Inject;
use Ovos\Exception\ForbiddenException;
use Ovos\Exception\NotFoundException;
use Ovos\Exception\Priority;
use Ovos\Http\Trace;
use Ovos\Request;
use Ovos\Service;
use Ovos\Service\Auth;
use Ovos\Service\Events;
use Ovos\Service\Session;
use Ovos\Service\Logger;
use ErrorException;
use ReflectionClass;
use SplObjectStorage;
use Throwable;
use Traversable;

use function strtoupper;
use function apcu_add;
use function apcu_delete;
use function apcu_enabled;
use function apcu_exists;
use function apcu_fetch;
use function apcu_inc;
use function apcu_store;
use function array_chunk;
use function array_keys;
use function array_replace;
use function array_slice;
use function array_values;
use function class_exists;
use function count;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt_array;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function filemtime;
use function filesize;
use function fopen;
use function function_exists;
use function gethostname;
use function http_response_code;
use function in_array;
use function intdiv;
use function is_array;
use function is_file;
use function is_int;
use function is_readable;
use function is_scalar;
use function is_string;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function ksort;
use function max;
use function md5;
use function mb_strtolower;
use function mb_substr;
use function min;
use function preg_match;
use function preg_replace;
use function preg_split;
use function realpath;
use function rtrim;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function stripos;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function time;
use function trim;
use function usleep;

use const CURLINFO_RESPONSE_CODE;
use const CURLINFO_SIZE_UPLOAD_T;
use const CURLOPT_CONNECTTIMEOUT_MS;
use const CURLOPT_HTTPHEADER;
use const CURLOPT_NOSIGNAL;
use const CURLOPT_POST;
use const CURLOPT_POSTFIELDS;
use const CURLOPT_RETURNTRANSFER;
use const CURLOPT_TIMEOUT_MS;
use const DIRECTORY_SEPARATOR;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const PHP_RELEASE_VERSION;
use const PREG_SPLIT_NO_EMPTY;

/**
 * Reports collected errors to a central ovos/codesafe instance.
 *
 * Fire-and-forget by contract: every public method swallows all
 * failures and the single HTTP call happens once per request from
 * Application::handleShutdown() with a hard timeout — codesafe
 * must never break or noticeably slow the host application.
 *
 * Project setup (environments.yml):
 *
 *   codesafe:
 *     enabled: yes
 *     url: https://codesafe.example     # instance base URL
 *     key: !ENV CODESAFE[KEY]           # project api_key
 *     log_level: 5                      # send priority <= this (0-7)
 *     timeout_ms: 1000
 *     release: !ENV CODESAFE[RELEASE]   # optional deploy label (git sha, svn rev, …); EMPTY =
 *                                       # the .release stamp beside .env is reported (php cli.php
 *                                       # release stamp, ovos/php-module-system) — a value here wins
 *     environment: staging              # optional deployment stage, sent verbatim. UNSET, the
 *                                       # app's own .env ENV is sent (production included — the
 *                                       # codesafe badges only non-production values)
 *     tags: [shop, eu]                  # optional tags on every event (a list, or one comma string
 *                                       # such as !ENV CODESAFE[TAGS]) — a tenant, a region, a team;
 *                                       # codesafe's TAGS column, one filter per tag. Per-event
 *                                       # tags go into a capture's extra bag as `tags`
 *     rollups: no                       # OPT-IN: per-minute traffic counters (requests,
 *                                       # status/method/route/authed) accumulated in APCu and
 *                                       # POSTed to /api/v1/ingest/rollup once per minute —
 *                                       # codesafe's denominator layer (see Rollup). Needs
 *                                       # url+key AND rollups_enabled on the project;
 *                                       # no APCu means a silent no-op. A text/event-stream
 *                                       # response counts as a request but carries no duration.
 *     otlp_url: ''                      # OPTIONAL: an OpenTelemetry Collector's OTLP/HTTP
 *                                       # logs endpoint VERBATIM (http://collector:4318/v1/logs).
 *                                       # Set -> the batch goes there as OTLP/JSON instead of the
 *                                       # direct ingest; the collector holds the key in
 *                                       # its own exporter, so url/key become optional here. Never
 *                                       # combine with url+key when the collector exports back to
 *                                       # codesafe — errors would double-report.
 *     files:                            # OPTIONAL: the working-copy pass (Untracked; SENDER.md §7 "Files")
 *       web: [public]                   # the web-reachable directories, relative to the working copy
 *                                       # root ('.' = the root itself is the docroot). An untracked or
 *                                       # modified PHP file there is URGENT, elsewhere HIGH. Run from a cron line —
 *                                       # `php cli.php codesafe integrity` (ovos/php-module-system) or
 *                                       # $sender->reportUntracked() — CLI only, never a web request;
 *                                       # needs integrity_enabled on the project (403 says so).
 *     inventory: yes                    # the installed composer packages (vendor/name + version, never a path)
 *                                       # to /api/v1/ingest/inventory once a day and after every composer
 *                                       # install — what codesafe matches against the CVE feeds. Needs url+key,
 *                                       # APCu and cve_enabled on the project (403 says so: asked again a day later).
 *     service: ''                       # OPTIONAL: this deployable's name, where a project is several (an API
 *                                       # beside a worker) with a vendor folder each: codesafe keeps each one's
 *                                       # package list and no report replaces another's. Lower-case letters,
 *                                       # digits, - and _, 32 at most (serviceName()).
 *     shield:                           # the Shield (Ovos\Service\Codesafe\Shield + the controller
 *       detect: yes                     # plugin Ovos\Plugins\Codesafe\Shield in plugins.default.http). detect =
 *       enforce: yes                    # pull this project's live rules from codesafe and OBSERVE every
 *       kill: no                        # request (report a match as shield_observe, block nothing); enforce =
 *       dir: ''                         # answer 403 to a request a PROVEN rule matches (inert without detect);
 *                                       # kill = off entirely, no network — the switch that needs no instance.
 *                                       # detect and enforce are ON unless set to no; without the plugin the
 *                                       # pull runs and nothing is judged;
 *                                       # dir = where shield.json (the durable tier) lives, '' = the system temp
 *                                       # dir. Needs url+key; APCu is the fast tier, the file alone works without.
 *
 * plus "- Codesafe\Sender" in system.services.http and .cli lists.
 *
 * The deploy step tells codesafe a release shipped the minute it does:
 * `$sender->announceRelease()` (SENDER.md §7) — the label the events carry,
 * or the one the caller names, with an optional moment, ref and source. A
 * cron line asks the working copy what nobody committed — untracked files,
 * tracked files that differ, tracked files that are gone:
 * `$sender->reportUntracked()` (Untracked; SENDER.md §7 "Files").
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Sender extends Service
{
	/**
	 * The deploy stamp beside .env — per deployment, machine-written, never
	 * committed (`php cli.php release stamp`); read when codesafe.release is empty
	 */
	public const string RELEASE_FILE = '.release';
	
	/** the label's cap — codesafe's column and its own mb_substr agree on it */
	public const int RELEASE_MAX = 64;
	
	/** the container key: services()->codesafeSender */
	public const string SYMBOL = 'codesafeSender';
	
	/** the config section */
	public const string CONFIG = 'codesafe';
	
	/**
	 * The username fields codesafe masks and keeps encrypted on arrival, as
	 * its Scrubber::USERNAME_PATTERNS. They travel raw; a username field the
	 * application added to the Logger is masked before sending, since
	 * codesafe would store it in clear.
	 */
	public const array USERNAMES = [
		'~^user([_-]?(name|login))?$~i',
		'~^login$~i',
	];
	
	/**
	 * Cap on explicitly captured payloads per flush cycle — an error loop
	 * in a long-running CLI process must not grow the queue without bound
	 * (codesafe's ingest caps batches server-side anyway). The flush-time
	 * Events merge gets its own headroom up to twice this, so uncaught
	 * errors are never starved by a queue already filled with captures.
	 */
	public const int QUEUE_MAX = 100;
	
	/** events in one batch at most: codesafe refuses a bigger batch whole, and a 4xx is never posted again */
	public const int BATCH_MAX = 50;
	
	/** a batch's body at most, bytes: codesafe answers a bigger one 413, so one over it goes in halves */
	public const int BATCH_BYTES = 262144;
	
	/**
	 * Batches one flush posts at most once the client has its response: the
	 * queue's 2 × QUEUE_MAX events are four. Each post waits the transport's
	 * timeout at most (1 s by default); past the bound, and once codesafe has
	 * not taken a batch, the rest are kept in the spool without a post
	 */
	public const int POSTS_MAX = 4;
	
	/**
	 * Batches one flush posts while the client still waits for its response
	 * (waits(): mod_php, CGI): one, the oldest kept batch first in it
	 * (takeKept()), the rest kept for a later request; no kept batch rides
	 * along after it
	 */
	public const int POSTS_WAITING = 1;
	
	/**
	 * How long a batch codesafe did not take waits before its one retry, ms —
	 * after fastcgi_finish_request() only, so the visitor never waits for it;
	 * long enough for a codesafe restart's blip to pass
	 */
	public const int RETRY_DELAY_MS = 1000;
	
	/** the one kind of the app's that counts against a cap of its own (AUTH_SUCCESS_MAX_PER_MINUTE) */
	public const string AUTH_SUCCESS = 'auth_success';
	
	/**
	 * The closed kind vocabulary for type=security events (reportRefusal) —
	 * mirrors codesafe's App::SECURITY_KINDS. A kind outside this list is
	 * a no-op here and refused server-side; the list only ever grows in a
	 * deliberate two-sided change. auth_success is for exactly one case: a
	 * login that SUCCEEDED after recent failures for the same account or
	 * address — never report clean logins.
	 */
	public const array SECURITY_KINDS = [
		'auth_failure',
		self::AUTH_SUCCESS,
		'csrf_reject',
		'permission_denied',
		'rate_limited',
		'validation_refused',
		'privileged_action',
		// the Shield's own (Ovos\Service\Codesafe\Shield): a request a rule
		// matched and let through, one it refused, and a rate rule past its
		// limit — observed, or answered with 429
		'shield_observe',
		'shield_block',
		'shield_rate',
		// a request the Shield let pass and then saw land: what the app did with it
		'shield_landed',
		// a request the Shield would hold, or held and asked codesafe about
		'shield_hold',
	];
	
	/**
	 * Rolling cap on security events across the FPM pool (APCu minute
	 * counter): a credential-stuffing wave is thousands of auth_failures a
	 * minute, and the reporter must not become the flood. Without APCu the
	 * per-request QUEUE_MAX still bounds each batch.
	 *
	 * ACROSS THE POOL, NOT ACROSS INSTALLS: the counter is keyed per install
	 * (see securityKey), because a pool can serve several and a shared
	 * budget means one install's attack wave spends the others' allowance —
	 * and their security events then go unreported, silently, for as long as
	 * the wave lasts.
	 */
	public const int SECURITY_MAX_PER_MINUTE = 60;
	
	/**
	 * The Shield's own cap beside it, on a counter of its own: its reports
	 * (shield_observe, shield_block, shield_rate) follow what an attacker
	 * sends, and a flood of them must not spend the allowance the app's own
	 * auth_failure and csrf_reject events need — the Node sender keeps the
	 * two apart the same way (maxShieldPerMinute)
	 */
	public const int SHIELD_MAX_PER_MINUTE = 60;
	
	/**
	 * auth_success's cap, on a counter of its own: the failed logins of a
	 * guessing wave spend SECURITY_MAX_PER_MINUTE, and the login that succeeds
	 * after them is the report that an account may have been taken. The Node
	 * sender keeps it apart the same way (maxAuthSuccessPerMinute)
	 */
	public const int AUTH_SUCCESS_MAX_PER_MINUTE = 20;
	
	/**
	 * The security limiter's key namespace, beneath the install's own
	 */
	public const string SECURITY_PREFIX = 'ovos:codesafe:security:';
	
	/**
	 * The hello's key namespace, beneath the install's own: `told` holds the
	 * signature last said (a day, or a refused one's back-off), `lock` the
	 * worker saying it now
	 */
	public const string HELLO_PREFIX = 'ovos:codesafe:hello:';
	
	/** how long a said hello stands, and how long a refused one waits */
	public const int HELLO_DAY = 86400;
	
	public const int HELLO_RETRY = 3600;
	
	/**
	 * The inventory's key namespace, beneath the install's own: `told` holds
	 * the installed list's stamp last said, `lock` the worker saying it now
	 */
	public const string INVENTORY_PREFIX = 'ovos:codesafe:inventory:';
	
	/** the APCu keys of the compiled-script snapshot: `next` holds a pool's next one back for an hour */
	public const string COMPILED_PREFIX = 'ovos:codesafe:compiled:';
	
	/** codesafe's InventoryPayload patterns: an item outside them would refuse the whole report */
	public const string INVENTORY_PACKAGE = '~^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$~';
	
	public const string INVENTORY_SLUG = '~^[a-z0-9][a-z0-9._-]{0,99}$~';
	
	public const string INVENTORY_VERSION = '~^[0-9A-Za-z._-]{1,32}$~';
	
	/** what a service's name may not hold: each run of it becomes one dash (serviceName()) */
	public const string SERVICE_OTHER = '~[^a-z0-9_-]+~';
	
	/** a service's name at most, as codesafe's door takes it */
	public const int SERVICE_MAX = 32;
	
	/**
	 * What codesafe's REPLAY needs to re-issue the request that failed
	 * (docs/SENDER.md §context.request): the raw body, its content type and
	 * the headers that change what the application answers. The caps are the
	 * codesafe's own — a body past this is cut, not dropped, since the head of
	 * a body is still a body.
	 */
	public const int BODY_MAX = 16384;
	
	public const int CONTENT_TYPE_MAX = 128;
	
	public const int HEADER_VALUE_MAX = 1024;
	
	public const int HEADERS_MAX = 24;
	
	/** the standard names worth sending; the project's own `x-…` go too (buildHeaders) */
	public const array REQUEST_HEADERS = ['accept', 'accept-language', 'accept-charset', 'accept-encoding',
		'content-type', 'x-requested-with'];
	
	/**
	 * The browser's Fetch Metadata, sent first and as tokens (fetchHeaders()):
	 * codesafe reads them to tell a request a page on another site made a
	 * visitor's browser send (an image, a script) from one the visitor or a
	 * scanner sent. They say how the request was made, nothing about who made it
	 */
	public const array FETCH_HEADERS = ['sec-fetch-site', 'sec-fetch-mode', 'sec-fetch-dest', 'sec-fetch-user'];
	
	/** a Fetch Metadata value's characters at most: each is a short token */
	public const int FETCH_VALUE_MAX = 32;
	
	/**
	 * Never sent: the forwarding family describes the customer's END USER
	 * (their address, the host they asked for), and a replay carrying them
	 * would claim to come from that person — through headers applications
	 * routinely trust for rate limits, geo and access rules.
	 */
	public const array HEADERS_NEVER = ['x-forwarded-for', 'x-forwarded-host', 'x-forwarded-port',
		'x-forwarded-proto', 'x-forwarded-server', 'x-real-ip', 'forwarded',
		// the project key (keyHeaders()) under both names: codesafe reporting its
		// own error would otherwise send the key of the sender whose call it answered
		'x-codesafe-key', 'x-console-key'];
	
	protected ?ArrayObject $config;
	
	/**
	 * Queued payloads, append-only.
	 */
	protected array $queue = [];
	
	/**
	 * Throwables already queued, so the Events service and the Logger hook
	 * never double-report one object. An SplObjectStorage (not spl_object_id
	 * keys): it HOLDS the reference, so a queued throwable cannot be freed
	 * and have its recycled object id collide with a later, different one —
	 * id reuse silently overwrote queued events.
	 */
	protected ?SplObjectStorage $seen = null;
	
	protected static bool $flushing = false;
	
	/** whether this flush posts no more: codesafe has not taken one of its batches */
	protected bool $holding = false;
	
	/** whether this flush took a kept batch along already: one a flush */
	protected bool $carried = false;
	
	/**
	 * The compiled-script report that waits for the pass's report of the same run: `for` that report's scan
	 * id, `at` the snapshot's time, `report` what is sent once codesafe took the pass's own
	 *
	 * @var ?array{for: string, at: int, report: array}
	 */
	protected ?array $compiledPending = null;
	
	/**
	 * Set while terminate() flushes: the response has ended, so the route
	 * that answered it is known. A flush in the middle of a request sends no
	 * route: the error page may still take the request over
	 */
	protected bool $responseEnded = false;
	
	public function boot(Application $app): void
	{
		parent::boot($app);
		$app->getServices()->events->addWriter(new Writer($this), static::SYMBOL);
	}
	
	public function terminate(): void
	{
		$this->responseEnded = true;
		try
		{
			$this->flush();
		}
		finally
		{
			// a service reused by a later application starts mid-request again
			$this->responseEnded = false;
		}
	}
	
	public function __construct(
		#[Inject(Application::CONTAINER_KEY_CONFIG)]
		#[InjectArrayObject(self::CONFIG)]
		?ArrayObject $config,
	)
	{
		$this->config = $config;
	}
	
	/**
	 * The sender's config section out of the application's config — for a
	 * class the container does not build (the Shield plugin)
	 */
	public static function configOf(
		ArrayObject $config,
	): ?ArrayObject
	{
		$section = $config->getPath([self::CONFIG]);
		
		return $section instanceof ArrayObject ? $section : null;
	}
	
	/**
	 * The project key under both header names: X-Codesafe-Key, which every
	 * instance since the rename (2026-09-24) reads, and X-Console-Key, which
	 * one from before it reads alone — a sender cannot know which one it
	 * reports to, so neither goes until every instance has been upgraded
	 */
	public static function keyHeaders(
		string $key,
	): array
	{
		return ['X-Codesafe-Key: ' . $key, 'X-Console-Key: ' . $key];
	}
	
	public function isEnabled(): bool
	{
		if($this->config === null || $this->config->enabled !== true)
		{
			return false;
		}
		
		// either transport suffices: the direct ingest (url + key) or an
		// OTLP collector endpoint (which holds the project key itself)
		return ((string)$this->config->url !== '' && (string)$this->config->key !== '')
			|| $this->getOtlpUrl() !== '';
	}
	
	/**
	 * The collector's OTLP/HTTP logs endpoint — set, the batch is exported
	 * there as OTLP/JSON (Otlp::request) instead of the direct ingest
	 */
	public function getOtlpUrl(): string
	{
		return (string)($this->config?->otlp_url ?? '');
	}
	
	public function getLogLevel(): int
	{
		return (int)($this->config?->log_level ?? Priority::NOTICE);
	}
	
	/**
	 * Whether to attach a few source lines around each throw location
	 * (codesafe.source_context, default on). Off means the source files
	 * are never even read — for projects that must not ship code lines
	 * off-box.
	 */
	public function capturesSource(): bool
	{
		return ($this->config?->source_context ?? true) !== false;
	}
	
	/**
	 * How much of a request BODY leaves this application (codesafe.request_body):
	 * off | structure, defaulting to `structure` (`full` reads as `structure`).
	 *
	 * There was no switch at all before 2026-09-21 — the body was read on every
	 * non-GET report, 16 KB of it, at every log level, and nothing could turn it
	 * off. Validated through Body::mode(), so a typo in the yml reads as the
	 * default rather than silently disabling the reduction.
	 */
	public function requestBodyMode(): string
	{
		return Body::mode((string)($this->config?->request_body ?? Body::MODE_STRUCTURE));
	}
	
	/**
	 * Start building an arbitrary event bound to this sender. A thrown
	 * exception is optional — set a message, extras and context overrides, then
	 * call Event::capture(). Reachable through the container from anywhere:
	 * container()->get(Sender::SYMBOL)->event() (or services()->codesafeSender).
	 */
	public function event(): Event
	{
		return new Event($this);
	}
	
	/**
	 * Queue an arbitrary event. The single HTTP flush still happens once per
	 * request from Application::handleShutdown().
	 */
	public function capture(
		Event $event,
	): static
	{
		if($this->isEnabled() === false)
		{
			return $this;
		}
		
		try
		{
			$this->enqueue($event, self::QUEUE_MAX);
		}
		catch(Throwable)
		{
			// never break the host application
		}
		
		return $this;
	}
	
	public function captureException(
		Throwable $event,
		array $extra = [],
		?int $priority = null,
	): static
	{
		return $this->capture(
			$this->event()
				->exception($event)
				->extras($extra)
				->priority($priority),
		);
	}
	
	public function captureMessage(
		string $message,
		int $priority = Priority::NOTICE,
		array $extra = [],
	): static
	{
		return $this->capture(
			$this->event()
				->message($message)
				->priority($priority)
				->extras($extra),
		);
	}
	
	/**
	 * Reports a not-found access event as a type=404 report (priority 6, INFO).
	 * codesafe groups these apart from application errors, never turns them
	 * into issues, and its per-project report_404 switch decides acceptance.
	 * No-op unless codesafe.report_404 is enabled here. The path defaults to the
	 * current request URI and the query string is dropped so distinct probes
	 * stay distinct while one hammered path folds together.
	 */
	public function capture404(
		string $path = '',
		array $extra = [],
	): static
	{
		if($this->reports404() === false || $this->isEnabled() === false)
		{
			return $this;
		}
		
		try
		{
			if(count($this->queue) < self::QUEUE_MAX)
			{
				$this->queue[] = $this->payload404($path, $extra);
			}
		}
		catch(Throwable)
		{
			// never break the host application
		}
		
		return $this;
	}
	
	/**
	 * Whether not-found access events are reported as type=404 (opt-in per app)
	 */
	protected function reports404(): bool
	{
		return $this->config?->report_404 === true;
	}
	
	/**
	 * Reports a refusal or audit line as a type=security event. codesafe
	 * groups these apart from application errors, stores each at its kind's
	 * default severity (a refusal INFO, auth_success WARNING) and gates them
	 * by its per-project security_events switch — NOT by accept_priority, so a
	 * project tuned stricter than INFO still receives them. Placing this call
	 * is the app-side opt-in; there is no config switch here on purpose.
	 *
	 * $priority is the application's word that THIS one matters — a failed
	 * login on an admin account, a magic link whose account is gone: a more
	 * severe value (0-7, Priority::*) is stored as given, so it becomes an
	 * issue under the project's issue threshold and an alert under its alert
	 * threshold; a less severe one is ignored, a kind never drops below its
	 * default. null leaves the kind's default (codesafe
	 * docs/plans/sender-security-priority.md).
	 *
	 *   $sender->reportRefusal('auth_failure', 'login failed',
	 *       [], ['userId' => (string)$user->id], Priority::ERROR);
	 *
	 * Unknown kinds are ignored. Put usernames in structured fields so the server
	 * can recognize them; a username in the message is masked with maskName(),
	 * since codesafe cannot recognize it there. Never include a credential.
	 *
	 * $context is the per-event word on the request context, merged over the
	 * base the flush builds (array_replace — the caller wins). Its case is
	 * the ACCOUNT: name it as `userId` (the internal id, never the login
	 * name) wherever the application knows who — the login that just
	 * succeeded is reported before the session holds the user, so the Auth
	 * service cannot supply it there. codesafe groups a security event by
	 * kind and account, never by its masked line.
	 *
	 *   $sender->reportRefusal('auth_success',
	 *       'login succeeded after 3 recent failures',
	 *       ['failures' => 3], ['userId' => (string)$user->id]);
	 */
	public function reportRefusal(
		string $kind,
		string $message = '',
		array $extra = [],
		array $context = [],
		?int $priority = null,
	): static
	{
		if($this->isEnabled() === false
			|| in_array($kind, self::SECURITY_KINDS, true) === false
			|| $this->allowKind($kind) === false)
		{
			return $this;
		}
		
		try
		{
			if(count($this->queue) < self::QUEUE_MAX)
			{
				$this->queue[] = $this->payloadSecurity($kind, $message, $extra, $context, $priority);
			}
		}
		catch(Throwable)
		{
			// never break the host application
		}
		
		return $this;
	}
	
	/** A value that is one e-mail address and nothing else, as Codesafe finds one in a text. */
	protected const string PROSE_EMAIL_PATTERN = '~^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$~iD';
	
	/**
	 * A login name for a reportRefusal() message ("login failed for …"). An
	 * e-mail address is returned as typed: Codesafe finds an address anywhere
	 * in a text, masks its local part, keeps the domain and stores the
	 * original encrypted. Anything else is masked here (bob -> b**, marcin ->
	 * m***i*), because Codesafe cannot tell that a bare name in a sentence is
	 * one. The account itself belongs in the context, as userId.
	 */
	public static function proseName(
		string $name,
	): string
	{
		return preg_match(self::PROSE_EMAIL_PATTERN, $name) === 1
			? $name
			: Logger::maskName($name);
	}
	
	/**
	 * The same as proseName(), under the name call sites already use.
	 */
	public static function maskName(
		string $value,
	): string
	{
		return self::proseName($value);
	}
	
	/**
	 * A type=security payload: the KIND as the event's className (the field
	 * codesafe indexes, filters and fingerprints by), the human line as
	 * the message — falling back to the kind itself, so a call without a
	 * message still names its event — the caller's context overrides (the
	 * account), which the flush merges over the base it builds, and the
	 * caller's priority clamped to 0-7, INFO without one (below every kind's
	 * default, so codesafe applies the default)
	 */
	protected function payloadSecurity(
		string $kind,
		string $message,
		array $extra,
		array $context = [],
		?int $priority = null,
	): array
	{
		$message = $message === '' ? $kind : mb_substr($message, 0, 512);
		
		$payload = Payload::fromMessage($message,
			$priority === null ? Priority::INFO : max(Priority::EMERGENCY, min(Priority::DEBUG, $priority)), $extra);
		$payload['type'] = 'security';
		$payload['kind'] = 'security';
		$payload['events'] = [[
			'message' => $message,
			'className' => $kind,
			'file' => '',
			'line' => 0,
			'backtrace' => '',
			'previous' => false,
		]];
		if($context !== [])
		{
			$payload['context'] = $context;
		}
		
		return $payload;
	}
	
	/**
	 * The rolling pool-wide cap (APCu minute counter, created with a TTL so
	 * quiet minutes leave nothing behind). No APCu means no cross-request
	 * cap — same standing as 404 reporting, where QUEUE_MAX per request is
	 * the only bound.
	 */
	protected function allowSecurity(): bool
	{
		$key = self::securityKey(self::cachePrefix($this->app ?? null), intdiv(time(), 60));
		
		return static::withinBudget($key, self::SECURITY_MAX_PER_MINUTE);
	}
	
	/**
	 * The Shield's reports' cap (SHIELD_MAX_PER_MINUTE), on a minute counter
	 * apart from allowSecurity()'s, on the same terms
	 */
	protected function allowShield(): bool
	{
		$key = self::securityKey(self::cachePrefix($this->app ?? null), intdiv(time(), 60), true);
		
		return static::withinBudget($key, self::SHIELD_MAX_PER_MINUTE);
	}
	
	/**
	 * auth_success's cap (AUTH_SUCCESS_MAX_PER_MINUTE), on a minute counter
	 * apart from the two above, on the same terms
	 */
	protected function allowAuthSuccess(): bool
	{
		$prefix = self::cachePrefix($this->app ?? null);
		$key = self::securityKey($prefix, intdiv(time(), 60), lane: self::AUTH_SUCCESS);
		
		return static::withinBudget($key, self::AUTH_SUCCESS_MAX_PER_MINUTE);
	}
	
	/**
	 * Whether the counter a kind counts against has room: the Shield's for
	 * its kinds, auth_success's own, and the app's for every other kind
	 */
	protected function allowKind(
		string $kind,
	): bool
	{
		if(str_starts_with($kind, 'shield_'))
		{
			return $this->allowShield();
		}
		
		return $kind === self::AUTH_SUCCESS
			? $this->allowAuthSuccess()
			: $this->allowSecurity();
	}
	
	/** one more on an APCu minute counter (created with a TTL), and whether it is still within $max; true without APCu */
	protected static function withinBudget(
		string $key,
		int $max,
	): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return true;
		}
		
		$ok = false;
		$count = apcu_inc($key, 1, $ok, 120);
		
		return $count === false || $count <= $max;
	}
	
	/**
	 * The minute counter's APCu key: the install's configured cache prefix
	 * in front of SECURITY_PREFIX, joined by the same Cache\Prefixer the
	 * cache stores use. APCu belongs to the whole FPM pool, so without the
	 * install's own namespace two of them share one budget. $lane names a
	 * counter beside the app's (a kind with a cap of its own); the Shield's
	 * is `shield`.
	 */
	public static function securityKey(
		?string $prefix,
		int $minute,
		bool $shield = false,
		string $lane = '',
	): string
	{
		// the Shield's counter and a kind's own beside the app's, under the same namespace
		$lane = $shield ? 'shield' : $lane;
		
		return (new Prefixer($prefix !== '' ? $prefix : null))
			->prefix(self::SECURITY_PREFIX . ($lane === '' ? '' : $lane . ':') . $minute);
	}
	
	/**
	 * A routing miss — the router's FileNotFoundException, a controller or an
	 * action nobody has, an app's own NotFoundException — is a 404 whatever
	 * the switch says: the type=404 payload where the app opted into 404
	 * reporting (report_404), nothing at all where it did not. Never an
	 * application error. It used to fall through to the error payload when
	 * the switch was off, and codesafe's FLEET read a site FAILING at 52% on
	 * an hour of a scanner's probes (bo2go, 2026-10-05): a 404 is the attack
	 * layer's row, not the site failing a request, and an app that said "no
	 * 404 reports" meant none — not "as errors". Covers the Events-service
	 * merge (where framework 404s arrive) and an explicit capture alike.
	 */
	protected function payloadNotFound(
		NotFoundException $throwable,
	): ?array
	{
		return $this->reports404() ? $this->payload404('', [], $throwable) : null;
	}
	
	/**
	 * Whether the throwable records an access event — request noise caused by
	 * the client, not an application error — that counts whatever the app
	 * opted into (a routing miss is payloadNotFound()'s, behind report_404). A
	 * request-startup refusal — PHP dropping a malformed multipart body before
	 * any userland code ran, the signature of upload-exploit scanners — always
	 * counts: the application never had a say, so it must not be blamed. PHP
	 * emits the "PHP Request Startup: " prefix only for errors raised during
	 * that phase; handleShutdown() delivers them here as the ErrorException
	 * built from error_get_last().
	 */
	protected function isAccessEvent(
		?Throwable $throwable,
	): bool
	{
		return $throwable instanceof ErrorException
			&& str_starts_with($throwable->getMessage(), 'PHP Request Startup: ');
	}
	
	/**
	 * A type=404 payload (INFO priority). With a throwable its own message is
	 * preserved — the router's subtype detail ("File not found: …", a controller
	 * miss) — instead of being flattened; without one the request path becomes
	 * the message. The query is dropped either way so 404 fingerprints stay
	 * stable (distinct paths distinct, one path's repeats fold). The message is
	 * attacker-influenced text: display surfaces must escape it (the SPA does so
	 * via Lit; server-rendered views via View::escape).
	 */
	protected function payload404(
		string $path = '',
		array $extra = [],
		?Throwable $throwable = null,
	): array
	{
		if($throwable !== null)
		{
			// preserve the exact message the router threw ("File not found: …",
			// a controller miss, and so on) instead of flattening every 404 to
			// the same text — that subtype detail is the point of reporting them
			$message = $throwable->getMessage();
		}
		else
		{
			if($path === '')
			{
				$path = (string)($_SERVER['REQUEST_URI'] ?? '');
			}
			
			// drop the query so distinct probes stay distinct while one hammered
			// path folds together
			$mark = strpos($path, '?');
			if($mark !== false)
			{
				$path = substr($path, 0, $mark);
			}
			
			$message = '404 Not Found: ' . $path;
		}
		
		$payload = Payload::fromMessage(
			mb_substr($message, 0, 512),
			Priority::INFO,
			$extra,
		);
		$payload['type'] = '404';
		$payload['kind'] = 'not_found';
		
		return $payload;
	}
	
	/**
	 * Queues one event, deduping throwables by live object identity.
	 * offsetExists/offsetSet, not contains/attach — the aliases are
	 * deprecated in PHP 8.5 and the promoted deprecation would land in the
	 * capture catch, silently dropping the event. The storage HOLDS the
	 * reference, so a queued throwable cannot be freed and have its recycled
	 * object id collide with a later, different one. An event without a
	 * throwable cannot be deduped by identity — it is queued up to the limit.
	 */
	protected function enqueue(
		Event $event,
		int $limit,
	): void
	{
		$this->seen ??= new SplObjectStorage;
		$throwable = $event->getThrowable();
		
		if($throwable !== null && $this->seen->offsetExists($throwable))
		{
			return;
		}
		
		if(count($this->queue) >= $limit)
		{
			return;
		}
		
		// build the payload BEFORE marking the event as seen: if construction
		// throws, a pre-marked event would count as already queued for the
		// rest of the request and never get another chance
		$payload = match(true)
		{
			$throwable instanceof NotFoundException => $this->payloadNotFound($throwable),
			$this->isAccessEvent($throwable) => $this->payload404('', [], $throwable),
			$throwable instanceof ForbiddenException => $this->payloadRefusal($throwable),
			default => $event->toPayload(),
		};
		
		if($throwable !== null)
		{
			$this->seen->offsetSet($throwable);
		}
		
		if($payload !== null)
		{
			$this->queue[] = $payload;
		}
	}
	
	/**
	 * A ForbiddenException is a refusal, never an application error (codesafe's
	 * failure-mode audit, D2): the request was told no — the CLI-only gate
	 * (Controller\Cli::preDispatch) answering a scanner's `GET /stats/summary`,
	 * an app's own 403 — and reported as an ERROR it opened an issue per path.
	 * It goes as the `permission_denied` security event, INFO, within the same
	 * per-minute cap as reportRefusal(); past the cap, or where codesafe takes no
	 * security events, it is not reported at all — and still not as an error.
	 */
	protected function payloadRefusal(
		ForbiddenException $refusal,
	): ?array
	{
		return $this->allowSecurity()
			? $this->payloadSecurity('permission_denied', $refusal->getMessage(), [])
			: null;
	}
	
	/**
	 * Builds and posts the batches. Application::handleShutdown() invokes this
	 * explicitly after the response and the post-response callbacks — for
	 * EVERY request, so uncaught errors that reached only the Events service
	 * are reported even when nothing was captured through the sender. Every
	 * event goes, in batches of BATCH_MAX events and BATCH_BYTES at most,
	 * POSTS_MAX of them posted (POSTS_WAITING while the client waits); the
	 * rest wait in the spool, in parts it takes. A kept batch is never merged
	 * with the request's own events: it goes alone, as it was kept, after a
	 * post of the request's own was taken, or on a request with nothing of
	 * its own whose client the application released (carry()).
	 */
	public function flush(): void
	{
		// re-entrancy guard: the outer call owns the queue, leave it intact
		if(self::$flushing)
		{
			return;
		}
		
		// the traffic rollup rides the same shutdown hook: one apcu_inc set
		// per request, a POST only when a minute boundary was crossed — and
		// the same silence contract, so it runs before anything can bail
		try
		{
			// the Shield's per-rule hits ride the fragment (the kernel store's
			// counters for the minute being shipped) — the hook costs nothing
			// while the shield is off
			$shield = new Shield($this->config, self::cachePrefix($this->app));
			(new Rollup($this->config, self::cachePrefix($this->app),
				static fn(int $minute): array => $shield->hits($minute),
				// the answer says the Shield's ruleset version: a changed one is pulled on this tick
				static fn(string $answer): bool => $shield->nudge(self::shieldVersion($answer))))
				->observe($this->app);
		}
		catch(Throwable)
		{
			// never break the host application
		}
		
		// the Shield's pull rides the same tick: one APCu read per request,
		// a conditional GET only when its interval is due and under its own
		// lock — the same silence contract
		try
		{
			if($this->app !== null && $this->app->isInterfaceCli() === false)
			{
				(new Shield($this->config, self::cachePrefix($this->app)))->pull();
			}
		}
		catch(Throwable)
		{
			// never break the host application
		}
		
		// the hello rides the same tick (codesafe docs/plans/project-features-live.md):
		// one apcu_add per request, a POST once a day per pool and at once when
		// a switch changed — the same silence contract
		try
		{
			if($this->app !== null && $this->app->isInterfaceCli() === false)
			{
				$this->maybeHello();
			}
		}
		catch(Throwable)
		{
			// never break the host application
		}
		
		// the inventory too: one stat and one apcu_fetch per request, the list
		// built and posted once a day per pool and after every composer install
		try
		{
			if($this->app !== null && $this->app->isInterfaceCli() === false)
			{
				$this->maybeInventory();
			}
		}
		catch(Throwable)
		{
			// never break the host application
		}
		
		// the compiled-script snapshot too: one APCu read per request, OPcache read once an hour per pool
		try
		{
			if($this->app !== null && $this->app->isInterfaceCli() === false)
			{
				$this->maybeCompiled();
			}
		}
		catch(Throwable)
		{
			// never break the host application
		}
		
		// disabled: drop anything queued so it cannot pile up in a
		// long-lived service or bleed into a later request (the Events
		// service is drained by handleShutdown() after all post-response
		// consumers ran — not here, where it would starve the profiler)
		if($this->isEnabled() === false)
		{
			$this->queue = [];
			$this->seen = null;
			
			return;
		}
		
		self::$flushing = true;
		$this->holding = false;
		$this->carried = false;
		
		try
		{
			$posts = 0;
			$waits = $this->waits();
			$queued = $this->buildBatch();
			// nothing of its own: one kept batch alone, only where the application released the client
			if($queued === [] && $this->released())
			{
				$this->carry();
			}
			foreach(array_chunk($queued, self::BATCH_MAX) as $batch)
			{
				foreach($this->parts($batch, self::BATCH_BYTES) as [$json, $errors])
				{
					// past the bound, or once codesafe has not taken a batch: kept for a later request in parts the spool takes, never posted now
					if($this->holding || $posts >= ($waits ? self::POSTS_WAITING : self::POSTS_MAX))
					{
						foreach($this->parts($errors, Spool::MAX_BATCH_BYTES) as [$part])
						{
							$this->spool()?->keep($part);
						}
						
						continue;
					}
					try
					{
						$this->send($json);
					}
					catch(Throwable)
					{
						// a post that threw may have gone out: unknown, never sent again, and the rest kept
						$this->unknown();
					}
					$posts++;
				}
			}
		}
		catch(Throwable)
		{
			// silence is the contract
		}
		finally
		{
			$this->queue = [];
			$this->seen = null;
			self::$flushing = false;
		}
	}
	
	/**
	 * A batch in parts, each its body as posted (JSON or OTLP) and its
	 * events: the batch whole, or halved until each body is within $bytes or
	 * holds one event
	 *
	 * @param list<array> $errors
	 * @return list<array{string, list<array>}>
	 */
	protected function parts(
		array $errors,
		int $bytes,
	): array
	{
		$json = (string)json_encode($this->getOtlpUrl() !== '' ? Otlp::request($errors) : $errors,
			JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
		if(count($errors) < 2 || strlen($json) <= $bytes)
		{
			return [[$json, $errors]];
		}
		$half = intdiv(count($errors), 2);
		
		return [...$this->parts(array_slice($errors, 0, $half), $bytes), ...$this->parts(array_slice($errors, $half), $bytes)];
	}
	
	/**
	 * Merges the Events service's uncaught throwables into the queue, then
	 * filters by log level and decorates each surviving payload with the
	 * request/CLI context and the deploy label — the finished v1 batch.
	 *
	 * @return array[]
	 */
	protected function buildBatch(): array
	{
		// merge uncaught errors collected by the Events service — read
		// only: other post-response consumers (the profiler stream) still
		// need the events; the Application drains them after the chain.
		// The merge gets headroom past QUEUE_MAX so uncaught errors are
		// not starved by a queue already filled with explicit captures,
		// while an error loop stays bounded; enqueue() dedupes via $seen.
		$events = $this->container->get(Events::SYMBOL);
		foreach($events as $event)
		{
			if($event instanceof Throwable === false)
			{
				continue;
			}
			
			try
			{
				$this->enqueue($this->event()->exception($event), self::QUEUE_MAX * 2);
			}
			catch(Throwable)
			{
				// one unqueueable event must not abort the whole flush —
				// the batch built so far (and the queue) still goes out
			}
		}
		
		$logLevel = $this->getLogLevel();
		$context = null;
		// secrets are dropped here; e-mail addresses and the usernames codesafe
		// knows travel raw, since codesafe masks them and keeps the original
		// encrypted for an audited reveal and a replay
		$logger = $this->getLogger()->keepingIdentities(self::USERNAMES);
		
		// the deploy label (git sha, svn revision, any string): codesafe.release,
		// else the .release stamp — constant across the batch, read once
		$release = self::currentRelease($this->config?->release ?? null);
		// deployment stage: an explicit codesafe.environment wins, otherwise
		// the app's own env name — production included (codesafe stores
		// and filters it, but only badges anything else)
		$environment = $this->environment();
		// the tags a deployment stamps on every event (codesafe.tags): a
		// tenant, a region, a team — constant across the batch
		$tags = $this->tags();
		// the machine under the name its rollups come under (Rollup::payload()): codesafe tells by
		// it on which of a project's servers an error is — constant across the batch
		$server = Rollup::hostName((string)gethostname());
		
		$errors = [];
		foreach($this->queue as $payload)
		{
			// a 404 access event and a security event ride the INFO band but
			// are KINDS, not severities — the log_level gate (a severity
			// filter) must not drop them (security used to fall through it:
			// a log_level below INFO silently lost every reportRefusal)
			if(($payload['kind'] ?? 'error') === 'error'
				&& $payload['priority'] > $logLevel)
			{
				continue;
			}
			
			$context ??= $this->buildContext($logger);
			
			// codesafe's three axes (ovos/codesafe 2026-09): what ran the
			// code, how it was entered, what the record IS. `type` is the
			// legacy slot older instances read (http/cli/404/security) and
			// stays beside them until every instance has updated
			$payload['runtime'] = 'php';
			$payload['entry'] = $context['entry'];
			$payload['kind'] ??= 'error';
			// respect a type the payload already carries (404, security);
			// otherwise take the request-derived type (http/cli)
			$payload['type'] ??= $context['type'];
			// per-event context overrides win over the auto-built base;
			// extras are scrubbed like request variables (secrets dropped,
			// identities kept for codesafe's vault) — the WP sender and the
			// JS clients do the same. The Shield's matched fragment is the
			// request's own text, so it gets the text pass as well: a pattern
			// that matched a form carries the pairs around the match
			$extra = $logger->remove($payload['extra']);
			if(is_string($extra['matched'] ?? null))
			{
				$extra['matched'] = $logger->removeText($extra['matched']);
			}
			// a name the application gave stays; a machine without a usable name says none
			if($server !== '')
			{
				$extra+= ['server' => $server];
			}
			$payload['context'] = array_replace($context['context'],
					$payload['context'] ?? [])
				+ ['extra' => $extra];
			unset($payload['extra']);
			
			if($release !== '')
			{
				$payload['release'] = $release;
			}
			
			if($environment !== '')
			{
				$payload['environment'] = $environment;
			}
			
			if($tags !== [])
			{
				$payload['tags'] = $tags;
			}
			
			$errors[] = $payload;
		}
		
		return $errors;
	}
	
	/**
	 * @return array{type: string, context: array}
	 */
	protected function buildContext(
		Logger $logger,
	): array
	{
		$isCli = $this->app->isInterfaceCli();
		
		$context = [
			// dir is a TAG on codesafe's side — the rtrim keeps the value
			// separator-free at the end so every sender agrees on one form;
			// BASE_DIR itself always ends with DIRECTORY_SEPARATOR
			'dir' => rtrim(BASE_DIR, DIRECTORY_SEPARATOR),
			// correlates every error of this request/run in codesafe —
			// across services when an inbound traceparent is propagated
			'traceId' => Trace::id(),
		];
		
		if($isCli)
		{
			$context['host'] = (string)($this->app->getConfig()->system->domain ?? '');
			$context['args'] = isset($_SERVER['argv'])
				? $logger->removeFromArgs(array_values((array)$_SERVER['argv']))
				: [];
		}
		else
		{
			$context['host'] = (string)($_SERVER['HTTP_HOST'] ?? '');
			// secrets travel in query strings and paths too — scrub the url
			// copies the same way request.get is scrubbed (identities kept)
			$context['uri'] = $logger->removeFromUrl((string)($_SERVER['REQUEST_URI'] ?? ''));
			$context['method'] = (string)($_SERVER['REQUEST_METHOD'] ?? '');
			$context['referer'] = $logger->removeFromUrl((string)($_SERVER['HTTP_REFERER'] ?? ''));
			$context['ip'] = (string)Client::getIp();
			$context['ua'] = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
			
			// the status the response ENDED with (codesafe contract: context.status,
			// docs/SENDER.md). This runs at the shutdown flush, after the response
			// went out, so the SAPI has the final word: 500 for an uncaught
			// exception's error page, 404 for a not-found route, 200 for an
			// exception caught and answered. Where nothing answers — the CLI SAPI —
			// no key: codesafe never guesses one, and neither does the sender
			$status = $this->responseStatus();
			if($status !== null)
			{
				$context['status'] = $status;
			}
			
			// the route that answered (codesafe contract: context.route,
			// docs/SENDER.md): the rollup's name for this request, the
			// dispatched controller and the method its action resolved to
			// (Rollup::routeOf()), never the URI. Before the rollup's
			// per-minute cap, so past it the event keeps the name the traffic
			// row folds into __other. Only once the response ended; where it
			// cannot be told, no key rather than a default
			if($this->responseEnded)
			{
				try
				{
					$request = $this->app->getRequest();
					// a plugin that answered before the action (a CSRF refusal, a
					// Shield block, a page from the cache) leaves the handler's
					// route on the request, though the handler never ran; the
					// rollup still counts the request under it. The flag is read
					// here, whoever set it: one set after the action leaves the
					// route out too
					if($request->getDispatchedController()?->isDispatched() !== true)
					{
						// routeFor() only asks whether the status is 404, so the status
						// above (false where there is none) answers as
						// http_response_code() would, and a test can script it
						$route = Rollup::routeFor($status ?? false, $request);
						// the rollup counts __unmatched as it is; the event says it
						// only where codesafe would read it right
						if($route !== '__unmatched' || $this->sendsUnmatched($status, $request))
						{
							$context['route'] = $route;
						}
					}
				}
				catch(Throwable)
				{
					// no route rather than a guessed one
				}
			}
			
			// where the EDGE says the visitor is (codesafe contract:
			// context.country, docs/SENDER.md). A CDN in front of the
			// application resolved the client's country to route the request at
			// all, so its header is both free and better than a monthly table —
			// and it describes the real client even where the app sees a proxy.
			// Absent without a CDN, and codesafe falls back to its own table
			$country = self::edgeCountry();
			if($country !== '')
			{
				$context['country'] = $country;
			}
			
			// handler-agnostic: the native session machinery (and its
			// session_id()) never runs under the json handler
			// resolved, never asked of Services (see the Auth lookup below)
			$session = $this->container->resolve(Session::SYMBOL);
			if($session instanceof Session
				&& ($sessionId = $session->getId()) !== null)
			{
				$context['sessionId'] = $sessionId;
			}
			
			// the signed-in account, when the application put its user into
			// the Auth service: context.userId, codesafe's indexed user_id
			// — who an error happened to, and for a security event the
			// account that IS the case (ovos/codesafe docs/plans/security-
			// event-identity.md). The internal id, never the login name.
			// Resolved, never asked of Services: Services::get() registers a
			// Disabled placeholder under a key nobody registered, and in an
			// application without an Auth service that placeholder then stood
			// where a later injection of the real one expected an Auth
			$auth = $this->container->resolve(Auth::SYMBOL);
			if($auth instanceof Auth && $auth->hasUser() && isset($auth->getUser()->id))
			{
				$context['userId'] = (string)$auth->getUser()->id;
			}
			
			$context['request'] = $this->buildRequest($logger);
		}
		
		return [
			'type' => $isCli ? 'cli' : 'http',
			'entry' => $isCli ? 'cli' : 'web',
			'context' => $context,
		];
	}
	
	/**
	 * Whether context.route may say __unmatched. On a 2xx codesafe reads it
	 * as a request no handler took that the error page answered, and marks
	 * no served exploit attempt for it, so there it needs the miss itself:
	 * nothing dispatched, and the router's or the dispatcher's
	 * NotFoundException among the collected events. Project route resolvers
	 * run before a miss, so this says the dispatcher found no handler, not
	 * that no project code saw the request.
	 */
	protected function sendsUnmatched(
		?int $status,
		Request $request,
	): bool
	{
		// any other status, or none, is not read as an error page's answer
		if($status === null || $status < 200 || $status > 299)
		{
			return true;
		}
		
		// a handler was dispatched and answered; only its action does not resolve
		if($request->getDispatchedController() !== null)
		{
			return false;
		}
		
		// still collected: the application clears them only after every
		// service's terminate(), this flush included
		$events = $this->app->getServices()->events;
		if($events instanceof Events === false)
		{
			return false;
		}
		
		// without the miss on record, code before the dispatcher answered
		foreach($events->toArray() as $event)
		{
			if($event instanceof NotFoundException)
			{
				return true;
			}
		}
		
		return false;
	}
	
	/**
	 * http_response_code() as an int in the HTTP range, null otherwise (false
	 * under the CLI SAPI, or a value nothing would send) — its own method so
	 * a test can script what the SAPI would answer
	 */
	/**
	 * The country a CDN in front of this application put on the request:
	 * Cloudflare's CF-IPCountry, CloudFront's CloudFront-Viewer-Country. An
	 * ISO-3166 alpha-2 code, or '' where there is no edge or it could not say.
	 *
	 * Cloudflare's two non-countries are dropped rather than passed on: XX is
	 * "could not tell", and T1 means the request came out of Tor — true and
	 * interesting, but not a country, and a field called country must not
	 * carry it.
	 */
	protected static function edgeCountry(): string
	{
		foreach(['HTTP_CF_IPCOUNTRY', 'HTTP_CLOUDFRONT_VIEWER_COUNTRY'] as $header)
		{
			$value = strtoupper(trim((string)($_SERVER[$header] ?? '')));
			if(preg_match('~^[A-Z]{2}$~', $value) === 1 && $value !== 'XX' && $value !== 'T1')
			{
				return $value;
			}
		}
		
		return '';
	}
	
	protected function responseStatus(): ?int
	{
		return self::statusOf(http_response_code());
	}
	
	/**
	 * What http_response_code() answered, as the context value or nothing:
	 * an int in the HTTP range 100..599 passes, false (no SAPI status) and
	 * anything outside the range does not
	 */
	public static function statusOf(
		mixed $status,
	): ?int
	{
		return is_int($status) && $status >= 100 && $status <= 599 ? $status : null;
	}
	
	/**
	 * The Logger service carries the shared scrub patterns; a bare instance
	 * (the scrub methods never touch its injected services) still scrubs
	 * fine when the container cannot deliver the service
	 */
	protected function getLogger(): Logger
	{
		try
		{
			return $this->container->get(Logger::SYMBOL);
		}
		catch(Throwable)
		{
			return new Logger;
		}
	}
	
	/**
	 * Request variables, redacted with the Logger patterns
	 * (codesafe scrubs again server-side as a backstop).
	 *
	 * Beside get/post this logs what codesafe's REPLAY needs to re-issue
	 * the request that failed (docs/SENDER.md §context.request): the raw
	 * BODY with its content type, and the request headers that change what
	 * the application answers. A JSON API call's $_POST is EMPTY — the body
	 * is a stream PHP never populates — so without these a replay of it is a
	 * bare method and URL, which is a different request wearing the same
	 * name.
	 */
	protected function buildRequest(
		Logger $logger,
	): array
	{
		$request = [];
		
		try
		{
			if(!empty($_GET))
			{
				$request['get'] = $logger->remove($_GET);
			}
			if(!empty($_POST))
			{
				$request['post'] = $logger->remove($_POST);
			}
			
			$contentType = trim((string)($_SERVER['CONTENT_TYPE'] ?? ''));
			if($contentType !== '')
			{
				$request['contentType'] = mb_substr($contentType, 0, self::CONTENT_TYPE_MAX);
			}
			
			// PARSED, not pattern-matched (Codesafe\Body). The flat search this
			// replaces had six holes, all from reading a structured document as
			// free text. The URI decides first: an endpoint whose purpose is to
			// receive a password sends no body whatever the mode says.
			$body = $this->readBody($contentType);
			if($body !== '')
			{
				$reduced = Body::redact(
					$logger,
					$body,
					$contentType,
					$this->requestBodyMode(),
					(string)($_SERVER['REQUEST_URI'] ?? ''),
				);
				
				if($reduced !== null)
				{
					$request['body'] = $reduced;
				}
			}
			
			$headers = $this->buildHeaders($logger);
			if($headers !== [])
			{
				$request['headers'] = $headers;
			}
		}
		catch(Throwable)
		{
			// scrubbing failed — send without request variables
		}
		
		return $request;
	}
	
	/**
	 * The raw request body, capped — php://input is re-readable for every
	 * content type EXCEPT multipart/form-data, which is skipped anyway: a
	 * file upload's body is megabytes of binary and $_POST already carries
	 * its fields. Read lazily, so a GET costs nothing.
	 */
	protected function readBody(
		string $contentType,
	): string
	{
		if(($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
			|| stripos($contentType, 'multipart/form-data') !== false)
		{
			return '';
		}
		
		$handle = @fopen('php://input', 'rb');
		if($handle === false)
		{
			return '';
		}
		
		try
		{
			return (string)stream_get_contents($handle, self::BODY_MAX);
		}
		finally
		{
			fclose($handle);
		}
	}
	
	/**
	 * The request headers worth sending: the ones that change what the
	 * application ANSWERS, plus the project's own X- names — never a cookie,
	 * an authorization or anything else the Logger calls secret by name. The
	 * codesafe applies the same allow list again on write. The browser's
	 * Fetch Metadata goes first, so the cap never pushes it out.
	 *
	 * @return array<string, string>
	 */
	protected function buildHeaders(
		Logger $logger,
	): array
	{
		$headers = self::fetchHeaders($_SERVER);
		foreach($_SERVER as $key => $value)
		{
			if(count($headers) >= self::HEADERS_MAX)
			{
				break;
			}
			if(is_string($key) === false || is_scalar($value) === false
				|| str_starts_with($key, 'HTTP_') === false)
			{
				continue;
			}
			$name = strtolower(str_replace('_', '-', substr($key, 5)));
			if(in_array($name, self::REQUEST_HEADERS, true) === false
				&& str_starts_with($name, 'x-') === false)
			{
				continue;
			}
			// the secret names are the Logger's, so one list governs both
			if(in_array($name, self::HEADERS_NEVER, true) || $this->isSecretHeader($logger, $name))
			{
				continue;
			}
			$headers[$name] = mb_substr((string)$value, 0, self::HEADER_VALUE_MAX);
		}
		
		return $headers;
	}
	
	/**
	 * FETCH_HEADERS out of a $_SERVER-shaped array, each value a token:
	 * lowercase, nothing but `[a-z0-9?-]`, FETCH_VALUE_MAX characters; a
	 * header without a token is left out
	 *
	 * @param array<mixed> $server
	 * @return array<string, string>
	 */
	public static function fetchHeaders(
		array $server,
	): array
	{
		$headers = [];
		foreach(self::FETCH_HEADERS as $name)
		{
			$value = $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;
			$token = is_scalar($value) ? substr((string)preg_replace('~[^a-z0-9?-]~', '', strtolower((string)$value)), 0, self::FETCH_VALUE_MAX) : '';
			if($token !== '')
			{
				$headers[$name] = $token;
			}
		}
		
		return $headers;
	}
	
	/**
	 * A header name the Logger would redact as a FIELD name is one we never
	 * send. The patterns are the Logger's own (getRemove(), extendable per
	 * project with addRemove) rather than a copy of them — a name added there
	 * has to take effect here too, or the header allow list grows a hole
	 * exactly where someone believed they closed one.
	 */
	protected function isSecretHeader(
		Logger $logger,
		string $name,
	): bool
	{
		foreach($logger->getRemove() as $pattern)
		{
			if(preg_match($pattern, $name) === 1)
			{
				return true;
			}
		}
		
		return false;
	}
	
	protected function send(
		string $json,
	): void
	{
		// the batches codesafe did not take wait in APCu for a later request
		// (Spool) — posted once and dropped, a codesafe deploy or outage lost
		// every error of those seconds (codesafe's failure-mode audit)
		$spool = $this->spool();
		
		// held back after a failure: kept, never a connect timeout per request
		if($spool?->backingOff() === true)
		{
			$spool->keep($json);
			
			return;
		}
		
		[$status, $sent] = $this->transmit($json);
		
		// once more, a moment later, where the client already has its
		// response — never blocking, but a retry after the response is free
		// (MG 2026-10-05): a codesafe restart's blip passes here, only a
		// longer outage reaches the spool
		if(self::retryable($status, $sent) && $this->released() && $this->canPause())
		{
			$this->pause();
			[$status, $sent] = $this->transmit($json);
		}
		if(self::retryable($status, $sent))
		{
			// the flush posts nothing more: without APCu each post would wait for the same answer
			$this->holding = true;
			$spool?->keep($json);
			$spool?->backOff();
			
			return;
		}
		
		// codesafe took it: one kept batch follows, alone, also where the client waits
		if($status >= 200 && $status < 300)
		{
			$this->carry();
			
			return;
		}
		// a 4xx is final; any other answer leaves it unknown whether codesafe stored the batch
		if($status < 400 || $status >= 500)
		{
			$this->unknown();
		}
	}
	
	/**
	 * The oldest kept batch posted alone, byte for byte as it was kept, once
	 * a flush: after a post of the request's own was taken, so before the
	 * flush keeps its own overflow, or on a released request with nothing of
	 * its own. Nothing while the posts are held back or where nothing is kept
	 */
	protected function carry(): void
	{
		if($this->carried || $this->holding)
		{
			return;
		}
		$spool = $this->spool();
		if($spool === null || $spool->size() === 0 || $spool->backingOff())
		{
			return;
		}
		$kept = $spool->take();
		if($kept === null)
		{
			return;
		}
		$this->carried = true;
		[$status, $sent] = $this->transmit($kept);
		if(self::retryable($status, $sent))
		{
			$spool->keep($kept);
			$spool->backOff();
			
			return;
		}
		if(($status < 200 || $status >= 300) && ($status < 400 || $status >= 500))
		{
			$this->unknown();
		}
	}
	
	/**
	 * An outcome nobody can tell (a post that threw, a lost answer, a 5xx
	 * but the "later" ones, a 3xx): taken as delivered, never sent again.
	 * The flush posts nothing more and, where a spool exists, the posts back
	 * off: a slow codesafe would cost every waiting client its timeout
	 */
	protected function unknown(): void
	{
		$this->holding = true;
		try
		{
			$this->spool()?->backOff();
		}
		catch(Throwable)
		{
			// the spool is gone for this request: nothing backs off
		}
	}
	
	/**
	 * Whether the client already has its response, so a retry costs it
	 * nothing: Application::handleShutdown() called fastcgi_finish_request()
	 * before this flush (MG 2026-10-05: "after we called
	 * fastcgi_finish_request"). Anywhere else — mod_php, a CLI, a sender
	 * built without the application — one post, as ever
	 */
	protected function released(): bool
	{
		return isset($this->app) && $this->app->isResponseFinished();
	}
	
	/**
	 * Whether the client still waits for this flush's posts: a web request
	 * of the application whose response has not been finished (mod_php,
	 * CGI). A CLI run, and a sender built without the application, has no
	 * one waiting
	 */
	protected function waits(): bool
	{
		return $this->released() === false && isset($this->app) && $this->app->isInterfaceCli() === false;
	}
	
	/** the moment before the retry — RETRY_DELAY_MS; the seam a test skips */
	protected function pause(): void
	{
		usleep(self::RETRY_DELAY_MS * 1000);
	}
	
	/** whether pause() can wait: without usleep() there is no retry, and the batch is kept */
	protected function canPause(): bool
	{
		return function_exists('usleep');
	}
	
	/** this install's spool (Spool), null without APCu — the seam a test points at a fixture prefix */
	protected function spool(): ?Spool
	{
		return Spool::available(self::cachePrefix($this->app));
	}
	
	/**
	 * Whether a batch's answer says codesafe CERTAINLY did not take it, so
	 * it is kept and posted again: it never got there whole (no resolve, no
	 * connection, no TLS, a body cut short), or 429/502/503/504 — codesafe, or what stands in
	 * front of it, said "later". A 2xx is done and a 4xx is final (sent
	 * again it is refused again); an answer lost AFTER the batch went out —
	 * a read timeout — may have been stored, and sent again it would be
	 * stored twice, so it is not
	 */
	public static function retryable(
		int $status,
		bool $sent,
	): bool
	{
		return $sent === false || in_array($status, [429, 502, 503, 504], true);
	}
	
	/**
	 * One POST of a batch: the answer's status (0 — none) and whether
	 * codesafe may have it (an answer came, or the whole body went out —
	 * libcurl's upload count is 0 when the name, the connection or TLS
	 * failed first)
	 *
	 * @return array{int, bool}
	 */
	protected function transmit(
		string $json,
	): array
	{
		$otlp = $this->getOtlpUrl();
		
		// OTLP mode posts to the collector endpoint verbatim, without the
		// project key — the collector authenticates via its own exporters
		$handle = curl_init($otlp !== ''
			? $otlp
			: rtrim((string)$this->config->url, '/') . '/api/v1/ingest');
		
		$headers = ['Content-Type: application/json'];
		if($otlp === '')
		{
			$headers = [...$headers, ...self::keyHeaders((string)$this->config->key)];
		}
		
		curl_setopt_array($handle, [
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $json,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_RETURNTRANSFER => true,
			// a libcurl without the threaded resolver times sub-second
			// timeouts via SIGALRM, which cannot do sub-second at all — it
			// refuses with errno 28 BEFORE even resolving, losing every
			// batch. NOSIGNAL switches to poll-based timing, where the
			// 300ms connect bound works; only the DNS phase itself is then
			// bounded by the system resolver instead of this option.
			CURLOPT_NOSIGNAL => true,
			CURLOPT_CONNECTTIMEOUT_MS => 300,
			CURLOPT_TIMEOUT_MS => (int)($this->config->timeout_ms ?? 1000),
		]);
		
		$body = curl_exec($handle);
		$status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
		if($otlp === '' && $status >= 200 && $status < 300 && is_string($body))
		{
			$this->nudgeShield($body);
		}
		
		return [
			$status,
			// an answer, or the whole body out: codesafe may have it. A failure
			// before either — the name, the connection, TLS, a body cut short —
			// left nothing it could store
			$status > 0 || (int)curl_getinfo($handle, CURLINFO_SIZE_UPLOAD_T) >= strlen($json),
		];
	}
	
	/**
	 * Pure: the Shield ruleset version an ingest answer carries (`shield`,
	 * codesafe docs/plans/shield-auto-deploy.md P7.d), '' when it says none
	 */
	public static function shieldVersion(
		string $answer,
	): string
	{
		$decoded = json_decode($answer, true, 4);
		
		return is_array($decoded) && is_string($decoded['shield'] ?? null) ? $decoded['shield'] : '';
	}
	
	/** a batch answer's version to the Shield: the kernel pulls on its next tick when it differs */
	protected function nudgeShield(
		string $answer,
	): void
	{
		try
		{
			(new Shield($this->config, self::cachePrefix($this->app ?? null)))->nudge(self::shieldVersion($answer));
		}
		catch(Throwable)
		{
			// never break the host application
		}
	}
	
	/**
	 * Tell codesafe a release shipped — the deploy step (SENDER.md §7):
	 * `POST /api/v1/ingest/release` with the project key. The label is the
	 * one the events carry (codesafe.release, else the .release stamp) unless
	 * the caller names one; `at` (epoch seconds, ms or ISO 8601), `ref`,
	 * `source` and `environment` are optional. Synchronous — a deploy step
	 * wants the answer — and still best-effort: false, never an exception,
	 * when the sender is off, nothing is stamped or codesafe is out of
	 * reach. Direct ingest only: the OTLP collector has no release endpoint.
	 *
	 * @param array{at?: int|string, ref?: string, source?: string, environment?: string} $options
	 * @return bool whether codesafe accepted the announce (202)
	 */
	public function announceRelease(
		string $release = '',
		array $options = [],
	): bool
	{
		if($this->config === null || $this->config->enabled !== true
			|| (string)$this->config->url === '' || (string)$this->config->key === '')
		{
			return false;
		}
		
		try
		{
			$payload = self::releasePayload(
				$release !== '' ? $release : self::currentRelease($this->config->release ?? null),
				$options,
				$this->environment(),
			);
			if($payload === [])
			{
				return false;
			}
			$json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
			
			return $json !== false && $this->post('/api/v1/ingest/release', $json) === 202;
		}
		catch(Throwable)
		{
			return false;
		}
	}
	
	/**
	 * The working-copy pass (Untracked; SENDER.md §7 "Files"): the working
	 * copy at or above BASE_DIR asked what the repository did not ship — files
	 * it does not track, tracked files that differ from the commit, tracked
	 * files that are gone — posted as an integrity-scan report to `POST
	 * /api/v1/ingest/files`; the untracked half is the one detector that
	 * sees a dropped file BEFORE anything runs it, the modified half is where
	 * a payload written INTO an existing file shows. CLI only: a
	 * cron line or a deploy step, never a web request (it spawns git or svn
	 * and reads the tree). Synchronous and best-effort like the announce:
	 * false when the sender is off, when this is not a CLI run, when nothing
	 * can be known (no .git/.svn, proc_open closed, a non-zero exit — never a
	 * guess) or when codesafe refuses (403 = integrity_enabled is off for the
	 * project). An EMPTY answer is still posted: that is how a finding the
	 * codesafe holds goes GONE.
	 *
	 * @param array{web?: list<string>, mode?: string, timeout_ms?: int} $options
	 * @return bool whether codesafe accepted the report (202)
	 */
	public function reportUntracked(
		array $options = [],
	): bool
	{
		$report = $this->untrackedReport($options);
		
		return $report !== null && $this->reportFiles($report) === 202;
	}
	
	/**
	 * The pass alone — the report codesafe would get, or null when
	 * nothing can be known (or this is not a CLI run); the CLI command prints
	 * from it before posting. Where the web's PHP left a snapshot (Compiled),
	 * the report carries its ini values as `posture.ini`, and what the
	 * snapshot's scripts say waits as a report of its own, which
	 * reportFiles() sends after this one (compiledReport()).
	 * The web-reachable directories come from the
	 * options, else codesafe.files.web, else Untracked::WEB_DEFAULT; the
	 * release and environment are the ones the events carry.
	 *
	 * @param array{web?: list<string>, mode?: string, timeout_ms?: int} $options
	 */
	public function untrackedReport(
		array $options = [],
	): ?array
	{
		if($this->config === null || $this->config->enabled !== true
			|| (string)$this->config->url === '' || (string)$this->config->key === ''
			|| isset($this->app) === false || $this->app->isInterfaceCli() === false)
		{
			return null;
		}
		
		try
		{
			$found = $this->workingCopy();
			if($found === null)
			{
				return null;
			}
			
			$web = $this->webDirs($options);
			// the web's PHP settings and compiled scripts where its snapshot is at hand: never the command line's own
			$snapshot = $this->compiledSnapshot($found['root']);
			$report = $this->untracked()->scan($found['root'], [
				'vcs' => $found['vcs'],
				'web' => $web,
				'mode' => (string)($options['mode'] ?? Untracked::MODE_BACKGROUND),
				'timeout_ms' => (int)($options['timeout_ms'] ?? Untracked::TIMEOUT_MS),
				'release' => self::currentRelease($this->config->release ?? null),
				'environment' => $this->environment(),
				'ini' => $snapshot['ini'] ?? null,
			]);
			$this->compiledPending = null;
			$known = $report !== null && $snapshot !== null;
			$compiled = $known ? $this->compiledReport($found, $web, $snapshot, $report) : null;
			
			if($compiled !== null)
			{
				$this->compiledPending = [
					'for' => $report['scan']['id'],
					'at' => $snapshot['at'],
					'report' => $compiled,
				];
			}
			
			return $report;
		}
		catch(Throwable)
		{
			return null;
		}
	}
	
	/**
	 * One integrity-scan report to codesafe (the shape Untracked builds;
	 * ovos/codesafe docs/API.V1.md "Files"), the response code back — 202
	 * accepted, 403 file reports off for the project, 0 no answer. Direct
	 * ingest only: the OTLP collector has no files endpoint.
	 */
	public function reportFiles(
		array $report,
	): int
	{
		if($this->config === null || (string)$this->config->url === '' || (string)$this->config->key === '')
		{
			return 0;
		}
		
		try
		{
			$json = json_encode($report, JSON_INVALID_UTF8_SUBSTITUTE);
			$code = $json === false ? 0 : $this->post('/api/v1/ingest/files', $json);
			$this->followCompiled($report, $code);
			
			return $code;
		}
		catch(Throwable)
		{
			return 0;
		}
	}
	
	/**
	 * Takes the web half's snapshot when it is due (Compiled): once an hour
	 * per pool and by one worker, since the key that holds the next one back
	 * lives an hour; only where the working-copy pass is set up
	 * (codesafe.files.web), which is what reads it. Needs APCu
	 */
	protected function maybeCompiled(): void
	{
		if($this->isEnabled() === false
			|| (string)$this->config->key === ''
			|| ($this->config->files?->web ?? null) === null
			|| function_exists('apcu_enabled') === false
			|| apcu_enabled() === false)
		{
			return;
		}
		
		$prefix = self::cachePrefix($this->app ?? null);
		$next = (new Prefixer($prefix))->prefix(self::COMPILED_PREFIX . 'next');
		
		if(apcu_exists($next) || apcu_add($next, 1, Compiled::INTERVAL) === false)
		{
			return;
		}
		
		$found = $this->workingCopy();
		$root = $found === null ? false : realpath($found['root']);
		
		if($root === false)
		{
			return;
		}
		
		$snapshot = $this->compiled()->snapshot($root, $this->webDirs(), time(), $this->vendorDir($root));
		$file = (new Shield($this->config, $prefix))->beside(Compiled::FILE);
		Compiled::write($file, Compiled::seal($snapshot, (string)$this->config->key));
	}
	
	/** the sweep, its own method so a test can script what OPcache answers */
	protected function compiled(): Compiled
	{
		return new Compiled;
	}
	
	/**
	 * The web-reachable folders: the options', else codesafe.files.web, else
	 * Untracked::WEB_DEFAULT
	 *
	 * @return list<string>
	 */
	protected function webDirs(
		array $options = [],
	): array
	{
		$web = $options['web'] ?? $this->config->files?->web ?? null;
		
		if($web instanceof ArrayObject)
		{
			$web = array_values($web->getArrayCopy());
		}
		
		return Untracked::webDirs(is_array($web) ? $web : Untracked::WEB_DEFAULT);
	}
	
	/**
	 * Composer's folder, whose files are the inventory's and never the
	 * sweep's: where Composer's own class was loaded from, else `vendor`
	 * under the working copy
	 */
	protected function vendorDir(
		string $root,
	): string
	{
		if(class_exists(InstalledVersions::class))
		{
			$file = (string)(new ReflectionClass(InstalledVersions::class))->getFileName();
			$vendor = realpath(dirname($file, 2));
			
			if($vendor !== false)
			{
				return $vendor;
			}
		}
		
		return $root . '/vendor';
	}
	
	/**
	 * The snapshot the web's PHP last took of this working copy, or null:
	 * none where the Shield's record is kept, one this project's key did not
	 * seal, one of another folder, or one older than a day. The folders are
	 * read, never made
	 */
	protected function compiledSnapshot(
		string $root,
	): ?array
	{
		$real = realpath($root);
		$key = (string)$this->config->key;
		$shield = new Shield($this->config, self::cachePrefix($this->app ?? null));
		
		foreach($real === false ? [] : $shield->places(Compiled::FILE) as $file)
		{
			$content = Compiled::read($file);
			$snapshot = $content === null ? null : Compiled::open($content, $key);
			
			if($snapshot !== null && Compiled::fresh($snapshot, $real, time()))
			{
				return $snapshot;
			}
		}
		
		return null;
	}
	
	/**
	 * The cron half's report for a snapshot (Compiled::report()), or null:
	 * the snapshot was reported before, or it holds nothing to say. The
	 * repository's own list is asked for only when a script under a
	 * web-reachable folder is not one the pass lists as untracked
	 *
	 * @param array{root: string, vcs: string} $found
	 * @param list<string> $web
	 * @param array<string, mixed> $snapshot
	 * @param array<string, mixed> $report the pass's report of the same run
	 */
	protected function compiledReport(
		array $found,
		array $web,
		array $snapshot,
		array $report,
	): ?array
	{
		if($this->compiledSent() === $snapshot['at'])
		{
			return null;
		}
		
		$listed = [];
		
		foreach($report['findings'] as $finding)
		{
			if($finding['detector'] === Untracked::DETECTOR_FILE)
			{
				$listed[$finding['path']] = true;
			}
		}
		
		$asks = false;
		
		foreach($snapshot['compiled'] as $relative => $times)
		{
			$asks = $asks || (Untracked::reachable((string)$relative, $web) && isset($listed[$relative]) === false);
		}
		
		$tracked = $asks ? $this->untracked()->tracked($found['root'], $found['vcs']) : null;
		$built = Compiled::findings($snapshot['compiled'], array_keys($listed), $tracked, $found['root'], $web);
		
		if($built['findings'] === [])
		{
			$this->markCompiled($snapshot['at']);
			
			return null;
		}
		
		return Compiled::report($found['root'], $built, count($snapshot['compiled']), [
			'release' => $report['release'] ?? '',
			'environment' => $report['environment'] ?? '',
		]);
	}
	
	/**
	 * After the pass's report: the cron half's own, where one waits for this
	 * very report and codesafe took it. A report codesafe took or refused for
	 * good marks its snapshot as reported; one that did not get through goes
	 * with the next pass
	 */
	protected function followCompiled(
		array $report,
		int $code,
	): void
	{
		$pending = $this->compiledPending;
		
		if($pending === null || ($report['scan']['id'] ?? null) !== $pending['for'])
		{
			return;
		}
		
		$this->compiledPending = null;
		$json = $code === 202 ? json_encode($pending['report'], JSON_INVALID_UTF8_SUBSTITUTE) : false;
		$sent = $json === false ? 0 : $this->post('/api/v1/ingest/files', $json);
		
		if($sent === 202 || ($sent >= 400 && $sent < 500))
		{
			$this->markCompiled($pending['at']);
		}
	}
	
	/** the time of the snapshot last reported, as its mark in one of the two places says; 0 for none */
	protected function compiledSent(): int
	{
		$key = (string)$this->config->key;
		$shield = new Shield($this->config, self::cachePrefix($this->app ?? null));
		$sent = 0;
		
		foreach($shield->places(Compiled::SENT) as $file)
		{
			$content = Compiled::read($file);
			$sent = max($sent, $content === null ? 0 : Compiled::sentAt($content, $key));
		}
		
		return $sent;
	}
	
	/** marks a snapshot as reported, in the first of the two places this user can write */
	protected function markCompiled(
		int $at,
	): void
	{
		$key = (string)$this->config->key;
		$shield = new Shield($this->config, self::cachePrefix($this->app ?? null));
		
		foreach($shield->places(Compiled::SENT) as $file)
		{
			if(Compiled::write($file, Compiled::sentMark($at, $key)))
			{
				return;
			}
		}
	}
	
	/**
	 * The working copy the pass reads — its own method so a test can name one
	 *
	 * @return array{root: string, vcs: string}|null
	 */
	protected function workingCopy(): ?array
	{
		return Untracked::root(BASE_DIR);
	}
	
	/**
	 * The pass — its own method so a test can script the working copy's answer
	 */
	protected function untracked(): Untracked
	{
		return new Untracked;
	}
	
	/**
	 * The hello (codesafe SENDER.md §7 "Hello", docs/plans/project-features-live.md):
	 * which of this sender's own switches are on, in codesafe's words, so its
	 * project list stops showing a feature codesafe accepts but this app never
	 * sends. Only the switches this library HAS — security events have none
	 * (the app calling reportRefusal() is the opt-in), so `security` is left
	 * out and codesafe judges it by what arrives. The Shield's two count only
	 * where the kernel really runs: detect without kill, enforce on top of it —
	 * both on unless set to no, like Shield::consent().
	 *
	 * @return array<string, mixed> the body; [] when the sender is off
	 */
	public static function helloPayload(
		?ArrayObject $config,
		string $client,
	): array
	{
		if($config === null || $config->enabled !== true)
		{
			return [];
		}
		
		$shield = $config->shield;
		$shield = $shield instanceof ArrayObject ? $shield->getArrayCopy() : (is_array($shield) ? $shield : []);
		$detect = ($shield['detect'] ?? true) === true && ($shield['kill'] ?? null) !== true;
		
		return [
			'v' => 1,
			'client' => $client,
			'features' => [
				'errors' => true,
				'not_found' => $config->report_404 === true,
				'rollups' => $config->rollups === true,
				// the working-copy pass runs from a cron line wherever its web dirs are set
				'files' => ($config->files?->web ?? null) !== null,
				'inventory' => $config->inventory !== false && class_exists(InstalledVersions::class),
				'shield_detect' => $detect,
				'shield_enforce' => $detect && ($shield['enforce'] ?? true) === true,
			],
		];
	}
	
	/**
	 * Says the hello when it is due: when the switches' signature is not the
	 * one last said, or the day it stands for is over. ONE key holds what was
	 * said — a key per signature let a switch flipped and flipped back within
	 * a day find its first signature still claimed and say nothing, so
	 * codesafe kept the middle state for up to a day. One worker of the pool
	 * says it (the lock); a refused codesafe is asked again an hour later, one
	 * without the endpoint (404) a day later — a changed switch at once. Needs
	 * APCu and the direct transport — without them codesafe judges by what
	 * arrives.
	 */
	protected function maybeHello(): void
	{
		if($this->isEnabled() === false
			|| (string)$this->config->url === '' || (string)$this->config->key === ''
			|| function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return;
		}
		
		$json = (string)json_encode(self::helloPayload($this->config, Untracked::client()));
		$signature = md5($json);
		// read with ??: a Sender built outside the container has no app
		$prefixer = new Prefixer(self::cachePrefix($this->app ?? null));
		$told = $prefixer->prefix(self::HELLO_PREFIX . 'told');
		if(apcu_fetch($told) === $signature)
		{
			return;
		}
		
		$lock = $prefixer->prefix(self::HELLO_PREFIX . 'lock');
		if(apcu_add($lock, 1, 60) === false)
		{
			return;
		}
		
		$code = $this->post('/api/v1/ingest/hello', $json);
		// said: it stands a day; refused: the same signature waits out its back-off
		apcu_store($told, $signature, match(true)
		{
			$code >= 200 && $code < 300, $code === 404 => self::HELLO_DAY,
			default => self::HELLO_RETRY,
		});
		apcu_delete($lock);
	}
	
	/**
	 * Pure: the inventory report (codesafe API.V1.md "Inventory", platform
	 * `composer`) from Composer's installed data — InstalledVersions::getAllRawData(),
	 * one set per vendor dir. Each package once, sorted: `slug` its name's tail,
	 * `package` the vendor/name codesafe's composer lane matches on. Left out:
	 * the app itself, development-only requirements, names another package
	 * replaces or provides (nothing installed), and any name outside codesafe's
	 * patterns — one would refuse the whole report. A branch (dev-main,
	 * 6.4.x-dev) or a version outside the pattern is sent empty: a version the
	 * matcher cannot read matches nothing, a branch read as a version would
	 * match every advisory.
	 *
	 * A deployable that names itself ($service, see serviceName()) says so
	 * with its list; without a name the report is the one it was.
	 *
	 * @param list<array{root?: array, versions?: array<string, array>}> $installed
	 * @return array{platform: string, core: string, php: string, items: list<array<string, mixed>>, service?: string}
	 */
	public static function inventoryPayload(
		array $installed,
		string $php,
		string $service = '',
	): array
	{
		$items = [];
		foreach($installed as $set)
		{
			$root = (string)($set['root']['name'] ?? '');
			foreach($set['versions'] ?? [] as $package => $about)
			{
				if($package === $root || isset($items[$package])
					|| ($about['dev_requirement'] ?? false) === true
					|| isset($about['pretty_version']) === false
					|| strlen($package) > 128 || preg_match(self::INVENTORY_PACKAGE, $package) !== 1)
				{
					continue;
				}
				
				$slug = substr($package, (int)strpos($package, '/') + 1);
				if(preg_match(self::INVENTORY_SLUG, $slug) !== 1)
				{
					continue;
				}
				
				$version = (string)$about['pretty_version'];
				$items[$package] = [
					'type' => 'package',
					'slug' => $slug,
					'package' => $package,
					'version' => str_starts_with($version, 'dev-') || str_ends_with($version, '-dev')
						|| preg_match(self::INVENTORY_VERSION, $version) !== 1
						? ''
						: $version,
					'name' => $package,
					'active' => true,
				];
			}
		}
		ksort($items);
		$report = [
			'platform' => 'composer',
			'core' => '',
			'php' => $php,
			'items' => array_values($items),
		];
		
		return $service === ''
			? $report
			: $report + ['service' => $service];
	}
	
	/**
	 * The config's `service` as codesafe takes it: lower-case letters, digits,
	 * - and _, SERVICE_MAX at most, each run of anything else a dash; '' when
	 * none is named or the value is no string. The Node sender's
	 * serviceName() answers the same.
	 */
	public static function serviceName(
		mixed $value,
	): string
	{
		if(is_string($value) === false)
		{
			return '';
		}
		
		$name = preg_replace(self::SERVICE_OTHER, '-', mb_strtolower(trim($value), 'UTF-8'));
		
		return substr((string)$name, 0, self::SERVICE_MAX);
	}
	
	/**
	 * Says the inventory when it is due: when the installed list's stamp is not
	 * the one last said (a composer install rewrites installed.php) or the day
	 * it stands for is over — the list is built only then, never per request.
	 * One worker of the pool says it (the lock); codesafe saying no — the
	 * project's CVE switch off (403), no endpoint (404), a refused report —
	 * waits a day, no answer or a busy codesafe an hour. Needs APCu, the direct
	 * transport and Composer 2's InstalledVersions; `inventory: no` silences it.
	 * A deployable the config names (`service`) says its name with the list.
	 */
	protected function maybeInventory(): void
	{
		if($this->isEnabled() === false || $this->config->inventory === false
			|| (string)$this->config->url === '' || (string)$this->config->key === ''
			|| function_exists('apcu_enabled') === false || apcu_enabled() === false
			|| class_exists(InstalledVersions::class) === false)
		{
			return;
		}
		
		$service = self::serviceName($this->config->service);
		// the instance, the key and a service's name ride the stamp: a moved project
		// and a renamed deployable hear the list at once
		$stamp = md5($this->installedStamp() . '|' . $this->config->url . '|' . $this->config->key
			. ($service === '' ? '' : '|' . $service));
		$prefixer = new Prefixer(self::cachePrefix($this->app ?? null));
		$told = $prefixer->prefix(self::INVENTORY_PREFIX . 'told');
		if(apcu_fetch($told) === $stamp)
		{
			return;
		}
		
		$lock = $prefixer->prefix(self::INVENTORY_PREFIX . 'lock');
		if(apcu_add($lock, 1, 60) === false)
		{
			return;
		}
		
		$php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$report = self::inventoryPayload($this->installed(), $php, $service);
		$code = $this->post('/api/v1/ingest/inventory', (string)json_encode($report));
		apcu_store($told, $stamp, $code === 0 || $code === 429 || $code >= 500
			? self::HELLO_RETRY
			: self::HELLO_DAY);
		apcu_delete($lock);
	}
	
	/** Composer's installed data, every vendor dir — the seam a test points at a fixture */
	protected function installed(): array
	{
		return InstalledVersions::getAllRawData();
	}
	
	/**
	 * What changes when the list does: installed.php beside InstalledVersions,
	 * rewritten by every composer install — one stat, not the list
	 */
	protected function installedStamp(): string
	{
		$file = dirname((string)(new ReflectionClass(InstalledVersions::class))->getFileName()) . '/installed.php';
		
		return is_file($file)
			? filemtime($file) . ':' . filesize($file)
			: '';
	}
	
	/**
	 * Pure: the announce body — the label's first line capped like the
	 * column, the source (the deploy tool; this library when unnamed), and
	 * the optional fields only when given; [] without a label, so a deploy
	 * step on an unstamped checkout announces nothing rather than an empty
	 * release
	 *
	 * @param array{at?: int|string, ref?: string, source?: string, environment?: string} $options
	 * @return array<string, int|string>
	 */
	public static function releasePayload(
		string $release,
		array $options,
		string $environment,
	): array
	{
		$label = self::firstLine($release);
		if($label === '')
		{
			return [];
		}
		
		$payload = [
			'release' => $label,
			'source' => mb_substr(trim((string)($options['source'] ?? 'php-library')), 0, 32),
		];
		$at = $options['at'] ?? null;
		if(is_int($at) || (is_string($at) && trim($at) !== ''))
		{
			$payload['at'] = is_int($at) ? $at : trim($at);
		}
		$ref = trim((string)($options['ref'] ?? ''));
		if($ref !== '')
		{
			$payload['ref'] = mb_substr($ref, 0, 128);
		}
		$stage = trim((string)($options['environment'] ?? $environment));
		if($stage !== '')
		{
			$payload['environment'] = mb_substr($stage, 0, 64);
		}
		
		return $payload;
	}
	
	/**
	 * The deployment stage the batch and the announce carry: an explicit
	 * codesafe.environment wins, otherwise the app's own env name
	 */
	protected function environment(): string
	{
		$environment = (string)($this->config?->environment ?? '');
		if($environment === '')
		{
			$environment = $this->app->getEnv();
		}
		
		return mb_substr($environment, 0, 64);
	}
	
	/**
	 * The tags codesafe.tags stamps on every event (ovos/codesafe
	 * docs/plans/event-tags.md): a yml list, or ONE string split on commas,
	 * semicolons and whitespace (an .env line) — trimmed, empties dropped,
	 * at most ten (codesafe's own cap per event). codesafe lowercases
	 * and validates them; per-event tags ride the extra bag as `tags`.
	 *
	 * @return string[]
	 */
	protected function tags(): array
	{
		$raw = $this->config?->tags ?? null;
		if($raw instanceof Traversable)
		{
			$raw = iterator_to_array($raw);
		}
		
		if(is_string($raw))
		{
			$raw = preg_split('~[,;\s]+~', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		}
		
		if(is_array($raw) === false)
		{
			return [];
		}
		
		$tags = [];
		foreach($raw as $tag)
		{
			if(is_scalar($tag) && trim((string)$tag) !== '')
			{
				$tags[] = trim((string)$tag);
			}
		}
		
		return array_slice($tags, 0, 10);
	}
	
	/**
	 * One synchronous JSON POST to codesafe with the project key, the
	 * response code back (0 = no answer) — the announce's transport; the
	 * batch keeps send() and its fire-and-forget timing
	 */
	protected function post(
		string $path,
		string $json,
	): int
	{
		$handle = curl_init(rtrim((string)$this->config->url, '/') . $path);
		curl_setopt_array($handle, [
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $json,
			CURLOPT_HTTPHEADER => ['Content-Type: application/json', ...self::keyHeaders((string)$this->config->key)],
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_NOSIGNAL => true,
			CURLOPT_CONNECTTIMEOUT_MS => 1000,
			// a deploy step waits for the answer — longer than the batch's bound
			CURLOPT_TIMEOUT_MS => max(2000, (int)($this->config->timeout_ms ?? 1000)),
		]);
		curl_exec($handle);
		
		return (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
	}
	
	/**
	 * The deploy label the batch carries: the configured codesafe.release when
	 * it is non-empty, else the first line of BASE_DIR/.release — the stamp
	 * `php cli.php release stamp` (ovos/php-module-system) writes on deploy.
	 * CONFIGURED WINS: a deployment that supplies a value knows something a
	 * generated stamp cannot, so the stamp is a fallback, never an override —
	 * which also means a placeholder like "dev" outranks it. Leave
	 * codesafe.release EMPTY to let the stamp speak. Nothing anywhere is '',
	 * the behaviour every project had before the stamp existed.
	 */
	public static function currentRelease(
		mixed $configured,
	): string
	{
		return self::releaseLabel($configured, self::stamp(BASE_DIR . self::RELEASE_FILE));
	}
	
	/**
	 * Pure: the configured value when non-empty, else the stamp — first line,
	 * trimmed, capped at RELEASE_MAX like the column behind it
	 */
	public static function releaseLabel(
		mixed $configured,
		?string $stamp,
	): string
	{
		$value = self::firstLine(is_string($configured) ? $configured : '');
		
		return $value !== '' ? $value : self::firstLine($stamp ?? '');
	}
	
	/**
	 * The install's configured cache key namespace (cache.prefix, typically
	 * !ENV CACHE[PREFIX]) — what the cache stores prefix their keys with.
	 *
	 * The rollup accumulator needs it for the same reason they do: APCu
	 * belongs to the whole FPM pool, and a pool can serve several installs.
	 * Absent or empty means the deployment named no namespace, which leaves
	 * the rollup keys exactly as they were.
	 */
	public static function cachePrefix(
		?Application $app,
	): ?string
	{
		$prefix = $app?->getConfig()?->cache?->prefix;
		
		return is_string($prefix) && $prefix !== '' ? $prefix : null;
	}
	
	/**
	 * The stamp file's contents, null when absent or unreadable — both mean
	 * "no label", and neither is worth a warning on the request that reads it
	 * (Events::handleError would turn one into a thrown ErrorException)
	 */
	public static function stamp(
		string $path,
	): ?string
	{
		if(is_readable($path) === false)
		{
			return null;
		}
		
		try
		{
			$contents = file_get_contents($path);
		}
		catch(Throwable)
		{
			return null;
		}
		
		return $contents === false ? null : $contents;
	}
	
	/**
	 * A stamp written by a shell redirect carries a trailing newline, a
	 * careless one the whole `git log` — the first line is the label
	 */
	protected static function firstLine(
		string $value,
	): string
	{
		return mb_substr(trim(explode("\n", trim($value))[0]), 0, self::RELEASE_MAX);
	}
}
