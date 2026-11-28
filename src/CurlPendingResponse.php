<?php

namespace Personyze;

use CurlHandle;
use CurlMultiHandle;

/**	A request `CurlTransport::start()` put on the wire.

	Nothing in PHP runs in the background, so curl moves the request along only while it is being
	called. `sendRequest()` therefore drives it until the request body has gone out - from then on
	the server is working, and the answer waits in the socket for `wait()` to read it, however long
	the page takes to render.
 **/
final class CurlPendingResponse implements PendingResponse
{	private CurlMultiHandle $multi;

	private CurlHandle $handle;

	private float $deadline;

	private ?Response $response = null;

	private ?TransportException $error = null;

	/**	At least this long to collect an answer that already arrived, when `wait()` is called after
		the deadline: reading what sits in the socket is not waiting for Personyze.
	 **/
	const GRACE_SECONDS = 0.05;

	public function __construct(CurlHandle $handle, float $deadline)
	{	$this->multi = curl_multi_init();
		$this->handle = $handle;
		$this->deadline = $deadline;
		curl_multi_add_handle($this->multi, $handle);
	}

	/**	Drive the transfer until `$bodyBytes` of the body are sent, the transfer is over, or
		`$maxSeconds` passed - a host that does not answer the handshake must not hold the page for
		the whole budget before it even starts rendering.
	 **/
	public function sendRequest(int $bodyBytes, float $maxSeconds): void
	{	$until = min($this->deadline, microtime(true) + $maxSeconds);
		while (true)
		{	if (!$this->pump())
			{	return;
			}
			if (curl_getinfo($this->handle, CURLINFO_PRETRANSFER_TIME_T) > 0 && curl_getinfo($this->handle, CURLINFO_SIZE_UPLOAD_T) >= $bodyBytes)
			{	return;
			}
			$left = $until - microtime(true);
			if ($left <= 0)
			{	return;
			}
			$this->select(min($left, 0.05));
		}
	}

	public function wait(): Response
	{	$until = max($this->deadline, microtime(true) + self::GRACE_SECONDS);
		while (!$this->response && !$this->error)
		{	if (!$this->pump())
			{	break;
			}
			$left = $until - microtime(true);
			if ($left <= 0)
			{	$this->finish(TransportException::fromCurl('Operation timed out: no answer within the budget', 28));
				break;
			}
			$this->select(min($left, 0.1));
		}
		if ($this->error)
		{	throw $this->error;
		}
		return $this->response;
	}

	/**	One step of the transfer. False once it is over, its outcome recorded. **/
	private function pump(): bool
	{	if ($this->response || $this->error)
		{	return false;
		}
		$status = curl_multi_exec($this->multi, $running);
		if ($status !== CURLM_OK)
		{	$this->finish(TransportException::fromCurl('curl multi error: '.curl_multi_strerror($status), 0));
			return false;
		}
		if ($running)
		{	return true;
		}
		$result = CURLE_OK;
		while ($info = curl_multi_info_read($this->multi))
		{	if ($info['handle'] === $this->handle)
			{	$result = $info['result'];
			}
		}
		if ($result !== CURLE_OK)
		{	$message = curl_error($this->handle);
			$this->finish(TransportException::fromCurl($message === '' ? (string)curl_strerror($result) : $message, $result));
		}
		else
		{	$this->finish(null, new Response((int)curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE), (string)curl_multi_getcontent($this->handle)));
		}
		return false;
	}

	private function select(float $seconds): void
	{	// -1 where curl has no socket to wait on yet (a resolver thread at work): a short sleep
		// instead, or this loop spins a core.
		if (curl_multi_select($this->multi, $seconds) == -1)
		{	usleep((int)min(10000, $seconds * 1000000));
		}
	}

	private function finish(?TransportException $error, ?Response $response = null): void
	{	$this->error = $error;
		$this->response = $response;
		curl_multi_remove_handle($this->multi, $this->handle);
	}
}
