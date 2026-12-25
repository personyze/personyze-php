<?php

namespace Personyze;

use Personyze\Html\Document;
use Personyze\Html\Element;
use Personyze\Html\SelectorException;

/**	Server-side content injection (SPEC section 10): put each decided action's content into the
	page's placeholders, where the browser tag would have put it.

	The tag does this in the visitor's browser (`do_put_html` in stat-track-lib). Doing it on the
	server instead is the point of a server-side integration - the page arrives already
	personalized, with no flash of default content and nothing for an ad blocker to intercept - so
	the placement rules below are the tag's, carried over one by one, as the Node SDK carries them
	(src/sdk/node/src/inject.ts). Where a rule cannot be carried over, the action is SKIPPED and the
	report says why, rather than placed somewhere approximate: an action that lands in the wrong
	element is worse than one that does not land.

	The page is never re-serialized. `Html\Document` finds the placeholder elements and their byte
	offsets, and the content is spliced into the original string, so every byte the customer wrote
	outside a filled placeholder stays as it was. A parse-and-print round trip would "fix" their
	markup on every page view.

	What the tag does that this cannot, and therefore skips:

	* Templates. Content with `class="$name"` elements, `ontplready` handlers or client-side `${...}`
	  substitution tokens is instantiated by the tag's template engine (`new_elem`).
	  Recommendations widgets are like this. Without that engine in the page the markup would render
	  as a broken skeleton - unless the tag is on the page (`Page`'s `tracker`) and adopts them.
	* Popups and overlays - actions with no placeholder. The tag builds those itself, with timing
	  rules, triggers and close buttons.
	* The tag's own selector extensions (`axis::tag`, `:limit(n)`, `:text_child_contains()` ...) and
	  visual-picker paths (a JSON array in `html_id`). Plain CSS works; those are skipped.
	* Form fields and table rows as placeholders: the tag sets an input's value, or fills the first
	  cell of a row.
 **/
final class Inject
{	/**	The tracker's default `placeholder_order` (`WConf::$default_placeholder_order`): an action
		with no explicit order sorts after every ordered one.
	 **/
	const DEFAULT_ORDER = 999;

	/**	The tag's test for "a bare word, not CSS" (`RE_CSS_ID` in stat-track-lib). Such a word is
		matched as a tag name, an element id or a `name` attribute.
	 **/
	const RE_CSS_ID = '/^[^.#*[:>+~,\'"]+$/';

	/**	Elements the tag never fills from inside: content replaces them, unless the placeholder says
		before or after (`do_put_html`).
	 **/
	const FORCE_REPLACE = ['table', 'img', 'hr', 'meter', 'progress', 'iframe', 'embed', 'video', 'object', 'canvas', 'svg', 'ul', 'ol', 'menu'];

	/**	Elements the tag treats specially in ways a string splice cannot follow. **/
	const UNSUPPORTED_TARGETS = ['input', 'textarea', 'select', 'tbody', 'tr'];

	/**	The action's HTML for this visitor, or why it cannot be rendered on a server.

		`begin + data[param] + end` is the formula the Android SDK and the tag both use.
		`${action_id}` is the one client-side token that needs nothing but the id; any other `${...}`
		left over needs the tag's substitution engine.

		@param array $row The action as `GET /rest/actions` has it (`Client::ACTION_COLUMNS`).
		@param bool $templates The tag will be on the page to instantiate templates.
		@return array{html: string}|array{skip: string}
	 **/
	public static function renderAction(array $row, ?array $data, bool $templates = false): array
	{	$type = (string)($row['content_type'] ?? '');
		if ($type != 'text/html')
		{	return ['skip' => 'content type '.($type === '' ? 'none' : $type).' is not HTML'];
		}
		$param = (string)($row['content_param'] ?? '');
		if ($param === '')
		{	return ['skip' => 'the action has no content'];
		}
		$value = $data[$param] ?? '';
		$html = str_replace('${action_id}', (string)(int)($row['id'] ?? 0), (string)($row['content_begin'] ?? '').(is_scalar($value) ? (string)$value : '').(string)($row['content_end'] ?? ''));
		if (trim($html) === '')
		{	return ['skip' => 'the content is empty'];
		}
		if (str_contains($html, '${'))
		{	return ['skip' => 'the content uses client-side substitution (${...}), which needs the browser tag'];
		}
		// With the tag on the page, a template goes in as it is: the tag adopts the node and
		// instantiates it where it stands (stat-track-lib ssr_take_placed / do_put_html).
		if (!$templates and preg_match('/\bontplready\b|\bclass\s*=\s*["\']?[^"\'>]*\$[A-Za-z_]/', $html))
		{	return ['skip' => 'the content is a Personyze template ($class / ontplready), which needs the browser tag'];
		}
		return ['html' => $html];
	}

