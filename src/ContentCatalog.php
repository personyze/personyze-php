<?php

namespace Personyze;

/**	The account's action content, placeholder definitions and tag snippet, fetched once and kept in
	a `Cache`.

	None of it depends on the visitor, so all of it is shared across requests and users; only the
	decision (SPEC section 8) must never be. `cache_version` changes whenever the account's
	configuration does, and an entry fetched under another version is fetched again.
 **/
final class ContentCatalog
{	/**	How long a versioned entry may linger. It is never used under another version, so this only
		bounds the room a dead one takes.
	 **/
	const TTL = 86400;

	/**	The snippet changes when the account's domain list does. An hour, as the Node SDK. **/
	const SNIPPET_TTL = 3600;

	/**	Not `match_many`: with it the tag still attaches each action to one element, the first. **/
	const PLACEMENT_COLUMNS = ['html_change', 'style_override_empty', 'style_override_occupied'];

	private string $prefix;

	public function __construct(private Client $client, private Cache $cache)
	{	$this->prefix = 'personyze:'.$client->fingerprint().':';
	}

	/**	What the page should hold for these decisions, and the actions that cannot become a unit.

		@return array{units: Unit[], skipped: array<int, array{actionId: int, reason: string}>}
	 **/
	public function units(Decisions $decisions, bool $templates = false): array
	{	$version = (int)$decisions->cacheVersion();
		$actions = $this->rows('action', $decisions->actionIds(), $version, fn(array $ids) => $this->client->actions($ids));
		$placeholderIds = [];
		foreach ($actions as $row)
		{	foreach ((array)($row['placeholders'] ?? []) as $id)
			{	$placeholderIds[(int)$id] = (int)$id;
			}
		}
		$placeholders = $this->rows('placeholder', array_values($placeholderIds), $version, fn(array $ids) => $this->placeholderRows($ids));
		$units = [];
		$skipped = [];
		foreach ($decisions->actions() as $action)
		{	$id = (int)($action['id'] ?? 0);
			$row = $actions[$id] ?? null;
			if (!$row)
			{	$skipped[] = ['actionId' => $id, 'reason' => 'the actions endpoint did not return this action'];
				continue;
			}
			$rendered = Inject::renderAction($row, isset($action['data']) && is_array($action['data']) ? $action['data'] : null, $templates);
			if (isset($rendered['skip']))
			{	$skipped[] = ['actionId' => $id, 'reason' => $rendered['skip']];
				continue;
			}
			$order = $row['placeholder_order'] ?? null;
			$units[] = new Unit
			(	$id,
				$rendered['html'],
				array_values
				(	array_filter
					(	array_map(fn($p) => isset($placeholders[(int)$p]) ? Placeholder::fromRow($placeholders[(int)$p]) : null, (array)($row['placeholders'] ?? [])),
					)
				),
				$order === null || $order === '' ? Inject::DEFAULT_ORDER : (int)$order,
			);
		}
		return ['units' => $units, 'skipped' => $skipped];
	}

	/**	The account's tag snippet (`GET /rest/tracker_code`). Throws when it cannot be had; a failure
		is not cached, so the next page asks again.
	 **/
	public function trackerCode(): string
	{	$key = $this->prefix.'snippet';
		$code = $this->cache->get($key);
		if (!is_string($code) or $code === '')
		{	$code = $this->client->trackerCode();
			$this->cache->set($key, $code, self::SNIPPET_TTL);
		}
		return $code;
	}

	/**	Rows by id, from the cache where it holds them under this version, else fetched and kept.

		@param callable(int[]): array[] $fetch
		@return array<int, array>
	 **/
	private function rows(string $kind, array $ids, int $version, callable $fetch): array
	{	$out = [];
		$missing = [];
		foreach ($ids as $id)
		{	$hit = $this->cache->get($this->prefix.$kind.':'.$id);
			if (is_array($hit) and ($hit['version'] ?? null) === $version and is_array($hit['row'] ?? null))
			{	$out[$id] = $hit['row'];
			}
			else
			{	$missing[] = $id;
			}
		}
		if ($missing)
		{	foreach ($fetch($missing) as $row)
			{	$id = (int)($row['id'] ?? 0);
				$out[$id] = $row;
				$this->cache->set($this->prefix.$kind.':'.$id, ['version' => $version, 'row' => $row], self::TTL);
			}
		}
		return $out;
	}

	/**	Placeholders with the placement columns. A server older than those columns answers 400 for
		them: then the basic ones - every placeholder fills from inside, the tag's default - and that
		is remembered for a day rather than asked again on every page.
	 **/
	private function placeholderRows(array $ids): array
	{	$basicKey = $this->prefix.'basic-placeholders';
		if (!$this->cache->get($basicKey))
		{	try
			{	return $this->client->placeholders($ids, array_merge(Client::PLACEHOLDER_COLUMNS, self::PLACEMENT_COLUMNS));
			}
			catch (BadRequestException $e)
			{	if (!preg_match("/doesn't exist/i", $e->getMessage()))
				{	throw $e;
				}
				$this->cache->set($basicKey, true, self::TTL);
			}
		}
		return $this->client->placeholders($ids);
	}
}
