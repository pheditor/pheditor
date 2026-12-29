<?php

declare(strict_types=1);

const PHEDITOR_EXTENSIONS = ['txt', 'php', 'htm', 'html', 'js', 'css', 'md', 'xml', 'json'];
const PHEDITOR_MAX_FILE_BYTES = 2097152;
const PHEDITOR_MAX_FORCED_BYTES = 10485760;
const PHEDITOR_PERMISSIONS = ['newfile', 'newdir', 'editfile', 'deletefile', 'deletedir', 'renamefile', 'renamedir', 'changepassword', 'uploadfile', 'terminal', 'movefile'];
const PHEDITOR_NAME_PATTERN = '#^(?!\.|pheditor-data$|pheditor\.env\.php$)[^/\\\\\x00-\x1F]+$#iu';
const PHEDITOR_SEARCH_MAX_FILES = 5000;
const PHEDITOR_SEARCH_MAX_FOLDERS = 2000;
const PHEDITOR_SEARCH_MAX_MATCHES = 1000;
const PHEDITOR_SEARCH_MAX_SECONDS = 10;
const PHEDITOR_SEARCH_MAX_QUERY = 1000;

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
        throw new RuntimeException('Folder not found.');
    }

    $entries = [];

    foreach (scandir($directory) ?: [] as $name) {
        $child = ltrim("{$relative}/{$name}", '/');
        $path = resolvePath($settings, $child);

        if ($path === null || (!is_dir($path) && !isEditable($path))) {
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
        throw new RuntimeException('File not found or not editable.');
    }

    return $path;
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

        throw new RuntimeException('This encoding is not supported.');
    }

    $source = str_replace("\u{06CC}", "\u{064A}", $text);
    $encoded = @iconv('UTF-8', 'CP1256', $source);

    if ($encoded === false || iconv('CP1256', 'UTF-8', $encoded) !== $source) {
        throw new RuntimeException('Some characters cannot be stored in Windows-1256.');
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
        throw new RuntimeException('The file is too large to edit.');
    }

    $content = file_get_contents($path);

    if ($content === false || (!$force && isBinaryContent($content))) {
        throw new RuntimeException('Only text files can be edited.');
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

        throw new RuntimeException('The file is too large to edit.');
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
        throw new RuntimeException('Invalid search text.');
    }

    $body = empty($input['regex']) ? preg_quote($query) : $query;

    if (!empty($input['word'])) {
        $letter = '[\p{L}\p{M}\p{N}_\x{200C}]';
        $body = "(?<!{$letter})(?:{$body})(?!{$letter})";
    }

    $pattern = "\x01(*ANYCRLF){$body}\x01um" . (empty($input['case']) ? 'i' : '');

    if (@preg_match($pattern, '') !== 0) {
        throw new RuntimeException('The pattern is invalid or matches empty text.');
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
        throw new RuntimeException('The file changed on the server. Copy your changes and re-open it.');
    }

    if (strlen($content) > ($force ? PHEDITOR_MAX_FORCED_BYTES : PHEDITOR_MAX_FILE_BYTES)) {
        throw new RuntimeException('The file would be too large.');
    }

    if (!is_writable($path)) {
        throw new RuntimeException('The file is not writable.');
    }

    if ($content !== $current) {
        backupFile($settings, $path, $current);

        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException('Unable to save the file.');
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
        throw new RuntimeException('Invalid replacement text.');
    }

    [$file, $current] = readEditableFile($settings, $relative);

    [$text, $encoding] = decodeContent($current);

    $content = empty($input['regex'])
        ? preg_replace_callback($pattern, fn (): string => $replacement, $text, -1, $count)
        : preg_replace($pattern, $replacement, $text, -1, $count);

    if ($content === null) {
        throw new RuntimeException('The pattern is too complex for this file.');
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
    return $settings['data'] . '/revisions/' . hash('sha256', $path);
}

/**
 * Stores a revision as a guarded, encoded file and prunes the oldest ones.
 */
