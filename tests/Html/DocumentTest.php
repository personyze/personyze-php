<?php

namespace Personyze\Tests\Html;

use PHPUnit\Framework\TestCase;
use Personyze\Html\Document;
use Personyze\Html\Element;

/**	The page read as a browser builds it, with every element's place in the source exact - content
	injection splices at these offsets, so an offset one byte off is a broken page.
 **/
class DocumentTest extends TestCase
{	private const PAGE = "<!DOCTYPE html>\n<HTML lang=en>\n<head>\n<meta charset=utf-8>\n<title>A <div id=\"t\"></title>\n<script>var s = '</div><div id=\"s\">'; // <!-- x\n</script>\n<style>p > a {}</style>\n</head>\n<BODY class=\"a  b\">\n<!-- <div id=\"c\">in a comment</div> -->\n<header><nav class=main>Default <b>nav</b></nav></header>\n<div id=\"hero\" data-x=\"a>b\" title=\"a&amp;b\">Default <b>hero</b></div>\n<p name=\"slot\">x</p>\n<img src=\"banner.png\" alt=\"\">\n</BODY>\n</HTML>";

	private static function source(string $html, ?Element $element): ?string
	{	return $element === null ? null : substr($html, $element->start, $element->end - $element->start);
	}

	private static function inner(string $html, Element $element): string
	{	return substr($html, $element->openEnd, $element->closeStart - $element->openEnd);
	}

	public function testOffsetsOnARealLookingPage()
	{	$document = Document::parse(self::PAGE);
		$hero = $document->querySelector('#hero');
		$this->assertSame('<div id="hero" data-x="a>b" title="a&amp;b">Default <b>hero</b></div>', self::source(self::PAGE, $hero));
		$this->assertSame(strpos(self::PAGE, '<div id="hero"'), $hero->start);
		$this->assertSame(strpos(self::PAGE, 'Default <b>hero'), $hero->openEnd);
		$this->assertSame(strpos(self::PAGE, '</div>', $hero->start), $hero->closeStart);
		$this->assertSame('Default <b>hero</b>', self::inner(self::PAGE, $hero));
		$this->assertTrue($hero->explicitlyClosed);
		$this->assertSame(['id' => 'hero', 'data-x' => 'a>b', 'title' => 'a&b'], $hero->attributes);

		$body = $document->querySelector('body');
		$this->assertSame('body', $body->tagName);
		$this->assertSame(['a', 'b'], $body->classes());
		$this->assertSame(strpos(self::PAGE, '</BODY>'), $body->closeStart);
		$this->assertSame('html', $document->querySelector(':root')->tagName);
		$this->assertSame(['meta', 'title', 'script', 'style'], array_map(fn(Element $e) => $e->tagName, $document->querySelector('head')->children));
		$this->assertSame(['header', 'div', 'p', 'img'], array_map(fn(Element $e) => $e->tagName, $body->children));
		$this->assertSame($body, $hero->parent);
	}

	public function testNoElementInsideScriptTitleStyleOrAComment()
	{	$document = Document::parse(self::PAGE);
		$this->assertNull($document->querySelector('#t'), 'the title is text');
		$this->assertNull($document->querySelector('#s'), 'a script is text, even with </div> in a string');
		$this->assertNull($document->querySelector('#c'), 'a comment is no element');
		$this->assertCount(1, $document->querySelectorAll('div'));
	}

	public function testRawTextReadAsABrowserDoes()
	{	foreach (['textarea', 'title', 'noscript', 'script', 'style', 'xmp', 'iframe', 'noembed', 'noframes'] as $tag)
		{	$page = "<$tag><div id=\"hero\">old</div></$tag><div id=\"hero\">live</div>";
			$hero = Document::parse($page)->querySelector('#hero');
			$this->assertSame('<div id="hero">live</div>', self::source($page, $hero), $tag);
		}
		$page = '<SCRIPT>x = "</scripts>"</ScRiPt ><div id=a></div>';
		$this->assertNotNull(Document::parse($page)->querySelector('#a'), 'the end tag is case-insensitive, and </scripts> is not it');
		$page = '<script>var a; <div id=x>';
		$document = Document::parse($page);
		$this->assertNull($document->querySelector('#x'), 'an unclosed script runs to the end');
		$this->assertSame(strlen($page), $document->querySelector('script')->end);
		$this->assertNull(Document::parse('<plaintext><div id=x></div>')->querySelector('#x'));
	}

