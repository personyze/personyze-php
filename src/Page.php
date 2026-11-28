<?php

namespace Personyze;

use Throwable;

/**	A personalized page, in one call at the top of it:

		$page = Personyze\Page::start(new Personyze\Client(getenv('PERSONYZE_API_KEY')), ['user_id' => $currentUser?->id]);

	and the page goes out with the decided actions' content in its placeholders. What it does:

	* works out the visitor - your user id when you give one, else the anonymous one this browser
	  already has (`_pz_uid`; the tag's, with `tracker`), else a new one - and keeps the id Personyze
	  answers for an anonymous one (a new visitor given a 64-bit id) with its session;
	* asks Personyze for the decision as the request arrives, for the page's own address, and lets
	  the page render while Personyze answers (`Client::decideAsync()`);
	* holds the page in an output buffer, and when it is complete puts each action's content into its
	  placeholder, as the browser tag would (`Inject`) - and reports what it placed `executed`, after
	  the page is out;
	* with `tracker`, also puts the Personyze tag on the page and hands the visit over to it, so the
	  page is logged and decided once, and the tag does what only a browser can - popups, overlays,
	  scripts - from that same decision (SPEC 10.1).

	Anything can still branch on the decision while the page renders:

		if ($page->decisions()->has(88)) { ... }   // waits for the answer, once

	Call it before any output - the visitor and session cookies go out with the headers. A
	decision is asked only for a browser asking for a page (a GET that accepts HTML), named by its
	full address, which is what the tag would report: URL targeting and page groups work as they do
	on a tagged page. Pass `document` to name it yourself.

	For classic PHP: one request per process lifetime - FPM, mod_php, the built-in server -
	including WordPress, Laravel and Symfony running that way. A long-running server (Swoole,
	RoadRunner, Octane) shares `$_SERVER` and the output buffer across requests: use `Client`
	directly there.

	Options:

	  user_id        Your id for this visitor, when you know it. Default: anonymous.
	  document       The decision point: a string, a `Closure` returning one, or false for none. Default: the page's address, for a GET that accepts HTML.
	  context        Request fields for the decision, over what the request says (`Visitor::context()`).
	  inject         Put the content into the page. Default true.
	  tracker        Put the Personyze tag on the page and hand the visit over to it. Default false.
	  session_store  Where the session lives. Default: the client's own store.
	  cookie         The `_pz_uid` cookie: `secure`, `samesite`, `path`, `domain`, `ttl`.
	  cache          A `Cache` for content and the snippet. Default: APCu when enabled, else `FileCache`.
	  ip             The visitor's address, when `REMOTE_ADDR` is a proxy's (tracker only).
	  on_inject      `function (array $report, Page $page)`: what was placed where, and what was skipped and why.
	  buffer         Hold the page in an output buffer. Default true; false for a framework that hands its response body to `transform()` itself.
 **/
final class Page
{	const OPTIONS = ['user_id', 'document', 'context', 'inject', 'tracker', 'session_store', 'cookie', 'cache', 'ip', 'on_inject', 'buffer'];

	/**	How long the cache keeps the width the account mints at. A stale one costs nothing: the
		server mints a new visitor again at the right width, and the answer corrects the cache.
	 **/
	const ID_BITS_TTL = 86400;

	private static ?self $current = null;

	private Client $client;

	private int|string|VisitorId $userId;

	/**	What the cache said of `id_bits` when this page minted a new visitor - 0 for nothing - or
		null when it minted none.
	 **/
	private ?int $cachedIdBits = null;

	private array $context = [];

	private ?string $document = null;

	private ?PendingDecisions $pending = null;

	private bool $inject = true;

	private bool $tracker = false;

	private ?Cache $cache = null;

	/** @var callable|null */
	private $onInject = null;

	/**	What the buffer has been handed so far. **/
	private string $buffer = '';

	/**	The output buffering level of this page's buffer, or 0 when it has none open. **/
	private int $level = 0;

	private bool $transformed = false;

	private ?array $report = null;

	private function __construct()
	{
	}

