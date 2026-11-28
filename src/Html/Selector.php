<?php

namespace Personyze\Html;

/**	A CSS selector, compiled, and matched against a parsed page.

	The subset placeholders are written in: selector lists; type, `*`, `#id`, `.class` and
	attribute selectors (`[a]`, `=`, `~=`, `^=`, `$=`, `*=`, `|=`, with the `i` and `s` flags);
	the descendant, `>`, `+` and `~` combinators; and the structural pseudo-classes
	`:first-child`, `:last-child`, `:only-child`, `:nth-child()`, `:nth-last-child()`,
	`:first-of-type`, `:last-of-type`, `:only-of-type`, `:nth-of-type()`, `:nth-last-of-type()`,
	`:empty`, `:root` and `:not()`.

	Anything else throws `SelectorException`: a pseudo-class that depends on a live page
	(`:hover`, `:checked`), a pseudo-element, a namespace, and the Personyze tag's own extensions
	(`:limit(n)`, `:text_child_contains()`, `axis::tag`). Those decide where content goes in the
	browser; matched approximately here they would put it somewhere else, and an action in the
	wrong element is worse than one left for the tag to place.

	Two leniencies, both unambiguous: an id written with a leading digit (`#123`), and an unquoted
	attribute value that is not an identifier (`[data-n=1]`). A browser's `querySelector()` refuses
	both, but they can only ever mean one thing.

	Matching follows HTML documents in standards mode: type selectors and attribute names ignore
	case; ids, classes and attribute values do not - except the values of the attributes HTML
	lists as case-insensitive (`type`, `lang`, `dir` ...) on HTML elements.
 **/
final class Selector
{	private const PSEUDO_CLASSES =
	[	'first-child' => 1, 'last-child' => 1, 'only-child' => 1, 'first-of-type' => 1, 'last-of-type' => 1,
		'only-of-type' => 1, 'empty' => 1, 'root' => 1,
	];

	private const NTH = ['nth-child' => 1, 'nth-last-child' => 1, 'nth-of-type' => 1, 'nth-last-of-type' => 1];

	/**	Attributes whose values an HTML document compares ignoring ASCII case, unless the selector
		says `s` (the HTML spec, "case-sensitivity of selectors").
	 **/
	private const CASE_INSENSITIVE_VALUES =
	[	'accept' => 1, 'accept-charset' => 1, 'align' => 1, 'alink' => 1, 'axis' => 1, 'bgcolor' => 1, 'charset' => 1,
		'checked' => 1, 'clear' => 1, 'codetype' => 1, 'color' => 1, 'compact' => 1, 'declare' => 1, 'defer' => 1,
		'dir' => 1, 'direction' => 1, 'disabled' => 1, 'enctype' => 1, 'face' => 1, 'frame' => 1, 'hreflang' => 1,
		'http-equiv' => 1, 'lang' => 1, 'language' => 1, 'link' => 1, 'media' => 1, 'method' => 1, 'multiple' => 1,
		'nohref' => 1, 'noresize' => 1, 'noshade' => 1, 'nowrap' => 1, 'readonly' => 1, 'rel' => 1, 'rev' => 1,
		'rules' => 1, 'scope' => 1, 'scrolling' => 1, 'selected' => 1, 'shape' => 1, 'target' => 1, 'text' => 1,
		'type' => 1, 'valign' => 1, 'valuetype' => 1, 'vlink' => 1,
	];

	private const NAME_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-';

	private const HEX = '0123456789abcdefABCDEF';

	private const WHITESPACE = " \t\n\r\f";

	private const MAX_CACHED = 200;

	/** @var array<string, self> */
	private static array $cache = [];

	/**	Complex selectors, each its compounds left to right and the combinators between them.

		@var array<int, array{compounds: array<int, array<int, array>>, combinators: string[]}>
	 **/
	private array $list;

	/** @var string[]|null See `ids()`. */
	private ?array $ids = [];

