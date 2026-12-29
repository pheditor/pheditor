<?php

declare(strict_types=1);

const PHEDITOR_TERMINAL_OUTPUT_BYTES = 262144;
const PHEDITOR_TERMINAL_TIMEOUT = 15;
const PHEDITOR_TERMINAL_HELP = [
    'help',
    'pwd',
    'cd [folder]',
    'ls [path]',
    'cat file...',
    'clear',
    'exit',
];

/**
 * Parses the comma separated extra commands of the config; wildcards are not supported.
 *
 * @return list<list<string>>
 */
function terminalCommandList(string $value): array
{
    $commands = array_map(fn (string $command): array => preg_split('/\s+/', $command, -1, PREG_SPLIT_NO_EMPTY) ?: [], explode(',', $value));

    return array_values(array_filter($commands, fn (array $parts): bool => $parts !== [] && !in_array('*', $parts, true)));
}

/**
 * Splits a command line into arguments, honoring single and double quotes.
 *
 * @return list<string>
 */
function tokenizeCommand(string $line): array
{
    if (strlen($line) > 2000 || str_contains($line, "\0") || preg_match('/^(?:"[^"]*"|\'[^\']*\'|[^"\'])*+$/D', $line) !== 1) {
        throw new RuntimeException(t('invalid_command'));
    }

    preg_match_all('/(?:"[^"]*"|\'[^\']*\'|[^\s"\'])+/', $line, $matches);

    return array_map(fn (string $token): string => (string) preg_replace('/"([^"]*)"|\'([^\']*)\'/', '$1$2', $token), $matches[0]);
}

/**
 * Turns a terminal argument into a path relative to the root; "/" is the root and ".." never leaves it.
 */
function terminalPath(string $cwd, string $argument): string
{
    if (PHP_OS_FAMILY === 'Windows') {
        $argument = str_replace('\\', '/', $argument);
    }
    $parts = str_starts_with($argument, '/') ? [] : array_values(array_filter(explode('/', $cwd), fn (string $part): bool => $part !== ''));

    foreach (explode('/', $argument) as $part) {
        if ($part === '..') {
            array_pop($parts);
        } elseif ($part !== '' && $part !== '.') {
            $parts[] = $part;
        }

    }

    return implode('/', $parts);
}

/**
 * Resolves a terminal argument with the same visibility rules as the file tree.
 *
 * @return array{0: string, 1: string} Relative and absolute path.
 */
function terminalTarget(array $settings, string $cwd, string $command, string $argument): array
{
    $relative = terminalPath($cwd, $argument);
    $path = resolvePath($settings, $relative);

    if ($path === null || (!is_dir($path) && !isEditable($path))) {
        throw new RuntimeException(t('term_not_found', ['command' => $command, 'argument' => $argument]));
    }

    return [$relative, $path];
}

/**
 * Cuts output that is too long to be shown.
 */
function limitOutput(string $output): string
{
    if (strlen($output) <= PHEDITOR_TERMINAL_OUTPUT_BYTES) {
        return rtrim($output, "\r\n");
    }

    return substr($output, 0, PHEDITOR_TERMINAL_OUTPUT_BYTES) . "\n" . t('output_truncated');
}

/**
 * Lists the built-in and the configured commands.
 */
function terminalHelp(array $settings): string
{
    $lines = [t('builtin_commands'), ...array_map(fn (string $usage): string => "  {$usage}", PHEDITOR_TERMINAL_HELP)];

    if ($settings['commands'] !== []) {
        $lines = [...$lines, '', t('extra_commands'), ...array_map(fn (array $parts): string => '  ' . implode(' ', $parts), $settings['commands'])];
    }

    return implode("\n", $lines);
}

/**
 * Lists the visible content of a folder.
 *
 * @param list<string> $arguments
 */
function terminalList(array $settings, string $cwd, array $arguments): string
{
    if (count($arguments) > 1) {
        throw new RuntimeException(t('usage', ['usage' => 'ls [path]']));
    }

    [$relative, $path] = terminalTarget($settings, $cwd, 'ls', $arguments[0] ?? '.');

    if (!is_dir($path)) {
        return basename($relative);
    }

    return implode("\n", array_map(fn (array $entry): string => $entry['name'] . ($entry['folder'] ? '/' : ''), listDirectory($settings, $relative)));
}


/**
 * Concatenates editable files.
 *
 * @param list<string> $arguments
 */
