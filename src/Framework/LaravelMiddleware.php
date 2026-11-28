<?php

namespace Personyze\Framework;

use Closure;
use Personyze\Client;
use Personyze\Page;

/**	`Page` as a Laravel middleware - or anywhere a response is a Symfony HttpFoundation `Response`,
	which Laravel's is.

		// app/Http/Kernel.php, or ->withMiddleware() in Laravel 11
		$middleware->web(append: [Personyze\Framework\LaravelMiddleware::class]);

		// AppServiceProvider::register()
		$this->app->singleton(Personyze\Client::class, fn() => new Personyze\Client(config('services.personyze.key')));
		$this->app->when(Personyze\Framework\LaravelMiddleware::class)->needs('$options')->give(['tracker' => true]);

	The decision is asked as the request comes in and the response body is personalized on its way
	out: a 200 `text/html` body, not a stream, not a download. The page is on the request for
	controllers and views that branch on the decision:

		$request->attributes->get('personyze')->decisions()->has(88)

	The logged-in user is the visitor (`Auth`'s identifier) unless `user_id` says otherwise; a guest
	is anonymous. No dependency on Laravel: the request and response are only asked for what
	HttpFoundation has.

	Classic PHP-FPM only - see `Page`. Octane serves many requests from one process, and `Page`
	reads the request from PHP's globals.
 **/
final class LaravelMiddleware
{	public function __construct(private Client $client, private array $options = [])
	{
	}

	/**	@param \Illuminate\Http\Request|\Symfony\Component\HttpFoundation\Request $request **/
	public function handle($request, Closure $next)
	{	$options = $this->options + ['buffer' => false];
		if (!array_key_exists('user_id', $options) and is_object($request) and method_exists($request, 'user'))
		{	$user = $request->user();
			$options['user_id'] = $user && method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : null;
		}
		$page = Page::start($this->client, $options);
		if (isset($request->attributes) and is_object($request->attributes) and method_exists($request->attributes, 'set'))
		{	$request->attributes->set('personyze', $page);
		}
		$response = $next($request);
		return self::personalize($page, $response);
	}

	/**	The response with the page's content in it, when it is a page: a 200 with an uncompressed
		UTF-8 `text/html` body held in memory.

		@template T
		@param T $response
		@return T
	 **/
	public static function personalize(Page $page, $response)
	{	if (!is_object($response) or !method_exists($response, 'getContent') or !method_exists($response, 'setContent') or !isset($response->headers))
		{	return $response;
		}
		$content = $response->getContent();
		$type = (string)$response->headers->get('Content-Type', 'text/html');
		$charset = preg_match('/charset\s*=\s*"?([^";\s]+)/i', $type, $m) ? strtolower($m[1]) : 'utf-8';
		if (!is_string($content) or $response->getStatusCode() != 200 or !preg_match('~^text/html\b~i', $type) or $response->headers->get('Content-Encoding') or ($charset != 'utf-8' and $charset != 'utf8'))
		{	$page->settle();
			return $response;
		}
		$html = $page->transform($content);
		if ($html !== $content)
		{	$response->setContent($html);
			$response->headers->remove('ETag');
			if ($response->headers->has('Content-Length'))
			{	$response->headers->set('Content-Length', (string)strlen($html));
			}
		}
		return $response;
	}
}
