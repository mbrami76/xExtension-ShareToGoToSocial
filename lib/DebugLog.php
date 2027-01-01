<?php
declare(strict_types=1);

/**
 * Optional debug log the user can switch on in the settings to report a problem.
 *
 * Privacy by construction, not by discipline: event() accepts only a fixed list of event codes and
 * only integer or boolean values. A string can not be logged at all, so no instance address, user
 * name, token, article title, post text or server error message can ever reach the file.
 * What is recorded: UTC time, an event code and small numbers (HTTP status, cURL error number,
 * duration in ms, counters). The file lives in the FreshRSS user's own data directory, is capped in
 * size, is shown in the settings page so the user can copy it into a report, and is deleted when
 * the option is switched off or the log is cleared.
 */
final class GtsDebugLog {
	/** Every event the extension can write; anything else is ignored. */
	public const CODES = [
		'config.saved', 'config.url_rejected', 'config.migrated', 'config.test',
		'http', 'limit.read', 'verify.result', 'post.result',
		'preview.ok', 'preview.fail', 'share.invalid', 'share.rate_limited', 'share.ok', 'share.fail', 'guard.denied',
	];
	private const MAX_BYTES = 262144;

	private static ?string $file = null;

	/** Turns logging on for this request (null = off). */
	public static function enable(?string $file): void {
		self::$file = $file;
	}

	/**
	 * Writes one line: "2027-01-01T12:00:00Z http status=200 errno=0 ms=42".
	 * @param array<string,int|bool> $data small facts; keys [a-z_]{1,20}; any non-int/non-bool value is dropped
	 */
	public static function event(string $code, array $data = []): void {
		if (self::$file === null || !in_array($code, self::CODES, true)) {
			return;
		}
		$parts = [];
		foreach ($data as $k => $v) {
			if (!is_string($k) || preg_match('/^[a-z_]{1,20}$/', $k) !== 1) {
				continue;
			}
			if (is_bool($v)) {
				$parts[] = $k . '=' . ($v ? 'yes' : 'no');
			} elseif (is_int($v)) {
				$parts[] = $k . '=' . $v;
			}
		}
		$line = gmdate('Y-m-d\TH:i:s\Z') . ' ' . $code . ($parts === [] ? '' : ' ' . implode(' ', $parts)) . "\n";
		// A failing debug log must never break sharing: every file error is ignored.
		if (@filesize(self::$file) > self::MAX_BYTES) {
			$tail = @file_get_contents(self::$file, false, null, -(int)(self::MAX_BYTES / 2));
			@file_put_contents(self::$file, is_string($tail) ? $tail : '', LOCK_EX);
		}
		@file_put_contents(self::$file, $line, FILE_APPEND | LOCK_EX);
	}

	/** Content of the log file for display ('' when there is none). */
	public static function read(string $file): string {
		$s = @file_get_contents($file);
		return is_string($s) ? $s : '';
	}

	public static function delete(string $file): void {
		@unlink($file);
	}
}
