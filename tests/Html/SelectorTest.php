<?php

namespace Personyze\Tests\Html;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Personyze\Html\Document;
use Personyze\Html\Element;
use Personyze\Html\SelectorException;
use Personyze\PersonyzeException;

/**	Selectors as a browser's `querySelector()` reads them - and the ones it does not read refused
	rather than guessed at, since a placeholder matched wrongly puts an action in the wrong place.
 **/
class SelectorTest extends TestCase
{	private const PAGE = '<!doctype html><html><head><title>T</title></head><body>
<header><nav class=main>Default <b>nav</b></nav></header>
<div id="hero" class="Big hero">Default hero</div>
<p name="slot">x</p>
<p name="a b">spaced</p>
<img src="banner.png" alt="">
<ul id=list><li class=odd>1</li><li>2</li><li class=odd>3</li><li>4</li><li class=odd>5</li></ul>
<section id=sec><h2>t</h2><p id=p1>a</p><span id=s1></span><p id=p2>b</p><p id=p3> </p><p id=p4><!-- c --></p></section>
<form><input id=i1 type=TEXT name=q lang=en-US><input id=i2 type=checkbox data-tags="red green" data-x="Abc-def"></form>
</body></html>';

	/** @return string[] The ids (or tag names) of what the selector finds, in order. */
	private static function find(string $selector, string $page = self::PAGE): array
	{	return array_map
		(	fn(Element $e) => $e->attributes['id'] ?? $e->attributes['name'] ?? $e->tagName,
			Document::parse($page)->querySelectorAll($selector)
		);
	}

	public function testTypeIdClassAndUniversal()
	{	$this->assertSame(['hero'], self::find('#hero'));
		$this->assertSame(['hero'], self::find('div.hero.Big'));
		$this->assertSame([], self::find('.big'), 'classes are case-sensitive');
		$this->assertSame(['hero'], self::find('DIV#hero'), 'type selectors are not');
		$this->assertSame(['nav'], self::find('.main'));
		$this->assertSame(['slot', 'a b', 'p1', 'p2', 'p3', 'p4'], self::find('p'));
		$this->assertCount(count(Document::parse(self::PAGE)->querySelectorAll('*')), self::find('*'));
		$this->assertSame([], self::find('#nowhere'));
	}

	public function testABareWordPlaceholder()
	{	// The tag reads a bare word as a tag name, an id or a name attribute (`word,#word,*[name="word"]`).
		$this->assertSame(['slot'], self::find('slot,#slot,*[name="slot"]'));
		$this->assertSame(['hero'], self::find('hero,#hero,*[name="hero"]'));
		$this->assertSame(['img'], self::find('img,#img,*[name="img"]'));
		$this->assertSame(['nav'], self::find('header nav,#header nav,*[name="header nav"]'));
		$this->assertSame(['a b'], self::find('a b,#a b,*[name="a b"]'));
	}

	public function testQuerySelectorReturnsTheFirstInDocumentOrderAcrossTheList()
	{	$document = Document::parse(self::PAGE);
		$this->assertSame('p1', $document->querySelector('#p2, #p1')->attributes['id']);
		$this->assertSame('hero', $document->querySelector('p, #hero')->attributes['id']);
		$this->assertSame(['p1', 'p2'], self::find('#p2, #p1, #p1'), 'each element once');
	}

	public function testAttributeSelectors()
	{	$this->assertSame(['i1', 'i2'], self::find('[type]'));
		$this->assertSame(['i1'], self::find('[type=text]'), 'type is compared ignoring case on an HTML element');
		$this->assertSame([], self::find('[type=text s]'));
		$this->assertSame(['i2'], self::find('[data-tags~=green]'));
		$this->assertSame([], self::find('[data-tags~="red green"]'));
		$this->assertSame(['i1'], self::find('[lang|=en]'));
		$this->assertSame(['i1'], self::find('[lang|="en-US"]'));
		$this->assertSame(['i2'], self::find('[data-x^=Abc]'));
		$this->assertSame([], self::find('[data-x^=abc]'), 'other values are case-sensitive');
		$this->assertSame(['i2'], self::find('[data-x^=abc i]'));
		$this->assertSame(['i2'], self::find('[data-x$="-def"]'));
		$this->assertSame(['i2'], self::find("[data-x*='c-d']"));
		$this->assertSame([], self::find('[data-x^=""]'), 'an empty prefix matches nothing');
		$this->assertSame(['i2'], self::find('[DATA-X="Abc-def"]'), 'attribute names ignore case');
		$this->assertSame(['i1'], self::find('input[ name = q ]'));
		$this->assertSame(['hero'], self::find('[title="a&b"]', '<div id=hero title="a&amp;b"></div>'));
		$this->assertSame(['n1'], self::find('[data-n=1]', '<b id=n1 data-n=1></b>'), 'an unquoted number, unambiguous');
	}

	public function testCombinators()
	{	$this->assertSame(['p1', 'p2', 'p3', 'p4'], self::find('section p'));
		$this->assertSame(['p1', 'p2', 'p3', 'p4'], self::find('body section > p'));
		$this->assertSame([], self::find('body > p > span'));
		$this->assertSame(['s1'], self::find('#p1 + span'));
		$this->assertSame(['p2', 'p3', 'p4'], self::find('#s1 ~ p'));
		$this->assertSame(['p2'], self::find('h2 ~ span + p'));
		$this->assertSame(['nav'], self::find('html body header nav'));
		$this->assertSame(['nav'], self::find("header\n\t>\tnav"));
	}

