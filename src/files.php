<?php

declare(strict_types=1);

const PHEDITOR_EXTENSIONS = ['txt', 'php', 'htm', 'html', 'js', 'css', 'md', 'xml', 'json', 'yml', 'yaml', 'sql', 'py', 'ts', 'sh', 'svg'];
const PHEDITOR_MAX_FILE_BYTES = 2097152;
const PHEDITOR_MAX_FORCED_BYTES = 10485760;
const PHEDITOR_PERMISSIONS = ['newfile', 'newdir', 'editfile', 'deletefile', 'deletedir', 'renamefile', 'renamedir', 'changepassword', 'uploadfile', 'terminal', 'movefile', 'chmod'];
const PHEDITOR_NAME_PATTERN = '#^(?!\.|pheditor-data$|pheditor\.env\.php$)[^/\\\\\x00-\x1F]+$#iu';
const PHEDITOR_SEARCH_MAX_FILES = 5000;
const PHEDITOR_SEARCH_MAX_FOLDERS = 2000;
const PHEDITOR_SEARCH_MAX_MATCHES = 1000;
const PHEDITOR_SEARCH_MAX_SECONDS = 10;
const PHEDITOR_SEARCH_MAX_QUERY = 1000;
const PHEDITOR_TRASH_MAX = 100;
const PHEDITOR_DOWNLOAD_MAX_BYTES = 20971520;
const PHEDITOR_IMAGE_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon'];

/**
 * Tells whether a path is the base itself or lies inside it, ignoring letter case.
 */
function isWithin(string $path, string $base): bool
{
    return stripos($path . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR) === 0;
}
/**
 * Resolves a relative path inside the root, or null when it is missing or off limits.
 *
 * @param array{root: string, data: string, revisions: int, protected: list<string|false>, ignore: list<array{0: string, 1: bool}>} $settings
 */
function resolvePath(array $settings, string $relative): ?string
{
    $forbidden = '#(^|/)(\.|pheditor-data(/|$)|pheditor\.env\.php$)#i';

    if (PHP_OS_FAMILY === 'Windows') {
        $relative = str_replace('\\', '/', $relative);

        if (preg_match('#~\d|:|[. ](/|$)#', $relative) === 1) {
            return null;
        }
    }
    if (str_contains($relative, "\0") || preg_match($forbidden, $relative) === 1) {
        return null;
    }

    $root = $settings['root'];
    $path = realpath($root . '/' . $relative);
    $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    if ($path === false || ($path !== $root && !str_starts_with($path, $prefix))) {
        return null;
    }

    $resolved = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($prefix)));
    foreach (array_filter([...$settings['protected'], realpath($settings['data'])]) as $guarded) {

        if (isWithin($path, $guarded)) {
            return null;
        }
    }

    if ($path !== $root && preg_match($forbidden, $resolved) === 1) {
        return null;
    }

    $folder = is_dir($path);

    if ($path !== $root && (isIgnored($settings['ignore'], trim($relative, '/'), $folder) || isIgnored($settings['ignore'], $resolved, $folder))) {
        return null;
    }

    return $path;
}

/**
 * Lists the visible folders and editable files of a directory, folders first.
 *
 * @return list<array{name: string, path: string, folder: bool}>
 */
function listDirectory(array $settings, string $relative): array
{
    $directory = resolvePath($settings, $relative);

    if ($directory === null || !is_dir($directory)) {
        throw new RuntimeException(t('folder_not_found'));
    }

    $entries = [];

    foreach (scandir($directory) ?: [] as $name) {
        $child = ltrim("{$relative}/{$name}", '/');
        $path = resolvePath($settings, $child);

        if ($path === null || (!is_dir($path) && !isEditable($path) && imageType($path) === null)) {
            continue;
        }

        $entries[] = ['name' => $name, 'path' => $child, 'folder' => is_dir($path)];
    }


    usort($entries, fn (array $a, array $b): int => [$b['folder'], $a['name']] <=> [$a['folder'], $b['name']]);

    return $entries;
}

/**
 * Lists the paths of the visible editable files, nearest folders first, without following symbolic links.
 *
 * @return array{files: list<string>, truncated: bool}
 */
function listFiles(array $settings): array
{
    $folders = [''];
    $files = [];


    for ($index = 0; $index < count($folders); $index++) {
        if ($index >= PHEDITOR_SEARCH_MAX_FOLDERS) {
            return ['files' => $files, 'truncated' => true];
        }

        $directory = resolvePath($settings, $folders[$index]);

        if ($directory === null || !is_readable($directory)) {
            continue;
        }

        foreach (listDirectory($settings, $folders[$index]) as $entry) {
            if ($entry['folder']) {
                if (!is_link($settings['root'] . '/' . $entry['path'])) {
                    $folders[] = $entry['path'];
                }

                continue;
            }

            if (count($files) >= PHEDITOR_SEARCH_MAX_FILES) {
                return ['files' => $files, 'truncated' => true];
            }

            $files[] = $entry['path'];
        }
    }

    return ['files' => $files, 'truncated' => false];
}
/**
 * Resolves the path of an existing file with an editable extension.
 */
function editablePath(array $settings, string $relative): string
{
    $path = resolvePath($settings, $relative);

    if ($path === null || !is_file($path) || !isEditable($path)) {
        throw new RuntimeException(t('file_not_editable'));
    }

    return $path;
}
/**
 * Returns the media type of a previewable image, or null for other files.
 */
function imageType(string $name): ?string
{
    return PHEDITOR_IMAGE_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
}

/**
 * Reads an image for the preview.

 *
 * @return array{content: string, type: string}
 */
function readImage(array $settings, string $relative): array
{
    $path = resolvePath($settings, $relative);
    $type = $path === null || !is_file($path) ? null : imageType($path);

    if ($type === null || filesize($path) > PHEDITOR_MAX_FORCED_BYTES) {
        throw new RuntimeException(t('file_not_editable'));
    }

    return ['content' => base64_encode((string) file_get_contents($path)), 'type' => $type];
}

