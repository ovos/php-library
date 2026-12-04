<?php
declare(strict_types=1);

namespace Tests\Service;

use Ovos\ArrayObject;
use Ovos\Connection\Redis as Connection;
use Ovos\Container\Inject;
use Ovos\Exception\MissingException\MissingConfigException;
use Ovos\Service\Session as SessionService;
use Ovos\Session\Handler\RedisJson as Handler;
use Ovos\Session\Index;
use Ovos\Test;
use Ovos\Test\Exception\SkipException;
use Ovos\Test\Internal;
use Ovos\Test\Parallel;
use Override;
use Redis as RedisClient;
use RedisException;
use ReflectionMethod;
use SensitiveParameter;
use Throwable;

use function array_chunk;
use function array_fill_keys;
use function array_key_exists;
use function base64_encode;
use function bin2hex;
use function count;
use function escapeshellarg;
use function in_array;
use function ini_get;
use function ini_set;
use function random_bytes;
use function rawurlencode;
use function sort;
use function sprintf;
use function usleep;

use const DIRECTORY_SEPARATOR;

/**
 * SessionFlush - Session::flush() deletes the sessions and nothing else in
 * the database: the json handler's keys by its prefix, the phpredis save
 * handler's keys by the prefix of each save path entry
 */
class SessionFlush extends Test
{
	/**
	 * Every key the tests write starts with it; the tests that write
	 * through the json handler keep a fixed prefix below it, because each
	 * prefix loads a function library of its own
	 */
	public const string PREFIX = 'tests:flush';
	
	/**
	 * How many sessions the tests of a long scan write
	 */
	protected const int MANY = 3000;
	
	/**
	 * How long a held phpredis session stays open
	 * Unit: milliseconds
	 */
	protected const int HOLD_MS = 3000;
	
	#[Inject('config')]
	protected ArrayObject $config;
	
	/**
	 * The configured test database; the tests use the next ones as well
	 */
	protected int $database = 0;
	
	/**
	 * Whether the server has the RedisJSON module the json handler needs
	 */
	protected bool $json = false;
	
	/**
	 * A connection per database, made on first use
	 *
	 * @var array<int, Connection>
	 */
	protected array $connections = [];
	
	/**
	 * A random part of the prefixes of one test, so that a test meets no
	 * key of another
	 */
	protected string $tag = '';
	
	/**
	 * The keys deleted after each test, as SCAN patterns by database
	 *
	 * @var list<array{0: int, 1: string}>
	 */
	protected array $leftovers = [];
	
	/**
	 * @var Handler[]
	 */
	protected array $handlers = [];
	
	/**
	 * @var Index[]
	 */
	protected array $indexes = [];
	
	/**
	 * The save handler and save path before each test, put back afterwards:
	 * a service under the php handler applies its ini block to this process
	 *
	 * @var array<string, string|false>
	 */
	protected array $saved = [];
	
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
		
		$this->database = (int)($connectionConfig->database ?? 0);
		
		$connection = new Connection($this->connectionConfig($this->database));
		if($connection->connect() === false)
		{
			$this->setDisabled(true,
				'redis is not available.');
			
			return;
		}
		
		$this->connections[$this->database] = $connection;
		
