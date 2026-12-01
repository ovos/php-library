<?php
declare(strict_types=1);

namespace Ovos\Service\Security;

use Ovos\Application;
use Ovos\ArrayObject;
use Ovos\Service;
use Override;
use Throwable;

use function filter_var;
use function header;
use function header_register_callback;
use function headers_list;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function preg_match;
use function preg_split;
use function str_ends_with;
use function str_starts_with;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

use const FILTER_VALIDATE_IP;
use const PREG_SPLIT_NO_EMPTY;

/**
 * Headers
 *
 * The browser's security headers on every HTTP response: nosniff, the
 * Referrer-Policy, framing (CSP frame-ancestors with X-Frame-Options for
 * old browsers), HSTS over HTTPS and an optional Permissions-Policy.
 *
 * A service, not a controller plugin: it boots with the application and
 * adds its headers in a header_register_callback(), which PHP calls right
 * before the headers go out, whatever sends them - an action, the router's
 * redirect, a page cache hit, the error page, a download an action sends
 * itself. A header the response already set is never overwritten.
 *
 * Register it in system.services.http (Security\Headers) and configure:
 *
 *   security:
 *     headers:
 *       enabled: yes                  # no: nothing is sent
 *       frame_ancestors: [none]       # none/self are quoted; or origins
 *       referrer_policy: strict-origin-when-cross-origin
 *       permissions_policy: "camera=(), microphone=(), geolocation=()"
 *       hsts:
 *         enabled: yes                # development: no
 *         max_age: 86400
 *         include_subdomains: no
 *
 * Without a security.headers section the defaults apply: nosniff,
 * strict-origin-when-cross-origin, frame-ancestors 'self' (SAMEORIGIN) and
 * HSTS for one day. HSTS goes out only over HTTPS (Request::isSecure()) and
 * never for localhost or an IP address. The frame pair belongs to a response
 * that sets either of its headers itself: it gets neither from here.
 */
class Headers extends Service
{
	public const string SYMBOL = 'securityHeaders';
	
	public const string REFERRER_POLICY = 'strict-origin-when-cross-origin';
	public const array FRAME_ANCESTORS = ["'self'"];
	public const int HSTS_MAX_AGE = 86400;
	
	protected const string HEADER_NOSNIFF = 'X-Content-Type-Options';
	protected const string HEADER_REFERRER = 'Referrer-Policy';
	protected const string HEADER_CSP = 'Content-Security-Policy';
	protected const string HEADER_FRAME_OPTIONS = 'X-Frame-Options';
	protected const string HEADER_HSTS = 'Strict-Transport-Security';
	protected const string HEADER_PERMISSIONS = 'Permissions-Policy';
	
	/**
	 * The CSP keywords written bare in YAML (which eats the quotes)
	 */
	protected const array KEYWORDS = [
		'none',
		'self',
	];
	
	/**
	 * security.headers, as a plain array
	 */
	protected array $config = [];
	
	#[Override]
	public function boot(
		Application $app,
	): void
	{
		parent::boot($app);
		
		if($this->request->isCli() === true)
		{
			return;
		}
		
		$this->config = self::toArray($app->getConfig()
			->getPath(['security', 'headers']));
		if(($this->config['enabled'] ?? true) === false)
		{
			return;
		}
		
		header_register_callback(function(): void
		{
			$this->send();
		});
	}
	
	/**
	 * Adds the headers the response does not carry yet (the callback, right
	 * before the headers go out)
	 */
	public function send(): void
	{
		try
		{
			$headers = static::build(
				$this->config,
				$this->request->isSecure(),
				(string)$this->request->getServer('HTTP_HOST'),
				static::presentNames(headers_list()),
			);
			
			foreach($headers as $name => $value)
			{
				header($name . ': ' . $value);
			}
		}
		catch(Throwable)
		{
			// the response goes out all the same, without them
		}
	}
	
	/**
	 * The headers for a config, the transport, the host and the header names
	 * the response already set: name => value
	 *
	 * @param string[] $present header names, any case
	 * @return array<string, string>
	 */
	public static function build(
		array $config,
		bool $secure,
		string $host,
		array $present = [],
	): array
	{
		if(($config['enabled'] ?? true) === false)
		{
			return [];
		}
		
		$headers = [
			self::HEADER_NOSNIFF => 'nosniff',
		];
		
		$referrer = self::text($config['referrer_policy'] ?? self::REFERRER_POLICY);
		if($referrer !== null)
		{
			$headers[self::HEADER_REFERRER] = $referrer;
		}
		
		$ancestors = self::frameAncestors($config['frame_ancestors'] ?? self::FRAME_ANCESTORS);
		$taken = self::presentSet($present);
		if($ancestors !== []
			&& isset($taken[strtolower(self::HEADER_CSP)]) === false
			&& isset($taken[strtolower(self::HEADER_FRAME_OPTIONS)]) === false)
		{
			$headers[self::HEADER_CSP] = 'frame-ancestors ' . implode(' ', $ancestors);
			
			$frameOptions = match($ancestors)
			{
				["'none'"] => 'DENY',
				["'self'"] => 'SAMEORIGIN',
				default => null, // ALLOW-FROM is gone from every browser
			};
			if($frameOptions !== null)
			{
				$headers[self::HEADER_FRAME_OPTIONS] = $frameOptions;
			}
		}
		
		$hsts = self::hsts($config['hsts'] ?? [], $secure, $host);
		if($hsts !== null)
		{
			$headers[self::HEADER_HSTS] = $hsts;
		}
		
		$permissions = self::text($config['permissions_policy'] ?? null);
		if($permissions !== null)
		{
			$headers[self::HEADER_PERMISSIONS] = $permissions;
		}
		
		foreach($headers as $name => $value)
		{
			if(isset($taken[strtolower($name)]))
			{
				unset($headers[$name]);
			}
		}
		
		return $headers;
	}
	
