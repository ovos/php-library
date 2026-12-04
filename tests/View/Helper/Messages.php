<?php
declare(strict_types=1);

namespace Tests\View\Helper;

use Ovos\ArrayObject;
use Ovos\Connection\Redis as Connection;
use Ovos\Container;
use Ovos\Container\Inject;
use Ovos\Service\Session as SessionService;
use Ovos\Session\Handler\RedisJson as Handler;
use Ovos\Session\Store\Json;
use Ovos\Session\Store\Native;
use Ovos\Test;
use Ovos\Test\Internal;
use Ovos\View\Helper\Messages as MessagesHelper;
use Ovos\View\Helper\Messages\Message;
use Closure;
use DateTime;
use Override;
use RedisException;
use stdClass;
use Throwable;

use function Ovos\container;

use function array_key_exists;
use function base64_encode;
use function bin2hex;
use function error_reporting;
use function get_debug_type;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function random_bytes;
use function restore_error_handler;
use function serialize;
use function set_error_handler;
use function str_contains;
use function unserialize;

use const JSON_THROW_ON_ERROR;

/**
 * The helper with its end-of-request callbacks kept, so a test can end the
 * request
 */
class MessagesUnderTest extends MessagesHelper
{
	/**
	 * @var Closure[]
	 */
	public array $atEnd = [];
	
	#[Override]
	protected function atRequestEnd(
		Closure $callback,
	): void
	{
		$this->atEnd[] = $callback;
	}
	
	public function endRequest(): void
	{
		foreach($this->atEnd as $callback)
		{
			$callback();
		}
	}
}

/**
 * A class whose restoring shows: unserialize() runs its __wakeup, which
 * raises the flag
 */
class MessagesLeafProbe
{
	public static bool $woken = false;
	
	public function __wakeup(): void
	{
		static::$woken = true;
	}
}

/**
 * Messages
 *
 * The flash message helper keeps its messages in the session as maps of
 * their fields and hands out Message objects. A request is a session
 * service bound to the stored data: a json document in redis, or, for the
 * php handler, an array that stands in for $_SESSION and goes through
 * serialize() and unserialize() between requests, as the native session
 * does.
 */
class Messages extends Test
{
	public const string PREFIX = 'tests:sessions:messages';
	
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
	