/**
 * Tells whether content is neither UTF-8 nor Windows-1256 text.
 */
function isBinaryContent(string $content): bool
{
    if (str_contains($content, "\0")) {
        return true;
    }


    return preg_match('//u', $content) !== 1
        && (!function_exists('iconv') || preg_match('/[\x01-\x08\x0E-\x1A\x1C-\x1F]/', $content) === 1);
}

/**
 * Converts the bytes of a text file to UTF-8 and detects their encoding.
 *
 * @return array{0: string, 1: string} Text without BOM and encoding name.
 */
function decodeContent(string $content): array
{
    if (preg_match('//u', $content) !== 1) {
        return [(string) iconv('CP1256', 'UTF-8', $content), 'windows1256'];
    }

    return str_starts_with($content, "\xEF\xBB\xBF") ? [substr($content, 3), 'utf8bom'] : [$content, 'utf8'];
}

/**
 * Converts UTF-8 text to the bytes of the requested encoding.
 */
function encodeContent(string $text, mixed $encoding): string
{
    if ($encoding === 'utf8') {
        return $text;
    }

    if ($encoding === 'utf8bom') {
        return "\xEF\xBB\xBF" . $text;
    }

    if ($encoding !== 'windows1256' || !function_exists('iconv')) {

        throw new RuntimeException(t('encoding_unsupported'));
    }

    $source = str_replace("\u{06CC}", "\u{064A}", $text);
    $encoded = @iconv('UTF-8', 'CP1256', $source);

    if ($encoded === false || iconv('CP1256', 'UTF-8', $encoded) !== $source) {
        throw new RuntimeException(t('encoding_1256'));
    }

    return $encoded;
}

/**
 * Reads an editable file; large and binary files are only read when forced.

 *
 * @return array{0: string, 1: string} Absolute path and content.
 */
function readEditableFile(array $settings, string $relative, bool $force = false): array
{
    $path = editablePath($settings, $relative);

    if (filesize($path) > ($force ? PHEDITOR_MAX_FORCED_BYTES : PHEDITOR_MAX_FILE_BYTES)) {
        throw new RuntimeException(t('too_large_edit'));
    }

    $content = file_get_contents($path);

    if ($content === false || (!$force && isBinaryContent($content))) {
        throw new RuntimeException(t('text_only'));
    }

    return [$path, $content];
}

/**
 * Returns a file for the editor, or asks for a confirmation when it is large or binary.
 *
 * @return array<string, mixed>
 */
function openEditableFile(array $settings, string $relative, bool $force): array
{
    $path = editablePath($settings, $relative);
    $size = (int) filesize($path);
    $large = $size > PHEDITOR_MAX_FILE_BYTES;

    if ($size > PHEDITOR_MAX_FORCED_BYTES) {

        throw new RuntimeException(t('too_large_edit'));
    }

    if ($large && !$force) {
        $sample = (string) file_get_contents($path, false, null, 0, 8192);

        return ['confirm' => ['large' => true, 'binary' => str_contains($sample, "\0"), 'size' => $size]];
    }

    [, $content] = readEditableFile($settings, $relative, true);
    $binary = isBinaryContent($content);

    if ($binary && !$force) {
        return ['confirm' => ['large' => false, 'binary' => true, 'size' => $size]];
    }

    [$text, $encoding] = $binary ? [base64_encode($content), null] : decodeContent($content);

    return [
        'content' => $text,
        'encoding' => $encoding,
        'hash' => hash('sha256', $content),
        'binary' => $binary,
        'forced' => $large || $binary,
    ];
}

/**
 * Builds the regular expression of a search request.
 */
function searchPattern(array $input): string
{
    $query = $input['query'] ?? null;

    if (!is_string($query) || $query === '' || strlen($query) > PHEDITOR_SEARCH_MAX_QUERY || strpbrk($query, "\0\x01") !== false) {
        throw new RuntimeException(t('invalid_search'));
    }

    $body = empty($input['regex']) ? preg_quote($query) : $query;

    if (!empty($input['word'])) {
        $letter = '[\p{L}\p{M}\p{N}_\x{200C}]';
        $body = "(?<!{$letter})(?:{$body})(?!{$letter})";
    }

    $pattern = "\x01(*ANYCRLF){$body}\x01um" . (empty($input['case']) ? 'i' : '');

    if (@preg_match($pattern, '') !== 0) {
        throw new RuntimeException(t('invalid_pattern'));
    }

    return $pattern;

}

/**
 * Cuts a byte range out of a UTF-8 text without splitting a character.
 */
function textSlice(string $content, int $from, int $to): string
{
    while ($from < $to && (ord($content[$from]) & 0xC0) === 0x80) {
        $from++;
    }

    while ($to > $from && $to < strlen($content) && (ord($content[$to]) & 0xC0) === 0x80) {
        $to--;
    }

    return substr($content, $from, $to - $from);
}

/**
 * Finds the matches of one file with a short preview of their lines, or null when the pattern fails on it.
 *
 * @return list<array{line: int, before: string, match: string, after: string}>|null
 */
function findMatches(string $pattern, string $content, int $limit): ?array
{
    $matches = [];
    $line = 1;
    $lineStart = 0;
    $last = 0;
    $firstLine = fn (string $text): string => substr($text, 0, strcspn($text, "\r\n"));

    $result = preg_replace_callback($pattern, function (array $found) use ($content, $firstLine, &$matches, &$line, &$lineStart, &$last): string {

        [$text, $offset] = $found[0];
        $skipped = substr($content, $last, $offset - $last);
        $break = strrpos($skipped, "\n");

        if ($break !== false) {
            $line += substr_count($skipped, "\n");
            $lineStart = $last + $break + 1;
        }

        $last = $offset;
        $end = $offset + strlen($text);
        $matches[] = [
            'line' => $line,
            'before' => textSlice($content, max($lineStart, $offset - 80), $offset),
            'match' => $firstLine(textSlice($content, $offset, min($end, $offset + 200))),
            'after' => $firstLine(textSlice($content, $end, min(strlen($content), $end + 120))),
        ];

        return '';
    }, $content, $limit, $count, PREG_OFFSET_CAPTURE);

    return $result === null ? null : $matches;
}

