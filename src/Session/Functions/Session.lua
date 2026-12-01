--[[
	Redis JSON Session Functions

	A session is a single RedisJSON document; values are read and written
	at nested paths, so parallel requests only touch what they use.
	All writes slide the session expiration (ttl_ms) and stamp the document
	creation time into a reserved "__meta" object on first write.

	Write functions accept keys after the document key and refuse to write
	while one of them exists, returning a "__locked__:<n>" marker instead
	(n = the 0-based index among those keys). The handler passes the id's
	retired mark first - a refusal there drops the write - and then the
	value's foreign lock keys - the caller waits for that lock and retries.
	On a Redis Cluster every key passed to a function must share the
	document's hash slot (hashtag prefixes).

	@author Marcin Gil <mg@ovos.at>
]]

-- Builds a RedisJSON path from decoded segments: strings use bracket
-- notation (any character is allowed in a key), numbers address json
-- array elements - the path travels as ONE cjson argument so the
-- number/string distinction survives the wire
local function session_path(segments, first, last)
	local path = '$'
	for i = first, last do
		local segment = segments[i]
		if type(segment) == 'number' then
			path = path .. '[' .. segment .. ']'
		else
			segment = segment:gsub('\\', '\\\\'):gsub('"', '\\"')
			path = path .. '["' .. segment .. '"]'
		end
	end

	return path
end

-- Creates the session document when missing, stamping its creation time
local function session_ensure_root(key, now)
	if redis.call('EXISTS', key) == 0 then
		redis.call('JSON.SET', key, '$',
			'{"__meta":{"created":' .. now .. '}}')
	end
end

-- Ensures every intermediate segment is an object; anything else in the
-- way is overwritten (PHP-like auto-vivification). Numeric steps are
-- left alone: they address EXISTING array structure - arrays are
-- created through appends, never vivified by index
local function session_ensure_parents(key, segments, last)
	for i = 1, last do
		if type(segments[i]) ~= 'number'
			and type(segments[i + 1]) ~= 'number'
		then
			local path = session_path(segments, 1, i)
			local types = redis.call('JSON.TYPE', key, path)
			if types == false or #types == 0 or types[1] ~= 'object' then
				redis.call('JSON.SET', key, path, '{}')
			end
		end
	end
end

-- The "__locked__:<n>" marker when one of the refusing keys (KEYS[first..])
-- exists - a write must not revive a retired id nor sail past a value
-- lock taken by another request (the caller filters out its own locks);
-- nil when free
local function session_locked(keys, first)
	for i = first, #keys do
		if redis.call('EXISTS', keys[i]) == 1 then
			return '__locked__:' .. (i - first)
		end
	end

	return nil
end