	/**	Which placeholder each unit goes into, by the tag's rules (`init_container` / `put_html`):

		* actions in `placeholder_order`, then id;
		* each into the FIRST of its placeholders that resolves and still has room
		  (`units_count_max`), and only that one.

		`$resolve` says what a placeholder is on this page, or - as a string - why it is nothing
		here. Asked once per placeholder. The slots come back in fill order: the placeholder its
		first unit went into first.

		A placeholder with spots (`$hasSpots`) ends the search: the unit is left to the tag. `$htmlId`
		is then only one of its places, and maybe not one of this page's. Nor may the unit go on to
		its next placeholder: the tag, which knows the page, may well show it in this one.

		@param Unit[] $units
		@param callable(Placeholder): (object|string) $resolve
		@return array{filled: array<int, array{placeholder: Placeholder, target: object, units: Unit[]}>, skipped: array<int, array{actionId: int, reason: string}>}
	 **/
	public static function allocate(array $units, callable $resolve): array
	{	$resolved = [];
		$filled = [];
		$skipped = [];
		usort($units, fn(Unit $a, Unit $b) => [$a->order, $a->actionId] <=> [$b->order, $b->actionId]);
		foreach ($units as $unit)
		{	$reason = $unit->placeholders ? '' : 'no placeholder: a popup or overlay, which needs the browser tag';
			$into = null;
			foreach ($unit->placeholders as $placeholder)
			{	if ($placeholder->hasSpots)
				{	$reason = "placeholder $placeholder->id shows in different places on different pages, which needs the browser tag";
					break;
				}
				if (!array_key_exists($placeholder->id, $resolved))
				{	$resolved[$placeholder->id] = $resolve($placeholder);
				}
				$target = $resolved[$placeholder->id];
				if (is_string($target))
				{	$reason = $reason === '' ? $target : $reason;
					continue;
				}
				$count = count($filled[$placeholder->id]['units'] ?? []);
				if ($count >= $placeholder->unitsCountMax)
				{	$reason = $reason === '' ? "placeholder $placeholder->id is full ($placeholder->unitsCountMax)" : $reason;
					continue;
				}
				$into = $placeholder;
				$filled[$placeholder->id] ??= ['placeholder' => $placeholder, 'target' => $target, 'units' => []];
				break;
			}
			if (!$into)
			{	$skipped[] = ['actionId' => $unit->actionId, 'reason' => $reason];
				continue;
			}
			$filled[$into->id]['units'][] = $unit;
		}
		return ['filled' => array_values($filled), 'skipped' => $skipped];
	}

