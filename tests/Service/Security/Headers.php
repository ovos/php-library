<?php
declare(strict_types=1);

namespace Tests\Service\Security;

use Ovos\Service\Security\Headers as Subject;
use Ovos\Test;

/**
 * Headers - the pure header map (the callback that sends it is exercised by
 * live requests, not the unit runner)
 */
class Headers extends Test
{
	protected const string HOST = 'app.example.com';
	
	public function theDefaultsWithoutConfig(): bool
	{
		return Subject::build([], false, self::HOST) === [
			'X-Content-Type-Options' => 'nosniff',
			'Referrer-Policy' => 'strict-origin-when-cross-origin',
			'Content-Security-Policy' => "frame-ancestors 'self'",
			'X-Frame-Options' => 'SAMEORIGIN',
		];
	}
	
	public function hstsOnlyOverHttps(): bool
	{
		return isset(Subject::build([], false, self::HOST)['Strict-Transport-Security']) === false
			&& Subject::build([], true, self::HOST)['Strict-Transport-Security'] === 'max-age=86400';
	}
	
	/**
	 * RFC 6797 8.1: ignored for an IP address; and a local HTTPS setup must
	 * not pin every project on localhost
	 */
	public function noHstsForLocalhostOrAnIp(): bool
	{
		foreach(['localhost', 'localhost:8443', 'admin.localhost', '127.0.0.1', '127.0.0.1:8443', '[::1]:8443', '10.0.0.5'] as $host)
		{
			if(isset(Subject::build([], true, $host)['Strict-Transport-Security']))
			{
				return false;
			}
		}
		
		return isset(Subject::build([], true, 'localhost.example.com')['Strict-Transport-Security'])
			&& isset(Subject::build([], true, self::HOST . ':8443')['Strict-Transport-Security']);
	}
	
	public function hstsIsConfigurable(): bool
	{
		$long = Subject::build(['hsts' => ['max_age' => 31536000, 'include_subdomains' => true]], true, self::HOST);
		$off = Subject::build(['hsts' => ['enabled' => false]], true, self::HOST);
		$no = Subject::build(['hsts' => false], true, self::HOST);
		$clear = Subject::build(['hsts' => ['max_age' => 0]], true, self::HOST);
		$negative = Subject::build(['hsts' => ['max_age' => -5]], true, self::HOST);
		
		return $long['Strict-Transport-Security'] === 'max-age=31536000; includeSubDomains'
			&& isset($off['Strict-Transport-Security']) === false
			&& isset($no['Strict-Transport-Security']) === false
			&& $clear['Strict-Transport-Security'] === 'max-age=0'
			&& $negative['Strict-Transport-Security'] === 'max-age=0'
			// the rest stays
			&& $off['X-Content-Type-Options'] === 'nosniff';
	}
	
	/**
	 * YAML eats the quotes of - 'none', so the bare keywords are quoted here
	 */
	public function noneAndSelfAreQuoted(): bool
	{
		$none = Subject::build(['frame_ancestors' => ['none']], false, self::HOST);
		$quoted = Subject::build(['frame_ancestors' => ["'none'"]], false, self::HOST);
		$self = Subject::build(['frame_ancestors' => 'SELF'], false, self::HOST);
		
		return $none['Content-Security-Policy'] === "frame-ancestors 'none'"
			&& $none['X-Frame-Options'] === 'DENY'
			&& $quoted === $none
			&& $self['Content-Security-Policy'] === "frame-ancestors 'self'"
			&& $self['X-Frame-Options'] === 'SAMEORIGIN';
	}
	
	/**
	 * Origins go in the CSP only: ALLOW-FROM is gone, and SAMEORIGIN or DENY
	 * beside them would lock the partners out in old browsers
	 */
	public function originsGetNoFrameOptions(): bool
	{
		$list = Subject::build(['frame_ancestors' => ['self', 'https://partner.example.org']], false, self::HOST);
		$string = Subject::build(['frame_ancestors' => "self https://partner.example.org"], false, self::HOST);
		
		return $list['Content-Security-Policy'] === "frame-ancestors 'self' https://partner.example.org"
			&& isset($list['X-Frame-Options']) === false
			&& $string === $list;
	}
	
	public function noFramingHeadersWhenTurnedOff(): bool
	{
		foreach([false, [], ''] as $value)
		{
			$headers = Subject::build(['frame_ancestors' => $value], false, self::HOST);
			if(isset($headers['Content-Security-Policy'])
				|| isset($headers['X-Frame-Options']))
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * An entry that would break the policy is dropped, the rest stays
	 */
	public function brokenSourcesAreDropped(): bool
	{
		$headers = Subject::build([
			'frame_ancestors' => ['https://a.example.org; script-src *', "https://b.example.org\r\nX-Evil: 1", 'https://c.example.org', 'a, b', 42],
		], false, self::HOST);
		
		return $headers['Content-Security-Policy'] === 'frame-ancestors https://c.example.org';
	}
	
	public function referrerAndPermissionsPolicies(): bool
	{
		$headers = Subject::build([
			'referrer_policy' => 'no-referrer',
			'permissions_policy' => 'camera=(), microphone=(), geolocation=()',
		], false, self::HOST);
		$off = Subject::build(['referrer_policy' => false], false, self::HOST);
		$broken = Subject::build([
			'referrer_policy' => "no-referrer\r\nSet-Cookie: x=1",
			'permissions_policy' => '',
		], false, self::HOST);
		
		return $headers['Referrer-Policy'] === 'no-referrer'
			&& $headers['Permissions-Policy'] === 'camera=(), microphone=(), geolocation=()'
			&& isset($off['Referrer-Policy']) === false
			&& isset($broken['Referrer-Policy']) === false
			&& isset($broken['Permissions-Policy']) === false
			// none by default
			&& isset(Subject::build([], false, self::HOST)['Permissions-Policy']) === false;
	}
	
	/**
	 * A header the response set itself stays as it is, whatever its case
	 */
	public function headersAlreadySetAreLeftAlone(): bool
	{
		$headers = Subject::build([], true, self::HOST, ['x-content-type-options', 'REFERRER-POLICY', 'Strict-Transport-Security']);
		
		return $headers === [
			'Content-Security-Policy' => "frame-ancestors 'self'",
			'X-Frame-Options' => 'SAMEORIGIN',
		];
	}
	
	/**
	 * The frame pair belongs to a response that sets either: an embeddable
	 * page allowing its partners must not get a DENY beside its own policy
	 */
	public function theFramePairGoesTogether(): bool
	{
		$csp = Subject::build(['frame_ancestors' => ['none']], false, self::HOST, ['Content-Security-Policy']);
		$frameOptions = Subject::build(['frame_ancestors' => ['none']], false, self::HOST, ['x-frame-options']);
		
		return isset($csp['Content-Security-Policy']) === false
			&& isset($csp['X-Frame-Options']) === false
			&& isset($frameOptions['Content-Security-Policy']) === false
			&& isset($frameOptions['X-Frame-Options']) === false
			&& $csp['X-Content-Type-Options'] === 'nosniff';
	}
	
	public function disabledSendsNothing(): bool
	{
		return Subject::build(['enabled' => false, 'frame_ancestors' => ['none']], true, self::HOST) === [];
	}
	
	public function presentNamesFromTheHeadersList(): bool
	{
		return Subject::presentNames([
			'Content-Type: text/html; charset=UTF-8',
			'X-Frame-Options:DENY',
			'Set-Cookie: a=b: c',
			'broken line',
		]) === ['content-type', 'x-frame-options', 'set-cookie'];
	}
}