	/**
	 * The header names in headers_list() lines ("Name: value"), lowercase
	 *
	 * @param string[] $headersList
	 * @return string[]
	 */
	public static function presentNames(
		array $headersList,
	): array
	{
		$names = [];
		foreach($headersList as $line)
		{
			$colon = strpos((string)$line, ':');
			if($colon === false)
			{
				continue;
			}
			
			$names[] = strtolower(trim(substr((string)$line, 0, $colon)));
		}
		
		return $names;
	}
	
	/**
	 * @param string[] $present
	 * @return array<string, true> lowercase names
	 */
	protected static function presentSet(
		array $present,
	): array
	{
		$set = [];
		foreach($present as $name)
		{
			$set[strtolower(trim((string)$name))] = true;
		}
		
		return $set;
	}
	
	/**
	 * The frame-ancestors sources: a list or a space-separated string; none
	 * and self get their quotes; an entry that would break the policy
	 * (whitespace, ";", ",", a control character) is dropped. No or [] is
	 * no framing header at all.
	 *
	 * @return string[]
	 */
	protected static function frameAncestors(
		mixed $value,
	): array
	{
		if($value === false)
		{
			return [];
		}
		
		$entries = is_string($value)
			? preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY)
			: (is_array($value) ? $value : []);
		
		$sources = [];
		foreach($entries as $entry)
		{
			if(is_string($entry) === false)
			{
				continue;
			}
			
			$entry = trim($entry);
			if($entry === ''
				|| preg_match('/[\s;,\x00-\x1f\x7f]/', $entry) === 1)
			{
				continue;
			}
			
			if(in_array(strtolower($entry), self::KEYWORDS, true) === true)
			{
				$entry = "'" . strtolower($entry) . "'";
			}
			
			$sources[] = $entry;
		}
		
		return $sources;
	}
	
	/**
	 * Strict-Transport-Security, or null: only over HTTPS, never for
	 * localhost or an IP address (RFC 6797 8.1 ignores it there, and a
	 * local HTTPS setup must not pin every project on localhost)
	 */
	protected static function hsts(
		mixed $config,
		bool $secure,
		string $host,
	): ?string
	{
		if($config === false
			|| $secure === false
			|| self::isLocalHost($host) === true)
		{
			return null;
		}
		
		$config = is_array($config) ? $config : [];
		if(($config['enabled'] ?? true) === false)
		{
			return null;
		}
		
		$maxAge = $config['max_age'] ?? self::HSTS_MAX_AGE;
		$maxAge = is_int($maxAge) || is_string($maxAge)
			? max(0, (int)$maxAge)
			: self::HSTS_MAX_AGE;
		
		return 'max-age=' . $maxAge
			. (($config['include_subdomains'] ?? false) === true ? '; includeSubDomains' : '');
	}
	
	/**
	 * localhost, *.localhost or an IP address (the Host header, with or
	 * without its port)
	 */
	protected static function isLocalHost(
		string $host,
	): bool
	{
		$host = strtolower(trim($host));
		if($host === '')
		{
			return false;
		}
		
		// [::1]:8080
		if(str_starts_with($host, '['))
		{
			return true;
		}
		
		$colon = strrpos($host, ':');
		if($colon !== false)
		{
			$host = substr($host, 0, $colon);
		}
		
		return $host === 'localhost'
			|| str_ends_with($host, '.localhost')
			|| filter_var($host, FILTER_VALIDATE_IP) !== false;
	}
	
	/**
	 * A header value from the config, or null: no, an empty string and a
	 * value with a control character (header() would refuse it) are none
	 */
	protected static function text(
		mixed $value,
	): ?string
	{
		if(is_string($value) === false)
		{
			return null;
		}
		
		$value = trim($value);
		if($value === ''
			|| preg_match('/[\x00-\x1f\x7f]/', $value) === 1)
		{
			return null;
		}
		
		return $value;
	}
	
	/**
	 * The config section as a plain array (nested ArrayObjects too)
	 */
	protected static function toArray(
		mixed $value,
	): array
	{
		if($value instanceof ArrayObject)
		{
			$value = $value->getArrayCopy();
		}
		
		if(is_array($value) === false)
		{
			return [];
		}
		
		foreach($value as $key => $item)
		{
			if($item instanceof ArrayObject || is_array($item))
			{
				$value[$key] = self::toArray($item);
			}
		}
		
		return $value;
	}
}
