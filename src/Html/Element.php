<?php

namespace Personyze\Html;

/**	One element of a parsed page, and where it stands in the page's source.

	The offsets are what content injection splices at. The page is never printed back from this
	tree - every byte outside a filled placeholder stays as the customer wrote it - so they are
	byte offsets into the very string `Document::parse()` was given:

		<div id="a">text</div>
		^start      ^openEnd
		                ^closeStart
		                      ^end

	An element whose end the source never writes - a void element, a `<p>` closed by the next
	block, a `<td>` closed by the next cell, anything still open when the input runs out - has
	`closeStart == end`, at the point where the parser closed it, and `explicitlyClosed` false.
 **/
final class Element
{	public string $tagName;

	/**	Attribute values by lowercase name, character references decoded. Of two attributes with one
		name the first counts, as in a browser.

		@var array<string, string>
	 **/
	public array $attributes;

	/**	Offset of the start tag's `<`. **/
	public int $start;

	/**	Offset just past the start tag's `>`. **/
	public int $openEnd;

	/**	Offset of the end tag's `</`, or `end` when the source has no end tag for it. **/
	public int $closeStart;

	/**	Offset just past the end tag's `>`, or where the parser closed the element. **/
	public int $end;

	/**	True when the source closes it with an end tag of its own. **/
	public bool $explicitlyClosed = false;

	public ?Element $parent;

	/**	Element children, in source order. The content of a `<template>` is not among them: a
		browser keeps it in a document fragment of its own, out of reach of `querySelector()`.

		@var Element[]
	 **/
	public array $children = [];

	/**	Made by the parser with no tag of its own in the source: the `<tbody>` a browser puts between
		a `<table>` and its first `<tr>`, the `<body>` of a page that never writes one. Its start tag
		is empty (`start == openEnd`), so there is nothing to put a style on.
	 **/
	public bool $implied = false;

	/**	An SVG or MathML element. `/>` closes one of these, and HTML's rules of what closes what do
		not reach inside.
	 **/
	public bool $foreign = false;

	/**	@internal Position among its parent's element children, or among the document's top-level
		elements - what `:nth-child()` counts.
	 **/
	public int $index = 0;

	/**	@internal Whether text stands directly inside it. Whitespace counts: to `:empty` it is a
		child like any other.
	 **/
	public bool $hasText = false;

	public function __construct(string $tagName, array $attributes, int $start, int $openEnd, ?Element $parent)
	{	$this->tagName = $tagName;
		$this->attributes = $attributes;
		$this->start = $start;
		$this->openEnd = $openEnd;
		$this->closeStart = $openEnd;
		$this->end = $openEnd;
		$this->parent = $parent;
	}

	public function attribute(string $name): ?string
	{	return $this->attributes[strtolower($name)] ?? null;
	}

	/**	@return string[] The `class` attribute split as a browser splits it: on ASCII whitespace. **/
	public function classes(): array
	{	$class = $this->attributes['class'] ?? '';
		return $class === '' ? [] : preg_split('/[ \t\n\f\r]+/', $class, -1, PREG_SPLIT_NO_EMPTY);
	}
}