	private string $source;

	private int $pos = 0;

	private int $length;

	private function __construct(string $source)
	{	$this->source = $source;
		$this->length = strlen($source);
		$this->list = $this->parseList(false);
		foreach ($this->list as $complex)
		{	$id = null;
			foreach ($complex['compounds'][count($complex['compounds']) - 1] as $test)
			{	if ($test[0] == 'id')
				{	$id = $test[1];
				}
			}
			if ($id === null)
			{	$this->ids = null;
				break;
			}
			$this->ids[] = $id;
		}
	}

	/**	The ids an element must have one of to match, when every selector of the list names one in
		its last compound - `#hero`, `main #hero.big` - or null when an element without one could
		match. Lets a page look at a handful of elements rather than all of them.

		@return string[]|null
	 **/
	public function ids(): ?array
	{	return $this->ids;
	}

	/**	The selector compiled, from a small cache: a page asks for the same few placeholders again
		and again.

		@throws SelectorException
	 **/
	public static function compile(string $selector): self
	{	$compiled = self::$cache[$selector] ?? null;
		if ($compiled === null)
		{	$compiled = new self($selector);
			if (count(self::$cache) >= self::MAX_CACHED)
			{	array_shift(self::$cache);
			}
			self::$cache[$selector] = $compiled;
		}
		return $compiled;
	}

	/**	@param Element[] $roots The document's top-level elements: the siblings of an element with no parent. **/
	public function matches(Element $element, array $roots): bool
	{	return self::matchList($this->list, $element, $roots);
	}

	private static function matchList(array $list, Element $element, array $roots): bool
	{	foreach ($list as $complex)
		{	if (self::matchComplex($complex, count($complex['compounds']) - 1, $element, $roots))
			{	return true;
			}
		}
		return false;
	}

	/**	Right to left: the last compound against the element, then each combinator walked back. **/
	private static function matchComplex(array $complex, int $i, Element $element, array $roots): bool
	{	if (!self::matchCompound($complex['compounds'][$i], $element, $roots))
		{	return false;
		}
		if ($i == 0)
		{	return true;
		}
		switch ($complex['combinators'][$i - 1])
		{	case '>':
			{	return $element->parent !== null && self::matchComplex($complex, $i - 1, $element->parent, $roots);
			}
			case ' ':
			{	for ($ancestor = $element->parent; $ancestor !== null; $ancestor = $ancestor->parent)
				{	if (self::matchComplex($complex, $i - 1, $ancestor, $roots))
					{	return true;
					}
				}
				return false;
			}
			case '+':
			{	$siblings = self::siblings($element, $roots);
				return $element->index > 0 && self::matchComplex($complex, $i - 1, $siblings[$element->index - 1], $roots);
			}
		}
		// ~
		$siblings = self::siblings($element, $roots);
		for ($j = $element->index - 1; $j >= 0; $j--)
		{	if (self::matchComplex($complex, $i - 1, $siblings[$j], $roots))
			{	return true;
			}
		}
		return false;
	}

	/** @return Element[] */
	private static function siblings(Element $element, array $roots): array
	{	return $element->parent !== null ? $element->parent->children : $roots;
	}

	private static function matchCompound(array $tests, Element $element, array $roots): bool
	{	foreach ($tests as $test)
		{	switch ($test[0])
			{	case 'type':
				{	if ($element->tagName !== $test[1])
					{	return false;
					}
					break;
				}
				case 'id':
				{	if (($element->attributes['id'] ?? null) !== $test[1])
					{	return false;
					}
					break;
				}
				case 'class':
				{	if (!in_array($test[1], $element->classes(), true))
					{	return false;
					}
					break;
				}
				case 'attr':
				{	if (!self::matchAttribute($test, $element))
					{	return false;
					}
					break;
				}
				case 'not':
				{	if (self::matchList($test[1], $element, $roots))
					{	return false;
					}
					break;
				}
				case 'nth':
				{	[, $name, $a, $b] = $test;
					if (!self::nthMatches($a, $b, self::position($name, $element, $roots)))
					{	return false;
					}
					break;
				}
				case 'pseudo':
				{	if (!self::matchPseudo($test[1], $element, $roots))
					{	return false;
					}
					break;
				}
			}
		}
		return true;
	}

