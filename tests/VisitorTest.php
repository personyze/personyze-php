<?php

namespace Personyze\Tests;

use PHPUnit\Framework\TestCase;
use Personyze\Http;
use Personyze\PersonyzeException;
use Personyze\Tests\Support\UserIdVectors;
use Personyze\Visitor;
use Personyze\VisitorId;

class VisitorTest extends TestCase
{	private array $cookiesBefore = [];

	protected function setUp(): void
	{	$this->cookiesBefore = $_COOKIE;
	}

	protected function tearDown(): void
	{	$_COOKIE = $this->cookiesBefore;
	}

	public function testAKnownUserIsThatUser()
	{	$_COOKIE[Visitor::COOKIE] = '600000001';
		$this->assertSame(42, Visitor::id(42));
		$this->assertSame('ann@example.com', Visitor::id('ann@example.com'));
	}

	public function testAnAnonymousVisitorKeepsTheIdInTheCookie()
	{	$_COOKIE[Visitor::COOKIE] = '600000001';
		$visitor = Visitor::id();
		$this->assertInstanceOf(VisitorId::class, $visitor, 'Personyze\'s visitor, not one of yours');
		$this->assertSame('600000001', $visitor->id());
		$this->assertFalse($visitor->isNew(), 'an id read back has been answered before');
		$this->assertSame('600000001', (string)Visitor::id(''));
	}

	public function testANewVisitorGetsAnIdOutsideTheReservedRangeAndKeepsIt()
	{	unset($_COOKIE[Visitor::COOKIE]);
		$visitor = Visitor::id();
		$this->assertTrue($visitor->isNew());
		$this->assertGreaterThanOrEqual(Visitor::ANONYMOUS_MIN, (int)$visitor->id());
		$this->assertLessThanOrEqual(Visitor::ANONYMOUS_MAX, (int)$visitor->id());
		$this->assertSame($visitor->id(), $_COOKIE[Visitor::COOKIE]);
		$this->assertSame($visitor, Visitor::id(), 'the same request sees the visitor it minted - still new');
	}

	public function testANewVisitorIsMintedAtTheWidthAsked()
	{	unset($_COOKIE[Visitor::COOKIE]);
		$visitor = Visitor::id(null, [], 64);
		$this->assertTrue($visitor->isNew());
		$this->assertTrue(self::isMinted64($visitor->id()), $visitor->id());
	}

	public function testAnAnswersIdIsPutInTheCookie()
	{	unset($_COOKIE[Visitor::COOKIE]);
		$visitor = Visitor::id();
		$this->assertTrue($visitor->answered('4611686018567254321'));
		$this->assertSame('4611686018567254321', $_COOKIE[Visitor::COOKIE]);
		$this->assertFalse($visitor->isNew());
		$this->assertSame($visitor, Visitor::id(), 'and it is still this request\'s visitor');
	}

	/**	Exactly the ids a visitor is minted - by this SDK, the tag, or the server in place of one sent:
		[500,000,000, 2^31) and [-2^31, 0) at 32 bits, [-2^63+1, -2^31) and [2^62, 2^63-1] at 64. Never
		the server's own ranges, [1, 500,000,000) and [2^31, 2^62) - imported and API profiles, and your
		own users as an older SDK sent them - which a cookie anybody can set must not make anybody.
	 **/
	public function testTheCookieHoldsExactlyTheIdsVisitorsAreMinted()
	{	foreach (['500000000', '600000001', '2147483647', '-1', '-2147483648', '-2147483649', '4611686018427387904', '9223372036854775807', '-9223372036854775807', '-1520401369231049551'] as $value)
		{	$_COOKIE[Visitor::COOKIE] = $value;
			$this->assertSame($value, Visitor::stored()?->id(), "\"$value\"");
		}
		foreach (['', 'abc', '0', '123', '499999999', '2147483648', '4611686018427387903', '1000000000000000000', '600000001x', ' 600000001', '+600000001', '9223372036854775808', '-9223372036854775808', '1e10', '6.0E8'] as $value)
		{	$_COOKIE[Visitor::COOKIE] = $value;
			$this->assertNull(Visitor::stored(), "\"$value\"");
		}
		$_COOKIE[Visitor::COOKIE] = ['600000001'];
		$this->assertNull(Visitor::stored(), 'not a string');
	}

