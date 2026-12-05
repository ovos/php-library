<p align="center">
	<img src="docs/header.png" alt="ovos php-library" width="940">
</p>

# Session - Lazy RedisJSON Session Storage

The `Session` service supports two storage handlers, selected by the
`session.handler` config key:

- **`php`** (default) - the native PHP session machinery, configured through
  the `session.ini` block (typically the phpredis `redis` save handler).
  The whole serialized session is read at `session_start()`, guarded by a
  **session-wide lock**, and written back at the end of the request.
- **`json`** - one **RedisJSON document per session**, read and written
  lazily at nested paths. Nothing is loaded up front, there is no
  session-wide lock, and writes are write-through.

See also: [README.MEMOLOCK.md](README.MEMOLOCK.md) - the per-value locks
are built on MemoLock.

## The problem with classic sessions

The blob model serializes *requests*, not just data. With the native redis
save handler and locking enabled:

```
Request A → session_start → acquires the session lock → ... 2s of work ... → write + unlock
Request B → session_start → BLOCKS until A unlocks       (wanted one flag)
Request C → session_start → BLOCKS until A and B unlock  (wanted nothing)
```

Every parallel request sharing the session cookie waits, even when it only
reads one value - or none at all. `session_set_save_handler` cannot fix
this: the save-handler API is blob-based (`read()` returns the whole
serialized session, `write()` persists the whole session), so lazy per-key
access cannot be built on it. The json handler bypasses the native session
machinery entirely and manages the session cookie itself.

**With the json handler:**

```
Request A → getLocked('basket.products') → per-VALUE lock → ... work ... → set() → unlock + notify
Request B → get('user.locale')           → 1 round trip, untouched by A's lock
Request C → get('basket.products')       → waits (Pub/Sub) only for THAT value, then reads A's write
```

![handler php vs handler json — whole-blob + global lock vs per-path + per-value locks](docs/session/comparison.png)

![A request under the json handler — open, touch, per-path reads, update, close](docs/session/lifecycle.png)

## Storage layout

| Key | Content |
|---|---|
| `<prefix>:<sid>` | RedisJSON document, sliding `PEXPIRE` = `session.lifetime` |
| `<prefix>:<sid>:<path>:lock` | per-value MemoLock lock (only while held); the segments of `<path>` are joined with dots, a dot or a backslash inside a segment escaped with a backslash (`['a.b']` → `a\.b`), so two paths never share a lock |
| `memolock:<sha256>` | Pub/Sub release channel (not a key): the SHA-256 of `<prefix>:<sid>:<path>:channel`, which keeps the session id and the path out of the channel's name; a listener who guesses them can still hash them and match the channel |
| `<prefix>:<sid>:retired` | retired mark of a destroyed or renamed id, lives `RedisJson::RETIRED_SECONDS` (300 s); writes to the id are dropped and reads of it read nothing while it exists; after a rename it holds the new id |
| `<prefix>:activity` | sorted set `sid → last activity` (active-user counting) |

Session ids are 32 hex chars (`random_bytes(16)`); a well-formed cookie id
is accepted as-is (matching `session.use_strict_mode = 0` behavior), except
an id another request has ended while its retired mark exists: the request
goes on on a fresh id, whose cookie its first write sends, as strict mode
replaces an unknown id (see the ended ids under the path API). Call `regenerateId()`
on login/privilege changes, exactly as with native sessions.

Reserved document keys: `__meta` (`{created: <unix>}`, stamped atomically
on first write) and `__journey` (the timeline, see below). Everything else
is application data.

![One session in Redis — the document, its lock satellites, the activity zset and the optional index](docs/session/anatomy.png)

## Configuration

```yaml
session:
  handler: json               # php (default) | json
  cookie_name: session
  lifetime: 86400             # sliding TTL, seconds (default: gc_maxlifetime)
  prefix: MYAPP_SESSION       # redis key prefix (default: "session")
  lock:                       # per-value locking (MemoLock)
    enabled: yes
    lock_ttl_ms: 2000         # a crashed holder blocks waiters at most this long
    wait_attempts: 3
  journey:
    requests: no              # auto-append every http request to the timeline
    limit: 200                # kept timeline entries
  ini:                        # used by the php handler only
    save_handler: redis
    save_path: !ENV SESSION[SAVE_PATH]
    locking_enabled: 1        # phpredis: redis.session.locking_enabled
  connection:                 # json handler storage (the php handler's is the save_path)
    host: !ENV SESSION[HOST]
    port: !ENV SESSION[PORT]
    database: !ENV SESSION[DATABASE]
```

The `ini` keys are php.ini directive names without their prefix. A key
PHP's session module has becomes `session.<key>` (`save_handler`,
`save_path`, `gc_maxlifetime` ...); any other key is a setting of the
phpredis save handler and becomes `redis.session.<key>`
(`locking_enabled`, `lock_expire`, `lock_wait_time`, `lock_retries`,
`compression`, `compression_level` ...). A key that is neither throws
when the service is built, so a typo never goes unnoticed. phpredis's
session locking is off unless `locking_enabled: 1` is set.

A `lifetime` below 1 second or past 10^15 seconds throws when the json
handler is built: Redis could not apply it as an expiration.

Requirements: the RedisJSON module (bundled with Redis 8) on the session
Redis; the Lua write functions pass multiple keys (the document, its
retired mark and the value-lock keys), so on a Redis Cluster the prefix
must carry a `{hash-tag}`. The session Redis must be reachable by trusted
applications only: another Redis user that may load functions or publish
can replace the session functions or wake waiting requests - give such a
user no `FUNCTION` and no Pub/Sub rights.

Cookie notes: with `session.cookie_lifetime > 0` the cookie is re-sent on
every request, so its expiry **slides together with the document TTL**
(the default `0` = a browser-session cookie needs no slide). Two config
keys are meaningful for the `php` handler only and are ignored under
`json`: the `ini` block and `cache_limiter` (no `session_start()` runs,
so no cache headers are emitted - send your own if a route needs them).
An `autostart` key is read by nothing at all - sessions start lazily on
first access.

