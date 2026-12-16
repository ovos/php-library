<?php
declare(strict_types=1);

namespace Ovos\Service\Codesafe;

use Throwable;

use function array_flip;
use function array_merge;
use function array_slice;
use function basename;
use function bin2hex;
use function chmod;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function function_exists;
use function gmdate;
use function hash_equals;
use function hash_hmac;
use function in_array;
use function ini_get;
use function is_array;
use function is_file;
use function is_int;
use function is_link;
use function is_string;
use function json_decode;
use function json_encode;
use function memory_get_usage;
use function opcache_get_status;
use function preg_match;
use function preg_replace;
use function random_bytes;
use function realpath;
use function rename;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function strtoupper;
use function substr;
use function tempnam;
use function time;
use function trim;
use function unlink;
use function usort;

use const DIRECTORY_SEPARATOR;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use const PHP_VERSION;

/**
 * The compiled-script sweep and the ini values of the web's PHP: what
 * OPcache holds under the application's folder, and the nine settings an
 * intruder changes to stay.
 *
 * Two halves, because two PHPs are involved. The web's PHP is the one that
 * compiled the scripts and the one `.user.ini` configures; the command line
 * has an OPcache and ini files of its own. The working copy is asked by the
 * command line alone (Untracked). So the web half, once an hour per pool and
 * after the response, writes a snapshot beside the Shield's record: the ini
 * values and the PHP-named scripts OPcache holds under the working copy,
 * Composer's folder left out. The cron half reads it with the pass: the ini
 * values join the pass's report as `posture.ini`, and the scripts are held
 * against what the repository knows.
 *
 * The snapshot never leaves the server. It is sealed with a key derived from
 * the project's key, so a file another user of the server puts in its place
 * is not believed, and it is read only for the same working copy and for a
 * day. Without one the cron half knows nothing: no `posture.ini`, no finding,
 * never the command line's values.
 *
 * What is reported (`compiled_*`, in a report of its own in `entry` mode,
 * which the ledger never reads as complete): a script the pass lists as
 * untracked, at the pass's tier for its place; a script under a web-reachable
 * folder that the repository ignores, high; a script under such a folder that
 * is neither on disk nor tracked, high. A tracked file and a file under
 * Composer's folder are never reported. Under svn only the first is known.
 *
 * Nothing where OPcache is off or its interface is restricted, and nothing
 * for what ran before PHP was restarted.
 */
class Compiled
{
	public const int VERSION = 1;
	
	/** seconds between two snapshots of a pool */
	public const int INTERVAL = 3600;
	
	/** above this many cached scripts the full list is not asked for: it is built in the request's memory */
	public const int CEILING = 20000;
	
	/** bytes that must be free under memory_limit before the full list is asked for */
	public const int HEADROOM = 33554432;
	
	/** scripts a snapshot keeps, the ones under a web-reachable folder first; the rest are counted */
	public const int MAX_SCRIPTS = 5000;
	
	/** a snapshot older than this says nothing */
	public const int MAX_AGE = 86400;
	
	/** seconds a snapshot's time may lie ahead of the reader's clock */
	public const int SKEW = 300;
	
	/** a snapshot file larger than this is not read */
	public const int MAX_BYTES = 4194304;
	
	/** findings one report carries, the urgent first, then the newest compiled */
	public const int MAX_FINDINGS = 50;
	
	/** the label the snapshot's seal key is derived from the project's key with */
	public const string SEAL = 'codesafe-compiled-v1';
	
	/** the first word of the snapshot's file name, beside the Shield's record */
	public const string FILE = 'compiled';
	
	/** the first word of the file that says which snapshot the cron half has reported */
	public const string SENT = 'compiled-sent';
	
	/** what the read of OPcache ended as: the list was read */
	public const string STATE_READ = 'read';
	
	/** OPcache is off, absent, or its interface is restricted to another path */
	public const string STATE_UNAVAILABLE = 'unavailable';
	
	/** more scripts than CEILING */
	public const string STATE_CROWDED = 'crowded';
	
	/** less memory to spare than HEADROOM */
	public const string STATE_TIGHT = 'tight';
	
	/** a script PHP compiled that the repository does not hold */
	public const string DETECTOR_UNTRACKED = 'compiled_untracked';
	
	/** a script PHP compiled that is neither on disk nor in the repository */
	public const string DETECTOR_VANISHED = 'compiled_vanished';
	
