<?php

namespace Personyze\Tests\Support;

use Personyze\Response;
use Personyze\Transport;
use Personyze\TransportException;

/**	A transport that answers from a script instead of from the network.

	Every test in this suite runs through it: a unit suite that needs the internet is a unit suite
	that gets skipped. Queue `Response` objects or `TransportException`s, then read back what was
	sent.
 **/
class FakeTransport implements Transport
{	/** @var array<int,Response|TransportException> */
	private array $script;

	/**	One entry per attempt: method, url, headers, body, timeout_ms.

		@var array<int,array>
	 **/
	public array $sent = [];

	public function __construct(array $script = [])
	{	$this->script = array_values($script);
	}

	public static function ok(array $body): Response
	{	return new Response(200, json_encode($body));
	}

	public static function status(int $status, string $body = ''): Response
	{	return new Response($status, $body);
	}

	public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): Response
	{	$this->record($method, $url, $headers, $body, $timeoutMs);
		return $this->next(count($this->sent));
	}

	public function attempts(): int
	{	return count($this->sent);
	}

	public function lastPayload(): ?array
	{	$last = end($this->sent);
		return $last === false ? null : $last['body'];
	}

	protected function record(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): void
	{	$this->sent[] =
		[	'method' => $method,
			'url' => $url,
			'headers' => $headers,
			'body' => $body === null ? null : json_decode($body, true),
			'raw_body' => $body,
			'timeout_ms' => $timeoutMs,
		];
	}

	/**	The next scripted answer, for attempt number `$attempt`. **/
	protected function next(int $attempt): Response
	{	// Running off the end means the client made more attempts than the test expected -- which
		// is itself the bug worth reporting, so it is loud rather than a default 200.
		if (!$this->script)
		{	throw new \RuntimeException('FakeTransport: unexpected attempt #'.$attempt);
		}
		$next = array_shift($this->script);
		if ($next instanceof TransportException)
		{	throw $next;
		}
		return $next;
	}
}
