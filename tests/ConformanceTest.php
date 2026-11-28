<?php

namespace Personyze\Tests;

use PHPUnit\Framework\TestCase;
use Personyze\ArrayCache;
use Personyze\ArraySessionStore;
use Personyze\AuthException;
use Personyze\Client;
use Personyze\CurlTransport;
use Personyze\Handoff;
use Personyze\Page;
use Personyze\Response;
use Personyze\SessionStore;
use Personyze\Transport;
use Personyze\TransportException;
use Personyze\VisitorId;
use Throwable;

/**	The golden path, run against the real endpoint with a real key.

	Every port of this SDK ships these same eleven steps (SPEC section 9). Steps 4-11 are the
	ones that catch real regressions; 1-3 mostly catch a broken build. Steps 9-11 need an
	account that mints 64-bit visitor ids - account 1, the SDK test account.

	Not part of the default suite -- it needs the network and an account. Run it with:

		PERSONYZE_API_KEY=... vendor/bin/phpunit --testsuite conformance

	Optional: PERSONYZE_BASE_URL, PERSONYZE_USER_ID, PERSONYZE_DOCUMENT.
 **/
class ConformanceTest extends TestCase
{	private string $apiKey = '';

	private string $document = '';

	private int $userId = 0;

	private array $options = [];

	/** @var Throwable[] */
	private array $failures = [];

	protected function setUp(): void
	{	$this->apiKey = (string)getenv('PERSONYZE_API_KEY');
		if ($this->apiKey === '')
		{	$this->markTestSkipped('Set PERSONYZE_API_KEY to run the conformance suite against the real endpoint');
		}
		$this->document = (string)(getenv('PERSONYZE_DOCUMENT') ?: 'urn:personyze:doc:sdk-conformance');
		// A user id that is stable within a run but not across runs, so repeated runs do not
		// pile up on one profile -- and so a run cannot disturb a real visitor's A/B arm.
		$this->userId = (int)(getenv('PERSONYZE_USER_ID') ?: random_int(1000000, 2000000000));
		$this->failures = [];
		$this->options = ['timeout_ms' => 5000];
		$baseUrl = (string)getenv('PERSONYZE_BASE_URL');
		if ($baseUrl !== '')
		{	$this->options['base_url'] = $baseUrl;
		}
	}

	private function client(array $options = []): Client
	{	return new Client
		(	$options['api_key'] ?? $this->apiKey,
			array_diff_key($options, ['api_key' => 1]) + $this->options +
			[	'session_store' => new ArraySessionStore(),
				'on_failure' => function (Throwable $error)
				{	$this->failures[] = $error;
				},
			]
		);
	}

	/**	Steps 1-3: a fresh session comes back, it survives the next call, and reporting works. **/
	public function testFreshSessionPersistsAndCanBeReported()
	{	$store = new ArraySessionStore();
		$client = $this->client(['session_store' => $store]);

		$first = $client->decide($this->userId, $this->document);
		$this->assertSame([], $this->failures, 'step 1 must reach the endpoint');
		$this->assertNotNull($first->sessionId(), 'step 1: a session id comes back');
		$this->assertSame($first->sessionId(), $store->load((string)$this->userId));

		$second = $client->decide($this->userId, $this->document);
		$this->assertNotNull($second->sessionId(), 'step 2: the session survives');
		// The session string is opaque and this suite does not depend on its layout; but when
		// the user id is visible in it, it must still be the same user on the second call.
		if (strpos((string)$first->sessionId(), (string)$this->userId) !== false)
		{	$this->assertStringContainsString((string)$this->userId, (string)$second->sessionId());
		}

		$actionIds = $first->actionIds() ?: $second->actionIds();
		if (!$actionIds)
		{	$this->markTestIncomplete('step 3 needs a campaign matching this user; none was returned');
		}
		$client->reportExecuted($this->userId, $actionIds[0]);
		$this->assertSame([], $this->failures, 'step 3: reporting an executed action must not fail');
	}

	/**	Step 7: three calls in a row stay in one session.

		Field 3 of the session string is the session counter. It must stay at whatever it was,
		not climb 1, 2, 3 -- climbing means the client asked for a new session each time, and
		nothing else in this suite notices: every call succeeds and returns plausible decisions
		while the visitor is silently re-bucketed on each one.
	 **/
	public function testThreeDecisionsInARowKeepOneSession()
	{	$client = $this->client();

		$counters = [];
		for ($i = 0; $i < 3; $i++)
		{	$sessionId = $client->decide($this->userId, $this->document)->sessionId();
			$this->assertSame([], $this->failures, 'call '.($i + 1).' must reach the endpoint');
			$this->assertNotNull($sessionId);
			$parts = explode(' ', (string)$sessionId);
			$this->assertArrayHasKey(3, $parts, 'the session string must carry a session counter');
			$counters[] = $parts[3];
		}

		$this->assertSame([$counters[0], $counters[0], $counters[0]], $counters, 'the session counter must not advance: `new_session: true` next to a live session starts a new one');
	}

