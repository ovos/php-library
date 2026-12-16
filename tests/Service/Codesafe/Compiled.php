<?php
declare(strict_types=1);

namespace Tests\Service\Codesafe;

use FilesystemIterator;
use Ovos\ArrayObject;
use Ovos\Cache\Prefixer;
use Ovos\Service\Codesafe\Compiled as Sweep;
use Ovos\Service\Codesafe\Sender as CodesafeSender;
use Ovos\Service\Codesafe\Shield;
use Ovos\Service\Codesafe\Untracked;
use Ovos\Test;
use Ovos\Test\Exception\SkipException;
use Ovos\Test\Internal;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function apcu_delete;
use function apcu_enabled;
use function array_column;
use function array_filter;
use function array_keys;
use function basename;
use function chmod;
use function count;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getmypid;
use function glob;
use function gmdate;
use function hash_hmac;
use function in_array;
use function is_bool;
use function is_dir;
use function is_file;
use function is_link;
use function is_string;
use function is_writable;
use function json_decode;
use function mkdir;
use function preg_match;
use function preg_quote;
use function realpath;
use function rmdir;
use function rtrim;
use function scandir;
use function str_repeat;
use function str_replace;
use function strlen;
use function substr;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function unlink;

use function Ovos\container;

/**
 * The compiled-script sweep of the library without OPcache and without git:
 * OPcache's answer and the working copy's are scripted, the snapshot's file
 * is a real one in a temp folder.
 */
class Compiled extends Test
{
	protected const string KEY = 'test-key';
	
	/** a script's times as OPcache says them */
	protected const int USED = 1796817600;
	
	protected const int BUILT = 1796800000;
	
	protected string $base;
	
	/** the working copy's folder as realpath() names it, with forward slashes */
	protected string $wc;
	
	#[Internal]
	public function prepare(): void
	{
		$base = str_replace('\\', '/', sys_get_temp_dir()) . '/ovos-compiled-' . getmypid();
		$this->remove($base);
		
		foreach(['wc/.git', 'wc/app/sub', 'wc/public/uploads', 'wc/tools', 'wc/vendor/pkg', 'store'] as $dir)
		{
			mkdir($base . '/' . $dir, 0777, true);
		}
		
		foreach([
			'wc/public/index.php' => '<?php // entry',
			'wc/public/x.php' => '<?php echo 1;',
			'wc/public/uploads/s.php' => '<?php echo 2; // ignored',
			'wc/tools/cron.php' => '<?php',
			'wc/app/sub/a.php' => '<?php',
			'wc/app/cache.php' => '<?php // ignored, out of the web\'s reach',
			'wc/vendor/pkg/a.php' => '<?php',
		] as $file => $contents)
		{
			file_put_contents($base . '/' . $file, $contents);
		}
		
		$this->base = str_replace('\\', '/', (string)realpath($base));
		$this->wc = $this->base . '/wc';
	}
	
	#[Internal]
	public function deconstruct(): void
	{
		$this->remove($this->base);
	}
	
	protected function remove(
		string $dir,
	): void
	{
		if(is_dir($dir) === false)
		{
			return;
		}
		
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);
		
		foreach($iterator as $entry)
		{
			$entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		
		rmdir($dir);
	}
	
	/**
	 * OPcache's list for paths relative to the working copy, an absolute one
	 * taken as it is
	 *
	 * @param list<string>|array<string, int> $paths a list of paths, or path → compile time
	 * @return array<string, array<string, mixed>>
	 */
	protected function scripts(
		array $paths,
	): array
	{
		$scripts = [];
		
		foreach($paths as $path => $built)
		{
			[$path, $built] = is_string($path) ? [$path, $built] : [$built, self::BUILT];
			$full = $path[0] === '/' || $path[1] === ':' ? $path : $this->wc . '/' . $path;
			$scripts[$full] = ['full_path' => $full, 'last_used_timestamp' => self::USED, 'timestamp' => $built];
		}
		
		return $scripts;
	}
	
	/**
	 * A sweep whose OPcache answers $scripts, or nothing where it is not
	 * readable; `asked` holds what it was asked
	 *
	 * @param array<string, mixed> $scripts
	 * @return Sweep&object{asked: list<bool>, room: bool}
	 */
	protected function sweep(
		array $scripts,
		?int $summary = null,
		bool $readable = true,
	): Sweep
	{
		return new class($scripts, $summary, $readable) extends Sweep
		{
			/** @var list<bool> */
			public array $asked = [];
			
			public bool $room = true;
			
			public function __construct(
				array $scripts,
				?int $summary,
				bool $readable,
			)
			{
				parent::__construct(function(bool $full) use ($scripts, $summary, $readable): ?array
				{
					$this->asked[] = $full;
					$status = ['opcache_statistics' => ['num_cached_scripts' => $summary ?? count($scripts)]];
					
					return $readable ? ($full ? $status + ['scripts' => $scripts] : $status) : null;
				});
			}
			
			protected function roomy(): bool
			{
				return $this->room;
			}
		};
	}
	
