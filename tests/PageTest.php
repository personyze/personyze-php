<?php

namespace Personyze\Tests;

use PHPUnit\Framework\TestCase;
use Personyze\ArrayCache;
use Personyze\ArraySessionStore;
use Personyze\AuthException;
use Personyze\Cache;
use Personyze\Client;
use Personyze\Handoff;
use Personyze\Page;
use Personyze\Response;
use Personyze\Tests\Support\AsyncRouteTransport;
use Personyze\Tests\Support\FakePersonyze;
use Personyze\Tests\Support\RouteTransport;
use Personyze\TransportException;
use Personyze\Visitor;
use Personyze\VisitorId;
use Throwable;

/**	`Page` against a fake Personyze that answers what a page makes: the decision (with its handoff
	when asked), the action content, the placeholders, the snippet and the reports. The Node SDK's
	middleware and tracker tests (src/sdk/node/test/inject.test.js, tracker.test.js), case for case,
	through `transform()` - the output buffer around it is exercised by for-developer/phpsdk-test.
 **/
class PageTest extends TestCase
{	const KEY = 'FD09908F25BECB09D78EBEA1DADFB618651F612D';

	const SNIPPET = '<script>window._S_T || (function(s){s.src="//counter.personyze.com/stat-track-lib.js"})()</script>';

	const PAGE = '<!doctype html><html><head><title>T</title></head><body><div id="hero">Default</div><div id="recs"></div></body></html>';

	private array $serverBefore = [];

	private array $cookiesBefore = [];

	/** @var array<int, array{0: string, 1: Throwable}> */
	private array $failures = [];

	protected function setUp(): void
	{	$this->serverBefore = $_SERVER;
		$this->cookiesBefore = $_COOKIE;
		$this->failures = [];
		$_COOKIE = [];
		$_SERVER =
		[	'REQUEST_METHOD' => 'GET',
			'HTTP_ACCEPT' => 'text/html,application/xhtml+xml',
			'HTTP_HOST' => 'shop.example.com',
			'REQUEST_URI' => '/shop?x=1',
			'HTTP_USER_AGENT' => 'Mozilla/5.0 Test',
			'HTTP_REFERER' => 'https://www.google.com/',
			'HTTP_ACCEPT_LANGUAGE' => 'de-DE',
			'REMOTE_ADDR' => '::ffff:203.0.113.7',
		] + $this->serverBefore;
	}

	protected function tearDown(): void
	{	$_SERVER = $this->serverBefore;
		$_COOKIE = $this->cookiesBefore;
	}

	/**	@param array $o `snippet` (bool), `placement_columns` (bool), `actions_down` (bool), `bad_key` (bool), `handoff_js` (string), `id_bits` (the account's: 32 or 64). **/
	private static function personyze(array $o = []): RouteTransport
	{	$now = time();
		return new RouteTransport
		(	function (string $method, string $url, ?array $body) use ($o, $now)
			{	$json = fn($value) => new Response(200, json_encode($value));
				if (str_contains($url, '/rest/tracker_code'))
				{	return ($o['snippet'] ?? true) ? new Response(200, self::SNIPPET) : new Response(503, 'down');
				}
				if (str_contains($url, '/rest/tracker-v1'))
				{	if ($o['bad_key'] ?? false)
					{	return new Response(401, 'Invalid API key');
					}
					$navigate = (bool)array_filter($body['commands'], fn($c) => $c[0] == 'Navigate');
					return FakePersonyze::answer
					(	$body,
						$o['id_bits'] ?? 32,
						function (string $uid) use ($o, $now, $body, $navigate)
						{	$answer =
							[	'cache_version' => 9,
								'conditions' => [['id' => 5]],
								'actions' => $navigate ? [['id' => 88, 'data' => ['html' => 'for you']], ['id' => 90]] : [],
								'dismiss_conditions' => [],
								'dismiss_actions' => [],
							];
							if (isset($body['handoff']))
							{	$answer['handoff'] = ['js' => $o['handoff_js'] ?? '_S_T.log_visit(9, 4242, {}, 0, null, [[4242,88,90]]);', 'sr' => 1, 'uid' => $uid, 'st' => 1, 'ls' => $now, 'si' => $now, 'now' => $now, 'bh' => '3', 'hs' => 0];
							}
							return $answer;
						}
					);
				}
				if (str_contains($url, '/rest/actions/'))
				{	if ($o['actions_down'] ?? false)
					{	return new Response(503, 'down');
					}
					return $json
					([	['id' => 88, 'content_type' => 'text/html', 'content_param' => 'html', 'content_begin' => '<b>Offer ', 'content_end' => '</b>', 'placeholders' => [10], 'placeholder_order' => null],
						// A template: placed only when the tag is there to instantiate it.
						['id' => 90, 'content_type' => 'text/html', 'content_param' => 'html', 'content_begin' => '<div class="$responsive">widget</div>', 'content_end' => '', 'placeholders' => [11], 'placeholder_order' => 3],
					]);
				}
				if (str_contains($url, '/rest/placeholders/'))
				{	if (!($o['placement_columns'] ?? true) and str_contains($url, 'html_change'))
					{	return new Response(400, "Requested column doesn't exist: html_change");
					}
					$rows = [['id' => 10, 'name' => 'hero', 'html_id' => '#hero', 'units_count_max' => 1], ['id' => 11, 'name' => 'recs', 'html_id' => '#recs', 'units_count_max' => 1]];
					if (str_contains($url, 'html_change'))
					{	$rows[0]['html_change'] = $o['hero_change'] ?? "{ae_where:'after', add_elem:'div'}";
					}
					return $json($rows);
				}
				return new Response(404, 'no');
			}
		);
	}

