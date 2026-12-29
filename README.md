Pheditor
=======

Pheditor is a single-file editor and file manager written in PHP.

![Pheditor - PHP file Editor](https://pheditor.ir/assets/image/screenrecord-desktop.gif "Pheditor PHP file editor")

### Features

- Code editor with syntax highlighting, tabs and search in files
- File manager: create, upload, download, rename, move, copy and delete
- File history and trash
- Password with optional two-factor authentication
- Permissions, IP restriction and activity log
- Restricted terminal and dark mode

---

### Requirements

- PHP 8.3 or above behind a web server
- The `zip` extension for downloading folders
- Node.js 20 or above, only for building from source

---

### Install

Run `npm install` and `npm run build`, then upload `dist/pheditor.php` to your server.


On the first visit, Pheditor writes a setup code to `pheditor.env.php`. Enter it and choose a password of at least 12 characters. The password can also be set with `php pheditor.php password`.

For development use `npm run dev`, and run the tests with `composer test`.

---

### Settings

Settings live in `pheditor.env.php` next to `pheditor.php`; environment variables with the same names override them.

| Setting | Purpose |
| --- | --- |
| `PHEDITOR_ROOT` | Folder that can be edited |
| `PHEDITOR_DATA_DIR` | History, trash and activity log |
| `PHEDITOR_MAX_REVISIONS` | Revisions kept for each file |
| `PHEDITOR_ALLOWED_IPS` | Allowed addresses or CIDR ranges |
| `PHEDITOR_ALLOW_HTTP` | Allow plain HTTP from other computers |
| `PHEDITOR_PERMISSIONS` | Allowed operations |
| `PHEDITOR_EXTENSIONS` | Editable file extensions |
| `PHEDITOR_TERMINAL_COMMANDS` | Extra terminal commands |

Paths listed in `.pheditorignore` inside the root folder are hidden.

Permissions: `newfile,newdir,editfile,deletefile,deletedir,renamefile,renamedir,changepassword,uploadfile,terminal,movefile`

---

### Two-factor authentication

Choose **2FA** in the editor and scan the code with any TOTP authenticator app. Keep the recovery codes safe. The server clock must be accurate. To disable it from the command line, run `php pheditor.php 2fa-disable`.

---


### Terminal

The built-in commands `help`, `pwd`, `cd`, `ls`, `cat`, `clear` and `exit` are read-only. Extra commands must match `PHEDITOR_TERMINAL_COMMANDS` exactly, for example `php -v,df -h`. They are not restricted by `.pheditorignore`, so never allow commands that run code from editable files.

---

### Security Model

Pheditor is a single-admin tool. It can edit PHP files, so access to it is as sensitive as SSH access to the server.

- Use HTTPS, two-factor authentication and an IP restriction or VPN.
- Grant only the permissions you need.
- Keep the data folder outside the web root when possible, especially on Nginx, which ignores `.htaccess`.

---
**Thanks to:**

[Laurent](https://github.com/slolo2000), [fjavierc](https://github.com/fjavierc), [Jidbo](https://github.com/Jidbo)