	/**
	 * A sender on the working copy, as the command line's or the web's: the
	 * working copy answers $others as untracked and $tracked as its own
	 * list, OPcache answers $scripts, and codesafe answers $codes in turn
	 *
	 * @param array<string, mixed> $scripts
	 * @param list<int> $codes
	 * @return CodesafeSender&object{posts: list<array>, commands: list<list<string>>, codes: list<int>, asked: int}
	 */
	protected function sender(
		array $scripts = [],
		string $others = '',
		?string $tracked = "public/index.php\0app/sub/a.php\0",
		array $codes = [],
		array $config = [],
	): CodesafeSender
	{
		$config = new ArrayObject($config + [
			'enabled' => true,
			'url' => 'https://console.invalid/',
			'key' => self::KEY,
			'release' => 'r77',
			'environment' => 'staging',
			'files' => ['web' => ['public']],
			'shield' => ['dir' => $this->base . '/store'],
		]);
		$sweep = $this->sweep($scripts);
		
		$wc = $this->wc;
		
		$sender = new class($config, $wc, $others, $tracked, $codes, $sweep) extends CodesafeSender
		{
			/** @var list<array> every report posted, decoded */
			public array $posts = [];
			
			/** @var list<list<string>> every command the working copy was asked */
			public array $commands = [];
			
			public function __construct(
				ArrayObject $config,
				protected string $wc,
				protected string $others,
				protected ?string $tracked,
				public array $codes,
				public Sweep $sweep,
			)
			{
				parent::__construct($config);
			}
			
			public function tick(): void
			{
				$this->maybeCompiled();
			}
			
			public function store(): Shield
			{
				return new Shield($this->config, self::cachePrefix($this->app ?? null));
			}
			
			public function nextKey(): string
			{
				return (new Prefixer(self::cachePrefix($this->app ?? null)))->prefix(self::COMPILED_PREFIX . 'next');
			}
			
			protected function workingCopy(): ?array
			{
				return ['root' => $this->wc, 'vcs' => Untracked::GIT];
			}
			
			protected function compiled(): Sweep
			{
				return $this->sweep;
			}
			
			protected function vendorDir(
				string $root,
			): string
			{
				return $this->wc . '/vendor';
			}
			
			protected function untracked(): Untracked
			{
				return new Untracked(function(array $command, string $cwd, int $timeoutMs): ?string
				{
					$this->commands[] = $command;
					
					return match($command)
					{
						Untracked::GIT_COMMAND => $this->others,
						Untracked::GIT_TRACKED_COMMAND => $this->tracked,
						default => '',
					};
				});
			}
			
			protected function post(
				string $path,
				string $json,
			): int
			{
				$this->posts[] = (array)json_decode($json, true);
				
				return $this->codes[count($this->posts) - 1] ?? 202;
			}
		};
		
		return container()->injectMissing($sender);
	}
	
	/** the web's snapshot of $scripts taken and written, as one request of the pool does it */
	protected function taken(
		array $scripts,
	): CodesafeSender
	{
		$web = $this->sender($scripts);
		apcu_delete($web->nextKey());
		$web->tick();
		apcu_delete($web->nextKey());
		
		return $web;
	}
	
	protected function needsApcu(): void
	{
		if(function_exists('apcu_enabled') === false || apcu_enabled() === false)
		{
			throw new SkipException('APCu is not enabled on this CLI');
		}
	}
	
	/**
	 * RULE: a snapshot keeps the PHP-named scripts under the working copy,
	 * relative to it, the web-reachable first, with their times; another
	 * application's script, a sibling folder that begins with this one's
	 * name, a script of no PHP name and a script under Composer's folder are
	 * left out. It carries the nine ini values.
	 * Falsify: drop the slash after the root — the sibling's script is kept
	 * as `-old/x.php`; keep Composer's folder — every package file is held
	 * against the repository, which ignores them all.
	 */
	public function aSnapshotKeepsTheApplicationsOwnScripts(): bool
	{
		$sweep = $this->sweep($this->scripts([
			'app/sub/a.php',
			'public/index.php',
			'public/a.phtml',
			'public/readme.txt',
			'vendor/pkg/a.php',
			'/srv/other/public/x.php',
			$this->wc . '-old/x.php',
		]));
		$snapshot = $sweep->snapshot($this->wc, ['public'], 1000, $this->wc . '/vendor');
		$ini = $snapshot['ini'];
		$texts = [$ini['auto_prepend_file'], $ini['auto_append_file'], $ini['user_ini_filename'], $ini['open_basedir'],
			$ini['disable_functions'], $ini['display_errors']];
			
		return array_keys($snapshot['compiled']) === ['public/index.php', 'public/a.phtml', 'app/sub/a.php']
			&& $snapshot['compiled']['public/index.php'] === [self::USED, self::BUILT]
			&& $snapshot['v'] === 1
			&& $snapshot['at'] === 1000
			&& $snapshot['root'] === $this->wc
			&& $snapshot['opcache'] === ['state' => Sweep::STATE_READ, 'scripts' => 7, 'cut' => 0]
			&& array_keys($ini) === ['auto_prepend_file', 'auto_append_file', 'user_ini_filename', 'open_basedir',
				'disable_functions', 'display_errors', 'expose_php', 'allow_url_include', 'opcache']
			&& count($texts) === count(array_filter($texts, is_string(...)))
			&& is_bool($ini['expose_php'])
			&& is_bool($ini['allow_url_include'])
			&& is_bool($ini['opcache'])
			&& $sweep->asked === [false, true];
	}
	
