<?php

namespace Personyze\Tests;

use PHPUnit\Framework\TestCase;
use Personyze\ArraySessionStore;
use Personyze\AuthException;
use Personyze\BadRequestException;
use Personyze\Client;
use Personyze\CookieSessionStore;
use Personyze\EventsNotLoggedException;
use Personyze\PersonyzeException;
use Personyze\Response;
use Personyze\SessionStore;
use Personyze\SessionStoreException;
use Personyze\Tests\Support\AsyncRouteTransport;
use Personyze\Tests\Support\FakeAsyncTransport;
use Personyze\Tests\Support\FakePersonyze;
use Personyze\Tests\Support\FakeTransport;
use Personyze\Tests\Support\RouteTransport;
use Personyze\TransportException;
use Personyze\Visitor;
use Personyze\VisitorId;
use RuntimeException;
use Throwable;

class ClientTest extends TestCase
{	const KEY = 'FD09908F25BECB09D78EBEA1DADFB618651F612D';

	/** @var Throwable[] */
	private array $failures = [];

	protected function setUp(): void
	{	$this->failures = [];
	}

	private function client(FakeTransport $transport, array $options = []): Client
	{	return new Client
		(	self::KEY,
			$options +
			[	'transport' => $transport,
				'session_store' => new ArraySessionStore(),
				'on_failure' => function (Throwable $error, string $operation)
				{	$this->failures[] = $error;
				},
			]
		);
	}

	//	--- Fail open (SPEC section 5) ---

	public function testDecideFailsOpenOnTransportError()
	{	$transport = new FakeTransport([TransportException::fromCurl('Could not resolve host', 6)]);
		$client = $this->client($transport, ['retries' => 0]);

		$decisions = $client->decide(123456, 'urn:personyze:doc:checkout');

		$this->assertTrue($decisions->isEmpty());
		$this->assertSame([], $decisions->actions());
		$this->assertFalse($decisions->has(88));
		$this->assertCount(1, $this->failures);
		$this->assertInstanceOf(TransportException::class, $this->failures[0]);
	}

	public function testDecideFailsOpenOnTimeout()
	{	$transport = new FakeTransport
		([	TransportException::fromCurl('Operation timed out', 28),
			TransportException::fromCurl('Operation timed out', 28),
		]);
		$decisions = $this->client($transport)->decide(123456, 'urn:personyze:doc:checkout');

		$this->assertTrue($decisions->isEmpty());
		$this->assertSame(2, $transport->attempts(), 'a timeout is retried exactly once');
	}

	public function testDecideFailsOpenWhenBodyIsNotJson()
	{	// A 200 carrying a proxy error page is no more usable than no answer at all.
		$transport = new FakeTransport([FakeTransport::status(200, '<html>gateway</html>')]);
		$decisions = $this->client($transport, ['retries' => 0])->decide(1, 'doc');

		$this->assertTrue($decisions->isEmpty());
		$this->assertCount(1, $this->failures);
	}

	public function testEventReportingAlsoFiresTheFailureCallback()
	{	// Fire and forget, but never silently dropped.
		$transport = new FakeTransport([TransportException::fromCurl('Connection refused', 7)]);
		$this->client($transport, ['retries' => 0])->reportExecuted(123456, 88);

		$this->assertCount(1, $this->failures);
	}

	//	--- Retries (SPEC section 5) ---

	public function testRetriesOnceOn503AndSucceeds()
	{	$transport = new FakeTransport
		([	FakeTransport::status(503, 'Service Unavailable'),
			FakeTransport::ok(['session_id' => 'S1', 'actions' => [['id' => 88]]]),
		]);
		$decisions = $this->client($transport)->decide(123456, 'urn:personyze:doc:checkout');

		$this->assertSame(2, $transport->attempts());
		$this->assertTrue($decisions->has(88));
		$this->assertSame([], $this->failures);
	}

	public function testRetriesOnceOn503AndThenFailsOpen()
	{	$transport = new FakeTransport
		([	FakeTransport::status(503, 'Service Unavailable'),
			FakeTransport::status(503, 'Service Unavailable'),
		]);
		$decisions = $this->client($transport)->decide(123456, 'urn:personyze:doc:checkout');

		$this->assertSame(2, $transport->attempts(), 'at most one retry');
		$this->assertTrue($decisions->isEmpty());
		$this->assertCount(1, $this->failures);
	}

	public function testRetriesAreCappedAtOneEvenWhenAskedForMore()
	{	// The endpoint is not idempotent; a double-reported conversion is worse than a missing one.
		$transport = new FakeTransport([FakeTransport::status(500), FakeTransport::status(500)]);
		$this->client($transport, ['retries' => 5])->reportEngaged(123456, 88);

		$this->assertSame(2, $transport->attempts());
	}

	public function testNoRetryOnBadRequest()
	{	$transport = new FakeTransport([FakeTransport::status(400, 'Invalid session_id')]);
		$client = $this->client($transport);

		try
		{	$client->decide(123456, 'urn:personyze:doc:checkout');
			$this->fail('400 must raise');
		}
		catch (BadRequestException $e)
		{	$this->assertStringContainsString('Invalid session_id', $e->getMessage());
		}
		$this->assertSame(1, $transport->attempts(), '400 is never retried');
	}

	public function testNoRetryOnAuthError()
	{	$transport = new FakeTransport([FakeTransport::status(401, 'Unauthorized')]);
		$client = $this->client($transport);

		try
		{	$client->decide(123456, 'urn:personyze:doc:checkout');
			$this->fail('401 must raise');
		}
		catch (AuthException $e)
		{	$this->assertStringContainsString('401', $e->getMessage());
		}
		$this->assertSame(1, $transport->attempts(), '401 is never retried');
	}

	public function testConfigErrorsCanBeMadeToFailOpenExplicitly()
	{	$transport = new FakeTransport([FakeTransport::status(401, 'Unauthorized')]);
		$decisions = $this->client($transport, ['raise_config_errors' => false])->decide(1, 'doc');

		$this->assertTrue($decisions->isEmpty());
		$this->assertInstanceOf(AuthException::class, $this->failures[0]);
	}

	//	--- Auth and secrets (SPEC section 2) ---

	public function testPlainHttpBaseUrlIsRefusedAtConstruction()
	{	$this->expectException(PersonyzeException::class);
		$this->expectExceptionMessage('plain HTTP');
		new Client(self::KEY, ['base_url' => 'http://app.personyze.com']);
	}

	public function testNonAbsoluteBaseUrlIsRefused()
	{	$this->expectException(PersonyzeException::class);
		new Client(self::KEY, ['base_url' => 'app.personyze.com']);
	}

	public function testEmptyApiKeyIsRefused()
	{	$this->expectException(AuthException::class);
		new Client('   ');
	}

