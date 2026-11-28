<?php

namespace Personyze;

/**	A request that is on its way: `AsyncTransport::start()` sent it, and `wait()` collects the
	answer.
 **/
interface PendingResponse
{	/**	Block until the answer is in, or the budget given to `start()` is spent.

		@throws TransportException When no response was obtained - as `Transport::send()`.
	 **/
	public function wait(): Response;
}
