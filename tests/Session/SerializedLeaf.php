<?php
declare(strict_types=1);

namespace Tests\Session;

use Ovos\ArrayObject;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Exception;
use Ovos\Service\Session as SessionService;
use Ovos\Session\Handler\RedisJson as Handler;
use Ovos\Session\Store\Json;
use Ovos\Test;
use Ovos\Test\Internal;
use Ovos\Url;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use JsonSerializable;
use Override;
use RedisException;
use stdClass;

use function Ovos\container;

use function base64_encode;
use function bin2hex;
use function error_reporting;
use function implode;
use function in_array;
use function is_string;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function mb_check_encoding;
use function random_bytes;
use function restore_error_handler;
use function serialize;
use function set_error_handler;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_contains;
use function strlen;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * A class that records what PHP does with it: building, restoring and
 * destroying an instance each leave an entry
 */
class SerializedLeafRecorder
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
 * An enum whose cases unserialize() builds with no class allowed
 */
enum SerializedLeafCase
{
	case One;
}

/**
 * A value stored through its jsonSerialize(), which counts its calls
 */
class SerializedLeafJson implements JsonSerializable
{
	public int $calls = 0;
	
	public function __construct(
		protected mixed $data,
	)
	{
	}
	
	public function jsonSerialize(): mixed
	{
		$this->calls++;
		
		return $this->data;
	}
}

/**
 * A JsonSerializable whose form changes after its first call: plain data
 * first, a stored Url's form every time after
 */
class SerializedLeafFlipping implements JsonSerializable
{
	public int $calls = 0;
	
	public function jsonSerialize(): mixed
	{
		$this->calls++;
		
		return $this->calls === 1
			? ['label' => 'first']
			: [
				'__class' => Url::class,
				'components' => ['flipped'],
				'locale' => null,
				'relative' => false,
			];
	}
}

/**
 * A JsonSerializable whose form is the object itself
 */
class SerializedLeafSelf implements JsonSerializable
{
	public int $x = 1;
	
	public function jsonSerialize(): mixed
	{
		return $this;
	}
}

/**
 * SerializedLeaf
 *
 * The json handler stores a string that is not UTF-8 as a leaf,
 * {"__php_serialized__": "<base64>"}, and an object as a map that names its
 * class under "__class". A map the application stores (a form kept for
 * re-display, a decoded JSON body) may hold either key too: the key is
 * stored with one more "~" in front, so the map reads back exactly as
 * written, whichever way it was written or is read; it builds no object and
 * reads no leaf. A leaf gives back only a string: a payload that holds
 * anything else, a serialized object included, or that does not decode,
 * reads back as the stored map and nothing is built.
 */