	/**
	 * The container's session entry before the test, put back by finalize()
	 */
	protected array $entry = [];
	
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
		MessagesLeafProbe::$woken = false;
		$this->entry = $this->containerEntry();
	}
	
	/**
	 * RULE: under the json handler a message added in one request is read
	 * in the next as a Message with the same fields, a change to a message
	 * before a later add included; the document holds each message as a map
	 * of its fields, no serialized leaf.
	 * Falsify: store $this->items as they are in persist().
	 */
	public function aMessageReadsBackInTheNextRequestUnderTheJsonHandler(): bool
	{
		$sessionId = $this->sessionId();
		
		$first = $this->jsonRequest($sessionId);
		$saved = $first->addSuccess('Saved.', 'Done');
		$saved->setIsRaw();
		$first->addError('Wrong.');
		$first->addWarning(null, 'Title only');
		
		$raw = $this->connection->getClient()->rawCommand('JSON.GET',
			self::PREFIX . ':' . $sessionId, '$.messages');
		$stored = is_string($raw) === true
			? json_decode($raw, true, flags: JSON_THROW_ON_ERROR)[0] ?? null
			: null;
		
		$read = $this->jsonRequest($sessionId)->toArray();
		
		return $stored === $this->storedForm()
			&& str_contains((string)$raw, Handler::KEY_SERIALIZED) === false
			&& $this->described($read) === $this->describedForm()
			&& $this->jsonRequest($sessionId)->count() === 0;
	}
	
	/**
	 * RULE: under the php handler a message added in one request is read in
	 * the next as a Message with the same fields; $_SESSION holds each
	 * message as a map of its fields, no object.
	 * Falsify: store $this->items as they are in persist().
	 */
	public function aMessageReadsBackInTheNextRequestUnderThePhpHandler(): bool
	{
		$session = [];
		
		$first = $this->phpRequest($session);
		$saved = $first->addSuccess('Saved.', 'Done');
		$saved->setIsRaw();
		$first->addError('Wrong.');
		$first->addWarning(null, 'Title only');
		$first->endRequest();
		
		$stored = $session['messages'] ?? null;
		
		$next = $this->nextRequest($session);
		$read = $this->phpRequest($next)->toArray();
		
		return $stored === $this->storedForm()
			&& $this->described($read) === $this->describedForm()
			&& ($next['messages'] ?? null) === null;
	}
	
	/**
	 * RULE: under the php handler a change to a message after it was added
	 * (setIsRaw(), setTitle()) reaches the next request: the messages are
	 * stored again when the request ends.
	 * Falsify: leave out the atRequestEnd() call in bind().
	 */
	public function aChangeAfterTheAddReachesTheNextRequestUnderThePhpHandler(): bool
	{
		$session = [];
		
		$first = $this->phpRequest($session);
		$first->addSuccess('<b>Saved.</b>')
			->setIsRaw()
			->setTitle('Done');
		$beforeEnd = $session['messages'] ?? null;
		$first->endRequest();
		
		$next = $this->nextRequest($session);
		$read = $this->phpRequest($next)->toArray();
		
		return ($beforeEnd[0]['raw'] ?? null) === false
			&& ($session['messages'] ?? null) === [[
				'type' => Message::TYPE_SUCCESS,
				'description' => '<b>Saved.</b>',
				'title' => 'Done',
				'raw' => true,
			]]
			&& $this->described($read) === [
				[Message::TYPE_SUCCESS, '<b>Saved.</b>', 'Done', true],
			];
	}
	
	/**
	 * RULE: under the php handler a logout (destroy()) after the helper read
	 * the messages leaves the fresh session without them, also once the
	 * request ends.
	 * Falsify: let persist() write the php handler's messages with set()
	 * instead of into the bound slot.
	 */
	public function aLogoutLeavesTheMessagesOutOfTheFreshSessionUnderThePhpHandler(): bool
	{
		$session = [
			'messages' => [[
				'type' => Message::TYPE_INFO,
				'description' => 'pending',
				'title' => null,
				'raw' => false,
			]],
			'user' => 1,
		];
		
		$service = $this->phpService($session);
		$helper = $this->helper($service);
		$pending = $helper->count();
		$service->destroy();
		$helper->endRequest();
		
		return $pending === 1
			&& $session === [];
	}
	
	/**
	 * RULE: messages added under a namespace read back under it in the next
	 * request, beside the messages without one, under both handlers; the
	 * session holds the namespace's name with a list of maps.
	 * Falsify: leave out the namespace branch in restore().
	 */
	public function namespacedMessagesReadBackUnderBothHandlers(): bool
	{
		$expected = [
			'form' => [[Message::TYPE_ERROR, 'Bad.', null, false]],
			0 => [Message::TYPE_INFO, 'Plain.', null, false],
		];
		$storedForm = [
			'form' => [[
				'type' => Message::TYPE_ERROR,
				'description' => 'Bad.',
				'title' => null,
				'raw' => false,
			]],
			0 => [
				'type' => Message::TYPE_INFO,
				'description' => 'Plain.',
				'title' => null,
				'raw' => false,
			],
		];
		
		$session = [];
		$php = $this->phpRequest($session);
		$php->messages('form')->addError('Bad.');
		$php->messages()->addInfo('Plain.');
		$php->endRequest();
		$next = $this->nextRequest($session);
		$phpRead = $this->phpRequest($next);
		
		$sessionId = $this->sessionId();
		$json = $this->jsonRequest($sessionId);
		$json->messages('form')->addError('Bad.');
		$json->messages()->addInfo('Plain.');
		$jsonRead = $this->jsonRequest($sessionId);
		
		return ($session['messages'] ?? null) === $storedForm
			&& $this->described($phpRead->messages()->getItems()) === $expected
			&& $this->described($phpRead->messages('form')->getItems()) === $expected['form']
			&& $this->described($jsonRead->messages()->getItems()) === $expected
			&& $this->described($jsonRead->messages('form')->getItems()) === $expected['form'];
	}
	
	/**
	 * RULE: under the php handler every shape a session can hold reads
	 * without an error or a warning: Message objects, the array form, a
	 * leaf map, other objects, scalars and maps with a missing or a wrong
	 * field; what is not a message is left out, the rest keeps its order. A
	 * type of the application's own (any string) is kept.
	 * A value that is no list at all reads as no messages.
	 * Falsify: drop the Message branch in message(), its field type checks
	 * (the constructor throws), or the test of the type.
	 */
	public function everyShapeReadsWithoutAnErrorUnderThePhpHandler(): bool
	{
		$session = ['messages' => [
			new Message(Message::TYPE_INFO, 'object'),
			['type' => Message::TYPE_SUCCESS, 'description' => 'array', 'title' => 'T', 'raw' => false],
			$this->leafMap(new MessagesLeafProbe),
			$this->leafMap(new Message(Message::TYPE_ERROR, 'leaf')),
			'text',
			5,
			null,
			true,
			new stdClass,
			new DateTime('2026-07-06'),
			['type' => 5],
			['description' => 'no type'],
			['type' => Message::TYPE_INFO, 'title' => ['x']],
			['type' => Message::TYPE_INFO, 'description' => 7],
			['type' => Message::TYPE_INFO, 'raw' => 'yes'],
			['type' => 'notice', 'description' => 'own type'],
			['type' => Message::TYPE_WARNING, 'description' => 'last'],
		]];
		
		$reads = $this->quietly(function() use ($session): array
		{
			$next = $this->nextRequest($session);
			$scalar = ['messages' => 'text'];
			$single = ['messages' => new Message(Message::TYPE_INFO, 'alone')];
			
			return [
				$this->described($this->phpRequest($next)->getItems()),
				$this->phpRequest($scalar)->count(),
				$this->phpRequest($single)->count(),
			];
		});
		
		return $reads === [
			'value' => [
				[
					[Message::TYPE_INFO, 'object', null, false],
					[Message::TYPE_SUCCESS, 'array', 'T', false],
					['notice', 'own type', null, false],
					[Message::TYPE_WARNING, 'last', null, false],
				],
				0,
				0,
			],
			'warnings' => [],
			'thrown' => null,
		]
			&& MessagesLeafProbe::$woken === false;
	}
	
	/**
	 * RULE: under the json handler every shape a document can hold reads
	 * without an error or a warning: a serialized leaf of a Message is left
	 * out (the handler gives back its map; the helper unserializes nothing);
	 * the array form reads; other leaves, scalars and maps with a missing or
	 * a wrong field are left out; the rest keeps its order, a type of the
	 * application's own included.
	 * Falsify: drop the field type checks in message() (the constructor
	 * throws), or keep an entry message() refuses.
	 */
	public function everyShapeReadsWithoutAnErrorUnderTheJsonHandler(): bool
	{
		$sessionId = $this->sessionId();
		$this->plant($sessionId, ['messages' => [
			$this->leafMap(new Message(Message::TYPE_INFO, 'leaf', 'L')),
			['type' => Message::TYPE_SUCCESS, 'description' => 'array', 'title' => null, 'raw' => true],
			$this->leafMap(new MessagesLeafProbe),
			$this->leafMap(new DateTime('2026-07-06')),
			[Handler::KEY_SERIALIZED => 'not base64 !'],
			'text',
			5,
			null,
			false,
			['type' => 5],
			['description' => 'no type'],
			['type' => Message::TYPE_INFO, 'title' => ['x']],
			['type' => Message::TYPE_INFO, 'description' => 7],
			['type' => Message::TYPE_INFO, 'raw' => 'yes'],
			['type' => 'notice', 'description' => 'own type'],
			['type' => Message::TYPE_WARNING, 'description' => 'last'],
		]]);
		
		$reads = $this->quietly(fn(): array => $this->described(
			$this->jsonRequest($sessionId)->getItems()));
		$woken = MessagesLeafProbe::$woken;
		
		$scalarId = $this->sessionId();
		$this->plant($scalarId, ['messages' => 'text']);
		
		$arrayForm = [Message::TYPE_SUCCESS, 'array', null, true];
		$ownType = ['notice', 'own type', null, false];
		$last = [Message::TYPE_WARNING, 'last', null, false];
		
		return $reads === [
			'value' => [$arrayForm, $ownType, $last],
			'warnings' => [],
			'thrown' => null,
		]
			&& $woken === false
			&& $this->jsonRequest($scalarId)->count() === 0;
	}
	
	/**
	 * The fields of the messages the tests add, as the session holds them
	 */
	protected function storedForm(): array
	{
		return [
			[
				'type' => Message::TYPE_SUCCESS,
				'description' => 'Saved.',
				'title' => 'Done',
				'raw' => true,
			],
			[
				'type' => Message::TYPE_ERROR,
				'description' => 'Wrong.',
				'title' => null,
				'raw' => false,
			],
			[
				'type' => Message::TYPE_WARNING,
				'description' => null,
				'title' => 'Title only',
				'raw' => false,
			],
		];
	}
	
	/**
	 * The same messages as described()
	 */
	protected function describedForm(): array
	{
		return [
			[Message::TYPE_SUCCESS, 'Saved.', 'Done', true],
			[Message::TYPE_ERROR, 'Wrong.', null, false],
			[Message::TYPE_WARNING, null, 'Title only', false],
		];
	}
	
	/**
	 * Each Message as its type, description, title and raw flag, a
	 * namespace as a list of them, anything else as its type's name
	 */
	protected function described(
		array $items,
	): array
	{
		$described = [];
		foreach($items as $key => $item)
		{
			$described[$key] = match(true)
			{
				$item instanceof Message => [
					$item->getType(),
					$item->getDescription(),
					$item->getTitle(),
					$item->isRaw(),
				],
				is_array($item) === true => $this->described($item),
				default => get_debug_type($item),
			};
		}
		
		return $described;
	}
	
	/**
	 * What the reads give, the warnings a caller would see (the ones not
	 * silenced) and the message of anything thrown
	 */
	protected function quietly(
		Closure $reads,
	): array
	{
		$warnings = [];
		set_error_handler(static function(int $code, string $message) use (&$warnings): bool
		{
			if((error_reporting() & $code) !== 0)
			{
				$warnings[] = $message;
			}
			
			return true;
		});
		
		$value = null;
		$thrown = null;
		try
		{
			$value = $reads();
		}
		catch(Throwable $throwable)
		{
			$thrown = $throwable->getMessage();
		}
		finally
		{
			restore_error_handler();
		}
		
		return [
			'value' => $value,
			'warnings' => $warnings,
			'thrown' => $thrown,
		];
	}
	
	/**
	 * An object as a serialized leaf, {"__php_serialized__": "<base64>"}
	 */
	protected function leafMap(
		object $object,
	): array
	{
		return [
			Handler::KEY_SERIALIZED => base64_encode(serialize($object)),
		];
	}
	
	/**
	 * $_SESSION as the next request finds it: the native session stores it
	 * with serialize() and reads it with unserialize()
	 */
	protected function nextRequest(
		array $session,
	): array
	{
		return unserialize(serialize($session));
	}
	
	/**
	 * A request under the php handler: the helper built on phpService()
	 */
	protected function phpRequest(
		array &$session,
	): MessagesUnderTest
	{
		return $this->helper($this->phpService($session));
	}
	
	/**
	 * A session service under the php handler whose native store is bound
	 * to the given array, as it is to $_SESSION
	 */
	protected function phpService(
		array &$session,
	): SessionService
	{
		$service = new class(new ArrayObject([
			'cookies' => ['prefix' => null],
			'session' => [
				'handler' => SessionService::HANDLER_PHP,
				'cookie_name' => 'session',
			],
		])) extends SessionService
		{
			public function bindNative(
				array &$session,
			): void
			{
				$this->store = new Native($session);
				$this->started = true;
			}
		};
		container()->injectObject($service);
		$service->bindNative($session);
		
		return $service;
	}
	
	/**
	 * A request under the json handler on the given id, and the helper
	 * built on it
	 */
	protected function jsonRequest(
		string $sessionId,
	): MessagesUnderTest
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
			public function bindJson(
				string $sessionId,
			): void
			{
				$this->jsonHandler = $this->createJsonHandler();
				$this->jsonHandler->open($sessionId);
				$this->store = new Json($this->jsonHandler);
				$this->started = true;
			}
		};
		container()->injectObject($service);
		$service->bindJson($sessionId);
		$this->services[] = $service;
		
		return $this->helper($service);
	}
	
	/**
	 * The helper of a request whose session is the given service, with no
	 * namespace set, as View::messages() hands it out
	 */
	protected function helper(
		SessionService $service,
	): MessagesUnderTest
	{
		container()->registerValue(SessionService::SYMBOL, $service, overwrite: true);
		
		return (new MessagesUnderTest)->messages();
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
	
	protected function sessionId(): string
	{
		return $this->ids[] = bin2hex(random_bytes(16));
	}
	
	/**
	 * The container's entries for the session service: whether each map
	 * holds one, and what
	 */
	protected function containerEntry(): array
	{
		return Closure::bind(static fn(Container $container): array => [
			'injector' => array_key_exists(SessionService::SYMBOL, $container->injectors)
				? [$container->injectors[SessionService::SYMBOL]]
				: null,
			'resolved' => array_key_exists(SessionService::SYMBOL, $container->resolved)
				? [$container->resolved[SessionService::SYMBOL]]
				: null,
		], null, Container::class)(container());
	}
	
	/**
	 * Puts the container's session entries back as containerEntry() found
	 * them
	 */
	protected function restoreContainerEntry(
		array $entry,
	): void
	{
		Closure::bind(static function(Container $container) use ($entry): void
		{
			unset($container->injectors[SessionService::SYMBOL]);
			unset($container->resolved[SessionService::SYMBOL]);
			if($entry['injector'] !== null)
			{
				$container->injectors[SessionService::SYMBOL] = $entry['injector'][0];
			}
			if($entry['resolved'] !== null)
			{
				$container->resolved[SessionService::SYMBOL] = $entry['resolved'][0];
			}
		}, null, Container::class)(container());
	}
	
	/**
	 * Called by the runner after each test method
	 */
	#[Internal]
	#[Override]
	public function finalize(): void
	{
		$this->restoreContainerEntry($this->entry);
		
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