Internally `Ovos\Service\Session` picks ONE store when the session starts
- `Session\Store\Native` (`$_SESSION` byref, or a plain local array on
the CLI) or `Session\Store\Json` (the RedisJson handler) - and delegates
every access; php-only projects never instantiate a single json class.

## The path API (works with BOTH handlers)

The recommended access style - handler-agnostic, so code written against
it runs unchanged whether the project has switched to `json` or not:

```php
$session = $services->session;

// reads fetch ONLY the addressed value (json handler)
$products = $session->get('basket.products');        // dotted string...
$products = $session->get(['basket', 'products']);   // ...or array form

$session->set('basket.products', $products);         // parents auto-created
$session->has('user.verified');
$session->remove('console_auth');                    // whole namespace
$session->increment('stats.views');                  // atomic, no lock needed

// INTEGER segments address list elements (array path form only -
// numeric strings and dotted-string paths stay map keys):
$session->get(['recent.views', 0]);                  // first list entry
$session->set(['items', 2], $patched);               // existing element

// on a map, an integer segment is the key of its digits - a PHP array
// keyed by ids is stored as a map (unless they run 0, 1, 2... in order:
// PHP takes that for a list, see "A basket"):
$session->set('seen', [10 => 'a', 20 => 'b']);
$session->get(['seen', 10]);                         // 'a'
```

An integer segment is exact over the whole PHP integer range, from
`PHP_INT_MIN` to `PHP_INT_MAX`: on a map, 2^53 and 2^53 + 1 are two keys
with their lock of their own. As a list index, an integer no list can
reach (past 2^53, negative) is outside the list like any other: a read
finds nothing, a write throws as described below.

Arrays are never *created* by index - build lists with `append()`, then
address their elements with integer segments. A list with entries is
never replaced by a write below it: a string segment below the list, or
an integer that is not one of its elements, throws an `Ovos\Exception`
that names the path and where the list is, and nothing is changed. A
scalar or an empty list in the way is replaced by the maps the path
needs; an integer segment there, as below a missing value, makes the map
key of its digits (`set(['e', 0], 'x')` on an empty list stores
`{"0": "x"}`). A `remove()` of such a path removes nothing.

The document's root is always a map: `set([], [])` (or an empty
`ArrayObject`) writes the empty map, a list with entries as the root
throws. A path segment cannot start with a space: RedisJSON drops leading
spaces from a key in a path, so the path would address another key -
every call that takes such a path throws. Keys that start with a space
inside a value written whole are kept as they are. JSON carries only
UTF-8: a path segment that is not UTF-8, and a key that is not UTF-8
inside a value, throw an `Ovos\Exception` that names the path (its bytes
past ASCII shown as `\xNN`) before anything is sent. A string *value*
that is not UTF-8 is stored, as a leaf (see Value encoding).

A write never passes for done when it did not happen. It throws an
`Ovos\Exception`, and changes nothing, when:

- the value and its path would nest deeper than RedisJSON keeps: 127
  containers, the root map and the maps of the path included - refused
  before anything is sent; so is a value that never ends (an array that
  holds a reference to itself, a `Storable` among its own fields, a
  `JsonSerializable` whose form is again a new one of its kind);
- the path names `__class` or `__php_serialized__` inside a stored object
  (see Value encoding);
- `increment()` is given an infinite or undefined number (`INF`, `NAN`) -
  refused before anything is sent - or the result would leave the range
  of numbers (an integer past 2^63 - 1, a float past its largest value):
  the value stays as it was;
- Redis does not do the write, or hands back an error reply for it;
- the call reaches no server: there is no connection, or the function
  library could not be loaded.

An error phpredis raises itself - `OOM` at the memory limit, a read
timeout - arrives as a `RedisException` instead. A write to an ended id is still dropped without
an exception (see below). A call that took the connection's read timeout
closes the connection, so its late reply is never read as the next
call's answer.

Session ids stay out of stack traces, also with
`zend.exception_ignore_args = 0`, which keeps the arguments of each call
in a trace: every parameter of the store, the handler and the session
lock that holds an id, a key, a script's arguments or a closure over them
is marked `#[\SensitiveParameter]`. A `RedisException` (or
`RedisClusterException`) from the session store is a copy of phpredis'
own, of the same class, message and code, made in a frame that holds no
id, and without the original as its previous exception, whose frames hold
the keys. A lock call that fails is logged, not thrown, and the session
lock logs such a copy made without the arguments of any frame: the lock
methods it takes from the cache's MemoLock hold the lock id unmarked. A
subclass that overrides one of the marked methods marks its parameters
again: PHP does not carry the attribute over to an override.

Lifecycle, handler-agnostic like the rest of the path API:

```php
$session->getId();          // the active session id (null on the CLI)
$session->regenerateId();   // fresh id on login/privilege change
$session->destroy();        // logout: delete the data, continue on a fresh id
$session->isRetired();      // json: another request ended this request's id
```

Under `json`, `destroy()` and `regenerateId()` retire the old id for five
minutes: a write that reaches it afterwards, from a request that was
already running, is dropped, so the old session does not come back, and
a read reads nothing. A dropped `increment()` or `append()` returns
`null`, and `update()` returns the new value without storing it.
`regenerateId(false)` keeps the old id writable.

A request that has seen its session's document - its first call found
it, a read found a value in it, or a write of its own landed - takes a
document that is gone for a session that ended, also after the five
minutes: its writes are dropped, none of them creates the document
again, and its reads read nothing. Only an id the request issued itself
gets a new document: a new visitor's id with its first write, the new id
of `regenerateId()`, the fresh id of `destroy()` or `startFresh()`, the
fresh id that took the place of an ended cookie id (see below). A
request that removes the whole session itself (`remove('')`) starts it
again with its next write.

