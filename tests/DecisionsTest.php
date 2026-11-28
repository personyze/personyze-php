<?php

namespace Personyze\Tests;

use PHPUnit\Framework\TestCase;
use Personyze\Decisions;

class DecisionsTest extends TestCase
{	public function testHasIsThePredicateAServerSideTestIsWrittenAgainst()
	{	$decisions = new Decisions(['actions' => [['id' => 88], ['id' => 89, 'data' => ['data' => 'x']]]]);

		$this->assertTrue($decisions->has(88));
		$this->assertTrue($decisions->has(89));
		$this->assertFalse($decisions->has(90));
		$this->assertSame([88, 89], $decisions->actionIds());
	}

	public function testIdsArriveAsStringsFromJsonAndStillMatch()
	{	// Nothing in the protocol promises numeric JSON types forever, and `has('88')` would
		// be a maddening bug to find in a rendering branch.
		$decisions = new Decisions(['actions' => [['id' => '88']]]);
		$this->assertTrue($decisions->has(88));
	}

	public function testEmptyResultIsIndistinguishableFromNoActions()
	{	$none = Decisions::none();
		$empty = new Decisions(['session_id' => 'S1', 'actions' => []]);

		foreach ([$none, $empty] as $decisions)
		{	$this->assertTrue($decisions->isEmpty());
			$this->assertSame([], $decisions->actions());
			$this->assertSame([], $decisions->conditions());
			$this->assertSame([], $decisions->dismissActions());
			$this->assertFalse($decisions->has(88));
		}
		$this->assertSame([], $none->raw());
	}

	public function testMissingAndMalformedFieldsDoNotBlowUpARender()
	{	$decisions = new Decisions(['actions' => 'nonsense', 'dismiss_actions' => null, 'session_id' => '']);

		$this->assertSame([], $decisions->actions());
		$this->assertSame([], $decisions->dismissActions());
		$this->assertNull($decisions->sessionId());
		$this->assertNull($decisions->cacheVersion());
	}

	public function testFirstOfIsTheShapeOfATestWithOneActionPerArm()
	{	$decisions = new Decisions(['actions' => [['id' => 89], ['id' => 77]]]);

		$this->assertSame(89, $decisions->firstOf([88, 89, 77]));
		$this->assertNull($decisions->firstOf([1, 2]));
		$this->assertNull(Decisions::none()->firstOf([88]));
	}

	public function testDataForIsTheActionsPerUserContent()
	{	$decisions = new Decisions(['actions' => [['id' => 88, 'data' => ['html' => 'Hi, Ann']], ['id' => 89]]]);

		$this->assertSame(['html' => 'Hi, Ann'], $decisions->dataFor(88));
		$this->assertNull($decisions->dataFor(89), 'no data');
		$this->assertNull($decisions->dataFor(90), 'not decided');
	}

	public function testConditionIdsAndHandoff()
	{	$handoff = ['js' => '_S_T.log_visit()', 'sr' => 1, 'uid' => 5, 'st' => 1, 'ls' => 1, 'si' => 1, 'now' => 2, 'bh' => '491', 'hs' => 0];
		$decisions = new Decisions(['conditions' => [['id' => '42'], ['id' => 43], 'junk'], 'handoff' => $handoff]);

		$this->assertSame([42, 43], $decisions->conditionIds());
		$this->assertSame($handoff, $decisions->handoff());
		$this->assertNull((new Decisions(['handoff' => null]))->handoff(), 'a bot gets no handoff');
	}

	/**	The answer's visitor: `pz_visitor_id`, or - from a server before protocol 2, which names it
		nowhere else - field 1 of its session (SPEC section 1, "The server first").
	 **/
	public function testTheVisitorIsPzVisitorIdElseFieldOneOfTheSession()
	{	$session = '1786219502 777001234 103 1 1786219502 0 491 0';
		$this->assertSame('9223372036854775807', (new Decisions(['session_id' => $session, 'pz_visitor_id' => '9223372036854775807']))->visitorId());
		$this->assertSame('777001234', (new Decisions(['session_id' => $session]))->visitorId());
		$this->assertNull((new Decisions(['session_id' => '1786219502 0777001234 103 1 1786219502 0 491 0']))->visitorId());
		$this->assertNull((new Decisions([]))->visitorId());
	}

	public function testAFailureIsEmptyAndSaysWhy()
	{	$error = new \RuntimeException('down');
		$failed = Decisions::fromFailure($error);

		$this->assertTrue($failed->isEmpty());
		$this->assertTrue($failed->failed());
		$this->assertSame($error, $failed->error());
		$this->assertFalse(Decisions::none()->failed());
	}

	public function testRawIsThePassThroughForAnythingNotModelled()
	{	$body = ['session_id' => 'S1', 'something_new' => ['a' => 1]];
		$this->assertSame($body, (new Decisions($body))->raw());
	}
}
