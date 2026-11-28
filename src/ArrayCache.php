<?php

namespace Personyze;

/**	A cache in process memory. Gone at the end of an ordinary PHP request, so it saves nothing there
	beyond the request itself; right for a long-running worker, and for tests.

	Bounded, oldest first: an unbounded map in a long-lived process is a leak that takes weeks to
	show.
 **/
final class ArrayCache implements Cache
{	/** @var array<string, array{0: float, 1: mixed}> */
	private array $entries = [];

	public function __construct(private int $maxEntries = 2000)
	{
	}

	public function get(string $key): mixed
	{	$entry = $this->entries[$key] ?? null;
		if ($entry === null or $entry[0] < microtime(true))
		{	return null;
		}
		return $entry[1];
	}

	public function set(string $key, mixed $value, int $ttl): void
	{	unset($this->entries[$key]);
		$this->entries[$key] = [microtime(true) + $ttl, $value];
		while (count($this->entries) > $this->maxEntries)
		{	unset($this->entries[array_key_first($this->entries)]);
		}
	}
}