	private function client(RouteTransport $transport): Client
	{	return new Client
		(	self::KEY,
			[	'transport' => $transport,
				'session_store' => new ArraySessionStore(),
				'on_failure' => function (Throwable $error, string $operation)
				{	$this->failures[] = [$operation, $error];
				},
			]
		);
	}

	private function start(RouteTransport $transport, array $options = []): Page
	{	return Page::start($this->client($transport), $options + ['buffer' => false, 'cache' => new ArrayCache()]);
	}

	private function operations(): array
	{	return array_column($this->failures, 0);
	}

	/**	A new request, as far as `Page` and `Visitor` can tell: its cookies, and none of the last
		one's objects.
	 **/
	private static function nextRequest(array $cookies): void
	{	$_COOKIE = $cookies;
		(new \ReflectionProperty(Visitor::class, 'current'))->setValue(null, null);
	}

	public function testThePageArrivesWithTheContentInPlaceAndExecutedIsReportedAfter()
	{	$transport = self::personyze();
		$reports = [];
		$page = $this->start($transport, ['on_inject' => function (array $report) use (&$reports)
		{	$reports[] = $report;
		}]);
		$html = $page->transform('<html><body><div id="hero">Default</div></body></html>');

		$this->assertSame('<html><body><div id="hero">Default</div><b>Offer for you</b></body></html>', $html);
		$navigate = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertSame(['Navigate', 'http://shop.example.com/shop?x=1'], end($navigate['commands']), 'the document is the page address');
		$this->assertSame('de-DE', $navigate['languages'], 'the context is the request\'s');
		$this->assertSame([], $transport->reports(), 'nothing is reported before the page is out');
		$page->client()->flush();
		$this->assertSame([[['action status', 88, 'executed']]], $transport->reports(), 'only the placed action is reported executed');
		$this->assertSame([['actionId' => 88, 'placeholderId' => 10]], $reports[0]['injected']);
		$this->assertMatchesRegularExpression('/template/', $reports[0]['skipped'][0]['reason']);
		$this->assertSame($reports[0], $page->report());
		$this->assertSame($page, Page::current());
	}

	public function testAnAnonymousVisitorIsMintedAndKept()
	{	$transport = self::personyze();
		$page = $this->start($transport);

		$visitor = $page->userId();
		$this->assertInstanceOf(VisitorId::class, $visitor);
		$this->assertGreaterThanOrEqual(Visitor::ANONYMOUS_MIN, (int)$visitor->id());
		$this->assertSame($visitor->id(), $_COOKIE[Visitor::COOKIE]);
		$decide = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertSame($visitor->id(), $decide['pz_visitor_id']);
		$this->assertTrue($decide['pz_visitor_new'], 'minted here, and no answer has named it');
		$this->assertArrayNotHasKey('user_id', $decide);
		$this->assertSame(2, $decide['protocol']);
		$this->assertFalse($visitor->isNew(), 'the answer named it');

		$next = self::personyze();
		$this->assertSame($visitor->id(), (string)$this->start($next)->userId(), 'the next page is the same visitor');
		$this->assertArrayNotHasKey('pz_visitor_new', $next->to('/rest/tracker-v1')[0]['body']);
	}

