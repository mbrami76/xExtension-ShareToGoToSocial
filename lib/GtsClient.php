<?php
declare(strict_types=1);

require_once __DIR__ . '/DebugLog.php';

/**
 * Minimal GoToSocial client (Mastodon-compatible API), plain cURL, no dependencies.
 *
 * Why so strict: the instance URL is typed by a user and the server that runs FreshRSS
 * will connect to it with a secret token. So the URL is validated before any request
 * (https only, no credentials in the URL, no internal addresses unless the user opts in),
 * the validated IP address is pinned for the connection (no second DNS lookup an attacker
 * could answer differently), redirects are never followed and error messages never
 * contain the token.
 */
final class GtsClient {
	/** Normalised base URL, e.g. https://social.example.org (no trailing slash). */
	private string $base;
	private string $host;
	private int $port;
	/** Addresses the host name resolved to when the URL was validated. */
	/** @var list<string> */
	private array $ips;
	private bool $tls;

	/** Replaces real DNS in tests. @var callable|null */
	private $resolver;

	/**
	 * @param array{allow_internal?:bool,allow_http?:bool,resolver?:callable} $opts
	 *        allow_http and resolver exist for the test harness only, the UI never sets them.
	 * @throws InvalidArgumentException
	 */
	public function __construct(string $baseUrl, private string $token = '', array $opts = []) {
		$this->resolver = $opts['resolver'] ?? null;
		$v = self::validateBaseUrl($baseUrl, (bool)($opts['allow_internal'] ?? false), (bool)($opts['allow_http'] ?? false), $this->resolver);
		$this->base = $v['base'];
		$this->host = $v['host'];
		$this->port = $v['port'];
		$this->ips = $v['ips'];
		$this->tls = $v['tls'];
	}

	/**
	 * Checks an instance URL and resolves its host. Static so the settings page can
	 * reject a bad URL before anything is saved.
	 *
	 * @param bool $allowInternal user ticked "Internal instance": accept private/reserved addresses
	 * @param bool $allowHttp tests only: accept plain http
	 * @return array{base:string,host:string,port:int,ips:list<string>,tls:bool}
	 * @throws InvalidArgumentException
	 */
	public static function validateBaseUrl(string $url, bool $allowInternal, bool $allowHttp = false, ?callable $resolver = null): array {
		// 1. Syntax: scheme and host are mandatory, https is mandatory (the token travels in a header).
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
		// 2. Address: an IP literal is used as is, a name is resolved once, here.
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			$ips = [$host];
		} else {
			// Names that only make sense inside a LAN are refused early with a clearer message.
			
			if (!$allowInternal && ($host === 'localhost' || !str_contains($host, '.') || preg_match('/\.(local|lan|internal|home|localdomain|home\.arpa)$/', $host) === 1)) {
				throw new InvalidArgumentException('Internal host names are not allowed (enable the internal-instance option if it is your own server).');
			}
			$ips = $resolver !== null ? $resolver($host) : self::resolve($host);
		}
		if ($ips === []) {
			throw new InvalidArgumentException('Instance host name does not resolve.');
		}
		// 3. Every resolved address must be public: blocks a public-looking name that points to
		//    127.0.0.1, 192.168.x.x, 169.254.x.x and so on (server-side request forgery).
		if (!$allowInternal) {
			foreach ($ips as $ip) {
				if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
					throw new InvalidArgumentException('Instance resolves to a private or reserved address (enable the internal-instance option if it is your own server).');
				}
			}
		}
		$hostPart = str_contains($host, ':') ? '[' . $host . ']' : $host;
		$defPort = $tls ? 443 : 80;
		return [
			'base' => $scheme . '://' . $hostPart . ($port !== $defPort ? ':' . $port : '') . $path,
			'host' => $host, 'port' => $port, 'ips' => array_values($ips), 'tls' => $tls,
		];
	}

	/** IPv4 (A) and IPv6 (AAAA) addresses of a host name, de-duplicated. @return list<string> */
	private static function resolve(string $host): array {
		$ips = gethostbynamel($host) ?: [];
		$aaaa = @dns_get_record($host, DNS_AAAA) ?: [];
		foreach ($aaaa as $r) {
			if (isset($r['ipv6'])) {
				$ips[] = $r['ipv6'];
			}
		}
		return array_values(array_unique($ips));
	}

	public function base(): string {
		return $this->base;
	}

	/**
	 * One HTTP call to the instance. Returns the status and the decoded JSON body (or null).
	 *
	 * @param array<string,string>|null $form form fields for a POST body
	 * @param bool $auth send the Bearer token (false for public endpoints such as /api/v2/instance)
	 * @param array<string,string> $headers
	 * @return array{status:int,json:array<mixed>|null}
	 * @throws RuntimeException with a safe message
	 */
	public function request(string $method, string $path, ?array $form = null, bool $auth = true, array $headers = []): array {
		$ch = curl_init($this->base . $path);
		if ($ch === false) {
			throw new RuntimeException('Could not initialise HTTP client.');
		}
		$ip = $this->ips[0]; // first validated address, see CURLOPT_RESOLVE below
		$h = ['Accept: application/json', 'User-Agent: FreshRSS-ShareToGoToSocial/1.0'];
		if ($auth) {
			if ($this->token === '') {
				throw new RuntimeException('No access token configured.');
			}
			$h[] = 'Authorization: Bearer ' . $this->token;
		}
		foreach ($headers as $k => $val) {
			$h[] = $k . ': ' . $val;
		}
		// Hard limits so a slow or hostile server cannot hold a PHP worker or flood memory.
		curl_setopt_array($ch, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_HTTPHEADER => $h,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false, // a redirect could carry the token to another host
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 15,
			CURLOPT_MAXFILESIZE => 2_000_000,
			CURLOPT_PROTOCOLS => $this->tls ? CURLPROTO_HTTPS : (CURLPROTO_HTTP | CURLPROTO_HTTPS),
			// Pin the address validated earlier: cURL will not do its own DNS lookup for this host,
			// so a DNS answer that changes between validation and request cannot redirect the call.
			CURLOPT_RESOLVE => [$this->host . ':' . $this->port . ':' . $ip],
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		]);
		if ($form !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
		}
		$t0 = microtime(true);
		$body = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$err = curl_errno($ch);
		curl_close($ch);
		// Debug log: status, cURL error number and duration only, never URL, host or body.
		GtsDebugLog::event('http', ['status' => $status, 'errno' => $err, 'ms' => (int)round((microtime(true) - $t0) * 1000)]);
		// Only the cURL error number is reported: the message text could echo URL parts.
		if ($body === false || $err !== 0) {
			throw new RuntimeException('Could not reach the instance (network or TLS error ' . $err . ').');
		}
		$json = json_decode((string)$body, true);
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
