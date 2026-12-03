<?php
declare(strict_types=1);

namespace Ovos\Store\Mysql\Query;

use function array_values;

/**
 * SQL with positional bindings
 *
 * @author Marcin Gil <mg@ovos.at>
 */
final class Fragment
{
	public readonly array $values;
	
	public function __construct(
		public readonly string $sql,
		mixed ...$values,
	)
	{
		$this->values = array_values($values);
	}
	
	/**
	 * `$column LIKE '%value%'` with $value a literal: its `%` and `_` match
	 * themselves. An empty $value matches every row whose column is not NULL.
	 *
	 * $column is SQL written by the developer and goes into the query as
	 * given: never pass input there.
	 */
	public static function contains(
		string $column,
		string $value,
	): self
	{
		return self::like($column, '%' . Like::escape($value) . '%');
	}
	
	/**
	 * `$column LIKE 'value%'` with $value a literal; $column as contains() takes it
	 */
	public static function startsWith(
		string $column,
		string $value,
	): self
	{
		return self::like($column, Like::escape($value) . '%');
	}
	
	/**
	 * `$column LIKE '%value'` with $value a literal; $column as contains() takes it
	 */
	public static function endsWith(
		string $column,
		string $value,
	): self
	{
		return self::like($column, '%' . Like::escape($value));
	}
	
	/**
	 * The fragment negated, its values kept: `NOT (sql)`. A row for which
	 * the fragment is NULL stays out either way.
	 */
	public static function not(
		Fragment $fragment,
	): self
	{
		return new self('NOT (' . $fragment->sql . ')', ...$fragment->values);
	}
	
	/**
	 * A LIKE with its escape character named, so the pattern does not depend
	 * on the server's sql_mode
	 */
	protected static function like(
		string $column,
		string $pattern,
	): self
	{
		return new self($column . ' LIKE ? ' . Like::ESCAPE_CLAUSE, $pattern);
	}
}
