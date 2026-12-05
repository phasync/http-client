<?php

use phasync\HttpClient\Tests\Support\TestServer;

// The test server and its workers end with the test process, also when it is killed (a server left
// running after a test run was found 45 minutes later)
test('the test server ends when the test process is killed', function () {
    $autoload = \var_export(\dirname(__DIR__) . '/vendor/autoload.php', true);
    $process  = \proc_open([\PHP_BINARY, '-r', "require $autoload; " . TestServer::class . "::start(); echo " . TestServer::class . "::baseUrl(), \"\\n\"; sleep(60);"], [1 => ['pipe', 'w']], $pipes);
    $url      = \trim((string) \fgets($pipes[1]));
    expect($url)->toStartWith('http://127.0.0.1:');
    $port     = (int) \substr($url, \strrpos($url, ':') + 1);
    \proc_terminate($process, 9);
    \proc_close($process);

    $deadline = \microtime(true) + 5;
    \set_error_handler(static fn () => true);   // the refused connection is the point
    do {
        $fp = \fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (false === $fp) {
            break;
        }
        \fclose($fp);
        \usleep(50_000);
    } while (\microtime(true) < $deadline);
    \restore_error_handler();
    expect($fp)->toBeFalse();
})->skip(!\function_exists('posix_kill') || !\is_executable('/usr/bin/setsid'), 'needs posix and setsid');