	/**
	 * RULE: the list is not asked for where OPcache cannot be read, above
	 * CEILING scripts (the summary says so first) or without HEADROOM; a
	 * list that grew past the ceiling between the two answers is dropped.
	 * The snapshot then holds the ini values and says why it holds no script.
	 * Falsify: ask for the full list first — `asked` begins with true.
	 */
	public function theGuardsStopTheReadBeforeTheListIsBuilt(): bool
	{
		$scripts = $this->scripts(['public/index.php']);
		$off = $this->sweep($scripts, readable: false);
		$crowded = $this->sweep($scripts, summary: Sweep::CEILING + 1);
		$atCeiling = $this->sweep($scripts, summary: Sweep::CEILING);
		$tight = $this->sweep($scripts);
		$tight->room = false;
		$many = [];
		
		for($i = 0; $i <= Sweep::CEILING; $i++)
		{
			$many['/srv/elsewhere/' . $i . '.php'] = [];
		}
		
		$grown = $this->sweep($many, summary: 10);
		$states = [];
		
		foreach([$off, $crowded, $tight, $grown, $atCeiling] as $sweep)
		{
			$snapshot = $sweep->snapshot($this->wc, ['public'], 1000);
			$states[] = [$snapshot['opcache']['state'], count($snapshot['compiled']), count($snapshot['ini'])];
		}
		
		return $states === [
				[Sweep::STATE_UNAVAILABLE, 0, 9],
				[Sweep::STATE_CROWDED, 0, 9],
				[Sweep::STATE_TIGHT, 0, 9],
				[Sweep::STATE_CROWDED, 0, 9],
				[Sweep::STATE_READ, 1, 9],
			]
			&& $off->asked === [false]
			&& $crowded->asked === [false]
			&& $tight->asked === [false]
			&& $grown->asked === [false, true]
			&& $atCeiling->asked === [false, true];
	}
	
	/**
	 * RULE: a snapshot keeps MAX_SCRIPTS scripts; past it the ones outside
	 * the web-reachable folders go first and are counted.
	 * Falsify: cut in OPcache's order — a script under the web's folder that
	 * PHP compiled last is not in the snapshot.
	 */
	public function pastTheCapTheWebReachableScriptsStay(): bool
	{
		$paths = [];
		
		for($i = 0; $i < Sweep::MAX_SCRIPTS + 10; $i++)
		{
			$paths[] = 'app/c' . $i . '.php';
		}
		
		$paths[] = 'public/last.php';
		$snapshot = $this->sweep($this->scripts($paths))->snapshot($this->wc, ['public'], 1000);
		
		return count($snapshot['compiled']) === Sweep::MAX_SCRIPTS
			&& array_keys($snapshot['compiled'])[0] === 'public/last.php'
			&& $snapshot['opcache']['cut'] === 11
			&& $snapshot['opcache']['scripts'] === Sweep::MAX_SCRIPTS + 11;
	}
	