	public function testAPlaceholderInsidePreIsFound()
	{	$page = '<pre>code <span id="hero">x</span></pre>';
		$this->assertSame('<span id="hero">x</span>', self::source($page, Document::parse($page)->querySelector('#hero')));
	}

	public function testTemplateContentIsNotInTheDocument()
	{	$page = '<template id=t><div id=x>tpl</div><template><b id=y></b></template></template><div id=x>live</div>';
		$document = Document::parse($page);
		$this->assertSame('<div id=x>live</div>', self::source($page, $document->querySelector('#x')));
		$this->assertNull($document->querySelector('#y'));
		$this->assertNull($document->querySelector('template div'));
		$template = $document->querySelector('#t');
		$this->assertSame([], $template->children);
		$this->assertSame(strpos($page, '<div id=x>live'), $template->end, 'the template still ends where its end tag does');
		$this->assertSame($template, $document->querySelector('template:empty'));
	}

	public function testAParagraphEndsWhereABlockStarts()
	{	$page = '<p id=a>x<div id=b>y</div>';
		$document = Document::parse($page);
		$a = $document->querySelector('#a');
		$b = $document->querySelector('#b');
		$this->assertSame(strpos($page, '<div'), $a->end);
		$this->assertSame($a->end, $a->closeStart);
		$this->assertFalse($a->explicitlyClosed);
		$this->assertNull($b->parent);
		$this->assertNull($document->querySelector('p > div'));

		$page = '<p id=a>1<p id=b>2</p>';
		$document = Document::parse($page);
		$this->assertSame(strpos($page, '<p id=b'), $document->querySelector('#a')->end);
		$this->assertNotNull($document->querySelector('#a + #b'));

		$page = '<p id=a><table id=t></table>';
		$this->assertNull(Document::parse($page)->querySelector('#t')->parent, 'a table closes a paragraph');

		$page = '<p id=a>x<span>y<div id=b></div></span>';
		$document = Document::parse($page);
		$this->assertNull($document->querySelector('#b')->parent, 'a div closes the p, and what is open inside it');

		$page = '<p id=a><button><div id=b></div></button></p>';
		$this->assertSame('button', Document::parse($page)->querySelector('#b')->parent->tagName, 'not across a button');
	}

	public function testListItems()
	{	$page = '<ul id=u><li id=1>a<li id=2>b</ul><p>after</p>';
		$document = Document::parse($page);
		$one = $document->querySelector('[id="1"]');
		$this->assertSame(strpos($page, '<li id=2'), $one->end);
		$this->assertSame('a', self::inner($page, $one));
		$this->assertSame(strpos($page, '</ul>'), $document->querySelector('[id="2"]')->end);
		$this->assertCount(2, $document->querySelector('#u')->children);
		$this->assertTrue($document->querySelector('#u')->explicitlyClosed);

		$document = Document::parse('<ul><li id=o>o<ul><li id=i>i</ul></ul>');
		$this->assertSame('o', $document->querySelector('#i')->parent->parent->attributes['id'], 'a nested list keeps its item open');

		$document = Document::parse('<ul><li id=x>a<div><li id=y>b</div></ul>');
		$this->assertSame('ul', $document->querySelector('#y')->parent->tagName, 'past a div, an li still closes the open li');

		$document = Document::parse('<dl><dt id=t>term<dd id=d>def<dt id=t2>term 2</dl>');
		$this->assertCount(3, $document->querySelector('dl')->children);

		$document = Document::parse('<select><option id=a>1<option id=b>2<optgroup><option id=c>3</select>');
		$this->assertSame('select', $document->querySelector('#b')->parent->tagName);
		$this->assertSame('optgroup', $document->querySelector('#c')->parent->tagName);
	}

