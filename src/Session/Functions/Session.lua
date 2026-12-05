--[[
	Redis JSON Session Functions

	A session is a single RedisJSON document; values are read and written
	at nested paths, so parallel requests only touch what they use.
	All writes slide the session expiration (ttl_ms) and stamp the document
	creation time into a reserved "__meta" object on first write.

	Paths travel as cjson lists of segments and are resolved here, where
	the type of each parent is known: an integer segment addresses an
	element of a list (0 up to its length) or the key of its digits in a
	map, a string segment the key of a map. An integer travels as a list
	that holds its digits (["5"]): a JSON number becomes a double here,
	which keeps the digits only up to 2^53.

	Write functions accept keys after the document key and refuse to write
	while one of them is held, returning a "__locked__:<n>" marker instead
	(n = the 0-based index among those keys). The handler passes the id's
	retired mark first - a refusal there drops the write - and then the
	value's lock keys, each with the token the caller took it with ('' for
	none): a lock whose key holds that token is the caller's own, any other
	held lock refuses - the caller waits for that lock and retries. A lock
	the caller sent a token for whose key holds that token no more has run
	out: the write answers "__lost__:<n>" (n counted as for "__locked__")
	and writes nothing, as the value may have changed since. Reads
	take the retired mark and check the lock keys the same way. Every write
	and read also takes a "seen" flag, '1' from a caller that has seen the
	document: for that caller a document that is gone means the id was
	ended, also once the mark has expired, so a write is refused as at the
	mark and creates nothing, and a read answers "__ended__", as every read
	does while the mark exists. A caller that has not seen the document (a
	new session) creates it with its first write. A write is planned before
	anything is written and done in one step: it answers "__conflict__:<n>"
	when a list that holds entries is in the way of the path (n = the
	segments above it), "__reserved__:<n>" when the path names a reserved
	key inside a stored object (n = the segments above the object),
	"__unwritten__" when the write did not land and "__overflow__" when an
	increment would leave the range of numbers; nothing is changed then.
	On a Redis Cluster every key passed to a function must share the
	document's hash slot (hashtag prefixes).

	@author Marcin Gil <mg@ovos.at>
]]

-- The decimal digits of an integer segment, nil for a string segment: an
-- integer is a list that holds its digits; a bare number is taken as an
-- integer too, exact up to 2^53
local function session_integer(segment)
	if type(segment) == 'table' then
		return segment[1]
	end
	if type(segment) == 'number' then
		return string.format('%d', segment)
	end

	return nil
end

-- The list element an integer's digits name, nil when the list of that
-- length has none; the number only serves the comparison, so a value past
-- 2^53, which no list reaches, is outside as well
local function session_index(digits, length)
	local index = tonumber(digits)
	if index == nil or index < 0 or index >= length then
		return nil
	end

	return index
end

-- The bracket step of a map key: any character is allowed in a key
local function session_key_step(key)
	return '["' .. key:gsub('\\', '\\\\'):gsub('"', '\\"') .. '"]'
end

-- The JSON text of a map key a segment names: an integer names the key of
-- its digits
local function session_key_json(segment)
	local digits = session_integer(segment)
	if digits then
		return '"' .. digits .. '"'
	end

	return cjson.encode(segment)
end

-- The type of the value at a path, nil when there is none
local function session_type_at(key, path)
	local types = redis.call('JSON.TYPE', key, path)
	if types == false or #types == 0 then
		return nil
	end

	return types[1]
end

-- The path of segments[1..last] in the document, nil when no value can be
-- there: an integer segment needs a list that holds its element or a map,
-- and anything else in the way holds no value below it
local function session_resolve(key, segments, last)
	local path = '$'
	for i = 1, last do
		local segment = segments[i]
		local digits = session_integer(segment)
		if digits then
			local parent = session_type_at(key, path)
			if parent == 'array' then
				local length = redis.call('JSON.ARRLEN', key, path)[1]
				if session_index(digits, length) == nil then
					return nil
				end
				path = path .. '[' .. digits .. ']'
			elseif parent == 'object' then
				path = path .. session_key_step(digits)
			else
				return nil
			end
		else
			path = path .. session_key_step(segment)
		end
	end

	return path
end

-- The 0-based index (among keys[first..]) of the first lock another
-- request holds: a lock whose key holds the token sent for it
-- (args[token_first..], '' for none) is the caller's own; nil when none
local function session_foreign(keys, first, args, token_first)
	for i = first, #keys do
		local holder = redis.call('GET', keys[i])
		if holder then
			local token = args[token_first + i - first]
			if token == nil or token == '' or holder ~= token then
				return i - first
			end
		end
	end

	return nil