	/**
	 * RULE: a snapshot is believed only under this project's seal over its
	 * very bytes, and only when it is one of this version.
	 * Falsify: read the body without the seal — a file another user of the
	 * server wrote names the scripts and the ini values the report sends.
	 */
	public function aSnapshotIsBelievedOnlyUnderTheProjectsSeal(): bool
	{
		$snapshot = $this->sweep($this->scripts(['public/index.php']))->snapshot($this->wc, ['public'], 1000);
		$sealed = Sweep::seal($snapshot, self::KEY);
		$body = substr($sealed, 65);
		$changed = substr($sealed, 0, 65) . str_replace('"at":1000', '"at":1001', $body);
		$future = Sweep::seal(['v' => 2] + $snapshot, self::KEY);
		$partial = Sweep::seal(['v' => 1, 'at' => 1000, 'root' => $this->wc, 'ini' => []], self::KEY);
		
		$derived = hash_hmac('sha256', 'codesafe-compiled-v1', self::KEY, true);
		
		return Sweep::open($sealed, self::KEY) === $snapshot
			&& substr($sealed, 0, 64) === hash_hmac('sha256', $body, $derived)
			&& Sweep::open(Sweep::seal($snapshot, ''), '') === null
			&& strlen($sealed) > 65
			&& $sealed[64] === "\n"
			&& $changed !== $sealed
			&& Sweep::open($changed, self::KEY) === null
			&& Sweep::open($sealed, 'another-key') === null
			&& Sweep::open($sealed, '') === null
			&& Sweep::open($body, self::KEY) === null
			&& Sweep::open(str_repeat('0', 64) . "\n" . $body, self::KEY) === null
			&& Sweep::open($future, self::KEY) === null
			&& Sweep::open($partial, self::KEY) === null;
	}
	
	/**
	 * RULE: a snapshot speaks for the folder it was taken of, for a day, and
	 * not from ahead of the clock.
	 * Falsify: believe a snapshot of any folder — after a deploy into a new
	 * release folder the old release's scripts read as gone.
	 */
	public function aSnapshotSpeaksForItsFolderForADay(): bool
	{
		$snapshot = ['at' => 100000, 'root' => $this->wc];
		
		return Sweep::fresh($snapshot, $this->wc, 100000)
			&& Sweep::fresh($snapshot, str_replace('/', '\\', $this->wc) . '\\', 100000)
			&& Sweep::fresh($snapshot, $this->wc, 100000 + Sweep::MAX_AGE)
			&& Sweep::fresh($snapshot, $this->wc, 100000 + Sweep::MAX_AGE + 1) === false
			&& Sweep::fresh($snapshot, $this->wc, 100000 - Sweep::SKEW)
			&& Sweep::fresh($snapshot, $this->wc, 100000 - Sweep::SKEW - 1) === false
			&& Sweep::fresh($snapshot, $this->wc . '-old', 100000) === false
			&& Sweep::fresh(['at' => 100000], $this->wc, 100000) === false;
	}
	
	/**
	 * RULE: the file is put in its place whole and read bounded: a write
	 * into a folder that is not there fails and leaves nothing behind, a
	 * missing file and one past MAX_BYTES read as nothing.
	 * Falsify: write the name itself — a reader meets half a snapshot.
	 */
	public function theFileIsWrittenWholeAndReadBounded(): bool
	{
		$file = $this->base . '/store/compiled-test.json';
		$first = Sweep::write($file, 'one');
		$second = Sweep::write($file, 'second');
		$read = Sweep::read($file);
		$left = count((array)scandir($this->base . '/store'));
		$nowhere = Sweep::write($this->base . '/missing/compiled-test.json', 'x');
		file_put_contents($this->base . '/store/big.json', str_repeat('a', Sweep::MAX_BYTES + 1));
		
		return $first && $second && $read === 'second'
			// the folder holds the file alone beside `.` and `..`: no temp file stayed
			&& $left === 3
			&& $nowhere === false
			&& is_dir($this->base . '/missing') === false
			&& Sweep::read($this->base . '/store/none.json') === null
			&& Sweep::read($this->base . '/store/big.json') === null
			&& Sweep::read($this->base . '/store') === null;
	}
	
	/**
	 * RULE: the file is written whatever way its folder is named: through
	 * `..`, with a doubled separator, and through a link to the folder where
	 * one can be made. A link standing at the name is replaced and never
	 * followed, and a folder this user may not write answers false and
	 * leaves nothing in the temp folder.
	 * Falsify: hold the new file's folder against the name as it was given —
	 * a record folder set through a release link never keeps a snapshot.
	 */
	public function theFileIsWrittenHoweverItsFolderIsNamed(): bool
	{
		$store = $this->base . '/store';
		$dots = Sweep::write($this->base . '/wc/../store/dots.json', 'dots');
		$doubled = Sweep::write($this->base . '//store/doubled.json', 'doubled');
		$named = Sweep::read($store . '/dots.json') === 'dots' && Sweep::read($store . '/doubled.json') === 'doubled';
		$link = $this->base . '/linked';
		$elsewhere = $this->base . '/elsewhere.txt';
		$linked = true;
		$replaced = true;
		
		// Windows makes a link only for a user who holds that right
		if(@symlink($store, $link))
		{
			file_put_contents($elsewhere, 'not ours');
			symlink($elsewhere, $store . '/at-name.json');
			$linked = Sweep::write($link . '/linked.json', 'linked')
				&& Sweep::read($store . '/linked.json') === 'linked';
			$replaced = Sweep::write($store . '/at-name.json', 'ours')
				&& is_link($store . '/at-name.json') === false
				&& file_get_contents($elsewhere) === 'not ours';
			// removed here: a link to a folder is a file to Linux and a folder to Windows, a folder to remove() on both
			@unlink($link) || @rmdir($link);
		}
		
		$sealed = $this->base . '/sealed';
		mkdir($sealed, 0500);
		$denied = true;
		$left = true;
		
		// where the mode binds this user (neither root nor Windows), tempnam() falls back to the system's temp folder
		if(is_writable($sealed) === false)
		{
			$temp = sys_get_temp_dir();
			$before = count((array)glob($temp . '/cmp*'));
			$denied = Sweep::write($sealed . '/denied.json', 'x') === false;
			$left = count((array)glob($temp . '/cmp*')) === $before;
		}
		
		chmod($sealed, 0700);
		
		return $dots
			&& $doubled
			&& $named
			&& $linked
			&& $replaced
			&& $denied
			&& $left;
	}
	
