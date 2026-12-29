<?php

/**
 * Test bootstrap: stubs what the CMS would define at boot instead of booting it. The database is in-memory SQLite
 * built by aFina's and this package's real migrations.
 */

require __DIR__ . '/autoload.php';

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/afsub-tests-' . getmypid();
@mkdir($root . '/core/custom', 0775, true);
@mkdir($root . '/storage', 0775, true);

define('AFSUB_TEST_ROOT', $root);
define('EVO_BASE_PATH', $root . '/');
define('EVO_CORE_PATH', $root . '/core/');
define('EVO_STORAGE_PATH', $root . '/storage');

define('IN_MANAGER_MODE', false);
define('IN_INSTALL_MODE', false);
define('EVO_API_MODE', false);

/** Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam). */
final class AfsubTestCore
{
    public static ?AfsubTestCore $instance = null;

    public static array $config = [];

    public static int $loginUserId = 0;

    /** @var list<string> */
    public static array $permissions = [];

    /** @var list<array<string, mixed>> what sendmail() was given, and whether the Event Log would get it */
    public static array $mails = [];

    public static bool $mailResult = true;

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function getConfig(string $key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    public function sendmail($params = [], $msg = '', $files = []): bool
    {
        self::$mails[] = $params + ['logged' => \Elcreator\aFinaSubscriptions\Mail\EvoMailLogGuard::logging()];

        return self::$mailResult;
    }

    public function getLocale(): string
    {
        return self::$config['locale'] ?? 'en';
    }

    public function getLoginUserID(string $context = ''): int
    {
        return self::$loginUserId;
    }

    public function hasPermission($pm, $context = ''): int
    {
        return (int) in_array($pm, self::$permissions, true);
    }
}

define('EVO_CLASS', AfsubTestCore::class);

if (!function_exists('__')) {
    function __($key = null, $replace = [], $locale = null)
    {
        return (string) $key;
    }
}

// Loaded from here rather than a `Pest.php`: Pest's root is the borrowed core, which would never discover one here.
require __DIR__ . '/helpers.php';

register_shutdown_function(static function () use ($root) {
    afsubRemoveTree($root);
});