	public function testAKnownUserIsThatUser()
	{	$transport = self::personyze();
		$page = $this->start($transport, ['user_id' => 'ann@example.com']);

		$decide = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertSame('ann@example.com', $decide['user_id']);
		$this->assertArrayNotHasKey('pz_visitor_id', $decide, 'a logged-in visitor is never sent as Personyze\'s anonymous one');
		$this->assertArrayNotHasKey('pz_visitor_new', $decide);
		$this->assertArrayNotHasKey(Visitor::COOKIE, $_COOKIE);
		$this->assertSame('ann@example.com', $page->userId());
	}

	/**	On an account that mints 64-bit ids, a new visitor this SDK minted at 32 bits is minted again
		by the server, and the page keeps the answer's id - in the cookie, and with the session it came
		with - so the next page sends it, not new, beside that session (SPEC section 1, step 10).
	 **/
	public function testANewVisitorMintedAgainAt64BitsIsKeptWithItsSession()
	{	$transport = self::personyze(['id_bits' => 64]);
		$store = new ArraySessionStore();
		$cache = new ArrayCache();
		$page = Page::start($this->client($transport), ['buffer' => false, 'cache' => $cache, 'session_store' => $store]);

		$sent = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertTrue($sent['pz_visitor_new']);
		$this->assertMatchesRegularExpression('/^[1-9]\d{8,9}$/', $sent['pz_visitor_id'], 'nothing heard yet: 32 bits');
		$answered = $page->decisions()->visitorId();
		$this->assertNotSame($sent['pz_visitor_id'], $answered);
		$this->assertSame($answered, $page->userId()->id(), 'the page\'s visitor is the answer\'s');
		$this->assertSame($answered, $_COOKIE[Visitor::COOKIE], 'and so is the cookie');
		$this->assertSame($answered, explode(' ', $store->load($answered))[1], 'the session is saved under it');
		$this->assertNull($store->load($sent['pz_visitor_id']));
		$this->assertSame(64, $page->client()->idBits());

		$next = self::personyze(['id_bits' => 64]);
		Page::start($this->client($next), ['buffer' => false, 'cache' => $cache, 'session_store' => $store]);
		$again = $next->to('/rest/tracker-v1')[0]['body'];
		$this->assertSame($answered, $again['pz_visitor_id']);
		$this->assertArrayNotHasKey('pz_visitor_new', $again);
		$this->assertSame($store->load($answered), $again['session_id'], 'beside the session it came with');
		$this->assertFalse($again['new_session']);
	}

	/**	`id_bits` is the account's, kept in the page cache: the pool's next new visitor is minted at 64
		bits at once, and the cookie set before the page goes out is final.
	 **/
	public function testTheNextNewVisitorIsMintedAtTheWidthTheAccountWasAnsweredAt()
	{	$cache = new ArrayCache();
		$this->start(self::personyze(['id_bits' => 64]), ['cache' => $cache])->decisions();

		$_COOKIE = [];
		$transport = self::personyze(['id_bits' => 64]);
		$page = $this->start($transport, ['cache' => $cache]);
		$sent = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertTrue($sent['pz_visitor_new']);
		$this->assertGreaterThan(10, strlen(ltrim($sent['pz_visitor_id'], '-')), 'minted at 64 bits');
		$this->assertSame($sent['pz_visitor_id'], $page->decisions()->visitorId(), 'and kept as it is: the account mints them');
		$this->assertSame($sent['pz_visitor_id'], $_COOKIE[Visitor::COOKIE]);

		// Taken back to 32 bits: the new 64-bit visitor is refused and replaced, and the cache told.
		$_COOKIE = [];
		$back = self::personyze(['id_bits' => 32]);
		$page = $this->start($back, ['cache' => $cache]);
		$this->assertGreaterThan(10, strlen(ltrim($back->to('/rest/tracker-v1')[0]['body']['pz_visitor_id'], '-')));
		$replaced = $page->decisions()->visitorId();
		$this->assertTrue(strlen(ltrim($replaced, '-')) <= 10 && (int)$replaced >= -0x80000000 && (int)$replaced <= 0x7FFFFFFF, "$replaced: a 32-bit one, derived - negative ones too");
		$this->assertSame($page->decisions()->visitorId(), $_COOKIE[Visitor::COOKIE]);
		$_COOKIE = [];
		$last = self::personyze(['id_bits' => 32]);
		$this->start($last, ['cache' => $cache]);
		$this->assertMatchesRegularExpression('/^[1-9]\d{8,9}$/', $last->to('/rest/tracker-v1')[0]['body']['pz_visitor_id']);
	}

