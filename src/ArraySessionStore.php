<?php

namespace Personyze;

/**	Keeps sessions in process memory.

	Single process only, and gone when the process is. That makes it right for CLI scripts,
	queue workers that handle one user end to end, and tests -- and wrong for a web server,
	where the next request lands on another worker with an empty map and every visitor looks
	brand new. Use `CookieSessionStore` or your own store there.
 **/
class ArraySessionStore implements SessionStore
{	/** @var array<string,string> */
	private array $sessions = [];

	/**	@param array<string,string> $sessions Seed the map, e.g. when restoring from your own storage. **/
	public function __construct(array $sessions = [])
	{	foreach ($sessions as $key => $sessionId)
		{	$this->sessions[(string)$key] = (string)$sessionId;
		}
	}

	public function load(string $key): ?string
	{	return $this->sessions[$key] ?? null;
	}

	public function save(string $key, string $sessionId): void
	{	$this->sessions[$key] = $sessionId;
	}

	/**	Everything held, for handing to your own persistence at the end of a job.

		@return array<string,string>
	 **/
	public function all(): array
	{	return $this->sessions;
	}
}
