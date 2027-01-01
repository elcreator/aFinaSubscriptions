<?php

/** Run by WithoutMcpTest in a process of its own: asks for the MCP tools on a site that has no eMCP. */
require dirname(__DIR__) . '/autoload.php';

// The borrowed core may have eMCP: its classes stay out of reach here.
$loaders = spl_autoload_functions();
array_map('spl_autoload_unregister', $loaders);
spl_autoload_register(static function (string $class) use ($loaders): void {
    foreach (str_starts_with($class, 'EvolutionCMS\\eMCP\\') ? [] : $loaders as $load) {
        $load($class);
    }
});

$app = new Illuminate\Container\Container();
$app->instance('config', new Illuminate\Config\Repository());

echo Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider::registerMcpTools($app) ? 'tools' : 'no tools';
