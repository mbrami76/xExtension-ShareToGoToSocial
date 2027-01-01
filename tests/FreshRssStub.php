<?php
declare(strict_types=1);
// Test double for FreshRSS's HTTP client. It mirrors only the part of the contract the extension relies on:
// the same signature and result shape as FreshRSS_http_Util::httpGet(), internal cURL options passed as the
// fifth argument, an empty body for a non-2xx answer, status 0 for a network failure, -500 for a refused address.
// Address checks, redirects and proxy are FreshRSS's job and are not reproduced here.
final class FreshRSS_http_Util {
	/** Addresses the stub refuses, like the internal host allowlist would (host:port). @var list<string> */
	public static array $refuse = [];
	/** Last options received, for assertions. @var array<int,mixed> */
	public static array $lastOptions = [];

	/** @return array{body:string,effective_url:string,redirect_count:int,fail:bool,status:int,error:string,method:string} */
	public static function httpGet(string $url, ?string $cachePath = null, string $type = 'html', array $attributes = [], array $curl_options = [], bool $allowInternalHosts = false): array {
		self::$lastOptions = $curl_options;
		$p = parse_url($url);
		$hp = ($p['host'] ?? '') . ':' . ($p['port'] ?? 443);
		if (in_array($hp, self::$refuse, true)) {
			return ['body' => '', 'effective_url' => '', 'redirect_count' => 0, 'fail' => true, 'status' => -500, 'error' => '', 'method' => 'GET'];
		}
		$ch = curl_init($url);
		curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false] + $curl_options);
		$body = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$err = curl_error($ch);
		curl_close($ch);
		$fail = $body === false || $status < 200 || $status >= 300;
		return ['body' => $fail ? '' : (string)$body, 'effective_url' => $url, 'redirect_count' => 0, 'fail' => $fail, 'status' => $status,
			'error' => $err, 'method' => isset($curl_options[CURLOPT_POSTFIELDS]) ? 'POST' : 'GET'];
	}
}
