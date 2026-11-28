<?php

namespace Personyze\Tests\Support;

use Personyze\AsyncTransport;
use Personyze\PendingResponse;
use Personyze\Response;

/**	`FakeTransport` that can also start a request and answer it later: `start()` records the
	request at once, as the real one puts it on the wire, and takes its answer off the script only
	when the answer is waited for.
 **/
class FakeAsyncTransport extends FakeTransport implements AsyncTransport
{	public int $started = 0;

	public function start(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): PendingResponse
	{	$this->started++;
		$this->record($method, $url, $headers, $body, $timeoutMs);
		$attempt = count($this->sent);
		return new class(fn() => $this->next($attempt)) implements PendingResponse
		{	/** @var callable */
			private $answer;

			public function __construct(callable $answer)
			{	$this->answer = $answer;
			}

			public function wait(): Response
			{	return ($this->answer)();
			}
		};
	}
}
