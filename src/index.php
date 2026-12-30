<?php

declare(strict_types=1);

const PHEDITOR_VERSION = '3.0.0-dev';

const PHEDITOR_CSS = <<<'PHEDITOR_ASSET'
__PHEDITOR_CSS__
PHEDITOR_ASSET;

const PHEDITOR_JS = <<<'PHEDITOR_ASSET'
__PHEDITOR_JS__

PHEDITOR_ASSET;

const PHEDITOR_CONFIG_GUARD = '<?php exit; ?>';
const PHEDITOR_CONFIG_HEADER = '# Pheditor settings';
const PHEDITOR_SESSION_IDLE = 7200;
const PHEDITOR_SESSION_LIFETIME = 43200;
const PHEDITOR_MAX_ATTEMPTS = 5;
const PHEDITOR_MAX_TOTAL_ATTEMPTS = 50;
const PHEDITOR_LOCK_SECONDS = 900;
const PHEDITOR_MIN_PASSWORD = 12;

/**
 * Reads the env-style config file, letting real environment variables override it.
 *
 * @return array<string, string>
 */
function readConfig(string $file): array
{
    $config = [];
    $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];

    foreach ($lines as $line) {
        if (preg_match('/^(PHEDITOR_[A-Z_]+)=(.*)$/', trim($line), $match) === 1) {
            $config[$match[1]] = trim($match[2]);
        }
    }

    foreach (['PHEDITOR_PASSWORD_HASH', 'PHEDITOR_ALLOWED_IPS', 'PHEDITOR_ALLOW_HTTP', 'PHEDITOR_ROOT', 'PHEDITOR_DATA_DIR', 'PHEDITOR_MAX_REVISIONS', 'PHEDITOR_PERMISSIONS', 'PHEDITOR_TERMINAL_COMMANDS', 'PHEDITOR_EXTENSIONS'] as $key) {
        $value = getenv($key);

        if ($value !== false) {
            $config[$key] = $value;
        }
    }

    return $config;
}
/**
 * Documents every setting of the config file with its default value.
 *
 * @return list<string>
 */
function configTemplate(): array
{
    return [
        PHEDITOR_CONFIG_HEADER,
        '# Remove the leading "#" of a setting to change it. Environment variables override this file.',
        '',
        '# Folder whose files can be edited (full path).',
        '# PHEDITOR_ROOT=' . __DIR__,
        '',
        '# Folder where file revisions are stored (full path).',
        '# PHEDITOR_DATA_DIR=' . __DIR__ . '/pheditor-data',
        '',
        '# Number of revisions kept for each file.',
        '# PHEDITOR_MAX_REVISIONS=10',
        '',
        '# Comma separated IP addresses or CIDR ranges allowed to open Pheditor. Empty means everyone.',
        '# PHEDITOR_ALLOWED_IPS=',
        '',
        '# Set to 1 to allow signing in over plain HTTP from other computers (not recommended).',
        '# PHEDITOR_ALLOW_HTTP=0',
        '',
        '# Comma separated permissions. Empty means all of them.',
        '# PHEDITOR_PERMISSIONS=' . implode(',', PHEDITOR_PERMISSIONS),
        '',
        '# Comma separated commands the terminal may run besides its built-in ones. Empty means none.',
        '# Only the exact command with exactly these arguments can run; wildcards are not supported.',
        '# They run on the server with the permissions of PHP, so add only what you trust.',
        '# PHEDITOR_TERMINAL_COMMANDS=php -v,df -h',
        '',
        '# Comma separated file extensions that can be edited; replaces the default list.',
        '# PHEDITOR_EXTENSIONS=' . implode(',', PHEDITOR_EXTENSIONS),
        '',

        '# The location of this file can only be changed with the PHEDITOR_CONFIG environment variable.',
        '# Paths to hide from the editor are listed in .pheditorignore inside the root folder.',
        '',
    ];
}

/**
 * Updates keys of the config file, keeping the guard line first. A null value removes its key.
 *
 * @param array<string, ?string> $changes
 */
function writeConfig(string $file, array $changes): bool
{
    if (!is_writable(is_file($file) ? $file : dirname($file))) {
        return false;
    }

    $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    $lines = array_filter($lines, fn (string $line): bool => $line !== PHEDITOR_CONFIG_GUARD
        && !array_key_exists(explode('=', trim($line), 2)[0], $changes));
    if (!in_array(PHEDITOR_CONFIG_HEADER, $lines, true)) {
        $lines = [...configTemplate(), ...$lines];
    }

    foreach ($changes as $key => $value) {
        if ($value !== null) {
            $lines[] = "{$key}={$value}";
        }
    }

    if (file_put_contents($file, implode("\n", [PHEDITOR_CONFIG_GUARD, ...$lines]) . "\n", LOCK_EX) === false) {
        return false;
    }

    chmod($file, 0640);

    return true;
}


/**
 * Asks for a new password on the command line and stores its hash.
 *
 * @return int Exit code.
 */
function setPassword(string $file): int
{
    $hidden = stream_isatty(STDIN) && function_exists('system') && DIRECTORY_SEPARATOR === '/';

    fwrite(STDOUT, 'New password: ');

    if ($hidden) {
        system('stty -echo');
    }

    $password = rtrim((string) fgets(STDIN), "\r\n");

    if ($hidden) {
        system('stty echo');
        fwrite(STDOUT, PHP_EOL);
    }

    if (strlen($password) < PHEDITOR_MIN_PASSWORD) {
        fwrite(STDERR, 'The password must be at least ' . PHEDITOR_MIN_PASSWORD . ' characters.' . PHP_EOL);

        return 1;
    }

    $changes = [
        'PHEDITOR_PASSWORD_HASH' => password_hash($password, PASSWORD_DEFAULT),
        'PHEDITOR_SETUP_CODE' => null,
    ];


    if (!writeConfig($file, $changes)) {
        fwrite(STDERR, "Unable to write {$file}" . PHP_EOL);

        return 1;
    }

    fwrite(STDOUT, "Password saved to {$file}" . PHP_EOL);

    return 0;
}