	/**	"New" survives the request (SPEC section 1): a minted id is kept with `_pz_new=1` until an
		answer names it, so a first call that got no answer - a timeout the server may have logged - is
		sent as new again, and the server derives the same replacement: one visitor, at 64 bits.
	 **/
	public function testANewVisitorIsKeptNewInACookieUntilAnAnswerNamesIt()
	{	self::nextRequest([]);
		$visitor = Visitor::id();
		$this->assertSame('1', $_COOKIE[Visitor::COOKIE_NEW]);

		self::nextRequest($_COOKIE);
		$again = Visitor::id();
		$this->assertNotSame($visitor, $again, 'another request');
		$this->assertSame($visitor->id(), $again->id());
		$this->assertTrue($again->isNew(), 'the first call got no answer: still new');

		$again->answered($again->id());
		$this->assertArrayNotHasKey(Visitor::COOKIE_NEW, $_COOKIE, 'named: cleared');
		self::nextRequest($_COOKIE);
		$this->assertFalse(Visitor::id()->isNew());
	}

	/**	SPEC section 1: neither cookie is HttpOnly - a script on the page may have to rewrite both, and
		every web port writes them alike, so a site moving between ports on one domain is never stuck
		with a cookie it cannot rewrite.
	 **/
	public function testTheVisitorsCookiesAreAlikeAndNeitherIsHttpOnly()
	{	self::nextRequest([]);
		$written = [];
		$cookie =
		[	'path' => '/shop',
			'domain' => 'example.com',
			'secure' => true,
			'samesite' => 'Strict',
			'ttl' => 3600,
			'writer' => function (string $name, string $value, array $options) use (&$written)
			{	$written[] = [$name, $value, $options];
			},
		];
		$visitor = Visitor::id(null, $cookie);
		[[$uidName, $uid, $uidOptions], [$newName, $new, $newOptions]] = $written;
		$this->assertSame([Visitor::COOKIE, $visitor->id(), Visitor::COOKIE_NEW, '1'], [$uidName, $uid, $newName, $new]);
		$this->assertFalse($uidOptions['httponly'], 'a script on the page may have to rewrite it');
		$this->assertSame($uidOptions, $newOptions, 'alike');
		$this->assertSame(['/shop', 'example.com', true, 'Strict'], [$uidOptions['path'], $uidOptions['domain'], $uidOptions['secure'], $uidOptions['samesite']]);

		$visitor->answered('-1520401369231049551');
		[$name, $value, $options] = $written[3];
		$this->assertSame([Visitor::COOKIE, '-1520401369231049551'], [$written[2][0], $written[2][1]]);
		$this->assertSame([Visitor::COOKIE_NEW, ''], [$name, $value]);
		$this->assertLessThan(time(), $options['expires'], 'cleared');
		$this->assertSame('/shop', $options['path']);
	}

	/**	A new request, as far as `Visitor` can tell: its cookies, and none of the last one's objects. **/
	private static function nextRequest(array $cookies): void
	{	$_COOKIE = $cookies;
		(new \ReflectionProperty(Visitor::class, 'current'))->setValue(null, null);
	}

	//	--- VisitorId: minting (SPEC section 3) and reading ---

	public function testMintingAt32BitsIsAsBefore()
	{	for ($i = 0; $i < 50; $i++)
		{	$visitor = VisitorId::mint(32);
			$this->assertTrue($visitor->isNew());
			$this->assertMatchesRegularExpression('/^[1-9]\d{8,9}$/', $visitor->id());
			$this->assertGreaterThanOrEqual(Visitor::ANONYMOUS_MIN, (int)$visitor->id());
			$this->assertLessThanOrEqual(Visitor::ANONYMOUS_MAX, (int)$visitor->id());
		}
		$this->assertTrue(self::fitsInt32(VisitorId::mint()->id()), '32 when nothing has said otherwise');
	}