	/**	Start personalizing the page this request is answering. See the class for the options. **/
	public static function start(Client $client, array $options = []): self
	{	$unknown = array_diff(array_keys($options), self::OPTIONS);
		if ($unknown)
		{	throw new PersonyzeException('Unknown Page option: '.implode(', ', $unknown).'. Known options: '.implode(', ', self::OPTIONS));
		}
		if (isset($options['cache']) and !$options['cache'] instanceof Cache)
		{	throw new PersonyzeException('Page option "cache" must implement '.Cache::class);
		}
		if (isset($options['on_inject']) and !is_callable($options['on_inject']))
		{	throw new PersonyzeException('Page option "on_inject" must be callable');
		}
		if (isset($options['session_store']) and !$options['session_store'] instanceof SessionStore)
		{	throw new PersonyzeException('Page option "session_store" must implement '.SessionStore::class);
		}
		$page = new self;
		$page->tracker = (bool)($options['tracker'] ?? false);
		$page->inject = $page->tracker || (bool)($options['inject'] ?? true);
		$page->cache = $options['cache'] ?? null;
		$page->onInject = $options['on_inject'] ?? null;

		// A script's output is a terminal, not a page with headers to miss.
		$file = '';
		$line = 0;
		$late = PHP_SAPI !== 'cli' && headers_sent($file, $line);
		if ($late)
		{	$client->notifyFailure(new PersonyzeException("Personyze\\Page::start() was called after output started at $file:$line, so the visitor and session cookies cannot be set and the page cannot be personalized. Call it before any output"), 'page');
		}

		// Who. With the tag on the page, the visitor it already knows is the visitor: its id
		// outlives ours on every page of the site the SDK does not render. Taken as the text it is,
		// at any width: until 1.2.0 it was `(int)$tag['uid']`, of ten digits at most.
		$tag = $page->tracker ? Handoff::tagIdentity() : [];
		$known = $options['user_id'] ?? null;
		if ($known !== null and $known !== '')
		{	$page->userId = $known;
		}
		else
		{	// Minted and written here even for a request that asks no decision (a POST, `document`
			// false): the browser keeps one visitor from its first request on, and the id stays new
			// (`_pz_new`) until a page decided for it is answered - sent as new then, the server gives
			// it the width the account mints at.
			$page->userId = Visitor::anonymous
			(	$tag['uid'] ?? null,
				(array)($options['cookie'] ?? []),
				fn() => $page->idBitsToMint($client),
				!$late,
				function (SessionStoreException $e) use ($client)
				{	$client->notifyFailure($e, 'page');
				}
			);
		}

		$store = $options['session_store'] ?? $client->sessionStore();
		if ($page->tracker)
		{	$store = new TagSessionStore($store, $tag, $page->userId);
		}
		$page->client = $store === $client->sessionStore() ? $client : $client->withSessionStore($store);
		$page->context = (array)($options['context'] ?? []) + Visitor::context();

		// What.
		$document = $options['document'] ?? null;
		if ($document instanceof \Closure)
		{	$document = $document();
		}
		if ($document === null)
		{	$document = Http::isPageRequest() ? Http::url() : false;
		}
		if ($document !== false and $document !== '')
		{	$page->document = (string)$document;
			$context = $page->context;
			if ($page->tracker)
			{	$context['handoff'] = Handoff::request(null, isset($options['ip']) ? (string)$options['ip'] : null);
			}
			try
			{	$page->pending = $page->client->decideAsync($page->userId, $page->document, $context);
			}
			catch (PersonyzeException $e)
			{	// A bad key, with a transport that decided at once. This call is at the top of every
				// page and must not take one down: the error has reached on_failure, the page goes out
				// as it is, and `decisions()` throws it - as `decide()` would - where code asks.
				$page->pending = new PendingDecisions(fn() => throw $e);
			}
		}

		// Buffered without `inject` too: the decision has to be collected - and its session cookie
		// set - before the first byte goes out, whether or not the page asks for it.
		if ($page->pending and ($options['buffer'] ?? true) and !$late)
		{	ob_start([$page, 'handleOutput']);
			$page->level = ob_get_level();
			// From inside a shutdown function, so it runs after every other one the application
			// registered - one of them may still be writing the page. PHP itself would end the
			// buffer only after all of them, and after destructors, too late for `later()`.
			register_shutdown_function(fn() => register_shutdown_function(fn() => $page->close()));
		}
		self::$current = $page;
		return $page;
	}

	/**	The page this request started last, for templates that need its decision. **/
	public static function current(): ?self
	{	return self::$current;
	}

	/**	Who this page is for: your id, or the anonymous visitor's `VisitorId` - holding the id
		Personyze answered for it once the decision is in.
	 **/
	public function userId(): int|string|VisitorId
	{	return $this->userId;
	}

	/**	The client, keeping this visitor's session. **/
	public function client(): Client
	{	return $this->client;
	}

	/**	What the page was decided as, or null when no decision was asked. **/
	public function document(): ?string
	{	return $this->document;
	}

