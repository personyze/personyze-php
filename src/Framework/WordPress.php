<?php

namespace Personyze\Framework;

use Personyze\Client;
use Personyze\Page;

/**	`Page` on a WordPress site, from a plugin or `wp-content/mu-plugins/personyze.php`:

		require __DIR__.'/personyze/vendor/autoload.php';
		Personyze\Framework\WordPress::start(new Personyze\Client(PERSONYZE_API_KEY), ['tracker' => true]);

	Each page a visitor sees - not the admin, not AJAX, REST, cron, feeds or robots.txt - is decided
	as WordPress starts on it (`template_redirect`, before the theme writes anything), and goes out
	with the content in its placeholders. A logged-in user is the visitor by their WordPress id;
	anyone else is anonymous. Themes can branch on the decision:

		if (Personyze\Page::current()?->decisions()->has(88)) { ... }

	With `tracker`, remove the Personyze snippet the site pasted, or the plugin that adds it: the
	page carries the tag itself, with the visit handed over.
 **/
final class WordPress
{	/**	@param array $options `Page` options. `user_id` defaults to the logged-in user. **/
	public static function start(Client $client, array $options = []): void
	{	add_action
		(	'template_redirect',
			function () use ($client, $options)
			{	if (is_admin() or wp_doing_ajax() or wp_doing_cron() or is_feed() or is_robots() or is_trackback() or (defined('REST_REQUEST') and REST_REQUEST))
				{	return;
				}
				if (!array_key_exists('user_id', $options))
				{	$options['user_id'] = get_current_user_id() ?: null;
				}
				Page::start($client, $options);
			},
			// Before other template_redirect work - a redirect of its own, say, which leaves nothing to
			// personalize but still has the decision collected for its session.
			0
		);
	}
}
