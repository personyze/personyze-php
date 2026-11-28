<?php

namespace Personyze\Tests\Support;

use Personyze\AsyncTransport;
use Personyze\PendingResponse;
use Personyze\Response;
use Personyze\TransportException;

/**	`RouteTransport` that can also start a request and answer it later, as the real one does for
	`decideAsync()`: the request is recorded at once, as it goes on the wire, and answered only when
	waited for - so a test sees what else was sent while a decision was in flight.
 **/
class AsyncRouteTransport extends RouteTransport implements AsyncTransport
{	public function start(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): PendingResponse
	{	$decoded = $body === null ? null : json_decode($body, true);
		$this->sent[] = ['method' => $method, 'url' => $url, 'body' => $decoded];
		return new class(fn() => $this->answer($method, $url, $decoded)) implements PendingResponse
		{	/** @var callable */
			private $answer;

			public function __construct(callable $answer)
			{	$this->answer = $answer;
			}

			public function wait(): Response
			{	$answer = ($this->answer)();
				if ($answer instanceof TransportException)
				{	throw $answer;
				}
				return $answer;
			}
		};
	}
}
