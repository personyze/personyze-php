<?php

namespace Personyze;

/**	A transport that can send a request and come back for the answer later.

	What lets `Client::decideAsync()` ask for a decision as a request arrives and render the page
	while Personyze thinks: in PHP nothing runs in the background, so the request has to be on the
	wire before the page starts rendering, and its answer read once the page is done.

	A transport that only implements `Transport` still works with `decideAsync()` - the decision is
	then made at once, and the page waits for it before rendering instead of after.
 **/
interface AsyncTransport extends Transport
{	/**	Send the request and return as soon as it is on the wire.

		`$timeoutMs` is measured from now and bounds the whole exchange, waiting included; the time
		the caller spends between `start()` and `wait()` counts against it. An answer that arrived in
		the meantime is still collected when `wait()` is called after the budget ran out.

		@param string[] $headers Full header lines. The Authorization header is among them.
		@throws TransportException When the request could not even be started.
	 **/
	public function start(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): PendingResponse;
}