	private static function matchAttribute(array $test, Element $element): bool
	{	[, $name, $operator, $expected, $flag] = $test;
		$value = $element->attributes[$name] ?? null;
		if ($value === null)
		{	return false;
		}
		if ($operator === '')
		{	return true;
		}
		$insensitive = $flag === 'i' || ($flag === '' && !$element->foreign && isset(self::CASE_INSENSITIVE_VALUES[$name]));
		if ($insensitive)
		{	$value = strtolower($value);
			$expected = strtolower($expected);
		}
		switch ($operator)
		{	case '=':
			{	return $value === $expected;
			}
			case '~=':
			{	return $expected !== '' && strpbrk($expected, self::WHITESPACE) === false && in_array($expected, preg_split('/[ \t\n\r\f]+/', $value, -1, PREG_SPLIT_NO_EMPTY), true);
			}
			case '|=':
			{	return $value === $expected || str_starts_with($value, $expected.'-');
			}
			case '^=':
			{	return $expected !== '' && str_starts_with($value, $expected);
			}
			case '$=':
			{	return $expected !== '' && str_ends_with($value, $expected);
			}
		}
		// *=
		return $expected !== '' && str_contains($value, $expected);
	}

	private static function matchPseudo(string $name, Element $element, array $roots): bool
	{	switch ($name)
		{	case 'first-child':
			{	return $element->index == 0;
			}
			case 'last-child':
			{	return $element->index == count(self::siblings($element, $roots)) - 1;
			}
			case 'only-child':
			{	return count(self::siblings($element, $roots)) == 1;
			}
			case 'first-of-type':
			{	return self::position('nth-of-type', $element, $roots) == 1;
			}
			case 'last-of-type':
			{	return self::position('nth-last-of-type', $element, $roots) == 1;
			}
			case 'only-of-type':
			{	return self::position('nth-of-type', $element, $roots) == 1 && self::position('nth-last-of-type', $element, $roots) == 1;
			}
			case 'empty':
			{	// Comments do not count, text does - whitespace included.
				return !$element->children && !$element->hasText;
			}
		}
		// root
		return $element->parent === null;
	}

	/**	The element's 1-based position among its siblings, as the `:nth-*()` pseudo-class counts it. **/
	private static function position(string $name, Element $element, array $roots): int
	{	$siblings = self::siblings($element, $roots);
		switch ($name)
		{	case 'nth-child':
			{	return $element->index + 1;
			}
			case 'nth-last-child':
			{	return count($siblings) - $element->index;
			}
			case 'nth-of-type':
			{	$position = 1;
				for ($i = 0; $i < $element->index; $i++)
				{	if ($siblings[$i]->tagName === $element->tagName)
					{	$position++;
					}
				}
				return $position;
			}
		}
		// nth-last-of-type
		$position = 1;
		for ($i = count($siblings) - 1; $i > $element->index; $i--)
		{	if ($siblings[$i]->tagName === $element->tagName)
			{	$position++;
			}
		}
		return $position;
	}

	/**	Whether `an+b` is `$position` for some n >= 0. **/
	private static function nthMatches(int $a, int $b, int $position): bool
	{	if ($a == 0)
		{	return $position == $b;
		}
		return ($position - $b) % $a == 0 && intdiv($position - $b, $a) >= 0;
	}

	/*	Parsing. One cursor over the source, recursive descent: a list of complex selectors, each a
		chain of compounds, `:not()` holding a list of its own.
	 */

