<?php
declare(strict_types=1);

/**
 * Sliding window limiter over a list of unix timestamps kept by the caller (the extension stores
 * them in the user's configuration). Protects the user's account and the instance if a script or a
 * stuck key repeats the request: at most 10 shares in any 60 seconds.
 */
final class GtsRateLimiter {
	/**
	 * @param list<int> $stamps previous post times
	 * @return array{0:bool,1:list<int>} [allowed, new list]
	 */
	public static function hit(array $stamps, int $now, int $max = 10, int $window = 60): array {
		// Forget shares older than the window (and impossible future stamps).
		$stamps = array_values(array_filter($stamps, static fn ($t) => is_int($t) && $t > $now - $window && $t <= $now));
		if (count($stamps) >= $max) {
			return [false, $stamps];
		}
		$stamps[] = $now;
		return [true, $stamps];
	}
}