	/**
	 * RULE: the mark of a reported snapshot is believed only under this
	 * project's seal over its time.
	 * Falsify: read the number alone — any user of the server who writes
	 * the mark keeps a snapshot from being reported.
	 */
	public function theMarkIsBelievedOnlyUnderTheProjectsSeal(): bool
	{
		$mark = Sweep::sentMark(1796800000, self::KEY);
		
		return Sweep::sentAt($mark, self::KEY) === 1796800000
			&& Sweep::sentAt($mark, 'another-key') === 0
			&& Sweep::sentAt($mark, '') === 0
			&& Sweep::sentAt(Sweep::sentMark(1796800000, ''), '') === 0
			&& Sweep::sentAt(substr($mark, 0, 65) . '1796800001', self::KEY) === 0
			&& Sweep::sentAt('1796800000', self::KEY) === 0
			&& Sweep::sentAt('', self::KEY) === 0;
	}
	
	/**
	 * RULE: a compiled script the pass lists as untracked is said at the
	 * pass's tier for its place; one under a web-reachable folder that the
	 * repository does not hold is said high, as ignored where it stands and
	 * as vanished where it is gone; a tracked script, and an ignored one out
	 * of the web's reach, are not said. The urgent come first.
	 * Falsify: report every script the repository does not hold — the
	 * ignored cache file outside the web's reach is said; call a script gone
	 * that the repository holds — a tracked file a deploy removed is
	 * vanished beside the pass's own `missing`.
	 */
	public function whatTheRepositoryDoesNotHoldIsSaid(): bool
	{
		$compiled = [
			'tools/cron.php' => [self::USED, self::BUILT + 50],
			'public/uploads/s.php' => [self::USED, self::BUILT + 40],
			'public/gone.php' => [0, self::BUILT + 30],
			'public/x.php' => [self::USED, self::BUILT],
			'public/index.php' => [self::USED, self::BUILT],
			'public/removed.php' => [self::USED, self::BUILT],
			'app/cache.php' => [self::USED, self::BUILT],
			'app/gone.php' => [self::USED, self::BUILT],
			'public/notes.txt' => [self::USED, self::BUILT],
			'../outside.php' => [self::USED, self::BUILT],
		];
		$tracked = ['public/index.php', 'public/removed.php', 'app/sub/a.php'];
		$built = Sweep::findings($compiled, ['public/x.php', 'tools/cron.php'], $tracked, $this->wc, ['public']);
		$rows = $built['findings'];
		$used = gmdate('d.m. H:i', self::USED);
		$svn = Sweep::findings($compiled, ['public/x.php', 'tools/cron.php'], null, $this->wc, ['public']);
		
		$paths = ['public/x.php', 'tools/cron.php', 'public/uploads/s.php', 'public/gone.php'];
		
		return array_column($rows, 'path') === $paths
			&& array_column($rows, 'detector') === [Sweep::DETECTOR_UNTRACKED, Sweep::DETECTOR_UNTRACKED,
				Sweep::DETECTOR_UNTRACKED, Sweep::DETECTOR_VANISHED]
			&& array_column($rows, 'tier') === ['urgent', 'high', 'high', 'high']
			&& $rows[0] === [
				'detector' => 'compiled_untracked',
				'tier' => 'urgent',
				'area' => 'root',
				'path' => 'public/x.php',
				'size' => strlen('<?php echo 1;'),
				'mtime' => self::BUILT,
				'detail' => 'compiled by PHP · last used ' . $used . ' UTC',
			]
			&& $rows[2]['detail'] === 'compiled by PHP · last used ' . $used . ' UTC · ignored by the repository'
			&& $rows[3]['detail'] === 'compiled by PHP · gone since'
			&& $rows[3]['size'] === null
			&& $built['counts'] === ['urgent' => 1, 'high' => 3, 'info' => 0]
			&& $built['truncated'] === ['urgent' => 0, 'high' => 0, 'info' => 0]
			// without the repository's own list only what the pass lists is known
			&& array_column($svn['findings'], 'path') === ['public/x.php', 'tools/cron.php'];
	}
	
