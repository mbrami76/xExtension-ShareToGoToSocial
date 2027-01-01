<?php
declare(strict_types=1);

require_once __DIR__ . '/DebugLog.php';

/**
 * Minimal GoToSocial client (Mastodon-compatible API) on top of FreshRSS's own HTTP client,
 * FreshRSS_http_Util::httpGet().
 *
 * Why FreshRSS's client and not cURL directly: it already implements what a server that connects
 * to user-supplied addresses needs, and the FreshRSS administrator controls it in one place:
 * the internal host allowlist (private and reserved addresses are refused unless the admin allows
 * them), DNS pinning against rebinding, the system proxy and timeouts, Retry-After handling and
 * redirects checked hop by hop (the Authorization header is dropped when a redirect leaves the
 * origin). This class only checks the shape of the URL the user typed and maps the answers to
 * short, token-free messages.
 */
final class GtsClient {
	/** Normalised base URL, e.g. https://social.example.org (no trailing slash). */
	private string $base;

	/**
	 * @param array{allow_http?:bool} $opts allow_http exists for the test harness only, the UI never sets it.
	 * @throws InvalidArgumentException
	 */
	public function __construct(string $baseUrl, private string $token = '', array $opts = []) {
		$this->base = self::validateBaseUrl($baseUrl, (bool)($opts['allow_http'] ?? false))['base'];
	}

