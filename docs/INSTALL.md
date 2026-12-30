# Installation guide

## Getting `pheditor.php`

Only the single file `pheditor.php` goes to the server.

### From a release

If a 3.x version is listed on the [releases page](https://github.com/pheditor/pheditor/releases), download `pheditor.php` from its assets. To verify it, download `pheditor.php.sha256` as well and run:

    sha256sum -c pheditor.php.sha256

On macOS use `shasum -a 256 -c pheditor.php.sha256`.


### From source

Node.js 20 or above is needed on your own computer, not on the server.

    git clone https://github.com/pheditor/pheditor.git
    cd pheditor
    npm install
    npm run build

The file is written to `dist/pheditor.php`.

`composer create-project pheditor/pheditor` downloads the source of 3.x, not a ready file, so the build steps above are still needed.

## Shared hosting (DirectAdmin, cPanel and similar)

No command line access is needed.

1. Select PHP 8.3 or above for your domain.
2. In the file manager or over FTP, create a folder with a hard to guess name, for example `public_html/manage-7f3a`.
3. Upload `pheditor.php` into it.
4. Open `https://example.com/manage-7f3a/pheditor.php`.
5. Open `pheditor.env.php` in the hosting file manager and copy the value of `PHEDITOR_SETUP_CODE`.
6. Enter the code and a password of at least 12 characters.

At this point Pheditor edits only its own folder. To edit the whole site, change this line in `pheditor.env.php` and reload:

    PHEDITOR_ROOT=/home/user/domains/example.com/public_html

The template in that file shows the current full path, which helps you write the new one. For a WordPress site, use the folder that contains `wp-config.php`.

Recommended additions:


    PHEDITOR_DATA_DIR=/home/user/pheditor-data
    PHEDITOR_ALLOWED_IPS=203.0.113.10

PHP must be able to write to the data folder. With `open_basedir` enabled, the folder must be inside an allowed path.

## Apache

Upload the file into the document root or a folder of it. The data folder receives an `.htaccess` file that denies web access.

For an extra layer, protect the folder with HTTP Basic authentication:

    AuthType Basic
    AuthName "Restricted"
    AuthUserFile /etc/apache2/.htpasswd
    Require valid-user

## Nginx with PHP-FPM

    location = /manage/pheditor.php {
        allow 203.0.113.10;
        deny all;
        client_max_body_size 16m;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location ^~ /manage/pheditor-data/ {
        deny all;
    }

Nginx ignores `.htaccess`, so add the second block or move the data folder outside the web root.


## Local use

    php -S 127.0.0.1:8080 -t dist

Open `http://127.0.0.1:8080/pheditor.php`. Plain HTTP is allowed from the same computer. From a source checkout, `npm run serve` does the same.

## Setting the password from the command line

    php pheditor.php password

Run it as the user PHP runs as, for example with `sudo -u www-data`. The config file is written with mode `0640`, so a file owned by another user may be unreadable for the web server.

## Environment variables

Every setting can be given as an environment variable, which overrides the config file. A password hash can be created with:

    php -r "echo password_hash('your long password', PASSWORD_DEFAULT), PHP_EOL;"

Put it in `PHEDITOR_PASSWORD_HASH`. The password then cannot be changed from the editor. The command above may remain in your shell history.

PHP-FPM clears environment variables by default (`clear_env`), so define them in the pool configuration.

## HTTPS and reverse proxies

Sign-in requires HTTPS unless the request comes from the same computer. If you must use HTTP, create `pheditor.env.php` yourself before the first visit:

    <?php exit; ?>
    PHEDITOR_ALLOW_HTTP=1

The password and all file contents then travel unencrypted.


Behind a reverse proxy or CDN:

- Pheditor treats a request as secure when the proxy sends `X-Forwarded-Proto: https`. Make sure your proxy sets or overwrites this header.
- The IP restriction and login limit see the address of the proxy, not of the visitor, unless the web server restores the real address (`mod_remoteip` or `ngx_http_realip_module`).
- A proxy on the same server makes requests look local, which skips the HTTPS requirement. Redirect HTTP to HTTPS at the proxy.

## Request size limits

Files are sent base64 encoded, which adds about a third to their size. To use the full limits, set at least:

| Setting | Value |
| --- | --- |
| PHP `post_max_size` | `16M` |
| PHP `memory_limit` | `128M` |
| Nginx `client_max_body_size` | `16m` |

## Updating

Replace `pheditor.php` with the new file. Keep `pheditor.env.php` and the data folder. You will have to sign in again if the session expired.

## Uninstalling

Delete `pheditor.php`, `pheditor.env.php` and the data folder.

## Upgrading from 2.x

Version 3 does not read the settings, password, history or log of 2.x.

1. Note the settings you changed at the top of your old file.
2. Back up and remove the old file.
3. Install version 3 and choose a new password.
4. Recreate your settings:


| 2.x constant | 3.x equivalent |
| --- | --- |
| `PASSWORD` | Set on first visit; there is no default password |
| `MAIN_DIR` | `PHEDITOR_ROOT` |
| `ACCESS_IP` | `PHEDITOR_ALLOWED_IPS` |
| `MAX_HISTORY_FILES` | `PHEDITOR_MAX_REVISIONS` |
| `HISTORY_PATH`, `LOG_FILE` | `PHEDITOR_DATA_DIR` |
| `PERMISSIONS` | `PHEDITOR_PERMISSIONS` |
| `PATTERN_FILES` | `PHEDITOR_EXTENSIONS` |
| `PATTERN_DIRECTORIES` | `.pheditorignore` |
| `TERMINAL_COMMANDS` | `PHEDITOR_TERMINAL_COMMANDS`, which now takes exact commands |
| `LOCAL_ASSETS`, `EDITOR_THEME` | Removed; assets are built in |

The `tpl` extension is no longer editable by default.

## Lost access

**Forgotten password.** Run `php pheditor.php password`, or delete the `PHEDITOR_PASSWORD_HASH` line from `pheditor.env.php` and reload the page to get a new setup code. Do the latter immediately, and finish the setup right away.

**Lost authenticator.** Use a recovery code, run `php pheditor.php 2fa-disable`, or delete the `PHEDITOR_TOTP_SECRET`, `PHEDITOR_TOTP_STEP` and `PHEDITOR_TOTP_RECOVERY` lines from `pheditor.env.php`.

**Too many attempts.** Wait 15 minutes without trying, or delete the `pheditor-*` attempt files from the temporary folder of PHP.

## Troubleshooting

| Problem | Solution |
| --- | --- |
| "The config file cannot be written" | Make the folder of `pheditor.php` writable for PHP |
| `pheditor.env.php` cannot be read over FTP | PHP runs as another user; use the command line or an environment variable for the password |
| "HTTPS is required" | Open the page over HTTPS, see above for proxies |
| "Invalid request or root folder" | `PHEDITOR_ROOT` does not exist or is not allowed by `open_basedir` |

| A file is missing from the tree | Check its extension, a leading dot and `.pheditorignore` |
| Saving or uploading a large file fails | Raise the request size limits |
| Two-factor codes are rejected | Synchronize the server clock |
| Folder download or ZIP extraction fails | Install the PHP `zip` extension |