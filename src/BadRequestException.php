<?php

namespace Personyze;

/**	HTTP 400 (and other non-401 4xx) -- the request itself was wrong.

	The endpoint answers these with a plain-text message, not JSON, so the body is carried
	through verbatim as the exception message. Also raised locally for input this library
	can see is malformed before it goes on the wire, because that is the same class of
	problem and deserves the same loud failure.
 **/
class BadRequestException extends PersonyzeException
{
}
