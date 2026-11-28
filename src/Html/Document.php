<?php

namespace Personyze\Html;

/**	A page parsed the way a browser builds it - closely enough that the element a CSS selector
	finds here is the one a browser's `querySelector()` would find - and where each element stands
	in the page's source.

	Why not ext-dom: it is optional on PHP hosts, and neither `DOMDocument` nor PHP 8.4's
	`Dom\HTMLDocument` says where a node is in the source. Content injection needs exactly that. It
	splices into the original string rather than printing the page back from a tree, because a
	parse-and-print round trip rewrites markup the customer never asked anyone to touch.

	What a browser does and this does too:

	* tags, attributes and their quoting as the HTML tokenizer reads them, character references in
	  attribute values decoded, the first of two same-named attributes kept;
	* void elements; `/>` ignored on an HTML element and honoured on an SVG or MathML one;
	* raw text - nothing inside `<script>`, `<style>`, `<noscript>`, `<textarea>`, `<title>`,
	  `<xmp>`, `<iframe>`, `<noembed>`, `<noframes>` or `<plaintext>` is an element;
	* `<template>` content parsed but kept out of the document, as `querySelector()` never sees it;
	* the optional end tags - a `<p>` closed by the next block, `<li>`, `<dt>`/`<dd>`, `<option>`,
	  table cells and rows - and end tags that close what is open inside them, within the scopes a
	  browser respects (a `</div>` does not reach out of a table cell);
	* the elements a browser adds: `<tbody>` and `<tr>` around a bare row or cell, `<colgroup>`
	  around a bare `<col>`, an empty `<p>` for a `</p>` with no paragraph open, and
	  `<html>`/`<head>`/`<body>` in a page that starts with a doctype or an `<html>` tag. A fragment
	  (an action's content) gets no `<html>`, `<head>` or `<body>`. Each is `implied`;
	* table parts outside any table, a `<form>` inside a form and a second `<html>`, `<head>` or
	  `<body>` dropped; a link in a link, a button in a button, a `<nobr>` in a `<nobr>` end the
	  outer one;
	* end tags a browser leaves the page open after: content after `</body>` or `</html>` still
	  goes into what was open there, and `</form>` ends the form but not what is open inside it.
	  These elements get the end tag's offsets, so what follows them can be their descendant;
	* HTML elements that break out of SVG (`<div>`, `<p>` ...), and SVG's HTML islands
	  (`<foreignObject>`, `<desc>`, `<title>`).

	Checked against Chrome's own parser on the real pages in this repo and on broken markup written
	to hit each rule: every element with an id has the same ancestors there and here.

	Where it can differ from a browser - each a repair of broken markup a browser makes and this
	does not:

	* the adoption agency: `<b>1<div>2</b>3</div>` leaves `</b>` without effect here, where a
	  browser closes the `<b>` and clones it inside the `<div>`;
	* foster parenting: an element written directly inside a `<table>` (not in a cell) stays inside
	  it here, where a browser moves it before the table;
	* `<select>`'s content model, and script's comment-escaped states (`<!--<script>` inside a
	  script);
	* a `<meta>` or `<link>` after `</head>` stays where it is rather than going back into the head.

	Offsets are bytes. Never throws: a browser accepts any input, and so must this.
 **/
final class Document
{	// Elements that cannot have content: no end tag, closed where they start.
	private const VOID =
	[	'area' => 1, 'base' => 1, 'basefont' => 1, 'bgsound' => 1, 'br' => 1, 'col' => 1, 'embed' => 1, 'frame' => 1,
		'hr' => 1, 'img' => 1, 'input' => 1, 'keygen' => 1, 'link' => 1, 'meta' => 1, 'param' => 1, 'source' => 1,
		'track' => 1, 'wbr' => 1,
	];

	/**	Text up to their own end tag, whatever it holds. `<noscript>` too: every browser that runs the
		Personyze tag runs scripts, and with scripting on, a browser reads noscript as text.
	 **/
	private const RAW_TEXT =
	[	'script' => 1, 'style' => 1, 'noscript' => 1, 'textarea' => 1, 'title' => 1, 'xmp' => 1, 'iframe' => 1,
		'noembed' => 1, 'noframes' => 1,
	];

	/**	Start tags that close an open `<p>` (in button scope). **/
	private const CLOSES_P =
	[	'address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'center' => 1, 'details' => 1, 'dialog' => 1,
		'dir' => 1, 'div' => 1, 'dl' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'form' => 1,
		'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'header' => 1, 'hgroup' => 1, 'hr' => 1,
		'listing' => 1, 'main' => 1, 'menu' => 1, 'nav' => 1, 'ol' => 1, 'p' => 1, 'plaintext' => 1, 'pre' => 1,
		'search' => 1, 'section' => 1, 'summary' => 1, 'table' => 1, 'ul' => 1, 'xmp' => 1, 'li' => 1, 'dd' => 1, 'dt' => 1,
	];

	private const HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

