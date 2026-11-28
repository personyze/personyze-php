<?php

namespace Personyze;

/**	What a `Transport` hands back: an HTTP status and an undecoded body.

	Deliberately dumb. Deciding what a status *means* -- retry, raise, fail open -- belongs
	in one place (`Client`), so a caller who replaces the transport to plug in their own
	HTTP stack cannot accidentally change the fail-open semantics with it.
 **/
class Response
{	public int $status;

	public string $body;

	public function __construct(int $status, string $body)
	{	$this->status = $status;
		$this->body = $body;
	}
}
