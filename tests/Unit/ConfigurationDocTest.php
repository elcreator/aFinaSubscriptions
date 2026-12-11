<?php

/** docs/configuration.md must name every config key and every environment variable the package reads. */

function afsubFlattenKeys(array $config, string $prefix = ''): array
{
    $keys = [];
    foreach ($config as $key => $value) {
        $path = $prefix . $key;
        if (is_array($value) && $value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            $keys = array_merge($keys, afsubFlattenKeys($value, $path . '.'));
        } else {
            $keys[] = $path;
        }
    }

    return $keys;
}

it('documents every key of config/aFinaSubscriptions.php in docs/configuration.md', function () {
    $root = dirname(__DIR__, 2);
    $doc = (string) file_get_contents($root . '/docs/configuration.md');
    $keys = afsubFlattenKeys(require $root . '/config/aFinaSubscriptions.php');

    expect($keys)->not->toBeEmpty();
    $missing = array_values(array_filter($keys, static fn (string $key) => !str_contains($doc, '`' . $key . '`')));
    expect($missing)->toBe([]);
});

it('documents every environment variable read in src in docs/configuration.md', function () {
    $root = dirname(__DIR__, 2);
    $doc = (string) file_get_contents($root . '/docs/configuration.md');
    $names = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        preg_match_all('/\b(?:getenv|env)\(\s*[\'"]([A-Za-z0-9_]+)[\'"]|\$_(?:ENV|SERVER)\[\s*[\'"]([A-Za-z0-9_]+)[\'"]/', (string) file_get_contents($file->getPathname()), $found);
        $names = array_merge($names, array_filter($found[1]), array_filter($found[2]));
    }

    $missing = array_values(array_filter(array_unique($names), static fn (string $name) => !str_contains($doc, '`' . $name . '`')));
    expect($missing)->toBe([]);
});