-- Sets a JSON-encoded value at a nested path, creating missing parents
-- keys: [document, lock...] args: [ttl_ms, now, value, path_json]
local function session_set(keys, args)
	local locked = session_locked(keys, 2)
	if locked then
		return locked
	end

	local key = keys[1]
	local ttl_ms = tonumber(args[1])
	local now = tonumber(args[2])
	local value = args[3]
	local segments = cjson.decode(args[4])

	if #segments == 0 then
		-- a root write replaces the whole document
		redis.call('JSON.SET', key, '$', value)
	else
		session_ensure_root(key, now)
		session_ensure_parents(key, segments, #segments - 1)
		redis.call('JSON.SET', key,
			session_path(segments, 1, #segments), value)
	end

	redis.call('PEXPIRE', key, ttl_ms)

	return 1
end
redis.register_function('[prefix]session_set', session_set)

-- Atomically increments a numeric value at a nested path, creating it
-- (and missing parents) when necessary; returns the new value as JSON
-- keys: [document, lock...] args: [ttl_ms, now, by, path_json]
local function session_increment(keys, args)
	local locked = session_locked(keys, 2)
	if locked then
		return locked
	end

	local key = keys[1]
	local ttl_ms = tonumber(args[1])
	local now = tonumber(args[2])
	local by = args[3]
	local segments = cjson.decode(args[4])

	session_ensure_root(key, now)
	session_ensure_parents(key, segments, #segments - 1)

	local path = session_path(segments, 1, #segments)
	local types = redis.call('JSON.TYPE', key, path)
	if types == false or #types == 0
		or (types[1] ~= 'integer' and types[1] ~= 'number')
	then
		redis.call('JSON.SET', key, path, '0')
	end

	local result = redis.call('JSON.NUMINCRBY', key, path, by)
	redis.call('PEXPIRE', key, ttl_ms)

	return result
end
redis.register_function('[prefix]session_increment', session_increment)

-- Appends a JSON-encoded entry to an array at a nested path (used for the
-- "__journey" timeline), trimming it to the last "limit" entries (0 = no
-- limit); returns the array length
-- keys: [document, lock...] args: [ttl_ms, now, limit, entry, path_json]
local function session_append(keys, args)
	local locked = session_locked(keys, 2)
	if locked then
		return locked
	end

	local key = keys[1]
	local ttl_ms = tonumber(args[1])
	local now = tonumber(args[2])
	local limit = tonumber(args[3])
	local entry = args[4]
	local segments = cjson.decode(args[5])

	session_ensure_root(key, now)
	session_ensure_parents(key, segments, #segments - 1)

	local path = session_path(segments, 1, #segments)
	local types = redis.call('JSON.TYPE', key, path)
	if types == false or #types == 0 or types[1] ~= 'array' then
		redis.call('JSON.SET', key, path, '[]')
	end

	local lengths = redis.call('JSON.ARRAPPEND', key, path, entry)
	local length = lengths[1]
	if limit > 0 and length > limit then
		redis.call('JSON.ARRTRIM', key, path, length - limit, length - 1)
		length = limit
	end

	redis.call('PEXPIRE', key, ttl_ms)

	return length
end
redis.register_function('[prefix]session_append', session_append)

-- Deletes the value at a nested path; never creates the document or a
-- parent; returns the number of deleted values
-- keys: [document, lock...] args: [ttl_ms, path_json]
local function session_remove(keys, args)
	local locked = session_locked(keys, 2)
	if locked then
		return locked
	end

	local key = keys[1]
	local ttl_ms = tonumber(args[1])
	local segments = cjson.decode(args[2])

	local deleted = redis.call('JSON.DEL', key,
		session_path(segments, 1, #segments))
	redis.call('PEXPIRE', key, ttl_ms)

	return deleted
end
redis.register_function('[prefix]session_remove', session_remove)

-- Moves a session document to a new id (session id regeneration); with a
-- third key, the old id's retired mark is set first, whether or not there
-- is a document to move. The mark holds the new id (the third argument),
-- so that ending the old id later can end the new one too; a caller that
-- passes no new id gets '1', which names no id. When that mark already
-- exists, another request has ended the old id: nothing is moved or
-- created and -1 is returned
-- Multi-key: on a Redis Cluster all keys must share a hash slot
-- keys: [old document, new document, retired mark?]
-- args: [ttl_ms, retired_ms?, new_id?]
local function session_rename(keys, args)
	local old_key = keys[1]
	local new_key = keys[2]
	local ttl_ms = tonumber(args[1])

	if keys[3] then
		if redis.call('EXISTS', keys[3]) == 1 then
			return -1
		end

		redis.call('SET', keys[3], args[3] or '1', 'PX', args[2])
	end

	if redis.call('EXISTS', old_key) == 0 then
		return 0
	end

	redis.call('RENAME', old_key, new_key)
	redis.call('PEXPIRE', new_key, ttl_ms)

	return 1
end
redis.register_function('[prefix]session_rename', session_rename)

-- Copies a session document to a new id and keeps the old one (an id
-- regeneration that leaves the old id usable). The mark check and the copy
-- are one step: when the old id's retired mark exists, another request has
-- ended it, nothing is created and -1 is returned. 0 when there is no
-- document to copy, 1 after the copy
-- keys: [old document, new document, retired mark] args: [ttl_ms]
local function session_copy(keys, args)
	if redis.call('EXISTS', keys[3]) == 1 then
		return -1
	end

	if redis.call('COPY', keys[1], keys[2]) == 0 then
		return 0
	end

	redis.call('PEXPIRE', keys[2], args[1])

	return 1
end
redis.register_function('[prefix]session_copy', session_copy)

-- Ends a session id in one step: sets its retired mark, deletes its
-- document and removes it from the activity set. A mark that is already
-- there keeps its value, which may be the id a rename moved the session
-- to, and only gets a fresh lifetime. Returns the value the mark holds
-- afterwards, always a string: a caller can tell it from a failed call
-- keys: [document, retired mark, activity] args: [retired_ms, value, session_id]
local function session_end(keys, args)
	local previous = redis.call('GET', keys[2])
	if previous then
		redis.call('PEXPIRE', keys[2], args[1])
	else
		redis.call('SET', keys[2], args[2], 'PX', args[1])
	end

	redis.call('UNLINK', keys[1])
	redis.call('ZREM', keys[3], args[3])

	return previous or args[2]
end
redis.register_function('[prefix]session_end', session_end)