	private function parseList(bool $nested): array
	{	$list = [];
		while (true)
		{	$list[] = $this->parseComplex($nested);
			if ($this->pos >= $this->length)
			{	if ($nested)
				{	throw $this->error('":not(" is never closed');
				}
				return $list;
			}
			$c = $this->source[$this->pos];
			if ($c === ',')
			{	$this->pos++;
				continue;
			}
			// parseComplex() stops only at the end, a comma, or the `)` of a nested list.
			return $list;
		}
	}

	private function parseComplex(bool $nested): array
	{	$this->skipWhitespace();
		$compounds = [$this->parseCompound()];
		$combinators = [];
		while (true)
		{	$whitespace = $this->skipWhitespace();
			if ($this->pos >= $this->length)
			{	break;
			}
			$c = $this->source[$this->pos];
			if ($c === ',' || ($nested && $c === ')'))
			{	break;
			}
			if ($c === '>' || $c === '+' || $c === '~')
			{	$this->pos++;
				$this->skipWhitespace();
				$combinators[] = $c;
			}
			elseif ($whitespace)
			{	$combinators[] = ' ';
			}
			else
			{	throw $this->error('unexpected '.json_encode($c, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
			}
			$compounds[] = $this->parseCompound();
		}
		return ['compounds' => $compounds, 'combinators' => $combinators];
	}

	private function parseCompound(): array
	{	$start = $this->pos;
		$tests = [];
		$c = $this->peek();
		if ($c === '*')
		{	$this->pos++;
			$this->refuseNamespace();
		}
		elseif (($name = $this->readIdent()) !== null)
		{	$this->refuseNamespace();
			$tests[] = ['type', strtolower($name)];
		}
		while (true)
		{	$c = $this->peek();
			if ($c === '#')
			{	$this->pos++;
				$id = $this->readName();
				if ($id === '')
				{	throw $this->error('"#" without an id');
				}
				$tests[] = ['id', $id];
			}
			elseif ($c === '.')
			{	$this->pos++;
				$class = $this->readIdent();
				if ($class === null)
				{	throw $this->error('"." without a class name');
				}
				$tests[] = ['class', $class];
			}
			elseif ($c === '[')
			{	$tests[] = $this->parseAttribute();
			}
			elseif ($c === ':')
			{	$tests[] = $this->parsePseudo();
			}
			else
			{	break;
			}
		}
		if ($this->pos == $start)
		{	throw $this->error($this->pos >= $this->length ? 'a selector is missing at the end' : 'expected a selector at '.json_encode(substr($this->source, $this->pos, 20), JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
		}
		return $tests;
	}

	private function refuseNamespace(): void
	{	if ($this->peek() === '|' && $this->peek(1) !== '=')
		{	throw $this->error('namespaces ("|") are not supported');
		}
	}

	private function parseAttribute(): array
	{	$start = $this->pos;
		$this->pos++;
		$this->skipWhitespace();
		$name = $this->readIdent();
		if ($name === null)
		{	throw $this->error('expected an attribute name at '.json_encode(substr($this->source, $start, 20), JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
		}
		$this->refuseNamespace();
		$this->skipWhitespace();
		$operator = '';
		$value = '';
		$flag = '';
		$c = $this->peek();
		if ($c === '=')
		{	$operator = '=';
			$this->pos++;
		}
		elseif ($c !== null && str_contains('~|^$*', $c) && $this->peek(1) === '=')
		{	$operator = $c.'=';
			$this->pos += 2;
		}
		elseif ($c !== ']')
		{	throw $this->error('unterminated or malformed attribute selector '.json_encode(substr($this->source, $start), JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
		}
		if ($operator !== '')
		{	$this->skipWhitespace();
			$c = $this->peek();
			if ($c === '"' || $c === "'")
			{	$value = $this->readString();
			}
			else
			{	$value = $this->readName();
				if ($value === '')
				{	throw $this->error('attribute selector without a value');
				}
			}
			$this->skipWhitespace();
			$c = $this->peek();
			if ($c !== null && ($c === 'i' || $c === 'I' || $c === 's' || $c === 'S'))
			{	$flag = strtolower($c);
				$this->pos++;
				$this->skipWhitespace();
			}
		}
		if ($this->peek() !== ']')
		{	throw $this->error('unterminated or malformed attribute selector '.json_encode(substr($this->source, $start), JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
		}
		$this->pos++;
		return ['attr', strtolower($name), $operator, $value, $flag];
	}

	private function parsePseudo(): array
	{	$start = $this->pos;
		$this->pos++;
		if ($this->peek() === ':')
		{	$this->pos++;
			throw $this->error('pseudo-element "::'.($this->readIdent() ?? '').'" is not supported');
		}
		$name = $this->readIdent();
		if ($name === null)
		{	throw $this->error('":" without a pseudo-class');
		}
		$name = strtolower($name);
		if ($this->peek() !== '(')
		{	if (!isset(self::PSEUDO_CLASSES[$name]))
			{	throw $this->error('pseudo-class ":'.$name.'" is not supported');
			}
			return ['pseudo', $name];
		}
		$this->pos++;
		if ($name == 'not')
		{	$list = $this->parseList(true);
			$this->pos++;
			return ['not', $list];
		}
		$close = strpos($this->source, ')', $this->pos);
		if (!isset(self::NTH[$name]))
		{	$part = substr($this->source, $start, $close === false ? null : $close - $start + 1);
			throw $this->error('pseudo-class "'.$part.'" is not supported');
		}
		if ($close === false)
		{	throw $this->error('":'.$name.'(" is never closed');
		}
		$argument = substr($this->source, $this->pos, $close - $this->pos);
		$this->pos = $close + 1;
		[$a, $b] = $this->parseNth($name, $argument);
		return ['nth', $name, $a, $b];
	}

	/**	`an+b`, `odd` or `even`. **/
	private function parseNth(string $name, string $argument): array
	{	$text = strtolower(trim($argument, self::WHITESPACE));
		if ($text === 'odd')
		{	return [2, 1];
		}
		if ($text === 'even')
		{	return [2, 0];
		}
		if (preg_match('/^[+-]?\d+$/', $text))
		{	return [0, (int)$text];
		}
		if (preg_match('/^([+-]?)(\d*)n(?:[ \t\n\r\f]*([+-])[ \t\n\r\f]*(\d+))?$/', $text, $m))
		{	$a = ($m[2] === '' ? 1 : (int)$m[2]) * ($m[1] === '-' ? -1 : 1);
			$b = isset($m[4]) ? (int)$m[4] * ($m[3] === '-' ? -1 : 1) : 0;
			return [$a, $b];
		}
		throw $this->error('":'.$name.'('.$argument.')" is not an+b, odd or even'.(str_contains($text, ' of ') ? ' ("of S" is not supported)' : ''));
	}

	private function peek(int $ahead = 0): ?string
	{	$pos = $this->pos + $ahead;
		return $pos < $this->length ? $this->source[$pos] : null;
	}

	private function skipWhitespace(): bool
	{	$skipped = strspn($this->source, self::WHITESPACE, $this->pos);
		$this->pos += $skipped;
		return $skipped > 0;
	}

	/**	A CSS identifier, or null - with the cursor unmoved - when none starts here. **/
	private function readIdent(): ?string
	{	$c = $this->peek();
		if ($c === '-')
		{	$next = $this->peek(1);
			$starts = $next === '-' || self::isNameStart($next) || ($next === '\\' && $this->isEscape(1));
		}
		else
		{	$starts = self::isNameStart($c) || ($c === '\\' && $this->isEscape(0));
		}
		return $starts ? $this->readName() : null;
	}

	/**	Name characters and escapes, as many as there are: an id, a class, an unquoted value. **/
	private function readName(): string
	{	$out = '';
		while ($this->pos < $this->length)
		{	$run = strspn($this->source, self::NAME_CHARS, $this->pos);
			if ($run > 0)
			{	$out .= substr($this->source, $this->pos, $run);
				$this->pos += $run;
				continue;
			}
			$c = $this->source[$this->pos];
			if (ord($c) >= 0x80)
			{	$out .= $c;
				$this->pos++;
			}
			elseif ($c === '\\' && $this->isEscape(0))
			{	$this->pos++;
				$out .= $this->readEscape();
			}
			else
			{	break;
			}
		}
		return $out;
	}

	private static function isNameStart(?string $c): bool
	{	return $c !== null && (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_' || ord($c) >= 0x80);
	}

	/**	A backslash at `$ahead` starts an escape - unless a newline follows it. **/
	private function isEscape(int $ahead): bool
	{	$next = $this->peek($ahead + 1);
		return $next !== "\n" && $next !== "\r" && $next !== "\f";
	}

	/**	What follows a backslash: up to six hex digits and one whitespace character, or any one
		character as itself.
	 **/
	private function readEscape(): string
	{	if ($this->pos >= $this->length)
		{	return "\u{FFFD}";
		}
		$hex = strspn($this->source, self::HEX, $this->pos, 6);
		if ($hex == 0)
		{	// One character, as itself - a whole UTF-8 sequence.
			preg_match('/./su', $this->source, $m, 0, $this->pos);
			$char = $m[0] ?? $this->source[$this->pos];
			$this->pos += strlen($char);
			return $char;
		}
		$code = hexdec(substr($this->source, $this->pos, $hex));
		$this->pos += $hex;
		if (substr($this->source, $this->pos, 2) === "\r\n")
		{	$this->pos += 2;
		}
		elseif ($this->pos < $this->length && str_contains(self::WHITESPACE, $this->source[$this->pos]))
		{	$this->pos++;
		}
		if ($code == 0 || ($code >= 0xD800 && $code <= 0xDFFF) || $code > 0x10FFFF)
		{	$code = 0xFFFD;
		}
		return self::utf8((int)$code);
	}

	private static function utf8(int $code): string
	{	if ($code < 0x80)
		{	return chr($code);
		}
		if ($code < 0x800)
		{	return chr(0xC0 | $code >> 6).chr(0x80 | $code & 0x3F);
		}
		if ($code < 0x10000)
		{	return chr(0xE0 | $code >> 12).chr(0x80 | $code >> 6 & 0x3F).chr(0x80 | $code & 0x3F);
		}
		return chr(0xF0 | $code >> 18).chr(0x80 | $code >> 12 & 0x3F).chr(0x80 | $code >> 6 & 0x3F).chr(0x80 | $code & 0x3F);
	}

	private function readString(): string
	{	$quote = $this->source[$this->pos];
		$this->pos++;
		$out = '';
		while (true)
		{	if ($this->pos >= $this->length)
			{	throw $this->error('unterminated string');
			}
			$c = $this->source[$this->pos];
			if ($c === $quote)
			{	$this->pos++;
				return $out;
			}
			if ($c === "\n" || $c === "\r" || $c === "\f")
			{	throw $this->error('newline in a string');
			}
			$this->pos++;
			if ($c !== '\\')
			{	$out .= $c;
				continue;
			}
			$next = $this->peek();
			if ($next === "\n" || $next === "\f")
			{	// An escaped newline continues the string.
				$this->pos++;
			}
			elseif ($next === "\r")
			{	$this->pos += $this->peek(1) === "\n" ? 2 : 1;
			}
			elseif ($next !== null)
			{	$out .= $this->readEscape();
			}
		}
	}

	private function error(string $what): SelectorException
	{	return new SelectorException('Unsupported selector: '.$what.', in '.json_encode($this->source, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
	}
}