	public function testStructuralPseudoClasses()
	{	$this->assertSame(['li'], self::find('#list > :first-child'));
		$this->assertSame(['li'], self::find('#list > :last-child'));
		$this->assertSame(['p1'], self::find('section > p:first-of-type'));
		$this->assertSame(['p4'], self::find('section > p:last-of-type'));
		$this->assertSame(['s1'], self::find('section > :only-of-type:not(h2)'));
		$this->assertSame(['nav'], self::find('header > :only-child'));
		$this->assertSame(['p2'], self::find('section > p:nth-of-type(2)'));
		$this->assertSame(['p3'], self::find('section > p:nth-last-of-type(2)'));
		$this->assertSame(['html'], self::find(':root'));
		$this->assertSame(['s1', 'p4'], self::find('section > :empty'), 'whitespace is not empty, a comment is');
		$text = fn(string $selector) => array_map(fn(Element $e) => substr(self::PAGE, $e->openEnd, $e->closeStart - $e->openEnd), Document::parse(self::PAGE)->querySelectorAll($selector));
		$this->assertSame(['1', '3', '5'], $text('#list > li:nth-child(odd)'));
		$this->assertSame(['2', '4'], $text('#list > li:nth-child(even)'));
		$this->assertSame(['1', '3', '5'], $text('#list > li:nth-child(2n+1)'));
		$this->assertSame(['3', '5'], $text('#list > li:nth-child(2n + 3)'));
		$this->assertSame(['1', '2'], $text('#list > li:nth-child(-n+2)'));
		$this->assertSame(['3'], $text('#list > li:nth-child(3)'));
		$this->assertSame(['1', '2', '3', '4', '5'], $text('#list > li:nth-child(n)'));
		$this->assertSame(['4', '5'], $text('#list > li:nth-last-child(-n+2)'));
		$this->assertSame(['2', '4'], $text('#list > li:not(.odd)'));
		$this->assertSame(['2', '3', '4'], $text('#list > li:not(:first-child, :last-child)'));
		$this->assertSame(['2', '4'], $text('#list > li:not(#list > .odd)'));
	}

	public function testTopLevelElementsAreSiblings()
	{	$this->assertSame(['b'], self::find('i + b', '<i id=i></i><b id=b></b>'));
		$this->assertSame(['i'], self::find(':first-child', '<i id=i></i><b id=b></b>'));
	}

	public function testTemplateContentNeverMatches()
	{	$this->assertSame(['live'], self::find('.x', '<template><div id=tpl class=x></div></template><div id=live class=x></div>'));
		$this->assertSame([], self::find('template > div', '<template><div id=tpl></div></template>'));
	}

	public function testEscapes()
	{	$this->assertSame(['a:b'], self::find('#a\\:b', '<i id="a:b"></i>'));
		$this->assertSame(['x'], self::find('.\\31 23', '<i id=x class=123></i>'));
		$this->assertSame(['123'], self::find('#\\31 23', '<i id=123></i>'));
		$this->assertSame(['123'], self::find('#123', '<i id=123></i>'), 'an id may start with a digit here');
		$this->assertSame(['é'], self::find('#\\E9', '<i id="é"></i>'));
		$this->assertSame(['x'], self::find('[title="a\\"b"]', '<i id=x title=\'a"b\'></i>'));
	}

	/** @return array<string, array{string}> */
	public static function unsupported(): array
	{	return
		[	'the tag\'s :limit()' => ['div:limit(2)'],
			'the tag\'s :text_child_contains()' => ["div:text_child_contains('x')"],
			'the tag\'s axis' => ['div parent::div'],
			':contains()' => ['p:contains(x)'],
			'a pseudo-element' => ['p::before'],
			'a live pseudo-class' => ['a:hover'],
			':is()' => [':is(p, div)'],
			':nth-child(of S)' => [':nth-child(2 of .a)'],
			'a bad an+b' => [':nth-child(x)'],
			'an unclosed :not(' => ['p:not(.a'],
			'an empty :not()' => ['p:not()'],
			'an unclosed attribute' => ['[a'],
			'an attribute without a value' => ['[a=]'],
			'an attribute namespace' => ['[ns|a]'],
			'a type namespace' => ['svg|rect'],
			'a visual-picker path' => ['[["DIV",0,{}]]'],
			'a trailing combinator' => ['div >'],
			'a leading combinator' => ['> div'],
			'a trailing comma' => ['a,'],
			'nothing' => [''],
			'only whitespace' => ['   '],
			'a stray character' => ['div!'],
			'# alone' => ['#'],
			'. alone' => ['.'],
			'a comment' => ['a /* c */ b'],
			'a type starting with a digit' => ['123'],
			'an unterminated string' => ['[a="x]'],
			'the column combinator' => ['col || td'],
		];
	}

	#[DataProvider('unsupported')]
	public function testUnsupportedSyntaxThrows(string $selector)
	{	$document = Document::parse(self::PAGE);
		try
		{	$document->querySelector($selector);
			$this->fail('no exception for '.json_encode($selector));
		}
		catch (SelectorException $e)
		{	$this->assertStringContainsString(json_encode($selector, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), $e->getMessage());
		}
	}

	public function testTheMessageNamesTheOffendingPart()
	{	$this->expectExceptionMessage('":limit(2)"');
		Document::parse(self::PAGE)->querySelector('div:limit(2)');
	}

	public function testSelectorExceptionIsNotAPersonyzeException()
	{	try
		{	Document::parse(self::PAGE)->querySelector('a:hover');
			$this->fail('no exception');
		}
		catch (SelectorException $e)
		{	$this->assertInstanceOf(InvalidArgumentException::class, $e);
			$this->assertNotInstanceOf(PersonyzeException::class, $e);
		}
	}
}
