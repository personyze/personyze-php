<?php

namespace Personyze;

/**	Where the `session_id` lives between requests.

	The `session_id` *is* the conversation: losing it starts a new session and can re-bucket
	the user into a different A/B arm, at which point the numbers stop describing anything.
	So the storage choice is never implicit -- this library ships a cookie store for web
	frameworks and an array store for scripts and tests, and anything else (Redis, a table,
	your existing session object) is a dozen lines against this interface.
 **/
interface SessionStore
{	/**	The stored session id for this user, or null when there is none yet.

		@param string $key Identifies the user; `Client` passes the user id as a string.
	 **/
	public function load(string $key): ?string;

	/**	Remember the session id that came back on the most recent response. **/
	public function save(string $key, string $sessionId): void;
}
