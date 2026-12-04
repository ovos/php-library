<?php
declare(strict_types=1);

namespace Tests\Session\StorableObjects;

use Ovos\Exception;

// a file an autoloader includes for a class it does not declare: it throws
// while it loads (see
// Tests\Session\StorableObjects::aClassWhoseLoadingThrowsBuildsNothing)
throw new Exception('This file declares no class.');
