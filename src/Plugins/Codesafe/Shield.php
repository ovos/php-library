<?php
declare(strict_types=1);

namespace Ovos\Plugins\Codesafe;

use Ovos\Codesafe\Shield\Facts;
use Ovos\Codesafe\Shield\Kernel;
use Ovos\Controller\Plugin;
use Ovos\Response;
use Ovos\Response\Html;
use Ovos\Service\Codesafe\Sender;
use Ovos\Service\Codesafe\Shield as Service;
use Override;
use Throwable;

use function max;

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
 * session proved them only where it answers session(). On the way out an
 * answer no page cache keeps carries codesafe's decoy path in a header
 * (baited()), for a caller the app says is not signed in.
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
	
	/** the service that judged this request and passed it; null for none */
	protected ?Service $shield = null;
	
	/** the request as that service read it, kept for the decoy's header on the way out (baited()) */
	protected ?Facts $passed = null;
	
	#[Override]
	public function preDispatch(): void
	{
		if($this->request->isCli() === true)
		{
			return;
		}
		try
		{
			$shield = new Service(
				Sender::configOf($this->app->getConfig()),
				Sender::cachePrefix($this->app),
				null,
				$this->reporter(),
			);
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
		$verdict = $shield->judge($facts);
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
	
	/**
	 * the request as the kernel reads it, signed in as authed() says, with what that user may do as can() says and
	 * proved by a browser session as session() says
	 */
	protected function facts(
		Service $shield,
	): Facts
	{
		return $shield->facts($this->app, $this->authed(), $this->can(...), $this->session());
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
}
