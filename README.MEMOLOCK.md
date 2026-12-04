# MemoLock - Cache Stampede Protection

MemoLock prevents **cache stampedes** - a critical production issue where many
concurrent requests try to rebuild the same expired cache key at the same time,
overwhelming the database.

See also: [README.CACHE.md](README.CACHE.md) for general cache usage.

## The problem: cache stampedes

Consider a popular cache key like "all job categories" that expires every 60
seconds. At the moment it expires:

**Without MemoLock:**
```
Request 1 → cache miss → queries database → rebuilds cache
Request 2 → cache miss → queries database → rebuilds cache  (wasted)
Request 3 → cache miss → queries database → rebuilds cache  (wasted)
Request 4 → cache miss → queries database → rebuilds cache  (wasted)
...50 more requests all hitting the database simultaneously
```

This causes a **thundering herd**: the database gets hammered with identical
queries, response times spike, and the system may become unresponsive.

**With MemoLock:**
```
Request 1 → cache miss → acquires lock → queries database → rebuilds cache → releases lock
Request 2 → cache miss → waits for lock → gets cached value from Request 1
Request 3 → cache miss → waits for lock → gets cached value from Request 1
Request 4 → cache miss → waits for lock → gets cached value from Request 1
...50 more requests all get the value without touching the database
```

Only one request does the work. Everyone else waits and benefits from the result.

![MemoLock - without vs with: one request rebuilds, the rest wait on Pub/Sub](docs/cache/memolock.png)

## How it works

Two backends are supported:

| Backend | Lock mechanism | Wait mechanism | Scope |
|---------|---------------|----------------|-------|
| **Redis** | Distributed Redis lock | Pub/Sub subscription | All workers/servers |
| **APCu** | In-process lock | Randomized backoff polling | Single worker |

**Redis MemoLock** is ideal for production - it coordinates across all PHP workers
and servers using Redis Pub/Sub. When the lock holder calls `set()`, it publishes
a notification and all waiting requests receive the cached value simultaneously.

**Redis Cluster:** MemoLock works on a cluster store too - the lock routes to
the node owning the lock key and the release notification is broadcast
cluster-wide. The queue (Pub/Sub) connection must be a standalone `redis`
connection pointed at a node of **the same cluster** (a classic PUBLISH never
reaches a different Redis instance); see README.CACHE.md for the configuration.

**Keys and channels:** a lock is the key `<prefix>:<id>:lock`; its release
is published on `memolock:<sha256>`, the SHA-256 of `<prefix>:<id>:channel`.
The hash keeps what the lock guards (a session id, a cache key) out of the
channel's name, so a casual listener does not read it there; a listener
who guesses a name can still hash it and match the channel. The release
runs at the memory limit too (`allow-oom`): a lock left to its TTL there
would stall its waiters. A Redis command that timed out closes its
connection before the next one is sent, so its late reply is never read as
another command's answer; a lock whose `SET NX` timed out is not taken as
held - it may exist on the server and expires by its TTL.

**How a waiter waits:** it subscribes to the lock's channel first and looks
at the lock after, so a release published between its first look and its
subscription is seen at once instead of waited out. A message on the
channel only wakes it: it looks at the lock again and, while another
process still holds it (its holder, or one that took it over meanwhile),
waits on for what is left of the same time - a stray `PUBLISH` neither
ends the wait nor lets a cache waiter compute. A crashed holder never
publishes, so no wait runs much past the TTL the lock had at the last look.
A waiter has `wait_attempts` attempts, and only a wait without news spends
one: it ran its whole time with the lock held, or Redis could not say. A wait
that saw the lock go, after which another waiter took it first, spends none:
each of those means a holder finished, so a queue longer than `wait_attempts`
is served in turn and no waiter gives up beside a holder that is still at
work. A lock nobody releases still ends after `wait_attempts` waits.
After every wait the queue connection is closed, so a connection that may
hold an unread reply is never used again; the next wait of the same process
connects anew (a TCP connect and a `SELECT`). Besides the `PTTL` that finds
the lock held, a wait sends two `SUBSCRIBE` to the channel (one ahead of the
look, and the one by which phpredis enters its read loop), a `PTTL` once
subscribed and one for each message heard, and no `UNSUBSCRIBE`: the
connection is closed instead. Reading or writing a lock that is free costs
nothing more.

**APCu MemoLock** is simpler - it uses a local lock with short randomized backoff
retries. Good for per-worker caches where distributed coordination isn't needed.

## Using MemoLock (you probably already are)

MemoLock is **integrated into the cache stores** and **enabled by default**. If
you use `get()` with a resolver, MemoLock is protecting you automatically:

```php
// MemoLock protects this automatically:
$value = $cache->get(
    'popular-key',
    resolver: fn() => $this->expensiveQuery(),
    ttl: 60,
);
```