An id that holds nothing - no document and no mark - is ended without a
mark: a cookie can name any id, and ending one must not leave a key
behind. A `destroy()` of a session that was never written therefore
refuses nothing afterwards; a request still running on that id that
writes starts a session there. The id a regeneration moved a session to
is marked all the same when it is ended, written or not, because the
request that moved there may still write to it.

`destroy()` also ends the id that replaced its own. When another request
has already given the session a new id, a logout from a request still on
the old id ends the new id too, and the one after that, up to
`RedisJson::SUCCESSOR_STEPS` ids. A logout therefore does not lose to an id
change that happened just before it. Two limits: the old id names its
successor only while its retired mark exists (five minutes), and
`regenerateId(false)` leaves no mark, so a copy made that way is not found.
Someone who holds a session's previous id can, within those five minutes,
end the session by a logout - nothing more: the new id cannot be read
through the old one. If the session cannot be ended, `destroy()` throws,
also when the session Redis cannot be reached; `startFresh()` throws the
same way. A logout never passes for done when it did not happen.

`startFresh()` is for a request that wants to begin a session, a login, and
finds its id ended (`isRetired()`): it continues on a fresh, empty id and
leaves the id that replaced the ended one alone, because that one belongs
to the request that won. `destroy()` there would sign that request out.

A request that comes with an id another request ended before it came - a
browser that still holds the cookie because the answer to its logout or
its login never reached it, or a second tab - goes on on a fresh, empty
id. The service starts the session with its first call, and for a cookie
id that start runs the request's touch at once (the touch the call makes
anyway): when it finds the id's retired mark, the service binds a fresh
id before the call runs, and the request's first write (`set()`,
`increment()`, `append()`, an `update()`, the journey's record) sends its
cookie. A request that only reads sends no cookie and leaves the browser's
as it is, so a read the browser sent alongside a login, which comes after
the login moved the session, does not put an empty id in place of the
signed-in one. The request reads nothing, its writes land on the fresh id
and stay, and `isRetired()` is `false`. The mark is never followed: the id that replaced the ended one
is not read, written or sent, so a cookie a logout or an id change left
behind reaches nothing of the session that went on; only a `destroy()`
from that request still ends it, as a logout from a request on the old id
does. Once the mark has expired, the id is an unused id, and a request
with it starts there as on any new id.

The handler does not switch ids by itself, because it never sends a
cookie: the service asks it (`RedisJson::arrive()`) and binds the fresh id
with the call that sends its cookie (`RedisJson::replaceEnded()`), and code
that drives the handler without the service makes these two calls itself.
A request whose session starts after its headers are sent cannot send a
cookie and stays on the ended id; so does one whose first write comes after
them, and its writes are dropped.

That request, and a request on an id that another request ended while it
ran, is in this position while the mark exists. A request that had seen
the session's document stays in it after the mark has expired. In this
position a request:

- reads nothing: the data was deleted or moved to the new id;
- has its writes dropped;
- cannot take a new id: `regenerateId()` and `regenerateId(false)` return
  `false`, send no cookie and the request keeps the ended id, so it never
  hands the browser a new session for an ended one;
- can ask: `isRetired()` turns `true` once a read read nothing or a write
  was dropped because the id was ended, or `regenerateId()` was refused.
  It tells only what this request has met and asks Redis nothing; under
  `php` it is always `false`;
- gets a fresh, empty, usable id from `startFresh()` (a login) or
  `destroy()` (a logout), not by itself: when `isRetired()` is `true` and
  the request still has something to keep, the application calls one of
  them (see Login under Use cases).

Under `json`, `regenerateId()` returns `false` for three reasons: there is
no json handler (on the CLI), the headers are already sent, or the id has
ended. Only the last one means the session is over, so never decide on
`false` alone; ask `isRetired()`:

```php
if($session->regenerateId() === false && $session->isRetired())
{
	// another request ended this id: store nothing here
}
```

The move is one call, and the activity set changes in it: the old id
leaves the count, the new id of a moved session enters it. Nothing
follows that call, so once it has run, `regenerateId()` answers `true`
and sends the new id in the cookie. When the session Redis cannot be
reached, or the call fails, `regenerateId()` throws instead of answering:
the request keeps its old id and no cookie is sent. An error reply is an
answer, and the move is not asked again after one, also when phpredis
raises it as a `RedisException`: at the memory limit (`OOM`) the server
refuses the call whole. In
the call the move comes before every other write, so a server that
refuses its `RENAME` (an ACL user without it, a renamed command) leaves the
session on its old id, unmarked. Without a reply - a read timeout, a
connection lost while the call ran - the move may have run all the same,
so it is asked again, at most twice: the old id's mark names the new id,
and the move answers a second run as it answered the first. Only when no
try gets a reply does `regenerateId()` throw; the old id may be ended
then, and the browser keeps it: its next request goes on on a fresh id
(see above), and this request can call `startFresh()` or `destroy()`.

What the mark cannot do:

- After the headers are sent, `destroy()` still deletes the data but
  cannot send the new id. The browser stays on the ended id; its next
  request goes on on a fresh, empty id, unless that request starts its
  session after its own headers are sent.
- With `session.cookie_lifetime` above 0 the cookie is sent again on every
  request. A request that started before a logout and answers after it
  puts the ended id back into the browser, with the same result.
- A request that comes with the old cookie of an id change and writes,
  while the response that carries the new id is still on its way, sends
  the cookie of a fresh id; when its response arrives last, the browser
  holds that fresh, empty id. A request that only reads sends no cookie.
- The mark is a key with a lifetime, far shorter than a session's. Under
  the `volatile-ttl` eviction policy Redis evicts it before the sessions:
  the id then takes writes again, and a logout no longer finds the new id.

### Read-modify-write: update()

The safe way to modify a value based on its current state - lock, read,
apply, write (the write releases the lock and wakes waiting readers);
neither the lock nor the release can be forgotten, and an updater
exception releases the lock too:

