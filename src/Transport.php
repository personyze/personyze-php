<?php

namespace Personyze;

/**	The one place this library touches the network.

	Swap it for your framework's HTTP client, or for a fake in tests, by passing
	`['transport' => $yours]` to `Client`. An implementation only has to do the request and report
	what came back; retries, timeout budgeting and error classification stay in `Client` so they
	cannot drift per transport. Implement `AsyncTransport` as well to let `decideAsync()` overlap a
	decision with rendering the page.
 **/
interface Transport
{	/**	Perform one request and return its status and body.

		`$headers` is marked `#[\SensitiveParameter]`, and an implementation should mark it too: the
		Authorization header is in it, and PHP records call arguments in every exception's trace
		unless `zend.exception_ignore_args` is on - which error trackers then collect.

		@param string $method HTTP method, `POST` or `GET`.
		@param string $url Absolute URL.
		@param string[] $headers Full header lines, e.g. `Content-Type: application/json`.
		@param string|null $body Request body, or null for a request without one.
		@param int $timeoutMs Budget for this single attempt, in milliseconds.
		@throws TransportException When no response was obtained at all -- connection error, timeout, TLS failure.
	 **/
	public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): Response;
}
