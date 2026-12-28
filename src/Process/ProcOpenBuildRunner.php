<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Process;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Cross-OS shell-free build process runner using temp stdout/stderr files
 * to avoid blocking anonymous pipes on Windows.
 */
final class ProcOpenBuildRunner implements BuildProcessRunnerInterface
{
    public function run(array $argv, string $cwd, array $env = []): array
    {
        if ($argv === []) {
            throw new InvalidArgumentException('Build command argv must not be empty.');
        }
        foreach ($argv as $arg) {
            if (!is_string($arg) || $arg === '' || str_contains($arg, "\0")) {
                throw new InvalidArgumentException('Build command argv entries must be non-empty strings without NUL bytes.');
            }
        }

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-build-' . bin2hex(random_bytes(6));
        if (!@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
            throw new RuntimeException('Unable to create temporary build log directory.');
        }

        $outFile = $tmpDir . DIRECTORY_SEPARATOR . 'out.txt';
        $errFile = $tmpDir . DIRECTORY_SEPARATOR . 'err.txt';
        $mergedEnv = $env === [] ? null : array_merge($_ENV, getenv() ?: [], $env);

        try {
            $pipes = [];
            $spawnError = null;
            set_error_handler(static function (int $errno, string $errstr) use (&$spawnError): bool {
                $spawnError = $errstr;

                return true;
            });
            try {
                $proc = proc_open(
                    $argv,
                    [
                        0 => ['pipe', 'r'],
                        1 => ['file', $outFile, 'wb'],
                        2 => ['file', $errFile, 'wb'],
                    ],
                    $pipes,
                    $cwd,
                    $mergedEnv,
                    ['bypass_shell' => true],
                );
            } finally {
                restore_error_handler();
            }
            if (!is_resource($proc)) {
                $stderr = 'Failed to execute build command: ' . basename($argv[0]);
                if (is_string($spawnError) && trim($spawnError) !== '') {
                    $stderr .= ' (' . PrivacySanitizer::sanitizeString(trim($spawnError)) . ')';
                }

                return [
                    'exit_code' => -1,
                    'stdout' => '',
                    'stderr' => $stderr,
                ];
            }
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }

            $exitCode = proc_close($proc);
            $stdout = is_file($outFile) ? (string) file_get_contents($outFile) : '';
            $stderr = is_file($errFile) ? (string) file_get_contents($errFile) : '';

            return [
                'exit_code' => $exitCode,
                'stdout' => $stdout,
                'stderr' => $stderr,
            ];
        } finally {
            @unlink($outFile);
            @unlink($errFile);
            @rmdir($tmpDir);
        }
    }
}
