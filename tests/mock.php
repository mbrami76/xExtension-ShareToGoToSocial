<?php
// Mock GoToSocial for tests: php -S 127.0.0.1:PORT tests/mock.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$hdr = getallheaders();
$auth = $hdr['Authorization'] ?? '';
$log = sys_get_temp_dir() . '/gts-mock-last.json';
file_put_contents($log, json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path, 'auth' => $auth, 'post' => $_POST, 'idem' => $hdr['Idempotency-Key'] ?? null]));
header('Content-Type: application/json');
if ($path === '/redirect') { header('Location: http://127.0.0.1:1/evil', true, 302); exit; }
if ($path === '/api/v2/instance') { echo json_encode(['configuration' => ['statuses' => ['max_characters' => 300]]]); exit; }
if ($path === '/api/v1/accounts/verify_credentials' || $path === '/api/v1/statuses') {
	if ($auth === 'Bearer READONLY' && $path === '/api/v1/statuses') { http_response_code(403); echo json_encode(['error' => 'Forbidden: token has insufficient scope']); exit; }
	if ($auth !== 'Bearer GOODTOKEN') { http_response_code(401); echo json_encode(['error' => 'Unauthorized: token invalid']); exit; }
	if ($path === '/api/v1/statuses') { echo json_encode(['id' => '01ABC', 'url' => 'http://127.0.0.1/@me/statuses/01ABC']); exit; }
	echo json_encode(['acct' => 'alice']); exit;
}
http_response_code(404); echo '{"error":"nf"}';
