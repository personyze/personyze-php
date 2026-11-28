<?php

namespace Personyze;

/**	Keeps the session id in a browser cookie, so your server can stay stateless.

	The common web case: the browser holds the conversation, every one of your app servers can
	answer the next request, and nothing has to be shared between them.

	Options: `name`, `ttl` (seconds), `path`, `domain`, `secure` (null = the request's own scheme,
	proxies included - see `Http::isHttps()`), `httponly`, `samesite`, and `writer` (a callable
	replacing `setcookie()`, for tests and for frameworks with their own response objects).

	A cookie can only be set before the page starts going out. A `save()` after that - a decision
	made in a template, below the first few KB of output - throws `SessionStoreException`, which
	`Client` hands to `on_failure`: the decision itself is fine, but the browser never gets the
	session, so every such page opens a new one, and a visitor's A/B arm is decided afresh each time.
	Without the exception nothing at all would say so.
 **/
class CookieSessionStore implements SessionStore
{	const DEFAULT_NAME = 'personyze_session';

	/**	30 days. A stale id is not a failure -- `Client` notices it has aged out and asks for a new
		session (see `Session::isExpired()`) instead of erroring -- but an id that survives between
		visits keeps the user in the A/B arm Personyze already assigned them.
	 **/
	const DEFAULT_TTL = 2592000;

	const OPTIONS = ['name', 'ttl', 'path', 'domain', 'secure', 'httponly', 'samesite', 'writer'];

	private string $name;

	private int $ttl;

	private string $path;

	private string $domain;

	private ?bool $secure;

	private bool $httponly;

	private string $samesite;

	/** @var callable|null */
	private $writer;

	/**	Written values, so that two calls within one request see the same session.

		`setcookie()` does not update `$_COOKIE`; without this, a `decide()` followed by a
		`reportExecuted()` in the same request would send the old id -- or no id at all on a first
		visit -- and open a second session for a user who already has one.

		@var array<string,string>
	 **/
	private array $written = [];

	public function __construct(array $options = [])
	{	$unknown = array_diff(array_keys($options), self::OPTIONS);
		if ($unknown)
		{	throw new PersonyzeException('Unknown CookieSessionStore option: '.implode(', ', $unknown));
		}
		$this->name = (string)($options['name'] ?? self::DEFAULT_NAME);
		$this->ttl = (int)($options['ttl'] ?? self::DEFAULT_TTL);
		$this->path = (string)($options['path'] ?? '/');
		$this->domain = (string)($options['domain'] ?? '');
		$this->secure = array_key_exists('secure', $options) && $options['secure'] !== null ? (bool)$options['secure'] : null;
		$this->httponly = (bool)($options['httponly'] ?? true);
		$this->samesite = (string)($options['samesite'] ?? 'Lax');
		$this->writer = $options['writer'] ?? null;
		if ($this->writer !== null and !is_callable($this->writer))
		{	throw new PersonyzeException('CookieSessionStore option "writer" must be callable');
		}
	}

	public function load(string $key): ?string
	{	$value = $this->written[$this->name] ?? ($_COOKIE[$this->name] ?? null);
		if (!is_string($value) or $value === '')
		{	return null;
		}
		$parts = explode('.', $value, 2);
		// The cookie belongs to the browser, but a session belongs to a user id, and one browser
		// can see two of them (a shared machine, or your own login and logout). The stamp says
		// which user the stored id was issued for, so a switch starts a new session instead of
		// quietly reporting one user's activity under another's arm.
		if (count($parts) !== 2 or $parts[0] !== self::stamp($key))
		{	return null;
		}
		return $parts[1] === '' ? null : $parts[1];
	}

	/**	@throws SessionStoreException When the page has started going out and the browser does not
		already hold this value.
	 **/
	public function save(string $key, string $sessionId): void
	{	$value = self::stamp($key).'.'.$sessionId;
		$this->written[$this->name] = $value;

		$options =
		[	'expires' => $this->ttl > 0 ? time() + $this->ttl : 0,
			'path' => $this->path,
			'domain' => $this->domain,
			'secure' => $this->secure ?? Http::isHttps(),
			'httponly' => $this->httponly,
			'samesite' => $this->samesite,
		];
		if ($this->writer !== null)
		{	($this->writer)($this->name, $value, $options);
			return;
		}
		if (($_COOKIE[$this->name] ?? null) === $value and headers_sent())
		{	return;
		}
		Http::setCookie($this->name, $value, $options);
	}

	public function name(): string
	{	return $this->name;
	}

	private static function stamp(string $key): string
	{	return substr(sha1($key), 0, 8);
	}
}