	public function testMintingAt64BitsDrawsUntilTheBytesFallWhereOnlyVisitorsAreMinted()
	{	$draws = ["\x00\x00\x00\x00\x00\x00\x00\x2A", hex2bin('FFFFFFFF80000000'), hex2bin('8000000000000000'), hex2bin('EAE6730296F73CB1'), hex2bin('7FFFFFFFFFFFFFFF')];
		$asked = [];
		$visitor = VisitorId::mint
		(	64,
			function (int $n) use (&$draws, &$asked)
			{	$asked[] = $n;
				return array_shift($draws);
			}
		);
		$this->assertSame('-1520401369231049551', $visitor->id(), 'the first draw outside [-2^31, 2^62) and -2^63');
		$this->assertSame([8, 8, 8, 8], $asked);
		$this->assertTrue($visitor->isNew());
		for ($i = 0; $i < 50; $i++)
		{	$this->assertTrue(self::isMinted64($id = VisitorId::mint(64)->id()), $id);
		}
	}

	/**	The server's `userIdFromBytes` vectors: the 64-bit mint, byte for byte. **/
	public function testFromBytesAgreesWithTheServersVectors()
	{	foreach (UserIdVectors::get('fromBytes') as [$hex, $id])
		{	$this->assertSame($id, VisitorId::fromBytes(hex2bin($hex)), $hex);
		}
	}

	public function testAVisitorIdIsTheCanonicalDecimalOfASigned64BitInteger()
	{	$this->assertSame('9223372036854775807', VisitorId::from('9223372036854775807')->id());
		$this->assertSame('-9223372036854775807', VisitorId::from('-9223372036854775807')->id());
		$this->assertSame('9223372036854775807', VisitorId::from(PHP_INT_MAX)->id(), 'a PHP int is exact');
		$this->assertSame('42', VisitorId::from('00042')->id(), 'leading zeros, as read before');
		$this->assertSame('-42', VisitorId::from('-0042')->id());
		$this->assertFalse(VisitorId::from('600000001')->isNew());
		foreach (['', '0', '-0', '000', '+42', ' 42', '42 ', "42\n", '4.2', '1e3', '0x10', '9223372036854775808', '-9223372036854775808', '10000000000000000000', '١٢٣'] as $text)
		{	$this->assertNull(VisitorId::from($text), json_encode($text));
		}
		$this->assertNull(VisitorId::from(0));
		$this->assertNull(VisitorId::from(PHP_INT_MIN), '-2^63: nothing mints it');
		$this->assertSame('-2147483648', VisitorId::canonical(-2147483648), 'what a 32-bit PHP calls PHP_INT_MIN is an id');
		$this->assertTrue(VisitorId::from('600000001', true)->isNew(), 'kept new, beside the id');
		$this->assertNull(VisitorId::canonical(4.2e9), 'never a float');
	}

	/**	The server's `parse` vectors, the canonical form: every one this SDK writes. **/
	public function testTheCanonicalFormAgreesWithTheServersVectors()
	{	foreach (UserIdVectors::get('parse') as [$text, $id])
		{	if ($id !== null or !preg_match('/^-?0\d/', $text))   // leading zeros: read here, refused there
			{	$this->assertSame($id, VisitorId::canonical($text), json_encode($text));
			}
		}
	}

	public function testAVisitorIdGoesToJsonAsAString()
	{	$visitor = VisitorId::from('9223372036854775807');
		$this->assertSame('{"pz_visitor_id":"9223372036854775807"}', json_encode(['pz_visitor_id' => $visitor]));
		$this->assertSame('9223372036854775807', "$visitor");
	}

	public function testAnAnswerNamesTheIdOnce()
	{	$visitor = VisitorId::mint(32);
		$replaced = [];
		$visitor->onChange
		(	function (VisitorId $visitor, string $previous) use (&$replaced)
			{	$replaced[] = [$previous, $visitor->id()];
			}
		);
		$minted = $visitor->id();
		$this->assertFalse($visitor->answered('not an id'), 'a garbled answer names nothing');
		$this->assertTrue($visitor->isNew());
		$this->assertTrue($visitor->answered('-1520401369231049551'));
		$this->assertFalse($visitor->isNew());
		$this->assertSame([[$minted, '-1520401369231049551']], $replaced);
		$this->assertFalse($visitor->answered('-1520401369231049551'), 'the same id again changes nothing');
		$this->assertCount(1, $replaced);
	}

