<?php

namespace Personyze;

/**	One decided action as the page should hold it: its HTML for this visitor, and the placeholders
	it may go into, in the order the tag would try them.
 **/
final class Unit
{	/**	@param Placeholder[] $placeholders **/
	public function __construct
	(	public int $actionId,
		public string $html,
		public array $placeholders,
		/**	`placeholder_order`; 999, the tracker's default, when the action has none. **/
		public int $order = Inject::DEFAULT_ORDER,
	)
	{
	}
}