/**
 * Searches the visible editable files.
 *
 * @return array{results: list<array{path: string, hash: string, matches: list<array<string, mixed>>}>, truncated: bool}
 */
function searchFiles(array $settings, array $input): array
{
    $pattern = searchPattern($input);

    ['files' => $files, 'truncated' => $truncated] = listFiles($settings);
    $results = [];
    $remaining = PHEDITOR_SEARCH_MAX_MATCHES;
    $deadline = microtime(true) + PHEDITOR_SEARCH_MAX_SECONDS;

    foreach ($files as $relative) {
        if ($remaining === 0 || microtime(true) > $deadline) {
            $truncated = true;
            break;
        }

        if (!is_readable($settings['root'] . '/' . $relative)) {
            continue;
        }

        try {
            [, $raw] = readEditableFile($settings, $relative);
        } catch (RuntimeException) {
            continue;
        }


        [$content] = decodeContent($raw);
        $matches = findMatches($pattern, $content, $remaining);

        if ($matches === null) {
            $truncated = true;
        } elseif ($matches !== []) {
            $results[] = ['path' => $relative, 'hash' => hash('sha256', $raw), 'matches' => $matches];
            $remaining -= count($matches);
        }
    }

    return ['results' => $results, 'truncated' => $truncated || $remaining === 0];

}

/**
 * Writes new content over a file that is unchanged since it was read by the client, keeping a revision.
 *
 * @return string Hash of the stored content.
 */
function saveFile(array $settings, string $path, string $current, string $content, mixed $hash, bool $force = false): string
{

    requirePermission($settings, 'editfile');

    if ($hash !== hash('sha256', $current)) {
        throw new RuntimeException(t('file_changed'));
    }

    if (strlen($content) > ($force ? PHEDITOR_MAX_FORCED_BYTES : PHEDITOR_MAX_FILE_BYTES)) {
        throw new RuntimeException(t('too_large_save'));
    }

    if (!is_writable($path)) {
        throw new RuntimeException(t('file_not_writable'));
    }

    if ($content !== $current) {
        backupFile($settings, $path, $current);

        if (!writeFileSafely($path, $content)) {
            throw new RuntimeException(t('save_failed'));
        }
    }

    return hash('sha256', $content);

}

/**
 * Replaces every match inside one file.
 *
 * @return array{count: int, hash: string}
 */
function replaceInFile(array $settings, string $relative, array $input): array
{
    requirePermission($settings, 'editfile');

    $pattern = searchPattern($input);
    $replacement = $input['replacement'] ?? null;

    if (!is_string($replacement) || strlen($replacement) > PHEDITOR_SEARCH_MAX_QUERY) {
        throw new RuntimeException(t('invalid_replacement'));
    }

    [$file, $current] = readEditableFile($settings, $relative);

    [$text, $encoding] = decodeContent($current);

    $content = empty($input['regex'])
        ? preg_replace_callback($pattern, fn (): string => $replacement, $text, -1, $count)
        : preg_replace($pattern, $replacement, $text, -1, $count);

    if ($content === null) {
        throw new RuntimeException(t('pattern_complex'));
    }

    $content = encodeContent($content, $encoding);

    return ['count' => $count, 'hash' => saveFile($settings, $file, $current, $content, $input['hash'] ?? '')];
}

/**
 * Lists the revision files of a folder, oldest first, without treating its path as a pattern.
 *
 * @return list<string>
 */
function revisionFiles(string $directory): array
{
    $names = is_dir($directory) ? (scandir($directory) ?: []) : [];
    $revisions = array_filter($names, fn (string $name): bool => str_ends_with($name, '.php'));

    return array_values(array_map(fn (string $name): string => "{$directory}/{$name}", $revisions));
}
/**
 * Returns the folder that holds the revisions of a file.
 */
function revisionDirectory(array $settings, string $path): string
{
    $directory = $settings['data'] . '/revisions/' . hash('sha256', relativeToRoot($settings['root'], $path));
    $legacy = $settings['data'] . '/revisions/' . hash('sha256', $path);

    if (!is_dir($directory) && is_dir($legacy)) {
        rename($legacy, $directory);
    }

    return $directory;
}

/**
 * Stores a revision as a guarded, encoded file and prunes the oldest ones.
 */
function backupFile(array $settings, string $path, string $content): void
{
    $directory = revisionDirectory($settings, $path);

    if (!ensureDataDirectory($settings['data']) || (!is_dir($directory) && !mkdir($directory, 0750, true))) {
        throw new RuntimeException(t('backup_folder_failed'));
    }

    $revision = $directory . '/' . (new DateTime())->format('Ymd-His-u') . '.php';

    if (file_put_contents($revision, PHEDITOR_CONFIG_GUARD . "\n" . base64_encode($content), LOCK_EX) === false) {
        throw new RuntimeException(t('backup_failed'));
    }


    $revisions = revisionFiles($directory);

    foreach (array_slice($revisions, 0, max(0, count($revisions) - $settings['revisions'])) as $old) {
        unlink($old);
    }
}

/**
 * Lists the revisions of a file, newest first.
 *
 * @return list<array{id: string, time: int, size: int}>
 */
function listRevisions(array $settings, string $path): array
{
    $header = strlen(PHEDITOR_CONFIG_GUARD) + 1;

    return array_map(fn (string $revision): array => [
        'id' => basename($revision, '.php'),
        'time' => (int) filemtime($revision),
        'size' => intdiv(max(0, (int) filesize($revision) - $header) * 3, 4),
    ], array_reverse(revisionFiles(revisionDirectory($settings, $path))));
}