	/** the report's mode: the ledger never reads such a report as the whole tree */
	public const string MODE = 'entry';
	
	/** the ini values kept as text, by the key a report names them with */
	public const array INI_TEXT = [
		'auto_prepend_file' => 'auto_prepend_file',
		'auto_append_file' => 'auto_append_file',
		'user_ini_filename' => 'user_ini.filename',
		'open_basedir' => 'open_basedir',
		'disable_functions' => 'disable_functions',
		'display_errors' => 'display_errors',
	];
	
	/** the ini values kept as yes or no */
	public const array INI_FLAGS = [
		'expose_php' => 'expose_php',
		'allow_url_include' => 'allow_url_include',
		'opcache' => 'opcache.enable',
	];
	
	/** an ini text is cut at this many characters, as the report's reader caps it */
	public const int MAX_INI = 512;
	
	/**
	 * What reads OPcache: `false` for the summary, `true` for the summary
	 * with every script; null where it cannot be read
	 *
	 * @var callable(bool): ?array
	 */
	protected $reader;
	
	public function __construct(
		?callable $reader = null,
	)
	{
		$this->reader = $reader ?? self::opcache(...);
	}
	
	/**
	 * The web half: this PHP's ini values and the PHP-named scripts OPcache
	 * holds under $root, as paths relative to it. A script under $vendor
	 * (Composer's folder) is left out; past MAX_SCRIPTS the ones outside the
	 * web-reachable folders go first and are counted in `cut`. Where OPcache
	 * cannot be read the snapshot holds the ini values and says why
	 *
	 * @param list<string> $web the web-reachable folders (Untracked::webDirs())
	 * @return array{v: int, at: int, root: string, ini: array, opcache: array, compiled: array<string, list<int>>}
	 */
	public function snapshot(
		string $root,
		array $web,
		int $now,
		string $vendor = '',
	): array
	{
		$root = rtrim(str_replace('\\', '/', $root), '/');
		$vendor = rtrim(str_replace('\\', '/', $vendor), '/');
		[$scripts, $state] = $this->scripts();
		$reachable = [];
		$others = [];
		
		foreach($scripts ?? [] as $path => $script)
		{
			$file = str_replace('\\', '/', (string)$path);
			$ours = str_starts_with($file, $root . '/') && preg_match(Untracked::EXECUTABLE, basename($file)) === 1;
			
			// another application's script on a shared server, one of no PHP name, or a package's: not ours to name
			if($ours === false || ($vendor !== '' && str_starts_with($file, $vendor . '/')))
			{
				continue;
			}
			
			$relative = Untracked::cleanPath(substr($file, strlen($root) + 1));
			
			if($relative === null)
			{
				continue;
			}
			
			$script = is_array($script) ? $script : [];
			$times = [(int)($script['last_used_timestamp'] ?? 0), (int)($script['timestamp'] ?? 0)];
			
			if(Untracked::reachable($relative, $web))
			{
				$reachable[$relative] = $times;
			}
			else
			{
				$others[$relative] = $times;
			}
		}
		
		$all = array_merge($reachable, $others);
		
		return [
			'v' => self::VERSION,
			'at' => $now,
			'root' => $root,
			'ini' => self::ini(),
			'opcache' => [
				'state' => $state,
				'scripts' => count($scripts ?? []),
				'cut' => count($all) - count(array_slice($all, 0, self::MAX_SCRIPTS, true)),
			],
			'compiled' => array_slice($all, 0, self::MAX_SCRIPTS, true),
		];
	}
	
	/**
	 * The nine settings as the integrity report names them: six as text,
	 * control characters replaced and cut at MAX_INI, three as yes or no
	 *
	 * @return array<string, string|bool>
	 */
	public static function ini(): array
	{
		$ini = [];
		
		foreach(self::INI_TEXT as $key => $name)
		{
			$value = trim((string)ini_get($name));
			$value = (string)preg_replace('~[\x00-\x1f\x7f]~', '?', $value);
			$ini[$key] = substr($value, 0, self::MAX_INI);
		}
		
		foreach(self::INI_FLAGS as $key => $name)
		{
			$ini[$key] = self::flag((string)ini_get($name));
		}
		
		return $ini;
	}
	
	/** an ini switch as PHP reads it: on, yes, true and a number other than zero are on */
	public static function flag(
		string $value,
	): bool
	{
		$value = strtolower(trim($value));
		
		return in_array($value, ['on', 'yes', 'true'], true) || (int)$value !== 0;
	}
	
