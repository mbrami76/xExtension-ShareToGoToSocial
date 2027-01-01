<?php
declare(strict_types=1);

/**
 * The two actions called by static/share.js. Both answer JSON and nothing else.
 * Security model: POST only, logged-in user, FreshRSS CSRF token, and the article is looked up
 * by id in the user's own database (the browser never tells us the link or text to trust).
 *
 * POST ?c=shareToGoToSocial&a=preview  (_csrf, id, inc[key]=0|1) -> composed draft, nothing is sent
 * POST ?c=shareToGoToSocial&a=share    (_csrf, id, text, visibility, language, spoiler) -> posts the edited text
 */
final class FreshExtension_shareToGoToSocial_Controller extends FreshRSS_ActionController {
	/** Sends the JSON answer and stops PHP, so FreshRSS does not render a page around it. @param array<string,mixed> $data @return never */
	private function reply(array $data, int $code = 200): void {
		http_response_code($code);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		exit;
	}

	/** @return never */
	private function fail(string $message, int $code): void {
		// Only the HTTP code is logged, the message is user-facing text and may contain details.
		GtsDebugLog::event($code === 422 ? 'share.invalid' : 'guard.denied', ['code' => $code]);
		$this->reply(['ok' => false, 'message' => $message, 'url' => ''], $code);
	}

	/**
	 * Checks shared by both actions; stops with an error answer as soon as one fails.
	 * Returns the extension, the client, the article and its id.
	 * @return array{0:ShareToGoToSocialExtension,1:GtsClient,2:FreshRSS_Entry,3:string} */
	private function guard(): array {
		if (!Minz_Request::isPost()) {
			$this->fail(_t('ext.share_to_gotosocial.err_post_required'), 405);
		}
		if (!FreshRSS_Auth::hasAccess()) {
			$this->fail(_t('ext.share_to_gotosocial.err_not_logged_in'), 403);
		}
		if (!FreshRSS_Auth::isCsrfOk()) {
			$this->fail(_t('ext.share_to_gotosocial.err_csrf'), 403);
		}
		// Find our own extension object (it holds this user's settings).
		/** @var ShareToGoToSocialExtension|null $ext */
		$ext = Minz_ExtensionManager::findExtension(ShareToGoToSocialExtension::NAME);
		$client = $ext?->client();
		if ($ext === null || $client === null) {
			$this->fail(_t('ext.share_to_gotosocial.err_not_configured'), 409);
		}
		$id = Minz_Request::paramString('id');
		if (preg_match('/^\d{1,20}$/', $id) !== 1) {
			$this->fail(_t('ext.share_to_gotosocial.err_bad_id'), 400);
		}
		$entry = FreshRSS_Factory::createEntryDao()->searchById($id);
		if ($entry === null) {
			$this->fail(_t('ext.share_to_gotosocial.err_not_found'), 404);
		}
		return [$ext, $client, $entry, $id];
	}

