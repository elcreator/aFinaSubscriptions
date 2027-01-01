<?php

/** In a process of its own: the other tests load stubs of eMCP, and a class once declared stays. */
it('boots on a site without eMCP and offers no tools there', function () {
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/without_mcp.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    expect($output)->toBe('no tools')
        ->and(proc_close($process))->toBe(0);
});