end

-- The 0-based index (among keys[first..]) of the first lock the caller
-- sent a token for (args[token_first..]) whose key holds that token no
-- more: the lock ran out, and another request may have written since; nil
-- while the caller holds every lock it sent a token for
local function session_lost(keys, first, args, token_first)
	for i = first, #keys do
		local token = args[token_first + i - first]
		if token ~= nil and token ~= '' and redis.call('GET', keys[i]) ~= token then
			return i - first
		end
	end

	return nil
end

-- Whether the id is ended: its retired mark (keys[2]) exists, or the
-- caller has seen the document (seen = '1') and it is gone
local function session_ended(keys, seen)
	if redis.call('EXISTS', keys[2]) == 1 then
		return true
	end

	return seen == '1' and redis.call('EXISTS', keys[1]) == 0
end

-- The marker of a write that must not happen: "__locked__:0" when the id
-- is ended (see session_ended) - a write must not revive it;
-- "__lost__:<n>" when a lock the caller took has run out (keys[3..]: n = 1
-- and up), held by another request now or not; "__locked__:<n>" when
-- another request holds one of the value's locks; nil when the write may
-- go ahead
local function session_refused(keys, args, seen, token_first)
	if session_ended(keys, seen) then
		return '__locked__:0'
	end

	local lost = session_lost(keys, 3, args, token_first)
	if lost then
		return '__lost__:' .. (lost + 1)
	end

	local foreign = session_foreign(keys, 3, args, token_first)
	if foreign then
		return '__locked__:' .. (foreign + 1)
	end

	return nil
end

-- Whether a segment names a reserved key of the application ("__class" or
-- "__php_serialized__", which travel escaped with one "~") inside a stored
-- object, a map that holds the bare "__class": the object's map keeps that
-- key to itself, and a read of the object would never show the value
local function session_reserved(key, path, segment)
	if segment ~= '~__class' and segment ~= '~__php_serialized__' then
		return false
	end

	return session_type_at(key, path .. session_key_step('__class')) ~= nil
end