```php
$session->update('basket', function(mixed $basket): mixed
{
	$basket['products'][] = $productId;

	return $basket;
});
```

Use `update()` for ANY read-before-write; a plain `get()` + `set()` pair
can lose parallel updates (nothing serializes the two calls).

### Manual locking

The primitives behind `update()`, for flows that span more code:

```php
$basket = $session->getLocked('basket');   // lock taken
// ... work ...
$session->set('basket', $basket);          // write + unlock + notify waiters

// bail-out path without a write:
$session->releaseLock('basket');
```

Parallel readers of a locked value wait (MemoLock Pub/Sub, no polling)
until the writer publishes. Unreleased locks are released at request
shutdown and expire after `lock_ttl_ms` even if the process dies. Under
the `php` handler `getLocked()` is a plain read - the native session-wide
lock already serializes requests.

**Writes honor locks too, atomically.** A blind `set()`/`increment()`/
`append()`/`remove()` from another request does not sail past a held
lock: the Lua side checks the lock keys in the same atomic step as the
write and refuses while one is held. The writer then waits while the
value is locked - by the holder it met, or by a request that took the
lock meanwhile - with the budget of a read: at most `wait_attempts`
waits, one that ended with a release included, the window halved after
one that ran out. Once that is spent, a write goes ahead past the other
requests' locks and a read reads what is there (availability over
strictness, the lock TTL bounds each wait). Your own locks never block
you. A lock is your own only while its key holds the token your request
took it with. A write under a lock of yours that ran out - on the path
or above it, also while the write waited for another request's lock -
throws an `Ovos\Exception` and writes nothing, whoever holds the lock
now: another request may have changed the value since.
A read under it waits for the new holder like any other request's, and
`releaseLock()` leaves it alone and answers `false`. A lock `getLocked()`
could not take, after its wait ran out, was never yours: the value is
read all the same, and a write to it waits as any other.

![Per-value locks — a waiting reader woken by Pub/Sub, and the atomic write guard](docs/session/locking.png)

**Locks are hierarchical**: a read, a write or a lock of a path waits
for the locks of the path itself, of each of its parents and of the root
(`[]`, the whole session) - a lock on `basket` covers `basket.products`.
It never waits for what lies below the path: reading, replacing or
removing `basket` while only `basket.items.p42` is locked goes ahead
without waiting (descendant locks cannot be enumerated). Taking a lock
is no different: a lock on a parent does not wait for the locks on its
children, so a locked update of a child and one of its parent can run
side by side. Mix them only when the parent's change keeps the children:
a parent update that replaces or removes them lets the child's write,
which waits for the parent's lock and then writes, bring its old part
back. Otherwise lock at the level you replace: code that replaces a
whole value and code that changes a part of it should both lock the
whole value (see *A basket*).

### List appends: append()

A pure append needs no lock at all - it is a single atomic server-side
function (like `increment()`), creating the list and missing parents when
necessary; an optional limit caps the list to its newest entries:

```php
$session->append('basket.products', $productId);        // lock-free, 1 round trip
$session->append('recent.views', $pageId, limit: 20);   // capped list
```

Reach for `update()` only when the new state depends on reading the old
one; appends and increments have atomic primitives of their own.

### Batched reads: getMany()

Several values in ONE round trip (a multi-path `JSON.GET`), keyed by the
dot-joined path - use it when a request needs more than a couple of
values:

```php
$values = $session->getMany(['user.locale', 'basket.count', 'console_auth']);
// ['user.locale' => 'de', 'basket.count' => 3, 'console_auth' => [...]]
```

Two different paths that would share a key of the answer - `['a.b']` and
`['a', 'b']` - throw an `Ovos\Exception` before anything is read; the same
path given twice is read once, under its one key.

`getMany()` reads once none of its paths is covered by another request's
lock (on the path, a parent or the root), waiting for each such lock in
turn. All of its waits share the budget of a single `get()` - at most
`wait_attempts` waits, one that ended with a release included, the window
halved after one that ran out - not one budget per path; once it is used
up, `getMany()` reads anyway.

### Magic accessors (json handler)

The magic accessors are the COMPATIBILITY layer. A magic read peeks at
the stored type: a **scalar materializes as itself** - legacy code
reading flags and ids keeps working unchanged - while a **container or a
missing value stays a lazy `Ovos\Session\Node`** proxy:

```php
$session->active_child;                     // 12 - a scalar IS its value
$session->active_child ?? 0;                // missing → 0 (__isset is a real check)
$session->basket;                           // Node - containers stay lazy
$session->basket->products->get();          // explicit terminal for containers
$session->basket->products = [1, 2];        // magic writes are write-through
isset($session->user->verified);            // JSON.TYPE
foreach($session->basket->products as $p)   // iteration materializes
```

Missing values are Nodes (not null) on purpose: the classic
lazy-create-namespace pattern (`if($session->ns === null) ...` followed
by property writes) keeps persisting through the Node instead of
silently writing into a detached object. The peek costs one extra round
trip per magic step - new code should prefer the path API
(`get()`/`set()`/`update()`/`append()`/`getMany()`), which always costs
exactly one; `$node->child('key')` forces traversal without the peek
(e.g. to call `increment()` on an existing counter).

On a Node, `$node[] = $value` is `append()`: the value goes to the end of
the list at the Node's path, a missing value or a map in the way becomes
a list as `append()` makes it, and the root throws as `append()` does. It
never writes a key `""`.

> **The truthiness landmine.** Because a missing value is a Node and PHP
> objects are always truthy, `if($session->neverSet)` is **true** under
> `json` but false under `php`. `isset()` and `??` behave identically
> under both handlers (they route through a real existence check) - so
> write `if(isset($session->flag))`, `$session->flag ?? false`, or use
> the path API (`$session->get('flag')` returns real `null`). This is
> the sharpest migration caveat after write-through.

## Use cases

Every example uses the path API, so it runs under both handlers; what is
said about locks, round trips and ended ids applies to `json`.

