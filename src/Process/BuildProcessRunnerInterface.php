<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Process;

/**
 * Injectable cross-OS shell-free process runner contract for HermeticBuilder.
 */
interface BuildProcessRunnerInterface
{
    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function run(array $argv, string $cwd, array $env = []): array;
}
