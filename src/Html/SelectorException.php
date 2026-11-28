<?php

namespace Personyze\Html;

use InvalidArgumentException;

/**	A selector this engine does not read: syntax a browser would refuse, or syntax only the
	Personyze tag's own engine knows (`:limit(n)`, `:text_child_contains()`, `axis::tag`, a
	visual-picker path).

	Not a `PersonyzeException` on purpose. The client turns those into "integration bug" or
	"outage" outcomes; a placeholder selector the server cannot read is neither - the action is
	left for the tag to place, and the page renders as it would have without this library.
 **/
class SelectorException extends InvalidArgumentException
{
}