	public function testTablesAsABrowserBuildsThem()
	{	$page = '<table id=t><tr id=r><td id=c1>a<td id=c2>b</table><p id=after>';
		$document = Document::parse($page);
		$this->assertNotNull($document->querySelector('#t > tbody > #r'), 'a bare row gets a tbody');
		$this->assertNull($document->querySelector('#t > tr'));
		$tbody = $document->querySelector('tbody');
		$this->assertTrue($tbody->implied);
		$this->assertSame(strpos($page, '<tr'), $tbody->start);
		$this->assertSame($tbody->start, $tbody->openEnd);
		$this->assertSame(strpos($page, '</table>'), $tbody->end);
		$this->assertSame(strpos($page, '<td id=c2'), $document->querySelector('#c1')->end);
		$this->assertSame(strpos($page, '</table>'), $document->querySelector('#c2')->end);
		$this->assertTrue($document->querySelector('#t')->explicitlyClosed);
		$this->assertNull($document->querySelector('#after')->parent);

		$document = Document::parse('<table><tbody id=b><tr><td>1</td></tr><tr id=r2><td>2</td></tr></tbody></table>');
		$this->assertCount(1, $document->querySelectorAll('tbody'), 'an explicit tbody gets no second one');
		$this->assertSame('b', $document->querySelector('#r2')->parent->attributes['id']);

		$document = Document::parse('<table><td id=c>x</td></table>');
		$this->assertNotNull($document->querySelector('table > tbody > tr > #c'), 'a bare cell gets a row and a tbody');

		$document = Document::parse('<table><caption>c<tr id=r><td>x</table>');
		$this->assertSame('tbody', $document->querySelector('#r')->parent->tagName, 'a row ends the caption');

		$document = Document::parse('<table><col id=c><tr><td>x</table>');
		$this->assertNotNull($document->querySelector('table > colgroup > #c'));
		$this->assertNotNull($document->querySelector('table > tbody > tr > td'));

		$document = Document::parse('<table><thead><tr><th>h<tbody id=b><tr id=r><td><p id=p>in a cell<td>x</table>');
		$this->assertSame('b', $document->querySelector('#r')->parent->attributes['id']);
		$this->assertSame('td', $document->querySelector('#p')->parent->tagName);

		$document = Document::parse('<table><tr><td><div id=d>x</td><td id=n>y</table>');
		$this->assertSame('tr',$document->querySelector('#n')->parent->tagName, '</td> closes the div inside the cell');

		$document = Document::parse('<table><tr><td><table id=inner><tr><td id=x>x</table></td></tr></table>');
		$this->assertSame('inner', $document->querySelector('#x')->parent->parent->parent->attributes['id']);

		$document = Document::parse('<div><tr id=r><td id=d>x</td></tr></div>');
		$this->assertNull($document->querySelector('#r'), 'a row outside a table is dropped');
		$this->assertNull($document->querySelector('#d'));
	}

	public function testVoidElements()
	{	$page = '<p id=p>a<br id=br>b<img id=i src=x>c<input id=in/>d</p>';
		$document = Document::parse($page);
		$br = $document->querySelector('#br');
		$this->assertSame($br->openEnd, $br->end);
		$this->assertSame($br->end, $br->closeStart);
		$this->assertSame(['br', 'img', 'input'], array_map(fn(Element $e) => $e->tagName, $document->querySelector('#p')->children));
		$this->assertTrue($document->querySelector('#p')->explicitlyClosed);
	}

	public function testASlashClosesNoHtmlElement()
	{	$page = '<div id="a"/><span id=b></span></div>';
		$document = Document::parse($page);
		$this->assertSame('a', $document->querySelector('#b')->parent->attributes['id']);
		$this->assertSame(strlen($page), $document->querySelector('#a')->end);
		$this->assertSame('a/', Document::parse('<i id=a/>')->querySelector('i')->attribute('id'), 'an unquoted value runs to whitespace or >, as in a browser');
	}