	/**
	 * The list as OPcache holds it, path → what it says of the script, or
	 * null with the reason: the summary is asked first, and the full list
	 * only below CEILING scripts and with HEADROOM to spare
	 *
	 * @return array{0: ?array<string, mixed>, 1: string}
	 */
	protected function scripts(): array
	{
		$summary = ($this->reader)(false);
		
		if($summary === null)
		{
			return [null, self::STATE_UNAVAILABLE];
		}
		
		if((int)($summary['opcache_statistics']['num_cached_scripts'] ?? 0) > self::CEILING)
		{
			return [null, self::STATE_CROWDED];
		}
		
		if($this->roomy() === false)
		{
			return [null, self::STATE_TIGHT];
		}
		
		$scripts = ($this->reader)(true)['scripts'] ?? null;
		
		if(is_array($scripts) === false)
		{
			return [null, self::STATE_UNAVAILABLE];
		}
		
		// the list grew past the ceiling between the two answers
		return count($scripts) <= self::CEILING ? [$scripts, self::STATE_READ] : [null, self::STATE_CROWDED];
	}
	
	/**
	 * OPcache's own answer, or null where asking would warn or tell nothing:
	 * no OPcache, switched off, or its interface kept to scripts under
	 * another path (opcache.restrict_api), where PHP answers with a warning
	 * the application's error handler would report
	 */
	protected static function opcache(
		bool $scripts,
	): ?array
	{
		if(function_exists('opcache_get_status') === false || self::flag((string)ini_get('opcache.enable')) === false)
		{
			return null;
		}
		
		$restricted = (string)ini_get('opcache.restrict_api');
		
		if($restricted !== '' && str_starts_with((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), $restricted) === false)
		{
			return null;
		}
		
		$status = @opcache_get_status($scripts);
		
		return is_array($status) ? $status : null;
	}
	
	/** whether HEADROOM is free under memory_limit; a limit of none is room */
	protected function roomy(): bool
	{
		$limit = self::bytes((string)ini_get('memory_limit'));
		
		return $limit <= 0 || $limit - memory_get_usage(true) >= self::HEADROOM;
	}
	
	/** an ini size (`256M`, `1G`, `-1`) in bytes */
	public static function bytes(
		string $value,
	): int
	{
		$value = trim($value);
		$number = (int)$value;
		
		return match(strtoupper(substr($value, -1)))
		{
			'G' => $number * 1073741824,
			'M' => $number * 1048576,
			'K' => $number * 1024,
			default => $number,
		};
	}
	
	/**
	 * A snapshot as its file holds it: the seal's line, then the snapshot as
	 * JSON. The seal is an HMAC under a key derived from the project's key
	 */
	public static function seal(
		array $snapshot,
		string $key,
	): string
	{
		$body = (string)json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
		
		return self::mac($body, $key) . "\n" . $body;
	}
	
	/**
	 * The snapshot a file's content holds, or null: no key, a seal that is
	 * not this project's over these bytes, or a body that is no snapshot of
	 * this version
	 */
	public static function open(
		string $content,
		string $key,
	): ?array
	{
		$parts = explode("\n", $content, 2);
		
		if($key === '' || count($parts) !== 2 || hash_equals(self::mac($parts[1], $key), $parts[0]) === false)
		{
			return null;
		}
		
		$snapshot = json_decode($parts[1], true);
		$whole = is_array($snapshot)
			&& ($snapshot['v'] ?? null) === self::VERSION
			&& is_int($snapshot['at'] ?? null)
			&& is_string($snapshot['root'] ?? null)
			&& is_array($snapshot['ini'] ?? null)
			&& is_array($snapshot['compiled'] ?? null);
			
		return $whole ? $snapshot : null;
	}
	
	/** the mark that says the snapshot taken at $at was reported: the seal's line, then the time */
	public static function sentMark(
		int $at,
		string $key,
	): string
	{
		return self::mac(self::SENT . ':' . $at, $key) . "\n" . $at;
	}
	
	/** the time a mark's content names, or 0: no key, or a seal that is not this project's over that time */
	public static function sentAt(
		string $content,
		string $key,
	): int
	{
		$parts = explode("\n", $content, 2);
		$at = (int)($parts[1] ?? 0);
		$sealed = $key !== '' && $at > 0 && hash_equals(self::mac(self::SENT . ':' . $at, $key), $parts[0]);
		
		return $sealed ? $at : 0;
	}
	