/**
 * Counts a login attempt and tells whether it is still within the limit.
 */
function allowLoginAttempt(string $file, int $limit = PHEDITOR_MAX_ATTEMPTS): bool
{
    $handle = fopen($file, 'c+');

    if ($handle === false) {
        return false;
    }

    flock($handle, LOCK_EX);
    clearstatcache(true, $file);

    $recent = time() - filemtime($file) < PHEDITOR_LOCK_SECONDS;
    $attempts = $recent ? (int) stream_get_contents($handle) : 0;
    $allowed = $attempts < $limit;

    if ($allowed) {

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) ($attempts + 1));
    }

    flock($handle, LOCK_UN);
    fclose($handle);

    return $allowed;
}

/**
 * Redirects to the editor itself after a successful POST.
 */
function redirectToSelf(): never
{
    header('Location: ' . $_SERVER['SCRIPT_NAME'], true, 303);
    exit;
}

/**
 * Starts a fresh authenticated session bound to the current password and second factor.
 */
function startSession(string $credential, ?string $token = null): void
{
    session_regenerate_id(true);
    $_SESSION = [
        'auth' => hash('sha256', $credential),
        'agent' => hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''),
        'since' => time(),
        'seen' => time(),
        'token' => $token ?? bin2hex(random_bytes(32)),
    ];
}

/**
 * Signs in from the login page.
 */
function logIn(string $credential): never
{
    startSession($credential);
    redirectToSelf();
}

/**
 * Counts an attempt against the limits of the address and of all addresses.
 */
function allowSignIn(string $attemptsFile): bool
{
    return allowLoginAttempt($attemptsFile)

        && allowLoginAttempt(sys_get_temp_dir() . '/pheditor-total-' . hash('sha256', __FILE__), PHEDITOR_MAX_TOTAL_ATTEMPTS);
}

/**
 * Returns the session credential when the password and second factor are correct.
 */
function verifyCredentials(string $configFile, array $config, mixed $password, mixed $code): ?string
{
    $hash = $config['PHEDITOR_PASSWORD_HASH'] ?? '';
    $secret = $config['PHEDITOR_TOTP_SECRET'] ?? '';

    if ($hash === '' || !is_string($password) || !password_verify($password, $hash)) {
        return null;
    }

    return $secret === '' || checkSecondFactor($configFile, $config, is_string($code) ? $code : '') ? $hash . $secret : null;
}

/**
 * Signs in again from the editor, keeping the token of a session that another tab already renewed.
 *
 * @return array<string, string>
 */
function renewSession(string $configFile, array $config, string $data, string $ip, array $input, bool $authenticated): array
{
    $attemptsFile = sys_get_temp_dir() . '/pheditor-' . hash('sha256', __FILE__ . $ip);

    if (!allowSignIn($attemptsFile)) {
        return ['error' => t('too_many_attempts')];
    }

    $credential = verifyCredentials($configFile, $config, $input['password'] ?? null, $input['code'] ?? null);


    if ($credential === null) {
        logActivity($data, 'login-failed', $ip);

        return ['error' => t(($config['PHEDITOR_TOTP_SECRET'] ?? '') === '' ? 'password_wrong' : 'password_or_code_wrong')];
    }

    unlink($attemptsFile);
    logActivity($data, 'login', $ip);
    startSession($credential, $authenticated ? $_SESSION['token'] : null);

    return ['token' => $_SESSION['token']];
}

/**
 * Replaces the password after verifying the current one, keeping this session signed in.
 *
 * @return array<string, mixed>
 */
function changePassword(string $configFile, string $passwordHash, string $attemptsFile, array $input): array
{
    $current = $input['current'] ?? null;
    $password = $input['password'] ?? null;

    if (getenv('PHEDITOR_PASSWORD_HASH') !== false) {

        return ['error' => t('password_env')];
    }

    if (!allowLoginAttempt($attemptsFile)) {
        return ['error' => t('too_many_attempts')];
    }

    if (!is_string($current) || !password_verify($current, $passwordHash)) {
        return ['error' => t('current_password_wrong')];
    }

    unlink($attemptsFile);

    if (!is_string($password) || strlen($password) < PHEDITOR_MIN_PASSWORD) {
        return ['error' => t('password_min', ['min' => PHEDITOR_MIN_PASSWORD])];
    }

    $newHash = password_hash($password, PASSWORD_DEFAULT);

    if (!writeConfig($configFile, ['PHEDITOR_PASSWORD_HASH' => $newHash])) {
        return ['error' => t('config_write_failed')];
    }

    session_regenerate_id(true);
    $_SESSION['auth'] = hash('sha256', $newHash . (readConfig($configFile)['PHEDITOR_TOTP_SECRET'] ?? ''));

    return ['changed' => true];
}
/**
 * Accepts an unused TOTP code or recovery code and marks it as used.
 */
