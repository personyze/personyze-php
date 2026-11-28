<?php

namespace Personyze\Tests;

use PHPUnit\Framework\TestCase;
use Personyze\ArraySessionStore;
use Personyze\Handoff;
use Personyze\TagSessionStore;
use Personyze\VisitorId;

class HandoffTest extends TestCase
{	public function testTheTagsCookiesAreReadAsASession()
	{	$now = time();
		$identity = Handoff::tagIdentity
		([	Handoff::COOKIE_USER => 'uid=987654321&st=4&ls='.($now - 86400).'&hs=1',
			Handoff::COOKIE_SESSION => '_si='.($now - 600).'&_sid=123&_bh=7%2C8',
		]);
		$this->assertSame(['uid' => '987654321', 'session' => ($now - 600).' 987654321 1 4 '.($now - 86400).' 0 7,8 1'], $identity);
	}

	public function testATagVisitorWithoutASessionOrWithoutAnIdIsLittleOrNothing()
	{	$this->assertSame(['uid' => '5'], Handoff::tagIdentity([Handoff::COOKIE_USER => 'uid=5']));
		$this->assertSame([], Handoff::tagIdentity([Handoff::COOKIE_USER => 'uid=0']));
		$this->assertSame([], Handoff::tagIdentity([Handoff::COOKIE_USER => 'uid=abc&st=1']));
		$this->assertSame([], Handoff::tagIdentity([Handoff::COOKIE_USER => 'uid=9223372036854775808']), 'past 64 bits');
		$this->assertSame([], Handoff::tagIdentity([]));
		$this->assertSame([], Handoff::tagIdentity([Handoff::COOKIE_USER => ['not', 'a', 'string']]));
	}

	/**	The tag mints 64-bit ids where the account does: its visitor is read exactly, as text - at ten
		digits it was nobody, and the SDK minted a visitor beside it (SPEC 10.1).
	 **/
	public function testTheTags64BitVisitorIsReadExactly()
	{	$now = time();
		foreach (['9223372036854775807', '-9223372036854775807', '4611686018567254321', '-1520401369231049551'] as $uid)
		{	$identity = Handoff::tagIdentity
			([	Handoff::COOKIE_USER => 'uid='.$uid.'&st=3&ls='.($now - 86400),
				Handoff::COOKIE_SESSION => '_si='.($now - 600).'&_bh=7',
			]);
			$this->assertSame(['uid' => $uid, 'session' => ($now - 600).' '.$uid.' 1 3 '.($now - 86400).' 0 7 0'], $identity);
		}
		$this->assertSame(['uid' => '42'], Handoff::tagIdentity([Handoff::COOKIE_USER => 'uid=0042']), 'the canonical decimal');
	}

	public function testA64BitVisitorKeepsItsSessionAndTheTags()
	{	$now = time();
		$uid = '-8814141089655705097';
		$visitor = VisitorId::from($uid);
		$ours = ($now - 60).' '.$uid.' 9 1 '.($now - 60).' 0 7 1';
		$tags = ($now - 30).' '.$uid.' 1 1 '.($now - 30).' 0 7 1';
		$tag = ['uid' => $uid, 'session' => $tags];
		$this->assertSame($ours, Handoff::chooseSession($ours, $visitor, $tag), 'ours: the same visitor, exactly');
		$this->assertSame($tags, Handoff::chooseSession(null, $visitor, $tag));
		$this->assertNull(Handoff::chooseSession($ours, VisitorId::from('-8814141089655705096'), ['uid' => '-8814141089655705096']), 'one apart is somebody else');
		$this->assertNull(Handoff::chooseSession($ours, $uid, $tag), 'the same digits as YOUR id are a CRC-32 to the server: another visitor');
	}

	/**	Ours only when its field 1 is this visitor as the server writes it: `0042` is answered 400. **/
	public function testOurSessionWithAnInvalidFieldOneIsNotOurs()
	{	$now = time();
		$ours = ($now - 60).' 0042 9 1 '.($now - 60).' 0 7 1';
		$tags = ($now - 30).' 42 1 1 '.($now - 30).' 0 7 1';
		$this->assertSame($tags, Handoff::chooseSession($ours, '42', ['uid' => '42', 'session' => $tags]));
		$this->assertNull(Handoff::chooseSession($ours, '42', []));
	}