	/** Composes the draft text for one article and returns it with the options the dialog needs. Sends nothing to the instance. */
	public function previewAction(): void {
		[$ext, $client, $entry] = $this->guard();
		$link = (string)$entry->link();
		if (preg_match('#^https?://#i', $link) !== 1) {
			$this->fail(_t('ext.share_to_gotosocial.err_no_link'), 422);
		}
		// Which parts (title, link, ...) the user has switched off in the dialog; default is all on.
		$inc = [];
		$raw = $_POST['inc'] ?? [];
		foreach (GtsStatusComposer::KEYS as $k) {
			if (is_array($raw) && isset($raw[$k])) {
				$inc[$k] = $raw[$k] === '1';
			}
		}
		$limit = $this->limit($ext, $client);
		$tags = [];
		foreach ((array)$entry->tags() as $t) {
			if (is_string($t)) {
				$tags[] = $t;
			}
		}
		try {
			$text = GtsStatusComposer::compose($ext->conf('gts_template'), [
				'title' => (string)$entry->title(),
				'link' => $link,
				'excerpt' => GtsStatusComposer::excerpt((string)$entry->content(), $ext->confInt('gts_excerpt_len', 200)),
				'feed' => $entry->feed()?->name() ?? '',
				'hashtags' => $ext->conf('gts_hashtags'),
				'author' => (string)$entry->authors(true),
				'date' => date('Y-m-d', (int)$entry->date(true)),
				'tags' => GtsStatusComposer::hashtags(implode(' ', $tags)),
			], $limit, $inc);
		} catch (InvalidArgumentException $e) {
			$this->fail($e->getMessage(), 422);
		}
		// Only offer a switch for placeholders the template really uses.
		$tpl = trim($ext->conf('gts_template')) === '' ? GtsStatusComposer::DEFAULT_TEMPLATE : $ext->conf('gts_template');
		$toggles = [];
		foreach (GtsStatusComposer::KEYS as $k) {
			if (str_contains($tpl, '{' . $k . '}') || ($k === 'link' && str_contains($tpl, '{url}'))) {
				$toggles[$k] = ($inc[$k] ?? true);
			}
		}
		// Suggest the visibility used last time, else the default from the settings.
		GtsDebugLog::event('preview.ok', ['toggles' => count($toggles)]);
		$last = $ext->conf('gts_last_vis');
		$vis = in_array($last, ShareToGoToSocialExtension::VISIBILITIES, true) ? $last : $ext->conf('gts_visibility', 'unlisted');
		$this->reply([
			'ok' => true, 'text' => $text, 'limit' => $limit, 'visibility' => $vis,
			'visibilities' => ShareToGoToSocialExtension::VISIBILITIES,
			'language' => $ext->conf('gts_language'), 'spoiler' => '',
			'title' => (string)$entry->title(),
			'toggles' => $toggles,
		]);
	}

	/** Publishes the text the user finally approved in the dialog. */
	public function shareAction(): void {
		[$ext, $client, , $id] = $this->guard();
		$v = GtsPostValidator::validate([
			'text' => Minz_Request::paramString('text', true),
			'visibility' => Minz_Request::paramString('visibility'),
			'language' => Minz_Request::paramString('language'),
			'spoiler' => Minz_Request::paramString('spoiler', true),
		], $this->limit($ext, $client), ShareToGoToSocialExtension::VISIBILITIES);
		if (!$v['ok']) {
			$this->fail($v['error'], 422);
		}
		// Rate limit: at most 10 shares per minute for this user.
		[$allowed, $stamps] = GtsRateLimiter::hit(array_values(array_filter($ext->confArray('rate') ?? [], 'is_int')), time());
		if (!$allowed) {
			GtsDebugLog::event('share.rate_limited');
			$this->fail(_t('ext.share_to_gotosocial.err_rate'), 429);
		}
		$ext->save('rate', $stamps);
		// Idempotency key: same user, article and text within the same minute = same key, so a double
		// click creates only one status on the instance. The mail login is only hashed, never sent.
		$key = hash('sha256', FreshRSS_Context::userConf()->mail_login . '|' . $id . '|' . $v['text'] . '|' . intdiv(time(), 60));
		$r = $client->post($v['text'], $v['visibility'], $v['language'], $key, $v['spoiler']);
		GtsDebugLog::event($r['ok'] ? 'share.ok' : 'share.fail');
		if ($r['ok']) {
			$ext->save('gts_last_vis', $v['visibility']);
		}
		$this->reply(['ok' => $r['ok'], 'message' => $r['message'], 'url' => $r['url']], $r['ok'] ? 200 : 502);
	}

	/** Instance limit, cached for one hour. */
	private function limit(ShareToGoToSocialExtension $ext, GtsClient $client): int {
		$c = $ext->confArray('gts_limit');
		if (is_array($c) && is_int($c['n'] ?? null) && is_int($c['t'] ?? null) && $c['t'] > time() - 3600) {
			return $c['n'];
		}
		$n = $client->maxCharacters();
		$ext->save('gts_limit', ['n' => $n, 't' => time()]);
		return $n;
	}
}
