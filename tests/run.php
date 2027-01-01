<?php
declare(strict_types=1);
// Usage: php tests/run.php   (starts the mock server itself)
require __DIR__ . '/../lib/DebugLog.php';
require __DIR__ . '/../lib/GtsClient.php';
require __DIR__ . '/../lib/StatusComposer.php';
require __DIR__ . '/../lib/RateLimiter.php';
require __DIR__ . '/../lib/PostValidator.php';

$fail = 0;
function t(string $name, bool $cond): void { global $fail; echo ($cond ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$cond) $fail++; }
function throws(callable $f): ?string { try { $f(); } catch (Throwable $e) { return $e->getMessage(); } return null; }

// --- composer
$v = ['title' => "A  title\n", 'link' => 'https://ex.org/a', 'excerpt' => str_repeat('word ', 100), 'feed' => 'F', 'hashtags' => '#rss #news'];
$full = GtsStatusComposer::compose('', $v, 5000);
t('compose keeps everything under limit', str_contains($full, 'A title') && str_contains($full, 'https://ex.org/a') && str_contains($full, '#rss #news'));
$short = GtsStatusComposer::compose('', $v, 120);
t('compose fits 120 chars', mb_strlen($short) <= 120 && str_contains($short, 'https://ex.org/a') && str_contains($short, '#rss'));
$tiny = GtsStatusComposer::compose('', $v + [], 40);
t('compose tiny limit keeps link, fits', mb_strlen($tiny) <= 40 && str_contains($tiny, 'https://ex.org/a'));
t('compose link too long throws', throws(fn () => GtsStatusComposer::compose('', $v, 10)) !== null);
t('hashtags sanitised', GtsStatusComposer::hashtags('a, #b  c-d <x>') === '#a #b #cd #x');
t('excerpt strips html/script', GtsStatusComposer::excerpt('<p>Hi &amp; <b>bye</b></p><script>x()</script>', 50) === 'Hi & bye');
t('excerpt 0 = empty', GtsStatusComposer::excerpt('<p>abc</p>', 0) === '');
t('compose unicode counted in chars', mb_strlen(GtsStatusComposer::compose('{title} {link}', ['title' => str_repeat('è', 50), 'link' => 'https://a.b/c', 'excerpt' => '', 'feed' => '', 'hashtags' => ''], 30)) <= 30);

// --- new placeholders, include switches, validator
$v2 = $v + ['author' => 'Ann', 'date' => '2027-01-01', 'tags' => '#x #y'];
$o = GtsStatusComposer::compose('{title} by {author} {date} {tags} {url}', $v2, 500);
t('placeholders author/date/tags/url', $o === 'A title by Ann 2027-01-01 #x #y https://ex.org/a');
$o = GtsStatusComposer::compose('{title}|{excerpt}|{link}|{hashtags}', $v2, 5000, ['excerpt' => false, 'hashtags' => false]);
t('include=false drops parts', $o === 'A title|||https://ex.org/a' || $o === 'A title||https://ex.org/a|');
$V = ['unlisted', 'private', 'public', 'direct'];
$ok = ['text' => "hi\r\nthere", 'visibility' => 'unlisted', 'language' => 'EN', 'spoiler' => ' cw  text '];
$r = GtsPostValidator::validate($ok, 100, $V);
t('validator accepts + normalises', $r['ok'] && $r['text'] === "hi\nthere" && $r['language'] === 'en' && $r['spoiler'] === 'cw text');
t('validator empty', !GtsPostValidator::validate(['text' => '  '] + $ok, 100, $V)['ok']);
t('validator over limit', str_contains(GtsPostValidator::validate(['text' => str_repeat('é', 101)] + $ok, 100, $V)['error'], '1 characters over'));
t('validator bad visibility', !GtsPostValidator::validate(['visibility' => 'x'] + $ok, 100, $V)['ok']);
t('validator bad language', !GtsPostValidator::validate(['language' => 'e n!'] + $ok, 100, $V)['ok']);
t('validator long cw', !GtsPostValidator::validate(['spoiler' => str_repeat('a', 201)] + $ok, 100, $V)['ok']);
t('validator control chars', !GtsPostValidator::validate(['text' => "a\x01b"] + $ok, 100, $V)['ok']);

// --- rate limiter
$s = []; $ok = 0; for ($i = 0; $i < 12; $i++) { [$a, $s] = GtsRateLimiter::hit($s, 1000); $ok += $a ? 1 : 0; }
t('rate limit 10/min', $ok === 10);
[$a] = GtsRateLimiter::hit($s, 1061); t('rate limit window expires', $a);

