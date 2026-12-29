<?php

declare(strict_types=1);

const PHEDITOR_BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
const PHEDITOR_LOG_MAX_BYTES = 1048576;
const PHEDITOR_LOG_ENTRIES = 200;

/**
 * Creates the data folder and denies web access to it.
 */
function ensureDataDirectory(string $data): bool
{
    if (is_dir($data)) {
        return true;
    }

    return mkdir($data, 0750, true) && file_put_contents("{$data}/.htaccess", "Require all denied\n") !== false;
}

/**
 * Appends one event to the guarded activity log, keeping one older file.
 */
function logActivity(string $data, string $event, string $ip, string $detail = ''): void
{
    if (!ensureDataDirectory($data)) {
        return;
    }

    $log = "{$data}/activity.log.php";
    clearstatcache(true, $log);


    if (is_file($log) && filesize($log) > PHEDITOR_LOG_MAX_BYTES) {
        rename($log, "{$data}/activity-old.log.php");
    }

    $line = json_encode(['time' => time(), 'event' => $event, 'detail' => $detail, 'ip' => $ip], JSON_INVALID_UTF8_SUBSTITUTE);
    $guard = is_file($log) ? '' : PHEDITOR_CONFIG_GUARD . "\n";

    file_put_contents($log, "{$guard}{$line}\n", FILE_APPEND | LOCK_EX);
}

/**
 * Reads the latest events of the activity log, newest first.
 *
 * @return list<array{time: int, event: string, detail: string, ip: string}>
 */
function readActivity(string $data): array
{
    $log = "{$data}/activity.log.php";
    $lines = is_file($log) ? array_slice(file($log, FILE_IGNORE_NEW_LINES) ?: [], 1) : [];
    $entries = array_map(fn (string $line): mixed => json_decode($line, true), array_slice($lines, -PHEDITOR_LOG_ENTRIES));

    return array_reverse(array_values(array_filter($entries, 'is_array')));
}

/**
 * Encodes bytes as unpadded Base32.
 */
function base32Encode(string $bytes): string
{
    $bits = implode('', array_map(fn (string $byte): string => sprintf('%08b', ord($byte)), str_split($bytes)));

    return implode('', array_map(fn (string $chunk): string => PHEDITOR_BASE32[bindec(str_pad($chunk, 5, '0'))], str_split($bits, 5)));

}

/**
 * Decodes unpadded Base32.
 */
function base32Decode(string $text): string
{
    $bits = implode('', array_map(fn (string $letter): string => sprintf('%05b', strpos(PHEDITOR_BASE32, $letter)), str_split($text)));
    $bytes = array_filter(str_split($bits, 8), fn (string $chunk): bool => strlen($chunk) === 8);

    return implode('', array_map(fn (string $chunk): string => chr(bindec($chunk)), $bytes));
}

/**
 * Computes the six digit TOTP code (RFC 6238) of a time step.
 */
function totpCode(string $secret, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), base32Decode($secret), true);
    $offset = ord($hash[19]) & 0x0F;
    $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

    return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
}

/**
 * Returns the time step matching a code, ignoring steps that were already used.
 */
function verifyTotp(string $secret, string $code, int $after = 0): ?int
{
    if ($secret === '' || preg_match('/^\d{6}$/D', $code) !== 1) {
        return null;

    }

    $now = intdiv(time(), 30);

    for ($step = $now - 1; $step <= $now + 1; $step++) {
        if ($step > $after && hash_equals(totpCode($secret, $step), $code)) {
            return $step;
        }
    }

    return null;
}