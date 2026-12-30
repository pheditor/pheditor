# Development guide

## Setup

Requirements: Node.js 20 or above and PHP 8.3 or above in your `PATH`. Composer is optional.

    npm install
    npm run dev

| Command | Purpose |
| --- | --- |
| `npm run dev` | Build into `dist/dev`, serve it, rebuild on changes and reload the browser |
| `npm run build` | Build the minified `dist/pheditor.php` |
| `npm run serve` | Serve `dist` on `127.0.0.1:8080` |
| `composer test` or `php tests/files.php` | Run the tests |

The development server runs at `http://127.0.0.1:8080/pheditor.php`, with live reload on port `35729`. Its config file is `dist/dev/pheditor.env.php`. Unless `PHEDITOR_ROOT` is set there or in the environment, it edits the repository itself, so saving in the browser changes your working copy.

## Build

`build.mjs` produces one PHP file:

1. esbuild bundles `src/editor.js` and `src/editor.css` (minified, IIFE, ES2022).
2. The JSON files of `src/lang` become the `PHEDITOR_LANGUAGES` constant.
3. `security.php`, `files.php`, `terminal.php` and `i18n.php` are concatenated without their opening tag and `declare` statement.
4. The results replace the placeholders of `src/index.php`.


Rules that follow from this:

- A new PHP file must be added to the list in `build.mjs`, and must start with `<?php` followed by `declare(strict_types=1);`.
- The Content Security Policy blocks external resources and inline styles or scripts without the nonce. Bundle everything.
- Do not edit files in `dist`.

## Source layout

| File | Responsibility |
| --- | --- |
| `index.php` | Configuration, CLI, authentication, 2FA, request handling and HTML |
| `files.php` | Paths, file operations, search, revisions, trash, ZIP and the action dispatcher |
| `security.php` | Data folder, activity log, Base32 and TOTP |
| `terminal.php` | Built-in and configured commands |
| `i18n.php`, `i18n.js` | Translations |
| `editor.js` | CodeMirror setup, theme and layout |
| `files.js` | File tree, menus, dialogs and wiring of the modules |
| `tabs.js` | Open files, saving, preview tabs and external changes |
| `compare.js`, `history.js`, `drafts.js` | Merge view, revisions and local drafts |
| `search.js`, `quickopen.js` | Search in files and go to file |
| `upload.js`, `extras.js` | Uploads, download, move, copy, trash, activity and 2FA |
| `terminal.js`, `shortcuts.js` | Terminal panel and keyboard shortcuts |
| `languages.js`, `indent.js`, `indent-guides.js`, `lint.js` | Editor features |

## Request flow

`index.php` handles a request in this order: command line actions, security headers, configuration, IP restriction, HTTPS check, session, then one of:

- A JSON `POST` from the editor, which needs an authenticated session and the `X-CSRF-Token` header.
- A form `POST` for setup, login or logout, followed by a redirect.
- The HTML page.


## Internal API

The editor posts `{"action": "...", ...}` to the script itself. It is internal and may change between versions.

| Actions | Purpose |
| --- | --- |
| `list`, `files` | Tree and file list |
| `open`, `check`, `save` | Read, compare hashes and write |
| `search`, `replace` | Search in files |
| `create`, `mkdir`, `upload`, `extract` | New entries |
| `rename`, `delete`, `move`, `copy`, `download` | Existing entries |
| `revisions`, `revision` | History |
| `trash`, `restore`, `purge` | Trash |
| `activity`, `terminal` | Log and terminal |
| `password`, `2fa` | Account, handled in `index.php` |

Errors are returned as `{"error": "..."}` with status `400` or `401`. Account errors are returned with status `200`. `save` and `replace` require the hash of the content that was read, so concurrent changes are not overwritten.

## Storage

| Location | Content |
| --- | --- |
| `pheditor.env.php` | Settings, password hash and 2FA secrets |
| `pheditor-data/revisions/<hash of relative path>/` | Base64 encoded revisions |
| `pheditor-data/trash/` | Deleted files with their paths |
| `pheditor-data/activity.log.php` | One JSON event per line, rotated at 1 MB |
| Temporary folder of PHP | Login attempt counters |
| Browser | `pheditor.theme`, `pheditor.lint`, `pheditor.terminal`, `pheditor.draft:*` and the `pheditor_lang` cookie |

Stored PHP files start with `<?php exit; ?>`, so requesting them over the web returns nothing.

## Common tasks


### Add a language

1. Copy `src/lang/en.json` to `src/lang/<code>.json`, using a two letter code.
2. Set `_name` and `_dir` (`ltr` or `rtl`) and translate the values. Keep the `{placeholders}`.
3. Optionally add `cm.*` keys to translate the CodeMirror panels, as in `fa.json`.

The build picks the file up automatically. Missing keys fall back to English.

### Add syntax highlighting

1. Add the CodeMirror language package to `package.json`.
2. Map the extension in `src/languages.js`.
3. Add the language name to `indentable` in `src/editor.js` if it can be re-indented.
4. Add the extension to `PHEDITOR_EXTENSIONS` in `files.php` if it is not there.

### Add a file action

1. Handle it in `runFileAction()` and check a permission with `requirePermission()`.
2. Resolve every path with `resolvePath()`, and new names with `newPath()`.
3. If it changes or exports data, add it to the logged actions in `handleFileRequest()` and add an `event_<action>` string.
4. Add a test to `tests/files.php`.

## Conventions

- PHP uses `declare(strict_types=1)` and DocBlocks on functions.
- Every user facing string goes through `t()` or `e()`.
- Use the HTML dialogs instead of `alert`, `confirm` and `prompt`.
- Write files with `writeFileSafely()`.

## Testing


`tests/files.php` covers file operations, revisions, trash, TOTP, path confinement, extensions and IP ranges. It does not cover `index.php`, `terminal.php` or the JavaScript, so check these by hand: setup, login with and without 2FA, saving, terminal commands, a mobile viewport and a right-to-left language. Path handling differs on Windows, so test changes to it there too.

## Releasing

1. Set the same version in `src/index.php` (`PHEDITOR_VERSION`) and `package.json`.
2. Run the tests and the build.
3. Commit, then tag with the version number and push the tag:

        git tag 3.0.0
        git push origin 3.0.0

The `Release` workflow tests and builds the tag and publishes `pheditor.php` with its checksum. It stops if the tag differs from `PHEDITOR_VERSION`. A tag with a suffix, such as `3.0.0-beta.1`, becomes a pre-release.