	/**	Step 4: a corrupt stored session recovers instead of raising.

		Unreadable means "no start time", which reads as long expired, so this call carries
		`new_session: true` and the endpoint answers with a fresh session rather than
		`400 Invalid session_id`.
	 **/
	public function testCorruptStoredSessionRecovers()
	{	$store = new ArraySessionStore([(string)$this->userId => 'not-a-real-session-id']);
		$decisions = $this->client(['session_store' => $store])->decide($this->userId, $this->document);

		$this->assertSame([], $this->failures);
		$this->assertNotNull($decisions->sessionId(), 'a stale session must self-heal, not error');
		$this->assertNotSame('not-a-real-session-id', $store->load((string)$this->userId));
	}

	/**	Step 5: a bad key is the auth error type, not a generic one. **/
	public function testBadKeyRaisesAuthException()
	{	$client = $this->client(['api_key' => 'not-a-valid-api-key']);
		$this->expectException(AuthException::class);
		$client->decide($this->userId, $this->document);
	}

	/**	Step 6: an unreachable host is empty decisions and a fired callback, not a raise. **/
	public function testUnreachableHostFailsOpen()
	{	$client = $this->client(['base_url' => 'https://unreachable.invalid', 'timeout_ms' => 1000]);

		$decisions = $client->decide($this->userId, $this->document);

		$this->assertTrue($decisions->isEmpty());
		$this->assertCount(1, $this->failures);
		$this->assertInstanceOf(TransportException::class, $this->failures[0]);
	}

	/**	Step 8: a visitor switch through one store scoped to the browser.

		A cookie or a framework session holds one session whoever the visitor is - the anonymous
		visitor who then logs in. Sent for the new visitor, that session would make them the old
		one: the server reads the visitor out of field 1 and ignores `user_id`. So field 1 of the
		second visitor's session must be the second visitor.
	 **/
	public function testAVisitorSwitchStartsASessionOfTheirOwn()
	{	$browser = new class implements SessionStore
		{	public ?string $session = null;

			public function load(string $key): ?string
			{	return $this->session;
			}

			public function save(string $key, string $sessionId): void
			{	$this->session = $sessionId;
			}
		};
		$client = $this->client(['session_store' => $browser]);
		$first = $client->decide($this->userId, $this->document);
		$this->assertSame((string)$this->userId, explode(' ', (string)$first->sessionId())[1] ?? null);

		$other = $this->userId + 1;
		$second = $client->decide($other, $this->document);
		$this->assertSame([], $this->failures);
		$this->assertSame((string)$other, explode(' ', (string)$second->sessionId())[1] ?? null, 'the second visitor must not continue the first one\'s session');
	}

	/**	Step 9: a 64-bit visitor is kept, exactly.

		On an account that mints them (account 1, the SDK test account, since 2026-11-17). Minted at
		the width the client last heard - 64, once the account has answered - it is answered
		`id_bits: 64` and its own id, and field 1 of the session is that id to the digit; the next call
		keeps it, the session counter still 1. This is what an id read through a float, or by a
		ten-digit pattern, anywhere on the way, fails.
	 **/
	public function testA64BitVisitorIsKeptExactly()
	{	$client = $this->client();
		$client->decide($this->userId, $this->document);
		$this->assertSame(64, $client->idBits(), 'the conformance account mints 64-bit ids');
		$visitor = VisitorId::mint($client->idBits());
		$minted = $visitor->id();

		$first = $client->decide($visitor, $this->document);
		$this->assertSame([], $this->failures);
		$this->assertSame(64, $first->idBits());
		$this->assertSame($minted, $first->visitorId(), 'a new 64-bit visitor is kept where the account mints them');
		$this->assertFalse(self::fitsInt32($minted));
		$this->assertSame($minted, self::field($first->sessionId(), 1));
		$this->assertSame($minted, $visitor->id());
		$this->assertSame('1', self::field($first->sessionId(), 3));

		$second = $client->decide($visitor, $this->document);
		$this->assertSame([], $this->failures);
		$this->assertSame($minted, $second->visitorId());
		$this->assertSame($minted, self::field($second->sessionId(), 1));
		$this->assertSame('1', self::field($second->sessionId(), 3), 'one session');
	}