	/**	The HTML spec's "special" elements: an end tag of an ordinary element does not reach past one
		of these, and an `<li>` stops looking for an open `<li>` at one.
	 **/
	private const SPECIAL =
	[	'address' => 1, 'applet' => 1, 'area' => 1, 'article' => 1, 'aside' => 1, 'base' => 1, 'basefont' => 1,
		'bgsound' => 1, 'blockquote' => 1, 'body' => 1, 'br' => 1, 'button' => 1, 'caption' => 1, 'center' => 1,
		'col' => 1, 'colgroup' => 1, 'dd' => 1, 'details' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'dt' => 1,
		'embed' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'form' => 1, 'frame' => 1,
		'frameset' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'head' => 1, 'header' => 1,
		'hgroup' => 1, 'hr' => 1, 'html' => 1, 'iframe' => 1, 'img' => 1, 'input' => 1, 'keygen' => 1, 'li' => 1,
		'link' => 1, 'listing' => 1, 'main' => 1, 'marquee' => 1, 'menu' => 1, 'meta' => 1, 'nav' => 1,
		'noembed' => 1, 'noframes' => 1, 'noscript' => 1, 'object' => 1, 'ol' => 1, 'p' => 1, 'param' => 1,
		'plaintext' => 1, 'pre' => 1, 'script' => 1, 'search' => 1, 'section' => 1, 'select' => 1, 'source' => 1,
		'style' => 1, 'summary' => 1, 'table' => 1, 'tbody' => 1, 'td' => 1, 'template' => 1, 'textarea' => 1,
		'tfoot' => 1, 'th' => 1, 'thead' => 1, 'title' => 1, 'tr' => 1, 'track' => 1, 'ul' => 1, 'wbr' => 1, 'xmp' => 1,
	];

	/**	SVG and MathML elements whose content is HTML again - and which bound every scope, as the
		special elements do.
	 **/
	private const INTEGRATION =
	[	'foreignobject' => 1, 'desc' => 1, 'title' => 1, 'mi' => 1, 'mo' => 1, 'mn' => 1, 'ms' => 1, 'mtext' => 1,
		'annotation-xml' => 1,
	];

	/**	HTML start tags that end SVG or MathML content. **/
	private const BREAKOUT =
	[	'b' => 1, 'big' => 1, 'blockquote' => 1, 'body' => 1, 'br' => 1, 'center' => 1, 'code' => 1, 'dd' => 1, 'div' => 1,
		'dl' => 1, 'dt' => 1, 'em' => 1, 'embed' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1,
		'head' => 1, 'hr' => 1, 'i' => 1, 'img' => 1, 'li' => 1, 'listing' => 1, 'menu' => 1, 'meta' => 1, 'nobr' => 1,
		'ol' => 1, 'p' => 1, 'pre' => 1, 'ruby' => 1, 's' => 1, 'small' => 1, 'span' => 1, 'strong' => 1, 'strike' => 1,
		'sub' => 1, 'sup' => 1, 'table' => 1, 'tt' => 1, 'u' => 1, 'ul' => 1, 'var' => 1,
	];

	private const DEFAULT_SCOPE = ['applet' => 1, 'caption' => 1, 'html' => 1, 'table' => 1, 'td' => 1, 'th' => 1, 'marquee' => 1, 'object' => 1, 'template' => 1];

	private const BUTTON_SCOPE = self::DEFAULT_SCOPE + ['button' => 1];

	private const LIST_SCOPE = self::DEFAULT_SCOPE + ['ol' => 1, 'ul' => 1];

	private const TABLE_SCOPE = ['html' => 1, 'table' => 1, 'template' => 1];

	/**	End tags that close their element only when it is open within the default scope. **/
	private const BLOCK_END =
	[	'address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'button' => 1, 'center' => 1, 'details' => 1,
		'dialog' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1,
		'footer' => 1, 'header' => 1, 'hgroup' => 1, 'listing' => 1, 'main' => 1, 'menu' => 1, 'nav' => 1, 'ol' => 1,
		'pre' => 1, 'search' => 1, 'section' => 1, 'summary' => 1, 'ul' => 1, 'applet' => 1, 'marquee' => 1,
		'object' => 1, 'dd' => 1, 'dt' => 1, 'form' => 1,
	];

	/**	Start tags that exist only inside a table (or a template). **/
	private const TABLE_PARTS = ['caption' => 1, 'col' => 1, 'colgroup' => 1, 'tbody' => 1, 'tfoot' => 1, 'thead' => 1, 'tr' => 1, 'td' => 1, 'th' => 1];

	private const TABLE_SECTIONS = ['tbody' => 1, 'thead' => 1, 'tfoot' => 1];

	/**	What may stand in `<head>`; anything else ends it. **/
	private const HEAD_CONTENT =
	[	'base' => 1, 'basefont' => 1, 'bgsound' => 1, 'link' => 1, 'meta' => 1, 'noframes' => 1, 'script' => 1,
		'style' => 1, 'template' => 1, 'title' => 1, 'noscript' => 1,
	];

