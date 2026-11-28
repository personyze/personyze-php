<?php

namespace Personyze;

/**	HTTP 401 -- the API key is missing, wrong, or not valid for this account.

	Never retried, and never failed open: a bad key is a bug in the integration, not a
	transient condition, and silently rendering defaults forever is worse than a loud stop.
	The key itself is never part of the message.
 **/
class AuthException extends PersonyzeException
{
}