/**
 * Reads the content of one revision of a file.
 */
function readRevision(array $settings, string $path, mixed $id): string
{
    if (!is_string($id) || preg_match('/^\d{8}-\d{6}-\d+$/D', $id) !== 1) {
        throw new RuntimeException(t('invalid_revision'));
    }


    $revision = revisionDirectory($settings, $path) . "/{$id}.php";
    $stored = is_file($revision) ? file_get_contents($revision) : false;
    $content = $stored === false ? false : base64_decode(substr($stored, strlen(PHEDITOR_CONFIG_GUARD) + 1), true);

    if ($content === false) {
        throw new RuntimeException(t('revision_not_found'));
    }

    return $content;
}

/**
 * Keeps the revision history attached to a renamed file, or to the files of a renamed folder.
 */
function moveRevisions(array $settings, string $from, string $to): void
{
    $files = is_dir($to)
        ? new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($to, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        )
        : [$to];

    foreach ($files as $file) {
        $file = (string) $file;
        $source = revisionDirectory($settings, $from . substr($file, strlen($to)));
        $target = revisionDirectory($settings, $file);

        if (!is_dir($source)) {
            continue;
        }


        if (!is_dir($target)) {
            rename($source, $target);
            continue;
        }

        foreach (revisionFiles($source) as $revision) {
            rename($revision, $target . '/' . basename($revision));
        }

        rmdir($source);
    }
}
/**
 * Compiles the patterns of the .pheditorignore file of the root folder.
 *
 * @return list<array{0: string, 1: bool}> Regular expression and whether it only matches folders.
 */
function readIgnoreRules(string $root): array
{
    $file = $root . '/.pheditorignore';


    if (!is_file($file)) {
        return [];
    }

    $lines = is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;

    if ($lines === false) {
        throw new RuntimeException(t('ignore_unreadable'));
    }

    $rules = [];

    foreach ($lines as $line) {
        $line = trim(str_replace("\xEF\xBB\xBF", '', $line));
        $pattern = rtrim($line, '/');

        if ($pattern === '' || $line[0] === '#') {
            continue;
        }

        $start = str_contains($pattern, '/') ? '^' : '(?:^|/)';
        $body = strtr(preg_quote(ltrim($pattern, '/'), '#'), [
            '\*\*/' => '(?:.*/)?',
            '\*\*' => '.*',
            '\*' => '[^/]*',
            '\?' => '[^/]',
        ]);

        $rules[] = ["#{$start}{$body}$#iu", str_ends_with($line, '/')];
    }


    return $rules;
}

/**
 * Tells whether a relative path, or any folder above it, matches an ignore rule.
 *
 * @param list<array{0: string, 1: bool}> $rules
 */
function isIgnored(array $rules, string $relative, bool $folder): bool
{
    if ($relative === '') {
        return false;
    }

    $parts = explode('/', $relative);
    $current = '';

    foreach ($parts as $index => $part) {
        $current = ltrim("{$current}/{$part}", '/');
        $isFolder = $folder || $index < count($parts) - 1;

        foreach ($rules as [$regex, $folderOnly]) {
            if (($isFolder || !$folderOnly) && preg_match($regex, $current) !== 0) {
                return true;
            }
        }
    }

    return false;
}

/**

 * Converts an absolute path inside the root to a relative one with forward slashes.
 */
function relativeToRoot(string $root, string $path): string
{
    return str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1));
}

/**
 * Tells whether anything inside a folder is ignored.
 */
function containsIgnored(array $settings, string $folder): bool
{
    if ($settings['ignore'] === []) {
        return false;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($items as $item) {
        if (isIgnored($settings['ignore'], relativeToRoot($settings['root'], $item->getPathname()), $item->isDir())) {
            return true;
        }
    }

    return false;
}
/**
 * Tells whether a file name has an editable extension.
 */
function isEditable(string $name): bool
{
    return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), editableExtensions(), true);
}

/**
 * Returns the editable extensions; a comma separated list replaces the default ones.
 *
 * @return list<string>
 */
function editableExtensions(?string $configured = null): array
{
    static $extensions = PHEDITOR_EXTENSIONS;

    if ($configured !== null) {
        $names = array_map(fn (string $name): string => strtolower(ltrim(trim($name), '.')), explode(',', $configured));
        $names = array_filter($names, fn (string $name): bool => preg_match('/^[a-z0-9_-]+$/D', $name) === 1);
        $extensions = array_values($names) ?: PHEDITOR_EXTENSIONS;
    }

    return $extensions;

}

/**
 * Writes a file through a temporary one, so a failed write leaves the old content intact.
 * Writes in place when replacing the file would lose its owner or hard links.
 */
function writeFileSafely(string $path, string $content): bool
{
    clearstatcache(true, $path);
    $stat = is_file($path) ? stat($path) : false;

    if (!is_writable(dirname($path)) || ($stat !== false && $stat['nlink'] > 1)) {
        return file_put_contents($path, $content, LOCK_EX) === strlen($content);
    }

    $temporary = dirname($path) . DIRECTORY_SEPARATOR . '.pheditor-' . bin2hex(random_bytes(8)) . '.tmp';

    if (file_put_contents($temporary, '') === false) {
        return false;
    }

    if ($stat !== false && (fileowner($temporary) !== $stat['uid'] || filegroup($temporary) !== $stat['gid'])) {
        unlink($temporary);

        return file_put_contents($path, $content, LOCK_EX) === strlen($content);
    }

    $done = ($stat === false || chmod($temporary, $stat['mode'] & 07777))
        && file_put_contents($temporary, $content) === strlen($content)
        && rename($temporary, $path);

    if (!$done && is_file($temporary)) {

        unlink($temporary);
    }

    return $done;
}