	/**	Start tags handled by more than "open it under the current element". **/
	private const NEEDS_CARE = self::TABLE_PARTS + self::CLOSES_P +
	[	'table' => 1, 'form' => 1, 'button' => 1, 'a' => 1, 'select' => 1, 'option' => 1, 'optgroup' => 1, 'rt' => 1,
		'rp' => 1, 'rb' => 1, 'rtc' => 1, 'html' => 1, 'head' => 1, 'body' => 1, 'svg' => 1, 'math' => 1, 'image' => 1,
		'nobr' => 1,
	];

	private const WHITESPACE = " \t\n\f\r";

	/*	A whole tag in one anchored match, as the HTML tokenizer reads it: the name runs to whitespace,
		`/` or `>`; an attribute name may start with anything, `=` and quotes included; a value is
		quoted or runs to whitespace or `>`; a `>` inside a quoted value does not end the tag. An
		`=` must be followed by a value, so a quote that never closes fails the match - and a tag the
		input ends inside is one a browser drops. Possessive throughout: nothing here backtracks.
	 */
	private const ATTRIBUTE = '[^\t\n\f\r />][^\t\n\f\r />=]*+(?>[\t\n\f\r ]*+=[\t\n\f\r ]*+(?>"[^"]*+"|\'[^\']*+\'|(?!["\'])[^\t\n\f\r >]*+)|(?![\t\n\f\r ]*+=))';

	private const START_TAG = '~\G<([A-Za-z][^\t\n\f\r />]*+)((?>'.self::ATTRIBUTE.'|[\t\n\f\r ]++|/(?!>))*+)(/?)>~';

	private const END_TAG = '~\G</([A-Za-z][^\t\n\f\r />]*+)(?>'.self::ATTRIBUTE.'|[\t\n\f\r ]++|/)*+>~';

	/*	One attribute of an already matched tag: name, then the value double-quoted, single-quoted or
		bare.
	 */
	private const ATTRIBUTE_PARTS = '~([^\t\n\f\r />][^\t\n\f\r />=]*+)(?:[\t\n\f\r ]*+=[\t\n\f\r ]*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\t\n\f\r >]*+)))?~';

	/**	The input, while it is parsed. **/
	private string $html = '';

	/**	The current node: the innermost open element. **/
	private ?Element $top = null;

	/** @var array<string, int[]>|null Positions in `elements` by id, built on the first `#id` query. */
	private ?array $byId = null;

	/** @var Element[] Top-level elements. */
	private array $roots = [];

	/** @var Element[] Every element a selector may match, in document order. */
	private array $elements = [];

	/** @var array<int, array<string, mixed>> */
	private array $nodes = [];

	/** @var Element[] The open elements, innermost last. */
	private array $stack = [];

	/** @var array<string, int> How many HTML elements of each name are open, so that a scope search for one that is not open costs nothing. */
	private array $open = [];

	/**	Open `<template>` elements: what is inside one is not in the document. **/
	private int $templates = 0;

	/**	A `<form>` started and no `</form>` came yet: another `<form>` start tag is dropped. **/
	private bool $formPointer = false;

	/** @var array<string, true> The `<html>`, `<head>` and `<body>` a document has - there is one of each. */
	private array $seen = [];

	/**	A doctype came before any element: this is a page, so it gets the `<html>` a browser adds. **/
	private bool $doctype = false;

	private function __construct()
	{
	}

	/**	Parse a page or a fragment of one. **/
	public static function parse(string $html): self
	{	$document = new self;
		$document->build($html);
		return $document;
	}

	/**	The first element in document order that the selector matches, or null.

		@throws SelectorException For a selector this engine does not read.
	 **/
	public function querySelector(string $selector): ?Element
	{	$compiled = Selector::compile($selector);
		foreach ($this->candidates($compiled) as $element)
		{	if ($compiled->matches($element, $this->roots))
			{	return $element;
			}
		}
		return null;
	}

	/**	Every element the selector matches, in document order.

		@return Element[]
		@throws SelectorException For a selector this engine does not read.
	 **/
	public function querySelectorAll(string $selector): array
	{	$compiled = Selector::compile($selector);
		$out = [];
		foreach ($this->candidates($compiled) as $element)
		{	if ($compiled->matches($element, $this->roots))
			{	$out[] = $element;
			}
		}
		return $out;
	}

	/**	The elements worth testing, in document order: for a selector that can only match an element
		with one of a few ids - most placeholders are `#something` - just those; else all of them.

		@return Element[]
	 **/
	private function candidates(Selector $selector): array
	{	$ids = $selector->ids();
		if ($ids === null)
		{	return $this->elements;
		}
		if ($this->byId === null)
		{	$this->byId = [];
			foreach ($this->elements as $position => $element)
			{	if (isset($element->attributes['id']))
				{	$this->byId[$element->attributes['id']][] = $position;
				}
			}
		}
		$positions = [];
		foreach ($ids as $id)
		{	foreach ($this->byId[$id] ?? [] as $position)
			{	$positions[$position] = $position;
			}
		}
		ksort($positions);
		$out = [];
		foreach ($positions as $position)
		{	$out[] = $this->elements[$position];
		}
		return $out;
	}

