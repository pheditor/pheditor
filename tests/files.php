<?php

declare(strict_types=1);

const PHEDITOR_CONFIG_GUARD = '<?php exit; ?>';

require __DIR__ . '/../src/security.php';
require __DIR__ . '/../src/files.php';
require __DIR__ . '/../src/i18n.php';
require __DIR__ . '/../src/terminal.php';

/**
 * Stops the test run when a condition does not hold.
 */
function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new LogicException("Failed: {$message}");
    }

    echo "ok - {$message}\n";
}
/**
 * Tells whether a task is refused.

 */
function rejects(callable $task): bool
{
    try {
        $task();
    } catch (RuntimeException) {
        return true;
    }

    return false;
}

$base = sys_get_temp_dir() . '/pheditor-test-' . bin2hex(random_bytes(6));
mkdir("{$base}/root", 0700, true);
$base = realpath($base);


$settings = [
    'root' => "{$base}/root",
    'data' => "{$base}/data",
    'revisions' => 2,
    'protected' => [],
    'permissions' => PHEDITOR_PERMISSIONS,
    'ignore' => [],
    'commands' => [],
];

$run = fn (string $action, string $path, array $input = []): array => handleFileRequest($settings, ['action' => $action, 'path' => $path, ...$input]);
$save = fn (string $path, string $content): array => $run('save', $path, ['content' => $content, 'hash' => $run('open', $path)['hash']]);

try {
    $run('create', '', ['name' => 'a.txt']);
    check(is_file("{$base}/root/a.txt"), 'creates a file');

    chmod("{$base}/root/a.txt", 0600);
    $save('a.txt', 'one');
    $save('a.txt', 'two');
    $save('a.txt', 'three');
    clearstatcache();
    check(file_get_contents("{$base}/root/a.txt") === 'three', 'saves a file');
    check(PHP_OS_FAMILY === 'Windows' || (fileperms("{$base}/root/a.txt") & 0777) === 0600, 'keeps permissions');
    check(glob("{$base}/root/.pheditor-*") === [], 'leaves no temporary file');

    $revisions = $run('revisions', 'a.txt')['revisions'];
    check(count($revisions) === 2, 'prunes old revisions');
    check($run('revision', 'a.txt', ['id' => $revisions[0]['id']])['content'] === 'two', 'reads a revision');

    try {

        $run('save', 'a.txt', ['content' => 'lost', 'hash' => 'stale']);
        $rejected = false;
    } catch (RuntimeException) {
        $rejected = true;
    }

    check($rejected, 'rejects a stale save');

    $run('rename', 'a.txt', ['name' => 'b.txt']);
    check(count($run('revisions', 'b.txt')['revisions']) === 2, 'keeps history after rename');

    $run('delete', 'b.txt');
    check(!file_exists("{$base}/root/b.txt"), 'deletes a file');
    $run('restore', '', ['id' => $run('trash', '')['entries'][0]['id']]);
    check(file_get_contents("{$base}/root/b.txt") === 'three', 'restores a deleted file');

    $run('mkdir', '', ['name' => 'docs']);
    $run('copy', 'b.txt', ['target' => 'docs/c.txt']);
    check(is_file("{$base}/root/docs/c.txt"), 'copies a file');


    $run('move', 'docs/c.txt', ['target' => 'd.txt']);
    check(is_file("{$base}/root/d.txt") && !file_exists("{$base}/root/docs/c.txt"), 'moves a file');
    check(base64_decode($run('download', 'd.txt')['content']) === 'three', 'downloads a file');
    check($run('activity', '')['entries'] !== [], 'records activity');
    $terminal = fn (string $command, string $cwd = ''): array => $run('terminal', '', ['command' => $command, 'cwd' => $cwd]);
    check($terminal('pwd')['output'] === '/', 'prints the terminal folder');
    check($terminal('cd docs')['cwd'] === 'docs', 'changes the terminal folder');
    check($terminal('cd ../../..', 'docs')['cwd'] === '', 'keeps the terminal inside the root');
    check($terminal('cat b.txt')['output'] === 'three', 'shows a file in the terminal');
    check(rejects(fn () => $terminal('whoami')), 'rejects an unlisted command');
    check(tokenizeCommand('cat "a b"') === ['cat', 'a b'], 'honors quotes');
    check(terminalCommandList('php -v, ls *') === [['php', '-v']], 'ignores wildcard commands');

    $limited = [...$settings, 'commands' => [['php', '-v']]];
    check(rejects(fn () => runTerminal($limited, ['command' => 'php -v -i'])), 'rejects extra arguments');
    $limited['permissions'] = array_diff(PHEDITOR_PERMISSIONS, ['terminal', 'chmod']);
    check(rejects(fn () => runTerminal($limited, ['command' => 'pwd'])), 'requires the terminal permission');
    check(rejects(fn () => entryMode($limited, 'b.txt', '640')), 'requires the chmod permission');

    $mode = $run('chmod', 'b.txt', ['mode' => '640'])['mode'];
    check(PHP_OS_FAMILY === 'Windows' || $mode === '640', 'changes permissions');
    check(rejects(fn () => $run('chmod', 'b.txt', ['mode' => '077'])), 'keeps owner access');


    file_put_contents("{$base}/root/p.png", 'image');
    check($run('image', 'p.png')['type'] === 'image/png', 'previews an image');
    check(rejects(fn () => $run('image', 'b.txt')), 'previews only images');
    check(totpCode('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1) === '287082', 'matches the TOTP test vector');

    check(resolvePath($settings, '../data') === null, 'stays inside the root');

    editableExtensions('.Log, txt');
    check(isEditable('x.log') && !isEditable('x.php'), 'uses configured extensions');

    check(isAllowedIp('192.168.1.20', ['192.168.1.0/24']), 'matches an IPv4 range');
    check(!isAllowedIp('192.168.2.20', ['192.168.1.0/24']), 'rejects an outside address');
    check(isAllowedIp('2001:db8::5', ['2001:db8::/32']), 'matches an IPv6 range');
    check(!isAllowedIp('10.0.0.1', ['10.0.0.0/99']), 'ignores an invalid range');
} finally {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }


    rmdir($base);
}