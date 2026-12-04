<?php
declare(strict_types=1);

namespace Tests\Session;

use Ovos\ArrayObject;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Exception;
use Ovos\Locales;
use Ovos\Service\Session as SessionService;
use Ovos\Session\Handler\RedisJson as Handler;
use Ovos\Session\Node;
use Ovos\Session\Storable;
use Ovos\Session\Store\Json;
use Ovos\Test;
use Ovos\Test\Internal;
use Ovos\Url;
use Tests\Session\StorableObjects\Late;
use Tests\Session\StorableObjects\LateRecorder;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Override;
use RedisException;
use ReflectionProperty;

use function Ovos\app;
use function Ovos\container;

use function array_keys;
use function bin2hex;
use function class_exists;
use function count;
use function fclose;
use function fopen;
use function get_class;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function random_bytes;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_contains;

use const JSON_THROW_ON_ERROR;

/**
 * A Storable that holds a label and any other value, objects included
 */
class StorableObjectsBox implements Storable
{
	public function __construct(
		public string $label = '',
		public mixed $inner = null,
	)
	{
	}
	
	public function toSession(): array
	{
		return [
			'label' => $this->label,
			'inner' => $this->inner,
		];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		if(array_keys($data) !== ['label', 'inner']
			|| is_string($data['label']) === false)
		{
			throw new Exception('A box holds its label and its inner value.');
		}
		
		return new static($data['label'], $data['inner']);
	}
}

/**
 * A Storable built from a box: its fromSession() takes the box only as an
 * object, so the box is built before it
 */
class StorableObjectsPair implements Storable
{
	public function __construct(
		public StorableObjectsBox $first,
		public array $rest = [],
	)
	{
	}
	
	public function toSession(): array
	{
		return [
			'first' => $this->first,
			'rest' => $this->rest,
		];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		if(($data['first'] ?? null) instanceof StorableObjectsBox === false
			|| is_array($data['rest'] ?? null) === false)
		{
			throw new Exception('A pair holds a box and a list.');
		}
		
		return new static($data['first'], $data['rest']);
	}
}

/**
 * A Storable whose fromSession() throws an exception for a negative number
 * and a TypeError for a number that is no integer
 */
class StorableObjectsPicky implements Storable
{
	public function __construct(
		public int $number,
	)
	{
	}
	
	public function toSession(): array
	{
		return [
			'number' => $this->number,
		];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		if(($data['number'] ?? null) < 0)
		{
			throw new Exception('A picky one takes no negative number.');
		}
		
		return new static($data['number'] ?? null);
	}
}

/**
 * A Storable whose fields hold the class key
 */
class StorableObjectsClassy implements Storable
{
	public function toSession(): array
	{
		return [
			'__class' => 'Anything',
			'x' => 1,
		];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		return new static;
	}
}

/**
 * A Storable that cannot be built: PHP refuses an instance of it
 */
abstract class StorableObjectsAbstract implements Storable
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

/**
 * No Storable, though it has a method of the same name; it records that
 * the method ran
 */
class StorableObjectsImpostor
{
	public static bool $built = false;
	
	public static function fromSession(
		array $data,
	): static
	{
		static::$built = true;
		
		return new static;
	}
}

/**
 * A class that records what PHP does with it: building, restoring and
 * destroying an instance each leave an entry
 */
class StorableObjectsRecorder
{
	/**
	 * @var string[]
	 */
	public static array $events = [];
	
	public function __construct()
	{
		static::$events[] = 'construct';
	}
	
	public function __wakeup(): void
	{
		static::$events[] = 'wakeup';
	}
	
	public function __destruct()
	{
		static::$events[] = 'destruct';
	}
}

/**
 * An object of the application's own that is no Storable
 */
class StorableObjectsPlain
{
	public int $x = 1;
}

/**
 * Dates of the application's own
 */
class StorableObjectsDate extends DateTimeImmutable
{
}

class StorableObjectsMutableDate extends DateTime
{
}

enum StorableObjectsSuit: string
{
	case Hearts = 'H';
	case Spades = 'S';
}

enum StorableObjectsSwitch
{
	case On;
	case Off;
}

/**
 * StorableObjects
 *
 * The json handler stores an object as readable data in a map that names
 * its class under "__class": a Storable as the fields its toSession()
 * gives, a date as its instant and its time zone, an enum case as its name.
 * A read builds the object again, the innermost first, a Storable through
 * its fromSession(); a map whose class is no Storable, whose fields its
 * fromSession() refuses, or whose date or case does not hold, reads back as
 * the stored map and builds nothing. Any other object is refused on write,
 * before anything is sent.
 */
class StorableObjects extends Test
{
	public const string PREFIX = 'tests:sessions:storable';
	
	/**
	 * The key of a stored object's class name
	 */
	protected const string KEY_CLASS = '__class';
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	protected ?ArrayObject $connectionConfig = null;
	
	protected ?Connection $connection = null;
	
	/**
	 * Every session id a test touched, for the cleanup
	 *
	 * @var string[]
	 */
	protected array $ids = [];
	
	/**
	 * @var SessionService[]
	 */
	protected array $services = [];
	
	public function __construct()
	{
		$connectionConfig = $this->config
			->getPath(['connections', 'redis']);
		if($connectionConfig === null)
		{
			$this->setDisabled(true,
				'"connections.redis" config is missing.');
			
			return;
		}
		
		$connection = new Connection($connectionConfig);
		if($connection->connect() === false)
		{
			$this->setDisabled(true,
				'redis is not available.');
			
			return;
		}
		
		// the json handler requires the RedisJSON module
		try
		{
			$client = $connection->getClient();
			$probe = $client->rawCommand('JSON.SET',
				self::PREFIX . ':probe', '$', '{}');
			if($probe === false)
			{
				$this->setDisabled(true,
					'RedisJSON module is not available.');
				
				return;
			}
			$client->del(self::PREFIX . ':probe');
		}
		catch(RedisException)
		{
			$this->setDisabled(true,
				'RedisJSON module is not available.');
			
			return;
		}
		
		$this->connectionConfig = $connectionConfig;
		$this->connection = $connection;
	}
	
	/**
	 * Called by the runner before each test method
	 */
	#[Internal]
	#[Override]
	public function prepare(): void
	{
		StorableObjectsRecorder::$events = [];
		StorableObjectsImpostor::$built = false;
	}
	