	/**	Step 10: a new 32-bit id is minted again at 64 bits, and adopted together with its session.

		A PHP process knows nothing of the account, so a new visitor is minted at 32 bits with
		`pz_visitor_new`. The answer names a 64-bit visitor in its place; the next request sends that
		id, not new, beside the session it came with - and the session goes on. This is what a port that
		adopts the id but not with its session fails: the second request would be a new visitor again.
	 **/
	public function testANew32BitVisitorIsUpgradedAndAdoptedWithItsSession()
	{	$sent = [];
		$store = new ArraySessionStore();
		$client = $this->client(['session_store' => $store, 'transport' => self::recording($sent)]);
		$this->assertSame(32, $client->idBits(), 'nothing heard yet');
		$visitor = VisitorId::mint($client->idBits());
		$minted = $visitor->id();

		$first = $client->decide($visitor, $this->document);
		$this->assertSame([], $this->failures);
		$this->assertSame($minted, $sent[0]['pz_visitor_id']);
		$this->assertTrue($sent[0]['pz_visitor_new']);
		$adopted = $first->visitorId();
		$this->assertNotNull($adopted);
		$this->assertFalse(self::fitsInt32($adopted), 'minted again at 64 bits: the account mints them');
		$this->assertSame($adopted, $visitor->id());
		$this->assertSame($adopted, self::field($first->sessionId(), 1));
		$this->assertSame($first->sessionId(), $store->load($adopted), 'the session under the adopted id');
		$this->assertSame(64, $client->idBits());

		$second = $client->decide($visitor, $this->document);
		$this->assertSame([], $this->failures);
		$this->assertSame($adopted, $sent[1]['pz_visitor_id']);
		$this->assertArrayNotHasKey('pz_visitor_new', $sent[1]);
		$this->assertSame($first->sessionId(), $sent[1]['session_id']);
		$this->assertFalse($sent[1]['new_session']);
		$this->assertSame($adopted, $second->visitorId());
		$this->assertSame($adopted, self::field($second->sessionId(), 1));
		$this->assertSame(self::field($first->sessionId(), 3), self::field($second->sessionId(), 3), 'the session goes on');
	}

	/**	Step 11: the tag's 64-bit visitor is continued (SPEC 10.1).

		A tag cookie whose `uid` is 19 digits: `Page` sends it as `pz_visitor_id`, the visit is logged
		under it, and `handoff.uid` is the same string - not a visitor minted beside it.
	 **/
	public function testTheTags64BitVisitorIsContinued()
	{	do
		{	$uid = VisitorId::mint(64)->id();
		}
		while (strlen(ltrim($uid, '-')) != 19);
		$server = $_SERVER;
		$cookies = $_COOKIE;
		try
		{	$_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'sdk-conformance.example.com', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'personyze-php conformance', 'REMOTE_ADDR' => '203.0.113.7'] + $server;
			$_COOKIE = [Handoff::COOKIE_USER => 'uid='.$uid.'&st=1&ls='.time()];
			$sent = [];
			$page = Page::start
			(	$this->client(['transport' => self::recording($sent)]),
				['tracker' => true, 'buffer' => false, 'document' => $this->document, 'cache' => new ArrayCache()]
			);
			$decisions = $page->decisions();
			$this->assertSame([], $this->failures);
			$this->assertSame($uid, $sent[0]['pz_visitor_id']);
			$this->assertArrayNotHasKey('pz_visitor_new', $sent[0]);
			$this->assertSame($uid, $decisions->visitorId(), 'logged under the tag\'s visitor');
			$this->assertSame($uid, self::field($decisions->sessionId(), 1));
			$handoff = $decisions->handoff();
			$this->assertNotNull($handoff, 'a handoff for a visitor that is not a bot');
			$this->assertSame($uid, $handoff['uid'], 'the same string');
		}
		finally
		{	$_SERVER = $server;
			$_COOKIE = $cookies;
		}
	}

	/**	The real transport, keeping each request body it sends (decoded) in `$sent`. **/
	private static function recording(array &$sent): Transport
	{	return new class($sent) implements Transport
		{	private CurlTransport $curl;

			private array $sent;

			public function __construct(array &$sent)
			{	$this->sent = &$sent;
				$this->curl = new CurlTransport();
			}

			public function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, int $timeoutMs): Response
			{	if ($body !== null)
				{	$this->sent[] = json_decode($body, true);
				}
				return $this->curl->send($method, $url, $headers, $body, $timeoutMs);
			}
		};
	}

	private static function field(?string $sessionId, int $n): ?string
	{	return explode(' ', (string)$sessionId)[$n] ?? null;
	}

	private static function fitsInt32(string $id): bool
	{	return strlen(ltrim($id, '-')) <= 10 && (int)$id >= -0x80000000 && (int)$id <= 0x7FFFFFFF;
	}
}