	/**	While a new visitor's decision is in flight, the page's other calls wait for it: its answer
		names the visitor and carries the session they belong in. Sent at once, each went as a new
		visitor with no session of its own.
	 **/
	public function testANewVisitorsCallsWaitForThePagesDecision()
	{	$transport = new AsyncRouteTransport(fn($method, $url, $body) => self::personyze(['id_bits' => 64])->send($method, $url, [], json_encode($body), 1000));
		$page = $this->start($transport);
		$this->assertTrue($page->userId()->isNew(), 'in flight');
		$page->reportExecuted(88);
		$page->decide('urn:personyze:doc:widget');

		$decision = $page->decisions();
		$sent = $transport->to('/rest/tracker-v1');
		$this->assertCount(3, $sent);
		foreach ([$sent[1]['body'], $sent[2]['body']] as $body)
		{	$this->assertSame($decision->visitorId(), $body['pz_visitor_id']);
			$this->assertArrayNotHasKey('pz_visitor_new', $body);
			$this->assertNotNull($body['session_id']);
		}
	}

	/**	"New" survives a first call that got no answer (SPEC section 1): the id is kept with
		`_pz_new=1`, and the next page sends it as new again - the server derives the same
		replacement it may already have logged. Sent as not new, it would stay a 32-bit visitor.
	 **/
	public function testANewVisitorWhoseFirstCallGotNoAnswerIsStillNew()
	{	$down = new RouteTransport(fn() => TransportException::fromCurl('Operation timed out', 28));
		$page = $this->start($down);
		$this->assertTrue($page->decisions()->failed());
		$minted = $page->userId()->id();
		$this->assertSame('1', $_COOKIE[Visitor::COOKIE_NEW]);

		self::nextRequest($_COOKIE);
		$transport = self::personyze(['id_bits' => 64]);
		$page = $this->start($transport);
		$sent = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertSame($minted, $sent['pz_visitor_id']);
		$this->assertTrue($sent['pz_visitor_new']);
		$this->assertSame(FakePersonyze::derived($minted, 64), $page->decisions()->visitorId(), 'the replacement the first call would have had');
		$this->assertSame($page->decisions()->visitorId(), $_COOKIE[Visitor::COOKIE]);
		$this->assertArrayNotHasKey(Visitor::COOKIE_NEW, $_COOKIE);
	}

	/**	A page that asks no decision - a POST - still gives a new browser its visitor, and that visitor
		is new until a page is decided for it.
	 **/
	public function testAVisitorMintedForAPageThatAskedNothingIsStillNew()
	{	$_SERVER['REQUEST_METHOD'] = 'POST';
		$minted = $this->start(self::personyze())->userId()->id();
		$this->assertSame($minted, $_COOKIE[Visitor::COOKIE]);

		self::nextRequest($_COOKIE);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$transport = self::personyze();
		$this->start($transport);
		$sent = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertSame($minted, $sent['pz_visitor_id']);
		$this->assertTrue($sent['pz_visitor_new']);
	}

	/**	A cache may hand back what it was given as text - Laravel's Redis store does. "64" is 64. **/
	public function testTheWidthIsReadFromACacheThatKeepsText()
	{	$cache = new class implements Cache
		{	public array $values = [];

			public int $sets = 0;

			public function get(string $key): mixed
			{	return isset($this->values[$key]) ? (string)$this->values[$key] : null;
			}

			public function set(string $key, mixed $value, int $ttl): void
			{	$this->values[$key] = $value;
				$this->sets++;
			}
		};
		$this->start(self::personyze(['id_bits' => 64]), ['cache' => $cache])->decisions();
		$this->assertSame(1, $cache->sets);

		self::nextRequest([]);
		$transport = self::personyze(['id_bits' => 64]);
		$this->start($transport, ['cache' => $cache])->decisions();
		$this->assertGreaterThan(10, strlen(ltrim($transport->to('/rest/tracker-v1')[0]['body']['pz_visitor_id'], '-')), 'minted at 64 bits');
		$this->assertSame(1, $cache->sets, 'and the cache left alone');
	}

