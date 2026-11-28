<?php

namespace Personyze;

/**	The session store could not load or save the session: Redis is down, the database is, or a
	cookie can no longer be set because the page has started going out.

	An outage, not an integration bug, so `Client` never lets it out of `decide()` - a call that
	cannot load its session renders the default, as when Personyze itself is unreachable - and
	hands it to `on_failure`. A session that could not be saved still leaves the answer usable: the
	decisions are returned, and only the next request loses the session.
 **/
class SessionStoreException extends PersonyzeException
{
}
