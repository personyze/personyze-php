<?php

namespace Personyze;

/**	Where `Page` keeps what is the same for every visitor: the decided actions' content, the
	placeholder definitions and the tag snippet.

	A PHP request starts with nothing in memory, so without a cache every page view would make two
	or three more round trips than it needs. `Page` picks one when you name none: APCu when it is
	enabled, else files in the system temp directory (`FileCache`). Anything else - Redis, your
	framework's PSR-16 cache - is these two methods:

		final class Psr16Cache implements Personyze\Cache
		{	public function __construct(private Psr\SimpleCache\CacheInterface $cache) {}
			public function get(string $key): mixed { return $this->cache->get(strtr($key, ':', '.')); }
			public function set(string $key, mixed $value, int $ttl): void { $this->cache->set(strtr($key, ':', '.'), $value, $ttl); }
		}

	Values are arrays, strings and ints (the width the account mints visitor ids at). A cache may
	hand an int back as text - Redis does - and `Page` reads it either way. Entries carry the
	`cache_version` they were fetched under, so a stale one is never used - the time to live only
	bounds how long a dead one takes up room.
 **/
interface Cache
{	/**	The value stored under `$key`, or null when there is none or it has expired. **/
	public function get(string $key): mixed;

	public function set(string $key, mixed $value, int $ttl): void;
}