	/**	@return Element[] The top-level elements. **/
	public function children(): array
	{	return $this->roots;
	}

	/**	The top-level nodes, to count how many a piece of content has: each `type` (element, text or
		comment), `start` and `end`. Whitespace-only text is listed like any other; the caller
		decides whether it counts. A doctype is a comment here.

		@return array<int, array{type: string, start: int, end: int}>
	 **/
	public function topLevelNodes(): array
	{	$out = [];
		foreach ($this->nodes as $node)
		{	if ($node['type'] == 'element')
			{	$element = $node['element'];
				$out[] = ['type' => 'element', 'start' => $element->start, 'end' => $element->end];
			}
			else
			{	$out[] = $node;
			}
		}
		return $out;
	}

	private function build(string $html): void
	{	$this->html = $html;
		$length = strlen($html);
		$pos = 0;
		while ($pos < $length)
		{	$lt = strpos($html, '<', $pos);
			if ($lt === false)
			{	$this->text($pos, $length);
				break;
			}
			if ($lt > $pos)
			{	$this->text($pos, $lt);
			}
			$next = $html[$lt + 1] ?? '';
			if (($next >= 'a' && $next <= 'z') || ($next >= 'A' && $next <= 'Z'))
			{	$pos = preg_match(self::START_TAG, $html, $m, 0, $lt) ? $this->startTag($lt, $m) : $length;
			}
			elseif ($next === '/')
			{	$after = $html[$lt + 2] ?? '';
				if (self::isAlpha($after))
				{	if (preg_match(self::END_TAG, $html, $m, 0, $lt))
					{	$pos = $lt + strlen($m[0]);
						$this->close(strtolower($m[1]), $lt, $pos);
					}
					else
					{	$pos = $length;
					}
				}
				elseif ($after === '>')
				{	// `</>` is dropped.
					$pos = $lt + 3;
				}
				elseif ($after === '')
				{	$this->text($lt, $length);
					$pos = $length;
				}
				else
				{	$pos = $this->bogusComment($lt, $lt + 2);
				}
			}
			elseif ($next === '!')
			{	$pos = $this->declaration($lt);
			}
			elseif ($next === '?')
			{	$pos = $this->bogusComment($lt, $lt + 1);
			}
			else
			{	// A `<` that starts no tag is text.
				$this->text($lt, $lt + 1);
				$pos = $lt + 1;
			}
		}
		while ($this->stack)
		{	$this->pop($length);
		}
		$this->html = '';
	}

	private static function isAlpha(string $c): bool
	{	return ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z');
	}

	/**	A start tag, already matched: `$m` holds its name, its attributes' text and its `/`. **/
	private function startTag(int $lt, array $m): int
	{	$openEnd = $lt + strlen($m[0]);
		$element = $this->insert(strtolower($m[1]), $m[2] === '' ? [] : self::attributes($m[2]), $m[3] === '/', $lt, $openEnd);
		if ($element === null || $element !== $this->top || $element->foreign)
		{	return $openEnd;
		}
		$name = $element->tagName;
		if (!isset(self::RAW_TEXT[$name]) && $name != 'plaintext')
		{	return $openEnd;
		}
		$length = strlen($this->html);
		// The content is text up to the first end tag of the element's name - a `</script` inside a
		// string literal included, as in a browser. `<plaintext>` has no end tag at all.
		if ($name == 'plaintext' || !preg_match('~</'.$name.'(?=[\t\n\f\r />]|$)~i', $this->html, $close, PREG_OFFSET_CAPTURE, $openEnd))
		{	$this->text($openEnd, $length);
			return $length;
		}
		$closeStart = $close[0][1];
		$this->text($openEnd, $closeStart);
		if (!preg_match(self::END_TAG, $this->html, $endTag, 0, $closeStart))
		{	// The input ends inside the end tag, which a browser drops: the content runs to the end.
			$this->text($closeStart, $length);
			return $length;
		}
		$end = $closeStart + strlen($endTag[0]);
		$this->closeExplicitly($element, $closeStart, $end);
		return $end;
	}

	/**	The attributes of a matched tag, by lowercase name, character references decoded; of two with
		one name the first counts.

		@return array<string, string>
	 **/
	private static function attributes(string $text): array
	{	if (strspn($text, self::WHITESPACE.'/') == strlen($text))
		{	return [];
		}
		preg_match_all(self::ATTRIBUTE_PARTS, $text, $matches, PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL);
		$attributes = [];
		foreach ($matches as $m)
		{	$name = strtolower($m[1]);
			if (!isset($attributes[$name]))
			{	$value = $m[2] ?? $m[3] ?? $m[4] ?? '';
				$attributes[$name] = str_contains($value, '&') ? html_entity_decode($value, ENT_QUOTES|ENT_HTML5, 'UTF-8') : $value;
			}
		}
		return $attributes;
	}