function checkSecondFactor(string $configFile, array $config, string $code): bool
{
    $code = strtolower((string) preg_replace('/[\s-]/', '', $code));
    $step = verifyTotp($config['PHEDITOR_TOTP_SECRET'] ?? '', $code, (int) ($config['PHEDITOR_TOTP_STEP'] ?? 0));

    if ($step !== null) {
        return writeConfig($configFile, ['PHEDITOR_TOTP_STEP' => (string) $step]);
    }

    $hashes = array_filter(explode(',', $config['PHEDITOR_TOTP_RECOVERY'] ?? ''));
    $remaining = array_diff($hashes, [hash('sha256', $code)]);

    return count($remaining) < count($hashes) && writeConfig($configFile, ['PHEDITOR_TOTP_RECOVERY' => implode(',', $remaining)]);
}

/**
 * Enables or disables two-factor authentication.
 *
 * @return array<string, mixed>
 */
function manageTwoFactor(string $configFile, array $config, string $attemptsFile, array $input): array
{

    $step = $input['step'] ?? '';
    $secret = $config['PHEDITOR_TOTP_SECRET'] ?? '';
    $passwordHash = $config['PHEDITOR_PASSWORD_HASH'] ?? '';

    if ($step === 'status') {
        return ['enabled' => $secret !== ''];
    }

    if (!allowLoginAttempt($attemptsFile)) {
        return ['error' => t('too_many_attempts')];
    }

    $code = is_string($input['code'] ?? null) ? trim($input['code']) : '';

    if ($step === 'confirm') {
        $pending = $_SESSION['totp_pending'] ?? '';

        if ($secret !== '' || verifyTotp($pending, $code) === null) {
            return ['error' => t('code_wrong')];
        }

        $recovery = array_map(fn (): string => bin2hex(random_bytes(5)), range(1, 8));
        $changes = [
            'PHEDITOR_TOTP_SECRET' => $pending,
            'PHEDITOR_TOTP_STEP' => null,
            'PHEDITOR_TOTP_RECOVERY' => implode(',', array_map(fn (string $item): string => hash('sha256', $item), $recovery)),
        ];

        if (!writeConfig($configFile, $changes)) {
            return ['error' => t('config_write_failed')];
        }


        unset($_SESSION['totp_pending']);
        $_SESSION['auth'] = hash('sha256', $passwordHash . $pending);
        unlink($attemptsFile);

        return ['recovery' => $recovery];
    }

    if (!is_string($input['password'] ?? null) || !password_verify($input['password'], $passwordHash)) {
        return ['error' => t('current_password_wrong')];
    }

    if ($step === 'start' && $secret === '') {
        unlink($attemptsFile);
        $pending = base32Encode(random_bytes(20));
        $_SESSION['totp_pending'] = $pending;
        $label = rawurlencode('Pheditor:' . ($_SERVER['HTTP_HOST'] ?? 'server'));

        return ['secret' => $pending, 'uri' => "otpauth://totp/{$label}?secret={$pending}&issuer=Pheditor"];
    }

    if ($step === 'disable' && checkSecondFactor($configFile, $config, $code)) {
        if (!writeConfig($configFile, ['PHEDITOR_TOTP_SECRET' => null, 'PHEDITOR_TOTP_STEP' => null, 'PHEDITOR_TOTP_RECOVERY' => null])) {
            return ['error' => t('config_write_failed')];
        }

        $_SESSION['auth'] = hash('sha256', $passwordHash);
        unlink($attemptsFile);

        return ['disabled' => true];
    }

    return ['error' => t('code_wrong')];

}
/* __PHEDITOR_FILES__ */
$configFile = getenv('PHEDITOR_CONFIG') ?: __DIR__ . '/pheditor.env.php';

if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') === 'password') {
        exit(setPassword($configFile));
    }

    if (($argv[1] ?? '') === '2fa-disable') {
        $disabled = writeConfig($configFile, ['PHEDITOR_TOTP_SECRET' => null, 'PHEDITOR_TOTP_STEP' => null, 'PHEDITOR_TOTP_RECOVERY' => null]);
        fwrite($disabled ? STDOUT : STDERR, ($disabled ? 'Two-factor authentication disabled.' : "Unable to write {$configFile}") . PHP_EOL);
        exit($disabled ? 0 : 1);
    }

    fwrite(STDERR, 'Usage: php pheditor.php password|2fa-disable' . PHP_EOL);
    exit(1);
}
ini_set('display_errors', '0');

$nonce = base64_encode(random_bytes(16));


header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; connect-src 'self'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; img-src data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$config = readConfig($configFile);
$languages = availableLanguages();
$requested = $_GET['lang'] ?? null;

