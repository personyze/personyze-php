<?php

namespace Personyze;

use Throwable;

/**	Server-side personalization and A/B testing.

	One endpoint does everything: you send what the user just did, and you get back what should
	happen next. See https://personyze.com/wiki/guide:server-side.

		$personyze = new Client('YOUR_API_KEY');
		$decisions = $personyze->decide(123456, 'urn:personyze:doc:checkout');
		if ($decisions->has(88))
		{	renderVariantB();
			$personyze->reportExecuted(123456, 88);
		}

	For a web page, `Page` does the rest: who the visitor is, their session cookie, the decision
	asked as the request arrives, the actions' content put into the page, and the Personyze tag.

	Who: `$userId` is your own id for the visitor (an int or a string, sent as `user_id`), or a
	`VisitorId` - Personyze's own, for a visitor you do not know (`Visitor::id()`), sent exactly at any
	width. This speaks protocol 2 of the endpoint (SPEC section 1), which tells the two apart.

	Reads fail open, writes fail loud. `decide()` never throws for a slow or broken network -- a
	personalization call must not take down the page it personalizes -- but a bad key or malformed
	input does throw, because that is a bug in the integration and hiding it means shipping
	defaults forever without noticing.

	Options (second constructor argument):

	  base_url             Default `https://app.personyze.com`. Must be https.
	  timeout_ms           Budget for the whole call, retries included. Default 1000.
	  retries              0 or 1. Default 1.
	  session_store        A `SessionStore`. Default `CookieSessionStore`.
	  on_failure           `function (Throwable $error, string $operation)`, called on every failure.
	  transport            A `Transport`. Default `CurlTransport`.
	  defaults             Fields merged into every request: `languages`, `time_zone`, `screen`, `os`, `platform`, `device_type`.
	  force_new_session    Start a new session on every call, whatever is stored. Default false, and normally leave it there: the flag is computed per request from the stored session's age.
	  raise_config_errors  Let 400/401 out of `decide()` and friends. Default true.
 **/
class Client
{	const VERSION = '1.2.1';

	/**	The version of `/rest/tracker-v1` this speaks: Personyze's visitor id as text beside your own
		id (`pz_visitor_id`, `user_id`), answered with the visitor and the width to mint at (SPEC 1).
	 **/
	const PROTOCOL = 2;

	/**	`/rest` is served on app.personyze.com, api.personyze.com, counter*.personyze.com and
		segment.personyze.com -- not on personyze.com or qa.personyze.com, which are the marketing
		site and answer 301/404.
	 **/
	const DEFAULT_BASE_URL = 'https://app.personyze.com';

	const DEFAULT_TIMEOUT_MS = 1000;

	/**	Below this, a retry has no chance of completing, so spending the round trip only delays the
		caller's default rendering.
	 **/
	const MIN_RETRY_MS = 100;

	const OPTIONS = ['base_url', 'timeout_ms', 'retries', 'session_store', 'on_failure', 'transport', 'defaults', 'force_new_session', 'raise_config_errors'];

	/**	What rendering an action needs from `GET /rest/actions` - the same request the Android SDK
		makes.
	 **/
	const ACTION_COLUMNS = ['id', 'content_type', 'content_param', 'content_begin', 'content_end', 'placeholders', 'placeholder_order'];

	const PLACEHOLDER_COLUMNS = ['id', 'name', 'html_id', 'units_count_max'];

	const PURCHASE_OPTIONS = ['action_id', 'quantity'];

	/**	API keys live here rather than on the instance.

		A private property would still be printed by `print_r()`, `var_export()`, `json_encode()` and
		every other routine that walks an object graph, and PHP offers no hook to redact those --
		`__debugInfo()` covers `var_dump()` and nothing else. Keeping the secret off the object
		entirely is the only way "never in any string representation" actually holds when somebody
		dumps a client into a log.

		@var array<int,string>
	 **/
	private static array $apiKeys = [];

	private static int $lastKeyId = 0;

	private int $keyId;

	private string $baseUrl;

	private int $timeoutMs;

	private int $retries;

	private SessionStore $sessionStore;

	private Transport $transport;

	/** @var callable|null */
	private $onFailure;

	private array $defaults;

	private bool $forceNewSession;

	private bool $raiseConfigErrors;

	/**	What a client and every clone of it (`withSessionStore()`) know of the account alike: `idBits`,
		the width it mints new visitor ids at as the last answer said (`id_bits`). An object, so that a
		clone's answer is the original's too - one account, one width.
	 **/
	private \stdClass $account;

	/**	Each new visitor's decision still in flight (`decideAsync()`), which every other call for that
		visitor waits for: its answer names the visitor and carries the session the others belong in.
		Sent at once, each went as a new visitor with no session (SPEC section 1; the independent
		review of P7). Shared by the clones, as `Page` makes one.

		@var \WeakMap<VisitorId, PendingDecisions>
	 **/
	private \WeakMap $inFlight;

