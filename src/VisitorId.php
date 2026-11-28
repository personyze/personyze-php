<?php

namespace Personyze;

/**	Personyze's own id for a visitor you do not know by an id of yours - a guest - sent as
	`pz_visitor_id` (protocol 2, SPEC section 1). Your own id for a visitor (a login) stays what it
	always was, an int or a string sent as `user_id`; this is the other kind, and the type says which
	is which.

		$visitor = Personyze\Visitor::id($currentUser?->id);   // your id, or a VisitorId
		$decisions = $personyze->decide($visitor, 'urn:personyze:doc:home');

	Why a type of its own: version 1 of the endpoint had one field for both, `user_id`, coerced to 32
	bits - and Personyze's ids are 64 bits on an account that mints them, whose text became a CRC-32,
	somebody else. A tag visitor handed to this SDK was split in two (2026-11). So this one is sent as
	text, exactly, at any width, and your own ids are keyed as they always were.

	The id is the canonical decimal of a signed 64-bit integer - no `+`, no leading zeros, never 0 or
	-2^63 - held as a string: never through a float, and never through `(int)`, which saturates at
	`PHP_INT_MAX` instead of failing, to somebody else's id.

	The object follows the visitor. When an answer names another id for it - the server gave a new
	32-bit one a 64-bit id, or the account does not take the one sent - `Client` gives it the answer's
	id before saving the session that came with it, and `onChange()` puts the new one where the old one
	was kept (`Visitor::id()` and `Page` rewrite the `_pz_uid` cookie). Kept apart, the next request
	would send the old id beside the new session: the session is thrown away as another visitor's, the
	server refuses the id again, and every request becomes a new visitor.
 **/
final class VisitorId implements \Stringable, \JsonSerializable
{	/**	The largest id, as text: ids are compared as their digits, never as numbers. **/
	const MAX = '9223372036854775807';

	private string $id;

	private bool $new;

	/** @var callable|null */
	private $onChange = null;

	private function __construct(string $id, bool $new)
	{	$this->id = $id;
		$this->new = $new;
	}

	/**	A new visitor's id, minted here (SPEC section 3), and sent with `pz_visitor_new` until an
		answer names it.

		`$bits` is the width the account mints at, as the last answer said (`Client::idBits()`): 32
		when none has, which is never wrong for long - where the account mints 64-bit ids the server
		gives a new 32-bit visitor one, and the answer's id replaces this one. 32 bits: a random integer
		in 500,000,000..2^31-1, as this SDK always minted (`Visitor::ANONYMOUS_MIN`). 64 bits: 8 bytes
		from the CSPRNG as a signed big-endian integer, drawn again until they fall where only visitors
		are minted (`fromBytes()`).

		@param (callable(int): string)|null $randomBytes For tests. Default `random_bytes()`.
	 **/
	public static function mint(int $bits = 32, ?callable $randomBytes = null): self
	{	if ($bits == 64)
		{	$randomBytes ??= random_bytes(...);
			while (true)
			{	$id = self::fromBytes($randomBytes(8));
				if ($id !== null)
				{	return new self($id, true);
				}
			}
		}
		return new self((string)random_int(Visitor::ANONYMOUS_MIN, Visitor::ANONYMOUS_MAX), true);
	}

	/**	An id read back from where it was kept - the `_pz_uid` cookie, the tag's cookie, your own
		storage - or null when `$id` is not one (`canonical()`).

		`$new`: kept new beside it, because no answer has named it yet (SPEC section 1, "New survives
		a first call that got no answer") - `Visitor` keeps it in the `_pz_new` cookie. An id an answer
		has named is not new.
	 **/
	public static function from(int|string $id, bool $new = false): ?self
	{	$canonical = self::canonical($id);
		return $canonical === null ? null : new self($canonical, $new);
	}

	/**	The canonical decimal of a visitor id, or null when `$id` is not one.

		Up to 19 digits and a minus, leading zeros tolerated (the forms this SDK read before), within
		signed 64 bits; never 0, which is nobody, nor -2^63, which nothing mints. Visitor ids are
		compared as this text (SPEC section 1): two spellings of one id are one visitor. An int is read
		as its text, so -2^31 - `PHP_INT_MIN` on a 32-bit PHP - is an id there too.
	 **/
	public static function canonical(mixed $id): ?string
	{	if (is_int($id))
		{	$id = (string)$id;
		}
		if (!is_string($id) or !preg_match('/^(-?)0*([1-9]\d{0,18})$/D', $id, $m))
		{	return null;
		}
		return strlen($m[2]) < 19 || strcmp($m[2], self::MAX) <= 0 ? $m[1].$m[2] : null;
	}

