<?php

namespace Personyze;

/**	What the SDK reads from the current request, in one place.

	Every method takes the `$_SERVER`-shaped array it reads, defaulting to `$_SERVER`, so a
	framework that holds the request in an object of its own can pass that request's server
	parameters instead.
 **/
final class Http
{	/**	Did the browser reach this site over https?

		Behind a load balancer or proxy that ends TLS, PHP sees plain http, and `X-Forwarded-Proto`
		(or `X-Forwarded-Ssl`, `Front-End-Https`) says what the browser used. Those headers are taken
		as they come: a client that forges one only makes its own cookies Secure, which costs it its
		own session and nobody else anything.
	 **/
	public static function isHttps(?array $server = null): bool
	{	$server ??= $_SERVER;
		$https = strtolower((string)($server['HTTPS'] ?? ''));
		if ($https !== '' and $https !== 'off')
		{	return true;
		}
		$forwarded = strtolower(trim(explode(',', (string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
		if ($forwarded !== '')
		{	return $forwarded === 'https';
		}
		return strtolower((string)($server['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on'
			|| strtolower((string)($server['HTTP_FRONT_END_HTTPS'] ?? '')) === 'on'
			|| strtolower((string)($server['REQUEST_SCHEME'] ?? '')) === 'https';
	}

	/**	The page's address as the browser has it: scheme, host and the request URI. **/
	public static function url(?array $server = null): string
	{	$server ??= $_SERVER;
		$host = (string)($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? 'localhost');
		return (self::isHttps($server) ? 'https' : 'http').'://'.$host.(string)($server['REQUEST_URI'] ?? '/');
	}

	/**	A browser asking for a page: a GET that accepts HTML. What gets decided by default - not an
		API call, an image, or a form post.
	 **/
	public static function isPageRequest(?array $server = null): bool
	{	$server ??= $_SERVER;
		return strtoupper((string)($server['REQUEST_METHOD'] ?? '')) === 'GET'
			&& preg_match('~\btext/html\b~i', (string)($server['HTTP_ACCEPT'] ?? ''));
	}

	/**	The client's address, as PHP has it: `REMOTE_ADDR`. Behind a proxy that is the proxy's,
		and the true one is the caller's to pass - from whatever honours their proxy configuration,
		never from a raw `X-Forwarded-For`, which is whatever the client typed.

		An IPv4-mapped IPv6 address (`::ffff:1.2.3.4`, what a dual-stack server reports for an IPv4
		visitor) is written as plain IPv4, as the tag's own requests carry it: Personyze compares
		addresses as written, testing IPs included.
	 **/
	public static function ip(?array $server = null, ?string $ip = null): string
	{	$server ??= $_SERVER;
		$ip = trim((string)($ip ?? $server['REMOTE_ADDR'] ?? ''));
		return preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m) ? $m[1] : $ip;
	}

	/**	`setcookie()` unless the page has started going out, in which case it says where.

		@throws SessionStoreException When headers were already sent.
	 **/
	public static function setCookie(string $name, string $value, array $options): void
	{	// No browser to set it in: a script or a queue worker, whose output is a terminal.
		if (PHP_SAPI === 'cli')
		{	return;
		}
		if (headers_sent($file, $line))
		{	throw new SessionStoreException("Could not set the $name cookie: output started at $file:$line. Personyze needs to run before the page starts going out - call it before any output, or use Personyze\\Page");
		}
		// One Set-Cookie per name, with its newest value (SPEC section 3): a decide() and a report in
		// one request both save the session, and `setcookie()` adds a header each time. PHP can only
		// remove every Set-Cookie at once, so the others are put back.
		$prefix = 'set-cookie: '.strtolower(rawurlencode($name)).'=';
		$others = [];
		$replace = false;
		foreach (headers_list() as $header)
		{	if (stripos($header, 'Set-Cookie:') === 0)
			{	if (str_starts_with(strtolower($header), $prefix))
				{	$replace = true;
				}
				else
				{	$others[] = $header;
				}
			}
		}
		if ($replace)
		{	header_remove('Set-Cookie');
			foreach ($others as $header)
			{	header($header, false);
			}
		}
		setcookie($name, $value, $options);
	}
}
