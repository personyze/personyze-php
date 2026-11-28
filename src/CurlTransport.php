<?php

namespace Personyze;

use CurlHandle;

/**	The default transport: ext-curl, and nothing else.

	This package deliberately has no HTTP client dependency. It gets embedded in WordPress and
	Magento installs, where a second copy of Guzzle is a support ticket rather than a convenience.

	Two things make it cheap to call more than once per page:

	* Connections are kept and shared. Every handle this class makes joins one curl share handle
	  (connections, DNS and TLS sessions), so the second call of a request skips the TCP and TLS
	  handshakes - measured from Europe to app.personyze.com, 270 ms a call on a new connection and
	  85 ms on a kept one. On PHP 8.5 the share handle is persistent: an FPM worker keeps its
	  connection from one page view to the next, and even the first call of a request is cheap.
	* Answers are compressed. A decision carrying a recommendations widget is 104 KB as JSON and
	  15 KB gzipped.
 **/
class CurlTransport implements AsyncTransport
{	/**	How much of the budget a single attempt may spend on connecting alone.

		A host that is down usually refuses or blackholes at connect time. Capping the connect
		phase leaves room in the overall budget for the retry to reach a healthy node behind the
		same DNS name.
	 **/
	const CONNECT_SHARE = 0.6;

	/**	The longest an asynchronous request may stay open. Its budget is enforced by `wait()`, not
		by curl: curl counts from `start()`, and a page that took longer to render than the budget
		would otherwise lose an answer that had arrived long before it was asked for.
	 **/
	const ASYNC_LIMIT_MS = 60000;

	/** @var \CurlShareHandle|\CurlSharePersistentHandle|false|null */
	private static $share = null;

	public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): Response
	{	$timeoutMs = max(1, $timeoutMs);
		$ch = self::handle($method, $url, $headers, $body, $timeoutMs, max(1, (int)round($timeoutMs * self::CONNECT_SHARE)));
		// No curl_close(): since PHP 8.0 the handle is an object freed when it goes out of scope,
		// and calling it emits a deprecation notice on 8.5 -- which, in a library that runs on
		// every page view, means a log full of them.
		$out = curl_exec($ch);
		if ($out === false)
		{	$message = curl_error($ch);
			$errno = curl_errno($ch);
			throw TransportException::fromCurl($message === '' ? 'curl error '.$errno : $message, $errno);
		}
		return new Response((int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string)$out);
	}

	public function start(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): PendingResponse
	{	$timeoutMs = max(1, $timeoutMs);
		$ch = self::handle($method, $url, $headers, $body, self::ASYNC_LIMIT_MS, self::ASYNC_LIMIT_MS);
		$pending = new CurlPendingResponse($ch, microtime(true) + $timeoutMs/1000);
		$pending->sendRequest(strlen($body ?? ''), $timeoutMs * self::CONNECT_SHARE / 1000);
		return $pending;
	}

	private static function handle(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs, int $connectMs): CurlHandle
	{	$ch = curl_init($url);
		if ($ch === false)
		{	throw TransportException::fromCurl('Could not initialize curl', 0);
		}
		$options =
		[	CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_TIMEOUT_MS => $timeoutMs,
			CURLOPT_CONNECTTIMEOUT_MS => $connectMs,
			// Sub-second timeouts are silently rounded up to whole seconds when curl is built
			// against a resolver that uses alarm(); NOSIGNAL is what makes the 1000ms default in
			// this library actually 1000ms.
			CURLOPT_NOSIGNAL => 1,
			// A redirect away from /rest means the request reached the marketing site rather than
			// the API host. Following it would replay the Authorization header -- and with it the
			// API key -- onto whatever answered.
			CURLOPT_FOLLOWLOCATION => false,
			// Report 4xx/5xx as ordinary responses; their plain-text body is the error message.
			CURLOPT_FAILONERROR => false,
			// Every encoding this curl can decode, announced in Accept-Encoding and undone here.
			CURLOPT_ENCODING => '',
		];
		if ($body !== null)
		{	$options[CURLOPT_POSTFIELDS] = $body;
		}
		$share = self::share();
		if ($share)
		{	$options[CURLOPT_SHARE] = $share;
		}
		curl_setopt_array($ch, $options);
		return $ch;
	}

	/**	One share handle for the process (PHP 8.5: across requests too), or false where this curl
		cannot share connections.
	 **/
	private static function share()
	{	if (self::$share === null)
		{	self::$share = false;
			if (defined('CURL_LOCK_DATA_CONNECT'))
			{	$data = [CURL_LOCK_DATA_CONNECT, CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_SSL_SESSION];
				if (function_exists('curl_share_init_persistent'))
				{	self::$share = curl_share_init_persistent($data);
				}
				else
				{	$share = curl_share_init();
					foreach ($data as $what)
					{	curl_share_setopt($share, CURLSHOPT_SHARE, $what);
					}
					self::$share = $share;
				}
			}
		}
		return self::$share;
	}
}