	/**	The id 8 bytes make, read as a signed big-endian 64-bit integer - or null when it falls where
		nothing mints a visitor, and a mint draws again: [-2^31, 2^62), the server's own ids and the
		old 32-bit band, and -2^63. So a 64-bit visitor is in [-2^63+1, -2^31) or [2^62, 2^63-1].

		The server's `userIdFromBytes` (app-service mod_user_id), line for line and checked against its
		vectors: the bytes judged as bytes, and the decimal made from four 16-bit limbs - no integer
		wider than 31 bits on the way, so a 32-bit PHP mints 64-bit ids too.
	 **/
	public static function fromBytes(string $bytes): ?string
	{	if (strlen($bytes) != 8)
		{	throw new \ValueError('8 bytes expected, not '.strlen($bytes));
		}
		$b = array_values(unpack('C8', $bytes));
		$negative = $b[0] >= 0x80;
		if ($b[0] < 0x40 or $negative and $b[0] == 0xFF and $b[1] == 0xFF and $b[2] == 0xFF and $b[3] == 0xFF and $b[4] >= 0x80)
		{	return null;
		}
		if ($b[0] == 0x80 and !($b[1] | $b[2] | $b[3] | $b[4] | $b[5] | $b[6] | $b[7]))
		{	return null;
		}
		// Four 16-bit limbs, most significant first; a negative value becomes its magnitude.
		$limbs = [$b[0] << 8 | $b[1], $b[2] << 8 | $b[3], $b[4] << 8 | $b[5], $b[6] << 8 | $b[7]];
		if ($negative)
		{	$carry = 1;
			for ($i = 3; $i >= 0; $i--)
			{	$v = (~$limbs[$i] & 0xFFFF) + $carry;
				$limbs[$i] = $v & 0xFFFF;
				$carry = $v >> 16;
			}
		}
		$text = '';
		while ($limbs[0] | $limbs[1] | $limbs[2] | $limbs[3])
		{	$rem = 0;
			for ($i = 0; $i < 4; $i++)
			{	$cur = $rem * 0x10000 + $limbs[$i];
				$limbs[$i] = intdiv($cur, 10000);
				$rem = $cur % 10000;
			}
			$text = str_pad((string)$rem, 4, '0', STR_PAD_LEFT).$text;
		}
		return ($negative ? '-' : '').ltrim($text, '0');
	}

	/**	The id, as its canonical decimal. **/
	public function id(): string
	{	return $this->id;
	}

	/**	Whether this SDK minted the id and no answer has named it yet - what `pz_visitor_new` says,
		letting the server mint it again at the width the account mints (SPEC section 1).

		Never inferred: an id read back from a cookie is not new, whatever its session suggests - a
		returning visitor whose session was lost would be taken for a new one.
	 **/
	public function isNew(): bool
	{	return $this->new;
	}

	/**	What to do when an answer changes what is kept of this visitor - another id, or the id no
		longer new: `$keep(VisitorId $visitor, string $previous)`, called once this object holds the
		answer's id and state, and before the session that came with it is saved. Put them where the
		old ones were kept. One callback; another call replaces it, null removes it.
	 **/
	public function onChange(?callable $keep): static
	{	$this->onChange = $keep;
		return $this;
	}

	/**	An answer named `$id` for this visitor: it is not new any more, and when the id differs it is
		this visitor's from now on (`onChange()`). For `Client`, which saves the session that came
		with it right after - under the new id.

		@internal
		@return bool Whether the id changed.
	 **/
	public function answered(string $id): bool
	{	$canonical = self::canonical($id);
		if ($canonical === null or ($canonical === $this->id and !$this->new))
		{	return false;
		}
		$previous = $this->id;
		$this->id = $canonical;
		$this->new = false;
		if ($this->onChange)
		{	($this->onChange)($this, $previous);
		}
		return $canonical !== $previous;
	}

	public function __toString(): string
	{	return $this->id;
	}

	/**	A string in JSON, always: a JSON number is a double to most readers, exact only to 2^53. **/
	public function jsonSerialize(): string
	{	return $this->id;
	}

	/**	Without the callback, which is where the id was kept in this request - and a closure, which
		PHP refuses to serialize: a `VisitorId` put in a framework session must not take it down.
	 **/
	public function __serialize(): array
	{	return ['id' => $this->id, 'new' => $this->new];
	}

	public function __unserialize(array $data): void
	{	$this->id = self::canonical($data['id'] ?? null) ?? throw new \UnexpectedValueException('Not a visitor id');
		$this->new = (bool)($data['new'] ?? false);
	}
}
