<?php

namespace Personyze;

use Throwable;

/**	A decision asked for and not yet collected: what `Client::decideAsync()` returns.

	`wait()` answers as `decide()` would have - empty on an outage, an exception for a bad key or
	a malformed request - and answers the same thing however many times it is called.
 **/
final class PendingDecisions
{	/** @var (callable(): Decisions)|null */
	private $resolve;

	private ?Decisions $decisions = null;

	private ?Throwable $error = null;

	/**	@param callable(): Decisions $resolve Collects the answer; called once. **/
	public function __construct(callable $resolve)
	{	$this->resolve = $resolve;
	}

	public static function done(Decisions $decisions): self
	{	$pending = new self(fn() => $decisions);
		$pending->wait();
		return $pending;
	}

	public function wait(): Decisions
	{	if ($this->resolve)
		{	$resolve = $this->resolve;
			$this->resolve = null;
			try
			{	$this->decisions = $resolve();
			}
			catch (Throwable $e)
			{	$this->error = $e;
			}
		}
		if ($this->error)
		{	throw $this->error;
		}
		return $this->decisions;
	}

	/**	Whether `wait()` has run, so it would not block. **/
	public function isSettled(): bool
	{	return $this->resolve === null;
	}
}
