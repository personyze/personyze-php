<?php

namespace Personyze\Tests\Support;

use PHPUnit\Framework\SkippedWithMessageException;

/**	The server's expected answers for visitor ids (app-service mod_user_id/private/user_id_vectors.json),
	which `user_id.ts` and every twin of it are checked against: `fromBytes` (8 bytes, as hex, to an id
	or null - the 64-bit mint) and `sdkV1` (a `user_id` to the visitor version 1 keys it as).

	Read from the repository rather than copied: a copy would agree with itself after the server's
	changed. This SDK outside the repository has none, and those tests are skipped.
 **/
final class UserIdVectors
{	const FILE = __DIR__.'/../../../../app-service/private/mod_user_id/private/user_id_vectors.json';

	/** @return array<int, array{0: mixed, 1: ?string}> */
	public static function get(string $name): array
	{	if (!is_file(self::FILE))
		{	throw new SkippedWithMessageException('The server\'s user_id_vectors.json is not here: the SDK outside the Personyze repository');
		}
		$vectors = json_decode((string)file_get_contents(self::FILE), true);
		if (!isset($vectors[$name]) or !is_array($vectors[$name]) or !$vectors[$name])
		{	throw new \RuntimeException("user_id_vectors.json has no \"$name\" vectors");
		}
		return $vectors[$name];
	}
}