### Login

Change the id first, then store who signed in. A browser that comes with
an ended id is on a fresh one already when the session starts. A request
whose id another request ends while it runs (a logout in a second tab)
cannot take a new id; it starts on a fresh one:

```php
if($session->regenerateId() === false && $session->isRetired())
{
	// the id was ended elsewhere: begin on a fresh, empty id
	$session->startFresh();
}

$session->set('user', [
	'id' => $user->id,
	'email' => $user->email,
	'verified' => true,
]);
```

Later requests read only what they need: `$session->get('user.id')` is
one round trip and loads nothing else.

### Logout

`destroy()` throws when the session could not be ended, so "signed out"
is only shown when it happened:

```php
try
{
	$session->destroy();
}
catch(Throwable $exception)
{
	// the session is still there: say so and let the user try again
	return $this->error('Not signed out, please try again.');
}
```

### A basket

Store the lines as a map with one key per product, and plain arrays and
scalars inside. Each line can then be read, changed and removed by its
path, and two requests that change different lines do not wait for each
other:

```php
$line = ['basket', 'items', 'p' . $productId];

// add one piece: lock, read, write and unlock in one call
$session->update($line, function(mixed $current) use($productId, $price): array
{
	return [
		'id' => $productId,
		'price' => $price,
		'quantity' => ($current['quantity'] ?? 0) + 1,
	];
});

// a counter needs no lock
$session->increment('basket.count');

// one line, without loading the others
$quantity = $session->get(['basket', 'items', 'p' . $productId, 'quantity']);

// remove one line; remove the basket after the order
$session->remove($line);
$session->remove('basket');
```

A key such as `p42` reads better in Redis than a bare number, and it can
never be taken for a list index. A map keyed by integers is a trap: PHP
takes an array whose keys run 0, 1, 2... in order for a list, and the
session stores such an array as a JSON list. `['basket', 'items', 0]`
written by its path makes the key `"0"` of a map, but the map reads back
as that list, and once it is written whole again - by
`update('basket', ...)`, say - it is a list: from then on a write by an
integer key below it, the next one included, throws an `Ovos\Exception`
(a list with entries is in the way). A list of lines does not suit a
basket either: removing one entry moves the entries after it.

Lock at the level you replace. A lock on one line makes other requests
wait for that line and for everything below it; a request that replaces
or removes the whole `basket` does not wait for it. Code that empties the
basket and code that changes a line should both go through
`update('basket', ...)` when they can run at the same time.

### Counters and limits

`increment()` is one atomic call and returns the new value:

```php
$failures = $session->increment('login.failures');

if($failures !== null && $failures >= 5)
{
	return $this->error('Too many attempts.');
}

// after a successful login
$session->remove('login.failures');
```

`null` means the id has ended and nothing was counted.

### Recently viewed

A list that keeps its newest entries, without a lock and without reading
it first:

```php
$session->append('recent.products', $productId, limit: 20);

$recent = $session->get('recent.products') ?? [];
$latest = $session->get(['recent.products', 0]);
```

### Messages for the next page

Take the messages and empty the list in one locked step, so that two
parallel requests never show the same message twice:

```php
// the request that causes the message
$session->append('flash', ['type' => 'success', 'text' => 'Saved.']);

// the page that shows them
$messages = $session->getLocked('flash') ?? [];
$session->set('flash', []);   // writes, unlocks and wakes waiting readers
```

### A form in several steps

Each step writes its own part; the last step reads all parts in one
round trip and clears the namespace:

```php
$session->set('signup.account', $accountData);
$session->set('signup.address', $addressData);

$parts = $session->getMany(['signup.account', 'signup.address', 'signup.consent']);

if($parts['signup.consent'] === null)
{
	return $this->redirect('/signup/consent');
}

$this->createAccount($parts['signup.account'], $parts['signup.address']);
$session->remove('signup');
```

### Parallel requests of one page

A page that fires several requests at once is where the two handlers
differ most. Under `php` they run one after another; under `json` only
requests that need the same locked value wait:

```php
// request 1: a slow export, holds one value
$export = $session->getLocked('export.state');
// ... seconds of work ...
$session->set('export.state', ['done' => true, 'file' => $file]);

// request 2, at the same time: not held up by request 1
$locale = $session->get('user.locale');

// request 3, at the same time: waits for request 1, then reads its result
$state = $session->get('export.state');
```

A lock lives `lock_ttl_ms` at most. Work that takes longer than that
should store its progress with plain `set()` calls instead of holding a
lock for the whole time: once the lock has run out, the `set()` that
would release it throws an `Ovos\Exception` and writes nothing.

### Objects

Prefer arrays and scalars: they are stored as readable JSON, can be read
by path and can be indexed. Three kinds of objects are stored too, each
as a readable map that names its class under `__class`, and come back as
objects: dates, enum cases and objects whose class implements
`Ovos\Session\Storable`, `Ovos\Url` among them. Any other object is
refused with an `Ovos\Exception` that names the path and the class,
before anything is written (see Value encoding).

A class of the application's own implements `Storable` with two methods:
`toSession()` gives the object's state as data, and `fromSession()`
builds the object again from that data. The data comes from storage, so
`fromSession()` checks it and throws for anything it cannot build from;
a read then gives the stored map instead of an object. The objects inside
the data (the date below) arrive already built:

```php
use Ovos\Exception;
use Ovos\Session\Storable;

final class Cart implements Storable
{
	public function __construct(
		public readonly array $items = [],
		public readonly ?DateTimeImmutable $checkedOut = null,
	)
	{
	}
	
	public function toSession(): array
	{
		return [
			'items' => $this->items,
			'checkedOut' => $this->checkedOut,
		];
	}
	
	public static function fromSession(
		array $data,
	): static
	{
		$checkedOut = $data['checkedOut'] ?? null;
		if(is_array($data['items'] ?? null) === false
			|| ($checkedOut !== null && $checkedOut instanceof DateTimeImmutable === false))
		{
			throw new Exception('A cart holds its items and when it was checked out.');
		}
		
		return new static($data['items'], $checkedOut);
	}
}

$session->set('cart', new Cart(['A-1' => 2]));
$session->get('cart');                   // a new Cart
$session->get('cart.items.A-1');         // 2: the fields are readable by path
$session->set('cart.items.B-7', 1);      // and writable: the next read builds
                                         // a Cart with both items

$session->set('order.placed', new DateTimeImmutable());   // a date
$session->set('order.placed', time());   // the same as an indexable number
```

The class is loaded by its name when a read meets it, so a `Storable`
stored by one request is built in another that has not used the class
yet; an anonymous class has no name to load and is refused. A read builds
a new object every time: a change to it is stored by `set()`.

The `php` handler stores objects as PHP serializes them, every class
alike; a `Storable` class works under both handlers.

### Who is online

```php
$online = $session->countActive();          // last 5 minutes
$today = $session->countActive(86400);

// with the index: the sessions of signed-in users
$signedIn = $session->index()?->count('@authenticated:{true}');
```

### What a call throws

| Situation | What the caller gets |
|---|---|
| a write below a list with entries, a value nested too deep, `INF`/`NAN`, an increment past the range of numbers, a path segment starting with a space | `Ovos\Exception`, nothing changed |
| a write that reached no server: no connection, the function library not loaded | `Ovos\Exception`, nothing changed |
| a write under a lock of this request, on the path or above it, that ran out | `Ovos\Exception`, nothing changed |
| two paths of one `getMany()` that share a key of the answer | `Ovos\Exception`, nothing read |
| the memory limit (`OOM`), a read timeout | a copy of phpredis' `RedisException`, without its trace (see above) |
| a logout or an id change that could not be done | an exception, never a silent success |
| a write to an id that another request ended | no exception: the write is dropped, `increment()` and `append()` return `null`, `isRetired()` turns `true` |
| a read of an id that another request ended | no exception: the read reads nothing (`null`, `false` from `has()`), `isRetired()` turns `true` |

## Journey: timeline and navigation path

Each session document can record what the user did - custom actions
(called manually from application code) and requests - and replay them as
a timeline / navigation path:

```php
$session->addAction('ticket bought', ['ticket' => $id]);
$session->addAction('signed up for newsletter');
$session->addRequest('GET', '/tickets/42');   // or journey.requests: yes

$session->getJourney();
// [
//   ['t' => 1783333632, 'type' => 'request', 'method' => 'GET', 'url' => '/tickets/42'],
//   ['t' => 1783333640, 'type' => 'action', 'action' => 'ticket bought', 'data' => ['ticket' => 42]],
// ]
```

Appends are atomic (`JSON.ARRAPPEND` + trim in one server-side function)
and the array is capped at `journey.limit` entries.

The record `journey.requests` makes when the session starts is the one
journey write that cannot fail a request: when it cannot be written - at
the memory limit, without a connection - the request goes on without it,
as with the journey off. `addRequest()` and `addAction()` called by the
application throw like any other write.

## Active users

Every request that touches a session with a document stamps
`<prefix>:activity` (in the same call as the TTL slide - no extra round
trip). An id without a document is not stamped, so a stream of requests
with new cookie ids adds nothing to the set: a session counts from the
write that creates its document, which costs one more call when the
request's touch came before it. Removing every value leaves the document
(its `__meta` stays), so such a session still counts until it expires;
`remove('')` deletes the document itself. An ended id is not stamped again: a
request still running on it after a logout does not count it back in.
Counting is one `ZCOUNT`:

```php
$session->countActive();      // sessions active in the last 5 minutes
$session->countActive(3600);  // ... the last hour
```

Returns `null` under the `php` handler (it cannot know).

## Garbage collection

PHP's session GC (`session.gc_probability` / `gc_divisor` / `gc_maxlifetime`)
does **not** apply to the json handler - the native machinery is bypassed.
**Redis key expiration is the garbage collector**, and every key the handler
creates carries a TTL by construction:

- the **document**: every write function (`session_set` / `session_increment`
  / `session_append` / `session_remove` / `session_rename`) ends with
  `PEXPIRE lifetime`, a write that creates the document sets it in the same
  call, and the once-per-request `session_touch` slides it on reads too - a
  session lives exactly `lifetime` past its last activity, then Redis
  expires it;
- **locks**: always `SET ... PX lock_ttl_ms` - a crashed holder's lock
  self-collects within milliseconds;
- the **retired mark** of a destroyed or renamed id: set with a lifetime of
  `RETIRED_SECONDS`, after which the id is an unused id again for a
  request that has not seen its document;
- the **activity sorted set** deliberately has *no* TTL (a `volatile-*`
  eviction policy can then never evict it); its stale members are trimmed
  opportunistically - on every `countActive()` and on ~1% of touches - so it
  stays bounded by the sessions active within one `lifetime` window. For a
  deterministic sweep (e.g. on a low-traffic site, where opportunistic
  trimming has nothing to ride on), cron the CLI action:

  ```bash
  php cli.php system sessions gc   # Session::gc() - trims the activity index
  ```

**Eviction policy** on the session Redis: session keys carry TTLs, so under
memory pressure `volatile-lru`/`volatile-ttl` may evict *live* sessions early
(users logged out) - the same exposure the phpredis save handler always had.
On a dedicated session instance prefer `noeviction` with adequate
`maxmemory`; on an instance shared with a cache, `volatile-ttl` is a
reasonable compromise (short-lived cache entries are evicted long before
day-long sessions), but it also evicts the five-minute retired marks long
before the sessions (see the lifecycle part above): a request that had
seen the session's document still takes it for ended, a later one with
the old cookie finds an unused id.