	protected static function mac(
		string $body,
		string $key,
	): string
	{
		$derived = hash_hmac('sha256', self::SEAL, $key, true);
		
		return hash_hmac('sha256', $body, $derived);
	}
	
	/**
	 * Whether a snapshot speaks for this working copy now: taken of the same
	 * folder, no older than MAX_AGE and not dated ahead of the clock
	 */
	public static function fresh(
		array $snapshot,
		string $root,
		int $now,
	): bool
	{
		$root = rtrim(str_replace('\\', '/', $root), '/');
		$at = (int)($snapshot['at'] ?? 0);
		
		return ($snapshot['root'] ?? null) === $root
			&& $at >= $now - self::MAX_AGE
			&& $at <= $now + self::SKEW;
	}
	
	/**
	 * A file's content put in its place whole: written to a new file of its
	 * own in the same folder, readable by its owner alone, then renamed over
	 * the name, so a reader never sees half of it and a link standing at the
	 * name is replaced, not followed. The folder is taken as the system
	 * resolves it, so one named through a link or `..` is written as any other
	 */
	public static function write(
		string $file,
		string $content,
	): bool
	{
		try
		{
			// the folder by the name the system resolves it to, which is the name tempnam() answers its file by:
			// a link, `..` or another letter case in the name given would read as another folder
			$folder = realpath(dirname($file));
			
			if($folder === false)
			{
				return false;
			}
			
			$temp = @tempnam($folder, 'cmp');
			
			if($temp === false || dirname($temp) !== $folder)
			{
				// tempnam() answers a file in the system's temp folder where it cannot write the one asked for
				$temp !== false && @unlink($temp);
				
				return false;
			}
			
			@chmod($temp, 0600);
			// renamed inside the folder the new file is in, whatever a link in the name given names by now
			$written = @file_put_contents($temp, $content) === strlen($content)
				&& @rename($temp, $folder . DIRECTORY_SEPARATOR . basename($file));
			$written || @unlink($temp);
			
			return $written;
		}
		catch(Throwable)
		{
			return false;
		}
	}
	
	/** a file's content, or null: no file, a link, or more than MAX_BYTES */
	public static function read(
		string $file,
	): ?string
	{
		try
		{
			if(is_link($file) || is_file($file) === false || (int)@filesize($file) > self::MAX_BYTES)
			{
				return null;
			}
			
			$content = @file_get_contents($file, false, null, 0, self::MAX_BYTES);
			
			return is_string($content) ? $content : null;
		}
		catch(Throwable)
		{
			return null;
		}
	}
	
	/**
	 * The cron half: the snapshot's scripts held against what the repository
	 * knows. A script the pass lists as untracked is `compiled_untracked` at
	 * the pass's tier for its place. Of the others only those under a
	 * web-reachable folder are looked at, and only where the repository's own
	 * list is at hand ($tracked, null under svn): one it does not hold is
	 * `compiled_untracked` where it is on disk (the repository ignores it)
	 * and `compiled_vanished` where it is not, both high. The urgent come
	 * first, then the newest compiled; past MAX_FINDINGS the rest are counted
	 *
	 * @param array<string, array{0: int, 1: int}> $compiled relative path → last use and compile time
	 * @param list<string> $untracked the executables the pass lists as untracked
	 * @param ?list<string> $tracked every path the repository holds
	 * @param list<string> $web the web-reachable folders (Untracked::webDirs())
	 * @return array{findings: list<array>, counts: array<string, int>, truncated: array<string, int>}
	 */
	public static function findings(
		array $compiled,
		array $untracked,
		?array $tracked,
		string $root,
		array $web,
	): array
	{
		$root = rtrim(str_replace('\\', '/', $root), '/');
		$listed = array_flip($untracked);
		$held = $tracked === null ? null : array_flip($tracked);
		$rows = [];
		
		foreach($compiled as $relative => $times)
		{
			$relative = Untracked::cleanPath((string)$relative);
			
			if($relative === null || preg_match(Untracked::EXECUTABLE, basename($relative)) !== 1)
			{
				continue;
			}
			
			$reachable = Untracked::reachable($relative, $web);
			$times = is_array($times) ? $times : [];
			$row = null;
			
			if(isset($listed[$relative]))
			{
				$tier = $reachable ? Untracked::TIER_URGENT : Untracked::TIER_HIGH;
				$row = self::row(self::DETECTOR_UNTRACKED, $tier, $root, $relative, $times, '');
			}
			elseif($reachable && $held !== null && isset($held[$relative]) === false)
			{
				$stands = self::isFile($root . '/' . $relative);
				$word = $stands ? self::DETECTOR_UNTRACKED : self::DETECTOR_VANISHED;
				$more = $stands ? 'ignored by the repository' : 'gone since';
				$row = self::row($word, Untracked::TIER_HIGH, $root, $relative, $times, $more);
			}
			
			if($row !== null)
			{
				$rows[] = $row;
			}
		}
		
		usort($rows, self::order(...));
		$counts = [Untracked::TIER_URGENT => 0, Untracked::TIER_HIGH => 0, Untracked::TIER_INFO => 0];
		$truncated = $counts;
		
		foreach($rows as $index => $row)
		{
			$counts[$row['tier']]++;
			$truncated[$row['tier']]+= $index < self::MAX_FINDINGS ? 0 : 1;
		}
		
		$kept = array_slice($rows, 0, self::MAX_FINDINGS);
		
		return ['findings' => $kept, 'counts' => $counts, 'truncated' => $truncated];
	}
	