if (is_string($requested) && isset($languages[$requested])) {
    setcookie('pheditor_lang', $requested, ['expires' => time() + 31536000, 'samesite' => 'Strict']);
    redirectToSelf();
}
$cookie = $_COOKIE['pheditor_lang'] ?? '';
$language = detectLanguage($languages, is_string($cookie) ? $cookie : '', $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
translations($languages[$language] + $languages['en']);
$data = $config['PHEDITOR_DATA_DIR'] ?? __DIR__ . '/pheditor-data';
editableExtensions($config['PHEDITOR_EXTENSIONS'] ?? '');
$permissions = array_filter(array_map('trim', explode(',', $config['PHEDITOR_PERMISSIONS'] ?? ''))) ?: PHEDITOR_PERMISSIONS;
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$allowedIps = array_filter(array_map('trim', explode(',', $config['PHEDITOR_ALLOWED_IPS'] ?? '')));

if ($allowedIps !== [] && !isAllowedIp($ip, $allowedIps)) {
    http_response_code(403);
    exit(t('ip_denied'));
}
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

if (!$secure && !in_array($ip, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true) && ($config['PHEDITOR_ALLOW_HTTP'] ?? '') !== '1') {
    http_response_code(403);
    exit(t('https_required'));
}

ini_set('session.use_strict_mode', '1');
session_name('pheditor_' . substr(hash('sha256', __FILE__), 0, 8));
session_set_cookie_params([
    'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

$passwordHash = $config['PHEDITOR_PASSWORD_HASH'] ?? '';
$fingerprint = hash('sha256', $passwordHash . ($config['PHEDITOR_TOTP_SECRET'] ?? ''));
$authenticated = $passwordHash !== ''
    && hash_equals($fingerprint, $_SESSION['auth'] ?? '')
    && hash_equals(hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''), $_SESSION['agent'] ?? '')

    && time() - ($_SESSION['since'] ?? 0) < PHEDITOR_SESSION_LIFETIME
    && time() - ($_SESSION['seen'] ?? 0) < PHEDITOR_SESSION_IDLE;


// Background checks of the editor must not keep an idle session alive.
if ($authenticated && !isset($_SERVER['HTTP_X_PHEDITOR_PASSIVE'])) {
    $_SESSION['seen'] = time();
}

$_SESSION['token'] ??= bin2hex(random_bytes(32));
$error = '';
$setupCode = $config['PHEDITOR_SETUP_CODE'] ?? '';

if ($passwordHash === '' && $setupCode === '') {
    $setupCode = bin2hex(random_bytes(8));

    if (!writeConfig($configFile, ['PHEDITOR_SETUP_CODE' => $setupCode])) {
        $setupCode = '';
    }

}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
    header('Content-Type: application/json');

    $input = json_decode((string) file_get_contents('php://input'), true);

    if (is_array($input) && ($input['action'] ?? '') === 'login') {
        $result = renewSession($configFile, $config, $data, $ip, $input, $authenticated);

        if (isset($result['error'])) {
            http_response_code(401);
        }

        exit(json_encode($result));
    }

    if (!$authenticated || !hash_equals($_SESSION['token'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        http_response_code(401);
        exit(json_encode(['error' => t('session_expired'), 'expired' => true, 'totp' => ($config['PHEDITOR_TOTP_SECRET'] ?? '') !== '']));
    }

    if (is_array($input) && in_array($input['action'] ?? '', ['password', '2fa'], true)) {
        $attemptsFile = sys_get_temp_dir() . '/pheditor-' . hash('sha256', __FILE__ . $ip);

        if (!in_array('changepassword', $permissions, true)) {
            exit(json_encode(['error' => t('permission_denied')]));
        }


        $result = $input['action'] === 'password'
            ? changePassword($configFile, $passwordHash, $attemptsFile, $input)
            : manageTwoFactor($configFile, $config, $attemptsFile, $input);
        $step = is_string($input['step'] ?? null) ? $input['step'] : '';

        if (!isset($result['error']) && $step !== 'status') {
            logActivity($data, $input['action'], $ip, $step);
        }

        exit(json_encode($result));
    }
    session_write_close();

    try {

        $root = realpath($config['PHEDITOR_ROOT'] ?? __DIR__);

        if ($root === false || !is_array($input)) {
            throw new RuntimeException(t('invalid_root'));
        }

        exit(json_encode(handleFileRequest([
            'root' => $root,
            'data' => $data,
            'ip' => $ip,
            'revisions' => max(1, (int) ($config['PHEDITOR_MAX_REVISIONS'] ?? 10)),
            'protected' => [__FILE__, realpath($configFile)],
            'permissions' => $permissions,
            'ignore' => readIgnoreRules($root),
            'commands' => terminalCommandList($config['PHEDITOR_TERMINAL_COMMANDS'] ?? ''),
        ], $input), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    } catch (RuntimeException | JsonException $exception) {
        http_response_code(400);
        exit(json_encode(['error' => $exception->getMessage()]));
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $token = $_POST['token'] ?? '';
    $password = $_POST['password'] ?? '';
    $password = is_string($password) ? $password : '';
    $attemptsFile = sys_get_temp_dir() . '/pheditor-' . hash('sha256', __FILE__ . $ip);

    if (!is_string($token) || !hash_equals($_SESSION['token'], $token)) {
        $error = t('page_expired');
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        redirectToSelf();
    } elseif (!in_array($action, ['login', 'setup'], true)) {
        $error = t('unknown_action');
    } elseif (!allowSignIn($attemptsFile)) {
        $error = t('too_many_attempts');
    } elseif ($action === 'login' && $passwordHash !== '') {
        $credential = verifyCredentials($configFile, $config, $password, $_POST['code'] ?? null);

        if ($credential !== null) {
            unlink($attemptsFile);
            logActivity($data, 'login', $ip);
            logIn($credential);
        }

        logActivity($data, 'login-failed', $ip);
        $error = t(($config['PHEDITOR_TOTP_SECRET'] ?? '') === '' ? 'password_wrong' : 'password_or_code_wrong');
    } elseif ($action === 'setup' && $passwordHash === '' && $setupCode !== '') {
        $code = $_POST['code'] ?? '';

        if (!is_string($code) || !hash_equals($setupCode, trim($code))) {

            $error = t('setup_code_wrong');
        } elseif (strlen($password) < PHEDITOR_MIN_PASSWORD) {
            $error = t('password_min', ['min' => PHEDITOR_MIN_PASSWORD]);
        } elseif ($password !== ($_POST['confirmation'] ?? '')) {
            $error = t('passwords_mismatch');
        } else {
            $newHash = password_hash($password, PASSWORD_DEFAULT);

            if (writeConfig($configFile, ['PHEDITOR_PASSWORD_HASH' => $newHash, 'PHEDITOR_SETUP_CODE' => null])) {
                unlink($attemptsFile);
                logIn($newHash . ($config['PHEDITOR_TOTP_SECRET'] ?? ''));
            }

            $error = t('config_write_failed');
        }
    }
    $_SESSION['error'] = $error;
    redirectToSelf();
}
$error = $_SESSION['error'] ?? '';
unset($_SESSION['error']);
?>
<!doctype html>
<html lang="<?= $language ?>" dir="<?= e('_dir') ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow">
    <title>Pheditor</title>
    <style nonce="<?= $nonce ?>"><?= PHEDITOR_CSS ?></style>
    <noscript><style nonce="<?= $nonce ?>">.topbar, .workspace, #theme-toggle { display: none; }</style></noscript>
</head>
<body>
<?php if ($authenticated) : ?>
    <?php $hidden = fn (string ...$any): string => array_intersect($any, $permissions) === [] ? 'hidden' : ''; ?>
    <header class="topbar">
        <button type="button" class="ghost" id="sidebar-toggle" title="<?= e('toggle_sidebar_label') ?>" aria-controls="sidebar">☰</button>
        <h1 title="Pheditor <?= PHEDITOR_VERSION ?>">Pheditor</h1>
        <button type="button" class="ghost" popovertarget="file-menu"><?= e('file') ?> ▾</button>
        <div class="actions">
            <?= languagePicker($languages, $language) ?>
            <button type="button" class="ghost" popovertarget="help" title="<?= e('shortcuts') ?>">?</button>
            <button type="button" class="ghost" id="settings" title="<?= e('settings') ?>" aria-label="<?= e('settings') ?>">⚙</button>
            <button type="button" class="ghost" id="theme-toggle">◐</button>
            <button type="button" class="ghost" popovertarget="account-menu"><?= e('account') ?> ▾</button>
        </div>
    </header>

    <div id="file-menu" popover>
        <button type="button" data-action="create" data-key="KeyN" popovertarget="file-menu" popovertargetaction="hide" <?= $hidden('newfile') ?>><?= e('new_file') ?> <kbd>N</kbd></button>
        <button type="button" data-action="mkdir" popovertarget="file-menu" popovertargetaction="hide" <?= $hidden('newdir') ?>><?= e('new_dir') ?></button>
        <button type="button" data-action="upload" data-key="KeyU" popovertarget="file-menu" popovertargetaction="hide" <?= $hidden('uploadfile') ?>><?= e('upload_file') ?> <kbd>U</kbd></button>
        <hr <?= $hidden('newfile', 'newdir', 'uploadfile') ?>>
        <button type="button" id="save" data-key="KeyS" popovertarget="file-menu" popovertargetaction="hide" disabled><?= e('save') ?> <kbd>S</kbd></button>
        <button type="button" id="reindent" data-key="KeyI" title="Shift+Alt+F" popovertarget="file-menu" popovertargetaction="hide" <?= $hidden('editfile') ?>><?= e('reindent') ?> <kbd>I</kbd></button>
        <button type="button" id="history" data-key="KeyH" popovertarget="file-menu" popovertargetaction="hide" disabled><?= e('history') ?> <kbd>H</kbd></button>
        <button type="button" id="reopen" data-key="KeyO" popovertarget="file-menu" popovertargetaction="hide" disabled><?= e('reopen') ?> <kbd>O</kbd></button>
        <button type="button" id="close" data-key="KeyC" popovertarget="file-menu" popovertargetaction="hide" disabled><?= e('close') ?> <kbd>C</kbd></button>
    </div>

    <div id="account-menu" popover>
        <button type="button" id="password" popovertarget="account-menu" popovertargetaction="hide" <?= $hidden('changepassword') ?>><?= e('password') ?></button>
        <button type="button" id="two-factor" title="<?= e('two_factor') ?>" popovertarget="account-menu" popovertargetaction="hide" <?= $hidden('changepassword') ?>>2FA</button>
        <button type="button" id="activity" popovertarget="account-menu" popovertargetaction="hide"><?= e('activity') ?></button>
        <hr>
        <button type="button" class="danger" id="logout" popovertarget="account-menu" popovertargetaction="hide"><?= e('logout') ?></button>
    </div>

    <div id="context-menu" popover>
        <button type="button" data-action="create" data-not="file" popovertarget="context-menu" popovertargetaction="hide" <?= $hidden('newfile') ?>><?= e('new_file') ?></button>
        <button type="button" data-action="mkdir" data-not="file" popovertarget="context-menu" popovertargetaction="hide" <?= $hidden('newdir') ?>><?= e('new_dir') ?></button>
        <button type="button" data-action="upload" data-not="file" popovertarget="context-menu" popovertargetaction="hide" <?= $hidden('uploadfile') ?>><?= e('upload_file') ?></button>
        <hr data-not="file">
        <button type="button" data-action="rename" data-not="root" popovertarget="context-menu" popovertargetaction="hide" <?= $hidden('renamefile', 'renamedir') ?>><?= e('rename') ?> <kbd>F2</kbd></button>
        <button type="button" id="download" class="extra" popovertarget="context-menu" popovertargetaction="hide"><?= e('download') ?></button>
        <button type="button" id="move" class="extra" data-not="root" popovertarget="context-menu" popovertargetaction="hide" <?= $hidden('movefile') ?>><?= e('move') ?></button>
        <button type="button" id="copy" class="extra" data-not="root" popovertarget="context-menu" popovertargetaction="hide" <?= $hidden('newfile') ?>><?= e('copy') ?></button>
        <button type="button" id="chmod" class="extra" data-not="root" popovertarget="context-menu" popovertargetaction="hide" <?= $hidden('chmod') ?>><?= e('permissions') ?></button>
        <button type="button" id="context-more" data-not="file root"><?= e('more') ?> <span>▾</span></button>
        <hr data-not="root">

        <button type="button" class="danger" data-action="delete" data-not="root" popovertarget="context-menu" popovertargetaction="hide" <?= $hidden('deletefile', 'deletedir') ?>><?= e('delete') ?> <kbd>Del</kbd></button>
    </div>

    <main class="workspace" data-token="<?= $_SESSION['token'] ?>">
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-tools">
                <button type="button" id="goto-file"><?= e('goto_file') ?></button>
                <button type="button" id="find-open"><?= e('search_files') ?></button>
            </div>
            <nav class="files" aria-label="<?= e('files') ?>" dir="ltr">
                <button type="button" class="ghost folder" id="root">/</button>
                <ul id="tree"></ul>
                <button type="button" class="ghost refresh" id="refresh" title="<?= e('refresh') ?>">↻</button>
                <button type="button" class="ghost tree-more" id="tree-actions" title="<?= e('more') ?>" aria-label="<?= e('more') ?>">⋯</button>
            </nav>
            <section class="find" id="find-panel" aria-label="<?= e('search_files') ?>" hidden>
                <div class="find-head">
                    <b><?= e('search') ?></b>
                    <button type="button" class="ghost" id="find-close" title="<?= e('back_to_explorer') ?>">×</button>
                </div>
                <form id="find-form">
                    <input type="search" id="find-query" placeholder="<?= e('search') ?>" aria-label="<?= e('search') ?>" dir="auto" maxlength="500" autocomplete="off" autocapitalize="off" spellcheck="false">
                    <div class="find-options">
                        <button type="button" class="ghost" data-option="case" aria-pressed="false" title="<?= e('match_case') ?>">Aa</button>

                        <button type="button" class="ghost" data-option="word" aria-pressed="false" title="<?= e('whole_word') ?>">ab</button>
                        <button type="button" class="ghost" data-option="regex" aria-pressed="false" title="<?= e('regex') ?>">.*</button>
                        <button type="submit"><?= e('find') ?></button>
                    </div>
                    <div class="find-replace" id="find-replace" <?= $hidden('editfile') ?>>
                        <input type="text" id="find-replacement" placeholder="<?= e('replace') ?>" aria-label="<?= e('replace') ?>" dir="auto" maxlength="500" autocomplete="off" autocapitalize="off" spellcheck="false">
                        <button type="button" id="find-apply" disabled><?= e('replace_selected') ?></button>
                    </div>
                </form>
                <p id="find-status" role="status"></p>
                <ul id="find-results"></ul>
            </section>
            <button type="button" class="ghost" id="trash" <?= $hidden('deletefile') ?>><?= e('trash') ?></button>
        </aside>

        <div class="content">
            <div class="tabs" id="tabs" role="tablist" aria-label="<?= e('open_files') ?>" dir="ltr"></div>
            <div id="editor" dir="ltr"></div>
            <div id="preview" dir="ltr" hidden><img id="preview-image" alt=""></div>
            <section class="terminal" id="terminal" aria-label="<?= e('terminal') ?>" dir="ltr" hidden>
                <pre id="terminal-output" role="log"></pre>
                <label class="prompt">

                    <span id="terminal-cwd">/ $</span>
                    <input type="text" id="terminal-input" aria-label="<?= e('terminal_command') ?>" placeholder="<?= e('terminal_placeholder') ?>" autocomplete="off" autocapitalize="off" spellcheck="false">
                </label>
            </section>
            <footer class="statusbar">
                <button type="button" class="ghost" id="terminal-toggle" aria-controls="terminal" aria-expanded="false" <?= $hidden('terminal') ?>>&gt;_ <?= e('terminal') ?></button>
                <span id="path" dir="ltr">/</span>
                <span class="end" id="cursor"></span>
                <button type="button" class="ghost" id="lint-toggle" title="<?= e('show_errors') ?>"></button>
                <button type="button" class="ghost" id="indent-toggle" popovertarget="indent-menu" title="<?= e('indentation') ?>"></button>
                <select id="encoding" aria-label="<?= e('encoding') ?>" title="<?= e('encoding') ?>" disabled>
                    <option value="utf8">UTF-8</option>
                    <option value="utf8bom"><?= e('utf8bom') ?></option>
                    <option value="windows1256">Windows-1256</option>
                </select>
                <span id="language"><?= e('text') ?></span>
            </footer>
        </div>
    </main>
    <div id="indent-menu" popover>
        <button type="button" data-indent="spaces"><?= e('indent_spaces') ?></button>
        <button type="button" data-indent="tabs"><?= e('indent_tabs') ?></button>
        <div class="indent-sizes" role="group" aria-label="<?= e('indent_size') ?>">
            <?php foreach (range(1, 8) as $size) : ?>
                <button type="button" data-size="<?= $size ?>"><?= $size ?></button>
            <?php endforeach; ?>
        </div>
        <hr>
        <button type="button" data-convert="spaces"><?= e('convert_spaces') ?></button>
        <button type="button" data-convert="tabs"><?= e('convert_tabs') ?></button>
    </div>

    <div id="help" popover>
        <h2><?= e('shortcuts') ?></h2>
        <dl id="shortcut-list"></dl>
        <button type="button" popovertarget="help" popovertargetaction="hide"><?= e('close') ?></button>
    </div>
    <dialog id="settings-dialog" aria-labelledby="settings-title">
        <h2 id="settings-title"><?= e('settings') ?></h2>
        <form method="dialog">
            <label><?= e('font_size') ?> <select id="setting-font-size" dir="ltr"></select></label>
            <label><?= e('line_wrap') ?> <input type="checkbox" id="setting-line-wrap"></label>
            <label><?= e('auto_check') ?> <input type="checkbox" id="setting-auto-check"></label>
            <div class="dialog-actions">

                <button type="button" data-close><?= e('close') ?></button>
            </div>
        </form>
    </dialog>
    <dialog id="logout-dialog" aria-labelledby="logout-title">
        <h2 id="logout-title"><?= e('logout_title') ?></h2>
        <p><?= e('unsaved_lost') ?></p>
        <form method="post" class="dialog-actions">
            <input type="hidden" name="token" value="<?= $_SESSION['token'] ?>">
            <button type="submit" formmethod="dialog" autofocus><?= e('cancel') ?></button>
            <button type="submit" class="primary" name="action" value="logout"><?= e('logout') ?></button>
        </form>
    </dialog>
    <dialog id="discard-dialog" aria-labelledby="discard-title">
        <h2 id="discard-title"><?= e('discard_title') ?></h2>
        <p><?= e('unsaved_file') ?></p>
        <form method="dialog" class="dialog-actions">
            <button value="keep" autofocus><?= e('keep_editing') ?></button>
            <button value="discard" class="primary"><?= e('discard') ?></button>
        </form>
    </dialog>
    <dialog id="password-dialog" aria-labelledby="password-title">
        <h2 id="password-title"><?= e('change_password') ?></h2>
        <form method="dialog">
            <input type="password" name="current" placeholder="<?= e('current_password') ?>" aria-label="<?= e('current_password') ?>" autocomplete="current-password" required>
            <input type="password" name="password" placeholder="<?= e('new_password') ?>" aria-label="<?= e('new_password') ?>" autocomplete="new-password" minlength="<?= PHEDITOR_MIN_PASSWORD ?>" required>

            <input type="password" name="confirmation" placeholder="<?= e('confirm_password') ?>" aria-label="<?= e('confirm_password') ?>" autocomplete="new-password" minlength="<?= PHEDITOR_MIN_PASSWORD ?>" required>
            <div class="dialog-actions">
                <button type="button" data-close><?= e('cancel') ?></button>
                <button value="change" class="primary"><?= e('change') ?></button>
            </div>
        </form>
    </dialog>
    <dialog id="ask-dialog" aria-labelledby="ask-title">
        <h2 id="ask-title"></h2>
        <form method="dialog">
            <p id="ask-message"></p>
            <input type="text" id="ask-input" aria-labelledby="ask-title" autocomplete="off" spellcheck="false" required>
            <div class="dialog-actions">
                <button type="button" data-close><?= e('cancel') ?></button>
                <button value="ok" class="primary" id="ask-accept"></button>
            </div>
        </form>
    </dialog>
    <dialog id="upload-dialog" aria-labelledby="upload-title" data-max-bytes="<?= PHEDITOR_MAX_FILE_BYTES ?>" data-zip-bytes="<?= class_exists(ZipArchive::class) ? PHEDITOR_MAX_FORCED_BYTES : 0 ?>" data-extensions="<?= implode(',', editableExtensions()) ?>">
        <h2 id="upload-title"><?= e('upload_files') ?></h2>
        <p><?= e('upload_to') ?> <b id="upload-target" dir="ltr"></b></p>
        <label class="dropzone">
            <input type="file" id="upload-input" multiple>
            <b><?= e('drop_files') ?></b>
            <small><?= e('upload_limit', ['size' => PHEDITOR_MAX_FILE_BYTES / 1048576]) ?></small>
        </label>
        <ul id="upload-list"></ul>
        <progress id="upload-total" value="0" aria-label="<?= e('total_progress') ?>"></progress>
        <p id="upload-summary" role="status"></p>
        <div class="dialog-actions">
            <button type="button" data-close><?= e('close') ?></button>
            <button type="button" class="primary" id="upload-start"><?= e('upload') ?></button>
        </div>
    </dialog>
    <dialog id="history-dialog" aria-labelledby="history-title">
        <h2 id="history-title"><?= e('file_history') ?></h2>
        <b id="history-path" dir="ltr"></b>
        <select id="history-list" aria-label="<?= e('revision') ?>"></select>
        <div class="history-labels">
            <span><?= e('selected_revision') ?></span>

            <span><?= e('current_editor') ?></span>
        </div>
        <div id="history-diff" dir="ltr"></div>
        <div class="dialog-actions">
            <span id="history-status" role="status"></span>

            <button type="button" data-close><?= e('close') ?></button>
            <button type="button" class="primary" id="history-restore" disabled><?= e('restore') ?></button>
        </div>
    </dialog>
    <dialog id="compare-dialog" aria-labelledby="compare-title">
        <h2 id="compare-title"><?= e('external_title') ?></h2>
        <b id="compare-path" dir="ltr"></b>
        <span><?= e('external_hint') ?></span>
        <div id="compare-diff" dir="ltr"></div>
        <form method="dialog" class="dialog-actions">
            <button value="" autofocus><?= e('cancel') ?></button>
            <button value="server"><?= e('external_server') ?></button>
            <button value="apply" class="primary"><?= e('external_apply') ?></button>
        </form>
    </dialog>
    <dialog id="quick-dialog" aria-label="<?= e('goto_file') ?>">
        <input type="text" id="quick-input" role="combobox" aria-label="<?= e('file_name') ?>" aria-expanded="true" aria-controls="quick-list" placeholder="<?= e('search_by_name') ?>" dir="auto" autocomplete="off" autocapitalize="off" spellcheck="false">
        <ul id="quick-list" role="listbox"></ul>
        <p id="quick-status" role="status"></p>
    </dialog>
    <dialog id="trash-dialog" class="list-dialog" aria-labelledby="trash-title">
        <h2 id="trash-title"><?= e('trash') ?></h2>
        <p id="trash-status" role="status"></p>
        <ul id="trash-list"></ul>
        <div class="dialog-actions">
            <button type="button" data-close><?= e('close') ?></button>
        </div>
    </dialog>
    <dialog id="activity-dialog" class="list-dialog" aria-labelledby="activity-title">
        <h2 id="activity-title"><?= e('activity') ?></h2>
        <ul id="activity-list"></ul>
        <div class="dialog-actions">
            <button type="button" data-close><?= e('close') ?></button>
        </div>
    </dialog>
    <dialog id="tfa-dialog" aria-labelledby="tfa-title">
        <h2 id="tfa-title"><?= e('two_factor') ?></h2>
        <form id="tfa-form">
            <p id="tfa-message"></p>

            <input type="password" id="tfa-password" placeholder="<?= e('current_password') ?>" aria-label="<?= e('current_password') ?>" autocomplete="current-password">
            <img id="tfa-qr" alt="<?= e('qr_alt') ?>">
            <code id="tfa-secret" dir="ltr"></code>
            <input type="text" id="tfa-code" placeholder="<?= e('code') ?>" aria-label="<?= e('code') ?>" autocomplete="one-time-code">
            <pre id="tfa-recovery" dir="ltr"></pre>
            <div class="dialog-actions">
                <button type="button" data-close><?= e('close') ?></button>
                <button type="submit" class="primary" id="tfa-submit"></button>
            </div>
        </form>
    </dialog>
    <dialog id="signin-dialog" aria-labelledby="signin-title">
        <h2 id="signin-title"><?= e('session_ended') ?></h2>
        <p><?= e('signin_hint') ?></p>
        <form>
            <input type="password" name="password" placeholder="<?= e('password') ?>" aria-label="<?= e('password') ?>" autocomplete="current-password" required>
            <input type="text" name="code" placeholder="<?= e('totp_code') ?>" aria-label="<?= e('totp_code') ?>" autocomplete="one-time-code" required>
            <p class="danger" id="signin-error" role="alert"></p>
            <div class="dialog-actions">
                <button type="button" data-close><?= e('cancel') ?></button>
                <button type="submit" class="primary"><?= e('login') ?></button>

            </div>
        </form>
    </dialog>
    <div class="toast" id="toast" role="status" hidden></div>
    <noscript>
        <main class="login">
            <form method="post">
                <h1>Pheditor</h1>
                <p class="danger" role="alert"><?= e('js_required') ?></p>
                <input type="hidden" name="token" value="<?= $_SESSION['token'] ?>">
                <button type="submit" class="primary" name="action" value="logout"><?= e('logout') ?></button>
            </form>
        </main>
    </noscript>
<?php else : ?>

    <main class="login">
        <form method="post">
            <h1>Pheditor</h1>
            <?php if ($error !== '') : ?>
                <p class="danger" role="alert"><?= htmlspecialchars($error) ?></p>
            <?php endif; ?>
            <noscript><p class="danger" role="alert"><?= e('js_required') ?></p></noscript>
            <input type="hidden" name="token" value="<?= $_SESSION['token'] ?>">
            <?php if ($passwordHash !== '') : ?>
                <input type="password" name="password" placeholder="<?= e('password') ?>" aria-label="<?= e('password') ?>" autocomplete="current-password" required autofocus>
                <?php if (($config['PHEDITOR_TOTP_SECRET'] ?? '') !== '') : ?>
                    <input type="text" name="code" placeholder="<?= e('totp_code') ?>" aria-label="<?= e('totp_code') ?>" autocomplete="one-time-code" required>
                <?php endif; ?>
                <button type="submit" class="primary" name="action" value="login"><?= e('login') ?></button>
            <?php elseif ($setupCode !== '') : ?>
                <p><?= strtr(e('setup_hint'), ['{code}' => '<b>PHEDITOR_SETUP_CODE</b>', '{file}' => '<b>' . htmlspecialchars(basename($configFile)) . '</b>']) ?></p>
                <input type="password" name="code" placeholder="<?= e('setup_code') ?>" aria-label="<?= e('setup_code') ?>" autocomplete="one-time-code" required autofocus>
                <input type="password" name="password" placeholder="<?= e('new_password') ?>" aria-label="<?= e('new_password') ?>" autocomplete="new-password" minlength="<?= PHEDITOR_MIN_PASSWORD ?>" required>
                <input type="password" name="confirmation" placeholder="<?= e('confirm_password') ?>" aria-label="<?= e('confirm_password') ?>" autocomplete="new-password" minlength="<?= PHEDITOR_MIN_PASSWORD ?>" required>
                <button type="submit" class="primary" name="action" value="setup"><?= e('set_password') ?></button>
            <?php else : ?>
                <p><?= e('not_writable') ?></p>
            <?php endif; ?>
        </form>
        <?= languageForm($languages, $language) ?>

        <button type="button" class="ghost" id="theme-toggle">◐</button>
    </main>
<?php endif; ?>

    <script type="application/json" id="i18n"><?= json_encode(translations(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
    <script nonce="<?= $nonce ?>"><?= PHEDITOR_JS ?></script>
</body>
</html>