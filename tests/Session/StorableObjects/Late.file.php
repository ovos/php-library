<?php
declare(strict_types=1);

namespace Tests\Session\StorableObjects;

use Ovos\Exception;
use Ovos\Session\Storable;

use function array_keys;
use function is_string;

/**
 * A Storable class that no file loads up front: only the autoloader of
 * Tests\Session\StorableObjects::aClassIsLoadedByItsNameOnlyWhenTheNameIsAClassName
 * defines it
 */
class Late implements Storable
{
	public function __construct(
		public string $name = '',
	)
	{
	}
	
	public function toSession(): array
	{
		return [
			'name' => $this->name,
		];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		if(array_keys($data) !== ['name']
			|| is_string($data['name']) === false)
		{
			throw new Exception('A late one holds its name.');
		}
		
		return new static($data['name']);
	}
}