At the memory limit under `noeviction`, a logout still gets through:
ending an id (`session_end`), removing a value (`session_remove`), the
touch of a request (`session_touch`) and the release of a lock run there
(the functions carry `allow-oom`, and the libraries must have been loaded
before the limit was reached), and so do the reads (they write nothing);
writes that add values are refused: `set()`, `increment()` and
`append()` throw a `RedisException` (`OOM`), and so does
`regenerateId()`, whose move writes the mark: the server refuses the move
whole, the session stays on its old id and the move is not asked again.
What runs there grows
nothing for an id without a document: its
touch stamps no activity, and ending it writes no mark - except for an id
a regeneration's mark names, at most one mark for each such mark. With
`journey.requests` on, the record of the request is refused there too,
and the request goes on without it, so a logout gets through the service
as well.

## Clearing all sessions

```bash
php cli.php system sessions clear   # Session::flush()
```

ends every session of the project and deletes nothing else: it deletes by
key prefix, a few hundred keys at a time (`SCAN` with `MATCH`, then
`UNLINK`), never the whole database.

- `json`: every key under `<prefix>:` on the `connection`: the documents,
  the value locks, the retired marks and the activity sorted set (see the
  storage layout). A search index stays; it holds no documents then and
  takes in the new ones as they are written. Without a `connection` block
  the command throws.
- `php` with the phpredis save handler (`save_handler: redis`): the keys
  phpredis writes under the prefix of each entry of `save_path`,
  `<prefix><id>` and `<prefix><id>_LOCK`, on the server and in the
  database that entry names. A key whose name after the prefix holds a
  `:` is no session of that prefix and stays: under the prefix `APP:`,
  `APP:SHOP:<id>` belongs to another project. The
  prefix is read as phpredis reads it: the `prefix` option, URL-decoded,
  exactly as written, because phpredis puts the session id right behind
  it (`prefix=MYAPP_SESSION:` gives `MYAPP_SESSION:<id>`); without the
  option it is `PHPREDIS_SESSION:`. The `connection` block plays no part
  here. The servers are read in the forms phpredis connects with:
  `tcp://`, `tls://` or `ssl://` and a host, a host without a scheme
  (`//host:port`, or `host:port`, whose options follow a `/`:
  `host:port/?prefix=...`), and a socket (`unix:///path`, `unix:/path`,
  `/path`). A `save_path` with an entry whose `prefix` is empty (the keys
  are then bare session ids) or that names its server in any other form
  (a host name without a port included) stops the command before
  anything is deleted.
- `php` with any other save handler (`files`, `rediscluster`, none set):
  nothing is cleared, and the command reports an error.

The command reports "Sessions cleared." only when every key it was to
delete is gone, and "Error clearing sessions." otherwise. Under `json`, a
request running at that moment that had already seen its session's
document takes it for ended: its writes are dropped and `isRetired()`
turns `true`; one that had not may start a session with its next write.
Under `php`, a request running at that moment may write its session back
with its next write; the phpredis save handler with `locking_enabled: 1`
skips the write-back of a request whose lock key is gone.

A prefix is only the beginning of a key name: a project that shares a
database with other projects gives its sessions a prefix of its own. The
json handler puts the colon behind the prefix itself; a phpredis prefix
ends with one as well, because with `prefix=APP` the keys of `APP2:...`
start with it too. On one database, no project's prefix may start with
the prefix of a json project followed by a `:` (`APP` beside
`APP:SHOP`): the json handler clears every key under `<prefix>:`, so
clearing `APP` would end the sessions of `APP:SHOP` as well.

After an upgrade that changes the stored form of the sessions, run the
command once, after the new code is live: a request served by the old
code still writes the old form.

## Value encoding

- scalars, lists, maps → plain JSON, readable by path
- a string that is not UTF-8 (binary) → a leaf,
  `{"__php_serialized__": "<base64>"}` (JSON cannot carry it), read back
  as the same string
- `ArrayObject` (incl. `Ovos\ArrayObject`) and `stdClass` → a JSON
  **object**, readable by path, read back as a PHP **array**
- `JsonSerializable` → the value its `jsonSerialize()` returns, asked
  once and stored by these same rules (its keys escaped, its objects
  stored as their kind is or refused), read back as that value is; a
  `jsonSerialize()` that returns the object itself is refused
- `Storable` → its fields beside its class name:
  `{"__class": "Ovos\\Url", "components": ["account", "orders"], "locale": null, "relative": false}`
- `DateTimeImmutable`, `DateTime` →
  `{"__class": "DateTimeImmutable", "time": "2026-07-06T12:34:56.123456+02:00", "timezone": "Europe/Vienna"}`:
  ISO 8601 with microseconds, and the zone's name, abbreviation or offset
  (`+05:30`); read back as exactly that class with the same instant and
  zone. A subclass of either is stored, and read back, as the one it
  extends
- an enum case → `{"__class": "App\\Status", "case": "Active"}`, by its
  name, a backed case too
- any other object, a closure, a resource → refused: `Ovos\Exception`,
  naming the path and the class, before anything is sent