	public function testAVisitorIdSurvivesSerializationWithoutItsCallback()
	{	$visitor = VisitorId::mint(32)->onChange(fn() => null);
		$copy = unserialize(serialize($visitor));
		$this->assertSame($visitor->id(), $copy->id());
		$this->assertTrue($copy->isNew());
	}

	public function testACookieOfTheWrongShapeIsNoVisitor()
	{	foreach (['', 'abc', '123', '499999999', '600000001x'] as $value)
		{	$_COOKIE[Visitor::COOKIE] = $value;
			$this->assertNull(Visitor::stored(), "\"$value\"");
		}
	}

	private static function isMinted64(string $id): bool
	{	// [-2^63+1, -2^31) or [2^62, 2^63-1], as text: 2^62 is 4611686018427387904.
		return $id[0] == '-' ? !self::fitsInt32($id) : strlen($id) == 19 && strcmp($id, '4611686018427387904') >= 0;
	}

	private static function fitsInt32(string $id): bool
	{	return strlen(ltrim($id, '-')) <= 10 && (int)$id >= -0x80000000 && (int)$id <= 0x7FFFFFFF;
	}

	public function testAMisspelledCookieOptionIsRefused()
	{	$this->expectException(PersonyzeException::class);
		Visitor::remember(600000001, ['same_site' => 'Lax']);
	}

	public function testContextIsTheFirstLanguageAndADeviceType()
	{	$this->assertSame
		(	['languages' => 'en-GB', 'device_type' => 'regular'],
			Visitor::context(['HTTP_ACCEPT_LANGUAGE' => 'en-GB,en;q=0.9', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/141.0'])
		);
		$this->assertSame(['languages' => 'fr', 'device_type' => 'phone'], Visitor::context(['HTTP_ACCEPT_LANGUAGE' => 'fr;q=0.8', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148']));
		$this->assertSame(['device_type' => 'tablet'], Visitor::context(['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 14; SM-X710) Safari/537.36']));
		$this->assertSame([], Visitor::context([]), 'nothing invented');
	}

	public function testHttpsBehindAProxy()
	{	$this->assertFalse(Http::isHttps([]));
		$this->assertTrue(Http::isHttps(['HTTPS' => 'on']));
		$this->assertFalse(Http::isHttps(['HTTPS' => 'off']));
		$this->assertTrue(Http::isHttps(['HTTP_X_FORWARDED_PROTO' => 'https']));
		$this->assertTrue(Http::isHttps(['HTTP_X_FORWARDED_PROTO' => 'https, http']), 'the first proxy is the one the browser reached');
		$this->assertFalse(Http::isHttps(['HTTP_X_FORWARDED_PROTO' => 'http', 'REQUEST_SCHEME' => 'https']));
		$this->assertTrue(Http::isHttps(['HTTP_X_FORWARDED_SSL' => 'on']));
	}

	public function testThePageAddressAndTheClientAddress()
	{	$this->assertSame('https://shop.example.com/p?q=1', Http::url(['HTTP_HOST' => 'shop.example.com', 'REQUEST_URI' => '/p?q=1', 'HTTP_X_FORWARDED_PROTO' => 'https']));
		$this->assertSame('203.0.113.7', Http::ip(['REMOTE_ADDR' => '::ffff:203.0.113.7']), 'an IPv4 visitor of a dual-stack server is IPv4');
		$this->assertSame('2a00:1450::1', Http::ip(['REMOTE_ADDR' => '2a00:1450::1']));
		$this->assertSame('198.51.100.2', Http::ip(['REMOTE_ADDR' => '10.0.0.1'], '198.51.100.2'));
	}

	public function testAPageRequestIsAGetForHtml()
	{	$this->assertTrue(Http::isPageRequest(['REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT' => 'text/html,application/xhtml+xml']));
		$this->assertFalse(Http::isPageRequest(['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'text/html']));
		$this->assertFalse(Http::isPageRequest(['REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT' => 'application/json']));
	}
}
