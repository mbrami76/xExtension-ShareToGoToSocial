<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DebugLog.php';
require_once __DIR__ . '/lib/GtsClient.php';
require_once __DIR__ . '/lib/StatusComposer.php';
require_once __DIR__ . '/lib/RateLimiter.php';
require_once __DIR__ . '/lib/PostValidator.php';

/**
 * Entry point. FreshRSS loads this class (name = "entrypoint" of metadata.json + "Extension") for every
 * user who enabled the extension, and calls init() on each page load.
 * It keeps the user's settings (URL, token, template...) and hands out the GoToSocial client;
 * the work of a share is done in Controllers/shareToGoToSocialController.php.
 */
final class ShareToGoToSocialExtension extends Minz_Extension {
	public const VISIBILITIES = ['unlisted', 'private', 'public', 'direct'];
	/** Must equal the "name" of metadata.json: FreshRSS keys the enabled state and the saved settings by it. */
	public const NAME = 'Share to GoToSocial';
	/** Name used by private pre-release builds; their saved settings (token included) are migrated on first load. */
	private const LEGACY_NAME = 'ShareToGoToSocial';
	private const I18N_JS = ['button', 'button_title', 'dlg_title', 'post_text', 'rebuild', 'cw', 'cw_placeholder', 'post', 'cancel', 'visibility', 'language', 'preparing', 'preview_failed', 'posting', 'post_failed', 'posted', 'confirm_rebuild', 'net_error', 'unexpected', 'tg_title', 'tg_link', 'tg_excerpt', 'tg_feed', 'tg_hashtags', 'tg_author', 'tg_date', 'tg_tags'];

	#[\Override]
	public function init(): void {
		parent::init();
		$this->migrateLegacyConfig();   // first, before anything reads the settings
		// Debug log: off unless the user switched it on (see lib/DebugLog.php for what it can record).
		GtsDebugLog::enable($this->getUserConfigurationBool('gts_debug') ? $this->debugLogPath() : null);
		$this->registerTranslates();    // i18n/<lang>/ext.php, used by _t('ext.share_to_gotosocial.*')
		$this->registerController('shareToGoToSocial'); // the preview and share actions called by share.js
		$this->registerHook(Minz_HookType::JsVars, [$this, 'jsVars']); // give the translated texts to share.js
		// The button and dialog are only needed for logged-in users (anonymous readers cannot share).
		if (FreshRSS_Auth::hasAccess()) {
			Minz_View::appendStyle($this->getFileUrl('share.css', 'css'));
			Minz_View::appendScript($this->getFileUrl('share.js', 'js'));
		}
	}

	/**
	 * Texts for share.js, read as window.context.extensions.share_to_gotosocial.i18n.
	 * @param array<string,mixed> $vars
	 * @return array<string,mixed>
	 */
	public function jsVars(array $vars): array {
		$t = [];
		foreach (self::I18N_JS as $k) {
			$t[$k] = _t('ext.share_to_gotosocial.' . $k);
		}
		$vars['share_to_gotosocial'] = ['i18n' => $t];
		return $vars;
	}

	/** Pre-release builds were called "ShareToGoToSocial": move its saved settings (token included) under the new name, once. */
	private function migrateLegacyConfig(): void {
		if (!FreshRSS_Context::hasUserConf() || $this->getName() === self::LEGACY_NAME) {
			return;
		}
		$conf = FreshRSS_Context::userConf();
		$all = $conf->hasParam('extensions') ? $conf->extensions : [];
		if (!is_array($all) || !isset($all[self::LEGACY_NAME]) || isset($all[$this->getName()])) {
			return;
		}
		$all[$this->getName()] = $all[self::LEGACY_NAME];
		unset($all[self::LEGACY_NAME]);
		$conf->extensions = $all;
		$conf->save();
		GtsDebugLog::event('config.migrated');
	}

	/** Where this user's debug log lives: their own FreshRSS data directory. Null if no user is known. */
	public function debugLogPath(): ?string {
		$user = Minz_User::name();
		return $user === null || $user === '' ? null : USERS_PATH . '/' . $user . '/gts-debug.log';
	}