A read builds the objects again, the innermost first: a map whose
`__class` names a class that implements `Storable` becomes
`TheClass::fromSession($fields)`, the fields being the map without
`__class`. A class that is not loaded yet is loaded by its name, but only
a name made of class name characters reaches the autoloader. A map that
builds nothing reads back as the stored map, `__class` included: a name
that is no string, no class name or no class, a class whose loading
throws (in the autoloader or in a file it includes), a class that does
not implement `Storable`, fields its `fromSession()` throws for, a date
or an enum case that does not hold. `Ovos\Url::fromSession()` throws for
components that would take the URL to another site: an empty component
beside others, a `/`, a `\` or a control character in a component, and a
`:` in the first component of a relative `Url`; the `Url` of a browser's
request holds none of these. Nothing else is instantiated, and nothing
in a session is unserialized into an object: `unserialize()` gets only
the payload of a string leaf that starts as a serialized string, with no
class allowed, and reads that one string; a payload with anything after
it, and any other leaf, reads back as the stored map.

A stored array may hold any keys, `__class` and `__php_serialized__`
included (a form field `address[__class]`, a decoded JSON body). Such a
key is stored with a `~` in front; a key that is one of the two with `~`s
in front gets one more, and every read takes one off. So
`['__class' => 'Ovos\Url']` is stored as `{"~__class": "Ovos\\Url"}` and
`['~__class' => 1]` as `{"~~__class": 1}`. Every other key is stored as
it is, and only the library writes the two keys bare, so every array
reads back exactly as it was written, builds no object and reads no leaf,
also when the key is written by its path (`set('form.__class', ...)`).
Paths follow the same rule: `get('form.__class')` reads the
application's key, and on a stored object `get('cart.__class')` gives
`null`. A stored object's map keeps the two keys to itself: a write by
path that names either of them inside a stored object
(`set('cart.__class', ...)`, `increment()`, `append()`, a Node's write)
throws an `Ovos\Exception` and changes nothing, checked in the same step
as the write; the object is changed through its other fields, or written
whole. A stored map that holds one of the two keys both bare and with one
`~` in front (a planted one, or a binary string's leaf that a write by
path reached into) builds nothing and reads back with its keys as they
are stored, `~` included, so neither value is lost. The documents an index search returns (see below) are the stored
JSON: objects as their maps, escaped keys with their `~`.

Upgrading from a version that stored objects as serialized leaves:

- a leaf of an object, `{"__php_serialized__": "<base64>"}`, reads back
  as that map until its session expires; nothing in it is unserialized;
- an application that stores objects of its own lets their classes
  implement `Storable`, or stores their data; until then such a write
  throws. Dates, enum cases and `Ovos\Url` need nothing;
- arrays stored before the upgrade hold their keys unescaped: an array
  whose `__class` names a `Storable` class with fields that class
  accepts is built as that object until its session expires. An
  application that stored visitors' input as arrays in the session ends
  the sessions at the upgrade, or makes the `fromSession()` of its
  classes refuse what a visitor could send;
- an `allowed_classes` key left in the config is ignored and can go.

Flash messages are not affected (see the migration notes).

## Searching sessions: the RediSearch index

With the RediSearch module, the session documents can be indexed and
queried - "who is logged in", "sessions of user X", "sessions created
today". The schema is **per project**: the config maps field aliases to
document paths and index types:

```yaml
session:
  index:
    enabled: yes              # REQUIRES the session connection on DATABASE 0
    # name: MYAPP_SESSION:index
    fields:                   # alias: {path, type, sortable}
      authenticated:
        path: console_auth.authenticated
        type: tag             # exact values: @authenticated:{true}
      email:
        path: user.email
        type: text            # full-text: @email:(mg*)
      created:
        path: __meta.created
        type: numeric         # ranges: @created:[1783000000 +inf]
        sortable: yes         # enables SORTBY created
```

```php
$index = $session->index();                          // null when disabled
$index->count('@authenticated:{true}');              // logged-in sessions
$result = $index->search('@created:[' . (time() - 3600) . ' +inf]',
	limit: 50, sortBy: 'created', ascending: false); // newest sessions first
// $result = ['total' => int, 'sessions' => [sid => document array]]

$result = $index->searchIds('@authenticated:{true}', limit: 1000);
// ['total' => int, 'ids' => [sid, ...]] - NOCONTENT, no document payloads
```

The index is created on first use and self-heals when it vanishes
(deploy, `FLUSHDB`) **and when the schema drifts**: `ensure()` compares
the live index (field paths, types, sortability) against the config, so
editing `index.fields` recreates the index instead of quietly serving
searches against the old shape (redis re-indexes the documents in the
background). Documents are indexed as they are written. **Hard
constraint**: RediSearch only indexes **database 0** - `ensure()` refuses
any other database loudly. Locks, the activity set and the retired marks
under the same prefix are not JSON and are skipped by the index
automatically.

## Migration notes (php → json)

Compatibility is at the **config level**: projects stay on `handler: php`
untouched until their call sites are migrated. The semantic differences:

1. **Write-through, no write-back.** Mutating a fetched value does NOT
   persist it - `set()` it back. In-place patterns like
   `$session->auth->return_url->setLocale(null)` must become
   read → modify → `set()`:
   `$url = $session->get('auth.return_url'); $url->setLocale(null);
   $session->set('auth.return_url', $url);`. The magic read
   `$session->auth->return_url` is a lazy Node, as for any map: its
   `get()` builds the `Url`, and its scalar fields read as values
   (`$session->auth->return_url->relative`).
   Objects the application stores of its own classes implement
   `Storable` (see Objects); any other object is refused on write.
2. **No by-reference binding.** `$x = &$session->ns` (and lazy
   `new ArrayObject` namespace creation) becomes the path API:
   `$session->get('ns.key')` / `$session->set('ns.key', $v)` - and any
   read-before-write becomes `$session->update('ns.key', fn($v) => ...)`.
   Magic reads of SCALARS keep working as-is (the accessor materializes
   them); calling `ArrayObject` methods (`exchangeArray`, `getArray`) on
   a namespace fails loudly on the Node and marks a call site to migrate.
3. **`exchangeArray([])` to clear** becomes `$session->remove('ns')`.
4. **ArrayObjects come back as arrays** (see encoding above).
5. **Dots in keys**: the dotted-string path form splits on `.` - use the
   array form (`['ns', 'key.with.dots']`) for such keys.
6. **Truthiness**: `if($session->neverSet)` is TRUE under json (missing
   values are Node objects, and objects are truthy) - use `isset()`,
   `??` or the path API, which behave identically under both handlers.
7. `Ovos\View\Helper\Messages` (flash messages) works with both
   handlers and stores each message as a map of its fields (type,
   description, title, raw), not as an object; views still receive
   `Message` objects - no changes needed in views. A message stored by
   an earlier version as an object is read as such under `php`; under
   `json` its serialized leaf is left out.
