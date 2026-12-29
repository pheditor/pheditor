<?php

declare(strict_types=1);

const PHEDITOR_EXTENSIONS = ['txt', 'php', 'htm', 'html', 'js', 'css', 'tpl', 'md', 'xml', 'json'];
const PHEDITOR_MAX_FILE_BYTES = 2097152;
const PHEDITOR_PERMISSIONS = ['newfile', 'newdir', 'editfile', 'deletefile', 'deletedir', 'renamefile', 'renamedir', 'changepassword', 'uploadfile', 'terminal', 'movefile'];
const PHEDITOR_NAME_PATTERN = '#^(?!\.|pheditor-data$|pheditor\.env\.php$)[^/\\\\\x00-\x1F]+$#iu';
const PHEDITOR_SEARCH_MAX_FILES = 5000;
const PHEDITOR_SEARCH_MAX_FOLDERS = 2000;

/**
 * Resolves a relative path inside the root, or null when it is missing or off limits.
 *
 * @param array{root: string, data: string, revisions: int, protected: list<string|false>, ignore: list<array{0: string, 1: bool}>} $settings
 */
function resolvePath(array $settings, string $relative): ?string
{
    $forbidden = '#(^|/)(\.|pheditor-data(/|$)|pheditor\.env\.php$)#i';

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
    $data = realpath($settings['data']);
    $inData = $data !== false && str_starts_with($path . DIRECTORY_SEPARATOR, $data . DIRECTORY_SEPARATOR);


    if ($inData || in_array($path, $settings['protected'], true) || ($path !== $root && preg_match($forbidden, $resolved) === 1)) {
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
 * Reads an editable UTF-8 text file.
 *
 * @return array{0: string, 1: string} Absolute path and content.
 */
function readEditableFile(array $settings, string $relative): array
{
    $path = resolvePath($settings, $relative);

    if ($path === null || !is_file($path) || !isEditable($path)) {
        throw new RuntimeException('File not found or not editable.');
    }

    if (filesize($path) > PHEDITOR_MAX_FILE_BYTES) {
        throw new RuntimeException('The file is too large to edit.');
    }

    $content = file_get_contents($path);

    if ($content === false || preg_match('//u', $content) !== 1) {
        throw new RuntimeException('Only readable UTF-8 files can be edited.');
    }

    return [$path, $content];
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

    if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
        throw new RuntimeException('Unable to create the backup folder. Nothing was saved.');
    }

    $revision = $directory . '/' . (new DateTime())->format('Ymd-His-u') . '.php';

    if (file_put_contents($revision, PHEDITOR_CONFIG_GUARD . "\n" . base64_encode($content), LOCK_EX) === false) {
        throw new RuntimeException('Unable to write the backup. Nothing was saved.');
    }


    $revisions = glob($directory . '/*.php') ?: [];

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
    ], array_reverse(glob(revisionDirectory($settings, $path) . '/*.php') ?: []));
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

        foreach (glob($source . '/*.php') ?: [] as $revision) {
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
        $line = trim($line);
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

 * Validates the name of a new entry and returns its absolute path.
 */
function newPath(array $settings, string $parent, mixed $name, bool $folder): string
{
    $directory = resolvePath($settings, $parent);

    if ($directory === null || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('The folder is not writable.');
    }

    if (!is_string($name) || preg_match(PHEDITOR_NAME_PATTERN, $name) !== 1 || (!$folder && !isEditable($name))) {
        throw new RuntimeException('This name is not allowed.');
    }

    $target = $directory . DIRECTORY_SEPARATOR . $name;

    if (file_exists($target) || is_link($target)) {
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
        if ($protected !== false && str_starts_with($protected, $path . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('This folder contains protected files.');
        }
    }
    if ($action === 'rename' && $folder && containsIgnored($settings, $path)) {
        throw new RuntimeException('This folder contains ignored files.');
    }

    if ($action === 'rename') {
        $parent = dirname($relative) === '.' ? '' : dirname($relative);
        $target = newPath($settings, $parent, $input['name'] ?? null, $folder);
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
    if ($action === 'terminal') {
        return runTerminal($settings, $input);
    }
    if (in_array($action, ['create', 'mkdir', 'upload'], true)) {
        return createEntry($settings, $action, $path, $input);
    }

    if (in_array($action, ['rename', 'delete'], true)) {
        return changeEntry($settings, $action, $path, $input);
    }

    [$file, $current] = readEditableFile($settings, $path);

    if ($action === 'open') {
        return ['content' => $current, 'hash' => hash('sha256', $current)];
    }
    if ($action === 'revisions') {
        return ['revisions' => listRevisions($settings, $file)];
    }

    if ($action === 'revision') {

        return ['content' => readRevision($settings, $file, $input['id'] ?? null)];
    }

    $content = $input['content'] ?? null;

    if ($action !== 'save' || !is_string($content) || strlen($content) > PHEDITOR_MAX_FILE_BYTES) {
        throw new RuntimeException('Invalid request.');
    }

    requirePermission($settings, 'editfile');
    if (($input['hash'] ?? '') !== hash('sha256', $current)) {
        throw new RuntimeException('The file changed on the server. Copy your changes and re-open it.');
    }

    if (!is_writable($file)) {
        throw new RuntimeException('The file is not writable.');
    }

    if ($content === $current) {
        return ['hash' => hash('sha256', $current)];
    }
    backupFile($settings, $file, $current);

    if (file_put_contents($file, $content, LOCK_EX) === false) {
        throw new RuntimeException('Unable to save the file.');
    }


    return ['hash' => hash('sha256', $content)];
}