	/** Settings page handler. Token: blank input keeps the stored one. */
	#[\Override]
	public function handleConfigureAction(): void {
		if (!Minz_Request::isPost()) {
			return;
		}
		// Every field is validated and normalised here; invalid values are replaced by safe defaults
		// instead of being stored.
		// Debug log switch first, so the rest of this save can already be logged. Switching it off deletes the file.
		$debug = Minz_Request::paramBoolean('gts_debug');
		$this->setUserConfigurationValue('gts_debug', $debug);
		$logFile = $this->debugLogPath();
		if ($logFile !== null) {
			if (!$debug || Minz_Request::paramBoolean('gts_debug_clear')) {
				GtsDebugLog::delete($logFile);
			}
			GtsDebugLog::enable($debug ? $logFile : null);
		}
		$url = trim(Minz_Request::paramString('gts_url'));
		$internal = Minz_Request::paramBoolean('gts_allow_internal');
		$this->setUserConfigurationValue('gts_allow_internal', $internal);
		if ($url === '') {
			$this->setUserConfigurationValue('gts_url', null);
		} else {
			try {
				// Rejects http, odd hosts and (unless "internal" is ticked) private addresses, see GtsClient.
				$v = GtsClient::validateBaseUrl($url, $internal);
				$this->setUserConfigurationValue('gts_url', $v['base']);
			} catch (InvalidArgumentException $e) {
				GtsDebugLog::event('config.url_rejected'); // the reason text is not logged, it may contain the address
				$this->setUserConfigurationValue('last_test', ['ok' => false, 'message' => $e->getMessage(), 'at' => time()]);
				return;
			}
		}
		// The token is write-only: an empty field keeps the stored token, the checkbox removes it.
		// It is never printed back into the page.
		$token = trim(Minz_Request::paramString('gts_token'));
		if (Minz_Request::paramBoolean('gts_clear_token')) {
			$this->setUserConfigurationValue('gts_token', null);
		} elseif ($token !== '') {
			$this->setUserConfigurationValue('gts_token', $token);
		}
		$vis = Minz_Request::paramString('gts_visibility');
		$this->setUserConfigurationValue('gts_visibility', in_array($vis, self::VISIBILITIES, true) ? $vis : 'unlisted');
		$lang = strtolower(trim(Minz_Request::paramString('gts_language')));
		$this->setUserConfigurationValue('gts_language', preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $lang) === 1 ? $lang : '');
		$this->setUserConfigurationValue('gts_template', mb_substr(Minz_Request::paramString('gts_template', true), 0, 1000));
		$this->setUserConfigurationValue('gts_hashtags', GtsStatusComposer::hashtags(Minz_Request::paramString('gts_hashtags')));
		$this->setUserConfigurationValue('gts_excerpt_len', max(0, min(1000, Minz_Request::paramInt('gts_excerpt_len'))));
		$this->setUserConfigurationValue('gts_limit', null); // URL or token may have changed: re-read the instance limit

		GtsDebugLog::event('config.saved', ['has_token' => $this->conf('gts_token') !== '', 'internal' => $internal]);
		if (Minz_Request::paramBoolean('gts_test')) {
			GtsDebugLog::event('config.test');
			$this->setUserConfigurationValue('last_test', $this->testConnection() + ['at' => time()]);
		}
	}

	/** @return array{ok:bool,message:string} */
	public function testConnection(): array {
		$client = $this->client();
		return $client === null ? ['ok' => false, 'message' => _t('ext.share_to_gotosocial.err_not_configured_test')] : $client->verify();
	}

	/** Client for the configured instance, or null when URL/token are missing or the URL no longer validates. */
	public function client(): ?GtsClient {
		$url = $this->getUserConfigurationString('gts_url');
		$tok = $this->getUserConfigurationString('gts_token');
		if ($url === null || $url === '' || $tok === null || $tok === '') {
			return null;
		}
		try {
			return new GtsClient($url, $tok, ['allow_internal' => (bool)$this->getUserConfigurationBool('gts_allow_internal')]);
		} catch (InvalidArgumentException) {
			return null;
		}
	}

	// Small typed wrappers around FreshRSS's per-user configuration, used by the controller and the settings page.

	/** @param non-empty-string $key */
	public function conf(string $key, string $default = ''): string {
		return $this->getUserConfigurationString($key) ?? $default;
	}

	/** @param non-empty-string $key */
	public function confInt(string $key, int $default): int {
		/** @phpstan-ignore method.deprecated */
		$v = $this->getUserConfigurationValue($key);
		return is_int($v) ? $v : $default;
	}

	/** @param non-empty-string $key @param array<mixed>|int|string|bool|null $value */
	public function save(string $key, $value): void {
		$this->setUserConfigurationValue($key, $value);
	}

	/** @return array<mixed>|null */
	public function confArray(string $key): ?array {
		return $this->getUserConfigurationArray($key);
	}
}
