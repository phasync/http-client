<?php

namespace phasync\HttpClient\Tests\Support;

/**
 * Starts a local `php -S` server backed by {@see router.php} for the test
 * suite, so tests never depend on the internet.
 */
final class TestServer
{
    /** @var resource|null */
    private static $process;
    private static int $port = 0;
    /** @var resource|null the reaper, and its stdin: closed when this process exits */
    private static $reaper;
    /** @var resource|null */
    private static $reaperPipe;
    private static string $groups = '';

    public static function start(): void
    {
        if (null !== self::$process) {
            return;
        }

        self::$port = self::findFreePort();
        $router     = __DIR__ . '/router.php';
        // The server and its workers get a process group of their own (setsid), so stop() ends all
        // of them, and the reaper ends them when this process dies without stopping them.
        $setsid = \function_exists('posix_kill') && \is_executable('/usr/bin/setsid') ? ['/usr/bin/setsid'] : [];
        if ($setsid && null === self::$reaperPipe) {
            self::$groups = (string) \tempnam(\sys_get_temp_dir(), 'http-client-test-groups-');
            self::$reaper = \proc_open([...$setsid, \PHP_BINARY, __DIR__ . '/reaper.php', self::$groups], [0 => ['pipe', 'r']], $reaperPipes);
            if (\is_resource(self::$reaper)) {
                self::$reaperPipe = $reaperPipes[0];
            }
        }
        $cmd = [...$setsid, \PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:' . self::$port, $router];

        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        // PHP's built-in server handles one request at a time by default; spawn
        // worker processes so it can serve overlapping requests, which the
        // concurrency tests rely on.
        $env         = \array_merge(\getenv(), ['PHP_CLI_SERVER_WORKERS' => '8']);
        $process     = \proc_open($cmd, $descriptors, $pipes, null, $env);
        if (!\is_resource($process)) {
            throw new \RuntimeException('Failed to start the local test server');
        }
        self::$process = $process;
        if ($setsid) {
            \file_put_contents(self::$groups, \proc_get_status($process)['pid'] . "\n");
        }

        $deadline = \microtime(true) + 5;
        while (\microtime(true) < $deadline) {
            $fp = @\fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.2);
            if (false !== $fp) {
                \fclose($fp);

                return;
            }
            \usleep(20_000);
        }

        self::stop();
        throw new \RuntimeException('The local test server did not start in time');
    }

    public static function stop(): void
    {
        if (null !== self::$process) {
            $pid = \proc_get_status(self::$process)['pid'];
            if ('' !== self::$groups) {
                // the whole group: php -S hands requests to worker processes (PHP_CLI_SERVER_WORKERS)
                @\posix_kill(-$pid, \SIGKILL);
                \file_put_contents(self::$groups, '');
            } else {
                \proc_terminate(self::$process, 9);
            }
            \proc_close(self::$process);
            self::$process = null;
        }
    }

    public static function baseUrl(): string
    {
        return 'http://127.0.0.1:' . self::$port;
    }

    /**
     * A port on 127.0.0.1 that nothing is listening on, for
     * "connection refused" tests. Not perfectly race-free, but good enough
     * for a local, single-purpose test run.
     */
    public static function unusedPort(): int
    {
        return self::findFreePort();
    }

    private static function findFreePort(): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (false === $socket) {
            throw new \RuntimeException("Unable to find a free port: {$errstr}");
        }
        $name = \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, \strrpos($name, ':') + 1);
    }
}
