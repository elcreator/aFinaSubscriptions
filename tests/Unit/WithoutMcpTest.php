<?php

/** In a process of its own: the other tests load stubs of eMCP, and a class once declared stays. */
it('boots on a site without eMCP and offers no tools there', function () {
    $code = 'require ' . var_export(dirname(__DIR__) . '/autoload.php', true) . ';'
        . '$app = new Illuminate\Container\Container();'
        . '$app->instance("config", new Illuminate\Config\Repository());'
        . 'var_dump(interface_exists("EvolutionCMS\\eMCP\\Contracts\\ToolProvider"), '
        . 'Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider::registerMcpTools($app));';
    $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    expect(proc_close($process))->toBe(0, $output)
        ->and(preg_replace('/\s+/', ' ', trim($output)))->toBe('bool(false) bool(false)');
});
