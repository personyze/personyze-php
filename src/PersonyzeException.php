<?php

namespace Personyze;

use RuntimeException;

/**	Base class for everything this library throws.

	`__toString()` deliberately drops the stack trace. The API key is a constructor
	argument, and PHP records call arguments in traces unless `zend.exception_ignore_args`
	is on -- which it is not by default outside of the production php.ini preset. So an
	`echo $e;` on an exception raised anywhere below `new Client($key)` would print the
	key straight into a log file. Callers who want the trace can still ask for it
	explicitly; what must never happen is a secret leaking through the *casual* path.
 **/
class PersonyzeException extends RuntimeException
{	public function __toString(): string
	{	return static::class.': '.$this->getMessage().' in '.$this->getFile().':'.$this->getLine();
	}
}
