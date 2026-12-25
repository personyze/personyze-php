<?php

namespace Personyze;

/**	Where on a page an action's content goes, as `GET /rest/placeholders` describes it. **/
final class Placeholder
{	public function __construct
	(	public int $id,
		public string $name,
		/**	The selector: a bare word, CSS, or a visual-picker path (a JSON array). **/
		public string $htmlId,
		public int $unitsCountMax = 1,
		/**	inside, before, after or replace. **/
		public string $where = 'inside',
		/**	The wrapper for content of more than one node. The tag's own default is `font`. **/
		public string $addElem = 'font',
		public string $styleEmpty = '',
		public string $styleOccupied = '',
		/**	It shows on some pages only, or at a different element on different pages. Which of them
			is this page's, only the browser tag decides - see `Inject::allocate()`.
		 **/
		public bool $hasSpots = false,
	)
	{
	}

	public static function fromRow(array $row): self
	{	$htmlChange = (string)($row['html_change'] ?? '');
		[$where, $addElem] = Inject::parseHtmlChange($htmlChange);
		return new self
		(	(int)($row['id'] ?? 0),
			(string)($row['name'] ?? ''),
			(string)($row['html_id'] ?? ''),
			(int)($row['units_count_max'] ?? 1),
			$where,
			$addElem,
			trim((string)($row['style_override_empty'] ?? '')),
			trim((string)($row['style_override_occupied'] ?? '')),
			Inject::htmlChangeHasSpots($htmlChange),
		);
	}
}
