<?php
declare(strict_types=1);

namespace Tests\Session\StorableObjects;

use Ovos\Session\Storable;

/**
 * A Storable whose parent no loader knows: including this file throws, so
 * the class is never declared (see
 * Tests\Session\StorableObjects::aClassWhoseLoadingThrowsBuildsNothing)
 */
class Orphan extends OrphanParent implements Storable
{
	public function toSession(): array
	{
		return [];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		return new static;
	}
}
