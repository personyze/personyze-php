<?php

namespace Personyze;

/**	Who the visitor is, when your site does not know them by an id of its own, and what a server
	can tell about them from the request.

		$visitor = Personyze\Visitor::id($currentUser?->id);    // your id, or a VisitorId
		$decisions = $personyze->decide($visitor, 'urn:personyze:doc:home', Personyze\Visitor::context());

	`Page` does all of this itself; these are for an integration that calls `Client` directly.
 **/
final class Visitor
{	/**	The anonymous visitor's cookie, named as the Node SDK names its own, so one site served by
		both keeps one visitor.

		Not HttpOnly since 1.2.0, nor is `_pz_new` (SPEC section 1): a script on the page may have to
		rewrite both, and every web port writes them alike - a site moving between ports on one domain
		is never stuck with a cookie it cannot rewrite.
	 **/
	const COOKIE = '_pz_uid';

	/**	`1` beside `_pz_uid` while its id was minted here and no answer has named it - all the web
		ports alike (SPEC section 1, "New survives a first call that got no answer"). A first call that
		timed out may have been logged all the same; sent as new again, the server derives the same
		replacement, and the visitor is neither split nor left at 32 bits. Kept for the request only,
		the next one sent the id as not new: a returning 32-bit visitor, never upgraded.
	 **/
	const COOKIE_NEW = '_pz_new';

	/**	Anonymous ids minted at 32 bits start here: lower ones are reserved (`WConf::$user_id_reserved_range`
		- the server's own, for imported and API profiles), and the Personyze tag never mints one there
		either - an SDK visitor the tag adopts must not collide with one it made itself. A 64-bit id is
		minted far from both (`VisitorId::mint()`).
	 **/
	const ANONYMOUS_MIN = 500000000;

	const ANONYMOUS_MAX = 2147483647;

	/**	A year, as the tag keeps its own visitor. **/
	const COOKIE_TTL = 365*24*60*60;

	const COOKIE_OPTIONS = ['secure', 'samesite', 'path', 'domain', 'ttl', 'writer'];

	/**	This request's anonymous visitor, once one has been handed out. Asked for again in the same
		request - by `Page`, then by a template calling `id()` - it is the same object: still new until
		an answer names it, and holding the id an answer gave it. Two objects would send one visitor
		twice as two things, the second not new, so never given the account's width.
	 **/
	private static ?VisitorId $current = null;

	/**	The visitor of this request: `$known` when you know who it is - your own user id, which is
		what keeps a person logged in on Monday and anonymous on Tuesday in one A/B arm, sent as
		`user_id` - else the anonymous visitor this browser already has, else a new one, remembered in
		a cookie: a `VisitorId`, sent as Personyze's own visitor id (protocol 2).

		A new id has to be remembered before the page starts going out. Asked later, it is still
		returned, but the browser never gets it - every page a new visitor - and a warning says so.
		It is kept new (`_pz_new`) until an answer names it; when an answer names another id for the
		visitor (the server gave a new 32-bit one a 64-bit id), the cookies are written again, beside
		the session that came with it.

		@param array $cookie `secure` (default: the request's scheme), `samesite` (Lax), `path` (/),
			`domain`, `ttl` (a year), and `writer` - `function (string $name, string $value, array $options)`
			in place of `setcookie()`, for a framework with response objects of its own, and for tests.
		@param int $bits The width to mint a new visitor at: `Client::idBits()`, the last answer's. 32 when
			you do not know - the server mints it again at 64 where the account does, and the answer's id
			takes its place.
	 **/
	public static function id(int|string|null $known = null, array $cookie = [], int $bits = 32): int|string|VisitorId
	{	if ($known !== null and $known !== '')
		{	return $known;
		}
		return self::anonymous
		(	null,
			$cookie,
			fn() => $bits,
			true,
			function (SessionStoreException $e)
			{	trigger_error($e->getMessage(), E_USER_WARNING);
			}
		);
	}

	/**	The anonymous visitor of this request: the one `$uid` names (the tag's, for `Page` - never new:
		the tag's own answer named it), else the one in the cookie, else a new one minted at `$bits()` -
		asked only then. With `$write`, put in the cookies when they hold another or say otherwise of
		its being new, and put there again when an answer changes either; `$onFailure` hears of a cookie
		that could not be set.

		@internal For `Page`. Call `id()`.
		@param callable(): int $bits
		@param callable(SessionStoreException): void $onFailure
	 **/
	public static function anonymous(?string $uid, array $cookie, callable $bits, bool $write, callable $onFailure): VisitorId
	{	self::checkCookieOptions($cookie);
		$visitor = $uid !== null ? VisitorId::from($uid) : self::stored();
		if ($visitor !== null and self::$current !== null and self::$current->id() === $visitor->id())
		{	return self::$current;
		}
		$visitor ??= VisitorId::mint($bits());
		if ($write)
		{	$visitor->onChange
			(	function (VisitorId $visitor) use ($cookie)
				{	self::remember($visitor, $cookie);
				}
			);
			if (($_COOKIE[self::COOKIE] ?? null) !== $visitor->id() or isset($_COOKIE[self::COOKIE_NEW]) !== $visitor->isNew())
			{	try
				{	self::remember($visitor, $cookie);
				}
				catch (SessionStoreException $e)
				{	$onFailure($e);
				}
			}
		}
		return self::$current = $visitor;
	}

