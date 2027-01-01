# Changelog

## 1.0.1

- All requests now go through FreshRSS's own HTTP client (`FreshRSS_http_Util::httpGet()`), so the internal host allowlist, proxy and timeouts of your FreshRSS installation apply. The extension no longer uses cURL directly.
- The "Internal instance" option is removed: an instance on a private address must be allowed by the FreshRSS administrator with `INTERNAL_HOST_ALLOWLIST`.
- The debug log records the HTTP status and duration (the cURL error number is gone); `CONTRIBUTING.md` explains the new readings.

## 1.0.0

- First public release: a "Share to GoToSocial" button on every article, editable preview dialog, user access token, template placeholders, hashtags, instance character limit, rate limit, CSRF and request hardening.
- All texts of the settings page, the button, the dialog and the controller messages are translatable (`i18n/en/ext.php`); English is provided.
- Optional debug log (settings checkbox, off by default) that can only record fixed event names and numbers; shown in the settings page, deleted when switched off. `CONTRIBUTING.md` explains how to report issues with it.
