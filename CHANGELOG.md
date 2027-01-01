# Changelog

## 1.1.0

- First public release: a "Share to GoToSocial" button on every article, editable preview dialog, user access token, template placeholders, hashtags, instance character limit, rate limit, CSRF and request hardening.
- Network requests use FreshRSS's own HTTP client (`FreshRSS_http_Util::httpGet()`), so the internal host allowlist, DNS pinning, proxy and timeouts of your FreshRSS installation apply. An instance on a private address must be allowed by the FreshRSS administrator with `INTERNAL_HOST_ALLOWLIST` (`host:port` or a CIDR range).
- Error messages show only the HTTP status and a hint, never the server's error text.
- All texts of the settings page, the button, the dialog and the controller messages are translatable (`i18n/en/ext.php`); English is provided.
- Optional debug log (settings checkbox, off by default) that can only record fixed event names and numbers; shown in the settings page, deleted when switched off. `CONTRIBUTING.md` explains how to report issues with it.
