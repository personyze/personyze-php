<?php

namespace Personyze\Tests\Support;

use Personyze\Response;
use Personyze\Session;
use Personyze\VisitorId;

/**	The visitor half of the real `/rest/tracker-v1`, for the fake servers of these tests: protocol 2
	as the server decides it (app-service mod_tracker sdk_visitor.ts, `sdkVisitorOf`), so that what
	the SDK sends is answered as it would be - a visitor id kept, refused, or replaced at 64 bits -
	and refused (400) where the server refuses it. And version 1, a server from before protocol 2.
 **/
final class FakePersonyze
{	/**	An answer to `$body` as the endpoint gives it: a session of the visitor the request is logged
		under, `pz_visitor_id` naming it and `id_bits` - or a 400.

		The visitor: field 1 of a valid session sent, else `pz_visitor_id`, else `user_id` as version 1
		keys it, else a new one. `$idBits` is the width the account mints at: 64 gives a new 32-bit
		visitor (`pz_visitor_new`) a 64-bit id. `$accepts64` (default: as it mints) whether it takes a
		64-bit visitor at all - one it does not mint, only when not new, as the server's `sdkVisitorOf`
		has it (`accepts64 && (mints64 || !visitorNew)`); else a 32-bit one in its place. A replacement
		is DERIVED, as the server's `derivedUserId`: the same id, the same replacement. A replaced
		visitor's request with no Navigate logs nothing, and is answered no session.

		@param (callable(string $visitor): array)|null $more The rest of the answer.
		@param int $protocol 1: a server from before protocol 2, which reads none of its fields.
	 **/
	public static function answer(array $body, int $idBits = 32, ?callable $more = null, int $protocol = 2, ?bool $accepts64 = null): Response
	{	if ($protocol == 1)
		{	return self::answerV1($body, $more);
		}
		if (($body['protocol'] ?? null) !== 2)
		{	return new Response(400, 'FakePersonyze: protocol 2 expected');
		}
		$hasVisitorId = array_key_exists('pz_visitor_id', $body) && $body['pz_visitor_id'] !== null && $body['pz_visitor_id'] !== '';
		$hasUserId = array_key_exists('user_id', $body) && $body['user_id'] !== null && trim((string)$body['user_id']) !== '';
		if ($hasVisitorId and $hasUserId)
		{	return new Response(400, "Send user_id (your own id for the visitor) or pz_visitor_id (Personyze's), not both");
		}
		$visitorId = null;
		if ($hasVisitorId)
		{	// Stricter than the server, which also takes a safe integer and a padded string: what this
			// SDK sends must be the canonical decimal, as text.
			if (!is_string($body['pz_visitor_id']) or VisitorId::canonical($body['pz_visitor_id']) !== $body['pz_visitor_id'])
			{	return new Response(400, 'Invalid pz_visitor_id: a visitor id is a whole number in 64 bits, as text');
			}
			$visitorId = $body['pz_visitor_id'];
		}
		// Protocol 2 reads field 1 exactly: a session whose field 1 is no id the server writes is refused.
		$session = self::session($body, true);
		if ($session === false)
		{	return new Response(400, 'Invalid session_id');
		}
		$sessionVisitor = $session ? $session[1] : null;
		$visitorNew = !empty($body['pz_visitor_new']) && $sessionVisitor === null;
		$named = $sessionVisitor ?? $visitorId ?? ($hasUserId ? Session::visitorOf($body['user_id']) : null);

		if ($named === null)
		{	$visitor = VisitorId::mint($idBits)->id();
		}
		elseif (!self::fitsInt32($named))
		{	$mints64 = $idBits == 64;
			$visitor = ($accepts64 ?? $mints64) && ($mints64 || !$visitorNew) ? $named : self::derived($named, 32);
		}
		elseif ($visitorNew and $idBits == 64 and $visitorId !== null)
		{	$visitor = self::derived($named, 64);
		}
		else
		{	$visitor = $named;
		}
		$replaced = $visitor !== $named;
		if ($replaced)
		{	$session = null;
		}
		$navigate = (bool)array_filter((array)($body['commands'] ?? []), fn($c) => is_array($c) && strtolower((string)($c[0] ?? '')) == 'navigate');
		$answer =
		[	'session_id' => $replaced && !$navigate ? null : self::sessionString($visitor, $session, !empty($body['new_session'])),
			'pz_visitor_id' => $visitor,
			'id_bits' => $idBits,
		];
		return new Response(200, json_encode($answer + ($more ? $more($visitor) : [])));
	}

	/**	A server from before protocol 2: `protocol`, `pz_visitor_id` and `pz_visitor_new` mean nothing
		to it, so a request without `user_id` or a session is a new random visitor; the answer names
		the visitor only in field 1 of its session.
	 **/
	private static function answerV1(array $body, ?callable $more): Response
	{	$session = self::session($body, false);
		if ($session === false)
		{	return new Response(400, 'Invalid session_id');
		}
		$hasUserId = isset($body['user_id']) && trim((string)$body['user_id']) !== '';
		$visitor = $session ? $session[1] : ($hasUserId ? Session::visitorOf($body['user_id']) : null);
		$visitor ??= (string)random_int(500000000, 2147483647);
		$answer = ['session_id' => self::sessionString($visitor, $session, !empty($body['new_session']))];
		return new Response(200, json_encode($answer + ($more ? $more($visitor) : [])));
	}

	/**	The parts of a valid session sent, null for none, false for an invalid one the server refuses
		(without `new_session`).
	 **/
	private static function session(array $body, bool $strict): array|false|null
	{	$text = $body['session_id'] ?? null;
		if (!is_string($text) or $text === '')
		{	return null;
		}
		$parts = explode(' ', $text);
		$valid = count($parts) >= 7 && (int)$parts[0] > 0 && preg_match('/^-?\d+$/D', $parts[1]) && (!$strict || VisitorId::canonical($parts[1]) === $parts[1]);
		if ($valid)
		{	return $parts;
		}
		return empty($body['new_session']) ? false : null;
	}

	private static function sessionString(string $visitor, ?array $session, bool $newSession): string
	{	$now = time();
		if ($session !== null and $session[1] === $visitor)
		{	return $newSession ? "$now $visitor 4242 ".((int)$session[3] + 1)." $now 0 3 0" : "$session[0] $visitor 4242 $session[3] $now 0 3 0";
		}
		return "$now $visitor 4242 1 $now 0 3 0";
	}

	/**	The server's `derivedUserId`, with a fixed key in place of its secret one: what a visitor id is
		replaced by, the same every time for the same id.
	 **/
	public static function derived(string $named, int $bits): string
	{	for ($i = 0; ; $i++)
		{	$mac = hash_hmac('sha256', "1:$named:$bits:$i", 'FakePersonyze', true);
			if ($bits == 64)
			{	$id = VisitorId::fromBytes(substr($mac, 0, 8));
				if ($id !== null)
				{	return $id;
				}
			}
			else
			{	$n = unpack('N', $mac)[1];
				$n = $n >= 0x80000000 ? $n - 0x100000000 : $n;
				if ($n != 0 and !($n >= 0 and $n < 500000000))
				{	return (string)$n;
				}
			}
		}
	}

	private static function fitsInt32(string $id): bool
	{	return strlen(ltrim($id, '-')) <= 10 && (int)$id >= -0x80000000 && (int)$id <= 0x7FFFFFFF;
	}
}
