<?php
declare(strict_types=1);

/**
 * Validates the post sent from the preview dialog. The browser already checks the same things,
 * but the browser is not trusted: this runs on the server before anything goes to the instance.
 */
final class GtsPostValidator {
	/**
	 * Returns ok=true with the cleaned values, or ok=false with a one-line error for the dialog.
	 * Checks in order: empty, invalid UTF-8 or control characters, over the limit (in characters,
	 * as GoToSocial counts), visibility in the allowed list, language code shape, content warning length.
	 *
	 * @param array{text:string,visibility:string,language:string,spoiler:string} $in
	 * @param list<string> $visibilities
	 * @return array{ok:bool,error:string,text:string,visibility:string,language:string,spoiler:string}
	 */
	public static function validate(array $in, int $limit, array $visibilities): array {
		$text = str_replace("\r\n", "\n", trim($in['text']));
		$spoiler = trim(preg_replace('/\s+/u', ' ', $in['spoiler']) ?? '');
		$lang = strtolower(trim($in['language']));
		$r = ['ok' => false, 'error' => '', 'text' => $text, 'visibility' => $in['visibility'], 'language' => $lang, 'spoiler' => $spoiler];
		if ($text === '') {
			$r['error'] = 'The post is empty.';
		} elseif (preg_match('//u', $text) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text) === 1) {
			$r['error'] = 'The post contains invalid characters.';
		} elseif (mb_strlen($text) > $limit) {
			$r['error'] = 'The post is ' . (mb_strlen($text) - $limit) . ' characters over the instance limit of ' . $limit . '.';
		} elseif (!in_array($in['visibility'], $visibilities, true)) {
			$r['error'] = 'Invalid visibility.';
		} elseif ($lang !== '' && preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $lang) !== 1) {
			$r['error'] = 'Invalid language code.';
		} elseif (mb_strlen($spoiler) > 200) {
			$r['error'] = 'Content warning is longer than 200 characters.';
		} else {
			$r['ok'] = true;
		}
		return $r;
	}
}