function terminalCat(array $settings, string $cwd, array $arguments): string
{
    if ($arguments === []) {
        throw new RuntimeException(t('usage', ['usage' => 'cat file...']));
    }

    $output = '';

    foreach ($arguments as $argument) {
        try {
            $output .= decodeContent(readEditableFile($settings, terminalPath($cwd, $argument))[1])[0];
        } catch (RuntimeException $exception) {
            throw new RuntimeException("cat: {$argument}: {$exception->getMessage()}");
        }

        if (strlen($output) > PHEDITOR_TERMINAL_OUTPUT_BYTES) {
            break;
        }
    }

    return $output;
}
/**
 * Runs a configured command in the root folder without a shell, limited in time and output size.
 *
 * @param list<string> $tokens
 */
function runExternalCommand(array $settings, array $tokens): string
{
    if (!in_array($tokens, $settings['commands'], true)) {
        throw new RuntimeException(t('command_not_allowed', ['command' => $tokens[0]]));
    }

    if (!function_exists('proc_open')) {
        throw new RuntimeException(t('proc_open_disabled'));
    }

    $buffer = tmpfile();

    if ($buffer === false) {
        throw new RuntimeException(t('temp_failed'));
    }

    $environment = [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: sys_get_temp_dir(),
        'LANG' => 'C.UTF-8',
    ];
    if (PHP_OS_FAMILY === 'Windows') {
        foreach (['SystemRoot', 'SystemDrive', 'ComSpec', 'PATHEXT', 'TEMP', 'TMP', 'USERPROFILE'] as $name) {
            $value = getenv($name);

            if ($value !== false) {
                $environment[$name] = $value;
            }
        }
    }
    $process = @proc_open($tokens, [0 => ['pipe', 'r'], 1 => $buffer, 2 => $buffer], $pipes, $settings['root'], $environment);


    if (!is_resource($process)) {
        throw new RuntimeException(t('run_failed', ['command' => $tokens[0]]));
    }

    fclose($pipes[0]);

    $deadline = microtime(true) + PHEDITOR_TERMINAL_TIMEOUT;
    $stopped = false;

    while (($status = proc_get_status($process))['running']) {
        if (microtime(true) > $deadline || fstat($buffer)['size'] > PHEDITOR_TERMINAL_OUTPUT_BYTES) {
            proc_terminate($process, 9);
            $stopped = true;
            break;
        }

        usleep(20000);
    }

    proc_close($process);
    rewind($buffer);

    $output = (string) stream_get_contents($buffer, PHEDITOR_TERMINAL_OUTPUT_BYTES + 1);
    fclose($buffer);

    $output = limitOutput((string) preg_replace('/\e\[[\d;?]*[A-Za-z]/', '', $output));

    if ($stopped) {
        return ltrim("{$output}\n" . t('command_stopped'));
    }

    return $status['exitcode'] === 0 ? $output : ltrim("{$output}\n" . t('exit_code', ['code' => $status['exitcode']]));

}

/**
 * Runs one terminal command and returns its output and the current folder.
 *
 * @return array{output: string, cwd: string}
 */
function runTerminal(array $settings, array $input): array
{
    requirePermission($settings, 'terminal');

    $line = is_string($input['command'] ?? null) ? trim($input['command']) : '';
    $cwd = is_string($input['cwd'] ?? null) ? $input['cwd'] : '';
    $directory = resolvePath($settings, $cwd);

    if ($directory === null || !is_dir($directory)) {
        $cwd = '';
    }

    $tokens = tokenizeCommand($line);

    if ($tokens === []) {
        return ['output' => '', 'cwd' => $cwd];
    }

    if (function_exists('set_time_limit')) {
        set_time_limit(30);
    }

    $command = $tokens[0];
    $arguments = array_slice($tokens, 1);


    if ($command === 'cd') {
        [$relative, $path] = terminalTarget($settings, $cwd, 'cd', $arguments[0] ?? '/');

        if (!is_dir($path)) {
            throw new RuntimeException(t('term_not_folder', ['argument' => $arguments[0]]));
        }

        return ['output' => '', 'cwd' => $relative];
    }

    $output = match ($command) {
        'help' => terminalHelp($settings),
        'pwd' => "/{$cwd}",
        'ls' => terminalList($settings, $cwd, $arguments),

        'cat' => terminalCat($settings, $cwd, $arguments),
        default => null,
    };

    return [
        'output' => $output === null ? runExternalCommand($settings, $tokens) : limitOutput($output),
        'cwd' => $cwd,
    ];
}