	/**	`<!-- -->`, `<!DOCTYPE ...>` and other `<!...>`, and CDATA inside SVG or MathML. **/
	private function declaration(int $lt): int
	{	$html = $this->html;
		$length = strlen($html);
		if (substr($html, $lt, 4) === '<!--')
		{	if (($html[$lt + 4] ?? '') === '>')
			{	$end = $lt + 5;
			}
			elseif (substr($html, $lt + 4, 2) === '->')
			{	$end = $lt + 6;
			}
			else
			{	$end = preg_match('/--!?>/', $html, $m, PREG_OFFSET_CAPTURE, $lt + 4) ? $m[0][1] + strlen($m[0][0]) : $length;
			}
			$this->comment($lt, $end);
			return $end;
		}
		$current = $this->current();
		if ($current !== null && $current->foreign && substr($html, $lt, 9) === '<![CDATA[')
		{	$close = strpos($html, ']]>', $lt + 9);
			$this->text($lt + 9, $close === false ? $length : $close);
			return $close === false ? $length : $close + 3;
		}
		if (!$this->roots && !$this->stack && strtolower(substr($html, $lt + 2, 7)) === 'doctype')
		{	$this->doctype = true;
		}
		return $this->bogusComment($lt, $lt + 2);
	}

	/**	Anything from `$lt` to the next `>`: a doctype, `<?...>`, `</ ...>`. **/
	private function bogusComment(int $lt, int $from): int
	{	$gt = strpos($this->html, '>', $from);
		$end = $gt === false ? strlen($this->html) : $gt + 1;
		$this->comment($lt, $end);
		return $end;
	}

	private function comment(int $from, int $to): void
	{	if (!$this->stack)
		{	$this->nodes[] = ['type' => 'comment', 'start' => $from, 'end' => $to];
		}
	}

	private function text(int $from, int $to): void
	{	if ($to <= $from)
		{	return;
		}
		$current = $this->top;
		if ($current === null)
		{	$last = array_key_last($this->nodes);
			if ($last !== null && $this->nodes[$last]['type'] == 'text' && $this->nodes[$last]['end'] == $from)
			{	$this->nodes[$last]['end'] = $to;
			}
			else
			{	$this->nodes[] = ['type' => 'text', 'start' => $from, 'end' => $to];
			}
		}
		elseif (!self::isTemplate($current))
		{	$current->hasText = true;
		}
	}

	/**	A start tag, placed where a browser's tree builder would place it. Null when a browser drops
		the tag.
	 **/
	private function insert(string $name, array $attributes, bool $selfClosing, int $lt, int $openEnd): ?Element
	{	$current = $this->top;
		if ($current !== null && !$current->foreign && !isset(self::NEEDS_CARE[$name]) && $current->tagName !== 'head' && $current->tagName !== 'html' && $current->tagName !== 'colgroup')
		{	// Most tags: an element under the current one, and nothing else to decide.
			$element = $this->open($name, $attributes, $lt, $openEnd);
			if (isset(self::VOID[$name]))
			{	$this->pop($openEnd);
			}
			return $element;
		}
		if ($current !== null && $current->foreign && !isset(self::INTEGRATION[$current->tagName]))
		{	$breaksOut = isset(self::BREAKOUT[$name]) || ($name == 'font' && (isset($attributes['color']) || isset($attributes['face']) || isset($attributes['size'])));
			if (!$breaksOut)
			{	return $this->foreignElement($name, $attributes, $selfClosing, $lt, $openEnd);
			}
			while (($current = $this->current()) !== null && $current->foreign && !isset(self::INTEGRATION[$current->tagName]))
			{	$this->pop($lt);
			}
		}

		$document = $name == 'html' || $name == 'head' || $name == 'body';
		if ($document && (isset($this->seen[$name]) || ($name == 'head' && isset($this->seen['body']))))
		{	return null;
		}
		$this->impliedDocument($name, $lt);
		if ($document)
		{	$this->seen[$name] = true;
		}
		if ($name == 'svg' || $name == 'math')
		{	return $this->foreignElement($name, $attributes, $selfClosing, $lt, $openEnd);
		}
		if ($name == 'image')
		{	$name = 'img';
		}

		$current = $this->current();
		if ($current !== null && $current->tagName == 'colgroup' && !$current->foreign && $name != 'col')
		{	$this->pop($lt);
		}
		if (isset(self::TABLE_PARTS[$name]))
		{	if (!$this->tablePart($name, $lt))
			{	return null;
			}
		}
		elseif ($name == 'table' && $this->inTableContext())
		{	// A table written directly inside a table ends the outer one.
			$table = $this->inScope(['table'], self::TABLE_SCOPE);
			if ($table !== null)
			{	$this->popThrough($table, $lt);
			}
		}

		if ($name == 'li')
		{	$this->closeListItem(['li'], $lt);
		}
		elseif ($name == 'dd' || $name == 'dt')
		{	$this->closeListItem(['dd', 'dt'], $lt);
		}
		if (isset(self::CLOSES_P[$name]))
		{	$p = $this->inScope(['p'], self::BUTTON_SCOPE);
			if ($p !== null)
			{	$this->popThrough($p, $lt);
			}
		}
		$current = $this->current();
		switch ($name)
		{	case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
			{	if ($current !== null && !$current->foreign && in_array($current->tagName, self::HEADINGS, true))
				{	$this->pop($lt);
				}
				break;
			}
			case 'form':
			{	if (!$this->templates)
				{	if ($this->formPointer)
					{	return null;
					}
					$this->formPointer = true;
				}
				break;
			}
			case 'button':
			case 'a':
			case 'nobr':
			{	// A button in a button, a link in a link: the outer one ends.
				$outer = $this->inScope([$name], self::DEFAULT_SCOPE);
				if ($outer !== null)
				{	$this->popThrough($outer, $lt);
				}
				break;
			}
			case 'select':
			{	$outer = $this->inScope(['select'], []);
				if ($outer !== null)
				{	$this->popThrough($outer, $lt);
					return null;
				}
				break;
			}
			case 'option':
			{	$this->popIf(['option'], $lt);
				break;
			}
			case 'optgroup':
			{	$this->popIf(['option'], $lt);
				$this->popIf(['optgroup'], $lt);
				break;
			}
			case 'rt':
			case 'rp':
			{	while ($this->popIf(['rb', 'rt', 'rp'], $lt))
				{
				}
				break;
			}
			case 'rb':
			case 'rtc':
			{	while ($this->popIf(['rb', 'rt', 'rp', 'rtc'], $lt))
				{
				}
				break;
			}
		}

		$element = $this->open($name, $attributes, $lt, $openEnd);
		if (isset(self::VOID[$name]))
		{	$this->pop($openEnd);
		}
		return $element;
	}

