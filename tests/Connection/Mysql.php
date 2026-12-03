<?php
declare(strict_types=1);

namespace Tests\Connection;

use Ovos\ArrayObject;
use Ovos\Connection\Mysql as Subject;
use Ovos\Connections;
use Ovos\Exception\InvalidException\InvalidConfigException;
use Ovos\Test;
use PDO;

use function str_contains;
use function str_ends_with;

/**
 * Mysql
 *
 * The connection's character set: utf8mb4 unless the config names another
 * (`utf8`, utf8mb3 to MySQL, keeps the 3-byte connection), and a configured
 * name never reaches the DSN unless it is a plain name
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Mysql extends Test
{
	/**
	 * RULE: without `charset` the DSN asks for utf8mb4, and a 4-byte character
	 * travels as one character and matches itself in a LIKE
	 */
	public function withoutACharsetTheConnectionIsUtf8mb4(): bool
	{
		$connection = $this->connection(null);
		$client = $connection->getClient();
		if($client instanceof PDO === false
			|| str_contains($connection->dsn(), ';charset=utf8mb4') === false)
		{
			return false;
		}
		
		$statement = $client->prepare('SELECT @@character_set_client AS cs, CHAR_LENGTH(?) AS n, ? LIKE ? AS m');
		$statement->execute([
			"a\u{1F642}b",
			"a\u{1F642}b",
			"%\u{1F642}%",
		]);
		$row = $statement->fetch(PDO::FETCH_ASSOC);
		
		return $row['cs'] === 'utf8mb4'
			&& (int)$row['n'] === 3
			&& (int)$row['m'] === 1;
	}
	
	/**
	 * RULE: `charset: utf8` keeps the 3-byte connection: the DSN asks for
	 * utf8 and the server talks utf8mb3
	 */
	public function aConfiguredUtf8KeepsTheThreeByteConnection(): bool
	{
		$connection = $this->connection('utf8');
		$dsn = $connection->dsn();
		$client = $connection->getClient();
		if(str_contains($dsn, ';charset=utf8;') === false
			&& str_ends_with($dsn, ';charset=utf8') === false)
		{
			return false;
		}
		
		return $client instanceof PDO
			&& $client->query('SELECT @@character_set_client')->fetchColumn() === 'utf8mb3';
	}
	
	/**
	 * RULE: a `charset` that is no plain name throws before any connect,
	 * from getClient() as well, and is never put into the DSN
	 */
	public function aCharsetThatIsNoPlainNameIsRefused(): bool
	{
		foreach(['utf8;host=evil', "utf8mb4\n", 'utf8 ', 'UTF8', ''] as $charset)
		{
			$connection = $this->connection($charset);
			foreach([
				static fn(): string => $connection->dsn(),
				static fn(): mixed => $connection->getClient(),
			] as $call)
			{
				try
				{
					$call();
					
					return false;
				}
				catch(InvalidConfigException)
				{
					// refused: the expected outcome
				}
			}
			
			if($connection->isConnected())
			{
				return false;
			}
		}
		
		return true;
	}
	
	/**
	 * A connection on the suite's MySQL config with $charset in place of its
	 * own (null: none configured), its DSN readable
	 */
	protected function connection(
		?string $charset,
	): Subject
	{
		$config = new ArrayObject($this->container
			->getClass(Connections::class)
			->get('mysql')
			->getConfig()
			->getArrayCopy());
		if($config->offsetExists('charset'))
		{
			$config->offsetUnset('charset');
		}
		
		if($charset !== null)
		{
			$config->charset = $charset;
		}
		
		return new class($config) extends Subject
		{
			public function dsn(): string
			{
				return $this->getDsn();
			}
		};
	}
}
