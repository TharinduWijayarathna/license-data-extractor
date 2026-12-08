<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Runs a local converter (textutil, LibreOffice, antiword, Ghostscript) with
 * an argument list, never through a shell, and returns what it printed.
 */
final class CommandRunner
{
    /** Where converters live when the web server's PATH is minimal */
    private const EXTRA_DIRS = ['/opt/homebrew/bin', '/usr/local/bin', '/usr/bin', '/bin'];

    /**
     * Absolute path of an executable, or null when it is not installed.
     */
    public static function find(string $binary): ?string
    {
        $path = getenv('PATH');
        $dirs = array_merge(is_string($path) ? explode(PATH_SEPARATOR, $path) : [], self::EXTRA_DIRS);
        foreach (array_unique($dirs) as $dir) {
            $candidate = rtrim($dir, '/') . '/' . $binary;
            if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Standard output of a successful run, or null when the command fails,
     * times out or processes cannot be started on this host.
     *
     * @param list<string> $command Executable path first, then its arguments
     */
    public static function run(array $command, int $timeout = 60): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }

        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $deadline = microtime(true) + $timeout;

        while (true) {
            $output .= (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $output .= (string) stream_get_contents($pipes[1]);
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                return null;
            }
            usleep(20000);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $status['exitcode'] === 0 ? $output : null;
    }
}
