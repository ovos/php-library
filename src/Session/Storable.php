<?php
declare(strict_types=1);

namespace Ovos\Session;

/**
 * Storable
 *
 * An object the json session handler stores as readable data and builds
 * again on read. The document holds the fields toSession() returns as a
 * JSON map, together with the class name under the key "__class"; the
 * fields stay readable and writable by path. A read hands the fields to
 * fromSession(), with the objects inside them already built.
 *
 * The fields come from storage: fromSession() checks them and throws for
 * anything the object cannot be built from. A read that meets such a throw
 * gives the stored map instead of the object.
 *
 * The php handler stores an object as PHP serializes it, so a Storable
 * class works under both handlers.
 */
interface Storable
{
	/**
	 * The object's state as data: scalars, lists and maps, which may hold
	 * further Storable objects, dates and enum cases. The key "__class" is
	 * the stored form's own and is refused here
	 */
	public function toSession(): array;
	
	/**
	 * The object built from the fields toSession() returned
	 *
	 * @throws \Throwable for fields the object cannot be built from
	 */
	public static function fromSession(
		array $data,
	): static;
}
