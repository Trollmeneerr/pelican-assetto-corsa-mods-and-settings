<?php

namespace AcManager\Support;

final class Shell
{
    /** @return array{0:int,1:string} exit code and output (stdout, plus stderr unless $withStderr is false) */
    public static function run(array $argv, ?string $cwd = null, int $timeout = 3600, bool $withStderr = true): array
    {
        $proc = proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        if (! is_resource($proc)) {
            return [127, 'could not start ' . ($argv[0] ?? '?')];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = '';
        $deadline = microtime(true) + $timeout;
        while (true) {
            $status = proc_get_status($proc);
            foreach ([1, 2] as $i) {
                $chunk = stream_get_contents($pipes[$i]);
                if ($chunk !== false && $chunk !== '' && ($i === 1 || $withStderr)) {
                    $out .= $chunk;
                    if (strlen($out) > 200_000) {
                        $out = substr($out, -100_000);
                    }
                }
            }
            if (! $status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);

                return [124, $out . "\ntimed out"];
            }
            usleep(100_000);
        }
        $code = $status['exitcode'];
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closed = proc_close($proc);

        return [$code >= 0 ? $code : $closed, $out];
    }

    public static function which(string ...$names): ?string
    {
        foreach ($names as $name) {
            foreach (explode(':', getenv('PATH') ?: '/usr/bin:/bin:/usr/local/bin') as $dir) {
                $p = rtrim($dir, '/') . '/' . $name;
                if (is_file($p) && is_executable($p)) {
                    return $p;
                }
            }
        }

        return null;
    }
}