	/**
	 * RULE: a report carries MAX_FINDINGS findings, the newest compiled of a
	 * tier first; the rest are counted by tier.
	 * Falsify: send every row — an application whose document root is its
	 * checkout sends a row for each file of its template cache.
	 */
	public function aReportCarriesAtMostItsCap(): bool
	{
		$compiled = [];
		$listed = [];
		
		for($i = 0; $i < Sweep::MAX_FINDINGS + 10; $i++)
		{
			$compiled['app/n' . $i . '.php'] = [self::USED, self::BUILT + $i];
			$listed[] = 'app/n' . $i . '.php';
		}
		
		$built = Sweep::findings($compiled, $listed, [], $this->wc, ['public']);
		
		return count($built['findings']) === Sweep::MAX_FINDINGS
			&& $built['findings'][0]['path'] === 'app/n59.php'
			&& $built['counts'] === ['urgent' => 0, 'high' => 60, 'info' => 0]
			&& $built['truncated'] === ['urgent' => 0, 'high' => 10, 'info' => 0];
	}
	
	/**
	 * RULE: the cron half's report is the pass's shape in `entry` mode,
	 * never complete and without a posture: it saw PHP's list, not the tree.
	 * Falsify: send it complete — codesafe reads every finding of the pass
	 * that this report does not list as gone.
	 */
	public function theReportIsNeverReadAsTheWholeTree(): bool
	{
		$compiled = ['public/x.php' => [self::USED, self::BUILT]];
		$built = Sweep::findings($compiled, ['public/x.php'], [], $this->wc, ['public']);
		$report = Sweep::report($this->wc . '/', $built, 7, ['release' => 'r77', 'environment' => 'staging']);
		
		return $report['type'] === 'files'
			&& $report['platform'] === Untracked::PLATFORM
			&& $report['scan']['mode'] === 'entry'
			&& $report['scan']['complete'] === false
			&& $report['scan']['files'] === 7
			&& $report['scan']['counts'] === ['urgent' => 1, 'high' => 0, 'info' => 0]
			&& strlen($report['scan']['id']) === 16
			&& $report['areas']['root']['root'] === $this->wc
			&& $report['posture'] === []
			&& $report['release'] === 'r77'
			&& $report['environment'] === 'staging'
			&& array_column($report['findings'], 'path') === ['public/x.php'];
	}
	
	/**
	 * RULE: an ini switch is read as PHP reads it and an ini size in bytes.
	 * Falsify: read `Off` as on — every server reads as exposing PHP.
	 */
	public function iniValuesAreReadAsPhpReadsThem(): bool
	{
		return Sweep::flag('1') && Sweep::flag('On') && Sweep::flag(' yes ') && Sweep::flag('true')
			&& Sweep::flag('0') === false
			&& Sweep::flag('Off') === false
			&& Sweep::flag('') === false
			&& Sweep::flag('no') === false
			&& Sweep::bytes('256M') === 268435456
			&& Sweep::bytes('1G') === 1073741824
			&& Sweep::bytes('512k') === 524288
			&& Sweep::bytes('-1') === -1;
	}
	
	/**
	 * RULE: the pass's report carries the web's ini values where they are
	 * handed to it and none otherwise, and the repository's own list is
	 * asked of git alone: svn's is the server's.
	 * Falsify: send the command line's own values when none are handed —
	 * the report says the web runs without the prepend file it runs with.
	 */
	public function thePassCarriesTheIniValuesItIsHanded(): bool
	{
		$commands = [];
		$pass = new Untracked(static function(array $command, string $cwd, int $timeoutMs) use (&$commands): ?string
		{
			$commands[] = $command;
			
			return $command === Untracked::GIT_TRACKED_COMMAND ? "public/index.php\0./app/sub/a.php\0" : '';
		});
		$silent = new Untracked(static fn(array $command, string $cwd, int $timeoutMs): ?string => null);
		$ini = ['auto_prepend_file' => '/srv/x.php', 'opcache' => true];
		$with = $pass->scan($this->wc, ['vcs' => Untracked::GIT, 'ini' => $ini]);
		$without = $pass->scan($this->wc, ['vcs' => Untracked::GIT]);
		$empty = $pass->scan($this->wc, ['vcs' => Untracked::GIT, 'ini' => []]);
		$asked = count($commands);
		
		return $with['posture'] === ['working_copy' => 'git', 'vcs_exposed' => [], 'ini' => $ini]
			&& $without['posture'] === ['working_copy' => 'git', 'vcs_exposed' => []]
			&& $empty['posture'] === $without['posture']
			&& $pass->tracked($this->wc, Untracked::GIT) === ['public/index.php', 'app/sub/a.php']
			&& $commands[$asked] === Untracked::GIT_TRACKED_COMMAND
			&& $pass->tracked($this->wc, Untracked::SVN) === null
			&& count($commands) === $asked + 1
			&& $silent->tracked($this->wc, Untracked::GIT) === null;
	}
	