// --- URL validation
$pub = fn (string $h): array => ['93.184.216.34'];
foreach (['http://social.example.org' => 'http rejected', 'https://u:p@social.example.org' => 'credentials rejected', 'https://social.example.org/?a=1' => 'query rejected', 'ftp://x.org' => 'ftp rejected', 'https://localhost' => 'localhost rejected', 'https://127.0.0.1' => 'loopback ip rejected', 'https://192.168.1.5' => 'private ip rejected', 'https://[::1]' => 'ipv6 loopback rejected', 'https://nas.lan' => '.lan rejected'] as $u => $n) {
	t($n, throws(fn () => GtsClient::validateBaseUrl($u, false, false, $pub)) !== null);
}
t('dns to private rejected', throws(fn () => GtsClient::validateBaseUrl('https://evil.example.org', false, false, fn () => ['10.0.0.5'])) !== null);
t('public https accepted', GtsClient::validateBaseUrl('https://Social.Example.org/', false, false, $pub)['base'] === 'https://social.example.org');
t('internal allowed with flag', GtsClient::validateBaseUrl('https://10.0.0.5:8443', true, false)['base'] === 'https://10.0.0.5:8443');

// --- against mock
$port = random_int(20000, 40000);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/mock.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(600000);
$base = "http://127.0.0.1:$port";
$opts = ['allow_internal' => true, 'allow_http' => true];
$log = sys_get_temp_dir() . '/gts-mock-last.json';
try {
	$c = new GtsClient($base, 'GOODTOKEN', $opts);
	t('max_characters from v2 instance', $c->maxCharacters() === 300);
	t('verify ok', $c->verify() === ['ok' => true, 'message' => 'Token valid for @alice']);
	$r = $c->post("hello\nhttps://x.org", 'unlisted', 'en', 'key1');
	$last = json_decode((string)file_get_contents($log), true);
	t('post ok + url', $r['ok'] && $r['url'] !== '');
	t('bearer header sent', $last['auth'] === 'Bearer GOODTOKEN' && $last['path'] === '/api/v1/statuses');
	t('form fields', $last['post']['status'] === "hello\nhttps://x.org" && $last['post']['visibility'] === 'unlisted' && $last['post']['language'] === 'en');
	t('idempotency key', $last['idem'] === 'key1');
	$c->post('cw post', 'private', '', 'k2', 'spoiler!');
	$last = json_decode((string)file_get_contents($log), true);
	t('spoiler_text + sensitive sent', $last['post']['spoiler_text'] === 'spoiler!' && $last['post']['sensitive'] === 'true');
	$b = new GtsClient($base, 'BADTOKEN', $opts); $r = $b->post('x', 'unlisted', '', 'k');
	t('401 reported, no token leak', !$r['ok'] && str_contains($r['message'], '401') && !str_contains($r['message'], 'BADTOKEN'));
	$ro = new GtsClient($base, 'READONLY', $opts); $r = $ro->post('x', 'unlisted', '', 'k');
	t('403 scope hint', !$r['ok'] && str_contains($r['message'], 'write:statuses'));
	$r = $c->request('GET', '/redirect', null, true);
	t('redirect not followed', $r['status'] === 302);
	$last = json_decode((string)file_get_contents($log), true);
	t('no call to redirect target (path stayed)', $last['path'] === '/redirect');
	$dead = new GtsClient('http://127.0.0.1:1', 'TOK', $opts); $r = $dead->verify();
	t('network error sanitised', !$r['ok'] && !str_contains($r['message'], 'TOK'));
	t('no token -> error', throws(fn () => (new GtsClient($base, '', $opts))->request('GET', '/x')) !== null);
	// --- debug log: must contain only codes and numbers, never token, address, text or names
	$dbg = sys_get_temp_dir() . '/gts-debug-test.log';
	@unlink($dbg);
	GtsDebugLog::enable($dbg);
	GtsDebugLog::event('http', ['status' => 200, 'secret' => 'GOODTOKEN', 'Bad Key' => 5, 'note' => 'https://social.example.org']);
	GtsDebugLog::event('not.a.code', ['status' => 1]);
	$c->maxCharacters(); $c->verify(); $c->post('SECRETPOSTTEXT https://x.org', 'unlisted', 'en', 'kd'); (new GtsClient($base, 'BADTOKEN', $opts))->post('x', 'unlisted', '', 'k');
	GtsDebugLog::enable(null);
	$log2 = (string)file_get_contents($dbg);
	t('debug log written', str_contains($log2, ' http status=200') && str_contains($log2, 'post.result status=200'));
	t('debug log: unknown code and string values dropped', !str_contains($log2, 'not.a.code') && !str_contains($log2, 'secret') && !str_contains($log2, 'note='));
	t('debug log: no token, host, text, user', !preg_match('/GOODTOKEN|BADTOKEN|127\.0\.0\.1|example\.org|SECRETPOSTTEXT|alice|https?:/i', $log2));
	t('debug log: every line is time + code + key=number', preg_match('/\A(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ [a-z_.]+( [a-z_]+=(\d+|yes|no))*\n)+\z/', $log2) === 1);
	GtsDebugLog::event('http', ['status' => 1]);
	t('debug log off = nothing written', substr_count((string)file_get_contents($dbg), "\n") === substr_count($log2, "\n"));
	GtsDebugLog::delete($dbg);
	t('debug log deleted', !file_exists($dbg));
} finally {
	proc_terminate($proc); proc_close($proc);
}
echo $fail === 0 ? "\nALL PASSED\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
