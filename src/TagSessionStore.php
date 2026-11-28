<?php

namespace Personyze;

/**	A session store that, with the Personyze tag on the page, continues the tag's session when it
	holds none of its own for the visitor (`Handoff::chooseSession()`). Saving goes to the store it
	wraps.
 **/
final class TagSessionStore implements SessionStore
{	/**	@param array{uid?: string, session?: string} $tag What `Handoff::tagIdentity()` read.
		@param int|string|VisitorId|null $visitor The visitor this store answers for - `Page`'s. A key
			that names it is compared as it: a `VisitorId` as its exact decimal, which the key alone
			cannot say - taken for your own id, a 64-bit visitor's key is a CRC-32 to the server, and
			its own session would read as somebody else's. Any other key is taken for your own id.
	 **/
	public function __construct(private SessionStore $inner, private array $tag, private int|string|VisitorId|null $visitor = null)
	{
	}

	public function load(string $key): ?string
	{	// (string) each time: a VisitorId takes the id an answer gives it, and the session it came
		// with is saved, and loaded, under that.
		$visitor = $this->visitor !== null && (string)$this->visitor === $key ? $this->visitor : $key;
		return Handoff::chooseSession($this->inner->load($key), $visitor, $this->tag);
	}

	public function save(string $key, string $sessionId): void
	{	$this->inner->save($key, $sessionId);
	}
}