	private function foreignElement(string $name, array $attributes, bool $selfClosing, int $lt, int $openEnd): Element
	{	$element = $this->open($name, $attributes, $lt, $openEnd, true);
		if ($selfClosing)
		{	$this->pop($openEnd);
		}
		return $element;
	}

	/**	The `<html>`, `<head>` and `<body>` a browser adds to a page. Only to a page - one that has
		an `<html>` tag, or a doctype before its first element. A fragment gets none: it is content
		about to go into some element of a page, and its own top-level nodes are what matters.
	 **/
	private function impliedDocument(string $name, int $lt): void
	{	if ($this->doctype && !$this->roots && !$this->stack && $name != 'html')
		{	$this->seen['html'] = true;
			$this->open('html', [], $lt, $lt, false, true);
		}
		$current = $this->current();
		if ($current !== null && $current->tagName == 'head' && !$current->foreign && !isset(self::HEAD_CONTENT[$name]) && $name != 'head')
		{	$this->pop($lt);
			$current = $this->current();
		}
		if ($current === null || $current->tagName != 'html' || $current->foreign || $name == 'html' || $name == 'head' || $name == 'body')
		{	return;
		}
		if (isset(self::HEAD_CONTENT[$name]))
		{	if (!isset($this->seen['head']))
			{	$this->seen['head'] = true;
				$this->open('head', [], $lt, $lt, false, true);
			}
		}
		elseif (!isset($this->seen['body']))
		{	$this->seen['body'] = true;
			$this->open('body', [], $lt, $lt, false, true);
		}
	}

	/**	Make room for a table part: close the cell, row or section it ends, and add the `<tbody>`,
		`<tr>` or `<colgroup>` a browser adds around it. False when a browser drops the tag - a
		table part outside any table, except in a template, whose content may be rows.
	 **/
	private function tablePart(string $name, int $lt): bool
	{	$table = $this->inScope(['table'], self::TABLE_SCOPE);
		if ($table === null)
		{	return $this->templates > 0;
		}
		switch ($name)
		{	case 'caption':
			case 'colgroup':
			case 'tbody':
			case 'thead':
			case 'tfoot':
			{	$this->popUntil($table, $lt);
				return true;
			}
			case 'col':
			{	$current = $this->current();
				if ($current === null || $current->tagName != 'colgroup')
				{	$this->popUntil($table, $lt);
					$this->open('colgroup', [], $lt, $lt, false, true);
				}
				return true;
			}
			case 'tr':
			{	$this->closeCell($lt);
				$row = $this->inScope(['tr'], self::TABLE_SCOPE);
				if ($row !== null)
				{	$this->popThrough($row, $lt);
				}
				$this->tableSection($table, $lt);
				return true;
			}
		}
		// td, th
		$this->closeCell($lt);
		$row = $this->inScope(['tr'], self::TABLE_SCOPE);
		if ($row !== null)
		{	$this->popUntil($row, $lt);
		}
		else
		{	$this->tableSection($table, $lt);
			$this->open('tr', [], $lt, $lt, false, true);
		}
		return true;
	}

