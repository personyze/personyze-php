<?php

namespace Personyze\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as Psr7Response;
use PHPUnit\Framework\TestCase;
use Personyze\ArrayCache;
use Personyze\ArraySessionStore;
use Personyze\Client;
use Personyze\Framework\LaravelMiddleware;
use Personyze\Framework\Psr15Middleware;
use Personyze\Framework\WordPress;
use Personyze\Page;
use Personyze\Response;
use Personyze\Tests\Support\FakePersonyze;
use Personyze\Tests\Support\RouteTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

require_once __DIR__.'/Support/wordpress.php';

/**	The framework adapters around `Page`, on the real request and response classes of each: Symfony
	HttpFoundation (what Laravel's are), PSR-7 (nyholm/psr7) - and a stub of WordPress's hooks.
 **/
class FrameworkTest extends TestCase
{	const KEY = 'FD09908F25BECB09D78EBEA1DADFB618651F612D';

	const PAGE = '<html><head></head><body><div id="hero">Default</div></body></html>';

	const FILLED = '<html><head></head><body><div id="hero"><b>Offer for you</b></div></body></html>';

	private array $serverBefore = [];

	private array $cookiesBefore = [];

	protected function setUp(): void
	{	$this->serverBefore = $_SERVER;
		$this->cookiesBefore = $_COOKIE;
		$_COOKIE = [];
		$_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'shop.example.com', 'REQUEST_URI' => '/'] + $this->serverBefore;
		$GLOBALS['wp_test'] = [];
	}

	protected function tearDown(): void
	{	$_SERVER = $this->serverBefore;
		$_COOKIE = $this->cookiesBefore;
	}

	private static function transport(): RouteTransport
	{	return new RouteTransport
		(	function (string $method, string $url, ?array $body)
			{	if (str_contains($url, '/rest/tracker-v1'))
				{	$navigate = (bool)array_filter($body['commands'], fn($c) => $c[0] == 'Navigate');
					return FakePersonyze::answer($body, 32, fn() => ['cache_version' => 1, 'actions' => $navigate ? [['id' => 88, 'data' => ['html' => 'for you']]] : []]);
				}
				if (str_contains($url, '/rest/actions/'))
				{	return new Response(200, json_encode([['id' => 88, 'content_type' => 'text/html', 'content_param' => 'html', 'content_begin' => '<b>Offer ', 'content_end' => '</b>', 'placeholders' => [10]]]));
				}
				if (str_contains($url, '/rest/placeholders/'))
				{	return new Response(200, json_encode([['id' => 10, 'name' => 'hero', 'html_id' => '#hero', 'units_count_max' => 1]]));
				}
				return new Response(404, 'no');
			}
		);
	}

	private static function client(RouteTransport $transport): Client
	{	return new Client(self::KEY, ['transport' => $transport, 'session_store' => new ArraySessionStore()]);
	}

	public function testLaravelPersonalizesAnHtmlResponse()
	{	$transport = self::transport();
		$middleware = new LaravelMiddleware(self::client($transport), ['cache' => new ArrayCache()]);
		$request = SymfonyRequest::create('/');
		$seen = null;
		$response = $middleware->handle
		(	$request,
			function ($request) use (&$seen)
			{	$seen = $request->attributes->get('personyze');
				return new SymfonyResponse(self::PAGE, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Length' => (string)strlen(self::PAGE), 'ETag' => '"old"']);
			}
		);
		$this->assertSame(self::FILLED, $response->getContent());
		$this->assertSame((string)strlen(self::FILLED), $response->headers->get('Content-Length'));
		$this->assertNull($response->headers->get('ETag'));
		$this->assertInstanceOf(Page::class, $seen, 'the page is on the request for controllers');
		$this->assertTrue($seen->decisions()->has(88));
	}

	public function testLaravelLeavesAnythingButAPageAlone()
	{	$transport = self::transport();
		$client = self::client($transport);
		foreach
		([	new SymfonyResponse('{"a":1}', 200, ['Content-Type' => 'application/json']),
			new SymfonyResponse(self::PAGE, 404, ['Content-Type' => 'text/html']),
			new SymfonyResponse(self::PAGE, 200, ['Content-Type' => 'text/html; charset=ISO-8859-1']),
		] as $original)
		{	$body = $original->getContent();
			$response = (new LaravelMiddleware($client, ['cache' => new ArrayCache()]))->handle(SymfonyRequest::create('/'), fn() => $original);
			$this->assertSame($body, $response->getContent());
		}
		$this->assertSame([], $transport->to('/rest/actions/'), 'nothing fetched for a response that is no page');
	}

	public function testLaravelTakesTheLoggedInUser()
	{	$transport = self::transport();
		$request = new class extends SymfonyRequest
		{	public function user()
			{	return new class
				{	public function getAuthIdentifier()
					{	return 42;
					}
				};
			}
		};
		(new LaravelMiddleware(self::client($transport), ['cache' => new ArrayCache()]))->handle($request, fn() => new SymfonyResponse(self::PAGE));
		$this->assertSame(42, $transport->to('/rest/tracker-v1')[0]['body']['user_id']);
		$this->assertArrayNotHasKey('pz_visitor_id', $transport->to('/rest/tracker-v1')[0]['body'], 'a logged-in user is never Personyze\'s anonymous visitor');
	}

	public function testPsr15PersonalizesAnHtmlResponse()
	{	$factory = new Psr17Factory();
		$transport = self::transport();
		$middleware = new Psr15Middleware(self::client($transport), $factory, ['cache' => new ArrayCache()]);
		$handler = new class implements RequestHandlerInterface
		{	public ?ServerRequestInterface $request = null;

			public function handle(ServerRequestInterface $request): ResponseInterface
			{	$this->request = $request;
				return new Psr7Response(200, ['Content-Type' => 'text/html', 'Content-Length' => (string)strlen(FrameworkTest::PAGE), 'ETag' => '"old"'], FrameworkTest::PAGE);
			}
		};
		$response = $middleware->process($factory->createServerRequest('GET', 'http://shop.example.com/'), $handler);

		$this->assertSame(self::FILLED, (string)$response->getBody());
		$this->assertSame((string)strlen(self::FILLED), $response->getHeaderLine('Content-Length'));
		$this->assertFalse($response->hasHeader('ETag'));
		$this->assertInstanceOf(Page::class, $handler->request->getAttribute('personyze'));
		$decide = $transport->to('/rest/tracker-v1')[0]['body'];
		$this->assertArrayNotHasKey('user_id', $decide, 'a guest is Personyze\'s visitor, not one of yours');
		$this->assertIsString($decide['pz_visitor_id']);
		$this->assertTrue($decide['pz_visitor_new']);
	}

	public function testPsr15LeavesJsonAlone()
	{	$factory = new Psr17Factory();
		$middleware = new Psr15Middleware(self::client(self::transport()), $factory, ['cache' => new ArrayCache()]);
		$json = new Psr7Response(200, ['Content-Type' => 'application/json'], '{"a":1}');
		$handler = new class($json) implements RequestHandlerInterface
		{	public function __construct(private ResponseInterface $response)
			{
			}

			public function handle(ServerRequestInterface $request): ResponseInterface
			{	return $this->response;
			}
		};
		$this->assertSame($json, $middleware->process($factory->createServerRequest('GET', 'http://shop.example.com/'), $handler));
	}

	public function testWordPressStartsThePageOnTemplateRedirectForVisitorsOnly()
	{	$transport = self::transport();
		WordPress::start(self::client($transport), ['buffer' => false, 'cache' => new ArrayCache()]);
		[[$priority, $callback]] = $GLOBALS['wp_test']['actions']['template_redirect'];
		$this->assertSame(0, $priority, 'before the theme and other redirects');

		$GLOBALS['wp_test']['admin'] = true;
		$callback();
		$this->assertSame([], $transport->sent, 'not in the admin');

		$GLOBALS['wp_test'] = ['user' => 7] + $GLOBALS['wp_test'];
		$GLOBALS['wp_test']['admin'] = false;
		$callback();
		$this->assertSame(7, $transport->to('/rest/tracker-v1')[0]['body']['user_id'], 'a logged-in user is the visitor');
		$this->assertArrayNotHasKey('pz_visitor_id', $transport->to('/rest/tracker-v1')[0]['body']);
		$this->assertSame(self::FILLED, Page::current()->transform(self::PAGE));
	}
}