	/**
	 * RULE: a Storable is stored as its fields beside its class name; the
	 * fields are read and written by their paths, a path write changes the
	 * object the next read builds, a peek at the object is a Node, and the
	 * class key read by its path answers null.
	 * Falsify: store the class name under another key in storable().
	 */
	public function aStorableIsStoredAsItsFieldsBesideItsClass(): bool
	{
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['box'], new StorableObjectsBox('outer', ['a' => 1]));
		
		$stored = $this->document($sessionId)['box'] ?? null;
		$label = $session->get(['box', 'label']);
		$inner = $session->get(['box', 'inner', 'a']);
		$classByPath = $session->get(['box', self::KEY_CLASS]);
		$peeked = $session->peek(['box']);
		$peekedLabel = $session->peek(['box', 'label']);
		
		$session->set(['box', 'label'], 'changed');
		$read = $session->get(['box']);
		
		return $stored === [
				self::KEY_CLASS => StorableObjectsBox::class,
				'label' => 'outer',
				'inner' => ['a' => 1],
			]
			&& $label === 'outer'
			&& $inner === 1
			&& $classByPath === null
			&& $peeked instanceof Node
			&& $peekedLabel === 'outer'
			&& $read instanceof StorableObjectsBox
			&& $read->label === 'changed'
			&& $read->inner === ['a' => 1];
	}
	
	/**
	 * RULE: every read builds a stored Storable again as a new, equal
	 * object: the handler's get(), getMany(), all(), getLocked(), the value
	 * update() hands its updater, a Node's get(), the journey's data from
	 * addAction(), addRequest() and appendJourney(), a list from append(),
	 * and the service's get(), getMany(), getLocked(), magic read and
	 * getJourney().
	 * Falsify: let denormalize() give back the entries of a map with the
	 * class key.
	 */
	public function aStorableIsBuiltOnEveryReadRoute(): bool
	{
		$box = new StorableObjectsBox('route', ['n' => 1]);
		
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['box'], $box);
		$session->set(['map'], ['box' => $box]);
		$session->append(['list'], $box);
		$session->addAction('bought', ['box' => $box]);
		$session->addRequest('POST', '/form', ['box' => $box]);
		$session->appendJourney([
			'type' => 'custom',
			'data' => $box,
		]);
		
		$updated = null;
		$session->update(['box'], static function(mixed $value) use (&$updated): mixed
		{
			$updated = $value;
			
			return $value;
		});
		
		$locked = $session->getLocked(['box']);
		$session->releaseLock(['box']);
		
		$journey = $session->getJourney();
		
		$service = $this->service();
		$service->bindJson($sessionId);
		$serviceLocked = $service->getLocked('box');
		$service->releaseLock('box');
		
		$reads = [
			$session->get(['box']),
			$session->getMany([['box'], ['missing']])['box'] ?? null,
			$session->all()['box'] ?? null,
			$locked,
			$updated,
			$session->get(['map'])['box'] ?? null,
			$session->get(['list'])[0] ?? null,
			$session->node(['box'])->get(),
			$journey[0]['data']['box'] ?? null,
			$journey[1]['data']['box'] ?? null,
			$journey[2]['data'] ?? null,
			$service->get('box'),
			$service->getMany(['box', 'map'])['box'] ?? null,
			$serviceLocked,
			$service->box->get(),
			$service->getJourney()[0]['data']['box'] ?? null,
		];
		
		foreach($reads as $read)
		{
			if($read instanceof StorableObjectsBox === false
				|| $read != $box
				|| $read === $box)
			{
				return false;
			}
		}
		
		return count($reads) === 16;
	}
	
	/**
	 * RULE: a Storable inside a Storable inside a list round-trips, with a
	 * date, an enum case and an array of the application's own that holds
	 * the class key among them; the inner objects are built first, so the
	 * outer fromSession() gets them as objects.
	 * Falsify: hand build() the stored fields instead of the entries read
	 * back in denormalize().
	 */
	public function aStorableInsideAStorableInsideAListRoundTrips(): bool
	{
		$own = [
			self::KEY_CLASS => Url::class,
			'components' => ['data'],
			'locale' => null,
			'relative' => false,
		];
		$value = [
			new StorableObjectsPair(
				new StorableObjectsBox('first', new StorableObjectsBox('inner')),
				[
					new StorableObjectsBox('listed', [StorableObjectsSuit::Hearts]),
					new DateTimeImmutable('2026-07-06 12:00:00.5', new DateTimeZone('Europe/Vienna')),
					$own,
				],
			),
		];
		
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['list'], $value);
		
		$stored = $this->document($sessionId)['list'][0] ?? null;
		$read = $session->get(['list']);
		
		return $read == $value
			&& $read[0] instanceof StorableObjectsPair
			&& $read[0]->first->inner instanceof StorableObjectsBox
			&& $read[0]->rest[0]->inner === [StorableObjectsSuit::Hearts]
			&& $read[0]->rest[1] instanceof DateTimeImmutable
			&& $read[0]->rest[2] === $own
			&& ($stored[self::KEY_CLASS] ?? null) === StorableObjectsPair::class
			&& ($stored['first'][self::KEY_CLASS] ?? null) === StorableObjectsBox::class
			&& ($stored['rest'][2]['~' . self::KEY_CLASS] ?? null) === Url::class;
	}
	
	/**
	 * RULE: a Storable whose toSession() gives the class key is refused with
	 * a message that names its class, the path and the key, written alone or
	 * inside a list; the document is left as it was.
	 * Falsify: drop the class key test in storable().
	 */
	public function aStorableWhoseFieldsHoldTheClassKeyIsRefused(): bool
	{
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['keep'], 1);
		$before = $this->document($sessionId);
		
		$messages = [];
		foreach([
			'"x.y"' => static fn() => $session->set(['x', 'y'], new StorableObjectsClassy),
			'"list.a"' => static fn() => $session->append(['list'], ['a' => new StorableObjectsClassy]),
		] as $at => $write)
		{
			try
			{
				$write();
			}
			catch(Exception $exception)
			{
				$message = $exception->getMessage();
				$messages[] = str_contains($message, StorableObjectsClassy::class)
					&& str_contains($message, $at)
					&& str_contains($message, '"' . self::KEY_CLASS . '"');
			}
		}
		
		return $messages === [true, true]
			&& $this->document($sessionId) === $before;
	}
	
	/**
	 * RULE: a write by path that names a reserved key ("__class" or
	 * "__php_serialized__") inside a stored object is refused with a message
	 * that names the path, the key and the object, and changes nothing:
	 * set(), also of a path below the key, increment(), append(), update(),
	 * which releases its lock, a Node's set, magic and array writes, and the
	 * service's set and magic write; for an object at the top, one among
	 * another object's fields and one in a list. The object's class key read
	 * by its path stays null. The same keys inside a plain map, one among an
	 * object's fields included, and the object's other fields are written.
	 * Falsify: drop the reserved test in session_plan() of Session.lua.
	 */
	public function aPathWriteOfAReservedKeyIntoAStoredObjectIsRefused(): bool
	{
		$classKey = self::KEY_CLASS;
		$leafKey = Handler::KEY_SERIALIZED;
		
		$sessionId = $this->sessionId();
		$session = $this->handler($sessionId);
		$session->set(['box'], new StorableObjectsBox('outer', new StorableObjectsBox('inner')));
		$session->set(['list'], [new StorableObjectsBox('listed')]);
		$session->set(['plain'], new StorableObjectsBox('plain', ['form' => []]));
		$before = $this->document($sessionId);
		
		$handler = fn(): Handler => $this->handler($sessionId);
		$service = function() use ($sessionId): SessionService
		{
			$service = $this->service();
			$service->bindJson($sessionId);
			
			return $service;
		};
		
		// each write: its call, its path, the key and the object's path
		$box = ['box.' . $classKey, $classKey, 'box'];
		$writes = [
			'set' => [static fn() => $handler()->set(['box', $classKey], 'Other'), ...$box],
			'leafKey' => [static fn() => $handler()->set(['box', $leafKey], 'x'), 'box.' . $leafKey, $leafKey, 'box'],
			'below' => [static fn() => $handler()->set(['box', $classKey, 'x'], 1), 'box.' . $classKey . '.x', $classKey, 'box'],
			'inner' => [static fn() => $handler()->set(['box', 'inner', $classKey], 'Other'), 'box.inner.' . $classKey, $classKey, 'box.inner'],
			'listed' => [static fn() => $handler()->set(['list', 0, $classKey], 'Other'), 'list.0.' . $classKey, $classKey, 'list.0'],
			'increment' => [static fn() => $handler()->increment(['box', $classKey]), ...$box],
			'append' => [static fn() => $handler()->append(['box', $leafKey], 1), 'box.' . $leafKey, $leafKey, 'box'],
			'update' => [static fn() => $handler()->update(['box', $classKey], static fn(): string => 'Other'), ...$box],
			'nodeSet' => [static fn() => $handler()->node(['box', $classKey])->set('Other'), ...$box],
			'nodeMagic' => [static function() use ($handler, $classKey): void
			{
				$handler()->node(['box'])->{$classKey} = 'Other';
			}, ...$box],
			'nodeOffset' => [static function() use ($handler, $leafKey): void
			{
				$node = $handler()->node(['box', 'inner']);
				$node[$leafKey] = 'x';
			}, 'box.inner.' . $leafKey, $leafKey, 'box.inner'],
			'serviceSet' => [static fn() => $service()->set('box.' . $classKey, 'Other'), ...$box],
			'serviceMagic' => [static function() use ($service, $classKey): void
			{
				$service()->box->{$classKey} = 'Other';
			}, ...$box],
		];
		
		$failed = [];
		foreach($writes as $name => [$write, $at, $key, $object])
		{
			try
			{
				$write();
				$failed[] = $name;
			}
			catch(Exception $exception)
			{
				$message = $exception->getMessage();
				if(str_contains($message, 'path "' . $at . '"') === false
					|| str_contains($message, 'key "' . $key . '"') === false
					|| str_contains($message, 'object at "' . $object . '"') === false)
				{
					$failed[] = $name;
				}
			}
		}
		
		$client = $this->connection->getClient();
		$unchanged = $this->document($sessionId) === $before
			&& $client->keys(self::PREFIX . ':' . $sessionId . ':*:lock') === [];
		
		$session->set(['box', 'label'], 'changed');
		$session->set(['plain', 'inner', 'form', $classKey], 'own');
		$session->set(['plain', 'inner', 'form', $leafKey], 'leaf');
		$read = $session->get(['box']);
		$plain = $session->get(['plain']);
		
		return $failed === []
			&& $unchanged === true
			&& $session->get(['box', $classKey]) === null
			&& $session->get(['box', 'inner', $classKey]) === null
			&& $read instanceof StorableObjectsBox
			&& $read->label === 'changed'
			&& $read->inner instanceof StorableObjectsBox
			&& $plain instanceof StorableObjectsBox
			&& $plain->inner === ['form' => [$classKey => 'own', $leafKey => 'leaf']];
	}
	
	/**
	 * RULE: a planted map whose class key names no Storable - a class that
	 * records its building, restoring and destroying, a class with a static
	 * fromSession() of its own, a value that is no string, a class that does
	 * not exist, the interface itself, a name with a leading backslash, a
	 * plain class - reads back as the stored map through the handler and the
	 * service, and nothing is built.
	 * Falsify: build every class with a static fromSession() in build(), or
	 * drop the class name test there (the leading backslash).
	 */
	public function aPlantedMapThatNamesNoStorableBuildsNothing(): bool
	{
		$fields = [
			'components' => ['planted'],
			'locale' => null,
			'relative' => false,
		];
		$planted = [
			'recorder' => [self::KEY_CLASS => StorableObjectsRecorder::class, 'x' => 1],
			'impostor' => [self::KEY_CLASS => StorableObjectsImpostor::class],
			'number' => [self::KEY_CLASS => 5] + $fields,
			'null' => [self::KEY_CLASS => null] + $fields,
			'list' => [self::KEY_CLASS => [Url::class]] + $fields,
			'unknown' => [self::KEY_CLASS => 'Tests\Session\StorableObjectsMissing'] + $fields,
			'interface' => [self::KEY_CLASS => Storable::class] + $fields,
			'backslash' => [self::KEY_CLASS => '\\' . Url::class] + $fields,
			'plain' => [self::KEY_CLASS => StorableObjectsPlain::class, 'x' => 1],
			'stdClass' => [self::KEY_CLASS => 'stdClass'],
		];
		
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $planted);
		
		$session = $this->handler($sessionId);
		$service = $this->service();
		$service->bindJson($sessionId);
		
		foreach($planted as $name => $stored)
		{
			if($session->get([$name]) !== $stored
				|| $service->get($name) !== $stored)
			{
				return false;
			}
		}
		
		return $session->all() === $planted
			&& $session->getMany([['recorder'], ['impostor']])
				=== ['recorder' => $planted['recorder'], 'impostor' => $planted['impostor']]
			&& StorableObjectsRecorder::$events === []
			&& StorableObjectsImpostor::$built === false;
	}
	
	/**
	 * RULE: a map whose Storable cannot be built from its fields - its
	 * fromSession() throws an exception or a TypeError, the class is
	 * abstract, a Url's form misses a key, holds a component that is no
	 * scalar or one that would lead to another site ("//host", "/\host", a
	 * scheme first in a relative Url), a locale that is not configured or a
	 * flag that is no bool - reads back as the stored map; beside it in a
	 * list, a map that builds is built.
	 * Falsify: let the throw of fromSession() through in build().
	 */
	public function aStorableWhoseFromSessionThrowsIsTheStoredMap(): bool
	{
		$planted = [
			'negative' => [self::KEY_CLASS => StorableObjectsPicky::class, 'number' => -1],
			'type' => [self::KEY_CLASS => StorableObjectsPicky::class, 'number' => 'x'],
			'abstract' => [self::KEY_CLASS => StorableObjectsAbstract::class],
			'urlKeys' => [self::KEY_CLASS => Url::class, 'components' => []],
			'urlComponents' => [
				self::KEY_CLASS => Url::class,
				'components' => [['x']],
				'locale' => null,
				'relative' => false,
			],
			'urlLocale' => [
				self::KEY_CLASS => Url::class,
				'components' => [],
				'locale' => 'zz',
				'relative' => false,
			],
			'urlFlag' => [
				self::KEY_CLASS => Url::class,
				'components' => [],
				'locale' => null,
				'relative' => 'yes',
			],
			'urlHost' => [
				self::KEY_CLASS => Url::class,
				'components' => ['', 'evil.example'],
				'locale' => null,
				'relative' => false,
			],
			'urlBackslash' => [
				self::KEY_CLASS => Url::class,
				'components' => ['\\evil.example'],
				'locale' => null,
				'relative' => false,
			],
			'urlScheme' => [
				self::KEY_CLASS => Url::class,
				'components' => ['javascript:alert(1)'],
				'locale' => null,
				'relative' => true,
			],
		];
		$mixed = [
			[self::KEY_CLASS => StorableObjectsPicky::class, 'number' => -1],
			[self::KEY_CLASS => StorableObjectsPicky::class, 'number' => 2],
		];
		
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $planted + ['mixed' => $mixed]);
		
		$session = $this->handler($sessionId);
		$service = $this->service();
		$service->bindJson($sessionId);
		
		foreach($planted as $name => $stored)
		{
			if($session->get([$name]) !== $stored
				|| $service->get($name) !== $stored)
			{
				return false;
			}
		}
		
		$read = $session->get(['mixed']);
		
		return ($read[0] ?? null) === $mixed[0]
			&& ($read[1] ?? null) instanceof StorableObjectsPicky
			&& $read[1]->number === 2;
	}
	
	/**
	 * RULE: a Storable no file has loaded yet is built: its name is handed
	 * to the autoloader. A class that is no Storable is loaded by its name
	 * but never built. A name that is no class name - one that starts with a
	 * digit, one that ends in a backslash, both of which PHP would hand to
	 * an autoloader - never reaches the autoloader.
	 * Falsify: build only classes already loaded in build(), or drop the
	 * class name test there.
	 */
	public function aClassIsLoadedByItsNameOnlyWhenTheNameIsAClassName(): bool
	{
		$late = Late::class;
		$lateRecorder = LateRecorder::class;
		$loadedBefore = class_exists($late, false)
			|| class_exists($lateRecorder, false);
		
		$planted = [
			'late' => [self::KEY_CLASS => $late, 'name' => 'loaded'],
			'recorder' => [self::KEY_CLASS => $lateRecorder, 'x' => 1],
			'digit' => [self::KEY_CLASS => '1Abc', 'x' => 1],
			'trailing' => [self::KEY_CLASS => 'Foo\\', 'x' => 1],
		];
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $planted);
		
		// the fixtures live in files the runner skips; this loads them by name
		$asked = [];
		$autoloader = static function(string $class) use (&$asked, $late, $lateRecorder): void
		{
			$asked[] = $class;
			$file = match($class)
			{
				$late => __DIR__ . '/StorableObjects/Late.file.php',
				$lateRecorder => __DIR__ . '/StorableObjects/LateRecorder.file.php',
				default => null,
			};
			if($file !== null)
			{
				require_once $file;
			}
		};
		spl_autoload_register($autoloader, prepend: true);
		
		try
		{
			$session = $this->handler($sessionId);
			$read = [];
			foreach($planted as $name => $stored)
			{
				$read[$name] = $session->get([$name]);
			}
		}
		finally
		{
			spl_autoload_unregister($autoloader);
		}
		
		$recorderLoaded = class_exists($lateRecorder, false);
		
		return $loadedBefore === false
			&& $read['late'] instanceof Late
			&& $read['late']->name === 'loaded'
			&& $read['recorder'] === $planted['recorder']
			&& $recorderLoaded === true
			&& LateRecorder::$events === []
			&& $read['digit'] === $planted['digit']
			&& $read['trailing'] === $planted['trailing']
			&& in_array('1Abc', $asked, true) === false
			&& in_array('Foo\\', $asked, true) === false;
	}
	
	/**
	 * RULE: a class whose loading throws builds nothing: an autoloader that
	 * throws, a file it includes that throws while it loads, and a class
	 * file whose parent no loader knows each leave the stored map, read
	 * again and again through the handler's get(), getMany() and all() and
	 * the service's get(); a Storable beside them is built, and nothing is
	 * declared.
	 * Falsify: look the class up outside the try in build().
	 */
	public function aClassWhoseLoadingThrowsBuildsNothing(): bool
	{
		$refused = 'Tests\Session\StorableObjects\Refused';
		$throwing = 'Tests\Session\StorableObjects\Throwing';
		$orphan = 'Tests\Session\StorableObjects\Orphan';
		$planted = [
			'refused' => [self::KEY_CLASS => $refused, 'x' => 1],
			'throwing' => [self::KEY_CLASS => $throwing, 'x' => 1],
			'orphan' => [self::KEY_CLASS => $orphan, 'x' => 1],
		];
		$box = [self::KEY_CLASS => StorableObjectsBox::class, 'label' => 'beside', 'inner' => null];
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $planted + ['box' => $box]);
		
		// the fixtures live in files the runner skips; this loads them by name,
		// and each include runs the file again
		$asked = [];
		$autoloader = static function(string $class) use (&$asked, $refused, $throwing, $orphan): void
		{
			$asked[] = $class;
			if($class === $refused)
			{
				throw new LogicException('This loader refuses the class.');
			}
			
			$file = match($class)
			{
				$throwing => __DIR__ . '/StorableObjects/Throwing.file.php',
				$orphan => __DIR__ . '/StorableObjects/Orphan.file.php',
				default => null,
			};
			if($file !== null)
			{
				require $file;
			}
		};
		spl_autoload_register($autoloader, prepend: true);
		
		try
		{
			$session = $this->handler($sessionId);
			$service = $this->service();
			$service->bindJson($sessionId);
			
			$reads = [];
			foreach($planted as $name => $stored)
			{
				$reads[$name] = [
					$session->get([$name]),
					$service->get($name),
				];
			}
			$many = $session->getMany([['refused'], ['throwing'], ['orphan']]);
			$all = $session->all();
		}
		finally
		{
			spl_autoload_unregister($autoloader);
		}
		
		foreach($planted as $name => $stored)
		{
			if($reads[$name] !== [$stored, $stored])
			{
				return false;
			}
		}
		
		$built = $all['box'] ?? null;
		unset($all['box']);
		
		return $many === $planted
			&& $all === $planted
			&& $built instanceof StorableObjectsBox
			&& $built->label === 'beside'
			&& in_array($refused, $asked, true) === true
			&& in_array($throwing, $asked, true) === true
			&& in_array('Tests\Session\StorableObjects\OrphanParent', $asked, true) === true
			&& class_exists($throwing, false) === false
			&& class_exists($orphan, false) === false;
	}
	
	/**
	 * RULE: a date is stored as its class, its instant in ISO 8601 with
	 * microseconds and its time zone, and is built again as exactly
	 * DateTimeImmutable or DateTime with the same instant, microseconds and
	 * zone: a named zone, an offset, an abbreviation, "Z", a year past 9999
	 * and one before 1; a subclass is stored and built as the one of the two
	 * it extends.
	 * Falsify: store the instant without its microseconds, or build every
	 * date as DateTimeImmutable.
	 */
	public function aDateKeepsItsInstantAndItsZone(): bool
	{
		$utc = new DateTimeZone('UTC');
		$dates = [
			'named' => new DateTimeImmutable('2026-07-06 12:34:56.123456', new DateTimeZone('Europe/Vienna')),
			'offset' => new DateTime('2026-01-02 03:04:05.000001', new DateTimeZone('+05:30')),
			'abbreviation' => new DateTimeImmutable('2026-07-06 12:00:00.500000', new DateTimeZone('CEST')),
			'zulu' => new DateTimeImmutable('2026-07-06T12:00:00.000000Z'),
			'far' => (new DateTimeImmutable('2026-01-01 00:00:00.000001', $utc))->setDate(10000, 1, 1),
			'early' => (new DateTimeImmutable('2026-06-01 00:00:00', $utc))->setDate(-1, 6, 1),
			'sub' => new StorableObjectsDate('2026-07-06 12:00:00', new DateTimeZone('Europe/Vienna')),
			'subMutable' => new StorableObjectsMutableDate('2026-07-06 12:00:00', new DateTimeZone('+01:00')),
		];
		$classes = [
			'named' => DateTimeImmutable::class,
			'offset' => DateTime::class,
			'abbreviation' => DateTimeImmutable::class,
			'zulu' => DateTimeImmutable::class,
			'far' => DateTimeImmutable::class,
			'early' => DateTimeImmutable::class,
			'sub' => DateTimeImmutable::class,
			'subMutable' => DateTime::class,
		];
		
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['dates'], $dates);
		
		$stored = $this->document($sessionId)['dates'] ?? [];
		$read = $session->get(['dates']);
		
		foreach($dates as $name => $date)
		{
			$copy = $read[$name] ?? null;
			if($copy === null
				|| get_class($copy) !== $classes[$name]
				|| $copy->format('Y-m-d\TH:i:s.uP e U.u') !== $date->format('Y-m-d\TH:i:s.uP e U.u')
				|| $copy->getTimezone()->getName() !== $date->getTimezone()->getName())
			{
				return false;
			}
		}
		
		return ($stored['named'] ?? null) === [
				self::KEY_CLASS => DateTimeImmutable::class,
				'time' => '2026-07-06T12:34:56.123456+02:00',
				'timezone' => 'Europe/Vienna',
			]
			&& ($stored['offset'] ?? null) === [
				self::KEY_CLASS => DateTime::class,
				'time' => '2026-01-02T03:04:05.000001+05:30',
				'timezone' => '+05:30',
			]
			&& ($stored['far'] ?? null) === [
				self::KEY_CLASS => DateTimeImmutable::class,
				'time' => '+10000-01-01T00:00:00.000001+00:00',
				'timezone' => 'UTC',
			]
			&& ($stored['sub'][self::KEY_CLASS] ?? null) === DateTimeImmutable::class
			&& ($stored['subMutable'][self::KEY_CLASS] ?? null) === DateTime::class;
	}
	
	/**
	 * RULE: a stored date that does not hold - an instant in another form, a
	 * day past its month's end, data after the offset, no microseconds, a
	 * zone PHP does not know, a key too many or too few, an instant that is
	 * no string, a class name in other letters, the interface, a subclass -
	 * reads back as the stored map; the one that holds is built.
	 * Falsify: drop the comparison with the written form in buildDate(), its
	 * count of the fields, or its catch of the zone's throw.
	 */
	public function aDateThatDoesNotHoldIsTheStoredMap(): bool
	{
		$time = '2026-07-06T12:00:00.000000+00:00';
		$date = static fn(string $class, mixed $time, mixed $timezone = 'UTC', array $more = []): array => [
			self::KEY_CLASS => $class,
			'time' => $time,
			'timezone' => $timezone,
		] + $more;
		$planted = [
			'now' => $date(DateTimeImmutable::class, 'now'),
			'overflow' => $date(DateTimeImmutable::class, '2026-02-30T00:00:00.000000+00:00'),
			'trailing' => $date(DateTimeImmutable::class, $time . 'x'),
			'noMicroseconds' => $date(DateTimeImmutable::class, '2026-07-06T12:00:00+00:00'),
			'zone' => $date(DateTime::class, $time, 'Mars/Olympus'),
			'extra' => $date(DateTime::class, $time, 'UTC', ['x' => 1]),
			'missing' => [self::KEY_CLASS => DateTime::class, 'time' => $time],
			'number' => $date(DateTime::class, 5),
			'lower' => $date('datetime', $time),
			'interface' => $date('DateTimeInterface', $time),
			'sub' => $date(StorableObjectsDate::class, $time),
		];
		
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $planted + [
			'valid' => $date(DateTimeImmutable::class, $time),
		]);
		$session = $this->handler($sessionId);
		
		foreach($planted as $name => $stored)
		{
			if($session->get([$name]) !== $stored)
			{
				return false;
			}
		}
		
		$valid = $session->get(['valid']);
		
		return $valid instanceof DateTimeImmutable
			&& $valid->format('Y-m-d\TH:i:s.uP') === $time;
	}
	
	/**
	 * RULE: an enum case is stored as its enum and its name, a backed one by
	 * its name too, and reads back as the same case, pure or backed, alone
	 * or in a list; a stored case that does not hold - a name the enum does
	 * not have, a backed value, no name, a key too many, a name that is no
	 * string, a class that is no enum, an enum that does not exist - reads
	 * back as the stored map.
	 * Falsify: take the case by its value in buildCase(), or drop its count
	 * of the fields.
	 */
	public function anEnumCaseRoundTripsByItsName(): bool
	{
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['suit'], StorableObjectsSuit::Hearts);
		$session->set(['switch'], StorableObjectsSwitch::Off);
		$session->set(['list'], [StorableObjectsSuit::Spades, StorableObjectsSwitch::On]);
		
		$stored = $this->document($sessionId);
		
		$case = static fn(string $class, mixed $name, array $more = []): array => [
			self::KEY_CLASS => $class,
			'case' => $name,
		] + $more;
		$planted = [
			'unknownCase' => $case(StorableObjectsSuit::class, 'Clubs'),
			'value' => $case(StorableObjectsSuit::class, 'H'),
			'noCase' => [self::KEY_CLASS => StorableObjectsSuit::class],
			'extra' => $case(StorableObjectsSuit::class, 'Hearts', ['x' => 1]),
			'number' => $case(StorableObjectsSuit::class, 1),
			'notEnum' => $case(StorableObjectsPlain::class, 'Hearts'),
			'missingEnum' => $case('Tests\Session\StorableObjectsMissingEnum', 'One'),
		];
		$plantedId = $this->sessionId();
		$this->plant($plantedId, $planted);
		$reader = $this->handler($plantedId);
		
		foreach($planted as $name => $value)
		{
			if($reader->get([$name]) !== $value)
			{
				return false;
			}
		}
		
		return ($stored['suit'] ?? null) === $case(StorableObjectsSuit::class, 'Hearts')
			&& ($stored['switch'] ?? null) === $case(StorableObjectsSwitch::class, 'Off')
			&& $session->get(['suit']) === StorableObjectsSuit::Hearts
			&& $session->get(['switch']) === StorableObjectsSwitch::Off
			&& $session->get(['list']) === [StorableObjectsSuit::Spades, StorableObjectsSwitch::On];
	}
	
	/**
	 * RULE: every write path refuses an object that is no Storable, date,
	 * enum case or data - set() at a path, nested in an array and at the
	 * root, append(), the journey's data (addAction(), addRequest(),
	 * appendJourney()), a Node's set, magic and array writes and append, a
	 * value inside an ArrayObject, an stdClass and a Storable's fields, a
	 * closure, a resource, an anonymous Storable, the service's set, magic
	 * write, append, addAction and addRequest - with a message that names
	 * the class and the path, before anything is sent: the document, its
	 * expiry and the activity set are left as they were. update(), through
	 * the handler, a Node and the service, refuses its result the same way
	 * and releases its lock.
	 * Falsify: touch the session before the value is encoded in the
	 * handler's set() or in the store's set() and append(), or write
	 * update()'s result outside its try.
	 */
	public function everyWritePathRefusesAnObjectItCannotStore(): bool
	{
		$sessionId = $this->sessionId();
		$key = self::PREFIX . ':' . $sessionId;
		$this->plant($sessionId, ['keep' => 1, 'list' => [1], 'm' => []]);
		$client = $this->connection->getClient();
		$client->expire($key, 30);
		$before = $this->document($sessionId);
		
		$plain = new StorableObjectsPlain;
		$class = StorableObjectsPlain::class;
		$resource = fopen('php://memory', 'r');
		$anonymous = new class implements Storable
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
		};
		
		$handler = fn(): Handler => $this->handler($sessionId);
		$service = function() use ($sessionId): SessionService
		{
			$service = $this->service();
			$service->bindJson($sessionId);
			
			return $service;
		};
		
		$writes = [
			'set' => [static fn() => $handler()->set(['x'], $plain), $class, 'x'],
			'nested' => [static fn() => $handler()->set(['x', 'y'], ['z' => $plain]), $class, 'x.y.z'],
			'root' => [static fn() => $handler()->set([], ['keep' => 1, 'x' => $plain]), $class, 'x'],
			'append' => [static fn() => $handler()->append(['list'], $plain), $class, 'list'],
			'appendNested' => [static fn() => $handler()->append(['list'], ['a' => [$plain]]), $class, 'list.a.0'],
			'addAction' => [static fn() => $handler()->addAction('a', ['x' => $plain]), $class, '__journey.data.x'],
			'addRequest' => [static fn() => $handler()->addRequest('GET', '/', ['x' => $plain]), $class, '__journey.data.x'],
			'appendJourney' => [static fn() => $handler()->appendJourney(['type' => 'custom', 'data' => $plain]), $class, '__journey.data'],
			'nodeSet' => [static fn() => $handler()->node(['x'])->set($plain), $class, 'x'],
			'nodeMagic' => [static function() use ($handler, $plain): void
			{
				$handler()->node([])->x = $plain;
			}, $class, 'x'],
			'nodeOffset' => [static function() use ($handler, $plain): void
			{
				$node = $handler()->node(['m']);
				$node['k'] = $plain;
			}, $class, 'm.k'],
			'nodeAppend' => [static fn() => $handler()->node(['list'])->append($plain), $class, 'list'],
			'nodePush' => [static function() use ($handler, $plain): void
			{
				$node = $handler()->node(['list']);
				$node[] = $plain;
			}, $class, 'list'],
			'arrayObject' => [static fn() => $handler()->set(['x'], new ArrayObject(['y' => $plain])), $class, 'x.y'],
			'stdClass' => [static fn() => $handler()->set(['x'], (object)['y' => $plain]), $class, 'x.y'],
			'storableFields' => [static fn() => $handler()->set(['x'], new StorableObjectsBox('b', $plain)), $class, 'x.inner'],
			'closure' => [static fn() => $handler()->set(['x'], static fn(): int => 1), 'Closure', 'x'],
			'resource' => [static fn() => $handler()->set(['x'], $resource), 'resource (stream)', 'x'],
			'anonymous' => [static fn() => $handler()->set(['x'], $anonymous), '@anonymous', 'x'],
			'serviceSet' => [static fn() => $service()->set('x', $plain), $class, 'x'],
			'serviceMagic' => [static function() use ($service, $plain): void
			{
				$service()->x = $plain;
			}, $class, 'x'],
			'serviceAppend' => [static fn() => $service()->append('list', $plain), $class, 'list'],
			'serviceAddAction' => [static fn() => $service()->addAction('a', ['x' => $plain]), $class, '__journey.data.x'],
			'serviceAddRequest' => [static fn() => $service()->addRequest('GET', '/', ['x' => $plain]), $class, '__journey.data.x'],
		];
		$updates = [
			'update' => [static fn() => $handler()->update(['keep'], static fn(): object => $plain), $class, 'keep'],
			'nodeUpdate' => [static fn() => $handler()->node(['keep'])->update(static fn(): object => $plain), $class, 'keep'],
			'serviceUpdate' => [static fn() => $service()->update('keep', static fn(): object => $plain), $class, 'keep'],
		];
		
		try
		{
			$failed = $this->refusals($writes);
			$untouched = $this->document($sessionId) === $before
				&& $client->ttl($key) <= 30
				&& $client->zScore(self::PREFIX . ':activity', $sessionId) === false;
			
			$failed = [...$failed, ...$this->refusals($updates)];
		}
		finally
		{
			fclose($resource);
		}
		
		return $failed === []
			&& $untouched === true
			&& $this->document($sessionId) === $before
			&& $client->exists($key . ':keep:lock') === 0;
	}
	
	/**
	 * RULE: an stdClass and an ArrayObject are kept as data: they read back
	 * as arrays (a list stays a list) with the objects inside them built.
	 * Falsify: refuse an stdClass in normalize().
	 */
	public function anStdClassAndAnArrayObjectAreKeptAsData(): bool
	{
		$session = $this->handler();
		$session->set(['body'], (object)[
			'a' => 1,
			'b' => (object)['c' => new StorableObjectsBox('in')],
		]);
		$session->set(['object'], new ArrayObject([
			'x' => new StorableObjectsBox('ao'),
			'list' => [1, 2],
		]));
		$session->set(['listObject'], new ArrayObject([1, 2]));
		
		$body = $session->get(['body']);
		$object = $session->get(['object']);
		
		return is_array($body)
			&& ($body['a'] ?? null) === 1
			&& ($body['b']['c'] ?? null) instanceof StorableObjectsBox
			&& $session->get(['body', 'b', 'c', 'label']) === 'in'
			&& is_array($object)
			&& ($object['x'] ?? null) instanceof StorableObjectsBox
			&& ($object['list'] ?? null) === [1, 2]
			&& $session->get(['listObject']) === [1, 2];
	}
	
	/**
	 * RULE: a Url round-trips with all its state - components with a gap
	 * remove() left, no locale, the relative flag - and one changed after
	 * the read, written back and read again keeps the change, by set() and
	 * by update().
	 * Falsify: leave the relative flag out of Url::toSession(), or renumber
	 * the components in Url::fromSession().
	 */
	public function aUrlRoundTripsThroughTheSession(): bool
	{
		$url = new Url('account', 'orders', 'archive');
		$url->remove('orders');
		$url->setRelative(true);
		
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['auth', 'return_url'], $url);
		
		$stored = $this->document($sessionId)['auth']['return_url'] ?? null;
		$read = $session->get(['auth', 'return_url']);
		$equal = $read == $url && $read !== $url;
		
		$read->add('more');
		$session->set(['auth', 'return_url'], $read);
		$again = $session->get(['auth', 'return_url']);
		
		$updated = $session->update(['auth', 'return_url'],
			static fn(Url $value): Url => $value->setLast('last'));
		$final = $this->handler($sessionId)->get(['auth', 'return_url']);
		
		return $stored === [
				self::KEY_CLASS => Url::class,
				'components' => [0 => 'account', 2 => 'archive'],
				'locale' => null,
				'relative' => true,
			]
			&& $equal === true
			&& $again instanceof Url
			&& $again->getComponents() === [0 => 'account', 2 => 'archive', 3 => 'more']
			&& $again->getRelative() === true
			&& $again->toSession()['locale'] === null
			&& $final instanceof Url
			&& $final->getUrl() === 'account/archive/last/'
			&& $updated == $final;
	}
	
	/**
	 * RULE: a Url keeps its locale: a configured one, the default one and
	 * none, which keeps following the request's locale.
	 * Falsify: store no locale in Url::toSession(), or resolve it there
	 * through getLocale().
	 */
	public function aUrlKeepsItsLocale(): bool
	{
		$config = app()->getConfig();
		$hadSystem = $config->offsetExists('system');
		if($hadSystem === false)
		{
			$config->offsetSet('system', []);
		}
		$system = $config->offsetGet('system');
		$hadLocales = $system->offsetExists('locales');
		$locales = $system->offsetGet('locales');
		
		$instances = new ReflectionProperty(Locales::class, 'instances');
		$all = new ReflectionProperty(Locales::class, 'all');
		$savedInstances = $instances->isInitialized()
			? $instances->getValue()
			: [];
		$savedAll = $all->getValue();
		
		try
		{
			$system->offsetSet('locales', [
				'en' => ['symbol' => 'en_US', 'default' => true],
				'de' => ['symbol' => 'de_AT'],
			]);
			$instances->setValue(null, []);
			$all->setValue(null, null);
			
			$session = $this->handler();
			$sessionId = (string)$session->getSessionId();
			$session->set(['german'], (new Url('konto'))->setLocale('de'));
			$session->set(['english'], (new Url('account'))->setLocale(Locales::getDefault()));
			$session->set(['following'], new Url('any'));
			
			$stored = $this->document($sessionId);
			$german = $session->get(['german']);
			$english = $session->get(['english']);
			$following = $session->get(['following']);
			
			return ($stored['german']['locale'] ?? null) === 'de'
				&& ($stored['english']['locale'] ?? null) === 'en'
				&& ($stored['following'] ?? null) === [
					self::KEY_CLASS => Url::class,
					'components' => ['any'],
					'locale' => null,
					'relative' => false,
				]
				&& $german instanceof Url
				&& $german->getLocale() === Locales::get('de')
				&& $german->getUrl(true) === 'de/konto/'
				&& $english instanceof Url
				&& $english->getLocale() === Locales::getDefault()
				&& $english->getUrl(true) === 'account/'
				&& $following instanceof Url
				&& $following->toSession()['locale'] === null;
		}
		finally
		{
			if($hadLocales === true)
			{
				$system->offsetSet('locales', $locales);
			}
			else
			{
				$system->offsetUnset('locales');
			}
			if($hadSystem === false)
			{
				$config->offsetUnset('system');
			}
			$instances->setValue(null, $savedInstances);
			$all->setValue(null, $savedAll);
		}
	}
	
	/**
	 * RULE: the service's magic read of a stored Url is a Node, as for any
	 * map: its get() builds the Url, and its fields peek as their values;
	 * a Node of it stored as a value stores the Url, not its JSON form.
	 * Falsify: store a Node through its JSON form in normalize().
	 */
	public function aMagicReadOfAStoredObjectIsANode(): bool
	{
		$url = new Url('account', 'orders');
		
		$service = $this->service();
		$handler = $service->bindJson($this->sessionId());
		$service->auth = ['return_url' => $url];
		
		$node = $service->auth->return_url;
		$handler->node(['copy'])->set($handler->node(['auth', 'return_url']));
		
		return $node instanceof Node
			&& $node->get() instanceof Url
			&& $node->get() == $url
			&& $service->auth->return_url->relative === false
			&& $service->auth->return_url->components instanceof Node
			&& $service->get('auth.return_url') instanceof Url
			&& $handler->get(['copy']) == $url;
	}
	
	/**
	 * RULE: the document's root is never built into an object: a planted
	 * root in a Url's stored form reads back as that map through all(),
	 * get([]), the root Node and the service.
	 * Falsify: read the root through denormalize() in decode().
	 */
	public function theRootIsNeverBuilt(): bool
	{
		$root = [
			self::KEY_CLASS => Url::class,
			'components' => ['root'],
			'locale' => null,
			'relative' => false,
		];
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $root);
		
		$session = $this->handler($sessionId);
		$service = $this->service();
		$service->bindJson($sessionId);
		
		return $session->get([]) === $root
			&& $session->all() === $root
			&& $session->node([])->get() === $root
			&& $service->get('') === $root;
	}
	
	/**
	 * The names of the writes that were not refused as expected: each must
	 * throw an Exception whose message names the class and the path
	 *
	 * @param array<string, array{0: \Closure, 1: string, 2: string}> $writes
	 *
	 * @return string[]
	 */
	protected function refusals(
		array $writes,
	): array
	{
		$failed = [];
		foreach($writes as $name => [$write, $class, $at])
		{
			try
			{
				$write();
				$failed[] = $name;
			}
			catch(Exception $exception)
			{
				$message = $exception->getMessage();
				if(str_contains($message, $class) === false
					|| str_contains($message, '"' . $at . '"') === false)
				{
					$failed[] = $name;
				}
			}
		}
		
		return $failed;
	}
	
	/**
	 * A handler bound to an id (a fresh one by default)
	 */
	protected function handler(
		?string $sessionId = null,
	): Handler
	{
		$handler = new Handler(
			$this->connection,
			new Connection($this->connectionConfig),
			self::PREFIX,
			new ArrayObject([
				'lifetime' => 60,
				'lock' => [
					'enabled' => true,
					'lock_ttl_ms' => 3000,
					'wait_attempts' => 3,
				],
			]),
		);
		
		return $handler->open($sessionId ?? $this->sessionId());
	}
	
	/**
	 * A session service whose cookies are recorded instead of sent;
	 * bindJson() starts the json store on a given id the way startJson()
	 * does for an id from the request's cookie
	 */
	protected function service(): SessionService
	{
		$service = new class(new ArrayObject([
			'cookies' => ['prefix' => null],
			'session' => [
				'handler' => SessionService::HANDLER_JSON,
				'cookie_name' => 'session',
				'prefix' => self::PREFIX,
				'lifetime' => 60,
				'connection' => $this->connectionConfig,
			],
		])) extends SessionService
		{
			/**
			 * The ids sent in a session cookie, in order
			 *
			 * @var string[]
			 */
			public array $cookies = [];
			
			public function bindJson(
				string $sessionId,
			): Handler
			{
				$this->jsonHandler = $this->createJsonHandler();
				$this->jsonHandler->open($sessionId);
				$this->store = new Json($this->jsonHandler);
				$this->started = true;
				
				return $this->jsonHandler;
			}
			
			#[Override]
			protected function sendCookie(
				string $sessionId,
				bool $required = true,
			): void
			{
				$this->cookies[] = $sessionId;
			}
		};
		container()->injectObject($service);
		
		$this->services[] = $service;
		
		return $service;
	}
	
	/**
	 * Writes a document straight into redis, past the handler
	 */
	protected function plant(
		string $sessionId,
		array $document,
	): void
	{
		$this->connection->getClient()->rawCommand('JSON.SET',
			self::PREFIX . ':' . $sessionId, '$',
			json_encode($document, JSON_THROW_ON_ERROR));
	}
	
	/**
	 * The stored document as redis holds it
	 */
	protected function document(
		string $sessionId,
	): mixed
	{
		$raw = $this->connection->getClient()->rawCommand('JSON.GET',
			self::PREFIX . ':' . $sessionId, '$');
		
		return is_string($raw) === true
			? json_decode($raw, true, flags: JSON_THROW_ON_ERROR)[0] ?? null
			: null;
	}
	
	protected function sessionId(): string
	{
		return $this->ids[] = bin2hex(random_bytes(16));
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
	{
		foreach($this->services as $service)
		{
			$service->close();
		}
		$this->services = [];
		
		if($this->ids === [])
		{
			return;
		}
		
		// the documents, their retired marks and their activity entries
		$keys = [];
		foreach($this->ids as $sessionId)
		{
			$keys[] = self::PREFIX . ':' . $sessionId;
			$keys[] = self::PREFIX . ':' . $sessionId . ':retired';
		}
		
		$client = $this->connection->getClient();
		$client->del($keys);
		$client->zRem(self::PREFIX . ':activity', ...$this->ids);
		
		$this->ids = [];
	}
	
	/**
	 * Called by the runner after all test methods have been invoked
	 */
	#[Internal]
	#[Override]
	public function deconstruct(): void
	{
		if($this->connection === null)
		{
			return;
		}
		
		$client = $this->connection->getClient();
		if($keys = $client->keys(self::PREFIX . ':*'))
		{
			$client->del($keys);
		}
	}
}