	/**	Make the current node a table section of `$table`, adding a `<tbody>` if none is open. **/
	private function tableSection(Element $table, int $lt): void
	{	$current = $this->current();
		if ($current !== null && isset(self::TABLE_SECTIONS[$current->tagName]) && $current->parent === $table)
		{	return;
		}
		$section = null;
		foreach ($table->children as $child)
		{	if (isset(self::TABLE_SECTIONS[$child->tagName]) && in_array($child, $this->stack, true))
			{	$section = $child;
			}
		}
		if ($section !== null)
		{	$this->popUntil($section, $lt);
			return;
		}
		$this->popUntil($table, $lt);
		$this->open('tbody', [], $lt, $lt, false, true);
	}

	private function closeCell(int $lt): void
	{	$cell = $this->inScope(['td', 'th'], self::TABLE_SCOPE);
		if ($cell !== null)
		{	$this->popThrough($cell, $lt);
		}
	}

	private function inTableContext(): bool
	{	$current = $this->current();
		return $current !== null && !$current->foreign && in_array($current->tagName, ['table', 'tbody', 'thead', 'tfoot', 'tr'], true);
	}

	/**	An `<li>` (or `<dd>`, `<dt>`) closes the open one it would be a sibling of: the nearest, as
		long as no special element other than `<address>`, `<div>` or `<p>` is in the way - so a
		nested list keeps its parent item open.
	 **/
	private function closeListItem(array $names, int $lt): void
	{	for ($i = count($this->stack) - 1; $i >= 0; $i--)
		{	$node = $this->stack[$i];
			if (!$node->foreign && in_array($node->tagName, $names, true))
			{	$this->popThrough($node, $lt);
				return;
			}
			if ($this->isSpecial($node) && !in_array($node->tagName, ['address', 'div', 'p'], true))
			{	return;
			}
		}
	}

	/**	An end tag. One that matches nothing open - or nothing within the scope a browser looks in
		- is dropped.
	 **/
	private function close(string $name, int $lt, int $end): void
	{	$top = $this->top;
		if ($top !== null && $top->tagName === $name && $name !== 'body' && $name !== 'html' && $name !== 'br' && $name !== 'form')
		{	// Most end tags close the current element, which every rule below would find first.
			$top->closeStart = $lt;
			$top->end = $end;
			$top->explicitlyClosed = true;
			$this->pop($end);
			return;
		}
		// In SVG or MathML: the nearest open element of the name, as long as only foreign elements
		// stand in the way.
		for ($i = count($this->stack) - 1; $i >= 0 && $this->stack[$i]->foreign; $i--)
		{	if ($this->stack[$i]->tagName === $name)
			{	$this->closeExplicitly($this->stack[$i], $lt, $end);
				return;
			}
		}
		if ($name == 'br')
		{	// `</br>` is a `<br>` to a browser.
			$this->insert('br', [], false, $lt, $end);
			return;
		}
		if ($name == 'body' || $name == 'html')
		{	// The page goes on after these as far as a browser is concerned: what follows `</body>`
			// still goes into the body - into whatever is open in it, even. So nothing is closed here;
			// the element only gets its end recorded.
			$element = $this->inScope([$name], []);
			if ($element !== null && !$element->explicitlyClosed)
			{	$element->closeStart = $lt;
				$element->end = $end;
				$element->explicitlyClosed = true;
			}
			return;
		}
		if ($name == 'form' && !$this->templates)
		{	$this->closeForm($lt, $end);
			return;
		}
		if ($name == 'p')
		{	$found = $this->inScope(['p'], self::BUTTON_SCOPE);
			if ($found === null)
			{	// A `</p>` with no paragraph open is an empty paragraph to a browser - one that
				// `p:empty` finds, and that `:nth-child()` counts.
				$found = $this->insert('p', [], false, $lt, $lt);
				$found->implied = true;
			}
		}
		elseif ($name == 'li')
		{	$found = $this->inScope(['li'], self::LIST_SCOPE);
		}
		elseif (in_array($name, self::HEADINGS, true))
		{	$found = $this->inScope(self::HEADINGS, self::DEFAULT_SCOPE);
		}
		elseif ($name == 'table' || isset(self::TABLE_PARTS[$name]))
		{	$found = $this->inScope([$name], self::TABLE_SCOPE);
		}
		elseif ($name == 'template' || $name == 'select')
		{	$found = $this->inScope([$name], []);
		}
		elseif (isset(self::BLOCK_END[$name]))
		{	$found = $this->inScope([$name], self::DEFAULT_SCOPE);
		}
		else
		{	$found = null;
			for ($i = count($this->stack) - 1; $i >= 0; $i--)
			{	$node = $this->stack[$i];
				if (!$node->foreign && $node->tagName === $name)
				{	$found = $node;
					break;
				}
				if ($this->isSpecial($node))
				{	break;
				}
			}
		}
		if ($found !== null)
		{	$this->closeExplicitly($found, $lt, $end);
		}
	}

