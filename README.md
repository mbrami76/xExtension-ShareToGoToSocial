# Share to GoToSocial

A [FreshRSS](https://github.com/FreshRSS/FreshRSS) extension that adds a **↗ GoToSocial** button to every article. It opens a preview dialog with a ready-to-post status (title, excerpt, link, hashtags). You can edit everything, and nothing is sent until you press **Post**.

![Article with the GoToSocial button](docs/screenshots/article-button.png)
![Preview dialog](docs/screenshots/dialog.png)
![Settings](docs/screenshots/settings.png)

*(Screenshots taken on a throw-away demo instance with made-up articles.)*

## Features

- Preview dialog: edit the text, content warning, visibility and language; switch title, link, excerpt, feed name, author, date, tags and hashtags on or off; "Rebuild from template".
- Live character counter using the limit of your instance (read from `/api/v2/instance`, cached for one hour); Post is disabled when over the limit. Too-long texts are shortened (excerpt first, then title); the link is always kept.
- Keyboard friendly (Esc cancels, Ctrl+Enter posts, focus trap), 44 px touch targets, bottom-sheet layout on phones, colours taken from the FreshRSS theme in use (light, dark or custom).
- Template with placeholders `{title} {link}/{url} {excerpt} {feed} {author} {date} {tags} {hashtags}`.
- Safety: login and CSRF token required, the edited text is validated again on the server, 10 shares per minute per user, requests use FreshRSS's own HTTP client (private and reserved addresses are refused unless the administrator adds them to FreshRSS's internal host allowlist; redirects are checked hop by hop and the token is not sent to another origin), token never shown again or logged.
- Optional debug log for bug reports that can not contain personal data, addresses, tokens or post text.
- Translatable (English included).

Not included: image upload (GoToSocial builds the link card itself) and per-feed presets.

## Requirements

- FreshRSS 1.30 or newer (developed and tested on 1.30.4). It is a *user* extension: each user enables it and saves their own token.
- A GoToSocial instance reachable over **https** from the FreshRSS server.
- Nothing else: requests go through FreshRSS's own HTTP client (`FreshRSS_http_Util::httpGet`), so the system proxy, timeouts and the internal host allowlist of your FreshRSS installation apply.

## Install

1. Download the zip of the latest version (`xExtension-ShareToGoToSocial-<version>.zip`) from the [Releases page](https://github.com/mbrami76/xExtension-ShareToGoToSocial/releases/latest) and unzip it. It contains one folder, `xExtension-ShareToGoToSocial`, with only the files FreshRSS needs.
2. Put that folder inside the `extensions/` directory of your FreshRSS installation, keeping its name. With Docker this is the directory you mounted into the container (for example `./extensions:/var/www/FreshRSS/extensions`). The web server user must be able to read the files (directories `755`, files `644`).
3. In FreshRSS open *Settings → Extensions* and enable **Share to GoToSocial**.
4. Open its settings (the *Manage* link), fill in the fields below and press **Save and test connection**.

If your GoToSocial instance is on a private network address, FreshRSS refuses to contact it by default: the FreshRSS administrator must allow it with `INTERNAL_HOST_ALLOWLIST` (entries of the form `host:port` or a CIDR range, see the FreshRSS documentation) and restart FreshRSS.

## Updating

1. Read the changes of the new version in [CHANGELOG.md](CHANGELOG.md) or in the notes of the release on the [Releases page](https://github.com/mbrami76/xExtension-ShareToGoToSocial/releases).
2. Download the new zip and unzip it.
3. Delete the old `xExtension-ShareToGoToSocial` folder from the `extensions/` directory and put the new folder there, with the same name and the same file permissions as above (with Docker, in the directory mounted into the container).
4. Reload FreshRSS and check the version shown in *Settings → Extensions*.

Your settings and token are stored by FreshRSS in each user's own configuration, not in the extension folder, so you do not need to enter them again.

## Create the access token (GoToSocial)

The extension posts as you, so it needs a **user** access token. An application-only token (client credentials) cannot post.

1. In GoToSocial open *Settings → Applications* and create a new application.
2. Give it the scope `write:statuses`. Add `read:accounts` as well if you want the "test connection" button to work (it calls `verify_credentials`); posting itself only needs `write:statuses`.
3. Create the access token for your account and copy it.
4. Paste it into the extension settings. It is stored only in that FreshRSS user's configuration (`data/users/<user>/config.php`); leave the field empty later to keep it, or tick "Remove stored token".

## Settings

| Setting | Meaning |
| --- | --- |
| Instance URL | Base address of your instance, https only, no path (for example `https://social.example.org`). |
| Access token | User token, see above. |
| Visibility | Default visibility (`unlisted` by default). The dialog remembers the last one used. |
| Language | Optional ISO language code of the post. |
| Template | Text of the post with the placeholders above. |
| Excerpt length | Characters of the article excerpt, `0` for none. |
| Hashtags | Words added as hashtags by `{hashtags}`. |

## Problems and debug log

Something not working? Switch on the optional **debug log** in the extension settings, repeat the action, copy the log into an issue. It records only event names and numbers (HTTP status, durations), never your instance address, user name, token or any post or article text. Details in [CONTRIBUTING.md](CONTRIBUTING.md).

## Development and tests

```sh
php -l extension.php Controllers/shareToGoToSocialController.php lib/*.php configure.phtml i18n/en/ext.php
php tests/run.php          # starts tests/mock.php itself (a mock GoToSocial)
# dialog logic with jsdom: npm i jsdom in a scratch directory, then
NODE_PATH=<scratch>/node_modules node tests/dialog.test.js
```

To add a language, copy `i18n/en/ext.php` to `i18n/<code>/ext.php` and translate the values, keeping all keys (see the FreshRSS extension documentation, *Translations*).

## Licence

GNU Affero General Public License v3.0, the same licence as FreshRSS (see `LICENSE`).
