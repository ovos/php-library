<?php
declare(strict_types=1);

namespace Ovos;

use Ovos\Environment\Loader as EnvLoader;
use Ovos\Exception\RuntimeException;
use Ovos\Exception\UnavailableException;
use Ovos\Config\Loader as ConfigLoader;
use Ovos\Response\Redirect;
use Ovos\Service\Memory;
use Throwable;

use function define;
use function sprintf;
use function ltrim;
use function str_starts_with;
use function strrpos;
use function substr;
use function array_merge;
use function array_unshift;
use function is_array;
use function count;
use function end;
use function implode;
use function set_include_path;
use function get_include_path;
use function error_get_last;
use function fastcgi_finish_request;
use function function_exists;
use function register_shutdown_function;

/**
 * Application
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Application
{
	public static ?Application $instance = null;
	
	// Interfaces
	public const string INT_HTTP = 'http';
	public const string INT_CLI = 'cli';
	
	// Container keys
	public const string CONTAINER_KEY_CONFIG = 'config';
	
	/**
	 * The configs fir
	 */
	public const string CONFIGS_DIR = BASE_DIR
		. 'application' . DIRECTORY_SEPARATOR
		. 'configs' . DIRECTORY_SEPARATOR;
	
	/**
	 * The environment state of the current application
	 */
	protected Environment $environment;
	
	/**
	 * The container for object instances of the current application
	 */
	protected ?Container $container = null;
	
	/**
	 * The interface of the current application
	 */
	protected string $interface = self::INT_HTTP;
	
	protected ?ArrayObject $config = null;
	
	/**
	 * @var ArrayObject[]
	 */
	protected array $configs = [];
	
	protected ?ArrayObject $bootstrap = null;
	
	protected ?string $domain = null;
	
	protected ?Request $request = null;
	
	protected ?Response $response = null;
	
	protected ?Router $router = null;
	
	/**
	 * Callbacks to run after the response has been sent (see afterResponse())
	 *
	 * @var callable[]
	 */
	protected array $afterResponse = [];
	
	/** @var Service[] */
	protected array $activeServices = [];

	/**
	 * Whether fastcgi_finish_request() released the client: the work after it
	 * costs the visitor nothing (the codesafe sender's retry waits for it)
	 */
	protected bool $responseFinished = false;
	
	/**
	 * Whether terminateServices() runs or ran (see isTerminating())
	 */
	protected bool $terminating = false;
	
	/**
	 * A response went out before the request ended (finishResponse()):
	 * nothing is sent after it
	 */
	protected bool $responseSentEarly = false;
	
	public function __construct(
		?string $interface = null, // @see self::INT_*
	)
	{
		$this->init();
		
		if($interface !== null)
		{
			$this->interface = $interface;
		}
		else if($this->getRequest()->isCli())
		{
			$this->interface = self::INT_CLI;
		}
		
		$this
			->initEnvironment()
			->initShutdownHandler()
			->initBootstrap()
			->initDomain()
			->initConstants()
			->initProtocol()
			->initModules()
			->initServices();
	}
	
	public function run(): void
	{
		$this->terminating = false;
		$request = $this->getRequest();
		
		$router = $this->getRouter();
		$router->route($request);
		
		// a resolver asked for a canonical redirect (e.g. a drifted SEO
		// slug) - send the 301 and skip dispatch entirely
		if(($redirect = $router->getRedirect()) !== null)
		{
			$this->setResponse(
				(new Redirect($redirect))->setHttpCode(301));
			
			return;
		}
		
		$this->dispatch($request);
	}
	
	public function dispatch(
		Request $request,
	): void
	{
		try
		{
			$dispatcher = $this->container->getClass(Dispatcher::class);
			if($response = $dispatcher->dispatch($request))
			{
				$this->setResponse($response);
			}
		}
		catch(RuntimeException $exception)
		{
			$this->getServices()->events->add($exception);
		}
	}
	
	public function getRouter(): Router
	{
		if($this->router === null)
		{
			$this->router = $this->container
				->get(Router::class);
		}
		
		return $this->router;
	}
	
	public function getRequest(): Request
	{
		if($this->request === null)
		{
			$this->request = $this->container
				->get(Request::class);
		}
		
		return $this->request;
	}
	
	public function getResponse(
		?string $response = null,
	): Response
	{
		if($this->response === null)
		{
			$this->response = $this->request->isCli()
				? new Response\Cli($response)
				: new Response\Html($response);
		}
		else if($response !== null)
		{
			$this->response->set($response);
		}
		
		return $this->response;
	}
	
	public function setResponse(
		Response $response,
	): static
	{
		$this->response = $response;
		
		return $this;
	}
	
	protected function init(): static
	{
		self::$instance = $this->getContainer()
			->registerValue(__CLASS__, $this, true)
			->get(__CLASS__);
		
		$this->container
			// Request is required by Memory
			->registerClass(Request::class)
			->registerClass(Router::class)
			->registerClass(Memory::SYMBOL, Memory::class);
		
		return $this;
	}
	
	protected function initEnvironment(): static
	{
		// get environment from the file
		$environmentFile = BASE_DIR . Environment::FILE;
		$loader = $this->container
			->getClass(EnvLoader::class);
		
		$environment = $loader->load($environmentFile);
		$this->environment = $environment ?: new Environment;
		
		$configsDir = defined('CONFIGS_DIR')
			? constant('CONFIGS_DIR')
			: self::CONFIGS_DIR;
		
		// the .env Environment is remembered (APCu, keyed by the file's mtime)
		// only once environments.yml has a section for it — a .env naming a
		// retired environment is never remembered at all. A failed resolution
		// also drops what an earlier boot remembered, so the corrected .env is
		// read on the very next request
		try
		{
			$this->config = $this->getConfig(
				$configsDir . 'environments.yml',
				$this->environment,
			);
		}
		catch(Throwable $e)
		{
			$loader->forget($environmentFile);
			
			throw $e;
		}
		
		if($environment !== null)
		{
			$loader->remember($environmentFile, $environment);
		}
		
		$this->container
			->registerObject(Environment::class, $this->environment)
			->registerObject(self::CONTAINER_KEY_CONFIG, $this->config);
		
		return $this;
	}
	
	public function getEnvironment(): Environment
	{
		return $this->environment;
	}
	
	public function getEnv(): string
	{
		return $this->environment->getEnv();
	}
	
	public function setInterface(
		string $interface,
	): static
	{
		$this->interface = $interface;
		
		return $this;
	}
	
	public function getInterface(): string
	{
		return $this->interface;
	}
	
	public function isInterfaceHttp(): bool
	{
		return $this->interface === self::INT_HTTP;
	}
	
	public function isInterfaceCli(): bool
	{
		return $this->interface === self::INT_CLI;
	}
	
	/**
	 * Returns the config object (with optional array access)
	 */
	public function getConfig(
		?string $configFile = null,
		?Environment $environment = null,
	): ArrayObject
	{
		if($environment === null && $configFile === null)
		{
			return $this->config;
		}
		
		if(isset($this->configs[$configFile]) === false)
		{
			/** @var ConfigLoader $loader */
			$loader = $this->container->getClass(ConfigLoader::class, 
			ConfigLoader::class,
			);
			
			$config = $loader->load($configFile, $environment);
			$this->configs[$configFile] = $config;
		}
		
		return $this->configs[$configFile];
	}
	
	/**
	 * Sets up shutdown handler
	 */
	protected function initShutdownHandler(): static
	{
		register_shutdown_function(array($this, 'handleShutdown'));
		
		return $this;
	}
	
	/**
	 * Initializes the current bootstrap
	 */
	protected function initBootstrap(): static
	{
		$systemConfig = $this->getConfig()->system;
		$bootstraps = $systemConfig->bootstraps;
		
		if($bootstraps === null)
		{
			return $this;
		}
		
		$iterator = $bootstraps->getIterator();
		$this->setBoostrap($iterator->current());
		
		if(count($bootstraps) === 1)
		{
			return $this;
		}
		
		if(!isset($_SERVER['REQUEST_URI']))
		{
			return $this;
		}
		
		// check from second bootstrap
		while($bootstrap = $iterator->current())
		{
			if(str_starts_with((string)($_SERVER['REQUEST_URI'] ?? ''),
				$systemConfig->path . $bootstrap->path))
			{
				$this->setBoostrap($bootstrap);
			}
			
			$iterator->next();
		}
		
		return $this;
	}
	
	public function setBoostrap(
		ArrayObject $bootstrap,
	): static
	{
		$this->bootstrap = $bootstrap;
		if($controller = $this->bootstrap->controller
			->get($this->getInterface()))
		{
			$this->getRequest()
				->setController($controller)
				->setControllerClass(Strings::studlyCase($controller));
		}
		
		return $this;
	}
	
	public function getBootstrap(): ?ArrayObject
	{
		return $this->bootstrap;
	}
	
	/**
	 * Initializes the current domain
	 */
	protected function initDomain(): static
	{
		$systemConfig = $this->getConfig()->system;
		/** @var string $domain */
		$domain = $systemConfig->domain; // if there is just one
		/** @var ArrayObject $domains */
		$domains = $systemConfig->domains; // if there are many
		
		// CLI applications don't have domains
		if($domain === null
			&& $domains === null)
		{
			return $this;
		}
		
		if($domain !== null
			&& $domains === null)
		{
			$this->setDomain($domain);
			
			return $this;
		}
		
		if($domain !== null
			&& $domains !== null)
		{
			// merge into a single array object
			$domains = $domains->getArrayCopy();
			array_unshift($domains, $domain);
			$domains = new ArrayObject($domains);
		}
		
		$iterator = $domains->getIterator();
		$this->setDomain($iterator->current());
		
		if(count($domains) === 1)
		{
			return $this;
		}
		
		if(isset($_SERVER['SERVER_NAME']) === false)
		{
			return $this;
		}
		
		// compare SERVER_NAME against a list of domains in config and set the matching one
		while($current = $iterator->current())
		{
			if(str_contains((string)($_SERVER['SERVER_NAME'] ?? ''), $current)) // in theory str_starts_with should be sufficient,
			// but we allow the case of misconfigured domains (e.g. www.domain.com instead of domain.com)
			{
				$this->setDomain($current);
			}
			
			$iterator->next();
		}
		
		return $this;
	}
	
	public function setDomain(
		string $domain,
	): static
	{
		$this->domain = $domain;
		
		return $this;
	}
	
	public function getDomain(): ?string
	{
		return $this->domain;
	}
	
	/**
	 * Initializes constants
	 */
	protected function initConstants(): static
	{
		$systemConfig = $this->getConfig()->system;
		$bootstrap = $this->getBootstrap();
		$domain = $this->getDomain();
		
		$systemPath = $systemConfig->path;
		$routePath = $systemPath;
		
		if($systemConfig->route_path)
		{
			$routePath = $systemPath . $systemConfig->route_path;
		}
		
		if($bootstrap)
		{
			if($bootstrap->path)
			{
				$systemPath = $systemConfig->path . $bootstrap->path;
				$routePath = $systemPath;
			}
			
			if($bootstrap->route_path)
			{
				$routePath = $systemPath . $bootstrap->route_path;
			}
		}
		
		$domainWithPort = $domain;
		if($systemConfig->port)
		{
			$domainWithPort.= ':' . $systemConfig->port;
		}
		
		// SYSTEM_HOST
		$systemHost = $domainWithPort !== null
			? sprintf('%s://%s', $systemConfig->protocol, $domainWithPort)
			: null;
		define('SYSTEM_HOST', $systemHost);
		// SYSTEM_HOST_HTTPS
		$systemHostHttps = $domainWithPort !== null
			? 'https://' . $domainWithPort
			: null;
		define('SYSTEM_HOST_HTTPS', $systemHostHttps);
		// SYSTEM_PATH
		define('SYSTEM_PATH', $systemPath);
		// ROUTE_PATH
		define('ROUTE_PATH', $routePath);
		// LOGS_DIR
		define('LOGS_DIR', BASE_DIR . 'application' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR);
		// RESOURCES_DIR
		define('RESOURCES_DIR', BASE_DIR . 'application' . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR);
		
		return $this;
	}
	
	/**
	 * Initializes protocol (http or https)
	 * Redirects to the correct protocol if needed
	 */
	protected function initProtocol(): static
	{
		if($this->isInterfaceHttp() === false)
		{
			return $this;
		}
		
		if(Client::getProtocol() !== $this->getConfig()->system->protocol)
		{
			$this->setResponse((new Redirect)
				->withHost()
				->withQueryString()
			);
			
			exit; // response is handled in handleShutdown()
		}
		
		return $this;
	}
	
	/**
	 * Initializes modules
	 */
	protected function initModules(): static
	{
		$modules = $this->getConfig()->system->modules;
		if($modules === null)
		{
			return $this;
		}
		
		foreach($modules as $module)
		{
			$module->path = Dir::normalize($module->path);
			
			if($module->translations)
			{
				Translator::addTranslationsPath(BASE_DIR
					. $module->path . DIRECTORY_SEPARATOR
					. 'translations' . DIRECTORY_SEPARATOR
				);
			}
			
			if($module->views)
			{
				set_include_path
				(
					implode
					(
						PATH_SEPARATOR,
						[
							BASE_DIR . $module->path
							. DIRECTORY_SEPARATOR . 'views',
							get_include_path()
						]
					)
				);
			}
		}
		
		return $this;
	}
	
	/**
	 * Initializes services
	 */
	protected function initServices(): static
	{
		/** @var Services $services */
		$services = $this->container
			->registerCallable(Services::class,
			function(Container $container)
			{
				$servicesConfig = $container->get(self::CONTAINER_KEY_CONFIG)
					->system->services;
				
				/**
				 * @var Services $servicesClass
				 */
				$servicesClass = self::servicesContainerClass(
					$servicesConfig->get('container'),
					$servicesConfig->get('namespace'),
				);
				
				return new $servicesClass($container);
			})
			->get(Services::class);
		
		$servicesToRegister = $services->getConfig()
			->get($this->getInterface());
		if($servicesToRegister === null)
		{
			return $this;
		}
		
		$symbols = [];
		foreach($servicesToRegister as $service)
		{
			$serviceClass = self::resolveServiceClass(
				$service,
				$services::class,
			);
			
			$services->register($serviceClass::SYMBOL, $serviceClass);
			$symbols[$serviceClass::SYMBOL] = $serviceClass::SYMBOL;
		}
		
		foreach($symbols as $symbol)
		{
			$this->activeServices[$symbol] = $services->get($symbol);
			$this->activeServices[$symbol]->boot($this);
		}

		return $this;
	}
	
	/**
	 * The Services container class to instantiate. An explicit "container"
	 * (a leading "\" is absolute, else it is taken under Ovos\) wins, for
	 * back-compat and the rare custom class name; otherwise "namespace:
	 * Codesafe" yields the conventional Codesafe\Services; otherwise the base
	 * Services. The bare-name service cascade later derives its root from
	 * whatever class this returns, so "namespace" alone configures both.
	 */
	public static function servicesContainerClass(
		?string $container,
		?string $namespace = null,
	): string
	{
		if($container !== null)
		{
			return str_starts_with($container, '\\') === true
				? $container
				: 'Ovos\\' . $container;
		}
		
		if($namespace !== null && $namespace !== '')
		{
			return ltrim($namespace, '\\') . '\Services';
		}
		
		return Services::class;
	}
	
	/**
	 * A configured service name to its class: a leading "\" is an absolute
	 * FQCN; a bare name resolves in the PROJECT'S Service\ namespace first
	 * (derived from the custom services container class - so with
	 * "container: \Codesafe\Services", "Auth" finds Codesafe\Service\Auth),
	 * then falls back to the framework's Ovos\Service\ - the same cascade
	 * plugins use. Projects no longer need "\Codesafe\Service\Auth" spelled
	 * out.
	 */
	public static function resolveServiceClass(
		string $service,
		?string $servicesContainer = null,
	): string
	{
		if(str_starts_with($service, '\\') === true)
		{
			if(class_exists($service) === false)
			{
				throw new RuntimeException(
					'Service class does not exist "%s".',
					$service,
				);
			}
			
			return $service;
		}
		
		// the project namespace comes from its Services container class:
		// \Codesafe\Services -> Codesafe\Service\<name>
		$application = null;
		if($servicesContainer !== null
			&& $servicesContainer !== Services::class
			&& ($position = strrpos($servicesContainer, '\\')) !== false)
		{
			$application = ltrim(substr($servicesContainer, 0, $position), '\\')
				. '\Service\\' . $service;
			if(class_exists($application) === true)
			{
				return $application;
			}
		}
		
		$framework = 'Ovos\Service\\' . $service;
		if(class_exists($framework) === true)
		{
			return $framework;
		}
		
		throw new RuntimeException(
			$application === null
				? 'Service class does not exist "%s".'
				: 'Service class does not exist: tried "' . $application . '" and "%s".',
			$framework,
		);
	}
	
	public function getServices(): Services
	{
		return $this->container
			->getClass(Services::class);
	}
	
	/**
	 * Registers a callback to run after the response has been sent to the
	 * client (post fastcgi_finish_request), for deferred, non-blocking work.
	 * Callbacks run from handleShutdown() in registration order.
	 */
	public function afterResponse(callable $callback): static
	{
		$this->afterResponse[] = $callback;
		
		return $this;
	}
	
	/** whether the client already has its response (fastcgi_finish_request() ran and answered true) */
	public function isResponseFinished(): bool
	{
		return $this->responseFinished;
	}
	
	/**
	 * Whether the request is being wound up, or was: the afterResponse()
	 * callbacks run, the services' terminate() after them, or what PHP still
	 * calls after both (a later shutdown function, a destructor). A callback
	 * registered now is not called any more - work that would be deferred is
	 * done at once instead
	 */
	public function isTerminating(): bool
	{
		return $this->terminating;
	}
	
	/**
	 * Sends $response now and releases the client (fastcgi_finish_request()),
	 * so the request goes on working with nobody waiting - the page cache
	 * serves a stale page this way and renders the fresh one after it.
	 * Nothing is sent after it: the response the request ends with, an error
	 * page included, stays unsent (the client is gone, and its headers went
	 * with the first one). False, and nothing sent, where the client cannot
	 * be released early: not an HTTP request, no FastCGI (mod_php), or a
	 * response already out
	 */
	public function finishResponse(
		Response $response,
	): bool
	{
		if($this->responseSentEarly === true
			|| $this->isInterfaceHttp() === false
			|| function_exists('fastcgi_finish_request') === false)
		{
			return false;
		}
		
		// sent on its own: the request's response, which the action and the
		// layout go on rendering into, is never sent
		$this->sendResponse($response);
		$this->responseSentEarly = true;
		$this->responseFinished = fastcgi_finish_request();
		
		return true;
	}
	
	public function handleShutdown(): void
	{
		if($error = error_get_last())
		{
			try
			{
				$this->getServices()->events->handleError(
					$error['type'],
					$error['message'],
					$error['file'],
					$error['line'],
				);
			}
			catch(Throwable $throwable)
			{
				// handleError() throws the converted ErrorException — during
				// shutdown that would abort this handler before the response
				// is sent; collect it like a regular event instead
				$this->getServices()->events
					->add($throwable)
					->log($throwable);
			}
		}
		
		// get the response to be sent
		$response = $this->getResponse();
		
		$hasEvents = $this->getServices()->events->count() > 0;
		
		// handle erroneous response
		if($hasEvents)
		{
			// set a default error code that can be overwritten by the events controller
			$response->setHttpCode(500);
			
			// an unreachable dependency is a 503: the code did not fail, and the
			// caller may come back (the events controller says the same for HTML)
			$events = $this->getServices()->events->toArray();
			if(end($events) instanceof UnavailableException)
			{
				$response->setHttpCode(503);
			}
			
			/// JSON
			if($this->getResponse() instanceof Response\Json)
			{
				if($this->getConfig()->system->debug)
				{
					$errors = [];
					foreach($this->getServices()->events as $event)
					{
						/** @var $event Exception */
						$errors[] = $event->__toString();
					}
					/** @var Response\Json $response */
					if(isset($response->errors) && is_array($response->errors))
					{
						$response->errors = array_merge($response->errors, $errors);
					}
					else
					{
						$response->errors = $errors;
					}
				}
				
				$response->success = false;
			}
			
			// HTML, CLI or JSON with HTTP debug
			if($this->getResponse() instanceof Response\Html
				|| $this->getResponse() instanceof Response\Cli
				|| $this->getRequest()->isHttpDebug())
			{
				/** @var Response\Html $response */
				// capture any already-rendered output WITHOUT sending headers —
				// send() would emit http_response_code() with the default 500 and
				// latch headersSent, so the events controller's 404/403 could no
				// longer take effect (the code below relies on it overwriting it)
				$output = (string)$response;
				
				$errorController = new \Controllers\System\Events;
				try
				{
					$response = $errorController->dispatch('index', [$output]);
				}
				catch(Throwable $throwable)
				{
					$this->getServices()->events->log($throwable);
				}
			}
		}
		
		// send the response
		try
		{
			$this->sendResponse($response);
		}
		catch(Throwable $throwable)
		{
			$this->getServices()->events->log($throwable);
		}
		
		// Release the client before deferred work unless finishResponse() already did.
		if(function_exists('fastcgi_finish_request')
			&& $this->isInterfaceHttp()
			&& $this->responseSentEarly === false)
		{
			$this->responseFinished = fastcgi_finish_request();
		}
		
		$this->terminateServices();

		// exit with error status for github actions
		if($hasEvents)
		{
			// a plain exit(1) here would skip the shutdown functions registered after this handler,
			// among them the release of the cache reload flag (Versioned\SharedRules::lead())
			register_shutdown_function(static function(): never
			{
				exit(1);
			});
		}
	}

	protected function terminateServices(): void
	{
		$this->terminating = true;
		
		foreach($this->afterResponse as $callback)
		{
			try
			{
				$callback();
			}
			catch(Throwable $throwable)
			{
				$this->getServices()->events->log($throwable);
			}
		}
		$this->afterResponse = [];
		
		foreach($this->activeServices as $service)
		{
			try
			{
				$service->terminate();
			}
			catch(Throwable)
			{
				// A failed consumer must not prevent the others from finishing.
			}
		}
		$this->activeServices = [];
		
		// Every consumer has now had access to the collected events.
		try
		{
			$this->getServices()->events->clear();
		}
		catch(Throwable)
		{
			// Shutdown may follow a failure before services were initialized.
		}
	}
	
	public function getContainer(): Container
	{
		if($this->container === null)
		{
			$this->container = container();
		}
		
		return $this->container;
	}
	
	/**
	 * Sends a response
	 */
	protected function sendResponse(
		?Response $response,
	): static
	{
		if($response === null)
		{
			return $this;
		}
		
		// one response per request: after one went out early (finishResponse())
		// the client is gone, and a second would only fail on its headers
		if($response->isSent() || $this->responseSentEarly === true)
		{
			return $this;
		}
		
		if($response instanceof Response\Json)
		{
			/**
			 * @var Response\Json $response
			 */
			$this->sendJsonResponse($response);
		}
		else if($response instanceof Response\Html)
		{
			/*** @var Response\Html $response */
			$this->sendProfiledResponse($response);
		}
		else if($response instanceof Response\Cli)
		{
			/*** @var Response\Cli $response */
			$this->sendProfiledResponse($response);
		}
		else
		{
			/*** @var Response $response */
			$response->send();
		}
		
		return $this;
	}
	
	/**
	 * Sends a JSON response
	 */
	protected function sendJsonResponse(
		Response\Json $response,
	): static
	{
		$profilers = $this->getConfig()->system->profilers;
		
		if($this->getRequest()->isHttpDebug())
		{
			$response->setOptions(JSON_PRETTY_PRINT);
		}
		$response->send();
		
		if($profilers->enabled
			&& $this->isInterfaceCli()
			&& $profilers->append->cli
		)
		{
			foreach($profilers->helpers as $helper)
			{
				echo View::$helper(); // calls __toString
			}
		}
		
		return $this;
	}
	
	/**
	 * Sends a profiled response
	 */
	protected function sendProfiledResponse(
		Response $response,
	): static
	{
		$response->send();
		
		$profilers = $this->getConfig()->system->profilers;
		if($profilers->enabled)
		{
			if($this->isInterfaceCli() && $profilers->append->cli)
			{
				foreach($profilers->helpers as $helper)
				{
					echo View::$helper(); // calls __toString
				}
			}
		}
		
		return $this;
	}
}

/**
 * Helper function for accessing the app
 */
function app(): Application
{
	return Application::$instance;
}

/**
 * Returns the config array
 */
function config(): ArrayObject
{
	return app()->getConfig();
}

function request(): Request
{
	return app()->getRequest();
}

function locale(): Locale
{
	return app()->getRequest()->getLocale();
}

function console(
	...$messages,
): Console
{
	return container()
		->getClass(Console::class)
		->setMessages(...$messages);
}

function services(): Services
{
	return app()->getServices();
}