function backupFile(array $settings, string $path, string $content): void
{
    $directory = revisionDirectory($settings, $path);
    $fresh = !is_dir($settings['data']);

    if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
        throw new RuntimeException('Unable to create the backup folder. Nothing was saved.');
    }

    if ($fresh) {
        file_put_contents($settings['data'] . '/.htaccess', "Require all denied\n");
    }

    $revision = $directory . '/' . (new DateTime())->format('Ymd-His-u') . '.php';

    if (file_put_contents($revision, PHEDITOR_CONFIG_GUARD . "\n" . base64_encode($content), LOCK_EX) === false) {
        throw new RuntimeException('Unable to write the backup. Nothing was saved.');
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
        throw new RuntimeException('Invalid revision.');
    }


    $revision = revisionDirectory($settings, $path) . "/{$id}.php";
    $stored = is_file($revision) ? file_get_contents($revision) : false;
    $content = $stored === false ? false : base64_decode(substr($stored, strlen(PHEDITOR_CONFIG_GUARD) + 1), true);

    if ($content === false) {
        throw new RuntimeException('Revision not found.');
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
        throw new RuntimeException('Unable to read .pheditorignore.');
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
    return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), PHEDITOR_EXTENSIONS, true);
}

/**
 * Stops the request when a permission is not granted.
 */
function requirePermission(array $settings, string $permission): void
{
    if (!in_array($permission, $settings['permissions'], true)) {
        throw new RuntimeException('Permission denied.');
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
        throw new RuntimeException('The folder is not writable.');
    }

    if (!is_string($name) || preg_match(PHEDITOR_NAME_PATTERN, $name) !== 1 || !isPortableName($name) || (!$folder && !isEditable($name))) {
        throw new RuntimeException('This name is not allowed.');
    }

    $target = $directory . DIRECTORY_SEPARATOR . $name;

    $changesCase = $current !== null && strcasecmp($target, $current) === 0
        && file_exists($target) && fileinode($target) === fileinode($current);

    if (!$changesCase && (file_exists($target) || is_link($target))) {
        throw new RuntimeException('That name already exists.');
    }

    if (isIgnored($settings['ignore'], relativeToRoot($settings['root'], $target), $folder)) {

        throw new RuntimeException('This name is not allowed.');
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
            throw new RuntimeException('The upload is invalid or too large.');
        }
    }

    if (!($action === 'mkdir' ? mkdir($target, 0755) : file_put_contents($target, $content, LOCK_EX) !== false)) {
        throw new RuntimeException('Unable to create it.');
    }

    return ['done' => true];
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
        throw new RuntimeException('This item cannot be changed.');
    }

    $folder = is_dir($path);

    requirePermission($settings, $action . ($folder ? 'dir' : 'file'));

    if ((!$folder && !isEditable($path)) || !is_writable(dirname($path))) {
        throw new RuntimeException('This item cannot be changed.');
    }

    foreach ([...$settings['protected'], realpath($settings['data'])] as $protected) {
        if ($protected !== false && stripos($protected, $path . DIRECTORY_SEPARATOR) === 0) {
            throw new RuntimeException('This folder contains protected files.');
        }
    }
    if ($action === 'rename' && $folder && containsIgnored($settings, $path)) {
        throw new RuntimeException('This folder contains ignored files.');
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
            throw new RuntimeException('The folder is not empty.');
        }

        $done = rmdir($path);
    } else {
        backupFile($settings, $path, (string) file_get_contents($path));
        $done = unlink($path);
    }

    if (!$done) {
        throw new RuntimeException('The operation failed.');
    }

    return ['done' => true];
}

/**
 * Runs a file action requested by the editor.
 *
 * @return array<string, mixed>
 */
function handleFileRequest(array $settings, array $input): array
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

    if (in_array($action, ['rename', 'delete'], true)) {
        return changeEntry($settings, $action, $path, $input);
    }

    if ($action === 'open') {
        return openEditableFile($settings, $path, !empty($input['force']));
    }

    $force = $action === 'save' && !empty($input['force']);
    [$file, $current] = readEditableFile($settings, $path, $force);

    if ($action === 'revisions') {
        return ['revisions' => listRevisions($settings, $file)];
    }

    if ($action === 'revision') {
        return ['content' => decodeContent(readRevision($settings, $file, $input['id'] ?? null))[0]];
    }

    $content = $input['content'] ?? null;

    if ($action !== 'save' || !is_string($content)) {
        throw new RuntimeException('Invalid request.');
    }


    if (!empty($input['binary'])) {
        $content = $force ? base64_decode($content, true) : false;

        if ($content === false) {
            throw new RuntimeException('Invalid request.');
        }

    } else {
        $content = encodeContent($content, $input['encoding'] ?? 'utf8');
    }

    return ['hash' => saveFile($settings, $file, $current, $content, $input['hash'] ?? '', $force)];
}