	/**	`</form>`: a browser takes the form off the stack of open elements but leaves open what is
		open inside it, so what follows still lands in the form's open children. And only `</form>`
		lets another form start (the "form element pointer"): a form closed by its parent's end tag
		still keeps the next `<form>` out.
	 **/
	private function closeForm(int $lt, int $end): void
	{	$this->formPointer = false;
		$form = $this->inScope(['form'], self::DEFAULT_SCOPE);
		if ($form === null)
		{	return;
		}
		while ($this->popIf(['dd', 'dt', 'li', 'optgroup', 'option', 'p', 'rb', 'rp', 'rt', 'rtc'], $lt))
		{
		}
		if ($this->top === $form)
		{	$this->closeExplicitly($form, $lt, $end);
			return;
		}
		$form->closeStart = $lt;
		$form->end = $end;
		$form->explicitlyClosed = true;
		array_splice($this->stack, array_search($form, $this->stack, true), 1);
		$this->open['form']--;
	}

	private function isSpecial(Element $node): bool
	{	return $node->foreign ? isset(self::INTEGRATION[$node->tagName]) : isset(self::SPECIAL[$node->tagName]);
	}

	private static function isTemplate(Element $element): bool
	{	return $element->tagName == 'template' && !$element->foreign;
	}

	/**	The nearest open HTML element with one of the names, or null if a scope boundary - or the
		bottom of the stack - comes first.
	 **/
	private function inScope(array $names, array $boundaries): ?Element
	{	$any = false;
		foreach ($names as $name)
		{	if (!empty($this->open[$name]))
			{	$any = true;
				break;
			}
		}
		if (!$any)
		{	return null;
		}
		for ($i = count($this->stack) - 1; $i >= 0; $i--)
		{	$node = $this->stack[$i];
			if ($node->foreign)
			{	// SVG's and MathML's HTML islands bound the default scope and the two built on it
				// (button, list item) - the ones that hold `applet` - not the table scope.
				if (isset(self::INTEGRATION[$node->tagName]) && isset($boundaries['applet']))
				{	return null;
				}
				continue;
			}
			if (in_array($node->tagName, $names, true))
			{	return $node;
			}
			if (isset($boundaries[$node->tagName]))
			{	return null;
			}
		}
		return null;
	}

	private function current(): ?Element
	{	return $this->top;
	}

	private function open(string $name, array $attributes, int $start, int $openEnd, bool $foreign = false, bool $implied = false): Element
	{	$parent = $this->top;
		$element = new Element($name, $attributes, $start, $openEnd, $parent);
		$element->foreign = $foreign;
		$element->implied = $implied;
		if ($parent === null)
		{	$element->index = count($this->roots);
			$this->roots[] = $element;
			$this->nodes[] = ['type' => 'element', 'element' => $element];
		}
		elseif (!self::isTemplate($parent))
		{	$element->index = count($parent->children);
			$parent->children[] = $element;
		}
		if (!$this->templates)
		{	$this->elements[] = $element;
		}
		$this->stack[] = $element;
		$this->top = $element;
		if (!$foreign)
		{	$this->open[$name] = ($this->open[$name] ?? 0) + 1;
			if ($name == 'template')
			{	$this->templates++;
			}
		}
		return $element;
	}

	/**	Close the current element, implicitly at `$at` unless its end tag was already seen. **/
	private function pop(int $at): Element
	{	$element = array_pop($this->stack);
		$this->top = $this->stack ? $this->stack[count($this->stack) - 1] : null;
		if (!$element->explicitlyClosed)
		{	$element->closeStart = $at;
			$element->end = $at;
		}
		if (!$element->foreign)
		{	$this->open[$element->tagName]--;
			if ($element->tagName == 'template')
			{	$this->templates--;
			}
		}
		return $element;
	}

	/**	Pop the current element if it has one of the names. **/
	private function popIf(array $names, int $at): bool
	{	$current = $this->current();
		if ($current !== null && !$current->foreign && in_array($current->tagName, $names, true))
		{	$this->pop($at);
			return true;
		}
		return false;
	}

	/**	Close everything opened inside `$element`, leaving it current. **/
	private function popUntil(Element $element, int $at): void
	{	while ($this->stack && $this->current() !== $element)
		{	$this->pop($at);
		}
	}

	/**	Close `$element` and everything opened inside it, all implicitly at `$at`. **/
	private function popThrough(Element $element, int $at): void
	{	$this->popUntil($element, $at);
		if ($this->stack)
		{	$this->pop($at);
		}
	}

	/**	Close `$element` by its end tag: what is open inside it ends where that tag starts. **/
	private function closeExplicitly(Element $element, int $closeStart, int $end): void
	{	$this->popUntil($element, $closeStart);
		if (!$element->explicitlyClosed)
		{	$element->closeStart = $closeStart;
			$element->end = $end;
			$element->explicitlyClosed = true;
		}
		$this->pop($end);
	}
}