	/**
	 * RULE: a record beside the Shield's is named in the Shield's folder
	 * under its own first word, the Shield's own record stays where it was,
	 * and naming the places makes no folder.
	 * Falsify: make the folder when the places are named — the command
	 * line's user owns it and the web's PHP cannot write its rules there.
	 */
	public function aRecordBesideTheShieldsIsNamedAndNothingIsMade(): bool
	{
		$dir = $this->base . '/later';
		$shield = new Shield(new ArrayObject(['key' => self::KEY, 'shield' => ['dir' => $dir . '/']]), 'install-a');
		$places = $shield->places(Sweep::FILE);
		$folders = $shield->places('');
		$made = is_dir($dir);
		$file = $shield->file();
		$beside = $shield->beside(Sweep::FILE);
		$temp = str_replace('\\', '/', sys_get_temp_dir());
		
		return $made === false
			&& is_dir($dir)
			&& $folders[0] === $dir
			&& str_replace('\\', '/', $folders[1]) === rtrim($temp, '/')
			&& preg_match('~^' . preg_quote($dir, '~') . '/shield-[0-9a-f]{16}\.json$~', $file) === 1
			&& $beside === str_replace('/shield-', '/compiled-', $file)
			&& $places[0] === $beside
			&& str_replace('\\', '/', $places[1]) === rtrim($temp, '/') . '/' . basename($beside);
	}
	
	/**
	 * RULE: the web takes its snapshot once an hour a pool, only where the
	 * working-copy pass is set up and the sender is on, and writes it sealed
	 * beside the Shield's record, Composer's folder left out.
	 * Falsify: take it on every request — OPcache's list is built for each;
	 * take it without codesafe.files.web — an application that never runs
	 * the pass writes a file nobody reads.
	 */
	public function theWebTakesItsSnapshotOnceAnHourAPool(): bool
	{
		$this->needsApcu();
		$scripts = $this->scripts(['public/index.php', 'app/sub/a.php', 'vendor/pkg/a.php']);
		$web = $this->sender($scripts);
		$file = $web->store()->places(Sweep::FILE)[0];
		$unset = $this->sender($scripts, config: ['files' => []]);
		$off = $this->sender($scripts, config: ['enabled' => false]);
		apcu_delete($web->nextKey());
		
		try
		{
			$unset->tick();
			$off->tick();
			$none = is_file($file) === false && $unset->sweep->asked === [] && $off->sweep->asked === [];
			$before = time();
			$web->tick();
			$snapshot = Sweep::open((string)file_get_contents($file), self::KEY);
			$web->tick();
			$again = $this->sender($scripts);
			$again->tick();
			
			return $none
				&& array_keys($snapshot['compiled'] ?? []) === ['public/index.php', 'app/sub/a.php']
				&& $snapshot['root'] === $this->wc
				&& $snapshot['at'] >= $before
				&& $web->sweep->asked === [false, true]
				&& $again->sweep->asked === []
				&& $web->posts === [];
		}
		finally
		{
			apcu_delete($web->nextKey());
		}
	}
	
	/**
	 * RULE: with the web's snapshot at hand the pass's report carries the
	 * web's ini values, and after codesafe took it the scripts' report
	 * follows, once a snapshot: the next pass sends the pass's report alone
	 * and asks the repository nothing more.
	 * Falsify: send the scripts' report with every pass — a cron line of a
	 * quarter of an hour posts the same rows 96 times a day.
	 */
	public function thePassCarriesTheWebsValuesAndWhatRanFollowsOnce(): bool
	{
		$this->needsApcu();
		$ran = ['public/index.php', 'public/x.php', 'public/uploads/s.php', 'public/gone.php', 'app/cache.php'];
		$this->taken($this->scripts($ran));
		$cli = $this->sender(others: "public/x.php\0");
		$report = $cli->untrackedReport();
		$other = ['scan' => ['id' => 'another-run']] + (array)$report;
		$cli->reportFiles($other);
		$alone = count($cli->posts);
		$code = $cli->reportFiles((array)$report);
		$second = $cli->posts[2] ?? [];
		$followed = count($cli->posts);
		$cli->reportFiles((array)$report);
		$tracked = array_keys($cli->commands, Untracked::GIT_TRACKED_COMMAND, true);
		$next = $this->sender(others: "public/x.php\0");
		$next->reportUntracked();
		$words = ['compiled_untracked', 'compiled_vanished', 'compiled_untracked'];
		
		return $code === 202
			&& array_keys($report['posture']['ini'] ?? []) === array_keys(Sweep::ini())
			&& $alone === 1
			&& $followed === 3
			&& count($cli->posts) === 4
			&& $cli->posts[1]['scan']['mode'] === 'background'
			&& $cli->posts[1]['scan']['complete'] === true
			&& ($second['scan']['mode'] ?? '') === 'entry'
			&& $second['scan']['complete'] === false
			&& $second['release'] === 'r77'
			&& $second['environment'] === 'staging'
			&& array_column($second['findings'], 'path') === ['public/x.php', 'public/gone.php', 'public/uploads/s.php']
			&& array_column($second['findings'], 'detector') === $words
			&& array_column($second['findings'], 'tier') === ['urgent', 'high', 'high']
			&& count($tracked) === 1
			&& count($next->posts) === 1
			&& isset($next->posts[0]['posture']['ini'])
			&& in_array(Untracked::GIT_TRACKED_COMMAND, $next->commands, true) === false;
	}
	