	/**	Splice the units into the page. No network.

		Follows the tag's placement (`init_container` / `put_html` / `do_put_html`):

		* which units go where: see `allocate()`;
		* the first element the selector matches - with `match_many` the tag still attaches each
		  action to a single element;
		* inside (the default: the element's own children are replaced), before, after or replace,
		  as `html_change` says; tables, images, lists and other elements without meaningful
		  children are always replaced;
		* content of more than one top-level node wrapped in `add_elem`, or `<font>` when the
		  placeholder has no `html_change` - the tag's own default;
		* the placeholder element gets `style_override_empty` and then `style_override_occupied`
		  added to its inline style;
		* of two nested placeholders, the one filled first wins.

		`$mark`: the Personyze tag will be on the page and take the visit over. Each unit then goes in
		as ONE element carrying `data-pz-action` and `data-pz-order`, which the tag adopts instead of
		building the action again; and a "replace" placeholder is hidden rather than removed, because
		the tag finds the action's place through that element and does the replacing itself.

		`$head`: text to put at the very start of `<head>` (else of `<html>`, else of the page) - the
		tag's handoff and snippet, in the same pass.

		@param Unit[] $units
		@return array{html: string, report: array{injected: array<int, array{actionId: int, placeholderId: int}>, skipped: array<int, array{actionId: int, reason: string}>}}
	 **/
	public static function page(string $page, array $units, bool $mark = false, ?string $head = null): array
	{	$report = ['injected' => [], 'skipped' => []];
		if (!$units and $head === null)
		{	return ['html' => $page, 'report' => $report];
		}
		$document = Document::parse($page);
		$splices = [];
		$headAt = null;
		if ($head !== null)
		{	$top = $document->querySelector('head') ?? $document->querySelector('html');
			$headAt = $top ? $top->openEnd : 0;
			$splices[] = ['start' => $headAt, 'end' => $headAt, 'text' => $head, 'units' => [], 'placeholder' => null];
		}
		if ($units)
		{	$allocation = self::allocate($units, fn(Placeholder $p) => self::resolve($document, $p));
			$report['skipped'] = $allocation['skipped'];
			// Two placeholders whose elements overlap - one inside the other - cannot both be
			// spliced. The one filled first wins, as in the tag: filling an element removes its
			// children, so a placeholder among them is gone when its turn comes. Slots are in fill
			// order already.
			$taken = [];
			foreach ($allocation['filled'] as $slot)
			{	/** @var Element $target **/
				$target = $slot['target'];
				$clash = false;
				foreach ($taken as [$from, $to])
				{	if ($target->start < $to and $from < $target->end)
					{	$clash = true;
					}
				}
				if ($headAt !== null and $target->start < $headAt and $headAt < $target->end)
				{	// The page's own <head> or <html> as a placeholder: what goes into it would take
					// the tag's handoff with it.
					$clash = true;
				}
				if ($clash)
				{	foreach ($slot['units'] as $unit)
					{	$report['skipped'][] = ['actionId' => $unit->actionId, 'reason' => "placeholder {$slot['placeholder']->id} is inside or around another placeholder filled first"];
					}
					continue;
				}
				$taken[] = [$target->start, $target->end];
				$content = '';
				foreach ($slot['units'] as $unit)
				{	$content .= self::wrap($unit->html, $slot['placeholder'], $mark ? $unit : null);
				}
				$splices[] = self::splice($page, $target, $slot['placeholder'], $content, $mark) + ['units' => $slot['units'], 'placeholder' => $slot['placeholder']];
			}
		}
		// Applied from the end of the page backwards, so earlier offsets stay valid. At one offset a
		// placeholder is spliced before the head insertion, which then lands in front of it: the
		// handoff is the very first thing in <head>.
		$key = fn($s) => [$s['start'], $s['placeholder'] === null ? 0 : 1];
		usort($splices, fn($a, $b) => $key($b) <=> $key($a));
		$html = $page;
		foreach ($splices as $s)
		{	$html = substr($html, 0, $s['start']).$s['text'].substr($html, $s['end']);
			foreach ($s['units'] as $unit)
			{	$report['injected'][] = ['actionId' => $unit->actionId, 'placeholderId' => $s['placeholder']->id];
			}
		}
		usort($report['injected'], fn($a, $b) => $a['actionId'] <=> $b['actionId']);
		return ['html' => $html, 'report' => $report];
	}

