<?php

declare(strict_types=1);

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

$build = __DIR__ . '/../dist/pheditor.php';

if (!is_file($build)) {
    fwrite(STDERR, "Run \"npm run build\" first.\n");
    exit(1);
}

$base = sys_get_temp_dir() . '/pheditor-http-' . bin2hex(random_bytes(6));
mkdir("{$base}/web", 0700, true);

copy($build, "{$base}/web/pheditor.php");

$probe = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($probe, false);
fclose($probe);

$password = bin2hex(random_bytes(12));
$log = ['file', "{$base}/server.log", 'a'];
$server = proc_open([PHP_BINARY, '-S', $address, '-t', "{$base}/web"], [1 => $log, 2 => $log], $pipes, null, [
    ...getenv(),
    'PHEDITOR_CONFIG' => "{$base}/pheditor.env.php",
    'PHEDITOR_ROOT' => "{$base}/web",
    'PHEDITOR_DATA_DIR' => "{$base}/data",
    'PHEDITOR_PASSWORD_HASH' => password_hash($password, PASSWORD_DEFAULT),
]);
$cookie = '';

$send = function (array $body, string $token = '') use ($address, &$cookie): array {
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nCookie: {$cookie}\r\nX-CSRF-Token: {$token}",
        'content' => json_encode($body),
        'ignore_errors' => true,
    ]]);
    $stream = fopen("http://{$address}/pheditor.php", 'r', false, $context);
    $headers = stream_get_meta_data($stream)['wrapper_data'];

    foreach ($headers as $header) {
        if (preg_match('/^Set-Cookie: (pheditor_[^;]+)/i', $header, $match) === 1) {
            $cookie = $match[1];
        }
    }


    $result = json_decode((string) stream_get_contents($stream), true);
    fclose($stream);

    return [(int) explode(' ', $headers[0])[1], $result];
};

try {
    for ($attempt = 0; $attempt < 100 && !($socket = @stream_socket_client("tcp://{$address}")); $attempt++) {
        usleep(50000);
    }

    check((bool) $socket, 'starts the server');
    fclose($socket);

    [$status, $result] = $send(['action' => 'list']);
    check($status === 401 && $result['expired'] === true, 'requires a session');

    [$status] = $send(['action' => 'login', 'password' => 'wrong']);
    check($status === 401, 'rejects a wrong password');

    [$status, $result] = $send(['action' => 'login', 'password' => $password]);
    check($status === 200 && isset($result['token']), 'signs in');
    $token = $result['token'];

    check($send(['action' => 'list', 'path' => ''], $token)[0] === 200, 'accepts the session');
    check($send(['action' => 'list', 'path' => ''])[0] === 401, 'requires the token');
    check($send(['action' => 'login', 'password' => $password])[1]['token'] === $token, 'keeps the token of a live session');

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $send(['action' => 'login', 'password' => 'wrong']);
    }


    check(str_starts_with($send(['action' => 'login', 'password' => $password])[1]['error'] ?? '', 'Too many attempts'), 'limits attempts');
} finally {
    proc_terminate($server);
    proc_close($server);

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($base);
}