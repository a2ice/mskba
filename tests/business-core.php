<?php

declare(strict_types=1);

// Opt-in candidate only. The existing full suite and CI remain unchanged.
$root = dirname(__DIR__);
chdir($root);
$manifest = json_decode(file_get_contents($root.'/docs/tasks/1350/business-core.json'), true, 512, JSON_THROW_ON_ERROR);
$mode = $argv[1] ?? '--list-tests';
if (! in_array($mode, ['--list-tests', '--php', '--js', '--all'], true)) {
    fwrite(STDERR, "Usage: php tests/business-core.php [--list-tests|--php|--js|--all]\n");
    exit(2);
}
$parts = [];
$js = [];
$seen = [];
foreach ($manifest['groups'] as $group) {
    foreach ($group['php'] as $entry) {
        $path = $entry['path'];
        if (! preg_match('~^tests/(?:Feature|Unit)/[A-Za-z0-9_/]+Test\.php$~D', $path) || ! is_file($path) || isset($seen[$path])) {
            throw new RuntimeException("Invalid, missing or duplicate test: ".$path);
        }
        $seen[$path] = true;
        $source = file_get_contents($path);
        if (! preg_match('/^namespace\s+([^;]+);/m', $source, $namespace)
            || ! preg_match('/^(?:final\s+|abstract\s+)?class\s+([A-Za-z_][A-Za-z0-9_]*)\b/m', $source, $class)) {
            throw new RuntimeException("Cannot resolve test class: ".$path);
        }
        $prefix = preg_quote(trim($namespace[1]).'\\'.$class[1].'::', '~');
        if ($entry['methods'] === null) {
            $parts[] = $prefix.'.+';
            continue;
        }
        $methods = [];
        foreach ($entry['methods'] as $method) {
            if (! preg_match('/^test_[A-Za-z0-9_]+$/D', $method)
                || ! preg_match('/\bfunction\s+'.preg_quote($method, '/').'\s*\(/', $source)) {
                throw new RuntimeException("Missing candidate method: ".$path.'::'.$method);
            }
            $methods[] = preg_quote($method, '~');
        }
        if ($methods === [] || count($methods) !== count(array_unique($methods))) {
            throw new RuntimeException("Empty or duplicate selectors: ".$path);
        }
        $parts[] = $prefix.'(?:'.implode('|', $methods).')(?: with data set .*)?';
    }
    foreach ($group['js'] as $path) {
        if (! preg_match('~^tests/JavaScript/[a-z0-9-]+\.test\.mjs$~D', $path) || ! is_file($path) || isset($seen[$path])) {
            throw new RuntimeException("Invalid, missing or duplicate JS test: ".$path);
        }
        $seen[$path] = true;
        $js[] = $path;
    }
}
$filter = '~^(?:'.implode('|', $parts).')$~';
if ($parts === [] || $js === [] || preg_match($filter, '') === false) {
    throw new RuntimeException('Candidate selectors are empty or invalid.');
}
$run = static function (array $command): int {
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start test runner.');
    }
    return proc_close($process);
};
if ($mode === '--list-tests' || $mode === '--php' || $mode === '--all') {
    $command = [PHP_BINARY, 'vendor/bin/phpunit', '--configuration', 'phpunit.xml', '--filter', $filter, '--fail-on-empty-test-suite'];
    if ($mode === '--list-tests') {
        $command[] = '--list-tests';
    }
    $status = $run($command);
    if ($status !== 0 || $mode !== '--all') {
        exit($status);
    }
}
exit($run(['node', '--test', ...$js]));
