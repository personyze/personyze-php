<?php

namespace Personyze\Tests;

use PHPUnit\Framework\TestCase;
use Personyze\ArraySessionStore;
use Personyze\Client;
use Personyze\CookieSessionStore;
use Personyze\PersonyzeException;
use Personyze\Session;
use Personyze\Tests\Support\FakeTransport;
use Personyze\Tests\Support\UserIdVectors;
use Personyze\VisitorId;

class SessionStoreTest extends TestCase
{	const KEY = 'FD09908F25BECB09D78EBEA1DADFB618651F612D';

	private array $cookiesBefore = [];

	protected function setUp(): void
	{	$this->cookiesBefore = $_COOKIE;
	}

	protected function tearDown(): void
	{	$_COOKIE = $this->cookiesBefore;
	}

	public function testArrayStoreRoundTrip()
	{	$store = new ArraySessionStore();

		$this->assertNull($store->load('123456'));
		$store->save('123456', 'S1');
		$this->assertSame('S1', $store->load('123456'));
		$this->assertNull($store->load('999'));

		$store->save('123456', 'S2');
		$this->assertSame(['123456' => 'S2'], $store->all());
	}

	public function testArrayStoreCanBeSeededFromYourOwnPersistence()
	{	$this->assertSame('S1', (new ArraySessionStore(['123456' => 'S1']))->load('123456'));
	}

	public function testCookieStoreRoundTrip()
	{	$written = [];
		$store = new CookieSessionStore
		([	'writer' => function ($name, $value, $options) use (&$written)
			{	$written[] = ['name' => $name, 'value' => $value, 'options' => $options];
			},
		]);

		$this->assertNull($store->load('123456'));
		$store->save('123456', 'S1');

		$this->assertCount(1, $written);
		$this->assertSame('personyze_session', $written[0]['name']);
		$this->assertStringContainsString('S1', $written[0]['value']);
		$this->assertTrue($written[0]['options']['httponly']);
		$this->assertSame('/', $written[0]['options']['path']);

		// Same request: setcookie() does not update $_COOKIE, so without the write-through a
		// decide() followed by a reportExecuted() would open a second session for one user.
		$this->assertSame('S1', $store->load('123456'));

		// Next request: the browser sends back what was written.
		$_COOKIE['personyze_session'] = $written[0]['value'];
		$this->assertSame('S1', (new CookieSessionStore())->load('123456'));
	}

	public function testCookieStoreIgnoresASessionIssuedForAnotherUser()
	{	$written = null;
		$store = new CookieSessionStore
		([	'writer' => function ($name, $value) use (&$written)
			{	$written = $value;
			},
		]);
		$store->save('123456', 'S1');
		$_COOKIE['personyze_session'] = $written;

		$fresh = new CookieSessionStore();
		$this->assertSame('S1', $fresh->load('123456'));
		$this->assertNull($fresh->load('999999'), 'a shared browser must not report one user under another');
	}

	public function testCookieStoreIgnoresGarbage()
	{	$_COOKIE['personyze_session'] = 'no-stamp-here';
		$this->assertNull((new CookieSessionStore())->load('123456'));

		$_COOKIE['personyze_session'] = '';
		$this->assertNull((new CookieSessionStore())->load('123456'));
	}

	public function testCookieStoreOptions()
	{	$written = null;
		$store = new CookieSessionStore
		([	'name' => 'my_sid',
			'ttl' => 0,
			'path' => '/shop',
			'domain' => 'example.com',
			'secure' => true,
			'httponly' => false,
			'samesite' => 'Strict',
			'writer' => function ($name, $value, $options) use (&$written)
			{	$written = ['name' => $name, 'options' => $options];
			},
		]);
		$store->save('1', 'S1');

		$this->assertSame('my_sid', $written['name']);
		$this->assertSame(0, $written['options']['expires'], 'ttl 0 means a browser-session cookie');
		$this->assertSame('/shop', $written['options']['path']);
		$this->assertSame('example.com', $written['options']['domain']);
		$this->assertTrue($written['options']['secure']);
		$this->assertFalse($written['options']['httponly']);
		$this->assertSame('Strict', $written['options']['samesite']);
	}

	public function testCookieStoreRejectsUnknownOptions()
	{	$this->expectException(PersonyzeException::class);
		new CookieSessionStore(['nmae' => 'typo']);
	}

	//	--- Session::isExpired(), which decides `new_session` (SPEC section 3) ---

	public function testNothingStoredIsExpired()
	{	$this->assertTrue(Session::isExpired(null));
		$this->assertTrue(Session::isExpired(''));
		$this->assertTrue(Session::isExpired('   '));
	}

