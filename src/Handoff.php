<?php

namespace Personyze;

/**	Handing the visit over to the Personyze tag (SPEC 10.1): the browser's request as the server
	saw it, the visitor and session the tag holds in its cookies, and the `window._S_T_SSR` the tag
	takes the server's answer from. As the Node SDK's handoff.ts.

	Why: a page that carries both server-side decisions and the tag would otherwise be logged twice
	and decided twice. Handed over, the server logs and decides the page view as the tag's own would
	be, and the tag adopts that answer - the units the server placed, templates instantiated, clicks
	and closes reported - and does what only a browser can: popups, overlays, scripts.
 **/
final class Handoff
{	/**	The Personyze tag's own visitor and session cookies (stat-track-lib `make_id`). **/
	const COOKIE_USER = 'stat_track_u_id';

	const COOKIE_SESSION = '_stat_track_s_id';

	/**	The browser's request, to send with the decision as `handoff`: the page is then decided by
		its real address, referrer, user agent and IP, as the tag's own page view would be.

		@param string|null $ip The visitor's address when PHP's `REMOTE_ADDR` is a proxy's. See `Http::ip()`.
		@return array{url: string, referrer: string, user_agent: string, accept_language: string, ip: string}
	 **/
	public static function request(?array $server = null, ?string $ip = null): array
	{	$server ??= $_SERVER;
		return
		[	'url' => Http::url($server),
			'referrer' => (string)($server['HTTP_REFERER'] ?? ''),
			'user_agent' => (string)($server['HTTP_USER_AGENT'] ?? ''),
			'accept_language' => (string)($server['HTTP_ACCEPT_LANGUAGE'] ?? ''),
			'ip' => Http::ip($server, $ip),
		];
	}

	/**	The visitor and session the tag holds in its cookies, as an SDK session string.

		The tag writes each cookie as one URL-encoded `k=v&k=v` (each part encoded again). Its
		session start `_si` is the server's clock, as field 0 of our session string is, so the tag's
		session can be continued; the visit id is not in its cookies and is never needed here - a
		handoff always carries a Navigate, which opens a visit of its own.

		The visitor is read as text, up to 19 digits and a sign (`VisitorId::canonical()`): the tag
		mints 64-bit ids where the account does. Read as ten digits at most, as it was until 1.2.0, such
		a visitor was nobody here - this SDK minted one of its own and handed THAT to the tag, one person
		split in two (SPEC 10.1).

		@param array|null $cookies Cookies as PHP hands them out, decoded once. Default `$_COOKIE`.
		@return array{uid?: string, session?: string} `uid` the canonical decimal.
	 **/
	public static function tagIdentity(?array $cookies = null): array
	{	$cookies ??= $_COOKIE;
		$u = self::parseTagCookie($cookies[self::COOKIE_USER] ?? null);
		$s = self::parseTagCookie($cookies[self::COOKIE_SESSION] ?? null);
		$uid = VisitorId::canonical((string)($u['uid'] ?? ''));
		if ($uid === null)
		{	return [];
		}
		$si = self::int32($s['_si'] ?? '');
		$st = self::int32($u['st'] ?? '') ?: 1;
		$ls = self::int32($u['ls'] ?? '') ?: $si;
		$identity = ['uid' => $uid];
		if ($si > 0)
		{	$identity['session'] = "$si $uid 1 $st $ls 0 ".($s['_bh'] ?? '').' '.(($u['hs'] ?? '') == '1' ? 1 : 0);
		}
		return $identity;
	}

	/**	Which session this visitor's next call continues, with the tag on the page.

		Ours, if it is this visitor's and alive. Otherwise the session the tag is in, so a visitor
		arriving from pages only the tag saw stays in that session rather than starting another.
		Visitors are compared as the server reads them: a `VisitorId` - and the tag's uid - as the exact
		decimal it is, your own id as `Session::visitorOf()` makes it - an id that is not a number, an
		email, is a CRC-32 to the server, and compared as text it never matched.

		@param array{uid?: string, session?: string} $tag
	 **/
	public static function chooseSession(?string $stored, int|string|VisitorId $userId, array $tag): ?string
	{	$user = $userId instanceof VisitorId ? $userId->id() : Session::visitorOf($userId);
		$mine = $stored !== null && $stored !== '' && $user !== null && Session::visitor($stored) === $user;
		if ($mine and !Session::isExpired($stored))
		{	return $stored;
		}
		$tagSession = isset($tag['uid'], $tag['session']) && $user !== null && VisitorId::canonical((string)$tag['uid']) === $user ? $tag['session'] : null;
		if ($tagSession !== null and !Session::isExpired($tagSession))
		{	return $tagSession;
		}
		return $mine ? $stored : null;
	}

	/**	`window._S_T_SSR`, as a script element for the start of `<head>`. `run` is the server's
		answer to the page view, as it would have arrived from the tag's own request.
	 **/
	public static function script(array $answer): string
	{	return '<script>'.self::js($answer).'</script>';
	}

	/**	`window._S_T_SSR` as script text.

		`uid` goes as the answer has it - a string in protocol 2, which the tag reads at any width: a
		JSON number is exact only to 2^53 in the browser, and past it names somebody else.

		Inline in the page, so nothing in it may close the script element: `</script` and `<!--` are
		escaped where they occur, which only ever happens inside string literals (the answer is
		generated JS around JSON - an action's per-visitor HTML, say), where `<\/` still reads `</`.

		@param string|null $url The page the answer is for, when it can differ from the address bar.
		@param int|null $nav How many milliseconds the tag holds a client-side navigation for its answer (SPEC 10.2).
	 **/
	public static function js(array $answer, ?string $url = null, ?int $nav = null): string
	{	$data = ['v' => 1];
		foreach (['sr', 'uid', 'st', 'ls', 'si', 'now', 'bh', 'hs'] as $key)
		{	$data[$key] = $answer[$key] ?? null;
		}
		if ($url !== null)
		{	$data['url'] = $url;
		}
		if ($nav)
		{	$data['nav'] = $nav;
		}
		$json = json_encode($data, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_INVALID_UTF8_SUBSTITUTE);
		$js = str_replace('<!--', '<\!--', preg_replace('~</(script)~i', '<\/$1', (string)($answer['js'] ?? '')));
		return "window._S_T_SSR=$json;window._S_T_SSR.run=function(){\n$js\n};";
	}

	/**	One `k=v&k=v` tag cookie. A malformed pair is not worth the rest of the cookie. **/
	private static function parseTagCookie(mixed $value): array
	{	$out = [];
		foreach (explode('&', is_string($value) ? $value : '') as $pair)
		{	$eq = strpos($pair, '=');
			if ($eq)
			{	$out[rawurldecode(substr($pair, 0, $eq))] = rawurldecode(substr($pair, $eq + 1));
			}
		}
		return $out;
	}

	/**	JavaScript's `Number(x) | 0`, for the integers in the tag's cookies. **/
	private static function int32(string $value): int
	{	if (!is_numeric($value))
		{	return 0;
		}
		$n = (int)(float)$value;
		return $n >= -0x80000000 && $n <= 0x7FFFFFFF ? $n : 0;
	}
}
