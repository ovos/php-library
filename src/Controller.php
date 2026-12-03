<?php
declare(strict_types=1);

namespace Ovos;

use Ovos\Controller\Plugin;
use Ovos\Exception\NotFoundException;
use Ovos\Exception\Priority;
use Ovos\Exception\RuntimeException;
use Ovos\Logger\Traits\LogsEvents;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

use function array_column;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_shift;
use function array_values;
use function class_exists;
use function count;
use function implode;
use function in_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;
use function method_exists;
use function str_starts_with;
use function strpos;
use function substr;

use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * Controller
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Controller
{
	use LogsEvents;
	use Translatable;
	
	public const string NAMESPACE_PREFIX = 'Controllers\\';
	
	public const string WILDCARD = '*';
	
	protected Container $container;
	
	protected Application $app;
	
	protected Request $request;
	
	protected string $dispatchedAction;
	
	protected bool $dispatched = false;
	
	protected array $params = [];
	
	protected array $plugins = [];
	
	/**
	 */
	public function __construct()
	{
		$this->container = container();
		$this->app = $this->container
			->getClass(Application::class);
		
		$this->request = $this->app->getRequest();
		$this->request->setControllerInstance($this);
		
		$this->registerSystemPlugins();
		$this->registerPlugins();
	}
	
	public function dispatch(
		string $action,
		array $requestParams = [],
	): ?Response
	{
		$this->setDispatchedAction($action);
		
		$actionParams = $this->getActionParams($action, $requestParams);
		
		$this->preDispatch($actionParams);
		if($this->isDispatched())
		{
			return null;
		}
		
		// Run access checks before reporting missing action arguments.
		$method = new ReflectionMethod($this, $action);
		$missing = static::missingActionParams($method, $actionParams);
		if($missing !== [])
		{
			throw new NotFoundException(
				'%s::%s() requires $%s, which the request does not supply',
				static::class, $action, implode(', $', $missing));
		}
		
		// invokeArgs() coerces weakly, so any word given to a bool parameter
		// would read as true: `purge-events yse` must not confirm
		$loose = static::looseBoolParams($method, $actionParams);
		if($loose !== [])
		{
			throw new NotFoundException(
				'%s::%s() takes yes or no for $%s',
				static::class, $action, implode(', $', $loose));
		}
		
		$response = $method->invokeArgs($this, $actionParams);
		if($response)
		{
			if(($response instanceof Response) === false)
			{
				$response = $this->app->getResponse($response->__toString());
			}
		
			$this->app->setResponse($response); // for postDispatch
		}
		$this->postDispatch();
		
		return $response;
	}
	
	public function getActionParams(
		string $action,
		array $requestParams = [],
	): array
	{
		$count = count($requestParams);
		if($count === 0)
		{
			return [];
		}
		
		$method = new ReflectionMethod($this, $action);
		$methodParams = $method->getParameters();
		
		if($count === 1)
		{
			return $requestParams;
		}
		
		$namesOfMethodParams = array_column($methodParams, 'name');
		// Split parameters into positional and named arguments.
		$requestParamsUnnamed = $requestParamsNamed = [];
		while($requestParams !== [])
		{
			$requestParam = array_shift($requestParams);
			if(is_string($requestParam)
				&& ($requestParamCamelCase = Strings::camelCase($requestParam))
				&& in_array($requestParamCamelCase, $namesOfMethodParams, true) === true
				&& $requestParams !== [])
			{
				$requestParamsNamed[$requestParamCamelCase] = array_shift($requestParams);
			}
			else
			{
				$requestParamsUnnamed[] = $requestParam;
			}
		}
		
		return array_merge($requestParamsUnnamed, $requestParamsNamed);
	}
	
	/** @return string[] Required parameters absent from the request. */
	public static function missingActionParams(
		ReflectionFunctionAbstract $function,
		array $actionParams,
	): array
	{
		$positional = count(array_filter(array_keys($actionParams), is_int(...)));
		
		$missing = [];
		foreach($function->getParameters() as $parameter)
		{
			if($parameter->isOptional()
				|| $parameter->getPosition() < $positional
				|| array_key_exists($parameter->getName(), $actionParams))
			{
				continue;
			}
			
			$missing[] = $parameter->getName();
		}
		
		return $missing;
	}
	
	/**
	 * @return string[] Parameters a string argument would reach only by
	 * PHP's string-to-bool coercion, which makes every word but '' and '0'
	 * true. '', '0' and '1' are PHP's own spellings of a bool (a form's
	 * checkbox) and pass; a numeric string goes to a float, or to an int it
	 * fits, the type also admits; a type that admits a string or anything
	 * takes the word as it is.
	 */
	public static function looseBoolParams(
		ReflectionFunctionAbstract $function,
		array $actionParams,
	): array
	{
		$parameters = $function->getParameters();
		$byName = [];
		foreach($parameters as $parameter)
		{
			$byName[$parameter->getName()] = $parameter;
		}
		$variadic = $function->isVariadic() ? $parameters[count($parameters) - 1] : null;
		
		$loose = [];
		foreach($actionParams as $key => $value)
		{
			if(is_string($value) === false
				|| in_array($value, ['', '0', '1'], true))
			{
				continue;
			}
			
			// placed as PHP places it: a position, a name, else the variadic's rest
			$parameter = is_int($key) ? ($parameters[$key] ?? $variadic) : ($byName[$key] ?? $variadic);
			if($parameter === null
				|| static::coercesToBool($parameter->getType(), $value) === false)
			{
				continue;
			}
			
			$loose[$parameter->getName()] = $parameter->getName();
		}
		
		return array_values($loose);
	}
	
	/** Whether PHP's weak mode turns this string into a bool for this type. */
	protected static function coercesToBool(
		?ReflectionType $type,
		string $value,
	): bool
	{
		// a union lists its members; a DNF member (A&B) never takes a string
		$names = [];
		foreach($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member)
		{
			if($member instanceof ReflectionNamedType)
			{
				$names[] = $member->getName();
			}
		}
		
		// mixed and no type never coerce; the literal types true and false
		// refuse a string themselves
		if(in_array('bool', $names, true) === false
			|| in_array('string', $names, true))
		{
			return false;
		}
		
		if(is_numeric($value) === false)
		{
			return true;
		}
		if(in_array('float', $names, true))
		{
			return false;
		}
		if(in_array('int', $names, true) === false)
		{
			return true;
		}
		
		// an int takes a numeric string only within its range: PHP's own parse
		// gives an int, or a float that must fit (ZEND_DOUBLE_FITS_LONG)
		$number = $value + 0;
		
		return is_float($number)
			&& ($number >= (float)PHP_INT_MIN && $number < (float)PHP_INT_MAX) === false;
	}
	
	public function setDispatchedAction(
		string $dispatchedAction,
	): static
	{
		$this->dispatchedAction = $dispatchedAction;
		
		return $this;
	}
	
	public function getDispatchedAction(): string
	{
		return $this->dispatchedAction;
	}
	
	public function setParams(
		array $params,
	): static
	{
		$this->params = $params;
		
		return $this;
	}
	
	public function getParams(): array
	{
		return $this->params;
	}
	
	public function preDispatch(
		array $actionParams,
	): void
	{
		$this->preDispatchPlugins();
	}
	
	public function postDispatch(): void
	{
		$this->postDispatchPlugins();
	}
	
	public function getRequest(): Request
	{
		return $this->app->getRequest();
	}
	
	public function getRouter(): Router
	{
		return $this->app->getRouter();
	}
	
	public function setDispatched(
		bool $dispatched,
	): static
	{
		$this->dispatched = $dispatched;
		
		return $this;
	}
	
	public function isDispatched(): bool
	{
		return $this->dispatched;
	}
	
	public function registerSystemPlugins(): void
	{
		$systemConfig = $this->app->getConfig()->system;
		if($systemConfig->plugins === null)
		{
			return;
		}
		
		// fetch default plugins
		$plugins = $systemConfig->plugins->default
			->get($this->app->getInterface());
		if($plugins === null)
		{
			return;
		}
		
		// handle adding & skipping of controller-specific plugins
		$groups = $systemConfig->plugins->groups;
		if($groups !== null)
		{
			$plugins = $this->getGroupsPlugins($plugins, $groups);
		}
		
		$this->loadPluginsFromConfig($plugins);
	}
	
	public function getGroupsPlugins(
		ArrayObject $plugins,
		ArrayObject $groups,
	): ArrayObject
	{
		if($groups->count() === 0)
		{
			return $plugins;
		}
		
		// name of the class without Controllers\ namespace
		$currentController = $this->getName();
		
		foreach($groups as $group)
		{
			$plugins = $this->getGroupPlugins(
				$plugins,
				$group,
				$currentController,
			);
		}
		
		return $plugins;
	}
	
	/**
	 * The dispatch lifecycle by NAME — never an action, whoever declares it.
	 * An APPLICATION override moves a hook's declaring class out of the
	 * framework, so the family rule in resolveActionMethod() cannot see one;
	 * these three names are the dispatch contract itself — fixed, not a list
	 * that grows.
	 */
	protected const array HOOKS = ['dispatch', 'preDispatch', 'postDispatch'];
	
	/**
	 * The canonical method name for a URL action, or null when the segment
	 * must not dispatch.
	 *
	 * Two rules, both learned the hard way:
	 *
	 * 1. PUBLIC ONLY. method_exists() answers true for protected methods, and
	 *    the call is made from inside this class — an ancestor of every
	 *    controller — so PHP happily invokes them. Every protected helper on
	 *    every controller was therefore a URL-addressable endpoint, and a
	 *    codebase that avoids `private` (house style) has nothing but those.
	 *
	 * 2. NOT FRAMEWORK-DECLARED. dispatch() is public, so /<controller>/
	 *    dispatch/<action> re-entered the dispatcher and ran <action> while
	 *    the request still reported "dispatch" as its action — the string
	 *    authorization plugins look up. Every list-based admin or demo guard
	 *    was bypassable that way. The exclusion covers the whole Controller
	 *    FAMILY (this class and Controller\*), not just this class:
	 *    Controller\Cli declares ten public plumbing methods of its own, and
	 *    its preDispatch OVERRIDE had moved that hook's declaring class off
	 *    the base — quietly re-exposing it on every CLI controller. No
	 *    framework controller base contributes actions; the whole public
	 *    surface is plumbing. The family is also exactly as far as the rule
	 *    CAN see: only controllers dispatch, and single inheritance pins
	 *    every ancestor of a dispatched class to this family — so the rule
	 *    claims no more than its callers guarantee. (Module controllers live
	 *    in the application namespace and are untouched.)
	 *
	 * 3. NEVER THE HOOKS. dispatch/preDispatch/postDispatch are refused by
	 *    NAME, whoever declares them — an application override is dispatch
	 *    machinery all the same. Compared on the reflected name, which is the
	 *    declared spelling, so a lowercase probe cannot slip past.
	 *
	 * The returned name is the DECLARED spelling. PHP dispatches methods
	 * case-insensitively while guard maps compare strings, so /errors/deletE
	 * used to reach delete() past a map that lists "delete" — canonicalising
	 * here means the rest of the stack only ever sees one spelling.
	 */
	public static function resolveActionMethod(
		string $controllerClass,
		string $method,
	): ?string
	{
		if($method === '' || method_exists($controllerClass, $method) === false)
		{
			return null;
		}
		
		$reflection = new ReflectionMethod($controllerClass, $method);
		$declaring = $reflection->getDeclaringClass()->getName();
		
		if($reflection->isPublic() === false
			|| $reflection->isStatic()
			|| in_array($reflection->getName(), self::HOOKS, true)
			|| $declaring === self::class
			|| str_starts_with($declaring, self::class . '\\'))
		{
			return null;
		}
		
		return $reflection->getName();
	}
	
	public function getName(): string
	{
		return substr(static::class,
			strpos(static::class, '\\') + 1);
	}
	
	/**
	 * Whether a configured controller entry covers a controller: the entry
	 * names the controller itself, or a whole namespace above it — "System"
	 * covers System\Events, "Api\V1\Shield" covers Api\V1\Shield and never
	 * Api\V1\ShieldRules. A plain prefix match let an entry cover every
	 * sibling that merely begins with the same letters, which made a group
	 * that skips Auth publish an admin-only controller added next to a
	 * public one.
	 */
	public static function matchesController(
		string $controller,
		string $entry,
	): bool
	{
		return $controller === $entry
			|| str_starts_with($controller, $entry . '\\');
	}
	
	public function getGroupPlugins(
		ArrayObject $plugins,
		ArrayObject $group,
		string $currentController,
	): ArrayObject
	{
		if($group->controllers === null
			|| $group->controllers->count() === 0)
		{
			return $plugins;
		}
		
		foreach($group->controllers as $controller)
		{
			if(self::matchesController($currentController, (string)$controller) === false)
			{
				continue;
			}
			
			$controllerPlugins = $group->get($this->app->getInterface());
			
			if($controllerPlugins !== null)
			{
				$plugins = $this->getControllerPlugins(
					$plugins,
					$controllerPlugins,
				);
			}
			
			break; // no need to check further
		}
		
		return $plugins;
	}
	
	public function getControllerPlugins(
		ArrayObject $plugins,
		ArrayObject $controllerPlugins,
	): ArrayObject
	{
		// skip
		if($controllerPlugins->skip !== null
			&& count($controllerPlugins->skip))
		{
			foreach($controllerPlugins->skip as $skip)
			{
				// avoid manipulating the current object during iteration 
				$offsetsToUnset = [];
				
				foreach($plugins as $offset => $plugin)
				{
					if($skip === self::WILDCARD) // skip all
					{
						$offsetsToUnset[] = $offset;
						
						continue;
					}
					
					if($skip === $plugin)
					{
						$offsetsToUnset[] = $offset;
						
						break; // no need to check further
					}
				}
				
				foreach($offsetsToUnset as $offsetToUnset)
				{
					$plugins->offsetUnset($offsetToUnset);
				}
			}
		}
		
		// add
		if($controllerPlugins->add !== null
			&& count($controllerPlugins->add))
		{
			foreach($controllerPlugins->add as $add)
			{
				$plugins->append($add);
			}
		}
		
		return $plugins;
	}
	
	protected function loadPluginsFromConfig(
		?ArrayObject $plugins,
	): static
	{
		if($plugins === null)
		{
			return $this;
		}
		
		foreach($plugins as $plugin)
		{
			/** @var Plugin $instance */
			$instance = $this->container
				->injectClass(self::resolvePluginClass($plugin));
			$this->addPlugin($instance);
		}
		
		return $this;
	}
	
	/**
	 * A configured plugin name to its class: a leading "\" is an absolute
	 * FQCN; a bare name resolves in the application's Plugins\ namespace
	 * first (so an app can override), then falls back to the framework's
	 * Ovos\Plugins\ - the same cascade view helpers use. So the config can
	 * say "Security\Csrf" instead of "\Ovos\Plugins\Security\Csrf".
	 */
	public static function resolvePluginClass(
		string $plugin,
	): string
	{
		if(str_starts_with($plugin, '\\') === true)
		{
			if(class_exists($plugin) === false)
			{
				throw new RuntimeException(
					'Plugin class does not exist "%s".',
					$plugin,
				);
			}
			
			return $plugin;
		}
		
		$application = 'Plugins\\' . $plugin;
		if(class_exists($application) === true)
		{
			return $application;
		}
		
		$framework = 'Ovos\Plugins\\' . $plugin;
		if(class_exists($framework) === true)
		{
			return $framework;
		}
		
		throw new RuntimeException(
			'Plugin class does not exist: tried "%s" and "%s".',
			$application,
			$framework,
		);
	}
	
	public function registerPlugins(): void
	{
	}
	
	public function addPlugin(
		Plugin $plugin,
		?string $symbol = null,
	): static
	{
		if($symbol === null)
		{
			$symbol = $plugin->getSymbol();
		}
		
		$this->plugins[$symbol] = $plugin;
		
		return $this;
	}
	
	public function getPlugin(
		?string $symbol = null,
		array $arguments = [],
	): mixed
	{
		if($this->hasPlugin($symbol) === false)
		{
			return null;
		}
		
		$instance = $this->plugins[$symbol];
		if(method_exists($instance, $symbol))
		{
			return $instance->$symbol($arguments);
		}
		
		return $instance;
	}
	
	public function hasPlugin(
		?string $symbol = null,
	): bool
	{
		return array_key_exists($symbol, $this->plugins);
	}
	
	public function __call(
		string $symbol,
		array $arguments,
	): mixed
	{
		if($this->hasPlugin($symbol) === false)
		{
			// almost always a typo'd method name ($this->output() vs log());
			// stays null-returning — probing an optional plugin through its
			// magic accessor is a documented pattern — but no longer silent:
			// the null otherwise vanishes into business logic undebuggably.
			// Per-request optional probes belong on getPlugin() directly.
			$this->logUnknownSymbol($symbol);
			
			return null;
		}
		
		return $this->getPlugin($symbol, $arguments);
	}
	
	/**
	 * Best-effort — a missing Events service must not turn a typo into a
	 * fatal, and the log call itself must never recurse or throw
	 */
	protected function logUnknownSymbol(
		string $symbol,
	): void
	{
		try
		{
			$this->logEvent('Unknown method/plugin "%s" called on %s (returned null — typo?)',
				$symbol,
				static::class,
				priority: Priority::WARNING);
		}
		catch(Throwable)
		{
			// stay quiet rather than break the caller
		}
	}
	
	public function removePlugin(
		string $symbol,
	): static
	{
		unset($this->plugins[$symbol]);
		
		return $this;
	}
	
	public function preDispatchPlugins(): void
	{
		foreach($this->plugins as $plugin)
		{
			if($this->isDispatched())
			{
				break;
			}
			
			if($plugin->isEnabled() === false)
			{
				continue;
			}
			
			$plugin->preDispatch();
		}
	}
	
	public function postDispatchPlugins(): void
	{
		foreach($this->plugins as $plugin)
		{
			if($this->isDispatched())
			{
				break;
			}
			
			if($plugin->isEnabled() === false)
			{
				continue;
			}
			
			$plugin->postDispatch();
		}
	}
}
