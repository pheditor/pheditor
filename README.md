Pheditor
========

Pheditor is a code editor and file manager for your web server, shipped as a **single PHP file**. Upload it, open it in a browser and edit your project. It needs no database, no CDN and no Node.js on the server.

> This is the documentation of version 3, which is still in development (`3.0.0-dev`). Version 3 is a rewrite and is not a drop-in replacement for 2.x. See [Upgrading from 2.x](docs/INSTALL.md#upgrading-from-2x).

---

### Features

**Editor**

- Syntax highlighting for PHP, HTML, JavaScript, JSON, CSS, XML and Markdown; other files open as plain text
- Tabs with VS Code-like preview tabs, search and replace, go to line, re-indent and optional syntax error checking
- Indentation detection, indent guides and tabs/spaces conversion
- UTF-8, UTF-8 with BOM and Windows-1256 encodings
- Unsaved drafts kept in the browser, and a diff and merge view when a file changes on the server
- Editor settings kept in the browser: font size, line wrapping and a check of the active file for changes every 30 seconds
- Large (up to 10 MB) and binary files open only after confirmation

**File manager**

- Create, rename, move, copy, delete and download files and folders
- Upload by drag and drop, with safe ZIP extraction that never overwrites
- Move files and folders by dragging them in the file tree
- Go to file, search and replace across files with regular expressions
- File history with diff and restore, and a trash for deleted files

**Security**

- Password set on first visit using a setup code, with optional two-factor authentication

- HTTPS requirement, IP restriction, login rate limit, CSRF protection and a strict Content Security Policy
- Granular permissions, `.pheditorignore` and an activity log
- Restricted terminal that runs no shell

**Interface**

- Light, dark and automatic themes, mobile layout and keyboard shortcuts
- English, Arabic, German, Spanish, Persian, French, Portuguese, Russian and Turkish, including right-to-left layout

---

### Requirements

| Where | Requirement |
| --- | --- |
| Server | PHP 8.3 or above |
| Server, optional | `zip` extension (folder download, ZIP extraction), `iconv` (Windows-1256), `proc_open` (extra terminal commands) |
| Browser | A current browser: Chrome or Edge 123+, Firefox 125+, Safari 17.5+ |
| Building only | Node.js 20 or above |

---

### Quick start

If a 3.x release is published on the [releases page](https://github.com/pheditor/pheditor/releases), download its `pheditor.php`. Otherwise build it:

    git clone https://github.com/pheditor/pheditor.git
    cd pheditor
    npm install
    npm run build

The result is `dist/pheditor.php`. Then:


1. Upload it to a folder of your site that PHP can write to.
2. Open it in the browser over HTTPS. A setup code is written to `pheditor.env.php` next to it.
3. Copy the value of `PHEDITOR_SETUP_CODE`, then choose a password of at least 12 characters.

See the [installation guide](docs/INSTALL.md) for shared hosting, Apache, Nginx, local use and troubleshooting.

---

### Settings

Settings live in `pheditor.env.php` next to `pheditor.php`. Remove the leading `#` of a setting to change it. Environment variables with the same names override the file.

| Setting | Default | Purpose |
| --- | --- | --- |
| `PHEDITOR_ROOT` | Folder of `pheditor.php` | Folder that can be edited (full path) |
| `PHEDITOR_DATA_DIR` | `pheditor-data` next to `pheditor.php` | Revisions, trash and activity log |
| `PHEDITOR_MAX_REVISIONS` | `10` | Revisions kept for each file |
| `PHEDITOR_ALLOWED_IPS` | Everyone | Comma separated addresses or CIDR ranges |
| `PHEDITOR_ALLOW_HTTP` | `0` | Set to `1` to allow plain HTTP from other computers |
| `PHEDITOR_PERMISSIONS` | All | Comma separated permissions |
| `PHEDITOR_EXTENSIONS` | `txt,php,htm,html,js,css,md,xml,json,yml,yaml,sql,py,ts,sh,svg` | Editable extensions; replaces the default list |
| `PHEDITOR_TERMINAL_COMMANDS` | None | Extra terminal commands |

The location of the config file can only be changed with the `PHEDITOR_CONFIG` environment variable.

#### Permissions

| Permission | Allows |
| --- | --- |
| `newfile` | Create and copy files, restore from trash |
| `newdir` | Create and copy folders, create folders while restoring or extracting |

| `editfile` | Save and replace in files |
| `deletefile` | Delete files, view and purge the trash |
| `deletedir` | Delete empty folders |
| `renamefile`, `renamedir` | Rename files or folders |
| `movefile` | Move files and folders |
| `uploadfile` | Upload files and extract ZIP archives |
| `changepassword` | Change the password and manage 2FA |
| `terminal` | Use the terminal |

An empty value means all permissions. Browsing, searching, downloading and the activity log need no permission.

#### Hiding files

Paths listed in `.pheditorignore` inside the root folder are hidden. The syntax is similar to `.gitignore` (`*`, `**`, `?`, trailing `/` for folders, `#` comments), matching ignores letter case and negation with `!` is not supported.

    node_modules/
    vendor/
    config/secrets.php
    *.sql

---

### What is visible and editable

- Only files with an editable extension are listed. Files without an extension are not shown.
- Files and folders starting with a dot, such as `.env` or `.htaccess`, are never shown.
- `pheditor.php`, its config file and the data folder cannot be opened or changed.
- Folders can be deleted only when they are empty.

| Limit | Value |
| --- | --- |
| Edit without confirmation | 2 MB |

| Edit with confirmation | 10 MB |
| Upload, per file | 2 MB |
| ZIP upload | 10 MB, 1000 entries, 20 MB extracted |
| Download | 20 MB |
| Search | 5000 files, 2000 folders, 1000 matches, 10 seconds |
| Trash | 100 files |
| Open tabs | 12 |

The PHP and web server request size limits also apply. See [request size limits](docs/INSTALL.md#request-size-limits).

---

### Keyboard shortcuts

On macOS use `⌘` for `Ctrl` and `⌥` for `Alt`, except where noted. The full list is behind the **?** button.

| Keys | Action |
| --- | --- |
| `Ctrl+P` | Go to file |
| `Ctrl+S` | Save |
| `Ctrl+Shift+F` | Search in files |
| `Ctrl+Shift+E` | Focus explorer |
| `Ctrl+B` | Toggle sidebar |
| `Ctrl+J` or ``Ctrl+` `` | Toggle terminal |
| `Alt+W` | Close tab |
| `Alt+PageUp`, `Alt+PageDown` | Previous or next tab |
| `Alt+1…9` | Go to tab |
| `Ctrl+F`, `Ctrl+H` | Find, replace (`⌥⌘F` on macOS) |
| `Ctrl+G` | Go to line |
| `Shift+Alt+F` | Re-indent |
| `F2`, `Delete` | Rename or delete in the explorer (`⌘⌫` on macOS) |


---

### Terminal

The built-in commands `help`, `pwd`, `cd`, `ls`, `cat`, `clear` and `exit` are read-only. Extra commands must match an entry of `PHEDITOR_TERMINAL_COMMANDS` exactly, with the same arguments:

    PHEDITOR_TERMINAL_COMMANDS=php -v,df -h

- No shell is used, so pipes, redirections, wildcards and variables do not work.
- Extra commands always run in the root folder, even after `cd`.
- They stop after 15 seconds or 256 KB of output.
- They are not restricted by `.pheditorignore`. Never allow commands that run code from editable files.

---

### Two-factor authentication

Choose **Account → 2FA** and scan the code with any TOTP authenticator app. Keep the eight recovery codes safe; each works once. The server clock must be accurate. To disable it without the app, see [lost access](docs/INSTALL.md#lost-access).

---

### Security model

Pheditor is a single-admin tool. It can edit PHP files, so access to it is as sensitive as SSH access to the server.

- Use HTTPS, two-factor authentication and an IP restriction or VPN.
- Grant only the permissions you need.
- Keep the data folder outside the web root when possible, especially on Nginx, which ignores `.htaccess`.
- Sessions end after 2 hours without activity and after 12 hours at most. The periodic file check does not count as activity.
- Sign-in attempts are limited to 5 per address and 50 in total within 15 minutes.
- Remove Pheditor from the server when you no longer need it.


---

### Documentation

- [Installation guide](docs/INSTALL.md)
- [Development guide](docs/DEVELOPMENT.md)

---

### License

[MIT](LICENSE)

**Thanks to:**

[Laurent](https://github.com/slolo2000), [fjavierc](https://github.com/fjavierc), [Jidbo](https://github.com/Jidbo)