	/**	The page's decision - waiting for it the first time. Empty when none was asked, or the call
		failed; throws for a bad key, as `decide()` does.
	 **/
	public function decisions(): Decisions
	{	if (!$this->pending)
		{	return Decisions::none();
		}
		$decisions = $this->pending->wait();
		$this->rememberIdBits($decisions);
		return $decisions;
	}

	/**	Another decision point for this visitor - a widget with its own document. **/
	public function decide(string $document, array $context = []): Decisions
	{	return $this->client->decide($this->userId, $document, $context + $this->context);
	}

	public function reportExecuted(int $actionId): Decisions
	{	return $this->client->reportExecuted($this->userId, $actionId);
	}

	public function reportEngaged(int $actionId): Decisions
	{	return $this->client->reportEngaged($this->userId, $actionId);
	}

	public function reportClosed(int $actionId): Decisions
	{	return $this->client->reportClosed($this->userId, $actionId);
	}

	public function reportPurchase(string $productId, array $options = []): Decisions
	{	return $this->client->reportPurchase($this->userId, $productId, $options);
	}

	public function setProfile(array $fields): Decisions
	{	return $this->client->setProfile($this->userId, $fields);
	}

	public function track(array $commands): Decisions
	{	return $this->client->track($this->userId, $commands);
	}

	/**	Commands to send once the page is out. See `Client::later()`. **/
	public function later(array $commands): void
	{	$this->client->later($this->userId, $commands);
	}

	/**	What was placed where, and what was skipped and why - once the page is done. **/
	public function report(): ?array
	{	return $this->report;
	}

	/**	The page with the content in it, and the tag when `tracker` is on. What the output buffer
		does at the end of the request; call it yourself with `buffer => false`, on the body of a
		response your framework holds. Once per page: another call returns its argument as it is.

		Fails open: whatever goes wrong, the page as it was, and the failure to `on_failure`.
	 **/
	public function transform(string $html): string
	{	if ($this->transformed)
		{	return $html;
		}
		$this->transformed = true;
		try
		{	$decisions = $this->decisions();
		}
		catch (Throwable)
		{	// A bad key: on_failure has heard of it from the client already.
			return $html;
		}
		if (!$this->inject)
		{	return $html;
		}
		try
		{	$catalog = new ContentCatalog($this->client, $this->cache ??= self::defaultCache());
			$code = '';
			if ($this->tracker)
			{	try
				{	$code = $catalog->trackerCode();
				}
				catch (Throwable $e)
				{	// No tag to hand over to: the page gets plain injection, as without `tracker`.
					$this->client->notifyFailure($e, 'tracker');
				}
			}
			$units = [];
			$skipped = [];
			if (!$decisions->isEmpty())
			{	['units' => $units, 'skipped' => $skipped] = $catalog->units($decisions, $code !== '');
			}
			// Without a decision the page still gets the tag, which then logs and decides the page
			// itself, as on any tagged page.
			$handoff = $decisions->handoff();
			$head = $code === '' ? null : ($handoff ? Handoff::script($handoff) : '').$code;
			$result = Inject::page($html, $units, $code !== '', $head);
			$report = $result['report'];
			$report['skipped'] = array_merge($skipped, $report['skipped']);
			// With the tag, it reports each unit as it adopts it, with the viewed / delivered
			// distinction it makes for any action: reporting here too would count each twice.
			if ($code === '' and $report['injected'])
			{	$this->client->later($this->userId, array_map(fn($i) => ['action status', $i['actionId'], 'executed'], $report['injected']));
			}
			$this->report = $report;
			if ($this->onInject)
			{	try
				{	($this->onInject)($report, $this);
				}
				catch (Throwable)
				{	// A broken callback must not cost the page.
				}
			}
			return $result['html'];
		}
		catch (Throwable $e)
		{	$this->client->notifyFailure($e, 'inject');
			return $html;
		}
	}

	/**	Collect the decision without touching anything: for a response that turned out not to be a
		page - a redirect, JSON, a download - so the session it carries is still kept.
	 **/
	public function settle(): void
	{	$this->transformed = true;
		try
		{	$this->decisions();
		}
		catch (Throwable)
		{	// A bad key: on_failure has heard of it from the client already.
		}
	}