-- Plans a write at segments[1..#segments] without writing anything: the
-- path of the deepest node that stays and the index of the first segment
-- the write creates below it (#segments + 1 when the value's own place is
-- reached), with the type found there. Maps are walked into; a list is
-- walked into by an element it has; a missing value, a scalar or an empty
-- list is replaced from there on. Any other list in the way answers
-- nil and the "__conflict__:<n>" marker, n the segments above it; a
-- reserved key inside a stored object answers nil and the
-- "__reserved__:<n>" marker, n the segments above the object
local function session_plan(key, segments)
	local path = '$'
	local node = session_type_at(key, path)
	for i = 1, #segments do
		local segment = segments[i]
		local digits = session_integer(segment)
		if node == 'object' then
			if session_reserved(key, path, segment) then
				return nil, '__reserved__:' .. (i - 1)
			end
			path = path .. session_key_step(digits or segment)
		elseif node == 'array' then
			local length = redis.call('JSON.ARRLEN', key, path)[1]
			if length == 0 then
				return path, i, node
			end
			if digits == nil or session_index(digits, length) == nil then
				return nil, '__conflict__:' .. (i - 1)
			end
			path = path .. '[' .. digits .. ']'
		else
			return path, i, node
		end
		node = session_type_at(key, path)
	end

	return path, #segments + 1, node
end

-- The path of the value a planned write stores at segments[from..]: the
-- maps it creates are addressed by key
local function session_created_path(path, segments, from)
	for i = from, #segments do
		path = path .. session_key_step(session_integer(segments[i]) or segments[i])
	end

	return path
end

-- Does a planned write in ONE JSON.SET: at the planned path, the value
-- wrapped in a map for each segment from "from" on; a document it creates
-- gets its "__meta" creation stamp in the same step, and its expiration
-- right after. The value is spliced in as sent, never decoded. Answers
-- "__unwritten__" when nothing landed, nil otherwise
local function session_write(key, ttl_ms, now, segments, path, from, value)
	local wrapped = value
	for i = #segments, from + 1, -1 do
		wrapped = '{' .. session_key_json(segments[i]) .. ':' .. wrapped .. '}'
	end

	local written
	if path == '$' and from <= #segments then
		-- the document itself is (re)created: a map with its creation stamp,
		-- unless the write is to "__meta" itself
		local member = session_key_json(segments[from]) .. ':' .. wrapped
		if segments[from] ~= '__meta' then
			member = '"__meta":{"created":' .. now .. '},' .. member
		end
		written = redis.call('JSON.SET', key, '$', '{' .. member .. '}')
	else
		if from <= #segments then
			wrapped = '{' .. session_key_json(segments[from]) .. ':' .. wrapped .. '}'
		end
		written = redis.call('JSON.SET', key, path, wrapped)
	end

	if not written then
		return '__unwritten__'
	end

	redis.call('PEXPIRE', key, ttl_ms)

	return nil
end

-- Sets a JSON-encoded value at a nested path, creating missing parents
-- keys: [document, retired mark, lock...]
-- args: [ttl_ms, now, value, path_json, seen, token...]
local function session_set(keys, args)
	local refused = session_refused(keys, args, args[5], 6)
	if refused then
		return refused
	end

	local key = keys[1]
	local segments = cjson.decode(args[4])

	if #segments == 0 then
		-- a root write replaces the whole document
		if not redis.call('JSON.SET', key, '$', args[3]) then
			return '__unwritten__'
		end
		redis.call('PEXPIRE', key, args[1])

		return 1
	end

	local path, from = session_plan(key, segments)
	if path == nil then
		return from
	end

	return session_write(key, args[1], args[2], segments, path, from, args[3]) or 1
end
redis.register_function('[prefix]session_set', session_set)

-- Atomically increments a numeric value at a nested path, creating it
-- (and missing parents) when necessary; returns the new value as JSON
-- keys: [document, retired mark, lock...]
-- args: [ttl_ms, now, by, path_json, seen, token...]
local function session_increment(keys, args)
	local refused = session_refused(keys, args, args[5], 6)
	if refused then
		return refused
	end

	local key = keys[1]
	local segments = cjson.decode(args[4])

	local path, from, node = session_plan(key, segments)
	if path == nil then
		return from
	end

	-- anything but a number is replaced by 0 first
	if from <= #segments or (node ~= 'integer' and node ~= 'number') then
		local unwritten = session_write(key, args[1], args[2], segments, path, from, '0')
		if unwritten then
			return unwritten
		end
		path = session_created_path(path, segments, from)
	end

	-- an increment past the range of numbers fails and changes nothing
	local result = redis.pcall('JSON.NUMINCRBY', key, path, args[3])
	if type(result) == 'table' and result.err then
		return '__overflow__'
	end
	redis.call('PEXPIRE', key, args[1])

	return result
end
redis.register_function('[prefix]session_increment', session_increment)

-- Appends a JSON-encoded entry to an array at a nested path (used for the
-- "__journey" timeline), trimming it to the last "limit" entries (0 = no
-- limit); returns the array length. Anything but a list there is replaced
-- by a list of the entry
-- keys: [document, retired mark, lock...]
-- args: [ttl_ms, now, limit, entry, path_json, seen, token...]
local function session_append(keys, args)
	local refused = session_refused(keys, args, args[6], 7)
	if refused then
		return refused
	end

	local key = keys[1]
	local limit = tonumber(args[3])
	local segments = cjson.decode(args[5])

	local path, from, node = session_plan(key, segments)
	if path == nil then
		return from
	end

	if from <= #segments or node ~= 'array' then
		return session_write(key, args[1], args[2], segments, path, from, '[' .. args[4] .. ']') or 1
	end

	local length = redis.call('JSON.ARRAPPEND', key, path, args[4])[1]
	if limit > 0 and length > limit then
		redis.call('JSON.ARRTRIM', key, path, length - limit, length - 1)
		length = limit
	end

	redis.call('PEXPIRE', key, args[1])

	return length
end
redis.register_function('[prefix]session_append', session_append)

-- Deletes the value at a nested path; never creates the document or a
-- parent; returns the number of deleted values
-- keys: [document, retired mark, lock...]
-- args: [ttl_ms, path_json, seen, token...]
-- allow-oom: a logout must get through at the memory limit
local function session_remove(keys, args)
	local refused = session_refused(keys, args, args[3], 4)
	if refused then
		return refused
	end

	local key = keys[1]
	local segments = cjson.decode(args[2])

	local deleted = 0
	local path = session_resolve(key, segments, #segments)
	if path then
		deleted = redis.call('JSON.DEL', key, path)
	end
	redis.call('PEXPIRE', key, args[1])

	return deleted
end
redis.register_function
{
	function_name = '[prefix]session_remove',
	callback = session_remove,
	flags = {'allow-oom'}
}

-- Reads the values at nested paths after the checks: an ended id (see
-- session_ended) answers "__ended__" and waits for no lock; a lock another
-- request holds answers "__locked__:<n>" (n = the 0-based index among the
-- lock keys); otherwise one JSON list of the JSON.GET reply of each path,
-- as stored ("[]" for a path that holds no value)
-- keys: [document, retired mark, lock...]
-- args: [count, seen, path_json..., token...]
local function session_get(keys, args)
	local count = tonumber(args[1])
	if session_ended(keys, args[2]) then
		return '__ended__'
	end

	local foreign = session_foreign(keys, 3, args, count + 3)
	if foreign then
		return '__locked__:' .. foreign
	end

	local replies = {}
	for i = 1, count do
		local segments = cjson.decode(args[i + 2])
		local path = session_resolve(keys[1], segments, #segments)
		local reply = path and redis.call('JSON.GET', keys[1], path)
		replies[i] = reply or '[]'
	end

	return '[' .. table.concat(replies, ',') .. ']'
end
redis.register_function
{
	function_name = '[prefix]session_get',
	callback = session_get,
	flags = {'no-writes'}
}

-- The JSON.TYPE of the value at a nested path after the checks (see
-- session_get), '' when there is no value
-- keys: [document, retired mark, lock...] args: [path_json, seen, token...]
local function session_type(keys, args)
	if session_ended(keys, args[2]) then
		return '__ended__'
	end

	local foreign = session_foreign(keys, 3, args, 3)
	if foreign then
		return '__locked__:' .. foreign
	end

	local segments = cjson.decode(args[1])
	local path = session_resolve(keys[1], segments, #segments)

	return path and session_type_at(keys[1], path) or ''
end
redis.register_function
{
	function_name = '[prefix]session_type',
	callback = session_type,
	flags = {'no-writes'}
}

-- Reads the value at a nested path for the request that took its lock:
-- whether the lock key holds the request's token (1) or not (0), and the
-- JSON.GET reply of the path as session_get gives it, "__ended__" for an
-- ended id (see session_ended)
-- keys: [document, retired mark, lock] args: [path_json, token, seen]
local function session_get_held(keys, args)
	local held = 0
	if args[2] ~= '' and redis.call('GET', keys[3]) == args[2] then
		held = 1
	end

	if session_ended(keys, args[3]) then
		return {held, '__ended__'}
	end

	local segments = cjson.decode(args[1])
	local path = session_resolve(keys[1], segments, #segments)
	local reply = path and redis.call('JSON.GET', keys[1], path)

	return {held, reply or '[]'}
end
redis.register_function
{
	function_name = '[prefix]session_get_held',
	callback = session_get_held,
	flags = {'no-writes'}
}

-- Moves a session document to a new id (session id regeneration); with a
-- third key, the old id's retired mark is set in the same step, whether or
-- not there is a document to move. The mark holds the new id (the third
-- argument), so that ending the old id later can end the new one too; a
-- caller that passes no new id gets '1', which names no id. When that mark
-- already exists, another request has ended the old id: nothing is moved
-- or created and -1 is returned; so it is for a caller that has seen the
-- old document (the sixth argument '1') once that document is gone. The
-- move comes before every other write: a server that refuses the RENAME
-- (a user without it, a renamed command) fails the step before anything
-- changed, and the session stays on the old id, unmarked. With a fourth
-- key, the activity set, the old id leaves it and the new id of a moved
-- document is stamped into it in the same step: nothing is left to do
-- once the move is done, and no logout can come between the move and the
-- stamp. Asked again with the same new id, after its reply was lost, it
-- finds the mark naming that id and answers as its first run did: 1 when
-- the new document is there, 0 when there was nothing to move, -1 for a
-- caller that has seen the document and finds it gone since
-- Multi-key: on a Redis Cluster all keys must share a hash slot
-- keys: [old document, new document, retired mark?, activity?]
-- args: [ttl_ms, retired_ms?, new_id?, now?, old_id?, seen?]
local function session_rename(keys, args)
	local old_key = keys[1]
	local new_key = keys[2]
	local ttl_ms = args[1]

	if keys[3] then
		-- the mark of an earlier run of this move: done in that run's step
		if args[3] and redis.call('GET', keys[3]) == args[3] then
			if redis.call('EXISTS', new_key) == 1 then
				return 1
			end
			if args[6] == '1' then
				return -1
			end

			return 0
		end

		if session_ended({old_key, keys[3]}, args[6]) then
			return -1
		end
	end

	-- the move first: a refused RENAME must find nothing changed yet
	local moved = redis.call('EXISTS', old_key)
	if moved == 1 then
		redis.call('RENAME', old_key, new_key)
		redis.call('PEXPIRE', new_key, ttl_ms)
	end

	if keys[3] then
		redis.call('SET', keys[3], args[3] or '1', 'PX', args[2])
	end

	if keys[4] then
		redis.call('ZREM', keys[4], args[5])
		if moved == 1 then
			redis.call('ZADD', keys[4], args[4], args[3])
		end
	end

	return moved
end
redis.register_function('[prefix]session_rename', session_rename)

-- Copies a session document to a new id and keeps the old one (an id
-- regeneration that leaves the old id usable). The mark check and the copy
-- are one step: when the old id's retired mark exists, another request has
-- ended it, nothing is created and -1 is returned; so it is for a caller
-- that has seen the old document (the fourth argument '1') once that
-- document is gone. 0 when there is no document to copy, 1 after the copy.
-- With a fourth key, the activity set, the new id of a copied document is
-- stamped into it in the same step
-- keys: [old document, new document, retired mark, activity?]
-- args: [ttl_ms, now, new_id, seen?]
local function session_copy(keys, args)
	if session_ended({keys[1], keys[3]}, args[4]) then
		return -1
	end

	if redis.call('COPY', keys[1], keys[2]) == 0 then
		return 0
	end

	redis.call('PEXPIRE', keys[2], args[1])

	if keys[4] then
		redis.call('ZADD', keys[4], args[2], args[3])
	end

	return 1
end
redis.register_function('[prefix]session_copy', session_copy)

-- Ends a session id in one step: deletes its document, removes it from the
-- activity set and marks it retired. A mark that is already there keeps
-- its value, which may be the id a rename moved the session to, and only
-- gets a fresh lifetime. An id with neither a document nor a mark gets no
-- mark: it holds nothing that could come back, and an id anyone can send
-- must not grow memory, at the memory limit least of all. The id a mark
-- names (the fourth argument '1') is marked all the same: a request that
-- moved there may still write to it, and only a rename names one. Returns
-- the value the mark holds afterwards, or the one it would have been
-- given: always a string, so a caller can tell it from a failed call
-- keys: [document, retired mark, activity]
-- args: [retired_ms, value, session_id, named?]
-- allow-oom: a logout must get through at the memory limit
local function session_end(keys, args)
	local previous = redis.call('GET', keys[2])
	local deleted = redis.call('UNLINK', keys[1])
	if previous then
		redis.call('PEXPIRE', keys[2], args[1])
	elseif deleted == 1 or args[4] == '1' then
		redis.call('SET', keys[2], args[2], 'PX', args[1])
	end

	redis.call('ZREM', keys[3], args[3])

	return previous or args[2]
end
redis.register_function
{
	function_name = '[prefix]session_end',
	callback = session_end,
	flags = {'allow-oom'}
}

-- Slides the document's expiration and, with an activity set given,
-- stamps the id into it - only while the document exists and the id is
-- not ended: an id without a document adds nothing, so a stream of new
-- cookie ids grows no memory, and the retired mark keeps a late request
-- from putting an ended id back. A trim time drops the members not stamped
-- since. Returns 1 when the document exists, 0 when it does not, -1 when
-- the id is ended: its retired mark exists
-- keys: [document, retired mark, activity?]
-- args: [ttl_ms, now, session_id, trim_before ('' for none)]
-- allow-oom: every request touches, also at the memory limit
local function session_touch(keys, args)
	local exists = redis.call('PEXPIRE', keys[1], args[1])
	local ended = redis.call('EXISTS', keys[2]) == 1

	if keys[3] then
		if exists == 1 and not ended then
			redis.call('ZADD', keys[3], args[2], args[3])
		end
		if args[4] ~= '' then
			redis.call('ZREMRANGEBYSCORE', keys[3], '0', args[4])
		end
	end

	if ended then
		return -1
	end

	return exists
end
redis.register_function
{
	function_name = '[prefix]session_touch',
	callback = session_touch,
	flags = {'allow-oom'}
}