	public function testApiKeyNeverAppearsInExceptionOutput()
	{	$caught = null;
		try
		{	new Client(self::KEY, ['base_url' => 'http://app.personyze.com']);
		}
		catch (PersonyzeException $e)
		{	$caught = $e;
		}
		$this->assertNotNull($caught);
		$this->assertStringNotContainsString(self::KEY, $caught->getMessage());
		$this->assertStringNotContainsString(self::KEY, (string)$caught);
		// Not even a prefix of it: getTraceAsString() truncates string arguments to 15
		// characters, which would still be 15 characters of a live secret in a log file.
		$this->assertStringNotContainsString(substr(self::KEY, 0, 15), (string)$caught);
	}

	public function testApiKeyNeverAppearsInExceptionsRaisedByTheEndpoint()
	{	$transport = new FakeTransport([FakeTransport::status(401, 'Unauthorized')]);
		$client = $this->client($transport);

		try
		{	$client->decide(123456, 'doc');
			$this->fail('401 must raise');
		}
		catch (AuthException $e)
		{	$this->assertStringNotContainsString(self::KEY, (string)$e);
			$this->assertStringNotContainsString(base64_encode('api:'.self::KEY), (string)$e);
		}
	}

	public function testApiKeyNeverAppearsWhenTheClientIsDumped()
	{	$client = new Client(self::KEY, ['transport' => new FakeTransport(), 'session_store' => new ArraySessionStore()]);
		$encoded = base64_encode('api:'.self::KEY);

		ob_start();
		var_dump($client);
		$dumped = (string)ob_get_clean();

		foreach ([print_r($client, true), var_export($client, true), (string)json_encode($client), $dumped] as $text)
		{	$this->assertStringNotContainsString(self::KEY, $text);
			$this->assertStringNotContainsString($encoded, $text);
		}
	}