/**
 * Tells whether an IP address matches one of the addresses or CIDR ranges.
 *
 * @param array<string> $allowed
 */
function isAllowedIp(string $ip, array $allowed): bool
{
    $address = @inet_pton($ip);

    if ($address === false) {
        return false;
    }

    foreach ($allowed as $range) {
        [$base, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $network = @inet_pton($base);
        $size = strlen($address) * 8;

        if ($network === false || strlen($network) !== strlen($address) || ($bits !== null && (!ctype_digit($bits) || (int) $bits > $size))) {
            continue;
        }

        $bits = (int) ($bits ?? $size);
        $partial = $bits % 8 === 0 ? '' : chr((0xFF << (8 - $bits % 8)) & 0xFF);
        $mask = str_pad(str_repeat("\xFF", intdiv($bits, 8)) . $partial, strlen($address), "\0");


        if (($address & $mask) === ($network & $mask)) {
            return true;
        }
    }

    return false;
}

/**
 * Stops the request when a permission is not granted.
 */
function requirePermission(array $settings, string $permission): void
{
    if (!in_array($permission, $settings['permissions'], true)) {
        throw new RuntimeException(t('permission_denied'));
    }
}

/**
 * Tells whether the server's operating system can store a file under this name.
 */
function isPortableName(string $name): bool
{
    return PHP_OS_FAMILY !== 'Windows'
        || preg_match('/[<>:"|?*]|[. ]$|^(con|prn|aux|nul|com\d|lpt\d)(\.|$)/i', $name) !== 1;
}
/**

 * Validates the name of a new entry and returns its absolute path.
 */
function newPath(array $settings, string $parent, mixed $name, bool $folder, ?string $current = null): string
{
    $directory = resolvePath($settings, $parent);

    if ($directory === null || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException(t('folder_not_writable'));
    }

    if (!is_string($name) || preg_match(PHEDITOR_NAME_PATTERN, $name) !== 1 || !isPortableName($name) || (!$folder && !isEditable($name))) {
        throw new RuntimeException(t('name_not_allowed'));
    }

    $target = $directory . DIRECTORY_SEPARATOR . $name;

    $changesCase = $current !== null && strcasecmp($target, $current) === 0
        && file_exists($target) && fileinode($target) === fileinode($current);

    if (!$changesCase && (file_exists($target) || is_link($target))) {
        throw new RuntimeException(t('name_exists'));
    }

    if (isIgnored($settings['ignore'], relativeToRoot($settings['root'], $target), $folder)) {

        throw new RuntimeException(t('name_not_allowed'));
    }
    return $target;
}

/**
 * Creates a file or folder, or stores an uploaded file.
 *
 * @return array<string, bool>
 */
function createEntry(array $settings, string $action, string $parent, array $input): array
{
    requirePermission($settings, ['create' => 'newfile', 'mkdir' => 'newdir', 'upload' => 'uploadfile'][$action]);


    $target = newPath($settings, $parent, $input['name'] ?? null, $action === 'mkdir');
    $content = '';

    if ($action === 'upload') {
        $content = is_string($input['content'] ?? null) ? base64_decode($input['content'], true) : false;

        if ($content === false || strlen($content) > PHEDITOR_MAX_FILE_BYTES) {
            throw new RuntimeException(t('upload_invalid'));
        }
    }

    if (!($action === 'mkdir' ? mkdir($target, 0755) : writeFileSafely($target, $content))) {
        throw new RuntimeException(t('create_failed'));
    }

    return ['done' => true];
}
/**
 * Extracts an uploaded ZIP into a folder. Every entry is checked before anything is written,
 * existing files are never replaced and a failed write is rolled back.
 *
 * @return array<string, bool>
 */
function extractArchive(array $settings, string $parent, array $input): array
{
    requirePermission($settings, 'uploadfile');

    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException(t('zip_missing'));
    }

    $root = resolvePath($settings, $parent);

    if ($root === null || !is_dir($root) || !is_writable($root)) {
        throw new RuntimeException(t('folder_not_writable'));
    }

    $data = is_string($input['content'] ?? null) ? base64_decode($input['content'], true) : false;

    if ($data === false || strlen($data) > PHEDITOR_MAX_FORCED_BYTES) {
        throw new RuntimeException(t('extract_invalid'));
    }

    $temporary = (string) tempnam(sys_get_temp_dir(), 'pheditor');
    $zip = new ZipArchive();
    $opened = false;


    try {
        file_put_contents($temporary, $data);
        $opened = $zip->open($temporary, ZipArchive::RDONLY) === true;

        if (!$opened || $zip->numFiles > 1000) {
            throw new RuntimeException(t('extract_invalid'));
        }

        $folders = [];
        $files = [];
        $seen = [];
        $total = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);

            if ($stat === false) {
                throw new RuntimeException(t('extract_invalid'));
            }

            $name = $stat['name'];

            if (preg_match('#(^|/)(__MACOSX(/|$)|\.DS_Store$)#', $name) === 1) {
                continue;
            }

            $isFolder = str_ends_with($name, '/');
            $parts = explode('/', $isFolder ? substr($name, 0, -1) : $name);
            $denied = new RuntimeException(t('extract_denied', ['name' => $name]));
            $relative = '';


            foreach ($parts as $position => $part) {
                $folder = $isFolder || $position < count($parts) - 1;

                // The name pattern also rejects "..", hidden files, backslashes and empty parts.
                if (preg_match(PHEDITOR_NAME_PATTERN, $part) !== 1 || !isPortableName($part)
                    || (PHP_OS_FAMILY === 'Windows' && preg_match('/~\d/', $part) === 1)) {
                    throw $denied;
                }

                $relative = ltrim("{$relative}/{$part}", '/');
                $child = ltrim("{$parent}/{$relative}", '/');
                $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $key = strtolower($relative);

                if (isWithin($target, $settings['data']) || isIgnored($settings['ignore'], $child, $folder)
                    || isIgnored($settings['ignore'], relativeToRoot($settings['root'], $target), $folder)) {
                    throw $denied;
                }

                // A name may repeat only as the same folder.
                if (isset($seen[$key]) && (!$folder || $seen[$key] !== $relative . '/')) {
                    throw $denied;
                }

                $seen[$key] = $folder ? $relative . '/' : $relative;

                if (file_exists($target) || is_link($target)) {
                    $existing = resolvePath($settings, $child);

                    if (!$folder || $existing === null || !is_dir($existing)) {
                        throw new RuntimeException(t('extract_exists', ['name' => $relative]));
                    }

                } elseif ($folder) {
                    $folders[$relative] = $target;
                }
            }

            if ($isFolder) {
                continue;
            }

            $total += $stat['size'];

            if (!isEditable($relative)) {
                throw $denied;
            }

            if ($stat['size'] > PHEDITOR_MAX_FORCED_BYTES || $total > PHEDITOR_DOWNLOAD_MAX_BYTES) {
                throw new RuntimeException(t('extract_invalid'));
            }

            $files[$target] = [$index, $stat['size']];
        }

        if ($folders !== []) {
            requirePermission($settings, 'newdir');
        }

        if ($files === [] && $folders === []) {
            throw new RuntimeException(t('extract_invalid'));
        }

        $created = [];


        try {
            foreach ($folders as $target) {
                if (!mkdir($target, 0755)) {
                    throw new RuntimeException(t('extract_failed'));
                }

                $created[] = $target;
            }

            foreach ($files as $target => [$index, $size]) {
                // Reading one byte more than declared exposes a forged size.
                $content = $zip->getFromIndex($index, $size + 1);

                if ($content === false || strlen($content) !== $size || !writeFileSafely($target, $content)) {
                    throw new RuntimeException(t('extract_failed'));
                }

                $created[] = $target;
            }
        } catch (RuntimeException $exception) {
            foreach (array_reverse($created) as $path) {
                is_dir($path) ? rmdir($path) : unlink($path);
            }

            throw $exception;
        }

        return ['done' => true];
    } finally {
        if ($opened) {
            $zip->close();
        }


        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

/**
 * Renames or deletes an existing file or folder.
 *
 * @return array<string, bool>
 */
function changeEntry(array $settings, string $action, string $relative, array $input): array
{
    $path = resolvePath($settings, $relative);

    if ($path === null || $path === $settings['root'] || is_link($settings['root'] . '/' . $relative)) {
        throw new RuntimeException(t('cannot_change'));
    }

    $folder = is_dir($path);

    requirePermission($settings, $action . ($folder ? 'dir' : 'file'));

    if ((!$folder && !isEditable($path)) || !is_writable(dirname($path))) {
        throw new RuntimeException(t('cannot_change'));
    }

    if (containsProtected($settings, $path)) {
        throw new RuntimeException(t('has_protected'));
    }
    if ($action === 'rename' && $folder && containsIgnored($settings, $path)) {
        throw new RuntimeException(t('has_ignored'));
    }

    if ($action === 'rename') {
        $parent = dirname($relative) === '.' ? '' : dirname($relative);
        $target = newPath($settings, $parent, $input['name'] ?? null, $folder, $path);
        $done = rename($path, $target);

        if ($done) {
            moveRevisions($settings, $path, $target);
        }
    } elseif ($folder) {
        if (count(scandir($path) ?: []) > 2) {
            throw new RuntimeException(t('folder_not_empty'));
        }

        $done = rmdir($path);
    } else {
        $content = (string) file_get_contents($path);
        backupFile($settings, $path, $content);
        trashFile($settings, $path, $content);
        $done = unlink($path);
    }

    if (!$done) {
        throw new RuntimeException(t('operation_failed'));
    }

    return ['done' => true];
}
/**
 * Returns the permission bits of a file or folder, changing them first when a mode is given.
 *
 * @return array{mode: string}
 */
function entryMode(array $settings, string $relative, mixed $mode = null): array
{
    requirePermission($settings, 'chmod');

    $path = resolvePath($settings, $relative);

    if ($path === null || $path === $settings['root'] || is_link($settings['root'] . '/' . $relative)
        || (!is_dir($path) && !isEditable($path)) || containsProtected($settings, $path)) {
        throw new RuntimeException(t('cannot_change'));
    }


    if ($mode !== null) {
        $required = is_dir($path) ? 0700 : 0600;

        if (!is_string($mode) || preg_match('/^0?[0-7]{3}$/D', $mode) !== 1 || (octdec($mode) & $required) !== $required) {
            throw new RuntimeException(t('invalid_mode'));
        }

        if (!@chmod($path, octdec($mode) | (fileperms($path) & 07000))) {
            throw new RuntimeException(t('operation_failed'));
        }

        clearstatcache(true, $path);
    }

    return ['mode' => sprintf('%03o', fileperms($path) & 0777)];
}

/**
 * Tells whether a protected file or the data folder lies inside a folder.
 */
function containsProtected(array $settings, string $folder): bool
{
    foreach ([...$settings['protected'], realpath($settings['data'])] as $protected) {
        if ($protected !== false && stripos($protected, $folder . DIRECTORY_SEPARATOR) === 0) {
            return true;
        }
    }

    return false;

}

/**
 * Returns the last part of a relative path, independent of the locale.
 */
function lastSegment(string $path): string
{
    $parts = explode('/', trim($path, '/'));

    return $parts[count($parts) - 1];
}

/**
 * Keeps a deleted file in the trash and prunes the oldest entries.
 */
function trashFile(array $settings, string $path, string $content): void
{
    $directory = $settings['data'] . '/trash';

    if (!ensureDataDirectory($settings['data']) || (!is_dir($directory) && !mkdir($directory, 0750))) {
        throw new RuntimeException(t('trash_folder_failed'));
    }

    $entry = $directory . '/' . (new DateTime())->format('Ymd-His-u') . '.php';
    $record = implode("\n", [PHEDITOR_CONFIG_GUARD, base64_encode(relativeToRoot($settings['root'], $path)), base64_encode($content)]);

    if (file_put_contents($entry, $record, LOCK_EX) === false) {
        throw new RuntimeException(t('trash_write_failed'));
    }

    $entries = revisionFiles($directory);


    foreach (array_slice($entries, 0, max(0, count($entries) - PHEDITOR_TRASH_MAX)) as $old) {
        unlink($old);
    }
}

/**
 * Lists the deleted files, newest first.
 *
 * @return list<array{id: string, path: string, time: int, size: int}>
 */
function listTrash(array $settings): array
{
    $entries = [];

    foreach (array_reverse(revisionFiles($settings['data'] . '/trash')) as $file) {
        $handle = fopen($file, 'r');
        fgets($handle);
        $path = (string) base64_decode(trim((string) fgets($handle)));
        $offset = (int) ftell($handle);
        fclose($handle);

        if ($path === '' || isIgnored($settings['ignore'], $path, false)) {
            continue;
        }

        $entries[] = [
            'id' => basename($file, '.php'),
            'path' => $path,
            'time' => (int) filemtime($file),
            'size' => intdiv(max(0, (int) filesize($file) - $offset) * 3, 4),
        ];
    }


    return $entries;
}

/**
 * Reads one trash entry.
 *
 * @return array{0: string, 1: string, 2: string} Entry file, relative path and encoded content.
 */
function trashEntry(array $settings, mixed $id): array
{
    $file = is_string($id) && preg_match('/^\d{8}-\d{6}-\d+$/D', $id) === 1 ? "{$settings['data']}/trash/{$id}.php" : '';

    if ($file === '' || !is_file($file)) {
        throw new RuntimeException(t('not_in_trash'));
    }

    $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];

    return [$file, (string) base64_decode($lines[1] ?? ''), $lines[2] ?? ''];
}