	/**	Commands `later()` holds, per user: `[user id, commands]`.

		@var array<string, array{0: int|string|VisitorId, 1: array}>
	 **/
	private array $queued = [];

	private bool $flushScheduled = false;

	/**	`#[\SensitiveParameter]`: PHP records call arguments in every exception's trace unless
		`zend.exception_ignore_args` is on, and it is off by default and in php.ini-development. An
		exception thrown here - a misspelled option - would carry the key in `getTrace()`, which is
		what Sentry and other error trackers collect. `__toString()` was already safe; this is the
		rest. (PHP 8.1 ignores the attribute; there, only `zend.exception_ignore_args` helps.)
	 **/
	public function __construct(#[\SensitiveParameter] string $apiKey, array $options = [])
	{	if (array_key_exists('new_session', $options))
		{	// Not silently accepted under its old name: it used to mean "send new_session: true with
			// every request", which is what re-bucketed the visitor on every call. The flag is
			// computed now, and the only thing left to configure is forcing it.
			throw new PersonyzeException('Option "new_session" is gone: `new_session` is computed per request from the age of the stored session. Use "force_new_session" => true only if you really want a new session on every call, or drop the option');
		}
		$unknown = array_diff(array_keys($options), self::OPTIONS);
		if ($unknown)
		{	// Silently ignoring a misspelled option is how a caller ends up believing they set a
			// 200ms timeout for a year.
			throw new PersonyzeException('Unknown option: '.implode(', ', $unknown).'. Known options: '.implode(', ', self::OPTIONS));
		}

		$apiKey = trim($apiKey);
		if ($apiKey === '')
		{	throw new AuthException('API key is empty. Get one at https://personyze.com/wiki/rest:api-key');
		}

		$this->baseUrl = self::validateBaseUrl((string)($options['base_url'] ?? self::DEFAULT_BASE_URL));
		$this->timeoutMs = max(1, (int)($options['timeout_ms'] ?? self::DEFAULT_TIMEOUT_MS));
		// At most one retry, ever. The endpoint is not idempotent: a request carrying an `action
		// status` or a purchase may have been applied on the far side even when the answer never
		// came back, and a double-reported conversion is worse than a missing one.
		$this->retries = min(1, max(0, (int)($options['retries'] ?? 1)));
		$this->defaults = (array)($options['defaults'] ?? []);
		$this->forceNewSession = (bool)($options['force_new_session'] ?? false);
		$this->raiseConfigErrors = (bool)($options['raise_config_errors'] ?? true);

		$sessionStore = $options['session_store'] ?? new CookieSessionStore();
		if (!$sessionStore instanceof SessionStore)
		{	throw new PersonyzeException('Option "session_store" must implement '.SessionStore::class);
		}
		$this->sessionStore = $sessionStore;

		$transport = $options['transport'] ?? new CurlTransport();
		if (!$transport instanceof Transport)
		{	throw new PersonyzeException('Option "transport" must implement '.Transport::class);
		}
		$this->transport = $transport;

		$onFailure = $options['on_failure'] ?? null;
		if ($onFailure !== null and !is_callable($onFailure))
		{	throw new PersonyzeException('Option "on_failure" must be callable');
		}
		$this->onFailure = $onFailure;
		$this->account = (object)['idBits' => 32];
		$this->inFlight = new \WeakMap;

		$this->keyId = ++self::$lastKeyId;
		self::$apiKeys[$this->keyId] = $apiKey;
	}

	/**	Keys are held statically, so they have to be released by hand or a long-lived worker that
		builds a client per job accumulates every key it ever used.

		`isset()` because a client that never finished constructing has no key id, and a destructor
		is the last place that should raise.
	 **/
	public function __destruct()
	{	if (isset($this->keyId))
		{	unset(self::$apiKeys[$this->keyId]);
		}
	}

	public function __clone()
	{	$apiKey = self::$apiKeys[$this->keyId] ?? '';
		$this->keyId = ++self::$lastKeyId;
		self::$apiKeys[$this->keyId] = $apiKey;
		$this->queued = [];
		$this->flushScheduled = false;
	}

	/**	`var_dump()` of a client. The key is not among the properties to begin with; this just makes
		its absence obvious rather than looking like an oversight.
	 **/
	public function __debugInfo(): array
	{	return
		[	'base_url' => $this->baseUrl,
			'api_key' => '(hidden)',
			'timeout_ms' => $this->timeoutMs,
			'retries' => $this->retries,
			'session_store' => get_class($this->sessionStore),
			'transport' => get_class($this->transport),
		];
	}

	/**	The same client, keeping its sessions somewhere else - for one request's visitor, say. **/
	public function withSessionStore(SessionStore $store): static
	{	$client = clone $this;
		$client->sessionStore = $store;
		return $client;
	}

	/**	Ask what this user should see, and log the visit.

		Personyze will not execute the same action twice on the same "page", so this sends a
		`Navigate` with `$document` -- any text, which is what shows up in the dashboard. Without it
		you would log events and get no new actions back.

		Fails open: on a timeout, a connection error, a 5xx, a paused account or a session store
		that is down you get an empty result (`failed()` true) and your `on_failure` callback, not an
		exception. A 400 or 401 does throw.

		@param int|string|VisitorId $userId Who. Your own id for this user, stable and reproducible: sent as `user_id` and coerced to a 32-bit integer server-side, so a string is hashed and two strings can collide -- prefer an integer you control. Or a `VisitorId` for a visitor you do not know (`Visitor::id()`): Personyze's own id, sent exactly at any width, and given the id the answer names when that differs.
		@param string $document Document identifier, e.g. `urn:personyze:doc:checkout`.
		@param array $context Extra request fields (`languages`, `screen`, ...). `commands` here are executed before the `Navigate`, which is how you batch an event into the same round trip.
	 **/
	public function decide($userId, string $document, array $context = []): Decisions
	{	$commands = self::takeCommands($context);
		$commands[] = ['Navigate', $document];
		return $this->exchange('decide', $userId, $commands, $context);
	}

	/**	`decide()`, started now and collected later: the request goes out at once, the page renders
		while Personyze answers, and `wait()` returns what `decide()` would have.

			$pending = $personyze->decideAsync($userId, 'urn:personyze:doc:home');
			// ... build the page ...
			$decisions = $pending->wait();

		The budget (`timeout_ms`) counts from now. An answer that arrived while the page was being
		built is collected however long that took; an answer still missing when the budget is spent
		is given up on, as with `decide()`. With a transport that cannot send asynchronously the
		decision is made here, before returning.
	 **/
	public function decideAsync($userId, string $document, array $context = []): PendingDecisions
	{	$commands = self::takeCommands($context);
		$commands[] = ['Navigate', $document];
		$request = $this->request('decide', $userId, $commands, $context);
		if ($request instanceof Decisions)
		{	return PendingDecisions::done($request);
		}
		if (!$this->transport instanceof AsyncTransport)
		{	return PendingDecisions::done($this->complete('decide', $request, null, null, true));
		}
		$deadline = microtime(true) + $this->timeoutMs/1000;
		try
		{	$first = $this->transport->start('POST', $this->baseUrl.'/rest/tracker-v1', $this->headers(), $request['body'], $this->timeoutMs);
		}
		catch (TransportException $e)
		{	$first = new class($e) implements PendingResponse
			{	public function __construct(private TransportException $error)
				{
				}

				public function wait(): Response
				{	throw $this->error;
				}
			};
		}
		$pending = new PendingDecisions(fn() => $this->complete('decide', $request, $first, $deadline, true));
		if ($request['visitor'] !== null and $request['visitor']->isNew())
		{	$this->inFlight[$request['visitor']] = $pending;
		}
		return $pending;
	}

	/**	You rendered or applied the action. Send this every time.

		An action never reported `executed` looks like it never ran, and its A/B arm appears to have
		no traffic -- no denominator, nothing to score.
	 **/
	public function reportExecuted($userId, int $actionId, array $context = []): Decisions
	{	return $this->exchange('reportExecuted', $userId, [['action status', $actionId, 'executed']], $context);
	}

	/**	The user engaged with the action -- clicked it, did the thing.

		This drives the **Clicks** winner criterion and only that one. If your test is scored on
		Products purchased, this will not move it: report the purchase with its action instead,
		`reportPurchase($userId, 'SKU-1', ['action_id' => 88])`. A goal-event test needs whatever
		fires that goal in your account.
	 **/
	public function reportEngaged($userId, int $actionId, array $context = []): Decisions
	{	return $this->exchange('reportEngaged', $userId, [['action status', $actionId, 'target']], $context);
	}

	/**	The user dismissed the action - closed the banner, said no thanks. **/
	public function reportClosed($userId, int $actionId, array $context = []): Decisions
	{	return $this->exchange('reportClosed', $userId, [['action status', $actionId, 'close']], $context);
	}

	/**	A purchase, attributed to the action that led to it.

		`action_id` is what feeds the **Products purchased** winner criterion. Without it the purchase
		is still recorded, but the A/B test cannot credit it to an arm, so a test scored on purchases
		stays at zero.

		@param array $options `action_id`, `quantity`.
	 **/
	public function reportPurchase($userId, string $productId, array $options = [], array $context = []): Decisions
	{	$unknown = array_diff(array_keys($options), self::PURCHASE_OPTIONS);
		if ($unknown)
		{	throw new PersonyzeException('Unknown purchase option: '.implode(', ', $unknown).'. Known options: '.implode(', ', self::PURCHASE_OPTIONS));
		}
		$command = ['Product Purchased', $productId];
		if (isset($options['action_id']))
		{	array_push($command, 'action_id', (int)$options['action_id']);
		}
		if (isset($options['quantity']))
		{	$quantity = $options['quantity'];
			array_push($command, 'quantity', is_numeric($quantity) ? $quantity + 0 : (int)$quantity);
		}
		return $this->exchange('reportPurchase', $userId, [$command], $context);
	}

	/**	Write fields onto the user's profile: `['industry' => 'e-commerce', 'plan' => 'pro']`. **/
	public function setProfile($userId, array $fields, array $context = []): Decisions
	{	if (!$fields)
		{	return Decisions::none();
		}
		$command = ['User Profile'];
		foreach ($fields as $name => $value)
		{	array_push($command, (string)$name, $value);
		}
		return $this->exchange('setProfile', $userId, [$command], $context);
	}

	/**	Send arbitrary commands, without a `Navigate` -- so no new actions come back.

		The escape hatch. Product and article interactions, goal events, anything the typed helpers
		above do not cover:

			$personyze->track(123456, [['Product Viewed', 'SKU-1'], ['Product Added to cart', 'SKU-1']]);

		No commands, no request.

		@param array $commands List of commands, each an array like `['Product Viewed', 'SKU-1']`.
	 **/
	public function track($userId, array $commands, array $context = []): Decisions
	{	if (!$commands)
		{	return Decisions::none();
		}
		return $this->exchange('track', $userId, $commands, $context);
	}

	/**	Send these commands once the page is out, not now: a report is no reason to make the visitor
		wait for a round trip.

			$personyze->later($userId, [['action status', 88, 'executed']]);

		Everything queued for one user goes in one request, at the end of the request, after
		`fastcgi_finish_request()` (or LiteSpeed's) has handed the page to the browser - or whenever
		`flush()` is called. Fire and forget: a failure, a bad key included, reaches `on_failure`
		and nothing else, because by then nobody is left to throw to. Such a request never sets the
		session cookie - the response is gone - and needs none: it continues the session this
		request already holds.

		Under a server without a way to finish the request early (the built-in server, Apache's
		mod_php) the reports are still sent after the page is generated, but the browser waits for
		them.
	 **/
	public function later($userId, array $commands): void
	{	self::checkUserId($userId);
		if (!$commands)
		{	return;
		}
		// A VisitorId by the object, not its id: an answer in between may give it another.
		$key = $userId instanceof VisitorId ? 'v'.spl_object_id($userId) : 'u'.$userId;
		$this->queued[$key] ??= [$userId, []];
		array_push($this->queued[$key][1], ...array_values($commands));
		if (!$this->flushScheduled)
		{	$this->flushScheduled = true;
			// Registered from inside a shutdown function, so it runs after every other one the
			// application registered during the request - one of which may still be writing the page.
			register_shutdown_function(fn() => register_shutdown_function(fn() => $this->flushAfterResponse()));
		}
	}

	/**	Send what `later()` holds, now. For a long-running worker, which has no end of request. **/
	public function flush(): void
	{	$this->sendQueued(true);
	}

	/**	The verdict of one A/B test: which variation is ahead, by how much, how sure Personyze is,
		and -- when nothing is decided yet -- what is still missing, in `message`.

		`GET /rest/ab_test/where/condition_id=N`. Read-only, no session involved; reading it never
		promotes a winner. A campaign that is not a running A/B test is an error rather than an
		empty answer, so a typo'd id cannot read as "no winner yet".

		Unlike `decide()`, this throws on failure. It is a reporting call with nothing to fail open
		to -- an empty verdict on a dashboard is a lie, not a graceful degradation.

		@return array The decoded response. See https://personyze.com/wiki/rest:obj-ab_test.
	 **/
	public function verdict(int $conditionId): array
	{	return self::decode($this->send('GET', $this->baseUrl.'/rest/ab_test/where/condition_id='.$conditionId, null));
	}

	/**	Action content by id, as `GET /rest/actions` has it: the HTML (`content_begin`,
		`content_end` around the user's `data`), the placeholders it goes into, and its order among
		them. The same for every visitor, so cache it by `cache_version`. Throws on failure.

		@param int[] $ids
		@return array[]
	 **/
	public function actions(array $ids, array $columns = self::ACTION_COLUMNS): array
	{	return $this->rows('actions', $ids, $columns);
	}

	/**	Placeholder definitions by id: where on a page an action's content goes. Throws on failure.

		@param int[] $ids
		@return array[]
	 **/
	public function placeholders(array $ids, array $columns = self::PLACEHOLDER_COLUMNS): array
	{	return $this->rows('placeholders', $ids, $columns);
	}

	/**	The account's tracker snippet - the `<script>` a site pastes to install the Personyze tag. Not
		per visitor: cache it. Throws on failure.
	 **/
	public function trackerCode(): string
	{	return $this->send('GET', $this->baseUrl.'/rest/tracker_code', null)->body;
	}

	/**	The session store in use, for callers who persist the session id elsewhere too. **/
	public function sessionStore(): SessionStore
	{	return $this->sessionStore;
	}

	/**	The width the account mints new visitor ids at, as the last answer this client had said
		(`id_bits`): what to give `VisitorId::mint()` and `Visitor::id()`. 32 until an answer has said -
		never wrong for long, since the server mints a new 32-bit visitor again at 64 bits where the
		account does, and the answer's id replaces it.
	 **/
	public function idBits(): int
	{	return $this->account->idBits;
	}

	/**	A short name for this account and endpoint, safe to put in a cache key or a file name: it
		says which account a cached entry belongs to without being a way back to the key.
	 **/
	public function fingerprint(): string
	{	return substr(hash('sha256', 'personyze:'.$this->baseUrl.':'.(self::$apiKeys[$this->keyId] ?? '')), 0, 16);
	}

	/**	Hand a failure to `on_failure`. For the SDK's own helpers (`Page`), which absorb failures of
		their own and report them where this client reports its own.
	 **/
	public function notifyFailure(Throwable $error, string $operation): void
	{	$this->reportFailure($error, $operation);
	}

	/**	One round trip: load the session, send the commands, store the session that comes back. **/
	private function exchange(string $operation, $userId, array $commands, array $context, bool $saveSession = true): Decisions
	{	$request = $this->request($operation, $userId, $commands, $context);
		if ($request instanceof Decisions)
		{	return $request;
		}
		return $this->complete($operation, $request, null, null, $saveSession);
	}

	/**	The request for a round trip, or the failed `Decisions` when it cannot even be built.

		@return array{operation: string, key: string, body: string, visitor: ?VisitorId, sentVisitor: ?string, commands: array, navigate: bool}|Decisions
	 **/
	private function request(string $operation, $userId, array $commands, array $context): array|Decisions
	{	try
		{	self::checkUserId($userId);
		}
		catch (PersonyzeException $e)
		{	return $this->failed($e, $operation);
		}
		// A new visitor whose decision is in flight: its answer first, which may name it anew (the id
		// and the key) and carries the session this call belongs in. Its failure, if any, has reached
		// on_failure, and this call goes on as new.
		if ($userId instanceof VisitorId and $userId->isNew() and isset($this->inFlight[$userId]))
		{	$pending = $this->inFlight[$userId];
			unset($this->inFlight[$userId]);
			try
			{	$pending->wait();
			}
			catch (Throwable)
			{
			}
		}
		$key = (string)$userId;
		try
		{	$stored = $this->sessionStore->load($key);
		}
		catch (Throwable $e)
		{	// Redis is down. Going on without the session would start a new one and could put the
			// visitor in another A/B arm, so this request renders the default instead, as when
			// Personyze itself is unreachable.
			return $this->failed($e instanceof SessionStoreException ? $e : new SessionStoreException('The session store failed to load: '.$e->getMessage(), 0, $e), $operation);
		}
		/*	A session names its visitor (field 1), and the server takes the visitor from the session,
			not from `user_id` or `pz_visitor_id`. So a stored session of another visitor - a store
			keyed by something other than the user id, a browser that two users shared - would report
			this user's activity as that visitor's, in that visitor's A/B arm. Such a session is no
			session for this user: start a new one. Compared as the exact decimal, a 64-bit id too: a
			`VisitorId` as itself, your own id as the server coerces it. A session whose field 1 is
			no visitor id the server writes is another visitor's as well (`Session::belongsTo()`). */
		if ($stored !== null and !Session::belongsTo($stored, $userId instanceof VisitorId ? $userId->id() : Session::visitorOf($userId)))
		{	$stored = null;
		}
		$payload = $this->buildPayload($userId, $stored, $commands, $context);
		// Text that is not UTF-8 - a document named after a Latin-1 URL, a header passed through as
		// context - is replaced with U+FFFD rather than failing the call: it comes from the visitor,
		// and one visitor's odd byte must not cost them the page.
		$body = json_encode($payload, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
		if ($body === false)
		{	return $this->failed(new BadRequestException('Could not encode the request as JSON: '.json_last_error_msg()), $operation);
		}
		return
		[	'operation' => $operation,
			'key' => $key,
			'body' => $body,
			'visitor' => $userId instanceof VisitorId ? $userId : null,
			// The id this request names, as sent: the VisitorId itself may take another from the answer.
			'sentVisitor' => $userId instanceof VisitorId ? $userId->id() : null,
			'commands' => $commands,
			'navigate' => (bool)array_filter($commands, fn($c) => is_array($c) && strtolower((string)($c[0] ?? '')) == 'navigate'),
		];
	}

	/**	Send a prepared request - or collect the one already sent, `$first` - and turn the answer
		into `Decisions`, storing its session.
	 **/
	private function complete(string $operation, array $request, ?PendingResponse $first, ?float $deadline, bool $saveSession): Decisions
	{	try
		{	$response = $this->send('POST', $this->baseUrl.'/rest/tracker-v1', $request['body'], $first, $deadline);
			$decisions = new Decisions(self::decode($response));
		}
		catch (PersonyzeException $e)
		{	return $this->failed($e, $operation);
		}
		$idBits = $decisions->idBits();
		if ($idBits !== null)
		{	$this->account->idBits = $idBits;
		}
		$key = $request['key'];
		/*	The answer's visitor, adopted in the same step as the session it came with (SPEC section
			1): the server minted a new visitor again at 64 bits, or did not take the id sent, and the
			session is that visitor's - field 1 - so it is saved under the new id. Kept apart, the next
			request would send the old id beside the new session: the session thrown away as another
			visitor's, the id refused again, every request a new visitor. Not after the page is out
			(`later()`): neither the id's cookie nor the session's can be set any more, and the request
			continued the session this one already holds. */
		$visitor = $request['visitor'] ?? null;
		$answered = $decisions->visitorId();
		if ($visitor !== null and $answered !== null and $saveSession)
		{	try
			{	$visitor->answered($answered);
			}
			catch (Throwable $e)
			{	// Adopted all the same; only keeping it failed - a cookie after the page started going out.
				$this->reportFailure($e instanceof SessionStoreException ? $e : new SessionStoreException('Keeping the visitor id failed: '.$e->getMessage(), 0, $e), $operation);
			}
			$key = $visitor->id();
		}
		$sessionId = $decisions->sessionId();
		if ($sessionId !== null and $saveSession)
		{	try
			{	$this->sessionStore->save($key, $sessionId);
			}
			catch (Throwable $e)
			{	// The answer is good; only the next request loses the session.
				$this->reportFailure($e instanceof SessionStoreException ? $e : new SessionStoreException('The session store failed to save: '.$e->getMessage(), 0, $e), $operation);
			}
		}
		/*	SPEC section 1, "Events of a replaced visitor are not logged": a request with no Navigate
			whose visitor the server replaced - the answer names another id, and no session - logged
			nothing, its events being the other visitor's and the new one having no page view for them.
			The answer is a 200 all the same, so these are its two signs; counted as sent, a report or a
			purchase made before a new visitor's first decision was lost without a word. */
		$named = VisitorId::canonical($decisions->raw()['pz_visitor_id'] ?? null);
		if ($request['sentVisitor'] !== null and !$request['navigate'] and $named !== null and $named !== $request['sentVisitor'] and $sessionId === null)
		{	$error = new EventsNotLoggedException('Personyze did not log '.count($request['commands']).' command(s) ('.implode(', ', array_unique(array_map(fn($c) => is_array($c) ? (string)($c[0] ?? '') : '', $request['commands']))).'): the visitor '.$request['sentVisitor'].' was replaced by '.$named.', who has no page view for them yet. Send them with or after a Navigate (decide()), not before');
			$this->reportFailure($error, $operation);
			return Decisions::fromFailure($error);
		}
		return $decisions;
	}

	/**	An absorbed failure as `Decisions`, or - for a bad key or malformed input, unless the
		caller opted out - the exception itself.
	 **/
	private function failed(PersonyzeException $error, string $operation): Decisions
	{	$this->reportFailure($error, $operation);
		// Unreachable, slow, broken, paused, or the session store is down: render your default.
		// Anything else is a bug in the integration, not a transient condition.
		if ($this->raiseConfigErrors and !$error instanceof TransportException and !$error instanceof SessionStoreException)
		{	throw $error;
		}
		return Decisions::fromFailure($error);
	}

	private function buildPayload($userId, ?string $sessionId, array $commands, array $context): array
	{	$extra = array_merge($this->defaults, $context);
		// These are ours to fill in; everything else the caller passes goes on the wire under the name
		// they gave it, because this library must not invent or rename fields.
		unset($extra['protocol'], $extra['user_id'], $extra['pz_visitor_id'], $extra['pz_visitor_new'], $extra['session_id'], $extra['commands']);

		/*	Protocol 2 (SPEC section 1). Version 1 had one field for two ids: `user_id` was your own
			id for the visitor and this SDK's anonymous one, both coerced to 32 bits server-side - so
			a 64-bit visitor's text became a CRC-32, somebody else. Personyze's own id now goes as
			`pz_visitor_id`, a string at any width, with `pz_visitor_new` while it was minted here and
			no answer has named it; your own goes as `user_id`, keyed as it always was. Never both:
			the server refuses that (400). */
		$payload = ['protocol' => self::PROTOCOL];
		if ($userId instanceof VisitorId)
		{	$payload['pz_visitor_id'] = $userId->id();
			if ($userId->isNew())
			{	$payload['pz_visitor_new'] = true;
			}
		}
		else
		{	$payload['user_id'] = $userId;
		}
		$payload['session_id'] = $sessionId;
		$payload = array_merge($payload, $extra);
		/*	Computed per request, never hard-coded true.

			Alongside a *valid* session, `new_session: true` does not mean "recover if stale". It
			means start a new session, and the server obeys: it zeroes the session start time and
			increments the session counter. A client that sends it every time therefore opens a new
			session on every request -- which re-buckets the visitor in any A/B test rotating per
			session, makes bounce rate 100% because every session holds one page view, and breaks
			session-scoped targeting and frequency capping. None of it shows up as an error; every
			call still returns plausible decisions.

			Omitting it is no good either: a stale or corrupt session id then answers `400 Invalid
			session_id` and the visitor is stuck there.

			So decide here, from the session's own start time, the way the Android and iOS SDKs
			already do. A caller can still override it per call by putting `new_session` in the
			context, and `force_new_session` forces it for the life of the client. */
		if (!array_key_exists('new_session', $payload))
		{	$payload['new_session'] = $this->forceNewSession || Session::isExpired($sessionId);
		}
		$payload['commands'] = array_values($commands);
		return $payload;
	}

	/**	Send, classify, and retry at most once. `$first`: the first attempt, already on its way. **/
	private function send(string $method, string $url, ?string $body, ?PendingResponse $first = null, ?float $deadline = null): Response
	{	/*	One budget for the whole call, retry included: a caller who asks for 1000ms gets an answer
			or a failure inside 1000ms, however many attempts fit. A per-attempt timeout would make the
			worst case `timeout * (1 + retries)`, which is the open-ended wait this rule exists to
			prevent -- and this call sits in the path of a page render.

			So a genuine timeout is not retried in practice: it spent the budget. Only failures that
			come back fast -- connection refused, an immediate 5xx -- get a second attempt. That is
			intended. Retrying a call that already took a second is how a slow page becomes a broken
			one. */
		$deadline ??= microtime(true) + $this->timeoutMs / 1000;

		for ($attempt = 0; ; $attempt++)
		{	try
			{	if ($attempt == 0 and $first)
				{	$response = $first->wait();
				}
				else
				{	$remainingMs = (int)round(($deadline - microtime(true)) * 1000);
					$response = $this->transport->send($method, $url, $this->headers(), $body, min($this->timeoutMs, max(1, $remainingMs)));
				}
				return self::checkStatus($response);
			}
			catch (TransportException $e)
			{	// Timeout, connection error, 5xx, 429 -- the only ones that reach here: AuthException
				// and BadRequestException are not TransportExceptions and leave this loop unretried,
				// by construction rather than by a status check. A paused account answers the retry
				// as it answered the first attempt.
				if ($attempt >= $this->retries or !$e->isRetryable())
				{	throw $e;
				}
				if ((int)round(($deadline - microtime(true)) * 1000) < self::MIN_RETRY_MS)
				{	throw $e;
				}
			}
		}
	}

	/**	`GET /rest/<object>/columns/.../where/id:...`. **/
	private function rows(string $object, array $ids, array $columns): array
	{	$ids = array_values(array_unique(array_map('intval', $ids)));
		if (!$ids)
		{	return [];
		}
		$rows = self::decode($this->send('GET', $this->baseUrl.'/rest/'.$object.'/columns/'.implode(',', $columns).'/where/id:'.implode(',', $ids), null));
		return array_values(array_filter($rows, 'is_array'));
	}

	private static function checkStatus(Response $response): Response
	{	$status = $response->status;
		if ($status >= 200 and $status < 300)
		{	return $response;
		}
		// Error bodies are plain text, not JSON. Do not try to parse them.
		$text = trim($response->body);
		if ($status >= 300 and $status < 400)
		{	// Redirects are not followed -- that would replay the API key onto whatever answered. A
			// redirect off /rest means the base URL points at the marketing site (personyze.com,
			// qa.personyze.com) instead of an API host, which no retry fixes.
			throw new BadRequestException('Personyze answered HTTP '.$status.' (a redirect). Check "base_url": /rest is served on app.personyze.com, api.personyze.com, counter*.personyze.com and segment.personyze.com, not on personyze.com');
		}
		if ($status == 401)
		{	throw new AuthException('Personyze rejected the API key (HTTP 401)'.($text === '' ? '' : ': '.$text));
		}
		if ($status == TransportException::STATUS_PAUSED)
		{	// Tracking is paused on the account: nothing the integration did, and nothing a retry
			// changes. Fail open.
			throw TransportException::fromStatus($status, $text);
		}
		if ($status >= 400 and $status < 500)
		{	throw new BadRequestException('Personyze answered HTTP '.$status.($text === '' ? '' : ': '.$text));
		}
		throw TransportException::fromStatus($status, $text);
	}

	private static function decode(Response $response): array
	{	$decoded = json_decode($response->body, true);
		if (!is_array($decoded))
		{	// A 200 that is not the document we were promised -- a captive portal, a proxy error
			// page, a truncated body. Same outcome as no answer at all, so callers fail open.
			throw TransportException::fromBody('Personyze answered HTTP '.$response->status.' with a body that is not JSON');
		}
		return $decoded;
	}

	private function headers(): array
	{	// HTTP Basic, username the literal `api`, password the key. Bearer also works for 40-hex
		// keys, but Basic is what the docs say and what every other integration uses.
		return
		[	'Authorization: Basic '.base64_encode('api:'.(self::$apiKeys[$this->keyId] ?? '')),
			'Content-Type: application/json',
			'Accept: application/json',
			'User-Agent: personyze-php/'.self::VERSION,
		];
	}

	private function reportFailure(Throwable $error, string $operation): void
	{	if ($this->onFailure === null)
		{	return;
		}
		// A broken logger must not become a broken checkout, which is the whole point of the
		// callback existing instead of this library writing to error_log() on its own.
		try
		{	($this->onFailure)($error, $operation);
		}
		catch (Throwable)
		{
		}
	}

	/**	At the very end of the request: hand the page to the browser, then send what `later()`
		holds. The response is gone by then, so no session is saved - and none needs to be.
	 **/
	private function flushAfterResponse(): void
	{	if (!$this->queued)
		{	return;
		}
		if (PHP_SAPI !== 'cli')
		{	if (function_exists('fastcgi_finish_request'))
			{	fastcgi_finish_request();
			}
			elseif (function_exists('litespeed_finish_request'))
			{	// By name: LiteSpeed's SAPI defines it, nothing else does.
				call_user_func('litespeed_finish_request');
			}
		}
		$this->sendQueued(false);
	}

	private function sendQueued(bool $saveSession): void
	{	$queued = $this->queued;
		$this->queued = [];
		// Anything queued from here on - by `Page` ending its buffer in a shutdown function that
		// runs after this one, say - schedules a flush of its own.
		$this->flushScheduled = false;
		foreach ($queued as [$userId, $commands])
		{	try
			{	$this->exchange('later', $userId, $commands, [], $saveSession);
			}
			catch (Throwable)
			{	// Already handed to on_failure. Nobody is left to throw to.
			}
		}
	}

	/**	The visitor must be somebody - your id, or a `VisitorId`. Left empty, the server mints a
		visitor of its own per request, and a session store keyed by the user id then holds one
		session for every guest: they become one visitor.
	 **/
	private static function checkUserId($userId): void
	{	if (!$userId instanceof VisitorId and !is_int($userId) and !(is_string($userId) and trim($userId) !== ''))
		{	throw new BadRequestException('user_id must be a non-empty string, an integer or a Personyze\VisitorId (got '.get_debug_type($userId).($userId === '' ? ' ""' : '').'). For a visitor you do not know, use Personyze\Visitor::id() or Personyze\Page');
		}
	}

	private static function takeCommands(array &$context): array
	{	$commands = $context['commands'] ?? [];
		unset($context['commands']);
		if (!is_array($commands))
		{	throw new BadRequestException('"commands" in the context must be an array of commands');
		}
		return array_values($commands);
	}

	/**	Refuse plain HTTP before the key ever reaches a socket.

		The key carries account-wide read/write. A misconfigured `http://` base URL would put it in
		cleartext on the wire, and there is no recovering a leaked secret, so this is a
		construction-time error rather than a request-time one.
	 **/
	private static function validateBaseUrl(string $baseUrl): string
	{	$baseUrl = rtrim(trim($baseUrl), '/');
		$scheme = strtolower((string)parse_url($baseUrl, PHP_URL_SCHEME));
		if ($scheme === 'http')
		{	throw new PersonyzeException('Refusing to send the API key over plain HTTP. Use https:// in "base_url" (got "'.$baseUrl.'")');
		}
		if ($scheme !== 'https' or parse_url($baseUrl, PHP_URL_HOST) === null)
		{	throw new PersonyzeException('Option "base_url" must be an absolute https:// URL (got "'.$baseUrl.'")');
		}
		return $baseUrl;
	}
}
