<?php

namespace Personyze\Tests;

use PHPUnit\Framework\TestCase;
use Personyze\Inject;
use Personyze\Placeholder;
use Personyze\Unit;

/**	Content injection - no network. The placement rules are the browser tag's (`do_put_html` in
	stat-track-lib), so each test names the rule it holds; they are the Node SDK's tests
	(src/sdk/node/test/inject.test.js), case for case.
 **/
class InjectTest extends TestCase
{	const PAGE = "<!doctype html><html><head><title>T</title></head><body>\n<header><nav class=main>Default <b>nav</b></nav></header>\n<div id=\"hero\">Default hero</div>\n<p name=\"slot\">x</p>\n<img src=\"banner.png\" alt=\"\">\n</body></html>";

	private static function placeholder(int $id, string $htmlId, array $extra = []): Placeholder
	{	return new Placeholder
		(	$id,
			"p$id",
			$htmlId,
			$extra['unitsCountMax'] ?? 1,
			$extra['where'] ?? 'inside',
			$extra['addElem'] ?? 'font',
			$extra['styleEmpty'] ?? '',
			$extra['styleOccupied'] ?? '',
			$extra['hasSpots'] ?? false,
		);
	}

	private static function unit(int $actionId, string $html, array $placeholders, int $order = 999): Unit
	{	return new Unit($actionId, $html, $placeholders, $order);
	}

	private static function fill(string $page, array $units, bool $mark = false): array
	{	return Inject::page($page, $units, $mark);
	}

	public function testInsideIsTheDefaultAndEverythingElseStaysByteForByte()
	{	['html' => $html, 'report' => $report] = self::fill(self::PAGE, [self::unit(1, '<b>Hi</b>', [self::placeholder(10, '#hero')])]);
		$this->assertSame(str_replace('<div id="hero">Default hero</div>', '<div id="hero"><b>Hi</b></div>', self::PAGE), $html);
		$this->assertSame(['injected' => [['actionId' => 1, 'placeholderId' => 10]], 'skipped' => []], $report);
	}