		try
		{
			$client = $connection->getClient();
			$this->json = $client->rawCommand('JSON.SET',
				self::PREFIX . ':probe', '$', '{}') !== false;
			$client->del(self::PREFIX . ':probe');
		}
		catch(RedisException)
		{
			$this->json = false;
		}
	}
	
	#[Internal]
	#[Override]
	public function prepare(): void
	{
		$this->tag = bin2hex(random_bytes(6));
		
		foreach(['session.save_handler', 'session.save_path'] as $directive)
		{
			$this->saved[$directive] = ini_get($directive);
		}
	}
	
	#[Internal]
	#[Override]
	public function finalize(): void
	{
		foreach($this->handlers as $handler)
		{
			$handler->close();
		}
		$this->handlers = [];
		
		foreach($this->indexes as $index)
		{
			$index->drop();
		}
		$this->indexes = [];
		
		foreach($this->leftovers as [$database, $pattern])
		{
			foreach(array_chunk($this->keys($database, $pattern), 500) as $keys)
			{
				$this->client($database)->unlink($keys);
			}
		}
		$this->leftovers = [];
		
		foreach($this->saved as $directive => $value)
		{
			if($value !== false)
			{
				ini_set($directive, $value);
			}
		}
	}
	
	/**
	 * RULE: under json, flush() deletes every kind of key the handler keeps
	 * under its prefix - a document, a held value lock, the retired marks of
	 * a destroyed and of a renamed id, the activity sorted set - and answers
	 * true.
	 * Falsify: send no UNLINK - every key stays.
	 */
	public function aJsonFlushDeletesEveryKeyOfItsSessions(): bool
	{
		$this->requireJson();
		
		$prefix = self::PREFIX . ':json';
		$this->leftover($this->database, $prefix . ':*');
		
		$kept = $this->handler($prefix);
		$kept->set(['basket'], ['products' => [1]]);
		$kept->getLocked(['basket']);
		
		$ended = $this->handler($prefix);
		$ended->set(['v'], 1);
		$ended->destroy();
		
		$moved = $this->handler($prefix);
		$moved->set(['v'], 1);
		$oldId = $moved->getSessionId();
		$moved->rename(bin2hex(random_bytes(16)));
		
		// the key kinds of the documented layout, each there before the flush
		$keys = [
			$prefix . ':' . $kept->getSessionId(),
			$prefix . ':' . $kept->getSessionId() . ':basket:lock',
			$prefix . ':' . $ended->getSessionId() . ':retired',
			$prefix . ':' . $oldId . ':retired',
			$prefix . ':' . $moved->getSessionId(),
			$prefix . ':activity',
		];
		foreach($keys as $key)
		{
			if($this->exists($this->database, $key) === false)
			{
				return false;
			}
		}
		
		$flushed = $this->jsonService($prefix, $this->database)->flush();
		
		return $flushed === true
			&& $this->keys($this->database, $prefix . ':*') === [];
	}
	
	/**
	 * RULE: under json, flush() leaves every key outside "<prefix>:" alone:
	 * a key under another prefix, a key whose name only starts with the
	 * same letters ("<prefix>2:..."), the bare prefix, and the same key in
	 * another database.
	 * Falsify: delete with FLUSHDB, or with a pattern without the colon -
	 * the neighbours go too.
	 */
	public function aJsonFlushLeavesEveryOtherKeyAlone(): bool
	{
		$prefix = self::PREFIX . ':' . $this->tag;
		$other = $this->otherDatabase(1);
		$this->leftover($this->database, self::PREFIX . ':*' . $this->tag . '*');
		$this->leftover($other, self::PREFIX . ':*' . $this->tag . '*');
		
		$sessionId = bin2hex(random_bytes(16));
		$own = [
			$prefix . ':' . $sessionId,
			$prefix . ':activity',
		];
		$neighbours = [
			self::PREFIX . ':other' . $this->tag . ':' . $sessionId,
			$prefix . '2:' . $sessionId,
			$prefix,
		];
		$this->client($this->database)->mSet(array_fill_keys([...$own, ...$neighbours], '1'));
		$this->client($other)->set($prefix . ':' . $sessionId, '1');
		
		$flushed = $this->jsonService($prefix, $this->database)->flush();
		
		foreach($neighbours as $key)
		{
			if($this->exists($this->database, $key) === false)
			{
				return false;
			}
		}
		
		return $flushed === true
			&& $this->keys($this->database, $prefix . ':*') === []
			&& $this->exists($other, $prefix . ':' . $sessionId) === true;
	}
	
	/**
	 * RULE: a glob character in the json prefix matches only itself: the
	 * keys under "fl[u]sh*" go, the keys under "flush*" and "flushed", which
	 * the unescaped pattern would match, stay.
	 * Falsify: build the pattern from the prefix without escaping it - the
	 * own keys stay and the neighbours go.
	 */
	public function aGlobCharacterInTheJsonPrefixMatchesOnlyItself(): bool
	{
		$this->requireJson();
		
		$prefix = self::PREFIX . ':fl[u]sh*' . $this->tag;
		$this->leftover($this->database, self::PREFIX . ':*' . $this->tag . '*');
		
		// the documented key names: a prefix with "[" loads no function library
		$sessionId = bin2hex(random_bytes(16));
		$client = $this->client($this->database);
		$client->rawCommand('JSON.SET', $prefix . ':' . $sessionId, '$', '{"v":1}');
		$client->set($prefix . ':' . $sessionId . ':retired', '1');
		$client->zAdd($prefix . ':activity', 1, $sessionId);
		
		$neighbours = [
			self::PREFIX . ':flush*' . $this->tag . ':' . $sessionId,
			self::PREFIX . ':flushed' . $this->tag . ':' . $sessionId,
		];
		$client->mSet(array_fill_keys($neighbours, '1'));
		
		$flushed = $this->jsonService($prefix, $this->database)->flush();
		
		return $flushed === true
			&& $this->exists($this->database, $prefix . ':' . $sessionId) === false
			&& $this->exists($this->database, $prefix . ':' . $sessionId . ':retired') === false
			&& $this->exists($this->database, $prefix . ':activity') === false
			&& $this->exists($this->database, $neighbours[0]) === true
			&& $this->exists($this->database, $neighbours[1]) === true;
	}
	
	/**
	 * RULE: the session search index stays after a flush, with no document
	 * left in it: the index is no key, and a deleted document leaves the
	 * index.
	 * Falsify: drop the index in flush() - the index is gone.
	 */
	public function theSearchIndexStaysWithNoDocumentLeft(): bool
	{
		$this->requireJson();
		
		$client = $this->client(0);
		$client->clearLastError();
		$client->rawCommand('FT._LIST');
		if($client->getLastError() !== null)
		{
			$client->clearLastError();
			
			throw new SkipException('the RediSearch module is not available');
		}
		
		// RediSearch indexes database 0 only
		$prefix = self::PREFIX . ':index';
		$this->leftover(0, $prefix . ':*');
		
		$session = $this->handler($prefix, 0, [
			'enabled' => true,
			'fields' => [
				'created' => [
					'path' => '__meta.created',
					'type' => 'numeric',
				],
			],
		]);
		
		$index = $session->index();
		$this->indexes[] = $index;
		$index->ensure();
		$session->set(['v'], 1);
		if($this->waitForCount($index, 1) === false)
		{
			return false;
		}
		
		$flushed = $this->jsonService($prefix, 0)->flush();
		
		return $flushed === true
			&& $index->exists() === true
			&& $this->waitForCount($index, 0) === true;
	}
	
	/**
	 * RULE: under php, flush() deletes the sessions the phpredis save
	 * handler wrote with the save path
	 * "...?database=2&timeout=2&prefix=SIMULATOR_SESSION:" (a TCP server in
	 * place of the socket), in database 2 only: "SIMULATOR_SESSIONS:...",
	 * another prefix in database 2 and the same prefix in another database
	 * stay. Only where TESTS[EXCLUSIVE_SERVERS] allows it: the prefix is a
	 * real one.
	 * Falsify: select the database 0 instead of the save path's - the
	 * sessions stay and the key in the other database goes.
	 */
	public function theExampleSavePathClearsWhatPhpredisWrote(): bool
	{
		$this->requireExclusiveServer('writes a real session prefix');
		
		$config = $this->connectionConfig(2);
		$savePath = sprintf('tcp://%s:%d?database=2&timeout=2&prefix=SIMULATOR_SESSION:',
			$config->host,
			(int)($config->port ?? 6379),
		);
		$other = $this->database !== 2
			? $this->database
			: 3;
		$this->leftover(2, 'SIMULATOR_SESSION*');
		$this->leftover(2, self::PREFIX . ':*' . $this->tag . '*');
		$this->leftover($other, 'SIMULATOR_SESSION:*' . $this->tag);
		
		$sessionIds = [];
		for($i = 0; $i < 3; $i++)
		{
			$sessionIds[] = bin2hex(random_bytes(16));
		}
		$this->writeSessions($savePath, $sessionIds);
		
		// the key names phpredis wrote: the prefix as written, the id right after it
		foreach($sessionIds as $sessionId)
		{
			if($this->exists(2, 'SIMULATOR_SESSION:' . $sessionId) === false)
			{
				return false;
			}
		}
		
		$client = $this->client(2);
		$client->set('SIMULATOR_SESSIONS:' . $this->tag, '1');
		$client->set(self::PREFIX . ':' . $this->tag, '1');
		$this->client($other)->set('SIMULATOR_SESSION:' . $this->tag, '1');
		
		$flushed = $this->savePathService($savePath)->flush();
		
		return $flushed === true
			&& $this->keys(2, 'SIMULATOR_SESSION:*') === []
			&& $this->exists(2, 'SIMULATOR_SESSIONS:' . $this->tag) === true
			&& $this->exists(2, self::PREFIX . ':' . $this->tag) === true
			&& $this->exists($other, 'SIMULATOR_SESSION:' . $this->tag) === true;
	}
	
	/**
	 * RULE: a save path without a prefix clears the keys phpredis writes
	 * then, "PHPREDIS_SESSION:<id>". Only where TESTS[EXCLUSIVE_SERVERS]
	 * allows it: the prefix is everyone's default.
	 * Falsify: take "PHPREDIS_SESSION" without the colon as the default -
	 * "PHPREDIS_SESSIONS:..." goes too.
	 */
	public function theDefaultPrefixClearsWhatPhpredisWrote(): bool
	{
		$this->requireExclusiveServer('writes a real session prefix');
		
		$database = $this->otherDatabase(2);
		$config = $this->connectionConfig($database);
		$savePath = sprintf('tcp://%s:%d?database=%d&timeout=2',
			$config->host,
			(int)($config->port ?? 6379),
			$database,
		);
		$this->leftover($database, 'PHPREDIS_SESSION*');
		
		$sessionId = bin2hex(random_bytes(16));
		$this->writeSessions($savePath, [$sessionId]);
		if($this->exists($database, 'PHPREDIS_SESSION:' . $sessionId) === false)
		{
			return false;
		}
		
		$this->client($database)->set('PHPREDIS_SESSIONS:' . $this->tag, '1');
		
		$flushed = $this->savePathService($savePath)->flush();
		
		return $flushed === true
			&& $this->keys($database, 'PHPREDIS_SESSION:*') === []
			&& $this->exists($database, 'PHPREDIS_SESSIONS:' . $this->tag) === true;
	}
	
	/**
	 * RULE: an empty save path prefix deletes nothing - its keys would be
	 * bare session ids - and flush() answers false. Only where
	 * TESTS[EXCLUSIVE_SERVERS] allows it: wrong, it empties a database.
	 * Falsify: take an empty prefix as it is - the pattern "*" deletes the
	 * key.
	 */
	public function anEmptyPrefixDeletesNothing(): bool
	{
		$this->requireExclusiveServer('empties a database when it fails');
		
		$database = $this->otherDatabase(2);
		$config = $this->connectionConfig($database);
		$this->leftover($database, self::PREFIX . ':*' . $this->tag . '*');
		
		$key = self::PREFIX . ':empty' . $this->tag;
		$this->client($database)->set($key, '1');
		
		$flushed = $this->savePathService(sprintf('tcp://%s:%d?database=%d&prefix=',
			$config->host,
			(int)($config->port ?? 6379),
			$database,
		))->flush();
		
		return $flushed === false
			&& $this->exists($database, $key) === true;
	}
	
	/**
	 * RULE: the save path prefix counts as phpredis decodes it - a
	 * URL-encoded "*" and ":" are those characters in the key names - and
	 * its "*" matches only itself.
	 * Falsify: take the prefix as it stands in the save path - the sessions
	 * stay; or leave it unescaped - the neighbour goes.
	 */
	public function anEncodedPrefixCountsAsPhpredisDecodesIt(): bool
	{
		$database = $this->otherDatabase(2);
		$prefix = self::PREFIX . ':enc*' . $this->tag . ':';
		$savePath = $this->savePath($database, $prefix);
		$this->leftover($database, self::PREFIX . ':*' . $this->tag . '*');
		
		$sessionIds = [bin2hex(random_bytes(16)), bin2hex(random_bytes(16))];
		$this->writeSessions($savePath, $sessionIds);
		foreach($sessionIds as $sessionId)
		{
			if($this->exists($database, $prefix . $sessionId) === false)
			{
				return false;
			}
		}
		
		$neighbour = self::PREFIX . ':encoded' . $this->tag . ':' . $sessionIds[0];
		$this->client($database)->set($neighbour, '1');
		
		$flushed = $this->savePathService($savePath)->flush();
		
		return $flushed === true
			&& $this->exists($database, $prefix . $sessionIds[0]) === false
			&& $this->exists($database, $prefix . $sessionIds[1]) === false
			&& $this->exists($database, $neighbour) === true;
	}
	
	/**
	 * RULE: a save path that names its server "host:port/" without a scheme
	 * clears what phpredis wrote with it: phpredis reaches the server over
	 * TCP and reads the options after the "?".
	 * Falsify: refuse a host without a scheme - flush() answers false and
	 * the sessions stay.
	 */
	public function aHostAndPortWithoutASchemeClearsWhatPhpredisWrote(): bool
	{
		$database = $this->otherDatabase(2);
		$config = $this->connectionConfig($database);
		$prefix = self::PREFIX . ':bare' . $this->tag . ':';
		$savePath = sprintf('%s:%d/?database=%d&timeout=2&prefix=%s',
			$config->host,
			(int)($config->port ?? 6379),
			$database,
			rawurlencode($prefix),
		);
		$this->leftover($database, self::PREFIX . ':*' . $this->tag . '*');
		
		$sessionId = bin2hex(random_bytes(16));
		$this->writeSessions($savePath, [$sessionId]);
		if($this->exists($database, $prefix . $sessionId) === false)
		{
			return false;
		}
		
		$neighbour = self::PREFIX . ':bared' . $this->tag . ':' . $sessionId;
		$this->client($database)->set($neighbour, '1');
		
		$flushed = $this->savePathService($savePath)->flush();
		
		return $flushed === true
			&& $this->exists($database, $prefix . $sessionId) === false
			&& $this->exists($database, $neighbour) === true;
	}
	
	/**
	 * RULE: the lock key phpredis holds while a request has its session
	 * open, "<prefix><id>_LOCK", goes with the session.
	 * Falsify: accept in isSavePathKey() only a name without "_" after the
	 * prefix - the lock key stays.
	 */
	public function aHeldLockKeyGoesWithItsSession(): bool
	{
		$database = $this->otherDatabase(2);
		$prefix = self::PREFIX . ':lock' . $this->tag . ':';
		$savePath = $this->savePath($database, $prefix);
		$this->leftover($database, self::PREFIX . ':*' . $this->tag . '*');
		
		$sessionId = bin2hex(random_bytes(16));
		$this->writeSessions($savePath, [$sessionId]);
		
		$process = Parallel::spawn($this->writerCommand($savePath, $sessionId, self::HOLD_MS));
		try
		{
			// the lock key is taken when the request starts its session
			$held = false;
			for($i = 0; $i < 50 && $held === false; $i++)
			{
				usleep(100_000);
				$held = $this->exists($database, $prefix . $sessionId . '_LOCK');
			}
			
			if($held === false
				|| $this->exists($database, $prefix . $sessionId) === false)
			{
				return false;
			}
			
			$flushed = $this->savePathService($savePath)->flush();
			
			return $flushed === true
				&& $this->keys($database, self::PREFIX . ':lock' . $this->tag . ':*') === [];
		}
		finally
		{
			Parallel::close($process);
		}
	}
	
	/**
	 * RULE: under php, flush() deletes the keys phpredis writes under the
	 * prefix, "<prefix><id>" and "<prefix><id>_LOCK", and no key whose name
	 * after the prefix holds a ":": the sessions of another project whose
	 * prefix starts with this one ("<prefix>SHOP:<id>" and its lock key)
	 * stay, and so does any other key below the prefix.
	 * Falsify: delete every key the pattern matches in flushSavePathEntry()
	 * - the other project's sessions go.
	 */
	public function aSavePathFlushLeavesALongerPrefixAlone(): bool
	{
		$database = $this->otherDatabase(2);
		$prefix = self::PREFIX . ':nest' . $this->tag . ':';
		$longer = $prefix . 'SHOP:';
		$this->leftover($database, self::PREFIX . ':*' . $this->tag . '*');
		
		$sessionId = bin2hex(random_bytes(16));
		$this->writeSessions($this->savePath($database, $prefix), [$sessionId]);
		$this->writeSessions($this->savePath($database, $longer), [$sessionId]);
		if($this->exists($database, $prefix . $sessionId) === false
			|| $this->exists($database, $longer . $sessionId) === false)
		{
			return false;
		}
		
		$client = $this->client($database);
		$client->set($prefix . $sessionId . '_LOCK', '1');
		$client->set($longer . $sessionId . '_LOCK', '1');
		$client->set($prefix . 'x:y', '1');
		
		$flushed = $this->savePathService($this->savePath($database, $prefix))->flush();
		
		$kept = [
			$longer . $sessionId,
			$longer . $sessionId . '_LOCK',
			$prefix . 'x:y',
		];
		sort($kept);
		
		return $flushed === true
			&& $this->exists($database, $prefix . $sessionId) === false
			&& $this->exists($database, $prefix . $sessionId . '_LOCK') === false
			&& $this->keys($database, $prefix . '*') === $kept;
	}
	
	/**
	 * RULE: every entry of a listed save path is cleared, each in its own
	 * database under its own prefix.
	 * Falsify: clear the first entry only - the sessions of the second stay.
	 */
	public function aListedSavePathClearsEveryEntry(): bool
	{
		$first = $this->otherDatabase(2);
		$second = $this->otherDatabase(3);
		$savePath = $this->savePath($first, self::PREFIX . ':list1' . $this->tag . ':')
			. ', ' . $this->savePath($second, self::PREFIX . ':list2' . $this->tag . ':');
		$this->leftover($first, self::PREFIX . ':*' . $this->tag . '*');
		$this->leftover($second, self::PREFIX . ':*' . $this->tag . '*');
		
		// phpredis picks the entry by the first bytes of the id: "a" and "b"
		// land on different ones
		$sessionIds = [];
		foreach(['a', 'b', 'a', 'b'] as $start)
		{
			$sessionIds[] = $start . bin2hex(random_bytes(15)) . 'f';
		}
		$this->writeSessions($savePath, $sessionIds);
		if($this->keys($first, self::PREFIX . ':list1' . $this->tag . ':*') === []
			|| $this->keys($second, self::PREFIX . ':list2' . $this->tag . ':*') === [])
		{
			return false;
		}
		
		$flushed = $this->savePathService($savePath)->flush();
		
		return $flushed === true
			&& $this->keys($first, self::PREFIX . ':list1' . $this->tag . ':*') === []
			&& $this->keys($second, self::PREFIX . ':list2' . $this->tag . ':*') === [];
	}
	
	/**
	 * RULE: under php with any other save handler (files, or none at all)
	 * there is nothing in Redis to clear: flush() answers false, and needs
	 * no connection block for it.
	 * Falsify: use the connection block whatever the save handler - without
	 * one, it fails.
	 */
	public function anotherSaveHandlerClearsNothing(): bool
	{
		try
		{
			return $this->filesService(null)->flush() === false
				&& $this->service([
					'handler' => SessionService::HANDLER_PHP,
				])->flush() === false;
		}
		catch(Throwable)
		{
			return false;
		}
	}
	
	/**
	 * RULE: under php with another save handler, the database of the
	 * connection block stays as it is. Only where TESTS[EXCLUSIVE_SERVERS]
	 * allows it: wrong, it empties a database.
	 * Falsify: delete with FLUSHDB on the connection block - it answers true
	 * and the key is gone.
	 */
	public function anotherSaveHandlerLeavesTheConnectionDatabase(): bool
	{
		$this->requireExclusiveServer('empties a database when it fails');
		
		$database = $this->otherDatabase(4);
		$this->leftover($database, self::PREFIX . ':*' . $this->tag . '*');
		
		$key = self::PREFIX . ':files' . $this->tag;
		$this->client($database)->set($key, '1');
		
		$connection = $this->connectionConfig($database)->getArrayCopy();
		$none = $this->service([
			'handler' => SessionService::HANDLER_PHP,
			'connection' => $connection,
		]);
		
		return $this->filesService($connection)->flush() === false
			&& $none->flush() === false
			&& $this->exists($database, $key) === true;
	}
	
	/**
	 * RULE: under json, a missing "connection" block throws.
	 * Falsify: answer false instead.
	 */
	public function aJsonFlushWithoutAConnectionThrows(): bool
	{
		try
		{
			$this->service([
				'handler' => SessionService::HANDLER_JSON,
				'prefix' => self::PREFIX . ':' . $this->tag,
			])->flush();
		}
		catch(MissingConfigException $exception)
		{
			return $exception->getMessage() === '"connection" config section is missing.';
		}
		
		return false;
	}
	
	/**
	 * RULE: under php with the phpredis save handler, flush() needs no
	 * "connection" block: the save path names the server.
	 * Falsify: require the connection block whatever the handler - it
	 * throws.
	 */
	public function aSavePathFlushNeedsNoConnection(): bool
	{
		$database = $this->otherDatabase(2);
		$prefix = self::PREFIX . ':noconn' . $this->tag . ':';
		$this->leftover($database, self::PREFIX . ':*' . $this->tag . '*');
		
		$key = $prefix . bin2hex(random_bytes(16));
		$this->client($database)->set($key, '1');
		
		try
		{
			$flushed = $this->savePathService($this->savePath($database, $prefix))->flush();
		}
		catch(MissingConfigException)
		{
			return false;
		}
		
		return $flushed === true
			&& $this->exists($database, $key) === false;
	}
	
	/**
	 * RULE: under json, the scan runs to its end: of a few thousand keys
	 * under the prefix beside as many other keys, none is left.
	 * Falsify: stop after the first batch - most of them stay.
	 */
	public function aJsonFlushWalksTheWholeKeyspace(): bool
	{
		$prefix = self::PREFIX . ':many' . $this->tag;
		$this->leftover($this->database, self::PREFIX . ':*' . $this->tag . '*');
		$this->writeMany($this->database, $prefix . ':', $prefix . '2:');
		
		$flushed = $this->jsonService($prefix, $this->database)->flush();
		
		return $flushed === true
			&& $this->keys($this->database, $prefix . ':*') === []
			&& count($this->keys($this->database, $prefix . '2:*')) === self::MANY;
	}
	
	/**
	 * RULE: under php, the scan runs to its end: of a few thousand keys
	 * under the prefix beside as many other keys, none is left.
	 * Falsify: stop after the first batch - most of them stay.
	 */
	public function aSavePathFlushWalksTheWholeKeyspace(): bool
	{
		$database = $this->otherDatabase(2);
		$prefix = self::PREFIX . ':many' . $this->tag . ':';
		$other = self::PREFIX . ':many' . $this->tag . 'x:';
		$this->leftover($database, self::PREFIX . ':*' . $this->tag . '*');
		$this->writeMany($database, $prefix, $other);
		
		$flushed = $this->savePathService($this->savePath($database, $prefix))->flush();
		
		return $flushed === true
			&& $this->keys($database, self::PREFIX . ':many' . $this->tag . ':*') === []
			&& count($this->keys($database, $other . '*')) === self::MANY;
	}
	
	/**
	 * RULE: a socket is named by unix:///path, unix:/path or a bare /path
	 * and takes no port; "unix://name/..." names a host and is refused, and
	 * so is "///path", which PHP's URL parser does not read; the options of
	 * the example save path are read from it.
	 * Falsify: give the socket the default TCP port - phpredis then takes
	 * the path for a host.
	 */
	public function theSocketFormsNameTheSocket(): bool
	{
		$example = $this->entries('unix:///var/run/redis/redis.sock?database=2&timeout=2&prefix=SIMULATOR_SESSION:');
		$short = $this->entries('unix:/var/run/redis.sock?prefix=A:');
		$bare = $this->entries('/tmp/redis.sock');
		
		return $this->matches($example[0] ?? null, [
				'host' => '/var/run/redis/redis.sock',
				'port' => 0,
				'database' => 2,
				'timeout' => 2.0,
				'prefix' => 'SIMULATOR_SESSION:',
			])
			&& $this->matches($short[0] ?? null, [
				'host' => '/var/run/redis.sock',
				'port' => 0,
				'prefix' => 'A:',
			])
			&& $this->matches($bare[0] ?? null, [
				'host' => '/tmp/redis.sock',
				'port' => 0,
			])
			&& $this->entries('unix://var/run/redis.sock?prefix=A:') === null
			&& $this->entries('///tmp/redis.sock') === null;
	}
	
	/**
	 * RULE: a save path lists its servers separated by commas or
	 * whitespace, each with its own options; a server without a port is
	 * reached on 6379.
	 * Falsify: split at commas only - the entry after the tab is lost in
	 * the one before it.
	 */
	public function aListNamesEveryServer(): bool
	{
		$entries = $this->entries("tcp://10.0.0.1:6380?prefix=A:, tcp://10.0.0.2?database=3&prefix=B:\ttls://h.example:6390?prefix=C:");
		
		return count($entries ?? []) === 3
			&& $this->matches($entries[0], [
				'host' => 'tcp://10.0.0.1',
				'port' => 6380,
				'database' => 0,
				'prefix' => 'A:',
			])
			&& $this->matches($entries[1], [
				'host' => 'tcp://10.0.0.2',
				'port' => 6379,
				'database' => 3,
				'prefix' => 'B:',
			])
			&& $this->matches($entries[2], [
				'host' => 'tls://h.example',
				'port' => 6390,
				'prefix' => 'C:',
			]);
	}
	
	/**
	 * RULE: "auth" reaches Redis::auth() as phpredis reads it - a password,
	 * a user and a password by position or by name, a password alone in a
	 * list - decoded like a query string; without it there is none.
	 * Falsify: hand on only the first element of a list - a user and a
	 * password turn into a password.
	 */
	public function theAuthFormsPassAsPhpredisReadsThem(): bool
	{
		return $this->option('auth=secret', 'auth') === 'secret'
			&& $this->option('auth[]=user&auth[]=pass', 'auth') === ['user', 'pass']
			&& $this->option('auth[user]=user&auth[pass]=pass', 'auth') === ['user' => 'user', 'pass' => 'pass']
			&& $this->option('auth[]=pass', 'auth') === ['pass']
			&& $this->option('auth=p%26ss%3D', 'auth') === 'p&ss='
			&& $this->entries('tcp://h.example:6379?prefix=A:') !== null
			&& $this->option('prefix=A:', 'auth') === null;
	}
	
	/**
	 * RULE: every parameter that holds a save path, one of its entries or
	 * the options read from it - a password among them - is sensitive: a
	 * stack trace shows it as such, never its text. The other parameters are
	 * not.
	 * Falsify: drop #[\SensitiveParameter] from savePathEntry().
	 */
	public function theSavePathsPasswordStaysOutOfTraces(): bool
	{
		$sensitive = [
			'savePathEntries' => ['savePath'],
			'savePathEntry' => ['item'],
			'savePathAddress' => ['base', 'item'],
			'flushSavePathEntry' => ['entry'],
		];
		
		foreach($sensitive as $method => $names)
		{
			$parameters = (new ReflectionMethod(SessionService::class, $method))
				->getParameters();
			foreach($parameters as $parameter)
			{
				$marked = $parameter->getAttributes(SensitiveParameter::class) !== [];
				if($marked !== in_array($parameter->getName(), $names, true))
				{
					return false;
				}
			}
		}
		
		return true;
	}
	
	/**
	 * RULE: without "prefix" the prefix is phpredis's own,
	 * "PHPREDIS_SESSION:", and the database is 0; an empty prefix, or one
	 * that is a list, makes the whole save path unusable, so nothing is
	 * deleted.
	 * Falsify: take a missing and an empty prefix alike - an empty one
	 * then reads as the default.
	 */
	public function theDefaultPrefixIsPhpredisOwn(): bool
	{
		return $this->matches($this->entries('tcp://h.example:6379?timeout=2')[0] ?? null, [
				'prefix' => 'PHPREDIS_SESSION:',
				'database' => 0,
			])
			&& $this->matches($this->entries('tcp://h.example:6379')[0] ?? null, [
				'prefix' => 'PHPREDIS_SESSION:',
				'database' => 0,
			])
			&& $this->entries('tcp://h.example:6379?prefix=') === null
			&& $this->entries('tcp://h.example:6379?prefix[]=A:') === null
			&& $this->entries('tcp://h.example:6379?prefix=A:, tcp://h.example:6380?prefix=') === null;
	}
	
	/**
	 * RULE: the options start at the first "?" and run to the end of the
	 * entry, a later "#" or "?" included, decoded like a query string ("+"
	 * is a space); a "#" before the first "?" leaves the entry without
	 * options, as phpredis reads it.
	 * Falsify: read the options with parse_url() - the prefix ends at "#".
	 */
	public function theOptionsStartAtTheFirstQuestionMark(): bool
	{
		return $this->option('prefix=HASH#C:&database=3', 'prefix') === 'HASH#C:'
			&& $this->option('prefix=HASH#C:&database=3', 'database') === 3
			&& $this->option('prefix=Q?X:', 'prefix') === 'Q?X:'
			&& $this->option('prefix=SP+X%3A', 'prefix') === 'SP X:'
			&& $this->matches($this->entries('tcp://h.example:6379#x?prefix=FRAG:&database=3')[0] ?? null, [
				'host' => 'tcp://h.example',
				'port' => 6379,
				'prefix' => 'PHPREDIS_SESSION:',
				'database' => 0,
			]);
	}
	
	/**
	 * RULE: an entry phpredis reaches no server with - a host without a
	 * scheme in front of options, another scheme, a scheme without a host -
	 * makes the whole save path unusable; an empty save path has no entry.
	 * Falsify: accept any scheme - "redis://" passes.
	 */
	public function formsWithoutAServerAreRefused(): bool
	{
		return $this->entries('127.0.0.1:6379?prefix=A:') === null
			&& $this->entries('redis://h.example:6379?prefix=A:') === null
			&& $this->entries('tcp://?prefix=A:') === null
			&& $this->entries('tcp://h.example:6379?prefix=A:, redis://h.example?prefix=B:') === null
			&& $this->entries('') === [];
	}
	
	/**
	 * RULE: without a scheme an entry names a TCP server as PHP's URL parser
	 * reads it in one piece, the way phpredis does: "host:port" followed by
	 * its end or a "/" (the options after a "?" behind the "/"), and
	 * "//host:port"; "host:port?..." and "host:port#..." read as a scheme
	 * and a path, and a name without a port is no host - all three refused.
	 * Falsify: judge the part before the options alone - "host:port?..."
	 * passes.
	 */
	public function aHostAndPortWithoutASchemeIsATcpServer(): bool
	{
		return $this->matches($this->entries('10.0.0.1:6380')[0] ?? null, [
				'host' => 'tcp://10.0.0.1',
				'port' => 6380,
				'database' => 0,
				'prefix' => 'PHPREDIS_SESSION:',
			])
			&& $this->matches($this->entries('h.example:6380/?database=3&prefix=A:')[0] ?? null, [
				'host' => 'tcp://h.example',
				'port' => 6380,
				'database' => 3,
				'prefix' => 'A:',
			])
			&& $this->matches($this->entries('//h.example:6380?prefix=B:')[0] ?? null, [
				'host' => 'tcp://h.example',
				'port' => 6380,
				'prefix' => 'B:',
			])
			&& $this->entries('10.0.0.1:6380?prefix=A:') === null
			&& $this->entries('10.0.0.1:6380#x') === null
			&& $this->entries('h.example?prefix=A:') === null;
	}
	
	protected function requireJson(): void
	{
		if($this->json === false)
		{
			throw new SkipException('the RedisJSON module is not available');
		}
	}
	
	/**
	 * Skips a test that only a server nobody else uses may take, saying why
	 */
	protected function requireExclusiveServer(
		string $reason,
	): void
	{
		if($this->config->getPath(['tests_options', 'exclusive_servers']) !== true)
		{
			throw new SkipException($reason . ': set TESTS[EXCLUSIVE_SERVERS] = yes'
				. ' in ci/.env, only for a server nobody else uses');
		}
	}
	
	/**
	 * The test connection's config with the given database
	 */
	protected function connectionConfig(
		int $database,
	): ArrayObject
	{
		$connectionConfig = new ArrayObject($this->config
			->getPath(['connections', 'redis'])
			->getArrayCopy());
		$connectionConfig->database = $database;
		
		return $connectionConfig;
	}
	
	protected function client(
		int $database,
	): RedisClient
	{
		$this->connections[$database] ??= new Connection($this->connectionConfig($database));
		
		return $this->connections[$database]->getClient();
	}
	
	/**
	 * A database after the configured one
	 */
	protected function otherDatabase(
		int $step,
	): int
	{
		return ($this->database + $step) % 16;
	}
	
	/**
	 * Keys finalize() deletes
	 */
	protected function leftover(
		int $database,
		string $pattern,
	): void
	{
		$this->leftovers[] = [$database, $pattern];
	}
	
	/**
	 * The keys matching a SCAN pattern, sorted
	 *
	 * @return list<string>
	 */
	protected function keys(
		int $database,
		string $pattern,
	): array
	{
		$client = $this->client($database);
		$found = [];
		$iterator = null;
		do
		{
			$keys = $client->scan($iterator, $pattern, 1000);
			if($keys === false)
			{
				break;
			}
			
			foreach($keys as $key)
			{
				$found[] = $key;
			}
		}
		while($iterator > 0);
		
		sort($found);
		
		return $found;
	}
	
	protected function exists(
		int $database,
		string $key,
	): bool
	{
		return (int)$this->client($database)->exists($key) === 1;
	}
	
	/**
	 * A json handler bound to a fresh id, closed by finalize()
	 */
	protected function handler(
		string $prefix,
		?int $database = null,
		?array $index = null,
	): Handler
	{
		$config = $this->connectionConfig($database ?? $this->database);
		$handler = new Handler(
			new Connection($config),
			new Connection($config),
			$prefix,
			new ArrayObject([
				'lifetime' => 60,
				'lock' => [
					'enabled' => true,
					'lock_ttl_ms' => 3000,
					'wait_attempts' => 3,
				],
			] + ($index !== null ? ['index' => $index] : [])),
		);
		$handler->open(bin2hex(random_bytes(16)));
		
		$this->handlers[] = $handler;
		
		return $handler;
	}
	
	/**
	 * A Session service over the given session config
	 */
	protected function service(
		array $session,
	): SessionService
	{
		return new SessionService(new ArrayObject([
			'cookies' => ['prefix' => null],
			'session' => ['cookie_name' => 'session'] + $session,
		]));
	}
	
	protected function jsonService(
		string $prefix,
		int $database,
	): SessionService
	{
		return $this->service([
			'handler' => SessionService::HANDLER_JSON,
			'prefix' => $prefix,
			'connection' => $this->connectionConfig($database)->getArrayCopy(),
		]);
	}
	
	/**
	 * A service under php with the files save handler, with the given
	 * connection block or none
	 */
	protected function filesService(
		?array $connection,
	): SessionService
	{
		return $this->service([
			'handler' => SessionService::HANDLER_PHP,
			'ini' => [
				'save_handler' => 'files',
			],
		] + ($connection !== null ? ['connection' => $connection] : []));
	}
	
	/**
	 * A service under php with the phpredis save handler and no connection
	 * block
	 */
	protected function savePathService(
		string $savePath,
	): SessionService
	{
		return $this->service([
			'handler' => SessionService::HANDLER_PHP,
			'ini' => [
				'save_handler' => 'redis',
				'save_path' => $savePath,
			],
		]);
	}
	
	/**
	 * A save path to the test server, the prefix URL-encoded
	 */
	protected function savePath(
		int $database,
		string $prefix,
	): string
	{
		$config = $this->connectionConfig($database);
		
		return sprintf('tcp://%s:%d?database=%d&timeout=2&prefix=%s',
			$config->host,
			(int)($config->port ?? 6379),
			$database,
			rawurlencode($prefix),
		);
	}
	
	/**
	 * The command that writes one session through the phpredis save handler
	 * (see SessionFlush/Writer.file.php)
	 */
	protected function writerCommand(
		string $savePath,
		string $sessionId,
		int $holdMs = 0,
	): string
	{
		return sprintf('%s %s %s %s %d',
			$this->config->getPath(['cli', 'executable']) ?? 'php',
			escapeshellarg(__DIR__ . DIRECTORY_SEPARATOR . 'SessionFlush' . DIRECTORY_SEPARATOR . 'Writer.file.php'),
			base64_encode($savePath),
			$sessionId,
			$holdMs,
		);
	}
	
	/**
	 * Writes the sessions one after the other, each in its own process
	 *
	 * @param list<string> $sessionIds
	 */
	protected function writeSessions(
		string $savePath,
		array $sessionIds,
	): void
	{
		foreach($sessionIds as $sessionId)
		{
			Parallel::close(Parallel::spawn($this->writerCommand($savePath, $sessionId)));
		}
	}
	
	/**
	 * MANY keys under the prefix and as many under the other one
	 */
	protected function writeMany(
		int $database,
		string $prefix,
		string $other,
	): void
	{
		$keys = [];
		for($i = 0; $i < self::MANY; $i++)
		{
			$keys[$prefix . $i] = '1';
			$keys[$other . $i] = '1';
		}
		
		foreach(array_chunk($keys, 500, true) as $chunk)
		{
			$this->client($database)->mSet($chunk);
		}
	}
	
	/**
	 * Whether the index counts the given number of documents within two
	 * seconds: it takes in a written or deleted document by itself
	 */
	protected function waitForCount(
		Index $index,
		int $count,
	): bool
	{
		for($i = 0; $i < 40; $i++)
		{
			if($index->count('*') === $count)
			{
				return true;
			}
			
			usleep(50_000);
		}
		
		return false;
	}
	
	/**
	 * The entries Session::savePathEntries() reads from a save path
	 */
	protected function entries(
		string $savePath,
	): ?array
	{
		$parser = new class extends SessionService
		{
			public function __construct()
			{
			}
			
			public function entries(
				string $savePath,
			): ?array
			{
				return $this->savePathEntries($savePath);
			}
		};
		
		return $parser->entries($savePath);
	}
	
	/**
	 * One option of a single-entry save path with the given query
	 */
	protected function option(
		string $query,
		string $option,
	): mixed
	{
		return $this->entries('tcp://h.example:6379?' . $query)[0][$option] ?? null;
	}
	
	/**
	 * Whether the entry holds each of the expected values
	 */
	protected function matches(
		?array $entry,
		array $expected,
	): bool
	{
		if($entry === null)
		{
			return false;
		}
		
		foreach($expected as $key => $value)
		{
			if(array_key_exists($key, $entry) === false
				|| $entry[$key] !== $value)
			{
				return false;
			}
		}
		
		return true;
	}
}
