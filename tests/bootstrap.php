<?php

/*	Prefer composer's autoloader when the package has been installed, but do not require it:
	the point of a package with no runtime dependencies is that it can be checked out and
	tested anywhere, including a container that cannot reach packagist.
 */
$vendor = __DIR__.'/../vendor/autoload.php';
if (file_exists($vendor))
{	require_once $vendor;
	return;
}

spl_autoload_register
(	function (string $class)
	{	foreach (['Personyze\\Tests\\' => __DIR__.'/', 'Personyze\\' => __DIR__.'/../src/'] as $prefix => $dir)
		{	if (strpos($class, $prefix) === 0)
			{	$file = $dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
				if (file_exists($file))
				{	require_once $file;
				}
				return;
			}
		}
	}
);
