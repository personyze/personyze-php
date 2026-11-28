<?php

namespace Personyze;

/**	What a client is allowed to read out of a `session_id`, and the decisions it has to make
	from it: is this session still alive, and is it this user's?

	The session string is opaque but for two fields. Field 0, space-separated, is the session's
	start time as a Unix timestamp, and the server guarantees a client may read it. Field 1 is the
	visitor the session belongs to - and the server takes the visitor from there, not from
	`user_id`, whenever a session is sent. Everything after them stays opaque.

	`new_session` cannot be hard-coded either way. Alongside a valid session, `new_session: true`
	does not mean "recover if stale" -- it means *start a new session*, and the server obeys.
	Omitting it is no better: a stale or corrupt session then answers `400 Invalid session_id`.
	So the client decides, exactly as the Android and iOS SDKs do.
 **/
class Session
{	/**	The server's own session timeout. A session idle longer than this is finished, and the
		next request has to open a new one explicitly.
	 **/
	const TTL_MS = 90 * 60 * 1000;

	/**	A few seconds of margin, so a session on the edge of expiry is renewed deliberately here
		rather than rejected mid-flight by the server.
	 **/
	const EXPIRY_MARGIN_MS = 5000;

	/**	JavaScript's whitespace, which `Number()` trims: PHP's `trim()` knows only the ASCII part. **/
	const RE_JS_TRIM = '/^[\s\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+|[\s\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+$/u';

	/**	Is this stored session finished, so that the next request must open a new one?

		Anything unparseable -- a truncated cookie, a corrupted store, a value some other system
		wrote -- reads as start time 0, which compares as long expired. That is what makes a corrupt
		session heal itself instead of answering `400 Invalid session_id` forever.

		@param string|null $sessionId The stored session id, or null when there is none.
		@param int|null $nowMs Current time in milliseconds. For tests; defaults to now.
	 **/
	public static function isExpired(?string $sessionId, ?int $nowMs = null): bool
	{	if ($sessionId === null or trim($sessionId) === '')
		{	return true;
		}
		$nowMs ??= (int)round(microtime(true) * 1000);
		return self::startTime($sessionId)*1000 + self::TTL_MS - self::EXPIRY_MARGIN_MS <= $nowMs;
	}

	/**	Field 0 of the session string: when this session started, as a Unix timestamp.

		Leading digits only, and `0` for anything else. Deliberately not a plain `(int)` cast, which
		reads `"1e3"` as 1000 -- the rule this and every other port implements is "leading digits, or
		nothing".

		Absurdly wide numbers also read as 0. A Unix second stays ten digits until the year 2286, so
		anything longer is garbage that merely starts with digits, and taking it at face value would
		date the session far in the future -- never expired, never renewed, and the server rejecting
		it forever. Exactly the state this class exists to escape.
	 **/
	public static function startTime(?string $sessionId): int
	{	if ($sessionId !== null and preg_match('/^\s*(\d+)/', $sessionId, $match))
		{	$digits = ltrim($match[1], '0');
			return strlen($digits) <= 10 ? (int)$digits : 0;
		}
		return 0;
	}

	/**	Field 1 of the session string: the visitor it belongs to - or null when it is not a visitor id
		as the server writes one, `^-?[1-9]\d{0,18}$` within signed 64 bits.

		Up to 19 digits and a sign, read as text (SPEC section 1). It was ten digits at most, a 32-bit
		integer: on an account that mints 64-bit visitor ids, such a visitor's own session read as
		nobody's - kept by luck rather than by rule - and a 64-bit field 1 compared with anything as a
		PHP int would be only as exact as every cast on the way. And only as the server writes it:
		protocol 2 refuses any other (`400 Invalid session_id`), so `0042` read as 42 kept a session that
		failed every request until its start aged out (the independent review of P7).
	 **/
	public static function visitor(?string $sessionId): ?string
	{	$field = preg_split('/\s+/', trim((string)$sessionId))[1] ?? '';
		return VisitorId::canonical($field) === $field ? $field : null;
	}

	/**	Whether a stored session may be sent for `$visitor` (the visitor the server would make of the
		request, as text) - SPEC section 3. Not when field 1 names another visitor, nor when it names
		none the server writes in what is a session string (field 0, the start, a number): such a
		session is another visitor's, and refused. Kept when it cannot be told - a stored value that is
		no session string, a visitor that cannot be computed - and left to expire (`isExpired()`).
	 **/
	public static function belongsTo(string $sessionId, ?string $visitor): bool
	{	if (!ctype_digit(preg_split('/\s+/', trim($sessionId))[0]))
		{	// No session string: field 1 is not judged - SPEC section 3.
			return true;
		}
		$field = self::visitor($sessionId);
		return $field !== null && ($visitor === null || $field === $visitor);
	}