	public function testAFreshSessionIsNotExpired()
	{	$nowMs = 1786219502000;
		$this->assertFalse(Session::isExpired('1786219502 777001234 103 1 1786219502 1 491 0', $nowMs));
		$this->assertFalse(Session::isExpired('1786219502 777001234 103 1 1786219502 1 491 0', $nowMs + 60*1000));
	}

	public function testASessionPastTheServerTimeoutIsExpired()
	{	$startedAt = 1786219502;
		$session = $startedAt.' 777001234 103 1 '.$startedAt.' 1 491 0';

		// The 90 minute mark, less the margin that keeps a session from expiring in flight.
		$this->assertFalse(Session::isExpired($session, ($startedAt + 90*60)*1000 - Session::EXPIRY_MARGIN_MS - 1));
		$this->assertTrue(Session::isExpired($session, ($startedAt + 90*60)*1000 - Session::EXPIRY_MARGIN_MS));
		$this->assertTrue(Session::isExpired($session, ($startedAt + 91*60)*1000));
	}

	public function testAnUnreadableSessionReadsAsLongExpiredSoItSelfHeals()
	{	// Anything the leading integer cannot be read out of: without this the visitor is stuck
		// on a session the server answers `400 Invalid session_id` to, forever.
		foreach (['corrupt-session', 'not-a-real-session-id', 'S1', '-1786219502 x', ' ', 'null', '{"session_id":"x"}', 'e1786219502'] as $garbage)
		{	$this->assertTrue(Session::isExpired($garbage, 1786219502000), "expected \"$garbage\" to read as expired");
		}
	}

	public function testStartTimeReadsFieldZeroAndNothingElse()
	{	$this->assertSame(1786219502, Session::startTime('1786219502 777001234 103 1 1786219502 1 491 0'));
		$this->assertSame(1786219502, Session::startTime(' 1786219502 777001234'));
		$this->assertSame(1786219502, Session::startTime('1786219502'));
		$this->assertSame(0, Session::startTime(null));
		$this->assertSame(0, Session::startTime(''));
		$this->assertSame(0, Session::startTime('abc 1786219502'));
		// Not a numeric cast: `(int)"1e3"` would be 1000.
		$this->assertSame(0, Session::startTime('e3 777001234'));
		// Too wide to be a Unix second, so garbage rather than a session starting in the year
		// 31690 -- which would never expire and never be renewed.
		$this->assertSame(0, Session::startTime('99999999999999999999 777001234'));
		$this->assertTrue(Session::isExpired('99999999999999999999 777001234', 1786219502000));
	}

