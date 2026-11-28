<?php

namespace Personyze;

/**	A cache in files: one per entry, in a directory only this process's user can read or write.

	What it holds goes into pages as HTML. On a shared host the system temp directory is shared with
	every other account on the machine, and an entry someone else could write is a way to put script
	into this site's pages. So the directory is created private (0700), and it is used only while it
	is a real directory - not a link - owned by this user and closed to everybody else. Otherwise
	this cache holds nothing and every page fetches afresh: slower, never wrong.
 **/
final class FileCache implements Cache
{	private string $dir;

	private ?bool $usable = null;

	/**	@param string|null $dir Default: `personyze-cache-<uid>` in the system temp directory. **/
	public function __construct(?string $dir = null)
	{	$this->dir = rtrim($dir ?? sys_get_temp_dir().'/personyze-cache-'.self::uid(), '/');
	}

	public function get(string $key): mixed
	{	if (!$this->usable())
		{	return null;
		}
		$text = @file_get_contents($this->file($key));
		if ($text === false)
		{	return null;
		}
		$entry = @unserialize($text, ['allowed_classes' => false]);
		if (!is_array($entry) or ($entry['expires'] ?? 0) < time())
		{	return null;
		}
		return $entry['value'] ?? null;
	}

	public function set(string $key, mixed $value, int $ttl): void
	{	if (!$this->usable())
		{	return;
		}
		$file = $this->file($key);
		// Written aside and renamed into place, so a reader sees the old entry or the new one,
		// never half of one.
		$temp = $file.'.'.bin2hex(random_bytes(4));
		if (@file_put_contents($temp, serialize(['expires' => time() + $ttl, 'value' => $value])) === false)
		{	return;
		}
		@chmod($temp, 0600);
		if (!@rename($temp, $file))
		{	@unlink($temp);
		}
	}

	private function file(string $key): string
	{	return $this->dir.'/'.sha1($key).'.cache';
	}

	private function usable(): bool
	{	if ($this->usable === null)
		{	if (!is_dir($this->dir) and !is_link($this->dir))
			{	@mkdir($this->dir, 0700, true);
			}
			clearstatcache(true, $this->dir);
			$this->usable = is_dir($this->dir) && !is_link($this->dir) && is_writable($this->dir);
			if ($this->usable and function_exists('posix_geteuid'))
			{	$this->usable = fileowner($this->dir) === posix_geteuid() && (fileperms($this->dir) & 0077) === 0;
			}
		}
		return $this->usable;
	}

	private static function uid(): string
	{	return function_exists('posix_geteuid') ? (string)posix_geteuid() : (string)getmyuid();
	}
}
