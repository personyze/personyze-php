<?php

namespace Personyze;

/**	APCu: shared by every request a PHP-FPM pool serves, and the cheapest cache there is. **/
final class ApcuCache implements Cache
{	public static function available(): bool
	{	return function_exists('apcu_enabled') && apcu_enabled();
	}

	public function get(string $key): mixed
	{	$value = apcu_fetch($key, $found);
		return $found ? $value : null;
	}

	public function set(string $key, mixed $value, int $ttl): void
	{	apcu_store($key, $value, $ttl);
	}
}