	/**
	 * RULE: the scripts' report follows only a pass's report codesafe took;
	 * one that did not get through goes with the next pass, one codesafe
	 * refused for good is not sent again.
	 * Falsify: mark the snapshot when the report is built — a report lost
	 * to a timeout is never sent.
	 */
	public function aReportThatDidNotGetThroughGoesWithTheNextPass(): bool
	{
		$this->needsApcu();
		$this->taken($this->scripts(['public/x.php']));
		$make = fn(array $codes): CodesafeSender => $this->sender(others: "public/x.php\0", codes: $codes);
		$refusedPass = $make([403]);
		$refusedPass->reportUntracked();
		$lost = $make([202, 0]);
		$lost->reportUntracked();
		$busy = $make([202, 503]);
		$busy->reportUntracked();
		$refused = $make([202, 403]);
		$refused->reportUntracked();
		$after = $make([]);
		$after->reportUntracked();
		
		return count($refusedPass->posts) === 1
			&& count($lost->posts) === 2
			&& in_array(Untracked::GIT_TRACKED_COMMAND, $lost->commands, true) === false
			&& count($busy->posts) === 2
			&& count($refused->posts) === 2
			&& $refused->posts[1]['scan']['mode'] === 'entry'
			&& count($after->posts) === 1;
	}
	
	/**
	 * RULE: without a snapshot the pass says nothing of the web: no ini
	 * values, no script. A snapshot another key sealed, one of another
	 * folder and one older than a day are no snapshot. A snapshot with
	 * nothing to say is marked and the repository is not asked again.
	 * Falsify: send the command line's ini values instead — codesafe opens a
	 * finding for a prepend file the web never lost.
	 */
	public function withoutASnapshotNothingOfTheWebIsSaid(): bool
	{
		$this->needsApcu();
		$cli = $this->sender(others: "public/x.php\0");
		$file = $cli->store()->places(Sweep::FILE)[0];
		$snapshot = $this->sweep($this->scripts(['public/x.php']))->snapshot($this->wc, ['public'], time());
		$said = [];
		
		foreach([
			null,
			Sweep::seal($snapshot, 'another-key'),
			Sweep::seal(['root' => $this->wc . '-old'] + $snapshot, self::KEY),
			Sweep::seal(['at' => time() - Sweep::MAX_AGE - 60] + $snapshot, self::KEY),
			Sweep::seal(['compiled' => ['public/index.php' => [1, 1]]] + $snapshot, self::KEY),
			Sweep::seal(['at' => time() - 60] + $snapshot, self::KEY),
		] as $content)
		{
			$content === null || Sweep::write($file, $content);
			$sender = $this->sender(others: "public/x.php\0");
			$sender->reportUntracked();
			$said[] = [count($sender->posts), isset($sender->posts[0]['posture']['ini'])];
		}
		
		$nothing = ['at' => time() - 30, 'compiled' => ['public/index.php' => [1, 1]]] + $snapshot;
		Sweep::write($file, Sweep::seal($nothing, self::KEY));
		$first = $this->sender(others: "public/x.php\0");
		$first->reportUntracked();
		$quiet = $this->sender(others: "public/x.php\0");
		$quiet->reportUntracked();
		
		return $said === [[1, false], [1, false], [1, false], [1, false], [1, true], [2, true]]
			// the first pass asked the repository and marked the snapshot: the next asks nothing more
			&& in_array(Untracked::GIT_TRACKED_COMMAND, $first->commands, true)
			&& count($first->posts) === 1
			&& in_array(Untracked::GIT_TRACKED_COMMAND, $quiet->commands, true) === false;
	}
}