	public function testSvg()
	{	$page = '<div id=d><svg viewBox="0 0 1 1"><path id=p d="M0 0"/><circle id="c"/></svg><span id=s></span></div>';
		$document = Document::parse($page);
		$path = $document->querySelector('#p');
		$this->assertTrue($path->foreign);
		$this->assertSame($path->openEnd, $path->end, '/> closes an SVG element');
		$this->assertNotNull($document->querySelector('#p + #c'));
		$this->assertSame('d', $document->querySelector('#s')->parent->attributes['id']);
		$this->assertNotNull($document->querySelector('svg[viewbox="0 0 1 1"]'));

		$document = Document::parse('<svg><foreignObject><div id="x"/><span id=y></span></foreignObject></svg>');
		$this->assertSame('x', $document->querySelector('#y')->parent->attributes['id'], 'inside foreignObject it is HTML again');
		$this->assertFalse($document->querySelector('#x')->foreign);

		$document = Document::parse('<div id=d><svg><g><p id=p>x</p></svg></div>');
		$this->assertSame('d', $document->querySelector('#p')->parent->attributes['id'], 'a <p> breaks out of SVG');

		$document = Document::parse('<svg><![CDATA[<div id=x>]]></svg><b id=y></b>');
		$this->assertNull($document->querySelector('#x'));
		$this->assertNotNull($document->querySelector('#y'));
	}

	public function testUnclosedElementsEndAtTheEnd()
	{	$page = '<div id=a><span id=b>text';
		$document = Document::parse($page);
		foreach (['#a', '#b'] as $selector)
		{	$element = $document->querySelector($selector);
			$this->assertSame(strlen($page), $element->end);
			$this->assertSame(strlen($page), $element->closeStart);
			$this->assertFalse($element->explicitlyClosed);
		}
	}

	public function testATagTheInputEndsInsideIsDropped()
	{	$page = '<div id=a><span class="x';
		$document = Document::parse($page);
		$this->assertNull($document->querySelector('span'));
		$this->assertSame(strlen($page), $document->querySelector('#a')->end);
	}

	public function testAttributes()
	{	$document = Document::parse('<div id=a id=b class=x class=y ID=c data-v = "1" Data-W=\'2\' checked x=y=z q="a\'b" r=\'a"b\' s="&lt;&quot;&#39;&amp;">');
		$div = $document->querySelector('div');
		$this->assertSame('a', $div->attribute('id'), 'the first of two wins');
		$this->assertSame(['x'], $div->classes());
		$this->assertSame('1', $div->attribute('data-v'));
		$this->assertSame('2', $div->attribute('data-w'));
		$this->assertSame('', $div->attribute('checked'));
		$this->assertSame('y=z', $div->attribute('x'));
		$this->assertSame("a'b", $div->attribute('q'));
		$this->assertSame('a"b', $div->attribute('r'));
		$this->assertSame('<"\'&', $div->attribute('s'));
		$this->assertNull($div->attribute('missing'));
		$this->assertNotNull($document->querySelector('#a'));
		$this->assertNull($document->querySelector('#b'));

		$page = '<a href="x>y" title=\'1>2\'>link</a><b>after</b>';
		$document = Document::parse($page);
		$this->assertSame(strpos($page, 'link'), $document->querySelector('a')->openEnd, 'a > in quotes does not end the tag');
		$document = Document::parse('<a b="x"c=\'y\'d>z</a>');
		$this->assertSame(['b' => 'x', 'c' => 'y', 'd' => ''], $document->querySelector('a')->attributes);
	}