	/**	The output buffer's callback. Public only because `ob_start()` needs to call it. **/
	public function handleOutput(string $buffer, int $phase): string
	{	// `ob_clean()` discards what came since the last flush; what was flushed before is the
		// page's, held here.
		if (!($phase & PHP_OUTPUT_HANDLER_CLEAN))
		{	$this->buffer .= $buffer;
		}
		if (!($phase & PHP_OUTPUT_HANDLER_FINAL))
		{	return '';
		}
		$this->level = 0;
		$html = $this->buffer;
		$this->buffer = '';
		// Discarded - `ob_end_clean()`, as a download does on its way out - or not a page: nothing
		// is placed, and nothing reported executed that nobody saw.
		if (($phase & PHP_OUTPUT_HANDLER_CLEAN) or !self::isHtmlResponse())
		{	$this->settle();
			return $html;
		}
		$out = $this->transform($html);
		if ($out !== $html and !headers_sent())
		{	foreach (headers_list() as $header)
			{	if (stripos($header, 'Content-Length:') === 0)
				{	header('Content-Length: '.strlen($out));
				}
			}
			header_remove('ETag');
		}
		return $out;
	}

	/**	End the page's buffer now, if it is still open - and any buffer the application opened
		inside it and left open, whose content is part of the page.
	 **/
	public function close(): void
	{	if ($this->level == 0 or ob_get_level() < $this->level)
		{	$this->level = 0;
			return;
		}
		while (ob_get_level() > $this->level)
		{	if (!@ob_end_flush())
			{	break;
			}
		}
		if (ob_get_level() == $this->level)
		{	@ob_end_flush();
		}
	}

	/**	A 200 with an uncompressed UTF-8 `text/html` body - anything else goes through as it is. **/
	private static function isHtmlResponse(): bool
	{	$status = http_response_code();
		if ($status !== false and $status != 200)
		{	return false;
		}
		$type = 'text/html';
		foreach (headers_list() as $header)
		{	[$name, $value] = array_map('trim', explode(':', $header, 2) + [1 => '']);
			$name = strtolower($name);
			if ($name == 'content-type')
			{	$type = $value;
			}
			elseif ($name == 'content-encoding' and $value !== '' and strtolower($value) != 'identity')
			{	return false;
			}
		}
		if (!preg_match('~^text/html\b~i', $type))
		{	return false;
		}
		$charset = preg_match('/charset\s*=\s*"?([^";\s]+)/i', $type, $m) ? strtolower($m[1]) : 'utf-8';
		return $charset == 'utf-8' || $charset == 'utf8';
	}

	/**	The width to mint this page's new visitor at: what the account's last answer said, as the
		cache keeps it, else 32.

		Why the cache and not a cookie: PHP-FPM keeps nothing from one request to the next, and
		`id_bits` is the account's, not the visitor's - while the only browser a visitor is minted for
		is a new one, which has no cookies yet. The cache (APCu, shared by the pool) has it from the
		pool's first new visitor on, so the next ones are minted at 64 bits from the start where the
		account mints them: the `_pz_uid` set before the page goes out is final, rather than corrected
		when the decision is in - which a page that flushes early cannot do. Without it, every new
		visitor is minted at 32 bits, given a 64-bit id by the server, and adopted: correct, a step longer.
	 **/
	private function idBitsToMint(Client $client): int
	{	$this->cache ??= self::defaultCache();
		try
		{	$cached = $this->cache->get(self::idBitsKey($client));
		}
		catch (Throwable)
		{	$cached = null;
		}
		// As a number, whatever its type: a cache may hand back what it was given as text (Laravel's
		// Redis store does), and "64" compared as an int never matched - every new visitor minted at
		// 32, and the cache written again on each one's page (the independent review of P7).
		$cached = is_numeric($cached) ? (int)$cached : 0;
		$this->cachedIdBits = $cached == 32 || $cached == 64 ? $cached : 0;
		return $this->cachedIdBits == 64 ? 64 : 32;
	}

	/**	A page that minted a new visitor puts the width the answer said in the cache, when the cache
		had another. Pages of returning visitors leave it alone: no write, and no read, per page.
	 **/
	private function rememberIdBits(Decisions $decisions): void
	{	$bits = $decisions->idBits();
		if ($this->cachedIdBits === null or $bits === null or $bits === $this->cachedIdBits)
		{	return;
		}
		$this->cachedIdBits = $bits;
		try
		{	$this->cache->set(self::idBitsKey($this->client), $bits, self::ID_BITS_TTL);
		}
		catch (Throwable)
		{	// Only the next new visitor is minted at a guess again.
		}
	}

	private static function idBitsKey(Client $client): string
	{	return 'personyze:'.$client->fingerprint().':id_bits';
	}

	private static function defaultCache(): Cache
	{	return ApcuCache::available() ? new ApcuCache : new FileCache;
	}
}