	public function testAServerWithoutThePlacementColumnsStillFillsFromInside()
	{	$page = $this->start(self::personyze(['placement_columns' => false]));
		$this->assertSame('<div id="hero"><b>Offer for you</b></div>', $page->transform('<div id="hero">Default</div>'));
	}

	public function testAContentFailurePassesThePageThroughAndIsReported()
	{	$page = $this->start(self::personyze(['actions_down' => true]));
		$this->assertSame('<div id="hero">Default</div>', $page->transform('<div id="hero">Default</div>'));
		$this->assertContains('inject', $this->operations());
	}

	public function testARequestThatIsNotForAPageIsNotDecided()
	{	$_SERVER['REQUEST_METHOD'] = 'POST';
		$transport = self::personyze();
		$page = $this->start($transport);

		$this->assertNull($page->document());
		$this->assertSame('<div id="hero">Default</div>', $page->transform('<div id="hero">Default</div>'));
		$this->assertSame([], $transport->sent);
		$this->assertTrue($page->decisions()->isEmpty());
	}

	public function testTheDocumentCanBeNamed()
	{	$_SERVER['REQUEST_METHOD'] = 'POST';
		$transport = self::personyze();
		$this->start($transport, ['document' => 'urn:personyze:doc:checkout']);
		$this->start($transport, ['document' => fn() => 'urn:personyze:doc:cart']);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->start($transport, ['document' => false]);

		$documents = array_map(fn($s) => end($s['body']['commands'])[1], $transport->to('/rest/tracker-v1'));
		$this->assertSame(['urn:personyze:doc:checkout', 'urn:personyze:doc:cart'], $documents);
	}

	public function testABadKeyLeavesThePageAloneAndThrowsWhereTheDecisionIsAskedFor()
	{	$page = $this->start(self::personyze(['bad_key' => true]));

		$this->assertSame('<div id="hero">Default</div>', $page->transform('<div id="hero">Default</div>'));
		$this->assertInstanceOf(AuthException::class, $this->failures[0][1]);
		$this->expectException(AuthException::class);
		$page->decisions();
	}

	public function testTransformRunsOnce()
	{	$page = $this->start(self::personyze());
		$page->transform('<div id="hero">Default</div>');
		$this->assertSame('<div id="hero">Default</div>', $page->transform('<div id="hero">Default</div>'));
	}

	//	--- tracker: the tag on the page, and the visit handed over to it (SPEC 10.1) ---

	public function testTheHandoffAndTheSnippetOpenHeadUnitsAreMarkedTemplatesGoInNothingIsReportedHere()
	{	$transport = self::personyze();
		$page = $this->start($transport, ['tracker' => true]);
		$body = $page->transform(self::PAGE);

		$head = substr($body, strpos($body, '<head>') + 6);
		$this->assertStringStartsWith('<script>window._S_T_SSR={"v":1,"sr":1,', $head);
		$this->assertMatchesRegularExpression('/window\._S_T_SSR\.run=function\(\)\{\n_S_T\.log_visit\(9, 4242/', $head);
		$this->assertGreaterThan(strpos($head, '_S_T_SSR.run'), strpos($head, self::SNIPPET), 'the snippet comes after the handoff');
		$this->assertStringContainsString('<div id="hero">Default</div><b data-pz-action="88" data-pz-order="999">Offer for you</b>', $body);
		$this->assertStringContainsString('<div id="recs"><div data-pz-action="90" data-pz-order="3" class="$responsive">widget</div></div>', $body);

		$handoff = $transport->to('/rest/tracker-v1')[0]['body']['handoff'];
		$this->assertSame('http://shop.example.com/shop?x=1', $handoff['url']);
		$this->assertSame('Mozilla/5.0 Test', $handoff['user_agent']);
		$this->assertSame('https://www.google.com/', $handoff['referrer']);
		$this->assertSame('de-DE', $handoff['accept_language']);
		$this->assertSame('203.0.113.7', $handoff['ip'], 'an IPv4-mapped address goes as IPv4');
		$page->client()->flush();
		$this->assertSame([], $transport->reports(), 'the tag reports executed, not the SDK');
	}

