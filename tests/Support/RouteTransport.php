<?php

namespace Personyze\Tests\Support;

use Personyze\Response;
use Personyze\Transport;
use Personyze\TransportException;

/**	A transport that answers by URL, for flows that make several kinds of request in an order the
	test should not have to script: a decision, action content, placeholders, the snippet, reports.
 **/
class RouteTransport implements Transport
{	/** @var callable(string, string, ?array): (Response|TransportException) */
	private $route;

	/** @var array<int, array{method: string, url: string, body: ?array}> */
	public array $sent = [];

	public function __construct(callable $route)
	{	$this->route = $route;
	}

	public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): Response
	{	$decoded = $body === null ? null : json_decode($body, true);
		$this->sent[] = ['method' => $method, 'url' => $url, 'body' => $decoded];
		$answer = $this->answer($method, $url, $decoded);
		if ($answer instanceof TransportException)
		{	throw $answer;
		}
		return $answer;
	}

	protected function answer(string $method, string $url, ?array $body): Response|TransportException
	{	return ($this->route)($method, $url, $body);
	}

	/**	The requests whose URL contains `$part`. **/
	public function to(string $part): array
	{	return array_values(array_filter($this->sent, fn($s) => str_contains($s['url'], $part)));
	}

	/**	The command lists of the tracker requests that carried no Navigate: the reports. **/
	public function reports(): array
	{	$out = [];
		foreach ($this->to('/rest/tracker-v1') as $sent)
		{	$commands = $sent['body']['commands'] ?? [];
			if (!array_filter($commands, fn($c) => $c[0] == 'Navigate'))
			{	$out[] = $commands;
			}
		}
		return $out;
	}
}