	/**	The visitor the server makes of a `user_id` - your own id for the visitor - as its canonical
		decimal, or null when it makes nobody of it (`sdkUserIdOf`, app-service mod_user_id; the same
		in both protocols).

		JavaScript's `Number()` of it, when that is a non-zero integer in signed 32 bits: trimmed,
		`''` is 0, decimal or exponent notation, `0x`/`0o`/`0b` literals, `Infinity` out of range.
		Anything else is the CRC-32 of its UTF-8 text, as a signed 32-bit integer - a number with a
		fraction too: the server took one as it stood until protocol 2 (2026-11), and this answered null
		for it, undecidable. A CRC-32 of 0 names nobody: null, as the server's.

		An int goes on the wire as a JSON number, and the server reads it as a double: past 2^53 it is
		rounded first, and the text hashed is JavaScript's for the double - 2^60 is "1152921504606847000"
		there. This hashed the exact digits, another visitor, so such a user's own session was never
		theirs: a new session on every request, a per-session A/B test re-bucketing each time (the
		independent review of P7; the Python port's `_js_string`).

		Why it matters: a stored session names its visitor, and the server believes the session over
		`user_id`. A session store keyed by something other than the user id - a browser cookie seen
		by two users - would otherwise report one user's activity under another's id and A/B arm.
	 **/
	public static function visitorOf(int|string $userId): ?string
	{	$number = is_int($userId) ? $userId : self::jsNumber($userId);
		if ($number !== null and $number != 0 and $number >= -0x80000000 and $number <= 0x7FFFFFFF and floor($number) == $number)
		{	return (string)(int)$number;
		}
		$text = is_int($userId) && ($userId > 2**53 || $userId < -2**53) ? self::jsString((float)$userId) : (string)$userId;
		$crc = crc32($text);
		return $crc == 0 ? null : (string)($crc > 0x7FFFFFFF ? $crc - 0x100000000 : $crc);
	}

	/**	JavaScript's `String()` of a whole double of 2^53 or more (ECMA-262 Number::toString): the
		fewest digits that read back as the same double - of those, the nearest - then zeros up to the
		decimal point; every PHP int is below 10^21, where JavaScript would switch to an exponent.

		Found with `sprintf()` alone. It was `var_export()` under `serialize_precision` -1, which needs
		`ini_set()` - disabled on some hosts, where `decide()` then threw rather than failing open (the
		confirm review of P7). Fewer than 15 digits are found at 15: a double tells every 15-digit
		decimal apart, so the nearest 15 are the fewest, padded. At 16, the nearest may not read back
		where the double's neighbours are unevenly spaced (a power of two) while the one on the double's
		other side does - only that one can - so both neighbours are tried. 17 always reads back.
	 **/
	private static function jsString(float $number): string
	{	$abs = abs($number);
		for ($n = 15; $n <= 17; $n++)
		{	[$mantissa, $exponent] = explode('e', sprintf('%.'.($n - 1).'e', $abs));
			$nearest = (int)str_replace('.', '', $mantissa);
			foreach ($n == 16 ? [$nearest, $nearest - 1, $nearest + 1] : [$nearest] as $digits)
			{	if ((float)($digits.'e'.((int)$exponent - $n + 1)) === $abs)
				{	// Digits before the point: the exponent's, one more if the neighbour gained a digit (or one less).
					$before = (int)$exponent + 1 + strlen((string)$digits) - $n;
					return ($number < 0 ? '-' : '').str_pad(rtrim((string)$digits, '0'), $before, '0');
				}
			}
		}
		throw new \LogicException('17 digits always read back');
	}

	/**	JavaScript's `Number(text)`: an int or float, `INF`, or null for NaN. **/
	private static function jsNumber(string $text): int|float|null
	{	$trimmed = preg_replace(self::RE_JS_TRIM, '', $text);
		// Not UTF-8: no JavaScript string could hold it as given, and it is no number either.
		if ($trimmed === null)
		{	return null;
		}
		if ($trimmed === '')
		{	return 0;
		}
		if (preg_match('/^0([xob])([0-9a-f]+)$/i', $trimmed, $m))
		{	$base = ['x' => 16, 'o' => 8, 'b' => 2][strtolower($m[1])];
			if (!preg_match($base == 16 ? '/^[0-9a-f]+$/i' : ($base == 8 ? '/^[0-7]+$/' : '/^[01]+$/'), $m[2]))
			{	return null;
			}
			return $base == 16 ? hexdec($m[2]) : ($base == 8 ? octdec($m[2]) : bindec($m[2]));
		}
		if (preg_match('/^[+-]?Infinity$/', $trimmed))
		{	return $trimmed[0] == '-' ? -INF : INF;
		}
		if (preg_match('/^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i', $trimmed))
		{	return $trimmed + 0;
		}
		return null;
	}
}