	public function testTheTagsVisitorAndLiveSessionAreTheVisitorAndSession()
	{	$now = time();
		$_COOKIE[Handoff::COOKIE_USER] = 'uid=987654321&st=4&ls='.($now - 86400).'&hs=1';
		$_COOKIE[Handoff::COOKIE_SESSION] = '_si='.($now - 600).'&_sid=123&_la=456&_bh=7';
		$_COOKIE[Visitor::COOKIE] = '555';
		$transport = self::personyze();
		$this->start($transport, ['tracker' => true]);

		$decide = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertSame('987654321', $decide['pz_visitor_id']);
		$this->assertArrayNotHasKey('pz_visitor_new', $decide, 'the tag minted it, and its answer named it');
		$this->assertArrayNotHasKey('user_id', $decide);
		$this->assertSame(($now - 600).' 987654321 1 4 '.($now - 86400).' 0 7 1', $decide['session_id']);
		$this->assertFalse($decide['new_session'], 'the tag\'s session goes on');
		$this->assertSame('987654321', $_COOKIE[Visitor::COOKIE]);
	}

	/**	The tag mints 64-bit ids where the account does. Read as ten digits, its visitor was nobody,
		and the page minted one beside it - one person split in two (SPEC 10.1, step 11).
	 **/
	public function testTheTags64BitVisitorIsContinuedExactly()
	{	$now = time();
		$uid = '-8814141089655705097';
		$_COOKIE[Handoff::COOKIE_USER] = 'uid='.$uid.'&st=2&ls='.($now - 86400).'&hs=0';
		$_COOKIE[Handoff::COOKIE_SESSION] = '_si='.($now - 600).'&_sid=123&_bh=7';
		$transport = self::personyze(['id_bits' => 64]);
		$page = $this->start($transport, ['tracker' => true]);
		$body = $page->transform(self::PAGE);

		$decide = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertSame($uid, $decide['pz_visitor_id']);
		$this->assertArrayNotHasKey('pz_visitor_new', $decide);
		$this->assertSame(($now - 600).' '.$uid.' 1 2 '.($now - 86400).' 0 7 0', $decide['session_id']);
		$this->assertFalse($decide['new_session']);
		$this->assertSame($uid, $page->userId()->id());
		$this->assertSame($uid, $_COOKIE[Visitor::COOKIE]);
		$this->assertStringContainsString('"uid":"'.$uid.'"', $body, 'handoff.uid to the tag as the string it came as');
	}

	public function testWithoutTheSnippetThereIsNoTagPlainInjectionReportedHere()
	{	$transport = self::personyze(['snippet' => false]);
		$page = $this->start($transport, ['tracker' => true]);
		$body = $page->transform(self::PAGE);

		$this->assertDoesNotMatchRegularExpression('/_S_T_SSR|data-pz-action/', $body);
		$this->assertStringContainsString('<div id="hero">Default</div><b>Offer for you</b>', $body);
		$this->assertStringContainsString('<div id="recs"></div>', $body, 'the template is left out: nothing would instantiate it');
		$this->assertContains('tracker', $this->operations());
		$page->client()->flush();
		$this->assertSame([[['action status', 88, 'executed']]], $transport->reports());
	}

	public function testNothingInTheHandoffCanCloseItsScriptEarly()
	{	$page = $this->start(self::personyze(['handoff_js' => '_S_T.log_visit(9, 1, {"html":"<b>x</b></script><script>alert(1)</script><!--"});']), ['tracker' => true]);
		$body = $page->transform(self::PAGE);

		$ssr = substr($body, strpos($body, '<script>window._S_T_SSR'), strpos($body, self::SNIPPET) - strpos($body, '<script>window._S_T_SSR'));
		$this->assertSame(1, preg_match_all('~</script~i', $ssr), 'only its own closing tag');
		$this->assertStringContainsString('<\/script><script>alert(1)<\/script><\!--', $ssr);
	}

	public function testAFailedDecisionStillGetsTheTag()
	{	$transport = new RouteTransport
		(	fn($method, $url) => str_contains($url, 'tracker_code') ? new Response(200, self::SNIPPET) : TransportException::fromCurl('Connection refused', 7)
		);
		$page = $this->start($transport, ['tracker' => true]);
		$body = $page->transform(self::PAGE);

		$this->assertStringContainsString('<head>'.self::SNIPPET.'<title>', $body, 'no handoff: the tag logs and decides the page itself');
	}

	public function testAMisspelledOptionIsRefused()
	{	$this->expectException(\Personyze\PersonyzeException::class);
		$this->expectExceptionMessage('userId');
		Page::start($this->client(self::personyze()), ['userId' => 5]);
	}
}