	/**	With the tag, `Page` hands the store its visitor: the key alone - the decimal - cannot say that a
		64-bit one is Personyze's id rather than your own.
	 **/
	public function testTheTagStoreComparesItsVisitorExactly()
	{	$now = time();
		$uid = '4611686018567254321';
		$ours = ($now - 60).' '.$uid.' 9 1 '.($now - 60).' 0 7 1';
		$inner = new ArraySessionStore([$uid => $ours]);
		$this->assertSame($ours, (new TagSessionStore($inner, ['uid' => $uid], VisitorId::from($uid)))->load($uid));
		$this->assertNull((new TagSessionStore($inner, ['uid' => $uid]))->load($uid), 'without it, the key is taken for your own id');
	}

	public function testOurLiveSessionFirstThenTheTagsThenNone()
	{	$now = time();
		$ours = ($now - 60).' 42 9 1 '.($now - 60).' 0 7 1';
		$tags = ($now - 30).' 42 1 1 '.($now - 30).' 0 7 1';
		$tag = ['uid' => '42', 'session' => $tags];
		$this->assertSame($ours, Handoff::chooseSession($ours, '42', $tag));
		$this->assertSame($tags, Handoff::chooseSession(null, '42', $tag), 'a visitor arriving from pages only the tag saw stays in its session');
		$expired = ($now - 7200).' 42 9 1 '.($now - 7200).' 0 7 1';
		$this->assertSame($tags, Handoff::chooseSession($expired, '42', $tag));
		$this->assertSame($expired, Handoff::chooseSession($expired, '42', []), 'ours, expired - the client renews it');
		$this->assertNull(Handoff::chooseSession($ours, '43', ['uid' => '43']), 'another visitor\'s session is no session');
	}

	public function testAnIdThatIsNotANumberIsComparedAsTheServerReadsIt()
	{	// 'pythonsdk-test-6ada7418@example.com' is visitor -963761860 to the server (measured).
		$now = time();
		$email = 'pythonsdk-test-6ada7418@example.com';
		$live = ($now - 60).' -963761860 9 1 '.($now - 60).' 0 7 1';
		$this->assertSame($live, Handoff::chooseSession($live, $email, []));
		$this->assertNull(Handoff::chooseSession(($now - 60).' 555 9 1 '.($now - 60).' 0 7 1', $email, []));
	}

	public function testTheScriptCannotBeClosedEarly()
	{	$js = Handoff::js(['js' => 'f("</SCRIPT><!--x")', 'sr' => 1, 'uid' => 2, 'st' => 1, 'ls' => 3, 'si' => 4, 'now' => 5, 'bh' => '<b>', 'hs' => 0], 'https://x/<p>', 7000);
		$this->assertSame("window._S_T_SSR={\"v\":1,\"sr\":1,\"uid\":2,\"st\":1,\"ls\":3,\"si\":4,\"now\":5,\"bh\":\"\\u003Cb\\u003E\",\"hs\":0,\"url\":\"https://x/\\u003Cp\\u003E\",\"nav\":7000};window._S_T_SSR.run=function(){\nf(\"<\\/SCRIPT><\\!--x\")\n};", $js);
	}

	public function testTheTagGetsTheVisitorAsTheStringItCameAs()
	{	// Protocol 2's handoff.uid is text: as a JSON number the browser would round it, to somebody else.
		$js = Handoff::js(['js' => '', 'sr' => 1, 'uid' => '9223372036854775807', 'st' => 1, 'ls' => 3, 'si' => 4, 'now' => 5, 'bh' => '', 'hs' => 0]);
		$this->assertStringStartsWith('window._S_T_SSR={"v":1,"sr":1,"uid":"9223372036854775807",', $js);
	}

	public function testTheBrowsersRequest()
	{	$this->assertSame
		(	['url' => 'https://shop.example.com/p', 'referrer' => 'https://ref/', 'user_agent' => 'UA', 'accept_language' => 'en', 'ip' => '198.51.100.2'],
			Handoff::request(['HTTPS' => 'on', 'HTTP_HOST' => 'shop.example.com', 'REQUEST_URI' => '/p', 'HTTP_REFERER' => 'https://ref/', 'HTTP_USER_AGENT' => 'UA', 'HTTP_ACCEPT_LANGUAGE' => 'en', 'REMOTE_ADDR' => '10.0.0.1'], '198.51.100.2')
		);
	}
}
