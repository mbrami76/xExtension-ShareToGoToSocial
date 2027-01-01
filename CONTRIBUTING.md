# Contributing and reporting issues

Thank you for helping. Issues and pull requests are welcome.

## Reporting an issue

Open an issue in this repository and include:

- What you did, what you expected and what happened instead.
- Your FreshRSS version (Settings → About) and PHP version, and the version of this extension (shown in Settings → Extensions).
- Your browser, and whether the problem happens on a phone or on a computer.
- The **debug log** (see below), which usually says where a share failed.

### Debug log

The extension has an optional debug log, off by default:

1. Open Settings → Extensions → *Share to GoToSocial* → Manage.
2. Tick **Keep a debug log to help report a problem** and press Save.
3. Repeat the action that fails (open the dialog, press Post, or use "Save and test connection").
4. Open the settings page again: the log is shown in a read-only box. Copy it into your issue.
5. Untick the option and Save when you are done: this deletes the file.

The log is designed to be safe to paste publicly. The code can only write a fixed list of event names and whole numbers or yes/no values (time in UTC, HTTP status, duration in milliseconds, counters). It never contains your instance address, user name, access token, article titles or links, post text, or messages returned by the server. The file is kept in your own FreshRSS user data directory and is limited to 256 KB. Still, read it before posting. Example:

```
2027-01-01T12:00:00Z http status=200 ms=142
2027-01-01T12:00:00Z post.result status=200
2027-01-01T12:00:01Z share.ok
```

Common readings: `status=0` the instance could not be reached (DNS, connection or TLS certificate problem), `status=-500` FreshRSS refused the address (not resolvable, or private and not in the FreshRSS internal host allowlist), `status=-429` FreshRSS is waiting out a Retry-After period, `status=401` the token was rejected, `status=403` the token lacks a scope (`write:statuses` for posting, `read:accounts` for the test), `status=429` the instance rate limited you, `share.rate_limited` the extension's own limit of 10 shares per minute.

Please do **not** paste tokens, instance addresses or private feed content into an issue, even if you think they are harmless.

## Pull requests

- One topic per pull request, smallest diff that solves it.
- Run the tests before sending (see the README): `php tests/run.php`, `node tests/dialog.test.js`, and `php -l` on every PHP file.
- New visible text goes in `i18n/en/ext.php` and is used through `_t('ext.share_to_gotosocial.…')`; in JavaScript add the key to `DEFAULTS` in `static/share.js` and to `I18N_JS` in `extension.php`.
- Anything written to the debug log must go through `GtsDebugLog::event()`: add a new event code to `GtsDebugLog::CODES`, and pass only integers or booleans. Never log addresses, names, tokens, titles or text.
- By contributing you agree that your contribution is licensed under AGPL-3.0, like the rest of the project.