	/**	The element a placeholder points at, or why there is none. **/
	public static function resolve(Document $document, Placeholder $placeholder): Element|string
	{	$id = trim($placeholder->htmlId);
		if ($id === '')
		{	return "placeholder $placeholder->id has no selector";
		}
		if ($id[0] == '[' and is_array(json_decode($id, true)) and array_is_list(json_decode($id, true)))
		{	return "placeholder $placeholder->id is a visual-picker path, which only the browser tag resolves";
		}
		$selector = preg_match(self::RE_CSS_ID, $id) ? "$id,#$id,*[name=\"$id\"]" : $id;
		try
		{	$element = $document->querySelector($selector);
		}
		catch (SelectorException)
		{	return "placeholder $placeholder->id: selector ".json_encode($id, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).' uses syntax only the browser tag supports';
		}
		if (!$element)
		{	return "placeholder $placeholder->id: nothing on the page matches ".json_encode($id, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
		}
		if (in_array($element->tagName, self::UNSUPPORTED_TARGETS, true))
		{	return "placeholder $placeholder->id is a <$element->tagName>, which only the browser tag fills";
		}
		// A <tbody> the browser adds to a table, a <body> the page never wrote: no tag in the text to
		// put content into, beside or around.
		if ($element->implied)
		{	return "placeholder $placeholder->id: the <$element->tagName> it matches is not written in the page, only implied";
		}
		// <body>, <html> and a closed <form> keep what comes after their end tag: filled from inside,
		// that part would stay, where the tag removes it.
		if (self::lastDescendantEnd($element) > $element->closeStart and $placeholder->where != 'before' and $placeholder->where != 'after')
		{	return "placeholder $placeholder->id: the <$element->tagName> it matches goes on past its end tag";
		}
		return $element;
	}

	private static function lastDescendantEnd(Element $element): int
	{	$end = 0;
		for ($e = $element; $e->children; $e = end($e->children))
		{	$end = max($end, end($e->children)->end);
		}
		return $end;
	}

	/**	The tag inserts a lone top-level node as it is, and wraps anything else. Marked for the tag
		(`$unit`), the root must be an element that carries the marks, so a lone text node is wrapped
		too.
	 **/
	public static function wrap(string $html, Placeholder $placeholder, ?Unit $unit = null): string
	{	$html = trim($html);
		$nodes = array_values
		(	array_filter
			(	Document::parse($html)->topLevelNodes(),
				fn($n) => $n['type'] != 'text' || trim(substr($html, $n['start'], $n['end'] - $n['start'])) !== ''
			)
		);
		$lone = count($nodes) == 1 && (!$unit || $nodes[0]['type'] == 'element');
		$out = $lone ? $html : "<$placeholder->addElem>$html</$placeholder->addElem>";
		if (!$unit)
		{	return $out;
		}
		return preg_replace('/^<([A-Za-z][\w:-]*)/', '<$1 data-pz-action="'.$unit->actionId.'" data-pz-order="'.$unit->order.'"', $out, 1);
	}

	/**	`html_change` is a JS object literal the tag `eval`s, e.g. `{ae_where:'after', add_elem:'div'}`.
		Read for its two keys rather than evaluated: nothing from the server is run as code here.

		The panel saves it as JSON - `{"ae_where":"after","add_elem":"div"}`, a quote between each key
		and its colon - so both forms are read.

		@return array{0: string, 1: string} Where (inside, before, after, replace), and the wrapper element.
	 **/
	public static function parseHtmlChange(string $text): array
	{	$where = preg_match('/ae_where["\']?\s*:\s*["\']?([a-z]+)/i', $text, $m) ? strtolower($m[1]) : '';
		$addElem = preg_match('/add_elem["\']?\s*:\s*["\']?([a-z][a-z0-9-]*)/i', $text, $m) ? strtolower($m[1]) : '';
		return
		[	in_array($where, ['before', 'after', 'replace'], true) ? $where : 'inside',
			// The tag's own fallback when html_change is empty; the panel always saves 'div'.
			$addElem === '' ? 'font' : $addElem,
		];
	}

	/**	Does `html_change` limit the placeholder to some pages (`pages`), or give it other elements on
		other pages (`spots`)? Only the panel's JSON form can: a JS literal is older than both.
	 **/
	public static function htmlChangeHasSpots(string $text): bool
	{	$change = json_decode($text, true);
		return is_array($change) and (is_array($change['pages'] ?? null) && $change['pages'] or is_array($change['spots'] ?? null) && $change['spots']);
	}

	/**	@return array{start: int, end: int, text: string} **/
	private static function splice(string $page, Element $element, Placeholder $placeholder, string $content, bool $mark): array
	{	$start = $element->start;
		$end = $element->end;
		$openEnd = $element->openEnd;
		$where = in_array($element->tagName, self::FORCE_REPLACE, true) && $placeholder->where != 'before' && $placeholder->where != 'after' ? 'replace' : $placeholder->where;
		$openTag = substr($page, $start, $openEnd - $start);
		if ($where == 'replace')
		{	return $mark
				? ['start' => $start, 'end' => $openEnd, 'text' => $content.self::withStyle($openTag, 'display:none')]
				: ['start' => $start, 'end' => $end, 'text' => $content];
		}
		$openTag = self::withStyle($openTag, implode('; ', array_filter([$placeholder->styleEmpty, $placeholder->styleOccupied], 'strlen')));
		if ($where == 'before')
		{	return ['start' => $start, 'end' => $openEnd, 'text' => $content.$openTag];
		}
		if ($where == 'after')
		{	return ['start' => $start, 'end' => $end, 'text' => $openTag.substr($page, $openEnd, $end - $openEnd).$content];
		}
		// Inside: the element's own children go, as the tag removes them. An element closed only
		// implicitly ends where the next one began; its content goes there.
		return ['start' => $start, 'end' => max($openEnd, $element->closeStart), 'text' => $openTag.$content];
	}

	/**	The start tag with `$css` appended to its inline style. **/
	private static function withStyle(string $openTag, string $css): string
	{	if ($css === '')
		{	return $openTag;
		}
		$escaped = str_replace(['&', '"'], ['&amp;', '&quot;'], $css);
		if (!preg_match('/\sstyle\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $openTag, $m, PREG_OFFSET_CAPTURE))
		{	return preg_replace_callback('/\s*\/?>$/', fn($e) => ' style="'.$escaped.'"'.trim($e[0]), $openTag, 1);
		}
		$current = '';
		foreach ([1, 2, 3] as $group)
		{	if (isset($m[$group]) and $m[$group][1] >= 0)
			{	$current = $m[$group][0];
				break;
			}
		}
		$current = rtrim(trim($current), ';');
		$merged = $current === '' ? $escaped : str_replace('"', '&quot;', $current).'; '.$escaped;
		return substr($openTag, 0, $m[0][1]).' style="'.$merged.'"'.substr($openTag, $m[0][1] + strlen($m[0][0]));
	}
}