	/**	A new anonymous visitor, minted at `$bits` (`VisitorId::mint()`). Not derived from anything
		about the visitor: a fingerprint would be both a privacy problem and unstable.
	 **/
	public static function anonymousId(int $bits = 32): VisitorId
	{	return VisitorId::mint($bits);
	}

	/**	The anonymous visitor in this browser's cookies, if they hold one - new when `_pz_new` says so.

		Exactly the ids a visitor is minted, by this SDK, the tag, or the server in place of one sent:
		[500,000,000, 2^31) and [-2^31, 0) at 32 bits, [-2^63+1, -2^31) and [2^62, 2^63-1] at 64
		(`VisitorId::fromBytes()`). It was 500,000,000..2^31-1 and nothing else: a visitor the server
		answered at 64 bits, or with a negative id, read as no visitor, and every page minted one more.
		Never the server's own ranges, [1, 500,000,000) and [2^31, 2^62) - imported and API profiles, and
		your own users as an older version of this SDK sent them - which a cookie anybody can set must
		not make its browser.
	 **/
	public static function stored(): ?VisitorId
	{	$value = $_COOKIE[self::COOKIE] ?? null;
		$visitor = is_string($value) ? VisitorId::from($value, ($_COOKIE[self::COOKIE_NEW] ?? null) === '1') : null;
		if ($visitor === null)
		{	return null;
		}
		// As text, as every id is: on a 32-bit PHP `(int)` saturates at 2^31-1, and a forged
		// 2147483648..9999999999 would pass for it.
		$id = $visitor->id();
		$minted = $id[0] == '-'
			|| strlen($id) == 9 && strcmp($id, (string)self::ANONYMOUS_MIN) >= 0
			|| strlen($id) == 10 && strcmp($id, (string)self::ANONYMOUS_MAX) <= 0
			|| strlen($id) == 19 && strcmp($id, '4611686018427387904') >= 0;
		return $minted ? $visitor : null;
	}

	/**	Put the visitor's id in its cookie, and whether it is new beside it (`COOKIE_NEW`): set for a
		new `VisitorId`, cleared otherwise. The two alike, neither HttpOnly (`COOKIE`).

		@throws SessionStoreException When the page has started going out.
	 **/
	public static function remember(int|string|VisitorId $id, array $cookie = []): void
	{	self::checkCookieOptions($cookie);
		$ttl = (int)($cookie['ttl'] ?? self::COOKIE_TTL);
		$options =
		[	'expires' => $ttl > 0 ? time() + $ttl : 0,
			'path' => (string)($cookie['path'] ?? '/'),
			'domain' => (string)($cookie['domain'] ?? ''),
			'secure' => isset($cookie['secure']) ? (bool)$cookie['secure'] : Http::isHttps(),
			'httponly' => false,
			'samesite' => (string)($cookie['samesite'] ?? 'Lax'),
		];
		$write = $cookie['writer'] ?? Http::setCookie(...);
		$_COOKIE[self::COOKIE] = (string)$id;
		$write(self::COOKIE, (string)$id, $options);
		$new = $id instanceof VisitorId && $id->isNew();
		if ($new or isset($_COOKIE[self::COOKIE_NEW]))
		{	if ($new)
			{	$_COOKIE[self::COOKIE_NEW] = '1';
			}
			else
			{	unset($_COOKIE[self::COOKIE_NEW]);
				$options['expires'] = 1;
			}
			$write(self::COOKIE_NEW, $new ? '1' : '', $options);
		}
	}

	/**	What the request says about the visitor's environment, as `decide()` context: the first of
		their languages, and a device type.

		Only what a server actually knows - no invented screen size. The device test is crude on
		purpose: it covers the distinction Personyze targets on, and the alternative is a user-agent
		database that needs updating forever. Pass your own context for anything better.
	 **/
	public static function context(?array $server = null): array
	{	$server ??= $_SERVER;
		$context = [];
		$language = trim(explode(',', (string)($server['HTTP_ACCEPT_LANGUAGE'] ?? ''))[0]);
		$language = trim(explode(';', $language)[0]);
		if ($language !== '')
		{	$context['languages'] = $language;
		}
		$ua = (string)($server['HTTP_USER_AGENT'] ?? '');
		if (preg_match('/\bMobile\b|\biPhone\b|\bAndroid\b.*\bMobile\b/i', $ua))
		{	$context['device_type'] = 'phone';
		}
		elseif (preg_match('/\biPad\b|\bTablet\b|\bAndroid\b/i', $ua))
		{	$context['device_type'] = 'tablet';
		}
		elseif ($ua !== '')
		{	$context['device_type'] = 'regular';
		}
		return $context;
	}

	private static function checkCookieOptions(array $cookie): void
	{	$unknown = array_diff(array_keys($cookie), self::COOKIE_OPTIONS);
		if ($unknown)
		{	throw new PersonyzeException('Unknown cookie option: '.implode(', ', $unknown).'. Known options: '.implode(', ', self::COOKIE_OPTIONS));
		}
		if (isset($cookie['writer']) and !is_callable($cookie['writer']))
		{	throw new PersonyzeException('Cookie option "writer" must be callable');
		}
	}
}