	public function testEndTags()
	{	$page = '<div id=a><span id=b>x</div><i id=c></i>';
		$document = Document::parse($page);
		$this->assertSame(strpos($page, '</div>'), $document->querySelector('#b')->end, 'an end tag closes what is open inside');
		$this->assertTrue($document->querySelector('#a')->explicitlyClosed);
		$this->assertNull($document->querySelector('#c')->parent);

		$page = '</span><div id=a>x</p></b></div>';
		$document = Document::parse($page);
		$this->assertSame(strpos($page, '</div>'), $document->querySelector('#a')->closeStart, 'stray end tags are dropped');

		$document = Document::parse('<div id=a><b>x</div>y</b><i id=i></i>');
		$this->assertNull($document->querySelector('#i')->parent, '</b> does not reach into a closed div');

		$document = Document::parse('<table><tr><td><div id=d>x</div></td></tr></table></div><p id=p>');
		$this->assertNull($document->querySelector('#p')->parent);

		$document = Document::parse('<p>a</br>b</p>');
		$this->assertNotNull($document->querySelector('p > br'), '</br> is a <br> to a browser');

		$document = Document::parse('<a id=1>x<a id=2>y</a>');
		$this->assertNull($document->querySelector('[id="2"]')->parent, 'a link inside a link ends the first');
	}

	public function testFormsAsABrowserEndsThem()
	{	$page = '<div id=w><form id=f><div id=d><input></form><span id=s>after</span></div><p id=after>';
		$document = Document::parse($page);
		$form = $document->querySelector('#f');
		$this->assertSame(strpos($page, '</form>'), $form->closeStart);
		$this->assertSame(strpos($page, '<span'), $form->end);
		$this->assertTrue($form->explicitlyClosed);
		$this->assertSame('d', $document->querySelector('#s')->parent->attributes['id'], '</form> leaves what is open inside the form open');
		$this->assertSame('w', $document->querySelector('#after')->parent->attributes['id']);

		$this->assertNull(Document::parse('<div><form id=a></div><form id=b></form>')->querySelector('#b'), 'only </form> lets another form start');
		$this->assertCount(2, Document::parse('<form id=a></form><form id=b></form>')->querySelectorAll('form'));
		$this->assertNull(Document::parse('<form id=a><div><form id=b></form>')->querySelector('#b'), 'no form in a form');
	}

	public function testNobrInNobrEndsTheFirst()
	{	$this->assertNull(Document::parse('<nobr id=n1>a<nobr id=n2>b</nobr>')->querySelector('#n2')->parent);
	}

	public function testAStrayParagraphEndTagIsAnEmptyParagraph()
	{	$page = '<div id=d>a</p>b</div>';
		$p = Document::parse($page)->querySelector('#d > p:empty');
		$this->assertNotNull($p);
		$this->assertTrue($p->implied);
		$this->assertSame(strpos($page, '</p>'), $p->start);
		$this->assertSame($p->start, $p->openEnd);
		$this->assertSame(strpos($page, 'b</div>'), $p->end);
	}

	public function testCommentsAndOtherDeclarations()
	{	foreach (['<!--> <div id=x></div>', '<!---> <div id=x></div>', '<!-- --!> <div id=x></div>', '<?php echo 1 ?><div id=x></div>', '<!DOCTYPE html><div id=x></div>', '</ x><div id=x></div>'] as $page)
		{	$this->assertNotNull(Document::parse($page)->querySelector('#x'), $page);
		}
		$this->assertNull(Document::parse('<!-- <div id=x></div>')->querySelector('#x'), 'an unterminated comment runs to the end');
		$page = 'a < b <div id=x></div>';
		$this->assertNotNull(Document::parse($page)->querySelector('#x'), 'a < that starts no tag is text');
	}