/**
 * Puts a deleted file back, creating its missing folders.
 *
 * @return array{path: string}
 */
function restoreFile(array $settings, mixed $id): array
{
    requirePermission($settings, 'newfile');

    [$file, $relative, $encoded] = trashEntry($settings, $id);

    $folders = explode('/', $relative);
    $name = array_pop($folders);
    $parent = '';

    foreach ($folders as $folder) {
        $child = ltrim("{$parent}/{$folder}", '/');

        if (resolvePath($settings, $child) === null) {
            requirePermission($settings, 'newdir');

            if (!mkdir(newPath($settings, $parent, $folder, true), 0755)) {
                throw new RuntimeException(t('mkdir_failed'));
            }
        }

        $parent = $child;
    }

    $content = base64_decode($encoded, true);

    if ($content === false || !writeFileSafely(newPath($settings, $parent, $name, false), $content)) {
        throw new RuntimeException(t('restore_failed'));
    }

    unlink($file);

    return ['path' => $relative];
}

/**
 * Packs the visible editable files of a folder into a ZIP archive.
 */

function zipFolder(array $settings, string $relative): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException(t('zip_missing'));
    }

    $folders = [$relative];
    $files = [];
    $total = 0;

    for ($index = 0; $index < count($folders); $index++) {
        foreach (listDirectory($settings, $folders[$index]) as $entry) {
            if ($entry['folder']) {
                if (!is_link($settings['root'] . '/' . $entry['path'])) {
                    $folders[] = $entry['path'];
                }

                continue;
            }

            $file = (string) resolvePath($settings, $entry['path']);
            $total += (int) filesize($file);

            if ($total > PHEDITOR_DOWNLOAD_MAX_BYTES) {
                throw new RuntimeException(t('folder_too_large'));
            }

            $files[$relative === '' ? $entry['path'] : substr($entry['path'], strlen($relative) + 1)] = $file;
        }
    }

    if ($files === []) {

        throw new RuntimeException(t('nothing_to_download'));
    }

    $temporary = (string) tempnam(sys_get_temp_dir(), 'pheditor');
    $zip = new ZipArchive();

    try {
        if ($zip->open($temporary, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException(t('archive_failed'));
        }

        foreach ($files as $local => $file) {
            $zip->addFile($file, (string) $local);
        }

        if (!$zip->close()) {
            throw new RuntimeException(t('archive_failed'));
        }

        return (string) file_get_contents($temporary);
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

/**
 * Returns a file, or a folder as a ZIP archive, for downloading.
 *
 * @return array{name: string, content: string}
 */

function downloadEntry(array $settings, string $relative): array
{
    $path = resolvePath($settings, $relative);
    $name = lastSegment($relative) ?: 'root';

    if ($path === null) {
        throw new RuntimeException(t('item_not_found'));
    }

    if (is_dir($path)) {
        return ['name' => "{$name}.zip", 'content' => base64_encode(zipFolder($settings, trim($relative, '/')))];
    }

    if ((!isEditable($path) && imageType($path) === null) || filesize($path) > PHEDITOR_DOWNLOAD_MAX_BYTES) {
        throw new RuntimeException(t('cannot_download'));
    }

    return ['name' => $name, 'content' => base64_encode((string) file_get_contents($path))];
}

/**
 * Copies the visible content of a folder.
 */
function copyVisible(array $settings, string $relative, string $target): void
{
    foreach (listDirectory($settings, $relative) as $entry) {
        $destination = $target . DIRECTORY_SEPARATOR . $entry['name'];

        if (!$entry['folder']) {
            $done = copy((string) resolvePath($settings, $entry['path']), $destination);
        } elseif (is_link($settings['root'] . '/' . $entry['path'])) {
            continue;

        } elseif ($done = mkdir($destination, 0755)) {
            copyVisible($settings, $entry['path'], $destination);
        }

        if (!$done) {
            throw new RuntimeException(t('copy_incomplete'));
        }
    }
}

/**
 * Moves or copies a file or folder to a new path inside the root.
 *
 * @return array<string, bool>
 */
function transferEntry(array $settings, string $action, string $relative, array $input): array
{
    $move = $action === 'move';
    requirePermission($settings, $move ? 'movefile' : 'newfile');

    $path = resolvePath($settings, $relative);

    if ($path === null || $path === $settings['root'] || is_link($settings['root'] . '/' . $relative)) {
        throw new RuntimeException(t('cannot_change'));
    }

    $folder = is_dir($path);

    if ($folder && !$move) {
        requirePermission($settings, 'newdir');
    }


    if (!$folder && !isEditable($path)) {
        throw new RuntimeException(t('cannot_change'));
    }

    if ($move && (!is_writable(dirname($path)) || containsProtected($settings, $path) || ($folder && containsIgnored($settings, $path)))) {
        throw new RuntimeException(t('cannot_move'));
    }

    $destination = is_string($input['target'] ?? null) ? trim($input['target'], '/') : '';
    $slash = strrpos($destination, '/');
    $parent = $slash === false ? '' : substr($destination, 0, $slash);
    $directory = resolvePath($settings, $parent);

    if ($directory === null || ($folder && isWithin($directory, $path))) {
        throw new RuntimeException(t('invalid_destination'));
    }

    $target = newPath($settings, $parent, lastSegment($destination), $folder);

    if ($move) {
        if (!rename($path, $target)) {
            throw new RuntimeException(t('move_failed'));
        }

        moveRevisions($settings, $path, $target);
    } elseif (!$folder) {
        if (!copy($path, $target)) {
            throw new RuntimeException(t('copy_failed'));
        }
    } else {
        if (!mkdir($target, 0755)) {
            throw new RuntimeException(t('copy_failed'));

        }

        copyVisible($settings, trim($relative, '/'), $target);
    }

    return ['done' => true];
}

/**
 * Runs a file action requested by the editor and records the ones that change or export data.
 *
 * @return array<string, mixed>
 */
function handleFileRequest(array $settings, array $input): array
{
    $result = runFileAction($settings, $input);
    $action = $input['action'] ?? '';

    if (in_array($action, ['save', 'replace', 'create', 'mkdir', 'upload', 'extract', 'rename', 'delete', 'move', 'copy', 'download', 'restore', 'purge', 'terminal', 'chmod'], true)) {
        $parts = array_filter([$input['path'] ?? null, $input['name'] ?? null, $input['target'] ?? null, $input['command'] ?? null, $input['mode'] ?? null, $result['path'] ?? null], 'is_string');
        logActivity($settings['data'], $action, $settings['ip'] ?? '', implode(' | ', array_filter($parts, fn (string $part): bool => $part !== '')));
    }

    return $result;
}

/**
 * Dispatches a file action.
 *
 * @return array<string, mixed>
 */
function runFileAction(array $settings, array $input): array

{
    $action = $input['action'] ?? '';
    $path = is_string($input['path'] ?? null) ? $input['path'] : '';

    if ($action === 'list') {
        return ['entries' => listDirectory($settings, $path)];
    }
    if ($action === 'files') {
        return listFiles($settings);
    }
    if ($action === 'search') {
        return searchFiles($settings, $input);
    }
    if ($action === 'replace') {
        return replaceInFile($settings, $path, $input);
    }
    if ($action === 'terminal') {
        return runTerminal($settings, $input);
    }
    if (in_array($action, ['create', 'mkdir', 'upload'], true)) {
        return createEntry($settings, $action, $path, $input);
    }
    if ($action === 'extract') {
        return extractArchive($settings, $path, $input);
    }
    if (in_array($action, ['rename', 'delete'], true)) {
        return changeEntry($settings, $action, $path, $input);
    }
    if (in_array($action, ['move', 'copy'], true)) {
        return transferEntry($settings, $action, $path, $input);
    }
    if ($action === 'download') {
        return downloadEntry($settings, $path);
    }
    if ($action === 'trash') {

        requirePermission($settings, 'deletefile');

        return ['entries' => listTrash($settings)];
    }
    if ($action === 'restore') {
        return restoreFile($settings, $input['id'] ?? null);
    }
    if ($action === 'purge') {
        requirePermission($settings, 'deletefile');
        [$entry, $original] = trashEntry($settings, $input['id'] ?? null);
        unlink($entry);

        return ['path' => $original];
    }
    if ($action === 'activity') {
        return ['entries' => readActivity($settings['data'])];
    }
    if ($action === 'open') {
        return openEditableFile($settings, $path, !empty($input['force']));
    }
    if ($action === 'image') {
        return readImage($settings, $path);
    }
    if ($action === 'mode' || $action === 'chmod') {
        return entryMode($settings, $path, $action === 'chmod' ? ($input['mode'] ?? '') : null);
    }

    $force = $action === 'check' || ($action === 'save' && !empty($input['force']));
    [$file, $current] = readEditableFile($settings, $path, $force);

    if ($action === 'check') {
        return ['hash' => hash('sha256', $current)];
    }

    if ($action === 'revisions') {
        return ['revisions' => listRevisions($settings, $file)];
    }

    if ($action === 'revision') {
        return ['content' => decodeContent(readRevision($settings, $file, $input['id'] ?? null))[0]];
    }


    $content = $input['content'] ?? null;

    if ($action !== 'save' || !is_string($content)) {
        throw new RuntimeException(t('invalid_request'));
    }

    if (!empty($input['binary'])) {
        $content = $force ? base64_decode($content, true) : false;

        if ($content === false) {
            throw new RuntimeException(t('invalid_request'));
        }
    } else {
        $content = encodeContent($content, $input['encoding'] ?? 'utf8');
    }

    return ['hash' => saveFile($settings, $file, $current, $content, $input['hash'] ?? '', $force)];
}