<?php

namespace Personyze;

use Throwable;

/**	What Personyze decided for one user at one decision point.

	The response is passed through unaltered -- field names here are the field names in the wiki,
	so an example from the docs works against `raw()` without translation. The typed accessors are
	a convenience over that, never a rename of it.

	The predicate is the whole point of a server-side A/B test:

		if ($decisions->has(88)) renderVariantB(); else renderDefault();

	and it has to be safe when the call failed, because the page still renders. So a failed call is
	an empty `Decisions` that answers false to everything; `failed()` is there for the caller who
	wants to tell "nothing matched" from "no answer", which most should not need.
 **/
class Decisions
{	private array $raw;

	/** @var int[] */
	private array $actionIds = [];

	private ?Throwable $error;

	public function __construct(array $raw = [], ?Throwable $error = null)
	{	$this->raw = $raw;
		$this->error = $error;
		foreach ($this->actions() as $action)
		{	if (is_array($action) and isset($action['id']))
			{	$this->actionIds[] = (int)$action['id'];
			}
		}
	}

	/**	The empty result: nothing was asked, or nothing matched. **/
	public static function none(): self
	{	return new self();
	}

	/**	The empty result of a call that failed and was absorbed -- what `decide()` returns on an
		outage, so that "no actions matched" and "Personyze was unreachable" are one code path.
	 **/
	public static function fromFailure(Throwable $error): self
	{	return new self([], $error);
	}

	/**	Was this action decided for this user? **/
	public function has(int $actionId): bool
	{	return in_array($actionId, $this->actionIds, true);
	}

	/**	The first of `$actionIds` this user got, or null. For the common shape where each arm of a
		test is its own action and exactly one of them fires:

			switch ($decisions->firstOf([88, 89]))
			{	case 88: return layoutA();
				case 89: return layoutB();
				default: return layoutDefault();   // control group, or the call failed
			}

		@param int[] $actionIds
	 **/
	public function firstOf(array $actionIds): ?int
	{	foreach ($actionIds as $id)
		{	if ($this->has((int)$id))
			{	return (int)$id;
			}
		}
		return null;
	}

	/**	The action's per-user content - `['html' => '...']` for an HTML action - if the user got it
		and it carries any.
	 **/
	public function dataFor(int $actionId): ?array
	{	foreach ($this->actions() as $action)
		{	if (is_array($action) and (int)($action['id'] ?? 0) === $actionId)
			{	return isset($action['data']) && is_array($action['data']) ? $action['data'] : null;
			}
		}
		return null;
	}

	/**	The actions to apply, each `['id' => 88, 'data' => [...]]`. What an id *means* is your
		code's business; `data` carries per-user content when the action has any.
	 **/
	public function actions(): array
	{	$actions = $this->raw['actions'] ?? [];
		return is_array($actions) ? $actions : [];
	}

	/** @return int[] */
	public function actionIds(): array
	{	return $this->actionIds;
	}

	/**	The campaigns currently matching this user, as the response has them: `[['id' => 42]]`. **/
	public function conditions(): array
	{	$conditions = $this->raw['conditions'] ?? [];
		return is_array($conditions) ? $conditions : [];
	}

	/** @return int[] */
	public function conditionIds(): array
	{	$ids = [];
		foreach ($this->conditions() as $condition)
		{	if (is_array($condition) and isset($condition['id']))
			{	$ids[] = (int)$condition['id'];
			}
		}
		return $ids;
	}

	/**	Action ids that no longer apply and should be taken down if you are still showing them.

		@return int[]
	 **/
	public function dismissActions(): array
	{	return self::intList($this->raw['dismiss_actions'] ?? []);
	}

	/** @return int[] */
	public function dismissConditions(): array
	{	return self::intList($this->raw['dismiss_conditions'] ?? []);
	}

	/**	The session id to send on the next request. `Client` has already stored it in your session
		store; this is here for callers persisting it somewhere else as well.
	 **/
	public function sessionId(): ?string
	{	$sessionId = $this->raw['session_id'] ?? null;
		return is_string($sessionId) && $sessionId !== '' ? $sessionId : null;
	}

	/**	Changes when the account's configuration changes -- the key to cache action content on. **/
	public function cacheVersion(): ?int
	{	return isset($this->raw['cache_version']) ? (int)$this->raw['cache_version'] : null;
	}

	/**	The request's visitor (`pz_visitor_id`), as its canonical decimal - or null when the answer
		names none. For an anonymous visitor this is the id to keep from now on, and `Client` has
		already given it to the `VisitorId` the call was made for (SPEC section 1).

		Field 1 of the answer's session when it has no `pz_visitor_id`: a server from before protocol
		2 names its visitor nowhere else, and answers a request without `user_id` as a new random
		visitor. Taken, the next request sends that visitor with its session, and the server continues
		it; not taken, every request was a new visitor, and no session was ever sent again - it was
		always another visitor's (SPEC section 1, "The server first"; the independent review of P7).
	 **/
	public function visitorId(): ?string
	{	$id = $this->raw['pz_visitor_id'] ?? null;
		if (is_string($id) or is_int($id))
		{	return VisitorId::canonical($id);
		}
		return Session::visitor($this->sessionId());
	}

	/**	The width the account mints new visitor ids at (`id_bits`), 32 or 64 - or null when the answer
		does not say. `Client::idBits()` keeps the last one.
	 **/
	public function idBits(): ?int
	{	$bits = $this->raw['id_bits'] ?? null;
		return $bits === 32 || $bits === 64 ? $bits : null;
	}

	/**	The Personyze tag's half of a handoff (SPEC 10.1), when the request asked for one and the
		visitor is not a bot: `js`, `sr`, `uid`, `st`, `ls`, `si`, `now`, `bh`, `hs` - `uid` a string,
		the visitor at any width.
	 **/
	public function handoff(): ?array
	{	$handoff = $this->raw['handoff'] ?? null;
		return is_array($handoff) && isset($handoff['js']) ? $handoff : null;
	}

	public function isEmpty(): bool
	{	return !$this->actionIds;
	}

	/**	True when the call failed and was absorbed - the outage `on_failure` has already heard of. **/
	public function failed(): bool
	{	return $this->error !== null;
	}

	/**	Why the call failed, when it did. **/
	public function error(): ?Throwable
	{	return $this->error;
	}

	/**	The response exactly as it arrived, for anything not modelled above. Empty when the call
		failed.
	 **/
	public function raw(): array
	{	return $this->raw;
	}

	/** @return int[] */
	private static function intList($value): array
	{	if (!is_array($value))
		{	return [];
		}
		return array_values(array_map('intval', $value));
	}
}
