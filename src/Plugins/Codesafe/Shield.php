<?php
declare(strict_types=1);

namespace Ovos\Plugins\Codesafe;

use Ovos\Codesafe\Shield\Armed;
use Ovos\Codesafe\Shield\Facts;
use Ovos\Codesafe\Shield\Kernel;
use Ovos\Codesafe\Shield\Verdict;
use Ovos\Controller\Plugin;
use Ovos\Pdo\Profiler\Collector;
use Ovos\Response;
use Ovos\Response\Html;
use Ovos\Service\Codesafe\Sender;
use Ovos\Service\Codesafe\Shield as Service;
use Ovos\Service\Logger;
use Override;
use Throwable;

use function class_exists;
use function is_numeric;
use function max;
use function strcasecmp;
use function stripos;

/**
 * The Shield's controller plugin: the request is judged before the action
 * runs (Ovos\Service\Codesafe\Shield over codesafe's kernel), a match is
 * reported through the codesafe Sender, and a `block` — a PROVEN rule under
 * `codesafe.shield.enforce` — becomes the application's own 403, the way the
 * Csrf plugin refuses: the response is set and the controller is marked
 * dispatched. Register it in the http plugin list beside `Security\Csrf`:
 *
 *   plugins:
 *     default:
 *       http:
 *         - Security\Csrf
 *         - Codesafe\Shield   # after Csrf, before anything that acts on the request
 *
 * It judges as soon as it is registered: `codesafe.shield` detect and enforce
 * are on unless set to no (see the Service). Who is signed in is read when
 * it runs (authed()): after the plugin that sets the app's user; what that
 * user may do only where the app answers can(), and whether a browser
 * session proved them only where it answers session(). Whether that user
 * is one of the people who run the app is asked of staff(), where
 * `codesafe.shield.staff` says the app answers it: a signed-in user it
 * answers false for only has an account (a member), and their request is
 * judged, armed and held as that of a caller who is not signed in. A door
 * the app answers observes() for is judged and counted, never refused and
 * never held. On the way out an
 * answer carries codesafe's decoy path in a header (baited()) for a caller
 * the app says is not signed in: the caller's own where no cache keeps
 * the answer, the one every reader gets on a GET's error. A request of
 * such a caller, or of a member, that carries an attack's marks is armed,
 * and what the app then did with it is reported once (witnessed()).
 * Inert on the CLI and whenever the Service says it is not enabled; fails
 * open on anything thrown — the shield may never be why a page does not
 * load.
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Shield extends Plugin
{
	public const string SYMBOL = 'shield';
	
	public const string HEADER_RULE = 'X-Shield-Rule';
	
	/** the statements of one request the database witness reads at most */
	public const int STATEMENTS_MAX = 256;
	
	/** the service that judged this request and passed it; null for none */
	protected ?Service $shield = null;
	
	/** the request as that service read it, kept for the decoy's header on the way out (baited()) */
	protected ?Facts $passed = null;
	
	/** the request armed, where the kernel armed it (Service::arm()); null for none */
	protected ?Armed $armed = null;
	
	#[Override]
	public function preDispatch(): void
	{
		if($this->request->isCli() === true)
		{
			return;
		}
		try
		{
			$this->handle($this->service());
		}
		catch(Throwable)
		{
			// fail open: served as if the shield were not there
		}
	}
	
	#[Override]
	public function postDispatch(): void
	{
		try
		{
			$this->baited($this->app->getResponse());
		}
		catch(Throwable)
		{
			// the answer goes out as the app made it
		}
		try
		{
			$this->witnessed($this->app->getResponse());
		}
		catch(Throwable)
		{
			// a witness never changes the answer
		}
	}
	
	/**
	 * The request judged by $shield: the refusal where a rule blocks it,
	 * else null, and a request that is not blocked is kept for the way out
	 * (baited())
	 */
	protected function judged(
		Service $shield,
	): ?Html
	{
		$facts = $this->facts($shield);
		$observes = $this->observes();
		$verdict = $this->verdict($shield, $facts, $observes);
		if($verdict->isBlock() && $verdict->rule !== null)
		{
			return self::response((int)$verdict->rule['id'], $verdict->status(), $verdict->retryAfter);
		}
		if($verdict->isBlock())
		{
			return null;
		}
		$this->shield = $shield;
		$this->passed = $facts;
		// an app that cannot say who is signed in has no request of no one; a signed-in caller's request the kernel
		// arms only where the app calls them a member (Kernel::arm())
		if($this->authed() !== null)
		{
			$began = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
			$this->armed = $shield->arm($facts, $verdict, is_numeric($began) ? (float)$began : null);
		}
		// before the action runs: only codesafe's signed refusal of this request ends it here; a door that only
		// observes is never held
		$held = $this->armed === null || $observes ? null : $shield->hold($this->armed, $facts);
		if($held !== null)
		{
			// a refusal is neither baited nor witnessed on the way out
			$this->armed = null;
			$this->passed = null;
			
			return self::response(0, $held->status());
		}
		
		return null;
	}
	
	/**
	 * $response with codesafe's decoy path in the header Kernel::HEADER_BAIT
	 * where one is handed (Service::bait()): the request was judged and not
	 * blocked, and the app says the caller is not signed in — asked now,
	 * after the action, which may have signed them in. An app that cannot
	 * say who is signed in hands none. The path stands at the host's root
	 */
	protected function baited(
		Response $response,
	): void
	{
		if($this->shield === null || $this->passed === null || $this->authed() !== false)
		{
			return;
		}
		$bait = $this->shield->bait($this->passed, $response->getHttpCode());
		if($bait !== null)
		{
			$response->setHeader(Kernel::HEADER_BAIT, $bait);
		}
	}
	
	/**
	 * What the app did with an armed request, told to its witnesses and
	 * reported once (Service::landed()): the statements the profiler kept,
	 * where the app runs one, an HTML response's content, and the time the
	 * request took. Reads only; $response goes out as the app made it
	 */
	protected function witnessed(
		Response $response,
	): void
	{
		$armed = $this->armed;
		$this->armed = null;
		if($this->shield === null || $this->passed === null || $armed === null)
		{
			return;
		}
		// the profiler's class is loaded only where a connection uses it
		if($armed->wants(Armed::DATABASE) && class_exists(Collector::class, false))
		{
			$read = 0;
			foreach(Collector::getInstance()->getQueries() as $query)
			{
				if($read >= self::STATEMENTS_MAX)
				{
					break;
				}
				$read++;
				$armed->statement((string)$query['sql']);
			}
		}
		if($armed->wants(Armed::CONTENT) && $response instanceof Html)
		{
			$armed->answered(self::isHtml($response), (string)$response->get());
		}
		$armed->took();
		$this->shield->landed($armed, $this->passed);
	}
	
	/**
	 * Whether a response goes out as HTML: its Content-Type says so, or it
	 * names none. Of a name set in two spellings the last one is sent
	 */
	protected static function isHtml(
		Response $response,
	): bool
	{
		$html = true;
		foreach($response->getHeaders() as $name => $header)
		{
			if(strcasecmp((string)$name, 'Content-Type') === 0)
			{
				$html = stripos((string)($header['value'] ?? ''), 'html') !== false;
			}
		}
		
		return $html;
	}
	
	/**
	 * The request judged (judged()), and a refusal made the app's response:
	 * it is set and the controller marked dispatched, so its action never
	 * runs. Nothing while the service is not enabled
	 */
	protected function handle(
		Service $shield,
	): void
	{
		if($shield->isEnabled() === false)
		{
			return;
		}
		$refusal = $this->judged($shield);
		if($refusal !== null)
		{
			$this->app->setResponse($refusal);
			$this->getController()->setDispatched(true);
		}
	}
	
	/**
	 * The refusal — plain text, the rule named for the person who reads the
	 * response: 403 for a match rule, 429 with Retry-After for a rate rule
	 * past its limit (the verdict's status() and retryAfter)
	 */
	public static function response(
		int $ruleId,
		int $status = 403,
		int $retryAfter = 0,
	): Html
	{
		$response = (new Html($status === 429 ? "Too Many Requests\n" : "Forbidden\n"))
			->setHttpCode($status === 429 ? 429 : 403)
			->setHeader('Content-Type', 'text/plain; charset=utf-8')
			->setHeader(self::HEADER_RULE, (string)$ruleId);
		if($status === 429)
		{
			$response->setHeader('Retry-After', (string)max(1, $retryAfter));
		}
		
		return $response;
	}
	
	/** $facts judged, refused only where $observes, the plugin's observes(), does not hold it back */
	protected function verdict(
		Service $shield,
		Facts $facts,
		bool $observes,
	): Verdict
	{
		return $shield->judge($facts, $observes);
	}
	
	/**
	 * Whether this request is judged and counted but never refused, whatever
	 * a rule's mode: false here. An app overrides it in its own
	 * Plugins\Codesafe\Shield for a door whose callers can neither sign in
	 * nor try again (another server's post or pull, a webhook): a refusal
	 * there loses what that caller sent and nobody sees the 403
	 */
	protected function observes(): bool
	{
		return false;
	}
	
	/**
	 * the request as the kernel reads it, signed in as authed() says, with what that user may do as can() says,
	 * proved by a browser session as session() says, and sent by one of the app's staff as runs() says
	 */
	protected function facts(
		Service $shield,
	): Facts
	{
		$authed = $this->authed();
		
		return $shield->facts($this->app, $authed, $this->can(...), $this->session(), $this->runs($shield, $authed));
	}
	
	/**
	 * Whether the request is a signed-in one: the app's Ovos\Service\Auth
	 * holding a user (Service::isAuthed()); null when it cannot say, which
	 * reads as not signed in. An app whose sign-in is not that service
	 * overrides it in its own Plugins\Codesafe\Shield, which the plugin list's
	 * `Codesafe\Shield` resolves to first, and says so with
	 * `codesafe.shield.authed: yes`
	 */
	protected function authed(): ?bool
	{
		return Service::isAuthed($this->app);
	}
	
	/**
	 * Whether the signed-in user holds a capability, by the name codesafe
	 * gives it on a rule: a block the machine set that names one lets such a
	 * user through and only watches on this site from then on, and a
	 * vpatch's `lacks:` asks it. null when the app cannot say, which never
	 * counts as holding it: the block stands and the `lacks:` rule observes.
	 * An app whose roles carry those names answers it in its own
	 * Plugins\Codesafe\Shield, beside authed()
	 */
	protected function can(
		string $capability,
	): ?bool
	{
		return null;
	}
	
	/**
	 * Whether the app proved the signed-in user by a browser session on this
	 * request — its session cookie — rather than by a credential the client
	 * sends itself (an API token, a password in a header), whose
	 * Sec-Fetch-Site the client writes. A request never steps a block back
	 * by itself; this is the word Kernel::stepBack() asks of a person who
	 * confirms a step back on the app's own screen, with the capability the
	 * block names (can()). null when the app cannot say, which confirms
	 * nothing. An app answers it in its own Plugins\Codesafe\Shield, beside
	 * authed() and can()
	 */
	protected function session(): ?bool
	{
		return null;
	}
	
	/**
	 * Whether the signed-in user is one of the people who run the app — an
	 * editor, an administrator — and not someone who only has an account:
	 * false names a member, whose request is judged, armed and held as that
	 * of a caller who is not signed in, and which a rule for everybody but
	 * staff refuses. null when the app cannot say, which leaves the user
	 * trusted. Asked only of a signed-in request, and only where
	 * `codesafe.shield.staff: yes` says the app answers it (runs()). An app
	 * answers it in its own Plugins\Codesafe\Shield, beside authed()
	 */
	protected function staff(): ?bool
	{
		return null;
	}
	
	/**
	 * staff()'s answer for the kernel: asked only of a request the app says
	 * is signed in, and only where the config says the app tells its staff
	 * (Service::staffTold()), which the pull then names too. An answer that
	 * throws is none: the request is still judged, and its user trusted
	 */
	protected function runs(
		Service $shield,
		?bool $authed,
	): ?bool
	{
		if($authed !== true || $shield->staffTold() === false)
		{
			return null;
		}
		try
		{
			return $this->staff();
		}
		catch(Throwable)
		{
			return null;
		}
	}
	
	/** the Shield for this request: it reports through the Sender and reduces a question by the Logger's patterns */
	protected function service(): Service
	{
		return new Service(
			Sender::configOf($this->app->getConfig()),
			Sender::cachePrefix($this->app),
			null,
			$this->reporter(),
			own: $this->patterns(),
		);
	}
	
	/** where a match goes: the codesafe Sender's security channel, when the app runs one */
	protected function reporter(): ?callable
	{
		try
		{
			$sender = $this->container->get(Sender::SYMBOL);
			if($sender instanceof Sender)
			{
				return static fn(string $kind, string $message, array $extra): Sender => $sender->reportRefusal($kind, $message, $extra);
			}
		}
		catch(Throwable)
		{
			// no codesafe sender in this app: the match is counted, not reported
		}
		
		return null;
	}
	
	/**
	 * What the app added to its Logger's patterns, read when a held request's question is written: the question
	 * is reduced by them as the Sender's reports are. Nothing where the app runs no Logger service, as the Sender
	 * then scrubs with the defaults alone
	 */
	protected function patterns(): callable
	{
		$container = $this->container;
		
		return static function() use ($container): array
		{
			if($container->isRegistered(Logger::SYMBOL) === false)
			{
				return [];
			}
			// a Logger that cannot be built throws here: the kernel then asks nothing
			$logger = $container->get(Logger::SYMBOL);
			
			return $logger instanceof Logger ? $logger->added() : [];
		};
	}
}
