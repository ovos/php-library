<?php
declare(strict_types=1);

namespace Tests\Store\Mysql;

use Ovos\Connections;
use Ovos\Store\Mysql\Query\Fragment;
use Ovos\Store\Mysql\Query\Like as BaseLike;
use Ovos\Store\Mysql\QueryBuilder;
use Ovos\Test;
use PDO;

use function array_filter;
use function explode;
use function implode;
use function in_array;
use function str_contains;

/**
 * Like
 *
 * @author Marcin Gil <mg@ovos.at>
 */
class Like extends Test
{
	/**
	 * Values a LIKE literal must carry through unchanged in meaning:
	 * value => a subject the contains() pattern must NOT match
	 */
	protected const array VALUES = [
		'50%' => '500',
		'a_b' => 'axb',
		'a|b' => 'ab',
		'a||%' => 'a|x',
		'a\\b' => 'ab',
		'a\\%' => 'a\\x',
		'ab\\' => 'ab',
		'\\' => '/',
		"it's \"q\"" => 'its q',
		'zażółć_%' => 'zażółćxx',
		'日本_語' => '日本x語',
		'🙂_' => '🙂x',
		'a🙂%' => 'a🙂x',
	];
	
	/**
	 * RULE: escape() prefixes `|`, `%` and `_` with `|` and leaves every other
	 * byte, a backslash and quotes included, as it is
	 */
	public function escape(): bool
	{
		return BaseLike::escape('') === ''
			&& BaseLike::escape('plain') === 'plain'
			&& BaseLike::escape('50%') === '50|%'
			&& BaseLike::escape('a_b') === 'a|_b'
			&& BaseLike::escape('a|b') === 'a||b'
			&& BaseLike::escape('||%_') === '|||||%|_'
			&& BaseLike::escape('a\\b') === 'a\\b'
			&& BaseLike::escape('ab\\') === 'ab\\'
			&& BaseLike::escape("it's \"q\"") === "it's \"q\""
			&& BaseLike::escape('zażółć_%') === 'zażółć|_|%'
			&& BaseLike::escape('日本_語') === '日本|_語'
			&& BaseLike::escape('🙂_%|') === '🙂|_|%||'
			&& BaseLike::ESCAPE_CLAUSE === "ESCAPE '|'";
	}
	
	/**
	 * RULE: contains(), startsWith() and endsWith() bind one escaped pattern and
	 * name the escape character in the SQL
	 */
	public function fragments(): bool
	{
		$contains = Fragment::contains('t.name', 'a|%_\\');
		$startsWith = Fragment::startsWith('t.name', "it's");
		$endsWith = Fragment::endsWith('t.name', '日本_');
		
		return $contains->sql === "t.name LIKE ? ESCAPE '|'"
			&& $contains->values === ['%a|||%|_\\%']
			&& $startsWith->sql === "t.name LIKE ? ESCAPE '|'"
			&& $startsWith->values === ["it's%"]
			&& $endsWith->sql === "t.name LIKE ? ESCAPE '|'"
			&& $endsWith->values === ['%日本|_'];
	}
	
	/**
	 * RULE: an empty value gives the pattern that matches every non-NULL value
	 */
	public function emptyValue(): bool
	{
		return Fragment::contains('name', '')->values === ['%%']
			&& Fragment::startsWith('name', '')->values === ['%']
			&& Fragment::endsWith('name', '')->values === ['%'];
	}
	
	/**
	 * RULE: not() wraps the SQL in NOT (...) and keeps the values
	 */
	public function not(): bool
	{
		$fragment = Fragment::not(Fragment::contains('name', '5%'));
		
		return $fragment->sql === "NOT (name LIKE ? ESCAPE '|')"
			&& $fragment->values === ['%5|%%'];
	}
	
	/**
	 * RULE: the fragments go into where() like any other, values in SQL order
	 */
	public function inQuery(): bool
	{
		$query = (new QueryBuilder('tests'))->select('id')
			->where(new Fragment('active = ?', 1))
			->andWhere(Fragment::startsWith('name', 'a_'))
			->orWhere(Fragment::not(Fragment::endsWith('name', '%')));
		
		return $query->getValues() === [1, 'a|_%', '%|%']
			&& str_contains($query->getSql(), "AND name LIKE ? ESCAPE '|'")
			&& str_contains($query->getSql(), "OR NOT (name LIKE ? ESCAPE '|')");
	}
	
	/**
	 * RULE: on the server, with NO_BACKSLASH_ESCAPES off and on, each value
	 * matches itself through contains(), startsWith(), endsWith() and their
	 * not(), and never matches its near miss. Expressions only: no table is read
	 * or written; the session's sql_mode and character set are set back
	 * afterwards.
	 */
	public function server(): bool
	{
		$pdo = $this->container
			->getClass(Connections::class)
			->get('mysql')
			->requireClient();
		$mode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
		$modes = array_filter(explode(',', $mode), fn(string $flag): bool => $flag !== '' && $flag !== 'NO_BACKSLASH_ESCAPES');
		[$charset, $collation] = $pdo->query('SELECT @@character_set_client, @@collation_connection')->fetch(PDO::FETCH_NUM);
		$restore = 'SET NAMES ' . $pdo->quote((string)$charset) . ' COLLATE ' . $pdo->quote((string)$collation);
		
		try
		{
			// four-byte values need utf8mb4 on the connection
			$pdo->exec('SET NAMES utf8mb4');
			foreach([implode(',', $modes), implode(',', [...$modes, 'NO_BACKSLASH_ESCAPES'])] as $tried)
			{
				$pdo->prepare('SET SESSION sql_mode = ?')->execute([$tried]);
				$backslashes = in_array('NO_BACKSLASH_ESCAPES', explode(',', (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn()), true);
				if($backslashes !== str_contains($tried, 'NO_BACKSLASH_ESCAPES'))
				{
					return false;
				}
				
				foreach(self::VALUES as $value => $miss)
				{
					$checks = [
						[Fragment::contains('?', $value), 'x' . $value . 'y', true],
						[Fragment::contains('?', $value), $miss, false],
						[Fragment::startsWith('?', $value), $value . 'y', true],
						[Fragment::startsWith('?', $value), 'x' . $value, false],
						[Fragment::endsWith('?', $value), 'x' . $value, true],
						[Fragment::endsWith('?', $value), $value . 'y', false],
						[Fragment::not(Fragment::contains('?', $value)), $miss, true],
						[Fragment::not(Fragment::contains('?', $value)), $value, false],
					];
					foreach($checks as [$fragment, $subject, $expected])
					{
						$statement = $pdo->prepare('SELECT ' . $fragment->sql);
						$statement->execute([$subject, ...$fragment->values]);
						if((int)$statement->fetchColumn() !== ($expected ? 1 : 0))
						{
							return false;
						}
					}
				}
			}
		}
		finally
		{
			$pdo->prepare('SET SESSION sql_mode = ?')->execute([$mode]);
			$pdo->exec($restore);
		}
		
		return (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn() === $mode
			&& $pdo->query('SELECT @@collation_connection')->fetchColumn() === $collation;
	}
}
