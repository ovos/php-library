<?php
declare(strict_types=1);

namespace Ovos;

use Ovos\Exception\NotFoundException;

use function class_exists;
use function preg_match;

/**
 * Dispatcher
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Dispatcher
{
	protected Container $container;
	
	public function __construct(
		Container $container,
	)
	{
		$this->container = $container;
	}
	
	public function dispatch(
		Request $request,
	): ?Response
	{
		$controllerClass = $request->getControllerClass();
		if(preg_match('~^[[:alnum:]\\\\]+$~i', $controllerClass) !== 1) // alnum + \
		{
			throw new NotFoundException(
				'Invalid controller name.');
		}
		$controllerClassNs = Controller::NAMESPACE_PREFIX . $controllerClass;
		if(class_exists($controllerClassNs) === false)
		{
			throw new NotFoundException(
				'Controller class does not exist "%s".', $controllerClassNs);
		}
		
		/** @var Controller $controller */
		$controller = $this->container
			->getClass($controllerClassNs, $controllerClassNs);
		if($controller instanceof Controller === false)
		{
			throw new NotFoundException(
				'A controller has to extend a "Ovos\Controller" class.');
		}
		$controller->setParams($request->getParams());
		
		// re-checked here, not only in the router: a request whose action was
		// set by anything other than route parsing (a forward, a default)
		// reaches this point too, and the rule is the same one
		$action = Controller::resolveActionMethod($controller::class,
			$request->getActionMethod());
		if($action === null)
		{
			throw new NotFoundException(
				'No action "%s" on controller "%s"',
				$request->getActionMethod(), $controllerClass);
		}
		
		// set here and nowhere else: the codesafe rollup reads it as the route
		// that answered, which an error page built later must not take over
		$request->setDispatchedController($controller);
		
		return $controller->dispatch($action, $request->getParams());
	}
}
