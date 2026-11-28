<?php

/**	Just enough of WordPress for `Personyze\Framework\WordPress`: hooks are recorded and run by
	the test, and the conditional tags answer what the test sets in `$GLOBALS['wp_test']`.
 **/

if (!function_exists('add_action'))
{	function add_action(string $hook, callable $callback, int $priority = 10): void
	{	$GLOBALS['wp_test']['actions'][$hook][] = [$priority, $callback];
	}

	function is_admin(): bool
	{	return $GLOBALS['wp_test']['admin'] ?? false;
	}

	function wp_doing_ajax(): bool
	{	return $GLOBALS['wp_test']['ajax'] ?? false;
	}

	function wp_doing_cron(): bool
	{	return false;
	}

	function is_feed(): bool
	{	return $GLOBALS['wp_test']['feed'] ?? false;
	}

	function is_robots(): bool
	{	return false;
	}

	function is_trackback(): bool
	{	return false;
	}

	function get_current_user_id(): int
	{	return $GLOBALS['wp_test']['user'] ?? 0;
	}
}