	/** the urgent before the high, then the newest compiled, then by path */
	protected static function order(
		array $a,
		array $b,
	): int
	{
		$urgent = ($b['tier'] === Untracked::TIER_URGENT) <=> ($a['tier'] === Untracked::TIER_URGENT);
		$newest = ($b['mtime'] ?? 0) <=> ($a['mtime'] ?? 0);
		
		return $urgent !== 0 ? $urgent : ($newest !== 0 ? $newest : $a['path'] <=> $b['path']);
	}
	
	/**
	 * One finding in the integrity report's shape: the compile's story in the
	 * detail, the file's size where it stands, its time as PHP compiled it
	 *
	 * @param array{0?: int, 1?: int} $times last use and compile time
	 */
	protected static function row(
		string $detector,
		string $tier,
		string $root,
		string $relative,
		array $times,
		string $more,
	): array
	{
		$used = (int)($times[0] ?? 0);
		$built = (int)($times[1] ?? 0);
		$text = 'compiled by PHP' . ($used > 0 ? ' · last used ' . gmdate('d.m. H:i', $used) . ' UTC' : '');
		$size = self::isFile($root . '/' . $relative) ? @filesize($root . '/' . $relative) : false;
		
		return [
			'detector' => $detector,
			'tier' => $tier,
			'area' => Untracked::AREA,
			'path' => $relative,
			'size' => is_int($size) ? $size : null,
			'mtime' => $built > 0 ? $built : null,
			'detail' => $text . ($more === '' ? '' : ' · ' . $more),
		];
	}
	
	protected static function isFile(
		string $file,
	): bool
	{
		try
		{
			return is_file($file);
		}
		catch(Throwable)
		{
			return false;
		}
	}
	
	/**
	 * The report of the cron half around its findings: the shape the pass
	 * sends, in `entry` mode and never complete, because it saw PHP's list
	 * and not the tree, with no posture of its own
	 *
	 * @param array{findings: list<array>, counts: array<string, int>, truncated: array<string, int>} $built findings()
	 * @param array{release?: string, environment?: string} $options
	 */
	public static function report(
		string $root,
		array $built,
		int $scripts,
		array $options = [],
	): array
	{
		$now = time();
		
		return [
			'v' => 1,
			'type' => 'files',
			'platform' => Untracked::PLATFORM,
			'core' => Untracked::word(PHP_VERSION),
			'php' => Untracked::word(PHP_VERSION),
			'client' => Untracked::client(),
			'release' => (string)($options['release'] ?? ''),
			'environment' => (string)($options['environment'] ?? ''),
			'scan' => [
				'id' => bin2hex(random_bytes(8)),
				'mode' => self::MODE,
				'started' => $now,
				'finished' => $now,
				'duration' => 0,
				'chunks' => 1,
				'complete' => false,
				'files' => $scripts,
				'dirs' => 0,
				'unreadable' => 0,
				'symlinks' => 0,
				'skipped' => [],
				'counts' => $built['counts'],
				'truncated' => $built['truncated'],
			],
			'areas' => [
				Untracked::AREA => [
					'root' => rtrim(str_replace('\\', '/', $root), '/'),
					'files' => $scripts,
					'dirs' => 0,
					'executable' => $scripts,
					'bytes' => 0,
					'probed' => 0,
				],
			],
			'findings' => $built['findings'],
			'posture' => [],
		];
	}
}
