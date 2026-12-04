<?php
declare(strict_types=1);

namespace Ovos;

use Ovos\Session\Storable;

use function array_keys;
use function array_merge;
use function array_search;
use function array_shift;
use function array_unshift;
use function count;
use function end;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_scalar;
use function is_string;
use function key;
use function parse_url;
use function preg_match;
use function preg_split;
use function reset;
use function sort;
use function str_contains;
use function strlen;
use function strpos;
use function substr;
use function trim;

use const PHP_URL_PATH;

/**
 * Url
 *
 * Stored in a json session as its components, its locale's URL name (null
 * while it follows the request's locale) and its relative flag (see
 * toSession())
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Url implements Storable
{
	/**
	 * The keys of the session form, sorted
	 */
	protected const array SESSION_KEYS = [
		'components',
		'locale',
		'relative',
	];
	
	protected ?Locale $locale = null;
	
	protected array $components = [];
	
	protected bool $relative = false;
	
	/**
	 * @param string|int[] $components
	 */
	public function __construct(
		...$components,
	)
	{
		$componentsCount = count($components);
		if($componentsCount)
		{
			$urlComponents = [];
			foreach($components as $component)
			{
				$urlComponents[] = self::getUrlComponents($component);
			}
			unset($component);
			// https://github.com/kalessil/phpinspectionsea/blob/master/docs/performance.md#slow-array-function-used-in-loop
			$urlComponents = array_merge(...$urlComponents);
			
			$this->setComponents($urlComponents);
			
			return;
		}
		
		$this->setComponents(self::getRequestComponents(), true);
	}
	
	public static function getUrlComponents(
		bool|int|float|string $url,
	): array
	{
		if(is_string($url) === false)
		{
			return [$url];
		}
		
		$position = strpos($url, '/');
		if($position === false)
		{
			return [$url];
		}
		if($position === 0)
		{
			return [];
		}
		
		return preg_split('~/+~', trim($url, '/'));
	}
	
	public static function getUrlFromComponents(
		array $components,
		bool $relative = false,
	): ?string
	{
		$url = $relative ? '' : ROUTE_PATH;
		
		if(count($components) === 0)
		{
			return $url;
		}
		
		foreach($components as &$component)
		{
			if(is_int($component) || is_float($component))
			{
				$component = (string)$component;
			}
			else if(is_bool($component))
			{
				$component = $component ? 'true' : 'false';
			}
		}
		
		return $url . implode('/', $components) . '/';
	}
	
	/**
	 * Returns request components
	 */
	public static function getRequestComponents(): array
	{
		static $components;
		
		if($components === null)
		{
			$components = [];
			
			if(app()->isInterfaceHttp())
			{
				$uri = (string)($_SERVER['REQUEST_URI'] ?? '');
				$source = parse_url($uri, PHP_URL_PATH);
				if($source === null // example: "//app.config.json"
					|| $source === false // malformed URL
				)
				{
					return $components;
				}
				
				$source = substr($source, strlen(ROUTE_PATH));
				if($source !== '') // empty or ROUTE_PATH longer than source
				{
					$components = self::getUrlComponents($source);
				}
			}
			else if(app()->isInterfaceCli())
			{
				// argv is absent when register_argc_argv is off — a CLI run
				// with no arguments is the right reading of that, not a warning
				$components = (array)($_SERVER['argv'] ?? []);
				array_shift($components); // remove filename
			}
		}
		
		return $components;
	}
	
	public function setComponents(
		array $components,
		bool $detectLocale = false,
	): static
	{
		// if the first component is a locale symbol, use it
		if($detectLocale
			&& count($components)
			&& Locales::exists($components[0]))
		{
			$localeUrlName = array_shift($components);
			$this->setLocale(Locales::get($localeUrlName));
		}
		
		$this->components = $components;
		
		return $this;
	}
	
	public function set(
		array $components,
		bool $detectLocale = false,
	): static
	{
		return $this->setComponents($components, $detectLocale);
	}
	
	/**
	 * Add *new* component
	 */
	public function addComponent(
		int|string $component,
	): static
	{
		$lastComponentKey = $this->getLastComponentKey();
		if($this->components[$lastComponentKey] !== $component)
		{
			$this->components[] = $component;
		}
		
		return $this;
	}
	
	/**
	 * @param string[] $components
	 */
	public function add(
		...$components,
	): static
	{
		foreach($components as $component)
		{
			$this->addComponent($component);
		}
		
		return $this;
	}
		
	/**
	 * @param string[] $components
	 */
	public function remove(
		...$components,
	): static
	{
		foreach($components as $component)
		{
			$this->removeComponent($component);
		}
	
		return $this;
	}
	
	/**
	 * Removes a component
	 */
	public function removeComponent(
		int|string $component,
	): static
	{
		if(($key = array_search($component, $this->components, true)) !== false)
		{
			unset($this->components[$key]);
		}
		
		return $this;
	}
	
	/**
	 * @param int|string|null $component (null to remove it)
	 *
	 * @return static
	 */
	public function setLastComponent(
		int|string|null $component,
	): static
	{
		if(count($this->components) === 0)
		{
			return $this;
		}
		
		$lastComponentKey = $this->getLastComponentKey();
		if($component === null)
		{
			unset($this->components[$lastComponentKey]);
		}
		else
		{
			$this->components[$lastComponentKey] = $component;
		}
		
		return $this;
	}
	
	/**
	 * @return null|int|string
	 */
	protected function getLastComponentKey(
	): null|int|string
	{
		end($this->components);
		$lastComponentKey = key($this->components);
		reset($this->components);
		
		return $lastComponentKey;
	}
	
	/**
	 * @see setLastComponent
	 */
	public function setLast(
		null|int|string $component, // null to remove it
	): static
	{
		return $this->setLastComponent($component);
	}
	
	public function getComponents(): array
	{
		return $this->components;
	}
	
	public function setLocale(
		null|Locale|string $locale,
	): static
	{
		if(is_string($locale))
		{
			$locale = Locales::get($locale);
		}
		
		$this->locale = $locale;
		
		return $this;
	}
	
	public function getLocale(): ?Locale
	{
		if($this->locale === null)
		{
			$this->locale = Locales::getDefault();
		}
		
		return $this->locale;
	}
	
	public function setRelative(bool $relative): static
	{
		$this->relative = $relative;
		
		return $this;
	}
	
	public function getRelative(): bool
	{
		return $this->relative;
	}
	
	public function getUrl(
		bool $relative = false,
	): string
	{
		$components = $this->getComponents();
		
		$locale = $this->locale;
		if($locale === null)
		{
			$locale = app()->getRequest()->getLocale();
		}
		
		if($locale->isDefault() === false)
		{
			array_unshift($components, $locale->getUrlName());
		}
		
		return self::getUrlFromComponents($components,
			$relative || $this->relative);
	}
	
	public function getWithHost(): string
	{
		return SYSTEM_HOST . $this->getUrl(false);
	}
	
	public function __toString(): string
	{
		return $this->getUrl();
	}
	
	public function getClone(): static
	{
		return clone $this;
	}
	
	/**
	 * The components as they are (keys included: remove() leaves gaps), the
	 * locale's URL name or null while none is set, and the relative flag; the
	 * locale is read as set, never resolved, so a Url that follows the
	 * request's locale keeps following it
	 */
	public function toSession(): array
	{
		return [
			'components' => $this->components,
			'locale' => $this->locale?->getUrlName(),
			'relative' => $this->relative,
		];
	}
	
	/**
	 * A Url from its session form. The form may come from anywhere: it holds
	 * exactly the three keys, components that are scalars, a flag that is a
	 * bool and a locale that is null, the default locale or a configured one.
	 * The components must keep the URL built from them on this site, as those
	 * of every Url a request's path makes do (see sessionComponent())
	 *
	 * @throws Exception for anything else
	 */
	public static function fromSession(
		array $data,
	): static
	{
		$keys = array_keys($data);
		sort($keys);
		if($keys !== self::SESSION_KEYS
			|| is_array($data['components']) === false
			|| is_bool($data['relative']) === false
			|| ($data['locale'] !== null && is_string($data['locale']) === false))
		{
			throw new Exception(
				'The session form of a Url holds its components, its locale and its relative flag.');
		}
		
		$first = true;
		foreach($data['components'] as $component)
		{
			if(is_scalar($component) === false)
			{
				throw new Exception(
					'A Url component is a string, a number or a bool.');
			}
			
			if(is_string($component) === true
				&& self::sessionComponent($component, $first, count($data['components']), $data['relative']) === false)
			{
				throw new Exception(
					'A Url component from the session would lead to another site.');
			}
			
			$first = false;
		}
		
		// one argument keeps the constructor away from the request's components
		$url = new static('');
		$url->setComponents($data['components']);
		$url->setRelative($data['relative']);
		$url->setLocale(self::sessionLocale($data['locale']));
		
		return $url;
	}
	
	/**
	 * Whether a string component from a session form keeps the URL built from
	 * it on this site, as every component a request's path gives does: no
	 * "/", "\" or control character, which a browser can read as the way to
	 * another host ("//host", "/\host", a tab it drops between two slashes);
	 * no empty component beside others, which makes "//"; and no ":" first
	 * in a relative Url, where it would start a scheme ("https:",
	 * "javascript:"). An empty component alone is the homepage, new Url('')
	 */
	protected static function sessionComponent(
		string $component,
		bool $first,
		int $count,
		bool $relative,
	): bool
	{
		if($component === '')
		{
			return $count === 1;
		}
		
		if(preg_match('~[/\\\\\x00-\x1f\x7f]~', $component) === 1)
		{
			return false;
		}
		
		return $first === false
			|| $relative === false
			|| str_contains($component, ':') === false;
	}
	
	/**
	 * The locale of a URL name from a session form: the default one is asked
	 * for first, so the name of a default that is not configured never
	 * creates a second, non-default locale of that name
	 *
	 * @throws Exception for a name that is neither the default's nor configured
	 */
	protected static function sessionLocale(
		?string $urlName,
	): ?Locale
	{
		if($urlName === null)
		{
			return null;
		}
		
		$default = Locales::getDefault();
		if($urlName === $default->getUrlName())
		{
			return $default;
		}
		
		if(Locales::exists($urlName) === false)
		{
			throw new Exception(
				'The locale of a Url from the session is not configured.');
		}
		
		return Locales::get($urlName);
	}
}
