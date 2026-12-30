<?php
declare(strict_types=1);

namespace Tests\Service\Codesafe;

use Ovos\ArrayObject;
use Ovos\Controller;
use Ovos\Dispatcher;
use Ovos\Exception\NotFoundException;
use Ovos\Request;
use Ovos\Response;
use Ovos\Service\Codesafe\Rollup as CodesafeRollup;
use Ovos\Service\Codesafe\Untracked;
use APCUIterator;
use Ovos\Test;
use Ovos\Test\Exception\SkipException;

use function apcu_delete;
use function apcu_enabled;
use function apcu_store;
use function array_fill;
use function bin2hex;
use function class_alias;
use function count;
use function function_exists;
use function gethostname;
use function intdiv;
use function preg_quote;
use function random_bytes;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function substr;
use function time;
use function uniqid;

/**
 * Rollup — the pure half of the traffic-rollup accumulator: the opt-in
 * gate, the closed-vocabulary route naming, the identity sanitizer and the
 * counter-fields-to-fragment mapping. The APCu machinery (accumulation,
 * the minute-boundary flush, the add()-lock) is exercised against a real
 * pool, not here — apcu is usually absent on the CLI, and a mocked APCu
 * would test the mock.
 *
 * The one invariant everything below serves: no request-derived string may
 * become a counter field name. The console refuses fragments that violate
 * it wholesale, so a client that let one through would not error — it
 * would silently lose whole minutes.
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Rollup extends Test
{
	/**
	 * RULE: the Shield's hits ride the fragment — the flush hook's `so:<id>` /
	 * `sb:<id>` fields and a vpatch's evidence `se:` / `sm:` / `sa:` join the
	 * minute's counters (a throwing hook adds nothing) and assemble() maps
	 * them into the shield_observe / shield_block / shield_entry /
	 * shield_match / shield_authed sections, absent when no rule fired.
	 * Falsify: assemble the
	 * two prefixes as routes — `r:so:203` ships and the console refuses the
	 * whole fragment as a route key outside the vocabulary.
	 */
	public function theShieldHitsRideTheFragment(): bool
	{
		$fields = CodesafeRollup::withExtra(['requests' => 3, 's:200' => 3],
			static fn(int $minute): array => ['so:203' => 4, 'sb:203' => 1, 'so:7' => 0, 'se:203' => 9, 'sm:203' => 5, 'sa:203' => 2, 'minute' => $minute],
			29833333);
		$payload = CodesafeRollup::assemble(29833333, $fields);
		$plain = CodesafeRollup::assemble(29833333, ['requests' => 3]);
		$broken = CodesafeRollup::withExtra(['requests' => 3], static function(): array
		{
			throw new \RuntimeException('no apcu');
		}, 29833333);
		
		return $fields === ['requests' => 3, 's:200' => 3, 'so:203' => 4, 'sb:203' => 1, 'se:203' => 9, 'sm:203' => 5, 'sa:203' => 2, 'minute' => 29833333]
			&& $payload['shield_observe'] === ['203' => 4] && $payload['shield_block'] === ['203' => 1]
			&& $payload['shield_entry'] === ['203' => 9] && $payload['shield_match'] === ['203' => 5] && $payload['shield_authed'] === ['203' => 2]
			&& $payload['requests'] === 3 && $payload['routes'] === []
			&& isset($plain['shield_observe']) === false && isset($plain['shield_block']) === false && isset($plain['shield_entry']) === false
			&& $broken === ['requests' => 3]
			&& CodesafeRollup::withExtra(['requests' => 1], null, 1) === ['requests' => 1];
	}
	
	/**
	 * RULE: the hook's `sp:<id>` fields ride as the shield_spared section,
	 * the heartbeat's twin `sp:0` with them, and land in no other section; a
	 * hook without them (a kernel that does not count it) ships no
	 * shield_spared. Falsify: drop the `sp:` branch — the count goes nowhere
	 * and codesafe reads the site as one that does not count.
	 */
	public function theSparedCountRidesAsItsOwnSection(): bool
	{
		$fields = CodesafeRollup::withExtra(['requests' => 3],
			static fn(int $minute): array => ['se:0' => 3, 'sp:0' => 3, 'se:203' => 9, 'sm:203' => 2, 'sp:203' => 4],
			29833333);
		$payload = CodesafeRollup::assemble(29833333, $fields);
		$older = CodesafeRollup::assemble(29833333, CodesafeRollup::withExtra(['requests' => 3],
			static fn(int $minute): array => ['se:0' => 3, 'se:203' => 9, 'sm:203' => 2],
			29833333));
		
		return ($payload['shield_spared'] ?? null) === [0 => 3, 203 => 4]
			&& $payload['shield_entry'] === [0 => 3, 203 => 9] && $payload['shield_match'] === [203 => 2]
			&& $payload['status'] === [] && $payload['routes'] === [] && $payload['authed'] === [] && $payload['requests'] === 3
			&& isset($older['shield_spared']) === false && $older['shield_entry'] === [0 => 3, 203 => 9];
	}
	
	/**
	 * Rollups are opt-in TWICE (here and on the console project) and need
	 * the direct transport: an OTLP-only sender has no url/key and exports
	 * console.rollup.requests through its collector instead.
	 */
	public function rollupsNeedTheOptInAndTheDirectTransport(): bool
	{
		$enabled = static fn(array $config): bool
			=> (new CodesafeRollup(new ArrayObject($config)))->isEnabled();
		
		$base = [
			'enabled' => true,
			'rollups' => true,
			'url' => 'https://console.invalid',
			'key' => 'test-key',
		];
		
		return $enabled($base)
			&& $enabled(['rollups' => false] + $base) === false
			// absent means OFF — an upgrade must not start counting
			&& $enabled(['enabled' => true, 'url' => 'https://console.invalid',
				'key' => 'test-key']) === false
			&& $enabled(['enabled' => false] + $base) === false
			&& $enabled(['url' => ''] + $base) === false
			&& $enabled(['key' => ''] + $base) === false
			&& (new CodesafeRollup(null))->isEnabled() === false;
	}
	
	/**
	 * The controller/action strings on a Request are ROUTER INPUT — on a
	 * 404 they carry whatever the client asked for. Without a dispatched
	 * controller the route is __unmatched, whatever the strings say; that
	 * counter IS the probe signal the console reads.
	 */
	public function anUnresolvedRequestIsUnmatchedWhateverItClaims(): bool
	{
		$request = new Request;
		$request->setController('wp-admin');
		$request->setAction('setup-config.php');
		
		return CodesafeRollup::routeOf($request) === '__unmatched';
	}
	
	/**
	 * A 404 answer forces __unmatched even when a handler was dispatched: a
	 * handler that answers 404 says nothing lives at that address, the same
	 * answer a router miss gets, and both are the probe traffic __unmatched
	 * exists to count. Any other status trusts the dispatched route.
	 */
	public function aFourOhFourIsUnmatchedWhateverTheRouteClaims(): bool
	{
		$controller = $this->sharedRequestKept(static fn(): Controller => new class extends Controller
		{
			public function index(): void
			{
			}
		});
		
		$request = new Request;
		$request->setDispatchedController($controller);
		$request->setController('index');
		$request->setAction('index');
		
		return CodesafeRollup::routeOf($request) === '/index/index'
			&& CodesafeRollup::routeFor(404, $request) === '__unmatched'
			&& CodesafeRollup::routeFor(200, $request) === '/index/index'
			// a CLI-ish false status trusts the route too — only 404 overrides
			&& CodesafeRollup::routeFor(false, $request) === '/index/index';
	}
	
	/**
	 * RULE: a request nothing was dispatched for is __unmatched whatever its
	 * error page answers. The error page built at shutdown claims the
	 * request's controller instance, and router input that names one of its
	 * actions (`index`) must not turn a probe into a route — not on the 200
	 * of a custom error page either.
	 * Falsify: read getControllerInstance() in routeOf() — the probe counts
	 * as `/wp-admin/index`.
	 */
	public function anUndispatchedRequestIsUnmatchedWhateverItsErrorPageAnswers(): bool
	{
		$errorPage = $this->sharedRequestKept(static fn(): Controller => new class extends Controller
		{
			public function index(): void
			{
			}
		});
		
		$request = new Request;
		$request->setController('wp-admin');
		$request->setAction('index');
		// what the error page's constructor does to the request it renders
		$request->setControllerInstance($errorPage);
		
		return CodesafeRollup::routeFor(200, $request) === '__unmatched'
			&& CodesafeRollup::routeFor(500, $request) === '__unmatched'
			&& CodesafeRollup::routeFor(404, $request) === '__unmatched';
	}
	
	/**
	 * RULE: a handler that threw keeps its route when the error page answers
	 * for it: the dispatcher handed the request to the handler, and the error
	 * page built afterwards claims only the controller instance. Its 404
	 * stays __unmatched, and the action is re-proved on the dispatched
	 * controller as the dispatcher proved it.
	 * Falsify: read getControllerInstance() in routeOf() — the 500 counts as
	 * __unmatched, the error page has no `item` action; drop the action check
	 * — the renamed action counts as `/news/item`.
	 */
	public function aHandlerThatFailedKeepsItsRouteUnderTheErrorPage(): bool
	{
		$handler = $this->sharedRequestKept(static fn(): Controller => new class extends Controller
		{
			public function item(): void
			{
			}
		});
		$errorPage = $this->sharedRequestKept(static fn(): Controller => new class extends Controller
		{
			public function index(): void
			{
			}
		});
		
		$request = new Request;
		$request->setController('news');
		$request->setAction('item');
		$request->setActionMethod('item');
		$request->setControllerInstance($handler);
		// the dispatcher hands it over, the handler throws, the shutdown builds the error page
		$request->setDispatchedController($handler);
		$request->setControllerInstance($errorPage);
		
		$renamed = clone $request;
		$renamed->setActionMethod('setup-config.php');
		
		return CodesafeRollup::routeFor(500, $request) === '/news/item'
			&& CodesafeRollup::routeFor(200, $request) === '/news/item'
			&& CodesafeRollup::routeFor(404, $request) === '__unmatched'
			&& CodesafeRollup::routeFor(500, $renamed) === '__unmatched';
	}
	
	/**
	 * RULE: of the error page's answers only a 404 hides a dispatched route.
	 * A handler that refused (403) or was unavailable (503) still answered
	 * the request, so it counts under the handler's route, not __unmatched.
	 * Falsify: count every 4xx as __unmatched — the 403 does; count the
	 * statuses past 500 so — the 503 does.
	 */
	public function aHandlerThatRefusedOrWasUnavailableKeepsItsRoute(): bool
	{
		$handler = $this->sharedRequestKept(static fn(): Controller => new class extends Controller
		{
			public function item(): void
			{
			}
		});
		$errorPage = $this->sharedRequestKept(static fn(): Controller => new class extends Controller
		{
			public function index(): void
			{
			}
		});
		
		$request = new Request;
		$request->setController('news');
		$request->setAction('item');
		$request->setActionMethod('item');
		$request->setDispatchedController($handler);
		// the handler threw, the error page built at shutdown sends its 403 or 503
		$request->setControllerInstance($errorPage);
		
		return CodesafeRollup::routeFor(403, $request) === '/news/item'
			&& CodesafeRollup::routeFor(503, $request) === '/news/item';
	}
	
	/**
	 * RULE: the dispatcher marks the request dispatched once the action
	 * resolved, before the controller runs it, and the rollup then names its
	 * route; an action the controller does not have is refused before the
	 * mark, so that request stays undispatched and __unmatched.
	 * Falsify: drop setDispatchedController() from Dispatcher::dispatch() — the
	 * dispatched request counts as __unmatched; mark it before the action
	 * check — the refused request carries a dispatched controller.
	 */
	public function theDispatcherMarksTheRequestItDispatched(): bool
	{
		$probe = $this->sharedRequestKept(static fn(): Controller => new class extends Controller
		{
			/** the request the dispatcher was given */
			public ?Request $dispatching = null;
			
			/** what that request said it was dispatched to when the controller took over */
			public ?Controller $seen = null;
			
			public function item(): void
			{
			}
			
			// only the mark is under test: no plugins, no action
			public function dispatch(
				string $action,
				array $requestParams = [],
			): ?Response
			{
				$this->seen = $this->dispatching?->getDispatchedController();
				
				return null;
			}
		});
		// a controller class the dispatcher can find; the container builds and keeps one
		$name = 'RouteProbe' . bin2hex(random_bytes(4));
		class_alias($probe::class, Controller::NAMESPACE_PREFIX . $name);
		$container = $this->container;
		$dispatched = $this->sharedRequestKept(static fn(): Controller
			=> $container->getClass(Controller::NAMESPACE_PREFIX . $name));
		$dispatcher = new Dispatcher($container);
		
		$request = new Request;
		$request->setControllerClass($name);
		$request->setController('news');
		$request->setAction('item');
		$request->setActionMethod('item');
		
		$refused = clone $request;
		$refused->setActionMethod('missing');
		
		$dispatched->dispatching = $request;
		$dispatcher->dispatch($request);
		
		$thrown = false;
		try
		{
			$dispatcher->dispatch($refused);
		}
		catch(NotFoundException)
		{
			$thrown = true;
		}
		
		return $request->getDispatchedController() === $dispatched
			&& $dispatched->seen === $dispatched
			&& CodesafeRollup::routeFor(200, $request) === '/news/item'
			&& $thrown
			&& $refused->getDispatchedController() === null
			&& CodesafeRollup::routeFor(200, $refused) === '__unmatched';
	}
	
	/**
	 * What $run returns: constructing a controller points the SHARED request
	 * at it, so the runner's own controller is put back before anything else
	 * can notice
	 */
	protected function sharedRequestKept(
		callable $run,
	): mixed
	{
		$shared = $this->app->getRequest();
		$running = $shared->getControllerInstance();
		try
		{
			return $run();
		}
		finally
		{
			if($running !== null)
			{
				$shared->setControllerInstance($running);
			}
		}
	}
	
	/**
	 * RULE: the route is named by the method the action resolved to, in the
	 * router's own spelling, never by the URL segment the client sent: `item`,
	 * `ITEM` and `i-t-e-m` reach the same method and count as one route, and
	 * `resetPassword` counts as `reset-password` however the segment spelled
	 * it. The segment is the client's string: its dashes, underscores and case
	 * would make a new name of every variant.
	 * Falsify: name the action from getAction() — `/news/i-t-e-m`; lowercase
	 * the method without the router's dashes — `/news/resetpassword`; name the
	 * method before it is resolved — `/news/r-e-s-e-t-p-a-s-s-w-o-r-d`; append
	 * the request URI — the query rides the name.
	 */
	public function theRouteIsNamedByTheMethodNotTheUrlSegment(): bool
	{
		$handler = $this->sharedRequestKept(static fn(): Controller => new class extends Controller
		{
			public function item(): void
			{
			}
			
			public function resetPassword(): void
			{
			}
		});
		$named = static function(string $action, string $method) use ($handler): string
		{
			$request = new Request;
			$request->setController('news');
			$request->setAction($action);
			$request->setActionMethod($method);
			$request->setDispatchedController($handler);
			
			return CodesafeRollup::routeFor(200, $request);
		};
		$saved = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/news/i-t-e-m/42?ref=mail';
		
		try
		{
			$routes = [
				$named('item', 'item'),
				$named('ITEM', 'item'),
				$named('i-t-e-m', 'item'),
				$named('reset-password', 'resetPassword'),
				$named('Reset_PASSWORD', 'resetPassword'),
				// the router's camelCase() of the segment, which method_exists() takes whatever its case
				$named('r-e-s-e-t-p-a-s-s-w-o-r-d', 'rESETPASSWORD'),
			];
		}
		finally
		{
			if($saved === null)
			{
				unset($_SERVER['REQUEST_URI']);
			}
			else
			{
				$_SERVER['REQUEST_URI'] = $saved;
			}
		}
		
		return $routes === [
			'/news/item',
			'/news/item',
			'/news/item',
			'/news/reset-password',
			'/news/reset-password',
			'/news/reset-password',
		];
	}
	
	/**
	 * RULE: at most ROUTE_NAMES_MAX distinct route names count in one minute,
	 * the rest under __other, codesafe's own overflow name, their durations
	 * with them; a name already counted keeps counting without taking another
	 * place; __unmatched and __other never take one, so the probe signal is
	 * never folded. Every distinct name costs up to 16 APCu keys for an hour,
	 * and a full APCu fails every apcu_inc() silently. The places are
	 * first come: a minute with more live routes than places folds the late
	 * ones, where codesafe folds the least counted.
	 * Falsify: drop the cap — the 41st name counts; drop the apcu_exists()
	 * test — a second hit takes a place; write `>=` — the 40th name folds; let
	 * __unmatched take a place — it folds into __other once the places are
	 * gone; count the duration under the name before the cap — the folded
	 * name's vector ships.
	 */
	public function distinctRouteNamesAreCappedPerMinute(): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			throw new SkipException('APCu is not enabled for this SAPI (apc.enable_cli).');
		}
		$rollup = new class(new ArrayObject(['enabled' => true, 'url' => 'https://console.invalid', 'key' => 'k', 'rollups' => true]),
			'install-cap-' . uniqid()) extends CodesafeRollup
		{
			/** one GET answered 200 counted into $minute under $route */
			public function countNow(
				int $minute,
				string $route,
				?float $durationMs = null,
			): void
			{
				$this->count($minute, 200, 'GET', $route, null, $durationMs);
			}
			
			/**
			 * A minute's counters by field
			 *
			 * @return array<string, int>
			 */
			public function fields(
				int $minute,
			): array
			{
				$prefix = $this->key($minute . ':');
				$fields = [];
				foreach(new APCUIterator('~^' . preg_quote($prefix, '~') . '~') as $entry)
				{
					$fields[substr((string)$entry['key'], strlen($prefix))] = (int)$entry['value'];
				}
				
				return $fields;
			}
		};
		$minute = 29_000_000;
		
		try
		{
			for($i = 1; $i <= CodesafeRollup::ROUTE_NAMES_MAX + 1; $i++)
			{
				$rollup->countNow($minute, '/news/a' . $i, 7.0);
			}
			$names = $rollup->fields($minute);
			$rollup->countNow($minute, '/news/a1');
			$rollup->countNow($minute, '__unmatched');
			$rollup->countNow($minute, '__other');
			$again = $rollup->fields($minute);
		}
		finally
		{
			apcu_delete(new APCUIterator('~^' . preg_quote($rollup->getPrefix(), '~') . '~'));
		}
		$payload = CodesafeRollup::assemble($minute, $again);
		
		return CodesafeRollup::ROUTE_NAMES_MAX === 40
			&& ($names['r:/news/a1'] ?? 0) === 1
			&& ($names['r:/news/a40'] ?? 0) === 1
			&& isset($names['r:/news/a41']) === false
			&& ($names['r:__other'] ?? 0) === 1
			&& ($names['d:__other:0'] ?? 0) === 1
			&& isset($names['d:/news/a41:0']) === false
			&& ($names['rn'] ?? 0) === 41
			&& ($again['r:/news/a1'] ?? 0) === 2
			&& ($again['r:__unmatched'] ?? 0) === 1
			&& ($again['r:__other'] ?? 0) === 2
			&& ($again['rn'] ?? 0) === 41
			&& isset($payload['rn']) === false
			&& isset($payload['routes']['rn']) === false
			&& $payload['routes']['__unmatched'] === 1;
	}
	
	/**
	 * Route names come from code, but the shape is enforced anyway: a name
	 * the console's route rule would refuse collapses to __other, because
	 * one doubtful field name must never cost the whole fragment.
	 */
	public function routeNamesHoldTheConsoleShape(): bool
	{
		return CodesafeRollup::routeName('Errors', 'index') === '/errors/index'
			&& CodesafeRollup::routeName('Api\V1\Ingest', 'rollup') === '/api\v1\ingest/rollup'
			&& CodesafeRollup::routeName('with space', 'index') === '__other'
			&& CodesafeRollup::routeName('query?x', 'index') === '__other'
			&& CodesafeRollup::routeName('escape%2e', 'index') === '__other'
			&& CodesafeRollup::routeName(str_repeat('a', 220), 'index') === '__other'
			&& CodesafeRollup::routeName('', '') === '__other';
	}
	
	/**
	 * host/instance land in a console redis KEY NAME, so the sanitizer is
	 * held to the same identity shape the server enforces — anything else
	 * becomes a dash, and 64 chars is the cap.
	 */
	public function theHostNameIsReducedToTheIdentityShape(): bool
	{
		return CodesafeRollup::hostName('web-03.example.at') === 'web-03.example.at'
			&& CodesafeRollup::hostName('bad host|name') === 'bad-host-name'
			&& CodesafeRollup::hostName(str_repeat('h', 80)) === str_repeat('h', 64)
			&& CodesafeRollup::hostName('') === '';
	}
	
	/**
	 * The collected counter fields map onto exactly the fragment body the
	 * console's validator expects — requests at the top, the four
	 * breakdowns by their prefixes, nothing invented and nothing dropped.
	 */
	public function counterFieldsAssembleIntoTheFragmentBody(): bool
	{
		$payload = CodesafeRollup::assemble(29248320, [
			'requests' => 431,
			's:200' => 52,
			's:404' => 379,
			'm:GET' => 431,
			'r:/product/index' => 52,
			'r:__unmatched' => 379,
			'a:no' => 431,
		]);
		
		return $payload === [
				'minute' => 29248320,
				'requests' => 431,
				'status' => ['200' => 52, '404' => 379],
				'methods' => ['GET' => 431],
				'routes' => ['/product/index' => 52, '__unmatched' => 379],
				'authed' => ['no' => 431],
			]
			// an empty minute still has the shape, so the caller can rely on it
			&& CodesafeRollup::assemble(1, []) === [
				'minute' => 1,
				'requests' => 0,
				'status' => [],
				'methods' => [],
				'routes' => [],
				'authed' => [],
			];
	}
	
	/**
	 * RULE: the duration bounds are a WIRE CONTRACT pinned byte for byte
	 * (the console's Console\Stats\Durations carries the same list), and
	 * bucketFor() classifies "first bound >= value" — pinned AT the
	 * boundaries, because an off-by-one here shifts every percentile the
	 * console will ever show for this sender's projects.
	 */
	public function durationBucketsClassifyAtTheirBoundaries(): bool
	{
		return CodesafeRollup::DURATION_BOUNDS === [25, 50, 100, 200, 400, 800, 1600, 3200, 6400, 12800, 30000]
			&& CodesafeRollup::DURATION_BUCKETS === 12
			&& CodesafeRollup::bucketFor(0.0) === 0
			&& CodesafeRollup::bucketFor(25.0) === 0
			&& CodesafeRollup::bucketFor(25.1) === 1
			&& CodesafeRollup::bucketFor(30000.0) === 10
			&& CodesafeRollup::bucketFor(30000.1) === 11;
	}
	
	/**
	 * RULE: dt:/d: counters assemble into fixed 12-int vectors under the
	 * durations key — the route split on the LAST colon, because route
	 * patterns carry colons of their own — and the key ships ONLY when the
	 * __total headline survived: the console refuses a durations map
	 * without it whole, so a partial APCu eviction must degrade to "no
	 * histograms this minute", never to a rejected fragment that also
	 * loses the traffic counters riding beside it.
	 */
	public function durationFieldsAssembleIntoVectorsOrNotAtAll(): bool
	{
		$payload = CodesafeRollup::assemble(29248320, [
			'requests' => 3,
			'r:/user/:id' => 2,
			'r:/orders' => 1,
			'dt:0' => 1,
			'dt:11' => 2,
			'd:/user/:id:0' => 1,
			'd:/user/:id:11' => 1,
			'd:/orders:11' => 1,
		]);
		
		$vector = static function(array $counts): array
		{
			$vector = array_fill(0, CodesafeRollup::DURATION_BUCKETS, 0);
			foreach($counts as $bucket => $count)
			{
				$vector[$bucket] = $count;
			}
			
			return $vector;
		};
		
		$evicted = CodesafeRollup::assemble(29248320, [
			'requests' => 2,
			'd:/orders:3' => 2,
		]);
		
		// assemble() ksorts its fields, so routes precede the dt:-built total
		return ($payload['durations'] ?? null) === [
				'/orders' => $vector([11 => 1]),
				'/user/:id' => $vector([0 => 1, 11 => 1]),
				'__total' => $vector([0 => 1, 11 => 2]),
			]
			&& isset($evicted['durations']) === false
			&& $evicted['requests'] === 2;
	}
	
	/**
	 * RULE: a duration in bucket 0 also counts into its part of the split —
	 * at most 5, at most 10, at most 25 ms, pinned AT the bounds — in the
	 * __total headline and in the route's own split, beside the coarse
	 * bucket; past bucket 0 there is no split. codesafe's
	 * Codesafe\Stats\Durations reads the same three parts.
	 */
	public function bucketZeroSplitsIntoThreeParts(): bool
	{
		return CodesafeRollup::DURATION_SPLIT === [5, 10]
			&& CodesafeRollup::DURATION_FINE_PARTS === 3
			&& CodesafeRollup::splitFor(0.0) === 0
			&& CodesafeRollup::splitFor(5.0) === 0
			&& CodesafeRollup::splitFor(5.1) === 1
			&& CodesafeRollup::splitFor(10.0) === 1
			&& CodesafeRollup::splitFor(10.1) === 2
			&& CodesafeRollup::splitFor(25.0) === 2
			&& CodesafeRollup::splitFor(25.1) === null
			&& CodesafeRollup::durationFields('/user/:id', 7.0) === ['dt:0', 'd:/user/:id:0', 'dtf:1', 'df:/user/:id:1']
			&& CodesafeRollup::durationFields('/orders', 30.0) === ['dt:1', 'd:/orders:1'];
	}
	
	/**
	 * RULE: dtf:/df: counters assemble into three-int splits under
	 * durations_fine — the route split on the LAST colon — and only beside
	 * the vector they split: no __total headline, no durations and no
	 * split; a route whose vector was evicted ships no split of its own.
	 * Falsify: drop the intersection — `/gone` ships a split of a vector the
	 * fragment does not carry.
	 */
	public function theSplitAssemblesBesideTheVectorItSplits(): bool
	{
		$payload = CodesafeRollup::assemble(29248320, [
			'requests' => 4,
			'dt:0' => 3,
			'dt:2' => 1,
			'd:/user/:id:0' => 2,
			'd:/orders:0' => 1,
			'd:/orders:2' => 1,
			'dtf:0' => 2,
			'dtf:2' => 1,
			'df:/user/:id:0' => 1,
			'df:/user/:id:2' => 1,
			'df:/orders:0' => 1,
			'df:/gone:1' => 1,
		]);
		
		$evicted = CodesafeRollup::assemble(29248320, [
			'requests' => 1,
			'd:/orders:0' => 1,
			'dtf:0' => 1,
			'df:/orders:0' => 1,
		]);
		
		return ($payload['durations_fine'] ?? null) === [
				'/orders' => [1, 0, 0],
				'/user/:id' => [1, 0, 1],
				'__total' => [2, 0, 1],
			]
			&& isset($evicted['durations']) === false
			&& isset($evicted['durations_fine']) === false;
	}
	
	/**
	 * RULE: a streaming response (text/event-stream) is held open for as
	 * long as the client listens — its wall time measures the subscription,
	 * not the work — so observe() counts it as a request and gives it no
	 * duration; otherwise every stream lands in the overflow bucket and one
	 * SSE endpoint owns the project's average. The media type the endpoint
	 * declares is the signal, whatever its case or charset suffix; a header
	 * that merely mentions the token is not.
	 */
	public function aStreamIsRecognisedByItsDeclaredContentType(): bool
	{
		return CodesafeRollup::isStream(['Content-Type: text/event-stream']) === true
			&& CodesafeRollup::isStream(['X-Accel-Buffering: no', 'content-type: TEXT/EVENT-STREAM; charset=utf-8']) === true
			&& CodesafeRollup::isStream(['Content-Type: text/html; charset=utf-8']) === false
			&& CodesafeRollup::isStream(['Content-Type: application/json']) === false
			&& CodesafeRollup::isStream(['Link: </sse>; rel="text/event-stream"']) === false
			&& CodesafeRollup::isStream([]) === false;
	}
	
	/**
	 * RULE: the body of a shipped fragment's 2xx answer goes to the
	 * `answered` hook — the Sender hands the Shield's ruleset version in it
	 * to the kernel (codesafe docs/plans/shield-auto-deploy.md P7.d); a
	 * refused fragment hands nothing. Skipped without APCu. Falsify: drop
	 * the answer as before — a quiet site hears an OFF only at its next
	 * five-minute pull.
	 */
	public function aShippedFragmentsAnswerGoesToTheHook(): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return true;
		}
		$heard = [];
		$ship = static function(?string $answer, string $install) use (&$heard): CodesafeRollup
		{
			$rollup = new class(new ArrayObject(['enabled' => true, 'url' => 'https://console.invalid', 'key' => 'k', 'rollups' => true]),
				$install, null, static function(string $body) use (&$heard): void
				{
					$heard[] = $body;
				}) extends CodesafeRollup
			{
				public ?string $answer = null;
				
				public function shipMinute(
					int $minute,
				): void
				{
					apcu_store($this->key(($minute - 1) . ':requests'), 3);
					$this->flush($minute);
				}
				
				protected function send(
					array $payload,
				): ?string
				{
					return $this->answer;
				}
			};
			$rollup->answer = $answer;
			$rollup->shipMinute(intdiv(time(), 60));
			
			return $rollup;
		};
		$answer = '{"success":true,"accepted":1,"shield":"' . str_repeat('a', 64) . '"}';
		$heardOne = $ship($answer, 'install-heard-' . uniqid());
		$refused = $ship(null, 'install-refused-' . uniqid());
		foreach([$heardOne, $refused] as $rollup)
		{
			apcu_delete(new APCUIterator('~^' . preg_quote($rollup->getPrefix(), '~') . '~'));
		}
		
		return $heard === [$answer];
	}
	
	/**
	 * RULE: a seq that starts over takes a new instance. Under apc.ttl APCu
	 * may drop the seq counter, which is only ever incremented, while the
	 * instance, read on every flush, survives: the old instance with a seq
	 * from 1 again repeats pairs the console has seen, and a console that
	 * dedups on (instance, seq) drops each fragment as a retry. Skipped
	 * without APCu. Falsify: take the instance before the seq — the third
	 * fragment ships the first one's instance with seq 1 again.
	 */
	public function aSeqThatStartsOverTakesANewInstance(): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return true;
		}
		$rollup = new class(new ArrayObject(['enabled' => true, 'url' => 'https://console.invalid', 'key' => 'k', 'rollups' => true]),
			'install-seq-' . uniqid()) extends CodesafeRollup
		{
			/** @var list<array{string, int}> */
			public array $sent = [];
			
			public function shipMinute(
				int $minute,
			): void
			{
				apcu_store($this->key(($minute - 1) . ':requests'), 3);
				$this->flush($minute);
			}
			
			/** what an idle eviction does: the seq counter gone, the instance kept */
			public function dropSeq(): void
			{
				apcu_delete($this->key(self::SEQ_KEY));
			}
			
			protected function send(
				array $payload,
			): ?string
			{
				$this->sent[] = [$payload['instance'], $payload['seq']];
				
				return null;
			}
		};
		$minute = intdiv(time(), 60);
		$rollup->shipMinute($minute);
		$rollup->shipMinute($minute + 1);
		$rollup->dropSeq();
		$rollup->shipMinute($minute + 2);
		apcu_delete(new APCUIterator('~^' . preg_quote($rollup->getPrefix(), '~') . '~'));
		[$first, $second, $restarted] = $rollup->sent + [null, null, null];
		
		return count($rollup->sent) === 3
			&& $first[1] === 1 && $second === [$first[0], 2]
			&& $restarted[1] === 1 && $restarted[0] !== $first[0];
	}
	
	/**
	 * RULE: a fragment names what sent it in the word the hello says, beside
	 * the machine it was counted on, so codesafe knows which client a server
	 * runs before any error arrives. Skipped without APCu. Falsify: ship no
	 * client.
	 */
	public function aFragmentNamesItsSender(): bool
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			return true;
		}
		$config = new ArrayObject([
			'enabled' => true,
			'url' => 'https://console.invalid',
			'key' => 'k',
			'rollups' => true,
		]);
		$rollup = new class($config, 'install-sender-' . uniqid()) extends CodesafeRollup
		{
			/** @var list<array<string, mixed>> */
			public array $sent = [];
			
			public function shipMinute(
				int $minute,
			): void
			{
				apcu_store($this->key(($minute - 1) . ':requests'), 3);
				$this->flush($minute);
			}
			
			protected function send(
				array $payload,
			): ?string
			{
				$this->sent[] = $payload;
				
				return null;
			}
		};
		$rollup->shipMinute(intdiv(time(), 60));
		apcu_delete(new APCUIterator('~^' . preg_quote($rollup->getPrefix(), '~') . '~'));
		$fragment = $rollup->sent[0] ?? [];
		
		return count($rollup->sent) === 1
			&& ($fragment['client'] ?? null) === Untracked::client()
			&& str_starts_with(Untracked::client(), 'php-library/')
			&& ($fragment['host'] ?? null) === CodesafeRollup::hostName((string)gethostname());
	}
	
	/**
	 * RULE: every APCu key carries the install's configured cache prefix.
	 * APCu belongs to the whole FPM pool and a pool can serve several
	 * installs; sharing the keys means they sum each other's counters,
	 * share one flush watermark, and — the one that cannot be repaired
	 * afterwards — ship as the same (instance, seq), which the console
	 * dedups against each other.
	 *
	 * No prefix configured leaves the keys exactly as they were, so an
	 * upgrade changes nothing for an install that names no namespace.
	 */
	public function keysCarryTheInstallNamespace(): bool
	{
		$prefix = static fn(?string $configured): string
			=> (new CodesafeRollup(null, $configured))->getPrefix();
		
		return $prefix('shop') === 'shop:' . CodesafeRollup::PREFIX
			&& $prefix('shop') !== $prefix('tenant-b')
			&& $prefix(null) === CodesafeRollup::PREFIX
			&& $prefix('') === CodesafeRollup::PREFIX;
	}
}