	public function testAuthorizationHeaderIsBasicApiPlusKey()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport)->decide(123456, 'doc');

		$this->assertContains('Authorization: Basic '.base64_encode('api:'.self::KEY), $transport->sent[0]['headers']);
	}

	//	--- The wire (SPEC sections 1, 3, 4, 6) ---

	public function testDecideSendsNavigateAndNewSession()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport)->decide(123456, 'urn:personyze:doc:checkout');

		$payload = $transport->lastPayload();
		$this->assertSame('POST', $transport->sent[0]['method']);
		$this->assertSame('https://app.personyze.com/rest/tracker-v1', $transport->sent[0]['url']);
		$this->assertSame(123456, $payload['user_id']);
		$this->assertNull($payload['session_id']);
		$this->assertTrue($payload['new_session']);
		$this->assertSame([['Navigate', 'urn:personyze:doc:checkout']], $payload['commands']);
	}

	public function testDecideBatchesExtraCommandsBeforeTheNavigate()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport)->decide
		(	123456,
			'urn:personyze:doc:checkout',
			['commands' => [['Product Added to cart', 'SKU-1']], 'device_type' => 'phone', 'screen' => '1920x1080']
		);

		$payload = $transport->lastPayload();
		$this->assertSame
		([	['Product Added to cart', 'SKU-1'],
			['Navigate', 'urn:personyze:doc:checkout'],
		], $payload['commands']);
		$this->assertSame('phone', $payload['device_type']);
		$this->assertSame('1920x1080', $payload['screen']);
	}

	public function testConstructorDefaultsRideAlongOnEveryRequest()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport, ['defaults' => ['platform' => 'x86_64', 'time_zone' => -4]])->decide(1, 'doc');

		$payload = $transport->lastPayload();
		$this->assertSame('x86_64', $payload['platform']);
		$this->assertSame(-4, $payload['time_zone']);
	}

	public function testReportExecutedSendsActionStatusWithoutNavigate()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport)->reportExecuted(123456, 88);

		$this->assertSame([['action status', 88, 'executed']], $transport->lastPayload()['commands']);
	}

	public function testReportEngagedSendsTarget()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport)->reportEngaged(123456, 88);

		$this->assertSame([['action status', 88, 'target']], $transport->lastPayload()['commands']);
	}

	public function testTrackSendsCommandsVerbatimAndNoNavigate()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$commands = [['Product Purchased', 'SKU-1', 'action_id', 88, 'quantity', 3]];
		$this->client($transport)->track(123456, $commands);

		$this->assertSame($commands, $transport->lastPayload()['commands']);
	}

	public function testResponseIsNotReshaped()
	{	$body =
		[	'session_id' => 'S1',
			'cache_version' => 17,
			'conditions' => [['id' => 42]],
			'actions' => [['id' => 88, 'data' => ['data' => 'x']]],
			'dismiss_conditions' => [],
			'dismiss_actions' => [51],
		];
		$transport = new FakeTransport([FakeTransport::ok($body)]);
		$decisions = $this->client($transport)->decide(123456, 'doc');

		$this->assertSame($body, $decisions->raw());
		$this->assertSame([51], $decisions->dismissActions());
		$this->assertSame([['id' => 42]], $decisions->conditions());
		$this->assertSame(17, $decisions->cacheVersion());
	}

	//	--- Sessions (SPEC section 3) ---

	public function testSessionRoundTripsThroughTheStore()
	{	$transport = new FakeTransport
		([	FakeTransport::ok(['session_id' => 'S1']),
			FakeTransport::ok(['session_id' => 'S2']),
		]);
		$store = new ArraySessionStore();
		$client = $this->client($transport, ['session_store' => $store]);

		$client->decide(123456, 'doc');
		$this->assertSame('S1', $store->load('123456'));

		$client->decide(123456, 'doc');
		$this->assertSame('S1', $transport->sent[1]['body']['session_id'], 'the newest session goes back out');
		$this->assertSame('S2', $store->load('123456'), 'and the answer replaces it');
	}

	public function testStaleSessionIsSentWithNewSessionSoItSelfHeals()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S9'])]);
		$store = new ArraySessionStore(['123456' => 'corrupt-session']);
		$this->client($transport, ['session_store' => $store])->decide(123456, 'doc');

		$payload = $transport->lastPayload();
		$this->assertSame('corrupt-session', $payload['session_id']);
		$this->assertTrue($payload['new_session'], 'a session that cannot be read is long expired, so it self-heals');
		$this->assertSame('S9', $store->load('123456'));
	}

	/**	The bug this option exists to prevent: `new_session: true` next to a live session tells
		the server to start a new one, so sending it unconditionally re-buckets the visitor on
		every call.
	 **/
	public function testLiveSessionIsNotRestarted()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => self::session(0, 1)])]);
		$store = new ArraySessionStore(['123456' => self::session(60, 1)]);
		$this->client($transport, ['session_store' => $store])->decide(123456, 'doc');

		$this->assertFalse($transport->lastPayload()['new_session'], 'a minute-old session must be continued, not restarted');
	}

	public function testSessionOlderThanTheServerTimeoutStartsANewOne()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$store = new ArraySessionStore(['123456' => self::session(91 * 60, 1)]);
		$this->client($transport, ['session_store' => $store])->decide(123456, 'doc');

		$this->assertTrue($transport->lastPayload()['new_session']);
	}

	public function testNoStoredSessionAsksForANewOne()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport)->decide(123456, 'doc');

		$this->assertNull($transport->lastPayload()['session_id']);
		$this->assertTrue($transport->lastPayload()['new_session']);
	}

	public function testForceNewSessionOverridesALiveSession()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$store = new ArraySessionStore(['123456' => self::session(60, 1)]);
		$this->client($transport, ['session_store' => $store, 'force_new_session' => true])->decide(123456, 'doc');

		$this->assertTrue($transport->lastPayload()['new_session']);
	}

	public function testNewSessionCanBeOverriddenPerCall()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$store = new ArraySessionStore(['123456' => self::session(60, 1)]);
		$this->client($transport, ['session_store' => $store])->decide(123456, 'doc', ['new_session' => true]);

		$this->assertTrue($transport->lastPayload()['new_session']);
	}

	public function testTheOldNewSessionOptionIsRefusedRatherThanIgnored()
	{	// It used to mean "send new_session: true with every request", which is the bug.
		$this->expectException(PersonyzeException::class);
		$this->expectExceptionMessage('force_new_session');
		new Client(self::KEY, ['new_session' => true]);
	}

	/**	A session string as the server writes it:
		`[startTime, userId, visitId, counter, lastSessionTime, isTestingModeIp, bestHosts]`. The
		user is 123456 unless said otherwise - the user these tests decide for, since a session of
		another visitor is not sent at all.
	 **/
	private static function session(int $ageSeconds, int $counter, int $visitor = 123456): string
	{	$startedAt = time() - $ageSeconds;
		return $startedAt.' '.$visitor.' 103 '.$counter.' '.$startedAt.' 1 491 0';
	}

	public function testSessionsAreKeptPerUser()
	{	$transport = new FakeTransport
		([	FakeTransport::ok(['session_id' => 'S-A']),
			FakeTransport::ok(['session_id' => 'S-B']),
		]);
		$store = new ArraySessionStore();
		$client = $this->client($transport, ['session_store' => $store]);

		$client->decide(1, 'doc');
		$client->decide(2, 'doc');

		$this->assertNull($transport->sent[1]['body']['session_id'], 'another user starts their own session');
		$this->assertSame('S-A', $store->load('1'));
		$this->assertSame('S-B', $store->load('2'));
	}

	//	--- Verdict (SPEC section 7) ---

	public function testVerdictGetsTheAbTestObject()
	{	$verdict = ['condition_id' => 1878, 'has_winner' => false, 'goals' => []];
		$transport = new FakeTransport([FakeTransport::ok($verdict)]);

		$this->assertSame($verdict, $this->client($transport)->verdict(1878));
		$this->assertSame('GET', $transport->sent[0]['method']);
		$this->assertSame('https://app.personyze.com/rest/ab_test/where/condition_id=1878', $transport->sent[0]['url']);
		$this->assertNull($transport->sent[0]['raw_body']);
	}

	public function testVerdictRaisesRatherThanReturningAnEmptyReport()
	{	$transport = new FakeTransport([FakeTransport::status(500), FakeTransport::status(500)]);
		$this->expectException(TransportException::class);
		$this->client($transport)->verdict(1878);
	}

	//	--- Configuration ---

	public function testUnknownOptionIsRejected()
	{	$this->expectException(PersonyzeException::class);
		$this->expectExceptionMessage('timout_ms');
		new Client(self::KEY, ['timout_ms' => 200]);
	}

	public function testBaseUrlOverrideIsHonouredForWhiteLabels()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport, ['base_url' => 'https://api.personyze.com/'])->decide(1, 'doc');

		$this->assertSame('https://api.personyze.com/rest/tracker-v1', $transport->sent[0]['url']);
	}

	public function testTimeoutBudgetIsPassedToTheTransport()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport, ['timeout_ms' => 250])->decide(1, 'doc');

		$this->assertSame(250, $transport->sent[0]['timeout_ms']);
	}

	public function testDefaultTimeoutIsOneSecond()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport)->decide(1, 'doc');

		$this->assertSame(1000, $transport->sent[0]['timeout_ms']);
	}

	//	--- Failing open on what the visitor brings (SPEC section 5) ---

	public function testTextThatIsNotUtf8IsReplacedRatherThanFailingTheCall()
	{	// A document named after a Latin-1 URL, a header passed through as context: one visitor's
		// odd byte must not cost them the page, and decide() used to throw for it.
		$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$decisions = $this->client($transport)->decide(1, "urn:personyze:doc:caf\xE9", ['languages' => "en\xFF"]);

		$this->assertFalse($decisions->failed());
		$this->assertSame([], $this->failures);
		$payload = $transport->lastPayload();
		$this->assertSame("urn:personyze:doc:caf\u{FFFD}", $payload['commands'][0][1]);
		$this->assertSame("en\u{FFFD}", $payload['languages']);
	}

	public function testASessionStoreThatCannotLoadFailsOpen()
	{	$transport = new FakeTransport();
		$store = new class implements SessionStore
		{	public function load(string $key): ?string
			{	throw new RuntimeException('redis is down');
			}

			public function save(string $key, string $sessionId): void
			{
			}
		};
		$decisions = $this->client($transport, ['session_store' => $store])->decide(1, 'doc');

		$this->assertTrue($decisions->isEmpty());
		$this->assertTrue($decisions->failed());
		$this->assertSame(0, $transport->attempts(), 'without its session the call would start a new one, and maybe a new A/B arm');
		$this->assertInstanceOf(SessionStoreException::class, $this->failures[0]);
		$this->assertStringContainsString('redis is down', $this->failures[0]->getMessage());
	}

	public function testASessionStoreThatCannotSaveStillReturnsTheAnswer()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1', 'actions' => [['id' => 88]]])]);
		$store = new class implements SessionStore
		{	public function load(string $key): ?string
			{	return null;
			}

			public function save(string $key, string $sessionId): void
			{	throw new SessionStoreException('Could not set the cookie: output started at page.php:12');
			}
		};
		$decisions = $this->client($transport, ['session_store' => $store])->decide(1, 'doc');

		$this->assertTrue($decisions->has(88));
		$this->assertFalse($decisions->failed());
		$this->assertCount(1, $this->failures);
		$this->assertStringContainsString('page.php:12', $this->failures[0]->getMessage());
	}

	public function testAPausedAccountFailsOpenAndIsNotRetried()
	{	$transport = new FakeTransport([FakeTransport::status(429, 'Tracking is paused on this account: the plan\'s page-view allowance is used up, or the account awaits an upgrade')]);
		$decisions = $this->client($transport)->decide(1, 'doc');

		$this->assertTrue($decisions->failed());
		$this->assertSame(1, $transport->attempts(), 'a retry would be refused again');
		$this->assertInstanceOf(TransportException::class, $this->failures[0]);
		$this->assertSame(429, $this->failures[0]->status());
		$this->assertStringContainsString('Tracking is paused', $this->failures[0]->getMessage());
	}

	public function testOther4xxAreBadRequests()
	{	$transport = new FakeTransport([FakeTransport::status(404, 'No such object')]);
		$this->expectException(BadRequestException::class);
		$this->client($transport)->decide(1, 'doc');
	}

	public function testAFailedCallSaysSoWhileAnEmptyOneDoesNot()
	{	$transport = new FakeTransport([TransportException::fromCurl('Connection refused', 7), FakeTransport::ok(['session_id' => 'S1', 'actions' => []])]);
		$client = $this->client($transport, ['retries' => 0]);

		$failed = $client->decide(1, 'doc');
		$this->assertTrue($failed->failed());
		$this->assertInstanceOf(TransportException::class, $failed->error());

		$empty = $client->decide(1, 'doc');
		$this->assertFalse($empty->failed());
		$this->assertNull($empty->error());
	}

	//	--- Who the user is (SPEC section 3) ---

	public function testAnEmptyUserIdIsRefusedBeforeSending()
	{	// The server mints a visitor of its own for a missing one, and a store keyed by the user id
		// then holds one session for every guest.
		foreach (['', '  ', null] as $userId)
		{	$transport = new FakeTransport();
			try
			{	$this->client($transport)->decide($userId, 'doc');
				$this->fail('an empty user_id must raise');
			}
			catch (BadRequestException $e)
			{	$this->assertStringContainsString('user_id', $e->getMessage());
			}
			$this->assertSame(0, $transport->attempts());
		}
	}

	public function testAnEmptyUserIdFailsOpenWhenConfigErrorsDo()
	{	$transport = new FakeTransport();
		$decisions = $this->client($transport, ['raise_config_errors' => false])->reportExecuted('', 88);

		$this->assertTrue($decisions->failed());
		$this->assertInstanceOf(BadRequestException::class, $this->failures[0]);
	}

	public function testAStoredSessionOfAnotherVisitorIsNotSent()
	{	// The server takes the visitor from the session, not from user_id: sending it would report
		// user 123456 as visitor 777001234, in that visitor's A/B arm.
		$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S9'])]);
		$store = new ArraySessionStore(['123456' => self::session(60, 1, 777001234)]);
		$this->client($transport, ['session_store' => $store])->decide(123456, 'doc');

		$this->assertNull($transport->lastPayload()['session_id']);
		$this->assertTrue($transport->lastPayload()['new_session']);
	}

	public function testAStoredSessionOfThisVisitorIsSent()
	{	$transport = new FakeTransport
		([	FakeTransport::ok(['session_id' => 'S1']),
			FakeTransport::ok(['session_id' => 'S2']),
		]);
		$startedAt = time() - 60;
		// A string id is the CRC-32 of its UTF-8 text, signed - what the live server put in field 1
		// for this very id.
		$email = 'pythonsdk-test-6ada7418@example.com';
		$store = new ArraySessionStore
		([	'777001234' => self::session(60, 1, 777001234),
			$email => $startedAt.' -963761860 103 1 '.$startedAt.' 0 491 0',
		]);
		$client = $this->client($transport, ['session_store' => $store]);
		$client->decide(777001234, 'doc');
		$this->assertSame(self::session(60, 1, 777001234), $transport->sent[0]['body']['session_id']);
		$client->decide($email, 'doc');
		$this->assertSame($startedAt.' -963761860 103 1 '.$startedAt.' 0 491 0', $transport->sent[1]['body']['session_id']);
	}

	//	--- Protocol 2: Personyze's visitor id beside yours (SPEC sections 1 and 3) ---

	public function testEveryRequestSpeaksProtocol2()
	{	$transport = new FakeAsyncTransport(array_fill(0, 6, FakeTransport::ok(['session_id' => 'S1'])));
		$client = $this->client($transport);
		$client->decide(1, 'doc');
		$client->decideAsync(VisitorId::mint(), 'doc')->wait();
		$client->reportExecuted(1, 88);
		$client->track(1, [['Product Viewed', 'SKU-1']]);
		$client->setProfile(1, ['plan' => 'pro']);
		$client->later(1, [['action status', 88, 'executed']]);
		$client->flush();

		$this->assertSame(6, $transport->attempts());
		foreach ($transport->sent as $sent)
		{	$this->assertSame(2, $sent['body']['protocol']);
			$this->assertStringStartsWith('{"protocol":2,', $sent['raw_body']);
		}
	}

	public function testYourOwnIdIsUserIdAndNeverPzVisitorId()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1', 'pz_visitor_id' => '123456', 'id_bits' => 64])]);
		// Ours to fill in, whatever the context says: the server refuses both ids at once (400).
		$this->client($transport)->decide(123456, 'doc', ['pz_visitor_id' => '777', 'pz_visitor_new' => true, 'protocol' => 1]);

		$payload = $transport->lastPayload();
		$this->assertSame(123456, $payload['user_id']);
		$this->assertArrayNotHasKey('pz_visitor_id', $payload);
		$this->assertArrayNotHasKey('pz_visitor_new', $payload);
		$this->assertSame(2, $payload['protocol']);
	}

	public function testPersonyzesVisitorIdIsSentAsTextExactly()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$this->client($transport)->decide(VisitorId::from('9223372036854775807'), 'doc');

		$this->assertStringContainsString('"pz_visitor_id":"9223372036854775807"', $transport->sent[0]['raw_body']);
		$this->assertArrayNotHasKey('user_id', $transport->lastPayload());
		$this->assertArrayNotHasKey('pz_visitor_new', $transport->lastPayload(), 'read back: an answer named it before');
	}

	/**	`pz_visitor_new` says what this SDK knows - it minted the id, and no answer has named it - so
		a failed call leaves it new, and the first answer ends it.
	 **/
	public function testANewVisitorIsNewUntilAnAnswerNamesIt()
	{	$visitor = VisitorId::mint(32);
		$transport = new FakeTransport
		([	TransportException::fromCurl('Connection refused', 7),
			FakeTransport::ok(['session_id' => self::session(0, 1, (int)$visitor->id()), 'pz_visitor_id' => $visitor->id(), 'id_bits' => 32]),
			FakeTransport::ok(['session_id' => self::session(0, 1, (int)$visitor->id()), 'pz_visitor_id' => $visitor->id(), 'id_bits' => 32]),
		]);
		$client = $this->client($transport, ['retries' => 0]);
		$this->assertTrue($client->decide($visitor, 'doc')->failed());
		$this->assertTrue($transport->sent[0]['body']['pz_visitor_new']);
		$client->decide($visitor, 'doc');
		$this->assertTrue($transport->sent[1]['body']['pz_visitor_new'], 'the failure named nothing');
		$this->assertSame($visitor->id(), $transport->sent[1]['body']['pz_visitor_id']);
		$client->decide($visitor, 'doc');
		$this->assertArrayNotHasKey('pz_visitor_new', $transport->sent[2]['body']);
		$this->assertFalse($visitor->isNew());
	}

	/**	The account mints 64-bit ids, and the server mints this SDK's new 32-bit visitor again. The
		answer's id replaces it, saved together with the session it came with - the next request sends
		both, and the session goes on (SPEC section 1; conformance step 10).
	 **/
	public function testTheAnswersVisitorIsAdoptedTogetherWithItsSession()
	{	$transport = new RouteTransport(fn($method, $url, $body) => FakePersonyze::answer($body, 64));
		$store = new ArraySessionStore();
		$client = $this->client(new FakeTransport(), ['transport' => $transport, 'session_store' => $store]);
		$visitor = VisitorId::mint($client->idBits());
		$minted = $visitor->id();
		$replaced = [];
		$visitor->onChange
		(	function (VisitorId $visitor, string $previous) use (&$replaced, $store)
			{	$replaced[] = [$previous, $visitor->id(), $store->all()];
			}
		);

		$first = $client->decide($visitor, 'doc');
		$this->assertTrue($transport->sent[0]['body']['pz_visitor_new']);
		$this->assertSame($minted, $transport->sent[0]['body']['pz_visitor_id']);
		$adopted = $first->visitorId();
		$this->assertNotSame($minted, $adopted);
		$this->assertSame($adopted, $visitor->id());
		$this->assertSame([[$minted, $adopted, []]], $replaced, 'kept where it is kept first, then the session saved');
		$this->assertSame([$adopted => $first->sessionId()], $store->all(), 'the session under the new id, none under the old');
		$this->assertSame(64, $client->idBits());

		$client->reportExecuted($visitor, 88);
		$second = $transport->sent[1]['body'];
		$this->assertSame($adopted, $second['pz_visitor_id']);
		$this->assertArrayNotHasKey('pz_visitor_new', $second);
		$this->assertSame($first->sessionId(), $second['session_id'], 'beside the session it came with');
		$this->assertFalse($second['new_session']);
		$this->assertSame($first->sessionId(), $store->load($adopted), 'the session goes on');
	}

	/**	A browser cookie for each, set in one response: the new id and its session (SPEC section 1). **/
	public function testACookieStoreKeepsTheAdoptedVisitorAndItsSessionTogether()
	{	$cookies = $_COOKIE;
		try
		{	$_COOKIE = [];
			$written = [];
			$store = new CookieSessionStore
			([	'writer' => function ($name, $value) use (&$written)
				{	$written[$name] = $value;
				},
			]);
			$transport = new RouteTransport(fn($method, $url, $body) => FakePersonyze::answer($body, 64));
			$client = $this->client(new FakeTransport(), ['transport' => $transport, 'session_store' => $store]);
			$visitor = Visitor::id();
			$decisions = $client->decide($visitor, 'doc');

			$adopted = $decisions->visitorId();
			$this->assertSame($adopted, $visitor->id());
			$this->assertSame($adopted, $_COOKIE[Visitor::COOKIE]);
			// The next request: the browser sends back both cookies.
			$_COOKIE['personyze_session'] = $written['personyze_session'];
			$this->assertSame($adopted, Visitor::stored()->id());
			$this->assertSame($decisions->sessionId(), (new CookieSessionStore())->load(Visitor::stored()->id()));
		}
		finally
		{	$_COOKIE = $cookies;
		}
	}

	public function testIdBitsIsTheLastAnswers()
	{	$transport = new FakeTransport
		([	FakeTransport::ok(['session_id' => 'S1', 'id_bits' => 64]),
			FakeTransport::ok(['session_id' => 'S1']),
			FakeTransport::ok(['session_id' => 'S1', 'id_bits' => 32]),
		]);
		$client = $this->client($transport);
		$this->assertSame(32, $client->idBits(), 'nothing heard: 32');
		$client->decide(1, 'doc');
		$this->assertSame(64, $client->idBits());
		$this->assertGreaterThan(10, strlen(ltrim(VisitorId::mint($client->idBits())->id(), '-')));
		$client->decide(1, 'doc');
		$this->assertSame(64, $client->idBits(), 'an answer that does not say changes nothing');
		$client->decide(1, 'doc');
		$this->assertSame(32, $client->idBits(), 'an account taken back');
	}

	/**	SPEC section 3's ownership, at 64 bits: field 1 is compared as the exact decimal. **/
	public function testASessionBelongsToOne64BitVisitor()
	{	$browser = new class implements SessionStore
		{	public ?string $session = null;

			public function load(string $key): ?string
			{	return $this->session;
			}

			public function save(string $key, string $sessionId): void
			{	$this->session = $sessionId;
			}
		};
		$startedAt = time() - 60;
		$mine = $startedAt.' 9223372036854775807 103 1 '.$startedAt.' 0 491 0';
		$browser->session = $mine;
		$transport = new FakeTransport(array_fill(0, 3, FakeTransport::ok([])));
		$client = $this->client($transport, ['session_store' => $browser]);

		$client->decide(VisitorId::from('9223372036854775807'), 'doc');
		$this->assertSame($mine, $transport->sent[0]['body']['session_id']);
		$this->assertFalse($transport->sent[0]['body']['new_session']);
		$client->decide(VisitorId::from('9223372036854775806'), 'doc');
		$this->assertNull($transport->sent[1]['body']['session_id'], 'one apart is another visitor - a double would call them one');
		$client->decide('9223372036854775807', 'doc');
		$this->assertNull($transport->sent[2]['body']['session_id'], 'the same digits as your own id are a CRC-32 to the server: another visitor');
	}

	/**	"The server first" (SPEC section 1): a server from before protocol 2 ignores `pz_visitor_id`
		and answers a new random visitor, named only in field 1 of its session. Adopting that keeps the
		visitor and the session from the second call on; without it, every call was a new visitor, and
		no session was ever sent again - it was always another visitor's.
	 **/
	public function testAnOldServersVisitorIsTakenFromItsSession()
	{	$transport = new RouteTransport(fn($method, $url, $body) => FakePersonyze::answer($body, 32, null, 1));
		$store = new ArraySessionStore();
		$client = $this->client(new FakeTransport(), ['transport' => $transport, 'session_store' => $store]);
		$visitor = VisitorId::mint(32);

		$first = $client->decide($visitor, 'doc');
		$named = explode(' ', $first->sessionId())[1];
		$this->assertSame($named, $first->visitorId(), 'field 1, when the answer has no pz_visitor_id');
		$this->assertSame($named, $visitor->id());
		$this->assertFalse($visitor->isNew());
		$this->assertSame($first->sessionId(), $store->load($named));

		$second = $client->decide($visitor, 'doc');
		$this->assertSame($first->sessionId(), $transport->sent[1]['body']['session_id']);
		$this->assertFalse($transport->sent[1]['body']['new_session']);
		$this->assertSame($named, explode(' ', $second->sessionId())[1], 'the same visitor');
		$this->assertSame('1', explode(' ', $second->sessionId())[3], 'in the same session');
	}

	/**	SPEC section 3: an `int` user id past 2^53 is a double to the server, hashed as JavaScript
		writes it - 1234567890123456789 is the visitor 1765238408 there (measured). Hashing the exact
		digits named another visitor, so the session was never this one's: `new_session` on every
		request, the counter climbing, a per-session A/B test re-bucketing each time.
	 **/
	public function testAUserIdPast2To53KeepsItsSession()
	{	$session = self::session(60, 1, 1765238408);
		$transport = new FakeTransport([FakeTransport::ok(['session_id' => $session])]);
		$store = new ArraySessionStore(['1234567890123456789' => $session]);
		$this->client($transport, ['session_store' => $store])->decide(1234567890123456789, 'doc');

		$this->assertSame($session, $transport->lastPayload()['session_id']);
		$this->assertFalse($transport->lastPayload()['new_session']);
	}

	/**	A session whose field 1 is no visitor id the server writes - leading zeros, `0`, a `+` - is
		another visitor's (SPEC section 3): protocol 2 answers it `400 Invalid session_id`, and kept, it
		failed every request until its start aged out. A stored value that is no session string at all
		is still kept and left to expire.
	 **/
	public function testAStoredSessionWithAnInvalidFieldOneIsAnotherVisitors()
	{	$startedAt = time() - 60;
		foreach (['00123', '+123', '0'] as $field)
		{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
			$store = new ArraySessionStore(['123' => "$startedAt $field 103 1 $startedAt 0 491 0"]);
			$this->client($transport, ['session_store' => $store])->decide(123, 'doc');
			$this->assertNull($transport->lastPayload()['session_id'], $field);
			$this->assertTrue($transport->lastPayload()['new_session']);
		}
		$transport = new RouteTransport(fn($method, $url, $body) => FakePersonyze::answer($body));
		$store = new ArraySessionStore(['600000001' => "$startedAt 0600000001 103 1 $startedAt 0 491 0"]);
		$decisions = $this->client(new FakeTransport(), ['transport' => $transport, 'session_store' => $store])->decide(VisitorId::from('600000001'), 'doc');
		$this->assertFalse($decisions->failed(), 'not a 400');
		$this->assertSame('600000001', explode(' ', $decisions->sessionId())[1]);
	}

	/**	A new visitor's calls wait for its first to be answered (SPEC section 1): the answer names its
		id and carries the session the others continue. Sent at once, each went as a new visitor with
		no session.
	 **/
	public function testCallsForANewVisitorWaitForItsDecisionInFlight()
	{	$transport = new AsyncRouteTransport(fn($method, $url, $body) => FakePersonyze::answer($body, 64));
		$client = $this->client(new FakeTransport(), ['transport' => $transport]);
		$visitor = VisitorId::mint(32);
		$minted = $visitor->id();
		$pending = $client->decideAsync($visitor, 'doc');
		$client->reportExecuted($visitor, 88);

		$this->assertCount(2, $transport->sent);
		$report = $transport->sent[1]['body'];
		$this->assertNotSame($minted, $report['pz_visitor_id']);
		$this->assertSame($visitor->id(), $report['pz_visitor_id'], 'the id the decision was answered');
		$this->assertArrayNotHasKey('pz_visitor_new', $report);
		$this->assertSame($pending->wait()->sessionId(), $report['session_id'], 'in its session');
	}

	/**	The decision waited for got no answer: nothing named the visitor, so the next call still
		sends it as new - and the server, deriving the same replacement, still gives it its 64 bits.
	 **/
	public function testANewVisitorWhoseFirstCallTimedOutIsStillNewForTheNext()
	{	$answers = 0;
		$transport = new AsyncRouteTransport
		(	function ($method, $url, $body) use (&$answers)
			{	return ++$answers == 1 ? TransportException::fromCurl('Operation timed out', 28) : FakePersonyze::answer($body, 64);
			}
		);
		$client = $this->client(new FakeTransport(), ['transport' => $transport, 'retries' => 0]);
		$visitor = VisitorId::mint(32);
		$minted = $visitor->id();
		$pending = $client->decideAsync($visitor, 'doc');
		$client->decide($visitor, 'doc');

		$second = $transport->sent[1]['body'];
		$this->assertSame($minted, $second['pz_visitor_id']);
		$this->assertTrue($second['pz_visitor_new'], 'still new: the first call was never answered');
		$this->assertSame(FakePersonyze::derived($minted, 64), $visitor->id());
		$this->assertTrue($pending->wait()->failed());
		$this->assertCount(1, $this->failures, 'the timeout, heard once');
	}

	/**	A bad key on the decision waited for is that decision's to throw - where its own answer is
		asked for - not the next call's, which goes on and answers for itself.
	 **/
	public function testABadKeyOnTheDecisionWaitedForIsNotTheNextCallsToThrow()
	{	$answers = 0;
		$transport = new AsyncRouteTransport
		(	function ($method, $url, $body) use (&$answers)
			{	// (a 32-bit account: a 64-bit one would replace the new visitor, and not log a track())
				return ++$answers == 1 ? new Response(401, 'Invalid API key') : FakePersonyze::answer($body, 32);
			}
		);
		$client = $this->client(new FakeTransport(), ['transport' => $transport]);
		$visitor = VisitorId::mint(32);
		$pending = $client->decideAsync($visitor, 'doc');
		$tracked = $client->track($visitor, [['Product Viewed', 'SKU-1']]);

		$this->assertFalse($tracked->failed());
		$this->assertTrue($transport->sent[1]['body']['pz_visitor_new'], 'nothing named it');
		$this->assertInstanceOf(AuthException::class, $this->failures[0]);
		$this->expectException(AuthException::class);
		$pending->wait();
	}

	/**	An account that takes 64-bit visitors but does not mint them (SPEC section 1): a 64-bit one it
		knows is kept, but a NEW one - minted at a width heard before the account was taken back - is
		given a 32-bit id in its place, which the client adopts with its session.
	 **/
	public function testAnAccountThatTakes64BitIdsButDoesNotMintThem()
	{	$transport = new RouteTransport(fn($method, $url, $body) => FakePersonyze::answer($body, 32, null, 2, true));
		$store = new ArraySessionStore();
		$client = $this->client(new FakeTransport(), ['transport' => $transport, 'session_store' => $store]);

		$known = VisitorId::from('-8814141089655705097');
		$this->assertSame('-8814141089655705097', $client->decide($known, 'doc')->visitorId(), 'kept');
		$this->assertSame('-8814141089655705097', $known->id());

		$new = VisitorId::mint(64);
		$minted = $new->id();
		$decisions = $client->decide($new, 'doc');
		$this->assertSame(FakePersonyze::derived($minted, 32), $new->id(), 'a new one is not minted here: a 32-bit one in its place');
		$this->assertSame(32, $client->idBits());
		$this->assertSame($decisions->sessionId(), $store->load($new->id()));
	}

	/**	SPEC section 1, "Events of a replaced visitor are not logged": a request with no Navigate whose
		visitor the server replaced - the answer names another id, and no session - logged nothing, and
		is answered 200 all the same. Its commands must not count as sent: `on_failure` hears of them,
		while the new id is still adopted, for the Navigate they must follow.
	 **/
	public function testAReplacedVisitorsEventsWithoutANavigateAreReportedNotLogged()
	{	$transport = new RouteTransport(fn($method, $url, $body) => FakePersonyze::answer($body, 64));
		$client = $this->client(new FakeTransport(), ['transport' => $transport]);
		$visitor = VisitorId::mint(32);
		$minted = $visitor->id();

		$decisions = $client->reportPurchase($visitor, 'SKU-1', ['action_id' => 88]);
		$this->assertTrue($decisions->failed(), 'not sent, for all its 200');
		$this->assertInstanceOf(EventsNotLoggedException::class, $this->failures[0]);
		$this->assertStringContainsString('replaced', $this->failures[0]->getMessage());
		$this->assertStringContainsString('Navigate', $this->failures[0]->getMessage());
		$this->assertSame(FakePersonyze::derived($minted, 64), $visitor->id(), 'the new id adopted all the same');

		$this->failures = [];
		$client->later($visitor, [['action status', 88, 'executed']]);
		$client->decide($visitor, 'doc');
		$client->flush();
		$this->assertSame([], $this->failures, 'with or after a Navigate, they are logged');
	}

	public function testAClientAndItsClonesShareTheWidthTheyHeard()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1', 'id_bits' => 64])]);
		$client = $this->client($transport);
		$client->withSessionStore(new ArraySessionStore())->decide(1, 'doc');
		$this->assertSame(64, $client->idBits(), 'one account, one width');
	}

	public function testLaterSendsOneRequestPerVisitorWhateverItsIdBecame()
	{	$transport = new RouteTransport(fn($method, $url, $body) => FakePersonyze::answer($body, 64));
		$client = $this->client(new FakeTransport(), ['transport' => $transport]);
		$visitor = VisitorId::mint(32);
		$client->later($visitor, [['action status', 88, 'executed']]);
		$client->decide($visitor, 'doc');
		$client->later($visitor, [['action status', 89, 'executed']]);
		$client->flush();

		$this->assertCount(2, $transport->sent);
		$this->assertSame([['action status', 88, 'executed'], ['action status', 89, 'executed']], $transport->sent[1]['body']['commands']);
		$this->assertSame($visitor->id(), $transport->sent[1]['body']['pz_visitor_id'], 'the id the decision adopted');
	}

	//	--- The typed reports ---

	public function testReportClosedPurchaseAndProfile()
	{	$transport = new FakeTransport
		([	FakeTransport::ok(['session_id' => 'S1']),
			FakeTransport::ok(['session_id' => 'S1']),
			FakeTransport::ok(['session_id' => 'S1']),
			FakeTransport::ok(['session_id' => 'S1']),
		]);
		$client = $this->client($transport);
		$client->reportClosed(1, 88);
		$client->reportPurchase(1, 'SKU-1', ['action_id' => 88, 'quantity' => '3']);
		$client->reportPurchase(1, 'SKU-2');
		$client->setProfile(1, ['industry' => 'e-commerce', 'employees' => 40]);

		$this->assertSame([['action status', 88, 'close']], $transport->sent[0]['body']['commands']);
		$this->assertSame([['Product Purchased', 'SKU-1', 'action_id', 88, 'quantity', 3]], $transport->sent[1]['body']['commands']);
		$this->assertSame([['Product Purchased', 'SKU-2']], $transport->sent[2]['body']['commands']);
		$this->assertSame([['User Profile', 'industry', 'e-commerce', 'employees', 40]], $transport->sent[3]['body']['commands']);
	}

	public function testAMisspelledPurchaseOptionIsRefused()
	{	// `actionId` would record the purchase and credit no arm with it - a purchase-scored test
		// stuck at zero.
		$this->expectException(PersonyzeException::class);
		$this->expectExceptionMessage('actionId');
		$this->client(new FakeTransport())->reportPurchase(1, 'SKU-1', ['actionId' => 88]);
	}

	public function testNothingToSendSendsNothing()
	{	$transport = new FakeTransport();
		$client = $this->client($transport);

		$this->assertTrue($client->track(1, [])->isEmpty());
		$this->assertTrue($client->setProfile(1, [])->isEmpty());
		$this->assertSame(0, $transport->attempts());
	}

	//	--- later() ---

	public function testLaterSendsNothingUntilFlushedAndThenOneRequestPerUser()
	{	$transport = new FakeTransport
		([	FakeTransport::ok(['session_id' => 'S1']),
			FakeTransport::ok(['session_id' => 'S2']),
		]);
		$store = new ArraySessionStore();
		$client = $this->client($transport, ['session_store' => $store]);
		$client->later(1, [['action status', 88, 'executed']]);
		$client->later(2, [['action status', 89, 'executed']]);
		$client->later(1, [['action status', 90, 'executed']]);
		$this->assertSame(0, $transport->attempts());

		$client->flush();
		$this->assertSame(2, $transport->attempts());
		$this->assertSame([['action status', 88, 'executed'], ['action status', 90, 'executed']], $transport->sent[0]['body']['commands']);
		$this->assertSame([['action status', 89, 'executed']], $transport->sent[1]['body']['commands']);
		$this->assertSame('S1', $store->load('1'), 'flushed by hand, during the request: the session is saved');

		$client->flush();
		$this->assertSame(2, $transport->attempts(), 'what was sent is not sent again');
	}

	public function testLaterNeverThrowsFromTheFlushButReports()
	{	$transport = new FakeTransport([FakeTransport::status(401, 'Invalid API key')]);
		$client = $this->client($transport);
		$client->later(1, [['action status', 88, 'executed']]);
		$client->flush();

		$this->assertInstanceOf(AuthException::class, $this->failures[0]);
	}

	public function testLaterRefusesAnEmptyUserIdAtOnce()
	{	$this->expectException(BadRequestException::class);
		$this->client(new FakeTransport())->later('', [['action status', 88, 'executed']]);
	}

	//	--- decideAsync() ---

	public function testDecideAsyncWithAPlainTransportDecidesAtOnce()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1', 'actions' => [['id' => 88]]])]);
		$pending = $this->client($transport)->decideAsync(1, 'doc');

		$this->assertSame(1, $transport->attempts());
		$this->assertTrue($pending->isSettled());
		$this->assertTrue($pending->wait()->has(88));
	}

	public function testDecideAsyncSendsFirstAndCollectsLater()
	{	$transport = new FakeAsyncTransport([FakeTransport::ok(['session_id' => 'S1', 'actions' => [['id' => 88]]])]);
		$store = new ArraySessionStore();
		$pending = $this->client($transport, ['session_store' => $store])->decideAsync(1, 'doc', ['languages' => 'de']);

		$this->assertSame(1, $transport->started);
		$this->assertSame('de', $transport->sent[0]['body']['languages']);
		$this->assertNull($store->load('1'), 'nothing is stored before the answer is collected');
		$decisions = $pending->wait();
		$this->assertTrue($decisions->has(88));
		$this->assertSame('S1', $store->load('1'));
		$this->assertSame($decisions, $pending->wait(), 'collected once');
	}

	public function testDecideAsyncRetriesAFastFailureSynchronously()
	{	$transport = new FakeAsyncTransport
		([	TransportException::fromCurl('Connection refused', 7),
			FakeTransport::ok(['session_id' => 'S1', 'actions' => [['id' => 88]]]),
		]);
		$decisions = $this->client($transport)->decideAsync(1, 'doc')->wait();

		$this->assertTrue($decisions->has(88));
		$this->assertSame(2, $transport->attempts());
	}

	public function testDecideAsyncRaisesABadKeyWhenCollected()
	{	$transport = new FakeAsyncTransport([FakeTransport::status(401, 'Invalid API key')]);
		$pending = $this->client($transport)->decideAsync(1, 'doc');

		$this->expectException(AuthException::class);
		$pending->wait();
	}

	//	--- The key in exception traces ---

	public function testTheKeyIsNotInTheTraceOfAnExceptionFromTheConstructor()
	{	if (PHP_VERSION_ID < 80200)
		{	$this->markTestSkipped('#[\SensitiveParameter] needs PHP 8.2');
		}
		$previous = ini_set('zend.exception_ignore_args', '0');
		try
		{	new Client(self::KEY, ['no_such_option' => 1]);
			$this->fail('an unknown option must raise');
		}
		catch (PersonyzeException $e)
		{	$this->assertStringNotContainsString(self::KEY, print_r($e->getTrace(), true));
		}
		finally
		{	ini_set('zend.exception_ignore_args', (string)$previous);
		}
	}

	public function testTheCredentialsAreNotInTheTraceOfATransportFailure()
	{	// What on_failure receives is exactly what a caller sends to an error tracker.
		if (PHP_VERSION_ID < 80200)
		{	$this->markTestSkipped('#[\SensitiveParameter] needs PHP 8.2');
		}
		$previous = ini_set('zend.exception_ignore_args', '0');
		try
		{	$client = new Client
			(	self::KEY,
				[	'base_url' => 'https://127.0.0.1:9',
					'retries' => 0,
					'session_store' => new ArraySessionStore(),
					'on_failure' => function (Throwable $error)
					{	$this->failures[] = $error;
					},
				]
			);
			$client->decide(1, 'doc');
			$this->assertInstanceOf(TransportException::class, $this->failures[0]);
			$trace = print_r($this->failures[0]->getTrace(), true);
			$this->assertStringNotContainsString(base64_encode('api:'.self::KEY), $trace);
			$this->assertStringNotContainsString(self::KEY, $trace);
		}
		finally
		{	ini_set('zend.exception_ignore_args', (string)$previous);
		}
	}

	public function testWithSessionStoreKeepsEverythingElse()
	{	$transport = new FakeTransport([FakeTransport::ok(['session_id' => 'S1'])]);
		$client = $this->client($transport, ['timeout_ms' => 250]);
		$store = new ArraySessionStore();
		$client->withSessionStore($store)->decide(1, 'doc');

		$this->assertSame('S1', $store->load('1'));
		$this->assertSame(250, $transport->sent[0]['timeout_ms']);
		$this->assertContains('Authorization: Basic '.base64_encode('api:'.self::KEY), $transport->sent[0]['headers']);
	}

	public function testReadsForInjection()
	{	$transport = new FakeTransport
		([	FakeTransport::ok([['id' => 88, 'content_type' => 'text/html']]),
			FakeTransport::ok([['id' => 635, 'html_id' => '.app-home']]),
			FakeTransport::status(200, '<script>tag</script>'),
		]);
		$client = $this->client($transport);

		$this->assertSame([['id' => 88, 'content_type' => 'text/html']], $client->actions([88, 88]));
		$this->assertSame('https://app.personyze.com/rest/actions/columns/'.implode(',', Client::ACTION_COLUMNS).'/where/id:88', $transport->sent[0]['url']);
		$this->assertSame([['id' => 635, 'html_id' => '.app-home']], $client->placeholders([635], ['id', 'html_id']));
		$this->assertSame('https://app.personyze.com/rest/placeholders/columns/id,html_id/where/id:635', $transport->sent[1]['url']);
		$this->assertSame('<script>tag</script>', $client->trackerCode());
		$this->assertSame([], $client->actions([]));
	}

	public function testABrokenFailureCallbackDoesNotBecomeABrokenPage()
	{	$transport = new FakeTransport([TransportException::fromCurl('Connection refused', 7)]);
		$client = new Client
		(	self::KEY,
			[	'transport' => $transport,
				'retries' => 0,
				'session_store' => new ArraySessionStore(),
				'on_failure' => function ()
				{	throw new RuntimeException('the logger is down too');
				},
			]
		);

		$this->assertTrue($client->decide(1, 'doc')->isEmpty());
	}
}
