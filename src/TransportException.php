<?php

namespace Personyze;

/**	The call did not produce a usable answer: connection refused, DNS failure, timeout, 5xx, 429,
	or a 200 whose body is not the JSON document we were promised.

	These are all one outcome as far as a caller is concerned -- render your default -- so
	`Client::decide()` swallows this type and returns an empty result set. It reaches the caller
	only through the failure callback, or from `verdict()` and the other reads, which are reporting
	calls with nothing to fail open to.
 **/
class TransportException extends PersonyzeException
{	/**	The account's tracking is paused (its page-view allowance is used up, or it awaits an
		upgrade). Not the integration's fault and not transient either, so it fails open like an
		outage and is never retried: a retry would only be refused again.
	 **/
	const STATUS_PAUSED = 429;

	/**	curl error number, or 0 when the failure was an HTTP status rather than a connection problem. **/
	private int $curlErrno = 0;

	/**	HTTP status, or 0 when the request never got one. **/
	private int $status = 0;

	private bool $timeout = false;

	public static function fromCurl(string $message, int $errno): self
	{	$e = new self($message);
		$e->curlErrno = $errno;
		// 28 is CURLE_OPERATION_TIMEDOUT, 7 CURLE_COULDNT_CONNECT. Only the timeout needs
		// telling apart: a write that timed out may well have been applied on the far side,
		// which is what makes retrying one a double-count risk rather than a free redo.
		$e->timeout = $errno === 28;
		return $e;
	}

	public static function fromStatus(int $status, string $body): self
	{	$body = trim($body);
		$e = new self('Personyze answered HTTP '.$status.($body === '' ? '' : ': '.self::clip($body)));
		$e->status = $status;
		return $e;
	}

	public static function fromBody(string $reason): self
	{	return new self($reason);
	}

	public function curlErrno(): int
	{	return $this->curlErrno;
	}

	public function status(): int
	{	return $this->status;
	}

	public function isTimeout(): bool
	{	return $this->timeout;
	}

	/**	Whether another attempt could answer differently. Everything but a paused account. **/
	public function isRetryable(): bool
	{	return $this->status != self::STATUS_PAUSED;
	}

	/**	Error bodies are plain text and usually short, but a misrouted request can land on
		somebody's HTML error page. Keep the message loggable.
	 **/
	private static function clip(string $text): string
	{	return strlen($text) <= 200 ? $text : substr($text, 0, 200).'...';
	}
}
