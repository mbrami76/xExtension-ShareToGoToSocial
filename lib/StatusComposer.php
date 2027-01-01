<?php
declare(strict_types=1);

/**
 * Builds the status text from the user's template and fits it into the instance character limit.
 * Pure functions, no FreshRSS or network dependency, so it is easy to test.
 */
final class GtsStatusComposer {
	/** Placeholders that can be switched on or off in the dialog ({url} is an alias of {link}). */
	public const KEYS = ['title', 'link', 'excerpt', 'feed', 'hashtags', 'author', 'date', 'tags'];
	public const DEFAULT_TEMPLATE = "{title}\n\n{excerpt}\n\n{link}\n\n{hashtags}";

	/** Turns "a, #b  c-d" into "#a #b #cd" (letters, digits, underscore only). */
	public static function hashtags(string $raw): string {
		$out = [];
		foreach (preg_split('/[\s,]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $t) {
			$t = preg_replace('/[^\p{L}\p{N}_]+/u', '', ltrim($t, '#')) ?? '';
			if ($t !== '') {
				$out['#' . $t] = true;
			}
			if (count($out) >= 10) {
				break;
			}
		}
		return implode(' ', array_keys($out));
	}

	/** Plain-text excerpt from article HTML: scripts/styles removed, paragraph and line breaks become spaces, entities decoded. */
	public static function excerpt(string $html, int $max): string {
		if ($max <= 0) {
			return '';
		}
		$html = preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $html) ?? '';
		$txt = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$txt = trim(preg_replace('/\s+/u', ' ', $txt) ?? '');
		return self::cut($txt, $max);
	}

	/** Shortens to at most $max characters, adding an ellipsis (multibyte safe). */
	public static function cut(string $s, int $max): string {
		if ($max <= 0) {
			return '';
		}
		if (mb_strlen($s) <= $max) {
			return $s;
		}
		return $max === 1 ? '…' : rtrim(mb_substr($s, 0, $max - 1)) . '…';
	}

	/**
	 * Fills the template, then shortens it until it fits.
	 *
	 * Shortening order (least valuable first): excerpt is trimmed, then the title, then the feed name;
	 * author, tags, hashtags and date are dropped whole. The link is never touched, because a post
	 * without its link is useless. Each round removes only the excess from one part.
	 *
	 * @param array<string,string> $v keys: title link excerpt feed hashtags author date tags
	 * @param array<string,bool> $include per-key switch (false = drop that part), default all on
	 * @throws InvalidArgumentException when even link + hashtags do not fit
	 */
	public static function compose(string $template, array $v, int $limit, array $include = []): string {
		if (trim($template) === '') {
			$template = self::DEFAULT_TEMPLATE;
		}
		foreach (self::KEYS as $k) {
			$v[$k] = (string)($v[$k] ?? '');
			if (($include[$k] ?? true) === false) {
				$v[$k] = '';
			}
		}
		// Titles, feed and author may contain newlines or runs of spaces that would break the layout.
		$v['title'] = trim(preg_replace('/\s+/u', ' ', $v['title']) ?? '');
		$v['feed'] = trim(preg_replace('/\s+/u', ' ', $v['feed']) ?? '');
		$v['author'] = trim(preg_replace('/\s+/u', ' ', $v['author']) ?? '');
		// At most 5 rounds: one per shrinkable part is enough, the loop can never run away.
		for ($round = 0; $round < 5; $round++) {
			$text = self::render($template, $v);
			$over = mb_strlen($text) - $limit;
			if ($over <= 0) {
				return $text;
			}
			foreach (['excerpt', 'title', 'feed', 'author', 'tags', 'hashtags', 'date'] as $k) {
				$len = mb_strlen($v[$k]);
				if ($len === 0) {
					continue;
				}
				$v[$k] = in_array($k, ['hashtags', 'tags', 'date', 'author'], true) ? '' : self::cut($v[$k], max(0, $len - $over));
				if ($k === 'excerpt' && mb_strlen($v[$k]) <= 1) {
					$v[$k] = '';
				}
				continue 2;
			}
			break;
		}
		throw new InvalidArgumentException('The link alone exceeds the instance character limit.');
	}

	/** Replaces the placeholders and tidies blank lines left by empty parts (no trailing spaces, at most one empty line). @param array<string,string> $v */
	private static function render(string $template, array $v): string {
		$map = [];
		foreach (self::KEYS as $k) {
			$map['{' . $k . '}'] = $v[$k];
		}
		$map['{url}'] = $v['link'];
		$text = strtr($template, $map);
		$text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
		$text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
		return trim($text);
	}
}