The traditional get/set flow is also protected when queueing is enabled:

```php
// MemoLock also protects the window between get() and set():
if($cache->get('key') === null)
{
    $value = $this->expensiveQuery();
    $cache->set('key', $value, ttl: 60);
    // Lock is released automatically when set() completes
}
```

## Per-call overrides

### Skip queueing for a specific call

For non-critical keys where stampede isn't a concern:

```php
$value = $cache->get(
    'key',
    resolver: fn() => $this->cheapQuery(),
    queue: false,   // No lock, no waiting
);
```

### Custom lock TTL

For slow operations (API calls, image processing), increase the lock duration
so waiters don't give up too early:

```php
// Redis: lock TTL in milliseconds
$value = $cache->get(
    'external-api-result',
    resolver: fn() => $this->callSlowExternalAPI(),
    queueLockTtlMs: 10000,   // 10 seconds
);

// APCu: the same milliseconds - its lock rounds them up to whole seconds
$value = $cache->get(
    'key',
    resolver: fn() => $this->computation(),
    queueLockTtlMs: 5000,
);
```

**How to choose the lock TTL:**
- Set it to the expected maximum time your resolver needs to complete.
- **Too low**: waiters time out and rebuild in parallel (defeats the purpose).
- **Too high**: if the lock holder dies, others wait longer before retaking the lock.
- Default: 2000ms for Redis, 1s for APCu - good for typical database queries.

## Manual lock control

For advanced scenarios where you need explicit control over the lock lifecycle.

### Lock, compute, set

Most of the time you don't need it: `get()` without a resolver, with the queue
on, already holds the lock for you when it returns `null`:

```php
if(($value = $cache->get('key', queue: true)) === null)
{
    // null: this process holds the lock - the others wait for it
    $value = $this->expensiveWork();
    $cache->set('key', $value, ttl: 60); // Set value AND release lock
}
```

With the lock in your own hands, `lockAndQueue('key')` does the same. It
returns the cached value when another process produced it meanwhile - this
process holds **no** lock then, there is nothing to do - and `null` while this
process holds the lock:

```php
if(($value = $cache->get('key', queue: false)) === null
    && ($value = $cache->lockAndQueue('key')) === null
)
{
    // null: this process holds the lock
    $value = $this->expensiveWork();
    $cache->set('key', $value, ttl: 60); // Set value AND release lock
}
```

Both read the cache after waiting AND once more right after taking the lock
(double-checked locking): a value the holder before wrote is handed back,
never computed again. Use the return value - code that ignores it and
computes anyway runs the work again, without the lock.

### Error handling - release without setting

If you acquire a lock but can't produce a value (e.g., an error), release
the lock so others can try:

```php
if(($value = $cache->lockAndQueue('key')) === null)
{
    try
    {
        $value = $this->riskyOperation();
        $cache->set('key', $value, ttl: 60);
    }
    catch(Throwable $e)
    {
        $cache->releaseActiveLock('key');   // Release lock without setting a value
        throw $e;
    }
}
```

### Extend the lock for long-running work

If your computation takes longer than the lock TTL, renew the lock
periodically to prevent others from stealing it:

```php
if(($result = $cache->lockAndQueue('key')) === null)
{
    $result = [];
    foreach($largeDataSet as $item)
    {
        $result[] = $this->processItem($item);
        $cache->renewLock('key');   // Reset the lock TTL
    }
    $cache->set('key', $result, ttl: 300);
}
```

### Critical section (lock-only, no cache)

Use MemoLock purely as a distributed mutex to prevent parallel execution.
Nothing is ever cached under the key, so every caller reads nothing and takes
the lock in turn - pick a key no value is cached under:

```php
$cache->lockAndQueue('import:companies');
try
{
    // Only one worker can run this at a time
    $this->importCompanies();
}
finally
{
    $cache->releaseActiveLock('import:companies');
}
```

The lock is a lease, not a hard mutex. A holder that outlives `lock_ttl_ms`
without `renewLock()` loses it to the next worker, and a waiter that has
waited `wait_attempts` whole rounds while the lock stayed held runs anyway (a
round lost to another waiter is not counted) - a crashed holder must never
block everybody. Size both for the section (see *How to
choose the lock TTL*).

### Take the lock only when it is free (`tryLock()`)

For work that must run once but that nobody should wait for - the caller that
finds the lock taken simply leaves it to the holder:

```php
if($memoLock->tryLock($id))
{
    try
    {
        $this->refresh();
    }
    finally
    {
        $memoLock->releaseActiveLock($id);
    }
}
```

The stores' stale-while-revalidate (`get(stale:)`, see README.CACHE.md) elects
its one refresher this way.

### Force queueing for a single call

Override the global queue setting for one call:

```php
$wasEnabled = $cache->isQueueEnabled();
$cache->setQueueEnabled(false);

$value = $cache->get(
    'key',
    resolver: fn() => $this->compute(),
    queue: true,   // Force queue even though globally disabled
);

$cache->setQueueEnabled($wasEnabled);
```

### Locks for a batch

`getMany()` (see README.CACHE.md) takes one lock per key, through three calls:

- `lockMany($ids, $ttlMs, $lockAndLookMany)` takes the free locks without
  waiting - one pipeline of `SET NX` (one by one on a cluster), or with the
  store's second look in the same round trip; it answers the ids locked and
  what the look found.
- `waitForAny($ids, $waitMs)` waits for the release of any lock of `$ids`
  another process holds: their PTTLs first (a lock gone needs no wait, and the
  wait never outlasts the longest lock), then one wait on all of their
  channels (see *How a waiter waits*), over once one of the locks is gone.
  APCu polls with its backoff.
- `releaseMany($ids)` releases this process's locks of `$ids`, telling their
  waiters, in one round trip where it can.

The batch waits as `lockAndQueue()` does (`wait_attempts` rounds, halving,
jitter; a round that saw one of its locks go is not counted, `waitForAny()`
says so in its third argument, `$heard`) and then computes what the wait did
not bring itself.

## Standalone MemoLock (without cache stores)

You can use MemoLock directly for non-cache scenarios like file generation
or resource provisioning. Pass a `fetcher` whenever the work produces
something you can look up: it is asked after waiting, and once more right
after the lock is taken - a result that landed just before is returned
instead of being produced again. Without one, `lockAndQueue()` is a mutex
(lock-only): each waiter takes the lock in turn, and its caller releases it.
A caller that can make that look in the lock's round trip passes
`lockAndLook` - `fn(string $lockKey, string $lockValue, int $ttlMs): array`,
`[taken, look]` - and the first attempt uses it instead of `SET NX` and the
fetcher (`RedisVersioned` pipelines `SET NX` with its `HMGET`).

### Redis MemoLock

```php
$id = 'thumbnails:' . $file;
$memoLock->lockAndQueue(
    $id,
    fetcher: function(?RedisMemoLock $memoLock = null) use ($file)
    {
        // Check if the resource already exists
        clearstatcache(true, $file);
        return file_exists($file) ? true : null;  // null = needs work
    },
    resolver: function(?RedisMemoLock $memoLock = null) use ($file)
    {
        // Generate the resource
        $this->generateThumbnail($file);
        $memoLock?->debug('thumbnail created: ' . $file);
        return true;
    },
    queueLockTtlMs: 5000,
);
$memoLock->releaseActiveLock($id);
```

### APCu MemoLock

Same pattern, the lock TTL in milliseconds too (rounded up to whole seconds
by APCu's lock):

```php
$memoLock->lockAndQueue(
    $id,
    fetcher: $fetcher,
    resolver: $resolver,
    queueLockTtlMs: 2000,
);
$memoLock->releaseActiveLock($id);
```

## Configuration

MemoLock reads its settings from the cache config.

### Redis queue config

```yaml
persistent:
  queue:
    enabled: yes              # Enable/disable MemoLock for this tier
    connection: redis          # Redis connection for Pub/Sub (separate from data)
    lock_ttl_ms: 2000          # Lock duration in milliseconds
    wait_attempts: 3           # Number of Pub/Sub subscribe attempts
    debug:
      enabled: no              # Log MemoLock operations
      timeouts: no             # Log timeout events
      filename: memolock_debug # Log file name (in LOGS_DIR)
```

### APCu queue config

```yaml
perishable:
  queue:
    enabled: yes
    lock_ttl_s: 1              # Lock duration in seconds
    wait_timeout_s: 2          # Total max wait time
    backoff_min_ms: 5          # Minimum sleep between retries
    backoff_max_ms: 25         # Maximum sleep between retries
    debug:
      enabled: no
      timeouts: no
      filename: memolock_debug
```

## When to care about stampedes

**High risk** (always use MemoLock):
- Popular keys accessed by many concurrent users (homepage data, navigation)
- Expensive queries (JOINs, aggregations, full-text search)
- External API calls cached locally

**Low risk** (MemoLock still helps but less critical):
- Per-user data with few concurrent hits
- Very fast queries (simple primary key lookups)
- Rarely accessed pages

Since MemoLock is enabled by default and the overhead is minimal (one extra
Redis command per cache miss), there's no reason to disable it unless you're
debugging.

## References

1. https://blog.lucas-simon.com/how-i-took-down-my-site-and-fixed-it-with-memolock  
   Implementation in TypeScript:  
   https://github.com/demipixel/redis-memolock-node/blob/master/src/index.ts
2. https://redis.io/blog/caches-promises-locks/  
   Implementation in Go:  
   https://github.com/kristoff-it/redis-memolock/tree/master
