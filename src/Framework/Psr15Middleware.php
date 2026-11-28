<?php

namespace Personyze\Framework;

use Personyze\Client;
use Personyze\Page;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**	`Page` as a PSR-15 middleware: Slim, Mezzio, and anything else that dispatches PSR-15.

		$app->add(new Personyze\Framework\Psr15Middleware($client, new Nyholm\Psr7\Factory\Psr17Factory, ['tracker' => true]));

	Needs `psr/http-server-middleware`, and a PSR-17 stream factory to write the personalized body
	with - your framework has one. The decision is asked as the request comes in, and a 200
	`text/html` response body is personalized on its way out. The page is on the request, as the
	`personyze` attribute, for handlers that branch on the decision.

	`Page` reads the request from PHP's globals, so this is for a server that runs one request per
	process lifetime - PHP-FPM - not for ReactPHP, Swoole or RoadRunner.
 **/
final class Psr15Middleware implements MiddlewareInterface
{	public function __construct(private Client $client, private StreamFactoryInterface $streams, private array $options = [])
	{
	}

	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{	$page = Page::start($this->client, $this->options + ['buffer' => false]);
		$response = $handler->handle($request->withAttribute('personyze', $page));
		$type = $response->getHeaderLine('Content-Type') ?: 'text/html';
		$charset = preg_match('/charset\s*=\s*"?([^";\s]+)/i', $type, $m) ? strtolower($m[1]) : 'utf-8';
		$body = $response->getBody();
		if ($response->getStatusCode() != 200 or !preg_match('~^text/html\b~i', $type) or $response->getHeaderLine('Content-Encoding') !== '' or ($charset != 'utf-8' and $charset != 'utf8') or !$body->isReadable())
		{	$page->settle();
			return $response;
		}
		$content = (string)$body;
		$html = $page->transform($content);
		if ($html === $content)
		{	return $response;
		}
		$response = $response->withBody($this->streams->createStream($html))->withoutHeader('ETag');
		return $response->hasHeader('Content-Length') ? $response->withHeader('Content-Length', (string)strlen($html)) : $response;
	}
}
