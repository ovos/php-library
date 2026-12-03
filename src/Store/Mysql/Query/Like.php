<?php
declare(strict_types=1);

namespace Ovos\Store\Mysql\Query;

use function strtr;

/**
 * Like
 *
 * A literal inside a LIKE pattern. The escape character is `|`, named by an
 * explicit ESCAPE clause: a pattern then reads the same whether the server
 * runs with NO_BACKSLASH_ESCAPES or not, and a backslash is an ordinary
 * character in it.
 *
 * The escape works on bytes: right for UTF-8 and every character set in which
 * an ASCII byte is never part of a multi-byte character (not for sjis, cp932,
 * gbk or big5, whose second bytes may be `|` or `_`).
 *
 * @author Marcin Gil <mg@ovos.at>
 */
final class Like
{
	public const string ESCAPE = '|';
	
	/**
	 * The clause written after a pattern built with escape()
	 */
	public const string ESCAPE_CLAUSE = "ESCAPE '" . self::ESCAPE . "'";
	
	/**
	 * $value as a literal for a pattern written with ESCAPE_CLAUSE: `%`, `_` and
	 * the escape character itself lose their meaning
	 */
	public static function escape(
		string $value,
	): string
	{
		return strtr($value, [
			self::ESCAPE => self::ESCAPE . self::ESCAPE,
			'%' => self::ESCAPE . '%',
			'_' => self::ESCAPE . '_',
		]);
	}
}
