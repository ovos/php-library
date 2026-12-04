<?php
declare(strict_types=1);

namespace Tests;

use Ovos\Exception;
use Ovos\Locales;
use Ovos\Test;
use Ovos\Url as BaseUrl;

use function count;

/**
 * Url
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Url extends Test
{
	public function homepage()
	{
		$url = new BaseUrl('');
		return '/' === $url->getUrl(true);
	}
	
	public function fromArray()
	{
		$url = new BaseUrl('test', 'param');
		return 'test/param/' === $url->getUrl(true);
	}
	
	public function fromStringWithSlash()
	{
		$url = new BaseUrl('test/param/');
		return 'test/param/' === $url->getUrl(true);
	}
		
	public function fromString()
	{
		$url = new BaseUrl('test/param');
		return 'test/param/' === $url->getUrl(true);
	}
	
	public function add()
	{
		$url = new BaseUrl('test');
		$url->add('param' , 'two');
		
		return 'test/param/two/' === $url->getUrl(true);
	}
	
	public function setLast()
	{
		$url = new BaseUrl('test', 'param');
		$url->setLast('different');
		
		return 'test/different/' === $url->getUrl(true);
	}
	
	/**
	 * RULE: a Url built from its session form equals the one that gave it:
	 * components with a gap remove() left, the relative flag, no locale,
	 * and the default locale, also where no locale is configured.
	 * Falsify: take the locale's name only from the configured ones in
	 * sessionLocale().
	 */
	public function aUrlIsBuiltFromItsSessionForm(): bool
	{
		$url = new BaseUrl('account', 'orders', 'archive');
		$url->remove('orders');
		$url->setRelative(true);
		$copy = BaseUrl::fromSession($url->toSession());
		
		$localized = (new BaseUrl('account'))->setLocale(Locales::getDefault());
		$localizedCopy = BaseUrl::fromSession($localized->toSession());
		
		return $url->toSession() === [
				'components' => [0 => 'account', 2 => 'archive'],
				'locale' => null,
				'relative' => true,
			]
			&& $copy == $url
			&& $copy !== $url
			&& $copy->getUrl(true) === 'account/archive/'
			&& $localizedCopy->getLocale() === Locales::getDefault()
			&& $localizedCopy->toSession() === $localized->toSession();
	}
	
	/**
	 * RULE: fromSession() throws for a form it cannot build a Url from: a
	 * key too few or too many, components that are no list or hold a value
	 * that is no scalar, a locale that is no string or not configured, a
	 * flag that is no bool; it takes the keys in any order and components
	 * of every scalar type.
	 * Falsify: drop the check of the keys, or of the components, in
	 * Url::fromSession().
	 */
	public function fromSessionRefusesAFormItCannotBuildFrom(): bool
	{
		$forms = [
			[],
			['components' => [], 'locale' => null],
			['components' => [], 'locale' => null, 'relative' => false, 'x' => 1],
			['components' => 'a', 'locale' => null, 'relative' => false],
			['components' => [['a']], 'locale' => null, 'relative' => false],
			['components' => [null], 'locale' => null, 'relative' => false],
			['components' => [], 'locale' => 5, 'relative' => false],
			['components' => [], 'locale' => 'zz', 'relative' => false],
			['components' => [], 'locale' => null, 'relative' => 1],
		];
		
		$refused = 0;
		foreach($forms as $form)
		{
			try
			{
				BaseUrl::fromSession($form);
			}
			catch(Exception)
			{
				$refused++;
			}
		}
		
		$scalars = BaseUrl::fromSession([
			'relative' => false,
			'locale' => null,
			'components' => ['a', 1, 1.5, true],
		]);
		
		return $refused === count($forms)
			&& $scalars->getUrl(true) === 'a/1/1.5/true/';
	}
	
	/**
	 * RULE: fromSession() refuses components that would take the URL built
	 * from them to another site: an empty component beside others ("//host"),
	 * a "/", a "\" or a control character in a component ("/\host", a tab a
	 * browser drops), and a ":" in the first component of a relative Url
	 * (a scheme), whatever the other keys hold.
	 * Falsify: drop the check of the string components in Url::fromSession().
	 */
	public function fromSessionRefusesComponentsThatLeadToAnotherSite(): bool
	{
		$components = [
			['', 'evil.example'],
			['', '', 'evil.example'],
			['/evil.example'],
			['a', '/evil.example'],
			['\\evil.example'],
			['a\\b'],
			["\tevil.example"],
			["a\nb"],
			["a\x7fb"],
			['x', ''],
			['', 5],
		];
		$relativeOnly = [
			['https:', 'evil.example'],
			['https:', '', 'evil.example'],
			['javascript:alert(1)'],
		];
		
		$forms = [];
		foreach($components as $list)
		{
			foreach([false, true] as $relative)
			{
				$forms[] = ['components' => $list, 'locale' => null, 'relative' => $relative];
			}
		}
		foreach($relativeOnly as $list)
		{
			$forms[] = ['components' => $list, 'locale' => null, 'relative' => true];
		}
		
		$refused = 0;
		foreach($forms as $form)
		{
			try
			{
				BaseUrl::fromSession($form);
			}
			catch(Exception $exception)
			{
				if($exception->getMessage() === 'A Url component from the session would lead to another site.')
				{
					$refused++;
				}
			}
		}
		
		return $refused === count($forms);
	}
	
	/**
	 * RULE: every Url the constructor makes comes back from its session form
	 * equal to it: the homepage (""), no components, a ":" past the first
	 * component or in a Url that is not relative (what a request's path
	 * "/https://host/" gives), numbers and bools, a gap remove() left.
	 * Falsify: refuse every ":" in Url::sessionComponent(), or every empty
	 * component.
	 */
	public function everyUrlTheConstructorMakesComesBackFromItsSessionForm(): bool
	{
		$urls = [
			new BaseUrl(''),
			new BaseUrl('/'),
			new BaseUrl('https://example.com/path'),
			new BaseUrl('tag:php'),
			(new BaseUrl('search', 'tag:php'))->setRelative(true),
			(new BaseUrl('a', 'b:c', 'd'))->setRelative(true),
			new BaseUrl(5, true, 1.5, false),
			(new BaseUrl('account', 'orders', 'archive'))->remove('orders'),
		];
		
		foreach($urls as $url)
		{
			$copy = BaseUrl::fromSession($url->toSession());
			if($copy != $url
				|| $copy->toSession() !== $url->toSession())
			{
				return false;
			}
		}
		
		return $urls[0]->getComponents() === ['']
			&& $urls[1]->getComponents() === []
			&& $urls[2]->getComponents() === ['https:', 'example.com', 'path'];
	}
}
