<?php

/** Static checks of the package sources: what they may touch, and what a published package must not carry. */

function afsubRelative(string $path): string
{
    return str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen(afsubPath()) + 1));
}

/** @return array<string, string> relative path => code */
function afsubSources(string $dir = 'src'): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afsubPath($dir), FilesystemIterator::SKIP_DOTS)) as $item) {
        if ($item->isFile() && $item->getExtension() === 'php') {
            $files[afsubRelative($item->getPathname())] = file_get_contents($item->getPathname());
        }
    }

    ksort($files);

    return $files;
}

it('writes only its own tables: kernel state is reached through the kernel API', function () {
    foreach (afsubSources() as $file => $code) {
        expect(preg_match('/[\'"]afina_[a-z_]+[\'"]/', $code))->toBe(0, "$file names a kernel table")
            ->and(preg_match('/DB::(table|statement|insert|update|delete|select|unprepared)\(\s*[\'"](?!afsub_)/', $code))->toBe(0, "$file reaches a foreign table");
    }

    foreach (['src/Members/Members.php', 'src/Periods/PeriodSettler.php', 'src/Subscriptions/SubscriptionStore.php', 'src/Withdrawal/Consents.php'] as $file) {
        preg_match_all("/const (?:TABLE|GRANTS) = '([a-z_]+)'/", afsubSources()[$file], $m);

        expect($m[1])->not->toBeEmpty();

        foreach ($m[1] as $table) {
            expect($table)->toStartWith('afsub_');
        }
    }
});

it('touches sCommerce only in its order writer, and never through its subscription mode', function () {
    foreach (afsubSources() as $file => $code) {
        if (!str_starts_with($file, 'src/SCommerce/')) {
            expect(preg_match('/Seiger|sOrder|[\'"]s_[a-z_]+[\'"]/', $code))->toBe(0, "$file touches sCommerce");
        }

        expect($code)->not->toContain('MODE_SUBSCRIPTION');
    }
});

it('takes no billing or legal time from the wall clock outside the clock', function () {
    foreach (afsubSources() as $file => $code) {
        if ($file === 'src/Support/SystemClock.php') {
            continue;
        }

        // Carbon::now() only stamps created_at/updated_at, the order history and an envelope's recorded_at (never before the fact);
        // billing and legal times come from the provider or Clock.
        expect(preg_match('/(?<![\w>:$])(time|date|microtime)\(|new \\\\?DateTime(Immutable)?\(\)|(?<!max\(\$occurredAt, |max\(\$at, )Timestamp::format\(Carbon::now\(\)\)/', $code))
            ->toBe(0, "$file reads the wall clock");
    }
});

it('hardcodes no level, VAT rate or provider', function () {
    foreach (afsubSources() as $file => $code) {
        expect(preg_match('/[\'"](silver|gold|platinum|premium|basic|pro)[\'"]/i', $code))->toBe(0, "$file names a level")
            ->and(preg_match('/\b(2300|0\.23|23\.0)\b/', $code))->toBe(0, "$file hardcodes a VAT rate")
            ->and(preg_match('/stripe|paypal|mollie|gopay/i', $code))->toBe(0, "$file names a provider");
    }
});

it('ships LF text files without local paths, addresses or keys', function () {
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afsubPath(), FilesystemIterator::SKIP_DOTS)) as $item) {
        $relative = afsubRelative($item->getPathname());

        if ($item->isFile() && !preg_match('#^(\.git|tmp|vendor)(/|$)#', $relative)) {
            $files[$relative] = file_get_contents($item->getPathname());
        }
    }

    expect($files)->toHaveKeys(['composer.json', 'config/aFinaSubscriptions.php', 'lang/en/global.php', 'README.md', 'CHANGELOG.md', 'LICENSE']);

    foreach ($files as $file => $text) {
        $own = $file === 'LICENSE' ? '' : $text;
        // The agent skill and its manifest name their author with the public contact address.
        $mail = str_starts_with($file, '.claude-plugin/') || str_starts_with($file, 'skills/') ? str_replace('mail@' . 'artur.work', '', $own) : $own;

        expect(str_contains($text, "\r"))->toBeFalse("$file has CR line endings")
            ->and(preg_match('#[A-Za-z]:[\\\\/](projects|Users|Programs)|/home/[a-z]|/Users/[A-Za-z]#', $own))->toBe(0, "$file carries a local path")
            ->and(preg_match('/[A-Za-z0-9._%+-]+@(?!example\.(com|test|org))[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $mail))->toBe(0, "$file carries an e-mail address")
            ->and(preg_match('/sk_(live|test)_[A-Za-z0-9]{8,}|whsec_[A-Za-z0-9]{16,}/', $text))->toBe(0, "$file carries a key");
    }
});

it('keeps the version in the provider, composer metadata and the change log in step', function () {
    $composer = json_decode(file_get_contents(afsubPath('composer.json')), true, 512, JSON_THROW_ON_ERROR);
    $provider = Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider::class;

    expect($composer['autoload']['psr-4'])->toBe(['Elcreator\\aFinaSubscriptions\\' => 'src/'])
        ->and($composer['extra']['laravel']['providers'])->toBe([$provider])
        ->and(file_get_contents(afsubPath('CHANGELOG.md')))->toContain('## ' . $provider::VERSION);
});

it('documents every legal basis it references, and references every entry it documents', function () {
    $doc = file_get_contents(afsubPath('docs/legal-basis.md'));
    preg_match_all('/^### (LB-[A-Z0-9-]+):/m', $doc, $entries);
    $code = implode(PHP_EOL, [...array_values(afsubSources()), file_get_contents(afsubPath('config/aFinaSubscriptions.php')),
        file_get_contents(afsubPath('lang/en/global.php')), file_get_contents(afsubPath('README.md')),
        ...array_map('file_get_contents', array_filter(glob(afsubPath('docs') . '/*.md') ?: [], fn ($f) => basename($f) !== 'legal-basis.md'))]);
    preg_match_all('/LB-[A-Z0-9]+(?:-[A-Z0-9]+)*/', $code, $used);
    $used = array_values(array_unique($used[0]));

    expect($entries[1])->toContain('LB-EU-CRD-9-1', 'LB-SK-CONSUMER-20-1', 'LB-EU-CRD-16-M', 'LB-SK-CONSUMER-19-1-M', 'LB-EU-CRD-14-3', 'LB-SK-CONSUMER-21-5',
        'LB-CJEU-C-565-22', 'LB-CJEU-C-641-19', 'LB-SK-CONSUMER-17-12-B', 'LB-SK-CIVIL-101', 'LB-SK-VAT-27-1')
        ->and(count($entries[1]))->toBe(count(array_unique($entries[1])))
        ->and(array_values(array_diff($used, $entries[1])))->toBe([])
        ->and(array_values(array_diff($entries[1], $used)))->toBe([]);

    foreach (preg_split('/^### /m', $doc) as $section) {
        if (str_starts_with($section, 'LB-')) {
            foreach (['**Status:**', '**Jurisdiction:**', '**Act:**', '**Checked:**', '**Source', '**Used in:**'] as $field) {
                expect($section)->toContain($field);
            }
        }
    }
});