	public function testCookieStoreIsSecureBehindATlsTerminatingProxy()
	{	$server = $_SERVER;
		$written = [];
		$store = new CookieSessionStore
		([	'writer' => function ($name, $value, $options) use (&$written)
			{	$written[] = $options['secure'];
			},
		]);
		try
		{	unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['REQUEST_SCHEME']);
			$store->save('1', 'S1');
			$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
			$store->save('1', 'S1');
			$_SERVER['HTTPS'] = 'on';
			unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
			$store->save('1', 'S1');
		}
		finally
		{	$_SERVER = $server;
		}
		$this->assertSame([false, true, true], $written);
	}

	//	--- Session::visitor() and visitorOf(): whose session it is ---

	public function testVisitorIsFieldOne()
	{	$this->assertSame('777001234', Session::visitor('1786219502 777001234 103 1 1786219502 1 491 0'));
		$this->assertSame('-963761860', Session::visitor('1786219502 -963761860 103 1'));
		$this->assertSame('99999999999', Session::visitor('1786219502 99999999999'), 'past 32 bits is somebody too');
		$this->assertNull(Session::visitor('1786219502'));
		$this->assertNull(Session::visitor('1786219502 abc'));
		$this->assertNull(Session::visitor('1786219502 0'), 'nobody');
		$this->assertNull(Session::visitor('1786219502 1e3'));
		$this->assertNull(Session::visitor(null));
	}

	/**	A 64-bit visitor, read exactly - as text, never through a float or `(int)`, which saturates. **/
	public function testFieldOneIsReadExactlyAtNineteenDigits()
	{	$this->assertSame('9223372036854775807', Session::visitor('1786219502 9223372036854775807 103 1 1786219502 1 491 0'));
		$this->assertSame('-9223372036854775807', Session::visitor('1786219502 -9223372036854775807 103 1'));
		$this->assertSame('4611686018567254321', Session::visitor('1786219502 4611686018567254321 103 1'));
		$this->assertSame('9007199254740993', Session::visitor('1786219502 9007199254740993 103 1'), 'one past what a double holds');
		$this->assertNull(Session::visitor('1786219502 9223372036854775808 103 1'), 'past 64 bits');
		$this->assertNull(Session::visitor('1786219502 -9223372036854775808 103 1'), '-2^63: nothing mints it');
		$this->assertNull(Session::visitor('1786219502 10000000000000000000 103 1'));
	}

	/**	Field 1 as the server writes it, and nothing else: protocol 2 refuses any other (`400 Invalid
		session_id`), so reading `0042` as 42 kept a session the server answers 400 to on every request.
	 **/
	public function testFieldOneIsReadStrictly()
	{	foreach (['0042', '-0042', '00', '0', '-0', '+5', '5.0', '1e3', '12345678901234567890', '９'] as $field)
		{	$this->assertNull(Session::visitor("1786219502 $field 103 1 1786219502 0 491 0"), $field);
		}
	}

	/**	An `int` past 2^53 goes on the wire as a JSON number, which the server reads as a double, and
		hashes JavaScript's `String()` of: 2^60 is "1152921504606847000" there. Hashing the exact digits
		named another visitor, and the visitor's own session was dropped on every request.
	 **/
	public function testAUserIdPast2To53IsHashedAsTheServerReadsIt()
	{	$this->assertSame(Session::visitorOf('1152921504606847000'), Session::visitorOf(2**60));
		$this->assertSame(Session::visitorOf(2**60), Session::visitorOf(2**60 + 1), 'one double');
		$this->assertSame('1765238408', Session::visitorOf(1234567890123456789), 'what the live server keyed');
		$this->assertSame('-747760871', Session::visitorOf('1234567890123456789'), 'text is hashed as it is written');
		$this->assertSame(Session::visitorOf('-1152921504606847000'), Session::visitorOf(-(2**60)));
		$this->assertSame(Session::visitorOf('9223372036854776000'), Session::visitorOf(PHP_INT_MAX));
		$this->assertSame(Session::visitorOf('-9223372036854776000'), Session::visitorOf(PHP_INT_MIN));
		$this->assertSame(Session::visitorOf('9007199254740992'), Session::visitorOf(2**53), 'exact up to 2^53');
		$this->assertSame(Session::visitorOf('9007199254740994'), Session::visitorOf(2**53 + 2));
		$this->assertSame(Session::visitorOf('9007199254740992'), Session::visitorOf(2**53 + 1), 'rounds to even');
	}

	/**	SPEC section 3: a stored value is a session string when its field 0, the start, reads as a
		number - and only then is field 1 judged. Anything else is kept, and left to expire.
	 **/
	public function testOnlyASessionStringIsJudgedByItsFieldOne()
	{	$this->assertTrue(Session::belongsTo('1786219502 123 103 1 1786219502 0 491 0', '123'));
		$this->assertFalse(Session::belongsTo('1786219502 777001234 103 1 1786219502 0 491 0', '123'), 'another visitor\'s');
		$this->assertFalse(Session::belongsTo('1786219502 0123 103 1 1786219502 0 491 0', '123'), 'no visitor the server writes: another\'s');
		$this->assertTrue(Session::belongsTo('1786219502 777001234 103 1', null), 'a visitor that cannot be told');
		foreach (['corrupt 777001234 103 1 1786219502 0 491 0', 'S1', '-1786219502 777001234', 'e1786219502 0123'] as $stored)
		{	$this->assertTrue(Session::belongsTo($stored, '123'), $stored);
		}
	}

	/**	`ini_set()` is disabled on some hosts: the JavaScript text of a big `user_id` must not need it.
		Throwing there, `decide()` took the page down rather than failing open.
	 **/
	public function testAUserIdPast2To53NeedsNoIniSet()
	{	$autoload = var_export(dirname(__DIR__).'/tests/bootstrap.php', true);
		$command = escapeshellarg(PHP_BINARY).' -n -d disable_functions=ini_set,ini_get -r '.escapeshellarg('require '.$autoload.'; echo Personyze\Session::visitorOf(1234567890123456789), " ", Personyze\Session::visitorOf(2**60) === Personyze\Session::visitorOf("1152921504606847000") ? "same" : "differs";').' 2>&1';
		$this->assertSame('1765238408 same', trim((string)shell_exec($command)));
	}

	/**	JavaScript's `String()` of the double a JSON number is read as, for every power of two a PHP
		int can be past 2^53 - where a double's neighbours are unevenly spaced - and others, as
		JavaScript writes them (Node, 2026-11-17).
	 **/
	public function testTheTextOfABigUserIdIsJavaScripts()
	{	$expected =
		[	'18014398509481984' => '18014398509481984',
			'36028797018963968' => '36028797018963970',
			'72057594037927936' => '72057594037927940',
			'144115188075855872' => '144115188075855870',
			'288230376151711744' => '288230376151711740',
			'576460752303423488' => '576460752303423500',
			'1152921504606846976' => '1152921504606847000',
			'2305843009213693952' => '2305843009213694000',
			'4611686018427387904' => '4611686018427388000',
			'9223372036854775807' => '9223372036854776000',
			'-9223372036854775808' => '-9223372036854776000',
			'9007199254740993' => '9007199254740992',
			'9007199254740995' => '9007199254740996',
			'999999999999999999' => '1000000000000000000',
			'1000000000000000000' => '1000000000000000000',
			'1234567890123456789' => '1234567890123456800',
			'100000000000000001' => '100000000000000000',
			'12345678901234567' => '12345678901234568',
			'9223372036854774784' => '9223372036854775000',
		];
		foreach ($expected as $int => $text)
		{	$this->assertSame(Session::visitorOf($text), Session::visitorOf((int)$int), "$int as $text");
		}
	}

	/**	The server's `Number(user_id)` when that is a non-zero 32-bit integer, else the signed CRC-32
		of the text (`sdkUserIdOf`) - as the decimal text every visitor id is compared as.
	 **/
	public function testVisitorOfIsWhatTheServerMakesOfUserId()
	{	$crc = function (string $text)
		{	$crc = crc32($text);
			return (string)($crc > 0x7FFFFFFF ? $crc - 0x100000000 : $crc);
		};
		$this->assertSame('42', Session::visitorOf(42));
		$this->assertSame('-42', Session::visitorOf(-42));
		$this->assertSame('42', Session::visitorOf('42'));
		$this->assertSame('42', Session::visitorOf(" 42\n"));
		$this->assertSame('42', Session::visitorOf("\u{A0}42"), 'JavaScript trims more than ASCII');
		$this->assertSame('16', Session::visitorOf('0x10'));
		$this->assertSame('8', Session::visitorOf('0o10'));
		$this->assertSame('2', Session::visitorOf('0b10'));
		$this->assertSame('1000', Session::visitorOf('1e3'));
		$this->assertSame('12', Session::visitorOf('12.0'));
		$this->assertSame('2147483647', Session::visitorOf('2147483647'));
		$this->assertSame($crc('2147483648'), Session::visitorOf('2147483648'), 'out of range');
		$this->assertSame($crc('3000000000'), Session::visitorOf(3000000000));
		$this->assertSame($crc('9223372036854775807'), Session::visitorOf('9223372036854775807'), 'a 64-bit number as YOUR id is a CRC-32, as it always was');
		$this->assertSame($crc('0'), Session::visitorOf(0), 'zero is no id');
		$this->assertSame($crc('0'), Session::visitorOf('0'));
		$this->assertSame($crc('  '), Session::visitorOf('  '), 'blank is 0, and the hash is of the text as given');
		$this->assertSame($crc('Infinity'), Session::visitorOf('Infinity'));
		$this->assertSame($crc('-0x10'), Session::visitorOf('-0x10'), 'no sign on a hex literal');
		$this->assertSame($crc('42abc'), Session::visitorOf('42abc'));
		$this->assertSame('-963761860', Session::visitorOf('pythonsdk-test-6ada7418@example.com'), 'what the live server put in field 1');
		$this->assertSame($crc('1.5'), Session::visitorOf('1.5'), 'a fraction is hashed too, since the server of protocol 2');
		$this->assertNull(Session::visitorOf(''), 'a CRC-32 of 0 names nobody');
	}

	/**	The server's own vectors of version 1's coercion, which protocol 2 keeps for `user_id`. **/
	public function testVisitorOfAgreesWithTheServersVectors()
	{	foreach (UserIdVectors::get('sdkV1') as [$userId, $visitor])
		{	$this->assertSame($visitor, Session::visitorOf($userId), json_encode($userId));
		}
	}

	public function testClientRoundTripsThroughTheCookieStore()
	{	$written = null;
		$store = new CookieSessionStore
		([	'writer' => function ($name, $value) use (&$written)
			{	$written = $value;
			},
		]);
		$transport = new FakeTransport
		([	FakeTransport::ok(['session_id' => 'S1']),
			FakeTransport::ok(['session_id' => 'S2']),
		]);
		$client = new Client(self::KEY, ['transport' => $transport, 'session_store' => $store]);

		$client->decide(123456, 'doc');
		$this->assertNull($transport->sent[0]['body']['session_id']);

		$client->decide(123456, 'doc');
		$this->assertSame('S1', $transport->sent[1]['body']['session_id']);
		$this->assertStringContainsString('S2', (string)$written);
	}
}