	/**
	 * Checks the shape of an instance URL. Static so the settings page can reject a bad URL before
	 * anything is saved. Which addresses may be contacted is not decided here but by FreshRSS
	 * (internal host allowlist) when the request is made.
	 *
	 * @param bool $allowHttp tests only: accept plain http
	 * @return array{base:string,host:string,port:int,tls:bool}
	 * @throws InvalidArgumentException
	 */
	public static function validateBaseUrl(string $url, bool $allowHttp = false): array {
		// Scheme and host are mandatory, https is mandatory (the token travels in a header).
		$url = trim($url);
		$p = parse_url($url);
		if ($p === false || !isset($p['scheme'], $p['host'])) {
			throw new InvalidArgumentException('Instance URL is not valid.');
		}
		$scheme = strtolower($p['scheme']);
		if ($scheme !== 'https' && !($allowHttp && $scheme === 'http')) {
			throw new InvalidArgumentException('Instance URL must use https.');
		}
		// Credentials, query or fragment in the URL are never legitimate for an instance base address
		// and are a classic way to smuggle a request to a different host.
		if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
			throw new InvalidArgumentException('Instance URL must not contain credentials, query or fragment.');
		}
		// Only characters valid in a host name or IP literal (IPv6 brackets stripped).
		$host = strtolower(trim($p['host'], '[]'));
		if ($host === '' || preg_match('/^[a-z0-9.\-:]+$/', $host) !== 1) {
			throw new InvalidArgumentException('Instance host name is not valid.');
		}
		$tls = $scheme === 'https';
		$port = (int)($p['port'] ?? ($tls ? 443 : 80));
		if ($port < 1 || $port > 65535) {
			throw new InvalidArgumentException('Instance port is not valid.');
		}
		$path = rtrim($p['path'] ?? '', '/');
		$hostPart = str_contains($host, ':') ? '[' . $host . ']' : $host;
		$defPort = $tls ? 443 : 80;
		return [
			'base' => $scheme . '://' . $hostPart . ($port !== $defPort ? ':' . $port : '') . $path,
			'host' => $host, 'port' => $port, 'tls' => $tls,
		];
	}

	public function base(): string {
		return $this->base;
	}

	/**
	 * One HTTP call to the instance through FreshRSS's HTTP client. Returns the status and the
	 * decoded JSON body (or null). FreshRSS returns no body for a non-2xx answer, so the
	 * instance's own error text is not available; the status code is mapped to a hint instead.
	 *
	 * @param array<string,string>|null $form form fields for a POST body
	 * @param bool $auth send the Bearer token (false for public endpoints such as /api/v2/instance)
	 * @param array<string,string> $headers
	 * @return array{status:int,json:array<mixed>|null}
	 * @throws RuntimeException with a safe message
	 */
	public function request(string $method, string $path, ?array $form = null, bool $auth = true, array $headers = []): array {
		if ($method !== 'GET' && $method !== 'POST') {
			throw new RuntimeException('Unsupported HTTP method.');
		}
		$h = ['Accept: application/json'];
		if ($auth) {
			if ($this->token === '') {
				throw new RuntimeException('No access token configured.');
			}
			$h[] = 'Authorization: Bearer ' . $this->token;
		}
		foreach ($headers as $k => $val) {
			$h[] = $k . ': ' . $val;
		}
		// Internal options of the FreshRSS client: headers, timeout, POST body. Redirects, address
		// checks and the proxy are handled by FreshRSS itself.
		$opt = [CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5];
		if ($method === 'POST') {
			$opt[CURLOPT_POST] = true;
			$opt[CURLOPT_POSTFIELDS] = http_build_query($form ?? []);
		}
		$t0 = microtime(true);
		$r = FreshRSS_http_Util::httpGet($this->base . $path, null, 'json', [], $opt);
		$status = (int)$r['status'];
		// Debug log: status and duration only, never URL, host or body.
		GtsDebugLog::event('http', ['status' => $status, 'ms' => (int)round((microtime(true) - $t0) * 1000)]);
		// FreshRSS uses negative pseudo-statuses (-500 refused by a security check or unresolvable,
		// -429 waiting for a Retry-After period); 0 is a network or TLS failure.
		if ($status === -429) {
			throw new RuntimeException('The instance asked to slow down (Retry-After), try again later.');
		}
		if ($status === -500) {
			throw new RuntimeException('FreshRSS refused the request: the instance address is not resolvable or not allowed. For an instance on a private address the FreshRSS administrator must add it to the internal host allowlist.');
		}
		if ($status <= 0) {
			throw new RuntimeException('Could not reach the instance (network or TLS error).');
		}
		$json = json_decode($r['body'], true);
		return ['status' => $status, 'json' => is_array($json) ? $json : null];
	}

	/** Character limit from /api/v2/instance (falls back to v1, then 5000). */
	public function maxCharacters(): int {
		foreach (['/api/v2/instance', '/api/v1/instance'] as $path) {
			try {
				$r = $this->request('GET', $path, null, false);
			} catch (RuntimeException) {
				continue;
			}
			$n = $r['json']['configuration']['statuses']['max_characters'] ?? null;
			if ($r['status'] === 200 && is_int($n) && $n > 0) {
				GtsDebugLog::event('limit.read', ['found' => true]);
				return $n;
			}
		}
		GtsDebugLog::event('limit.read', ['found' => false]);
		return 5000;
	}

	/**
	 * "Save and test connection": asks the instance who the token belongs to.
	 * Needs the read:accounts scope; posting itself only needs write:statuses, hence the
	 * dedicated message for 403.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function verify(): array {
		try {
			$r = $this->request('GET', '/api/v1/accounts/verify_credentials');
		} catch (RuntimeException $e) {
			return ['ok' => false, 'message' => $e->getMessage()];
		}
		GtsDebugLog::event('verify.result', ['status' => $r['status']]);
		if ($r['status'] === 200 && isset($r['json']['acct']) && is_string($r['json']['acct'])) {
			return ['ok' => true, 'message' => 'Token valid for @' . self::clean($r['json']['acct'], 80)];
		}
		if ($r['status'] === 403) {
			return ['ok' => false, 'message' => 'Token is accepted but lacks the read:accounts scope, which only this test needs. Posting needs write:statuses; add read:accounts to the token to make the test pass.'];
		}
		return ['ok' => false, 'message' => self::httpError($r)];
	}

	/**
	 * Publishes a status. The Idempotency-Key makes a double click or a retry within the same
	 * minute return the first status instead of creating a duplicate.
	 *
	 * @return array{ok:bool,message:string,url:string}
	 */
	public function post(string $text, string $visibility, string $language, string $idempotencyKey, string $spoiler = ''): array {
		$form = ['status' => $text, 'visibility' => $visibility, 'sensitive' => $spoiler !== '' ? 'true' : 'false'];
		if ($spoiler !== '') {
			$form['spoiler_text'] = $spoiler;
		}
		if ($language !== '') {
			$form['language'] = $language;
		}
		try {
			$r = $this->request('POST', '/api/v1/statuses', $form, true, ['Idempotency-Key' => $idempotencyKey]);
		} catch (RuntimeException $e) {
			return ['ok' => false, 'message' => $e->getMessage(), 'url' => ''];
		}
		GtsDebugLog::event('post.result', ['status' => $r['status']]);
		if ($r['status'] === 200 && isset($r['json']['id'])) {
			$u = $r['json']['url'] ?? '';
			$u = is_string($u) && str_starts_with($u, 'http') ? $u : '';
			return ['ok' => true, 'message' => 'Posted.', 'url' => $u];
		}
		return ['ok' => false, 'message' => self::httpError($r), 'url' => ''];
	}

	/** Turns an error answer into a short message with a hint for the common causes. @param array{status:int,json:array<mixed>|null} $r */
	private static function httpError(array $r): string {
		$detail = is_array($r['json']) && isset($r['json']['error']) && is_string($r['json']['error']) ? ': ' . self::clean($r['json']['error'], 160) : '';
		$hint = match (true) {
			$r['status'] === 401 => ' (token rejected: create a new one)',
			$r['status'] === 403 => ' (token lacks the write:statuses scope)',
			$r['status'] === 429 => ' (rate limited by the instance)',
			default => '',
		};
		return 'Instance answered HTTP ' . $r['status'] . $hint . $detail;
	}

	/** Text coming from the server is untrusted: drop control characters, flatten newlines, cap the length. */
	private static function clean(string $s, int $max): string {
		$s = preg_replace('/[^\P{C}\n]+/u', '', $s) ?? '';
		return mb_substr(str_replace("\n", ' ', $s), 0, $max);
	}
}
