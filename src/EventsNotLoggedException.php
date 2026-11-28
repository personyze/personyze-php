<?php

namespace Personyze;

/**	Commands sent without a `Navigate` for a visitor the server replaced - a new 32-bit visitor
	given a 64-bit id, or an id the account does not take - which it therefore did not log (SPEC
	section 1, "Events of a replaced visitor are not logged"): they were the other visitor's, and
	the new one has no page view for them yet. The answer is a 200 all the same, naming the new
	visitor with no session.

	Not thrown: `Client` hands it to `on_failure` and returns failed `Decisions`, the new id
	adopted. Send such events with or after the visitor's first `Navigate` (`decide()`, or `Page`) -
	a report before the first decision is where they come from.
 **/
class EventsNotLoggedException extends PersonyzeException
{
}