class SerializedLeaf extends Test
{
	public const string PREFIX = 'tests:sessions:leaf';
	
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
		SerializedLeafRecorder::$events = [];
	}
	
	/**
	 * RULE: a map that holds a reserved key - a leaf's key over a payload of
	 * a string, a class name over the fields of a Url - at the top of a value
	 * and three levels down reads back exactly as written by set(), by a root
	 * write and by update(): through get(), getMany(), all(), getLocked(),
	 * update() (whose write-back is read again), a Node's get(), its
	 * iteration and its JSON form.
	 * Falsify: store a map's keys as they are in normalizeArray().
	 */
	public function aMapThatHoldsAReservedKeyReadsBackAsWritten(): bool
	{
		$leaf = $this->leafShaped('top');
		$object = $this->classShaped('top');
		$deep = $this->deep('deep');
		
		$session = $this->handler();
		$session->set(['leaf'], $leaf);
		$session->set(['object'], $object);
		$session->set(['deep'], $deep);
		$session->update(['updated'],
			static fn(): array => $deep);
		
		$root = $this->handler();
		$document = [
			Handler::KEY_SERIALIZED => $this->stringPayload('root'),
			self::KEY_CLASS => Url::class,
			'deep' => $deep,
		];
		$root->set([], $document);
		
		return $this->readsBack($session, ['leaf'], $leaf)
			&& $this->readsBack($session, ['object'], $object)
			&& $this->readsBack($session, ['deep'], $deep)
			&& $this->readsBack($session, ['deep', 'a', 'b', 'c'], $deep['a']['b']['c'])
			&& $this->readsBack($session, ['deep', 'a', 'b', 'd'], $deep['a']['b']['d'])
			&& $this->readsBack($session, ['updated'], $deep)
			&& $this->readsBack($root, [], $document)
			&& $this->readsBack($root, ['deep'], $deep);
	}
	
	/**
	 * RULE: the same holds for append() and for the journey - addAction(),
	 * addRequest() and appendJourney() - read through get(), all() and
	 * getJourney().
	 * Falsify: store a map's keys as they are in normalizeArray().
	 */
	public function aMapThatHoldsAReservedKeyInAListOrTheJourneyReadsBackAsWritten(): bool
	{
		$leaf = $this->leafShaped('top');
		$object = $this->classShaped('top');
		$deep = $this->deep('deep');
		
		$session = $this->handler();
		$session->append(['list'], $leaf);
		$session->append(['list'], $object);
		$session->append(['list'], $deep);
		$session->addAction('submit', $deep);
		$session->addRequest('POST', '/form', $object);
		$session->appendJourney([
			'type' => 'custom',
			'data' => $leaf,
		]);
		
		$journey = $session->getJourney();
		$all = $session->all();
		
		return $session->get(['list']) === [$leaf, $object, $deep]
			&& ($all['list'] ?? null) === [$leaf, $object, $deep]
			&& ($journey[0]['data'] ?? null) === $deep
			&& ($journey[1]['data'] ?? null) === $object
			&& ($journey[2]['data'] ?? null) === $leaf
			&& ($all[Handler::KEY_JOURNEY] ?? null) === $journey;
	}
	
	/**
	 * RULE: a value written under a reserved key by its path (set(), a Node's
	 * magic and array writes, the service's magic write at the document's
	 * root) does not turn the map it lands in into a leaf or an object, also
	 * where the map holds a Url's fields and the value is the Url's class
	 * name: the map reads back with that value, and the value reads back by
	 * its own path.
	 * Falsify: store a path's segments as they are in jsonPath() and
	 * encodePath().
	 */
	public function aValueWrittenUnderAReservedKeyByItsPathReadsBackAsWritten(): bool
	{
		$leafKey = Handler::KEY_SERIALIZED;
		$classKey = self::KEY_CLASS;
		$payload = $this->stringPayload('path');
		$fields = [
			'components' => ['path'],
			'locale' => null,
			'relative' => false,
		];
		$url = $fields + [$classKey => Url::class];
		
		$session = $this->handler();
		$session->set(['form', $leafKey], $payload);
		$session->set(['url'], $fields);
		$session->set(['url', $classKey], Url::class);
		$session->node(['magic'])->{$leafKey} = $payload;
		$session->node(['magicUrl'])->set($fields);
		$session->node(['magicUrl'])->{$classKey} = Url::class;
		$session->node(['offset'])[$leafKey] = $payload;
		$session->node(['offsetUrl'])->set($fields);
		$session->node(['offsetUrl'])[$classKey] = Url::class;
		
		// a document left with nothing but that key: a root write stores no
		// "__meta", and the other key is removed after the magic write
		$service = $this->service();
		$service->bindJson($this->sessionId());
		$service->set([], ['other' => true]);
		$service->{$leafKey} = $payload;
		$service->remove('other');
		
		return $this->readsBack($session, ['form'], [$leafKey => $payload])
			&& $session->get(['form', $leafKey]) === $payload
			&& $this->readsBack($session, ['url'], $url)
			&& $session->get(['url', $classKey]) === Url::class
			&& $session->get(['magic']) === [$leafKey => $payload]
			&& $session->get(['magicUrl']) === $url
			&& $session->get(['offset']) === [$leafKey => $payload]
			&& $session->get(['offsetUrl']) === $url
			&& $service->getJsonHandler()->all() === [$leafKey => $payload]
			&& $service->get([$leafKey]) === $payload;
	}
	
	/**
	 * RULE: a Node's writes (set, magic and array writes, append, update)
	 * and the service's writes (set, the magic write, update, append,
	 * addAction) store a map that holds a reserved key as written; the
	 * service's reads (get, getMany, a magic read's Node, getJourney) give
	 * it back.
	 * Falsify: store a map's keys as they are in normalizeArray().
	 */
	public function nodesAndTheServiceWriteAMapThatHoldsAReservedKeyAsWritten(): bool
	{
		$top = $this->classShaped('top');
		$deep = $this->deep('deep');
		
		$session = $this->handler();
		$session->node(['set'])->set($top);
		$session->node([])->magic = $deep;
		$session->node(['offset'])['field'] = $top;
		$session->node(['list'])->append($deep);
		$session->node(['updated'])->update(
			static fn(): array => $top);
		
		$service = $this->service();
		$service->bindJson($this->sessionId());
		$service->set('form', $top);
		$service->magic = $deep;
		$service->update('updated',
			static fn(): array => $deep);
		$service->append('list', $top);
		$service->addAction('submit', $deep);
		
		$many = $service->getMany(['form', 'magic']);
		
		return $this->readsBack($session, ['set'], $top)
			&& $this->readsBack($session, ['magic'], $deep)
			&& $this->readsBack($session, ['offset', 'field'], $top)
			&& $session->get(['list']) === [$deep]
			&& $this->readsBack($session, ['updated'], $top)
			&& $service->get('form') === $top
			&& $service->magic->get() === $deep
			&& $many === ['form' => $top, 'magic' => $deep]
			&& $service->get('updated') === $deep
			&& $service->get('list') === [$top]
			&& ($service->getJourney()[0]['data'] ?? null) === $deep;
	}
	
	/**
	 * RULE: a value that is stored as its entries or as its form - a Node
	 * stored as a value, an ArrayObject, a decoded JSON body of stdClass
	 * objects, a JsonSerializable - and that holds a reserved key reads back
	 * as the array a read gives for it, the reserved key's own entry
	 * included.
	 * Falsify: let jsonForm() give back the form as it is, or store the keys
	 * of an stdClass as they are.
	 */
	public function objectsThatHoldAReservedKeyReadBackAsTheirArrays(): bool
	{
		$deep = $this->deep('deep');
		$body = json_encode([
			'email' => 'x',
			'address' => $this->leafShaped('body'),
			'url' => $this->classShaped('body'),
		], JSON_THROW_ON_ERROR);
		
		$session = $this->handler();
		$session->set(['form'], $deep);
		$session->node(['copy'])->set($session->node(['form']));
		$session->set(['object'], new ArrayObject($deep));
		$session->set(['body'], json_decode($body, flags: JSON_THROW_ON_ERROR));
		$session->set(['json'], new SerializedLeafJson($deep));
		
		return $this->readsBack($session, ['copy'], $deep)
			&& $this->readsBack($session, ['object'], $deep)
			&& $this->readsBack($session, ['body'],
				json_decode($body, true, flags: JSON_THROW_ON_ERROR))
			&& $this->readsBack($session, ['json'], $deep);
	}
	
	/**
	 * RULE: a JsonSerializable is stored as the value its jsonSerialize()
	 * gives would be stored at its place, and reads back as that value does:
	 * jsonSerialize() is asked once, a JsonSerializable inside the form once
	 * too, so the form that was checked is the one stored, and a form that
	 * would change on a second call never reaches the document; objects in
	 * the form are stored by their rules (a Url, a date, an stdClass) and
	 * built again on read, and a reserved key in it is escaped.
	 * Falsify: encode the form with json_encode() in jsonForm() (the form is
	 * asked again and stored as it then is).
	 */
	public function aJsonSerializableIsStoredAsTheValueItsFormIs(): bool
	{
		$url = new Url('account', 'orders');
		$date = new DateTimeImmutable('2026-07-06 12:00:00.250000',
			new DateTimeZone('Europe/Vienna'));
		$form = [
			'empty' => new stdClass,
			'numbered' => (object)['a', 'b'],
			'float' => 1.5,
			'url' => $url,
			'date' => $date,
			self::KEY_CLASS => 'own',
			"\0*\0hidden" => 'x',
		];
		$flipping = new SerializedLeafFlipping;
		$value = new SerializedLeafJson($form + ['inner' => $flipping]);
		
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['json'], $value);
		$session->set(['direct'], $form + ['inner' => ['label' => 'first']]);
		
		$client = $this->connection->getClient();
		$key = self::PREFIX . ':' . $sessionId;
		$stored = $client->rawCommand('JSON.GET', $key, '$["json"]');
		$read = $session->get(['json']);
		
		return $value->calls === 1
			&& $flipping->calls === 1
			&& is_string($stored) === true
			&& $stored === $client->rawCommand('JSON.GET', $key, '$["direct"]')
			&& ($this->document($sessionId)['json']['~' . self::KEY_CLASS] ?? null) === 'own'
			&& ($read['url'] ?? null) instanceof Url
			&& $read['url'] == $url
			&& ($read['date'] ?? null) == $date
			&& ($read['empty'] ?? null) === []
			&& ($read['numbered'] ?? null) === ['a', 'b']
			&& ($read[self::KEY_CLASS] ?? null) === 'own'
			&& ($read["\0*\0hidden"] ?? null) === 'x'
			&& ($read['inner'] ?? null) === ['label' => 'first'];
	}
	
	/**
	 * RULE: a JsonSerializable whose form holds an object the session cannot
	 * store, or whose form is the object itself, alone or as another one's
	 * form, is refused with a message that names the class and the path,
	 * before anything is sent: the document is left as it was.
	 * Falsify: drop the test of a form that is the object itself in
	 * jsonForm() - the chain of forms is then refused as too deep, naming no
	 * class.
	 */
	public function aJsonSerializableWhoseFormCannotBeStoredIsRefused(): bool
	{
		$sessionId = $this->sessionId();
		$this->plant($sessionId, ['keep' => 1]);
		$before = $this->document($sessionId);
		
		$recorder = SerializedLeafRecorder::class;
		$self = SerializedLeafSelf::class;
		$handler = fn(): Handler => $this->handler($sessionId);
		$writes = [
			'plain' => [static fn() => $handler()->set(['json'], new SerializedLeafJson(['a' => new SerializedLeafRecorder])), $recorder, 'json.a'],
			'self' => [static fn() => $handler()->set(['json'], new SerializedLeafSelf), $self, 'json'],
			'selfAsForm' => [static fn() => $handler()->set(['json'], new SerializedLeafJson(new SerializedLeafSelf)), $self, 'json'],
			'selfInside' => [static fn() => $handler()->append(['list'], new SerializedLeafJson(['b' => [new SerializedLeafSelf]])), $self, 'list.b.0'],
		];
		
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
				if(str_contains($message, '"' . $class . '"') === false
					|| str_contains($message, '"' . $at . '"') === false)
				{
					$failed[] = $name;
				}
			}
		}
		
		return $failed === []
			&& $this->document($sessionId) === $before;
	}
	
	/**
	 * RULE: a key of the application that is a reserved key with any number
	 * of "~" in front is stored with one more "~"; every other key, a near
	 * one included, is stored as it is. Each key reads back as written, as
	 * part of its map and by its own path, also inside a list, and writing
	 * back what was read stores the same document. A planted map with a
	 * reserved key that builds nothing reads back as stored and keeps
	 * reading so once written back.
	 * Falsify: escape only the bare reserved keys in escapeKey() (two keys
	 * share a stored key), or unescape every key that starts with "~".
	 */
	public function aReservedKeyIsStoredWithOneMoreEscape(): bool
	{
		$classKey = self::KEY_CLASS;
		$leafKey = Handler::KEY_SERIALIZED;
		$keys = [
			$classKey => '~' . $classKey,
			'~' . $classKey => '~~' . $classKey,
			'~~' . $classKey => '~~~' . $classKey,
			$leafKey => '~' . $leafKey,
			'~' . $leafKey => '~~' . $leafKey,
			'x' . $classKey => 'x' . $classKey,
			$classKey . '~' => $classKey . '~',
			'~x' => '~x',
			'~' => '~',
			'__CLASS' => '__CLASS',
		];
		
		$written = [];
		$stored = [];
		$index = 0;
		foreach($keys as $key => $storedKey)
		{
			$written[$key] = 'v' . $index;
			$stored[$storedKey] = 'v' . $index;
			$index++;
		}
		
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['m'], $written + ['list' => [$written]]);
		
		$storedForm = $this->document($sessionId)['m'] ?? null;
		$read = $session->get(['m']);
		
		$byPath = [];
		foreach($written as $key => $value)
		{
			$byPath[$key] = $session->get(['m', $key]);
		}
		
		$session->set(['m'], $read);
		$writtenBack = $this->document($sessionId)['m'] ?? null;
		
		$missing = 'Tests\Session\SerializedLeafMissing';
		$planted = [
			'unknown' => [$classKey => $missing, 'x' => 1],
		];
		$plantedId = $this->sessionId();
		$this->plant($plantedId, $planted);
		$reader = $this->handler($plantedId);
		$plantedRead = $reader->get(['unknown']);
		$reader->set(['unknown'], $plantedRead);
		
		return $storedForm === $stored + ['list' => [$stored]]
			&& $read === $written + ['list' => [$written]]
			&& $byPath === $written
			&& $writtenBack === $storedForm
			&& $plantedRead === $planted['unknown']
			&& $reader->get(['unknown']) === $planted['unknown']
			&& ($this->document($plantedId)['unknown'] ?? null) === ['~' . $classKey => $missing, 'x' => 1];
	}
	
	/**
	 * RULE: a stored map that holds a reserved key both bare and with one "~"
	 * in front builds nothing and reads back with its keys as they are
	 * stored, so neither value is lost: a class key naming no class, one
	 * beside a Url's fields, a leaf's key, one in a list and at the root,
	 * through get(), getMany(), all() and the service. Written back as read,
	 * the map reads back the same.
	 * Falsify: unescape the keys of such a map in entries() (the escaped
	 * value takes the bare one's place), or build it in denormalize().
	 */
	public function aMapWithAReservedKeyAndItsEscapedTwinKeepsBoth(): bool
	{
		$classKey = self::KEY_CLASS;
		$leafKey = Handler::KEY_SERIALIZED;
		$fields = [
			'components' => ['twin'],
			'locale' => null,
			'relative' => false,
		];
		$planted = [
			'class' => [$classKey => 'Tests\Session\SerializedLeafMissing', '~' . $classKey => 'escaped'],
			'url' => [$classKey => Url::class, '~' . $classKey => 'escaped'] + $fields,
			'leaf' => [$leafKey => $this->stringPayload('bare'), '~' . $leafKey => 'escaped'],
			'list' => [[$classKey => Url::class, '~' . $classKey => Url::class] + $fields],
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
		$many = $session->getMany([['class'], ['url']]);
		$all = $session->all();
		
		// written back as read, then read again by another handler
		$session->set(['url'], $session->get(['url']));
		$writtenBack = $this->document($sessionId)['url'] ?? null;
		$again = $this->handler($sessionId)->get(['url']);
		
		$rootId = $this->sessionId();
		$root = [$classKey => Url::class, '~' . $classKey => 'escaped'] + $fields;
		$this->plant($rootId, $root);
		
		return $many === ['class' => $planted['class'], 'url' => $planted['url']]
			&& $all === $planted
			&& $writtenBack === ['~' . $classKey => Url::class, '~~' . $classKey => 'escaped'] + $fields
			&& $again === $planted['url']
			&& $this->handler($rootId)->all() === $root;
	}
	
	/**
	 * RULE: a string that is not UTF-8 is stored as a leaf of its serialized
	 * form and reads back as the same string - on its own, inside a map, a
	 * list and an ArrayObject - through the handler and the service; a
	 * UTF-8 string is stored as itself.
	 * Falsify: let leafString() answer null.
	 */
	public function aBinaryStringRoundTripsAsALeaf(): bool
	{
		$binary = "\x00\x01\xff\xfe";
		$leaf = [
			Handler::KEY_SERIALIZED => base64_encode(serialize($binary)),
		];
		
		$session = $this->handler();
		$sessionId = (string)$session->getSessionId();
		$session->set(['token'], $binary);
		$session->set(['map'], ['token' => $binary, 'text' => 'äö']);
		$session->append(['list'], $binary);
		$session->set(['object'], new ArrayObject(['token' => $binary]));
		
		$document = $this->document($sessionId);
		
		$service = $this->service();
		$service->bindJson($sessionId);
		
		return ($document['token'] ?? null) === $leaf
			&& ($document['map'] ?? null) === ['token' => $leaf, 'text' => 'äö']
			&& $session->get(['token']) === $binary
			&& $session->get(['map']) === ['token' => $binary, 'text' => 'äö']
			&& $session->get(['list']) === [$binary]
			&& $session->get(['object', 'token']) === $binary
			&& $session->getMany([['token'], ['list']]) === ['token' => $binary, 'list' => [$binary]]
			&& ($session->all()['token'] ?? null) === $binary
			&& $service->get('token') === $binary;
	}
	
	/**
	 * RULE: a key or a path segment that is not UTF-8, which JSON cannot
	 * carry, is refused with a message that names the path, its bytes past
	 * ASCII shown as \xNN, before anything is sent: a key in the value of
	 * set(), a root write, append() and an stdClass, and a segment of the
	 * path of set(), append(), increment(), remove(), get(), getMany(),
	 * has(), peek(), getLocked() and the service's get() and set(); the
	 * document, its expiry and the activity set are left as they were. A
	 * string value that is not UTF-8 is still stored as a leaf, and a UTF-8
	 * key past ASCII is stored as it is.
	 * Falsify: drop the UTF-8 test in normalizeArray() or in segments(), or
	 * check the paths after the touch in the handler's reads.
	 */
	public function aKeyOrSegmentThatIsNotUtf8IsRefusedBeforeAnythingIsSent(): bool
	{
		$sessionId = $this->sessionId();
		$key = self::PREFIX . ':' . $sessionId;
		$this->plant($sessionId, ['keep' => 1, 'list' => [1], 'm' => []]);
		$client = $this->connection->getClient();
		$client->expire($key, 30);
		$before = $this->document($sessionId);
		
		// "café" in Latin-1, and how a message shows it
		$bad = "caf\xe9";
		$shown = 'caf\xe9';
		$handler = fn(): Handler => $this->handler($sessionId);
		$service = function() use ($sessionId): SessionService
		{
			$service = $this->service();
			$service->bindJson($sessionId);
			
			return $service;
		};
		$calls = [
			'setKey' => [static fn() => $handler()->set(['m'], ['a' => [$bad => 1]]), 'm.a.' . $shown],
			'root' => [static fn() => $handler()->set([], ['keep' => 1, $bad => 1]), $shown],
			'appendKey' => [static fn() => $handler()->append(['list'], [$bad => 1]), 'list.' . $shown],
			'stdClass' => [static fn() => $handler()->set(['m'], (object)[$bad => 1]), 'm.' . $shown],
			'set' => [static fn() => $handler()->set(['m', $bad], 1), 'm.' . $shown],
			'append' => [static fn() => $handler()->append(['m', $bad], 1), 'm.' . $shown],
			'increment' => [static fn() => $handler()->increment(['m', $bad]), 'm.' . $shown],
			'remove' => [static fn() => $handler()->remove(['keep', $bad]), 'keep.' . $shown],
			'get' => [static fn() => $handler()->get([$bad]), $shown],
			'getMany' => [static fn() => $handler()->getMany([['keep'], ['m', $bad]]), 'm.' . $shown],
			'has' => [static fn() => $handler()->has(['m', $bad]), 'm.' . $shown],
			'peek' => [static fn() => $handler()->peek(['m', $bad]), 'm.' . $shown],
			'getLocked' => [static fn() => $handler()->getLocked(['m', $bad]), 'm.' . $shown],
			'serviceGet' => [static fn() => $service()->get('m.' . $bad), 'm.' . $shown],
			'serviceSet' => [static fn() => $service()->set('m.' . $bad, 1), 'm.' . $shown],
		];
		
		$failed = [];
		foreach($calls as $name => [$call, $at])
		{
			try
			{
				$call();
				$failed[] = $name;
			}
			catch(Exception $exception)
			{
				$message = $exception->getMessage();
				if(str_contains($message, '"' . $at . '"') === false
					|| mb_check_encoding($message, 'UTF-8') === false)
				{
					$failed[] = $name;
				}
			}
		}
		
		$untouched = $this->document($sessionId) === $before
			&& $client->ttl($key) <= 30
			&& $client->zScore(self::PREFIX . ':activity', $sessionId) === false
			&& $client->keys($key . ':*') === [];
		
		$session = $this->handler();
		$session->set(['token'], $bad);
		$session->set(['m'], ['café' => $bad]);
		$stored = $this->document((string)$session->getSessionId());
		
		return $failed === []
			&& $untouched === true
			&& ($stored['token'] ?? null) === [Handler::KEY_SERIALIZED => $this->stringPayload($bad)]
			&& $session->get(['token']) === $bad
			&& $session->get(['m']) === ['café' => $bad]
			&& $session->get(['m', 'café']) === $bad;
	}
	
	/**
	 * RULE: a planted leaf whose payload holds anything but a string - an
	 * enum case, also of an enum no file has loaded, an array, false, an
	 * integer, a float, null - reads back as the stored map through the
	 * handler (get(), getMany(), all()) and the service; the payload is not
	 * unserialized, so the enum's class is never asked for.
	 * Falsify: unserialize every payload in leafString() (drop the "s:"
	 * test).
	 */
	public function aLeafWhosePayloadIsNoStringIsTheStoredMap(): bool
	{
		$absent = 'Tests\Session\SerializedLeafAbsentCase';
		$payloads = [
			'case' => serialize(SerializedLeafCase::One),
			'absentCase' => 'E:' . strlen($absent . ':One') . ':"' . $absent . ':One";',
			'array' => serialize(['x']),
			'false' => serialize(false),
			'int' => serialize(5),
			'float' => serialize(1.5),
			'null' => serialize(null),
		];
		
		$document = [];
		foreach($payloads as $name => $payload)
		{
			$document[$name] = [
				Handler::KEY_SERIALIZED => base64_encode($payload),
			];
		}
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $document);
		
		$asked = [];
		$autoloader = static function(string $class) use (&$asked): void
		{
			$asked[] = $class;
		};
		spl_autoload_register($autoloader, prepend: true);
		
		try
		{
			$session = $this->handler($sessionId);
			$service = $this->service();
			$service->bindJson($sessionId);
			
			$reads = [];
			foreach($document as $name => $stored)
			{
				$reads[$name] = [
					$session->get([$name]),
					$service->get($name),
				];
			}
			$many = $session->getMany([['case'], ['absentCase'], ['array'], ['false'], ['int'], ['float'], ['null']]);
			$all = $session->all();
		}
		finally
		{
			spl_autoload_unregister($autoloader);
		}
		
		foreach($document as $name => $stored)
		{
			if($reads[$name] !== [$stored, $stored])
			{
				return false;
			}
		}
		
		return $many === $document
			&& $all === $document
			&& in_array($absent, $asked, true) === false;
	}
	
	/**
	 * RULE: a leaf whose payload is a serialized object - a date, a Url, a
	 * class whose building, restoring and destroying record that they ran, a
	 * class that does not exist - reads back as the stored map through the
	 * handler (get(), getMany(), all(), a Node's get()) and the service, also
	 * after the map read was written back; nothing is built.
	 * Falsify: unserialize every payload in leafString() (drop the "s:"
	 * test).
	 */
	public function aLeafOfASerializedObjectIsTheStoredMap(): bool
	{
		$recorder = SerializedLeafRecorder::class;
		$missing = 'Tests\Session\SerializedLeafMissing';
		$document = [
			'date' => [
				Handler::KEY_SERIALIZED => base64_encode(serialize(new DateTime('2026-07-06'))),
			],
			'url' => [
				Handler::KEY_SERIALIZED => base64_encode(serialize(new Url('account', 'orders'))),
			],
			'recorder' => [
				Handler::KEY_SERIALIZED => base64_encode(
					'O:' . strlen($recorder) . ':"' . $recorder . '":0:{}'),
			],
			'gone' => [
				Handler::KEY_SERIALIZED => base64_encode(
					'O:' . strlen($missing) . ':"' . $missing . '":0:{}'),
			],
		];
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $document);
		
		$session = $this->handler($sessionId);
		$service = $this->service();
		$service->bindJson($sessionId);
		
		$reads = [];
		foreach($document as $name => $stored)
		{
			$reads[$name] = [
				$session->get([$name]),
				$service->get($name),
				$session->node([$name])->get(),
			];
		}
		$many = $session->getMany([['date'], ['url'], ['recorder'], ['gone']]);
		$all = $session->all();
		
		// written back as read, then read again
		$session->update([],
			static fn(array $value): array => $value);
		$again = $this->handler($sessionId)->all();
		
		foreach($document as $name => $stored)
		{
			if($reads[$name] !== [$stored, $stored, $stored])
			{
				return false;
			}
		}
		
		return $many === $document
			&& $all === $document
			&& $again === $document
			&& SerializedLeafRecorder::$events === [];
	}
	
	/**
	 * RULE: a map that has the leaf key beside other keys, or a value under
	 * it that is not a string, is no leaf: written through the handler it
	 * reads back as written, and planted in the document it reads back as
	 * it is stored.
	 * Falsify: let denormalize() take any map with a string under the leaf
	 * key as a leaf (drop the count() test).
	 */
	public function aMapWithTheLeafKeyBesideOtherKeysOrWithoutAStringIsNoLeaf(): bool
	{
		$key = Handler::KEY_SERIALIZED;
		$payload = $this->stringPayload('beside');
		$values = [
			'beside' => [$key => $payload, 'x' => 1],
			'number' => [$key => 5],
			'null' => [$key => null],
			'map' => [$key => ['y' => $payload]],
			'nested' => [$key => [$key => $payload]],
		];
		
		$session = $this->handler();
		foreach($values as $name => $value)
		{
			$session->set([$name], $value);
		}
		
		$sessionId = $this->sessionId();
		$this->plant($sessionId, [
			'beside' => $values['beside'],
			'number' => $values['number'],
			'null' => $values['null'],
		]);
		$planted = $this->handler($sessionId);
		
		foreach($values as $name => $value)
		{
			if($this->readsBack($session, [$name], $value) === false)
			{
				return false;
			}
		}
		
		return $planted->get(['beside']) === $values['beside']
			&& $planted->get(['number']) === $values['number']
			&& $planted->get(['null']) === $values['null'];
	}
	
	/**
	 * RULE: a leaf whose payload does not decode - no base64, base64 with a
	 * character outside its alphabet, no serialized value, cut short, a
	 * string with data after it, a string shorter than its length - reads
	 * back as the stored map, raises no warning and throws nothing.
	 * Falsify: decode base64 loosely, call unserialize() without the @, or
	 * drop the serialize() comparison in leafString().
	 */
	public function aLeafThatDoesNotDecodeIsTheStoredMap(): bool
	{
		$key = Handler::KEY_SERIALIZED;
		$valid = base64_encode(serialize('abc'));
		$corrupt = [
			'notBase64' => [$key => 'not base64 !'],
			'alphabet' => [$key => substr($valid, 0, 4) . '!' . substr($valid, 4)],
			'garbage' => [$key => base64_encode('garbage')],
			'cut' => [$key => base64_encode('s:10:"abc')],
			'trailing' => [$key => base64_encode('s:3:"abc";x')],
			'length' => [$key => base64_encode('s:5:"abc";')],
		];
		
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $corrupt + [
			'valid' => [$key => $valid],
		]);
		$session = $this->handler($sessionId);
		
		// warnings a caller would see: the ones not silenced
		$warnings = [];
		set_error_handler(static function(int $code, string $message) use (&$warnings): bool
		{
			if((error_reporting() & $code) !== 0)
			{
				$warnings[] = $message;
			}
			
			return true;
		});
		
		try
		{
			$reads = [];
			foreach($corrupt as $name => $stored)
			{
				$reads[$name] = $session->get([$name]);
			}
			$read = $session->get(['valid']);
		}
		finally
		{
			restore_error_handler();
		}
		
		return $reads === $corrupt
			&& $read === 'abc'
			&& $warnings === [];
	}
	
	/**
	 * RULE: the document's root is never a leaf: a planted root that holds
	 * nothing but the leaf key over a string's payload reads back as that
	 * map through all(), get([]), the root Node and the service.
	 * Falsify: read the root through denormalize() in decode().
	 */
	public function theRootIsNeverALeaf(): bool
	{
		$root = [
			Handler::KEY_SERIALIZED => $this->stringPayload('root'),
		];
		$sessionId = $this->sessionId();
		$this->plant($sessionId, $root);
		
		$session = $this->handler($sessionId);
		$service = $this->service();
		$service->bindJson($sessionId);
		
		return $session->get([]) === $root
			&& $session->all() === $root
			&& $session->node([])->get() === $root
			&& $service->get('') === $root
			&& $service->get([]) === $root;
	}
	
	/**
	 * RULE: an "allowed_classes" key left in the config - true, false, a
	 * name, a list, a list with a wrong entry - is ignored by the handler
	 * and the service: they are built, a date round-trips, a leaf of an
	 * object reads back as the stored map and a plain object is refused.
	 * Falsify: none in the source, which reads the key nowhere; the test
	 * fails when a handler or the service throws for the key.
	 */
	public function anAllowedClassesKeyIsIgnored(): bool
	{
		$date = new DateTimeImmutable('2026-07-06 12:00:00.250000',
			new DateTimeZone('Europe/Vienna'));
		$recorder = SerializedLeafRecorder::class;
		$leaf = [
			Handler::KEY_SERIALIZED => base64_encode(
				'O:' . strlen($recorder) . ':"' . $recorder . '":0:{}'),
		];
		
		foreach([true, false, 'DateTime', [$recorder], ['DateTime', null]] as $old)
		{
			$sessionId = $this->sessionId();
			$this->plant($sessionId, ['old' => $leaf]);
			
			$session = $this->handler($sessionId, ['allowed_classes' => $old]);
			$session->set(['date'], $date);
			
			$refused = false;
			try
			{
				$session->set(['plain'], new SerializedLeafRecorder);
			}
			catch(Exception)
			{
				$refused = true;
			}
			
			$service = $this->service(['allowed_classes' => $old]);
			$service->bindJson($sessionId);
			
			if($session->get(['date']) != $date
				|| $session->get(['old']) !== $leaf
				|| $service->get('old') !== $leaf
				|| $refused === false
				|| $session->has(['plain']) === true)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * RULE: jsonPath(), the path an index field addresses, names a reserved
	 * key of the application as it is stored: JSON.GET at that path gives
	 * the application's value, as for any other key.
	 * Falsify: put a path's segments into jsonPath() as they are.
	 */
	public function jsonPathAddressesAReservedKeyAsItIsStored(): bool
	{
		$classKey = self::KEY_CLASS;
		$session = $this->handler();
		$key = self::PREFIX . ':' . $session->getSessionId();
		$session->set(['form'], [
			$classKey => 'own',
			'~' . $classKey => 'escaped',
			'x' => 1,
		]);
		
		$client = $this->connection->getClient();
		$read = static fn(array $path): mixed => json_decode(
			(string)$client->rawCommand('JSON.GET', $key, Handler::jsonPath($path)),
			true)[0] ?? null;
		
		return Handler::jsonPath(['form', $classKey]) === '$["form"]["~__class"]'
			&& $read(['form', $classKey]) === 'own'
			&& $read(['form', '~' . $classKey]) === 'escaped'
			&& $read(['form', 'x']) === 1;
	}
	
	/**
	 * A string as a leaf's payload
	 */
	protected function stringPayload(
		string $value,
	): string
	{
		return base64_encode(serialize($value));
	}
	
	/**
	 * A map in the shape of a leaf, as a visitor sends it in a form field:
	 * taken for a leaf it would read as the note
	 */
	protected function leafShaped(
		string $note,
	): array
	{
		return [
			Handler::KEY_SERIALIZED => $this->stringPayload($note),
		];
	}
	
	/**
	 * A map in the shape of a stored Url, as a visitor sends it in a form
	 * field: taken for an object it would read as a Url
	 */
	protected function classShaped(
		string $note,
	): array
	{
		return [
			self::KEY_CLASS => Url::class,
			'components' => [$note],
			'locale' => null,
			'relative' => false,
		];
	}
	
	/**
	 * A request array with both shapes three levels down
	 */
	protected function deep(
		string $note,
	): array
	{
		return [
			'email' => 'x',
			'a' => [
				'b' => [
					'c' => $this->leafShaped($note),
					'd' => $this->classShaped($note),
				],
			],
		];
	}
	
	/**
	 * Whether every read of the path gives the expected value: get(), both
	 * forms of getMany(), all(), getLocked(), the value update() hands its
	 * updater and the value after its write-back, a Node's get(), iteration
	 * and JSON form
	 */
	protected function readsBack(
		Handler $session,
		array $path,
		array $expected,
	): bool
	{
		$all = $session->all();
		foreach($path as $segment)
		{
			$all = $all[$segment] ?? null;
		}
		
		$locked = $session->getLocked($path);
		$session->releaseLock($path);
		
		$updated = null;
		$session->update($path, static function(mixed $value) use (&$updated): mixed
		{
			$updated = $value;
			
			return $value;
		});
		
		$node = $session->node($path);
		$name = implode('.', $path);
		$reads = [
			$session->get($path),
			$session->getMany([$path])[$name] ?? null,
			$session->getMany([$path, ['missing']])[$name] ?? null,
			$all,
			$locked,
			$updated,
			$node->get(),
			iterator_to_array($node),
			json_decode(json_encode($node, JSON_THROW_ON_ERROR), true),
		];
		
		foreach($reads as $read)
		{
			if($read !== $expected)
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * A handler bound to an id (a fresh one by default), its config with
	 * the given entries added
	 */
	protected function handler(
		?string $sessionId = null,
		array $config = [],
	): Handler
	{
		$handler = new Handler(
			$this->connection,
			new Connection($this->connectionConfig),
			self::PREFIX,
			new ArrayObject($config + [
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
	 * A session service, its session config with the given entries added,
	 * whose cookies are recorded instead of sent; bindJson() starts the
	 * json store on a given id the way startJson() does for an id from the
	 * request's cookie (on the CLI start() never takes the json branch)
	 */
	protected function service(
		array $config = [],
	): SessionService
	{
		$service = new class(new ArrayObject([
			'cookies' => ['prefix' => null],
			'session' => $config + [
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