	public function testThePageAroundTheBody()
	{	$page = '<html><head><title>t</title><meta charset=utf-8><div id=d>x</div></html>';
		$document = Document::parse($page);
		$this->assertNotNull($document->querySelector('html > body > #d'), 'a div ends the head and starts the body');
		$this->assertSame(strpos($page, '<div'), $document->querySelector('head')->end);
		$this->assertTrue($document->querySelector('body')->implied);

		$document = Document::parse('<!doctype html><title>t</title><div id=d></div>');
		$this->assertNotNull($document->querySelector('html > head > title'));
		$this->assertNotNull($document->querySelector('html > body > #d'));
		$this->assertCount(1, $document->children());

		$page = '<html><body><div id=a></div></body><div id=b></div></html>';
		$document = Document::parse($page);
		$this->assertNotNull($document->querySelector('body > #b'), 'what follows </body> is still in the body');
		$this->assertSame(strpos($page, '</body>'), $document->querySelector('body')->closeStart);
		$this->assertSame(strpos($page, '<div id=b'), $document->querySelector('body')->end);

		$document = Document::parse('<body class=a><div><body class=b><span id=s></span>');
		$this->assertCount(1, $document->querySelectorAll('body'));
		$this->assertSame('div', $document->querySelector('#s')->parent->tagName);
	}

	public function testAFragmentGetsNoDocumentAroundIt()
	{	$document = Document::parse('<b>1</b><b>2</b>');
		$this->assertCount(2, $document->children());
		$this->assertNull($document->querySelector('body'));
		$this->assertNull($document->querySelector('html'));
	}

	public function testTopLevelNodes()
	{	$content = "text <b>and</b> more";
		$this->assertSame
		(	[	['type' => 'text', 'start' => 0, 'end' => 5],
				['type' => 'element', 'start' => 5, 'end' => 15],
				['type' => 'text', 'start' => 15, 'end' => 20],
			],
			Document::parse($content)->topLevelNodes()
		);
		$this->assertSame
		(	['comment', 'element', 'text', 'element'],
			array_column(Document::parse("<!-- c --><i>A</i>\n<i>B</i>")->topLevelNodes(), 'type')
		);
		$this->assertSame
		(	[['type' => 'text', 'start' => 0, 'end' => 7]],
			Document::parse('a < b !')->topLevelNodes(),
			'text around a stray < is one node'
		);
		$this->assertSame([], Document::parse('')->topLevelNodes());
		$this->assertSame('element', Document::parse('<p>a<p>b')->topLevelNodes()[1]['type']);
	}

	public function testOffsetsAreBytes()
	{	$page = '<p>héllo — ✓</p><div id=a>x</div>';
		$this->assertSame(strpos($page, '<div'), Document::parse($page)->querySelector('#a')->start);
	}

	public function testAMegabytePageParsesQuickly()
	{	$card = '<div class="card" data-sku="SKU-%d"><a href="/p/%d?ref=list&amp;x=1"><img src="/i/%d.jpg" alt="Product %d"></a><h3 class=title>Product %d</h3><p class=price>$%d.99 <s>$%d.99</s></p><button type=button class="btn add">Add to cart</button></div>'."\n";
		$cards = '';
		for ($i = 0; $i < 3000; $i++)
		{	$cards .= sprintf($card, $i, $i, $i, $i, $i, $i, $i + 10);
		}
		$page = "<!doctype html><html><head><title>Shop</title><script>window.__DATA__ = ".json_encode(array_fill(0, 3000, ['name' => 'Product <b>x</b>', 'price' => 1.5, 'tags' => ['a', 'b']]))."</script><style>".str_repeat('.card > a:hover { color: red }', 2000)."</style></head><body><main id=grid>$cards</main><div id=last>end</div></body></html>";
		$this->assertGreaterThan(900000, strlen($page));
		$started = microtime(true);
		$document = Document::parse($page);
		$last = $document->querySelector('#last');
		$card = $document->querySelector('.card:last-child .title');
		$elapsed = microtime(true) - $started;
		$this->assertSame('<div id=last>end</div>', self::source($page, $last));
		$this->assertSame('Product 2999', self::inner($page, $card));
		// Xdebug instruments every call when any of its modes is on - php-service runs it in debug
		// mode, and a parse there takes three times as long.
		$budget = function_exists('xdebug_info') && call_user_func('xdebug_info', 'mode') ? 4.0 : 1.0;
		$this->assertLessThan($budget, $elapsed, sprintf('parsed %d KB in %.0f ms', strlen($page) / 1024, $elapsed * 1000));
	}
}