	public function testABareWordIsATagNameAnIdOrANameAttribute()
	{	$this->assertStringContainsString('<div id="hero"><i>A</i></div>', self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [self::placeholder(10, 'hero')])])['html']);
		$this->assertStringContainsString('<p name="slot"><i>A</i></p>', self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [self::placeholder(10, 'slot')])])['html']);
		// "header nav" has no CSS punctuation, so it becomes `header nav,#header nav,*[name="header
		// nav"]` - and the first is a descendant selector.
		$this->assertStringContainsString('<nav class=main><i>A</i></nav>', self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [self::placeholder(10, 'header nav')])])['html']);
	}

	public function testBeforeAfterAndReplaceComeFromHtmlChange()
	{	$at = fn(string $where) => self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [self::placeholder(10, '#hero', ['where' => $where])])])['html'];
		$this->assertStringContainsString('<i>A</i><div id="hero">Default hero</div>', $at('before'));
		$this->assertStringContainsString('<div id="hero">Default hero</div><i>A</i>', $at('after'));
		$this->assertStringContainsString("\n<i>A</i>\n<p name", $at('replace'));
		$this->assertSame(['after', 'div'], Inject::parseHtmlChange("{ae_where:'after', add_elem:'div'}"));
		$this->assertSame(['inside', 'font'], Inject::parseHtmlChange(''));
		// As the panel saves it.
		$this->assertSame(['after', 'div'], Inject::parseHtmlChange('{"ae_where":"after","add_elem":"div"}'));
		$this->assertSame(['replace', 'font'], Inject::parseHtmlChange('{"ae_where": "replace"}'));
	}

	public function testAPlaceholderWithPagesOrSpotsIsLeftToTheTag()
	{	$spots = self::placeholder(10, '#hero', ['hasSpots' => true]);
		$reason = 'placeholder 10 shows in different places on different pages, which needs the browser tag';
		['html' => $html, 'report' => $report] = self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [$spots, self::placeholder(11, 'slot')])]);
		$this->assertSame(self::PAGE, $html);
		$this->assertSame(['injected' => [], 'skipped' => [['actionId' => 1, 'reason' => $reason]]], $report);
		// A plain one before it is still filled: the tag tries it first too.
		['report' => $report] = self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [self::placeholder(11, 'slot'), $spots])]);
		$this->assertSame(['injected' => [['actionId' => 1, 'placeholderId' => 11]], 'skipped' => []], $report);
		$row = ['id' => 10, 'html_id' => '#hero'];
		$this->assertTrue(Placeholder::fromRow($row + ['html_change' => '{"ae_where":"after","add_elem":"div","pages":["*/product/*"]}'])->hasSpots);
		$this->assertTrue(Placeholder::fromRow($row + ['html_change' => '{"ae_where":"after","spots":[{"pages":["group:7"],"html_id":"#b","ae_where":"after"}]}'])->hasSpots);
		foreach (['', "{ae_where:'after', add_elem:'div'}", '{"ae_where":"after","add_elem":"div"}', '{"pages":[],"spots":[]}', '{"spots":"x"}', 'null', '[1]'] as $plain)
		{	$this->assertFalse(Placeholder::fromRow($row + ['html_change' => $plain])->hasSpots, $plain);
		}
	}

	public function testAnImageIsAlwaysReplacedUnlessBeforeOrAfter()
	{	$this->assertStringContainsString("\n<i>A</i>\n</body>", self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [self::placeholder(10, 'img')])])['html']);
		$this->assertStringContainsString('<img src="banner.png" alt=""><i>A</i>', self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [self::placeholder(10, 'img', ['where' => 'after'])])])['html']);
	}

	public function testOneTopLevelNodeGoesInAsItIsMoreAreWrapped()
	{	$this->assertStringContainsString('<div id="hero"><font>text <b>and</b> more</font></div>', self::fill(self::PAGE, [self::unit(1, 'text <b>and</b> more', [self::placeholder(10, '#hero')])])['html']);
		$this->assertStringContainsString('</div><div><b>1</b><b>2</b></div>', self::fill(self::PAGE, [self::unit(1, '<b>1</b><b>2</b>', [self::placeholder(10, '#hero', ['addElem' => 'div', 'where' => 'after'])])])['html']);
	}

	public function testUnitsCountMaxIsFilledInPlaceholderOrder()
	{	$p = self::placeholder(10, '#hero', ['unitsCountMax' => 2]);
		['html' => $html, 'report' => $report] = self::fill(self::PAGE, [self::unit(3, '<i>3</i>', [$p]), self::unit(1, '<i>1</i>', [$p], 5), self::unit(2, '<i>2</i>', [$p], 1)]);
		$this->assertStringContainsString('<div id="hero"><i>2</i><i>1</i></div>', $html);
		$this->assertSame([1, 2], array_column($report['injected'], 'actionId'));
		$this->assertSame([['actionId' => 3, 'reason' => 'placeholder 10 is full (2)']], $report['skipped']);
	}

	public function testAnActionGoesIntoTheFirstOfItsPlaceholdersThatResolves()
	{	['html' => $html, 'report' => $report] = self::fill(self::PAGE, [self::unit(1, '<i>A</i>', [self::placeholder(10, '#absent'), self::placeholder(11, '#hero'), self::placeholder(12, 'slot')])]);
		$this->assertStringContainsString('<div id="hero"><i>A</i></div>', $html);
		$this->assertStringContainsString('<p name="slot">x</p>', $html);
		$this->assertSame([['actionId' => 1, 'placeholderId' => 11]], $report['injected']);
	}

	public function testStyleOverridesAreMergedWithTheElementsOwnStyle()
	{	$page = '<div id="hero" style="color:red">x</div><div id="b">y</div>';
		['html' => $html] = self::fill
		(	$page,
			[	self::unit(1, '<i>A</i>', [self::placeholder(10, '#hero', ['styleEmpty' => 'min-height:2em', 'styleOccupied' => 'border:1px solid "x"'])]),
				self::unit(2, '<i>B</i>', [self::placeholder(11, '#b', ['styleOccupied' => 'padding:1em'])]),
			]
		);
		$this->assertSame('<div id="hero" style="color:red; min-height:2em; border:1px solid &quot;x&quot;"><i>A</i></div><div id="b" style="padding:1em"><i>B</i></div>', $html);
	}

	public function testSkippedWithTheReason()
	{	['html' => $html, 'report' => $report] = self::fill
		(	self::PAGE.'<input name=q>',
			[	self::unit(1, '<i>A</i>', []),
				self::unit(2, '<i>A</i>', [self::placeholder(10, "div:text_child_contains('x')")]),
				self::unit(3, '<i>A</i>', [self::placeholder(11, '[["DIV",0,{}]]')]),
				self::unit(4, '<i>A</i>', [self::placeholder(12, 'q')]),
				self::unit(5, '<i>A</i>', [self::placeholder(13, '#nowhere')]),
			]
		);
		$this->assertSame(self::PAGE.'<input name=q>', $html);
		$this->assertSame([], $report['injected']);
		$reasons = array_column($report['skipped'], 'reason', 'actionId');
		$this->assertMatchesRegularExpression('/popup or overlay/', $reasons[1]);
		$this->assertMatchesRegularExpression('/syntax only the browser tag supports/', $reasons[2]);
		$this->assertMatchesRegularExpression('/visual-picker path/', $reasons[3]);
		$this->assertMatchesRegularExpression('/<input>/', $reasons[4]);
		$this->assertMatchesRegularExpression('/nothing on the page matches/', $reasons[5]);
	}

	public function testNestedPlaceholdersTheOneFilledFirstWins()
	{	$page = '<div id=outer><div id=inner>x</div></div>';
		$outer = self::unit(1, '<i>O</i>', [self::placeholder(10, '#outer')]);
		$inner = self::unit(2, '<i>I</i>', [self::placeholder(11, '#inner')]);
		$first = self::fill($page, [$outer, $inner]);
		$this->assertSame('<div id=outer><i>O</i></div>', $first['html']);
		$this->assertSame([['actionId' => 1, 'placeholderId' => 10]], $first['report']['injected']);
		$this->assertMatchesRegularExpression('/filled first/', $first['report']['skipped'][0]['reason']);
		// Ordered the other way, the inner fills and the outer must leave it alone.
		$second = self::fill($page, [self::unit(1, '<i>O</i>', [self::placeholder(10, '#outer')], 2), self::unit(2, '<i>I</i>', [self::placeholder(11, '#inner')], 1)]);
		$this->assertSame('<div id=outer><div id=inner><i>I</i></div></div>', $second['html']);
	}

	public function testRenderActionIsBeginDataEndAndRefusesTemplates()
	{	$row = ['id' => 7, 'content_type' => 'text/html', 'content_param' => 'html', 'content_begin' => '<div class="x-${action_id}">', 'content_end' => '</div>'];
		$this->assertSame(['html' => '<div class="x-7">Hello</div>'], Inject::renderAction($row, ['html' => 'Hello']));
		$this->assertMatchesRegularExpression('/template/', Inject::renderAction(['content_begin' => '<div class="$responsive">'] + $row, ['html' => 'x'])['skip']);
		$this->assertSame(['html' => '<div class="$responsive">x</div>'], Inject::renderAction(['content_begin' => '<div class="$responsive">'] + $row, ['html' => 'x'], true), 'with the tag on the page a template goes in');
		$this->assertMatchesRegularExpression('/client-side substitution/', Inject::renderAction(['content_begin' => '<b>${user:name}</b>', 'content_end' => ''] + $row, [])['skip']);
		$this->assertMatchesRegularExpression('/not HTML/', Inject::renderAction(['content_type' => 'application/json'] + $row, [])['skip']);
		$this->assertMatchesRegularExpression('/empty/', Inject::renderAction(['content_begin' => ' ', 'content_end' => ''] + $row, [])['skip']);
	}

	public function testAnEmptyPlaceholderKeepsItsClosingTag()
	{	$this->assertSame('<div id="hero"><i>A</i></div><p>after</p>', self::fill('<div id="hero"></div><p>after</p>', [self::unit(1, '<i>A</i>', [self::placeholder(10, '#hero')])])['html']);
	}

	public function testThePageIsReadAsABrowserBuildsIt()
	{	$fill = fn(string $page) => self::fill($page, [self::unit(1, '<i>A</i>', [self::placeholder(10, '#hero')])])['html'];
		$this->assertSame('<pre>code <span id="hero"><i>A</i></span></pre>', $fill('<pre>code <span id="hero">x</span></pre>'));
		$this->assertSame('<noscript><div id="hero">old</div></noscript><div id="hero"><i>A</i></div>', $fill('<noscript><div id="hero">old</div></noscript><div id="hero">live</div>'));
		$this->assertSame('<textarea><div id="hero">typed</div></textarea><div id="hero"><i>A</i></div>', $fill('<textarea><div id="hero">typed</div></textarea><div id="hero">live</div>'));
		$this->assertSame('<script>var s = "<div id=\'hero\'>";</script><div id="hero"><i>A</i></div>', $fill('<script>var s = "<div id=\'hero\'>";</script><div id="hero">live</div>'));
	}

	public function testAnImplicitlyClosedPlaceholderIsFilledUpToWhereItEnds()
	{	// A browser ends the <p> where the <div> begins; so does the fill.
		$this->assertSame('<p id="hero"><i>A</i><div>next</div>', self::fill('<p id="hero">old<div>next</div>', [self::unit(1, '<i>A</i>', [self::placeholder(10, '#hero')])])['html']);
	}

	public function testAnElementThePageDoesNotWriteIsNoTarget()
	{	// A browser adds the <body>; there is no tag in the text to fill.
		$page = '<!doctype html><title>T</title><p>x</p>';
		['html' => $html, 'report' => $report] = self::fill($page, [self::unit(1, '<i>A</i>', [self::placeholder(10, 'body', ['where' => 'before'])])]);
		$this->assertSame($page, $html);
		$this->assertMatchesRegularExpression('/only implied/', $report['skipped'][0]['reason']);
	}

	public function testABodyThatGoesOnPastItsEndTagIsNotFilledFromInside()
	{	// The browser puts the <p> after </body> into the body, and the tag would remove it with the
		// rest; a splice up to </body> would leave it.
		$page = '<html><body id="b"><p>x</p></body><p>after</p></html>';
		['html' => $html, 'report' => $report] = self::fill($page, [self::unit(1, '<i>A</i>', [self::placeholder(10, '#b')])]);
		$this->assertSame($page, $html);
		$this->assertMatchesRegularExpression('/past its end tag/', $report['skipped'][0]['reason']);
		$this->assertSame('<html><i>A</i><body id="b"><p>x</p></body><p>after</p></html>', self::fill($page, [self::unit(1, '<i>A</i>', [self::placeholder(10, '#b', ['where' => 'before'])])])['html']);
	}

	public function testMarkedForTheTagReplaceHidesThePlaceholder()
	{	// The tag finds the place through the hidden element and does the replacing itself.
		$p = self::placeholder(10, '#hero', ['where' => 'replace', 'addElem' => 'div']);
		['html' => $html] = self::fill('<div id="hero">Default</div>', [self::unit(7, 'a <b>b</b>', [$p])], true);
		$this->assertSame('<div data-pz-action="7" data-pz-order="999">a <b>b</b></div><div id="hero" style="display:none">Default</div>', $html);
	}

	public function testTheHeadInsertionOpensHeadEvenWithAPlaceholderThere()
	{	$page = '<html><head><title id="t">T</title></head><body><div id="hero">x</div></body></html>';
		$result = Inject::page($page, [self::unit(1, '<i>A</i>', [self::placeholder(10, '#hero')]), self::unit(2, 'T2', [self::placeholder(11, '#t', ['where' => 'before'])])], false, '<script>H</script>');
		$this->assertSame('<html><head><script>H</script>T2<title id="t">T</title></head><body><div id="hero"><i>A</i></div></body></html>', $result['html']);
		$this->assertSame('<script>H</script>no head', Inject::page('no head', [], false, '<script>H</script>')['html']);
		$this->assertSame('<html lang=en><script>H</script><body></body></html>', Inject::page('<html lang=en><body></body></html>', [], false, '<script>H</script>')['html']);
	}
}
