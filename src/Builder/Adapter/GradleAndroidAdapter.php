<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder\Adapter;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Build\Builder\BuildSpec;
use Valgorithms\Rigmesh\Build\Builder\BuildToolchainAdapterInterface;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

/**
 * Shell-free Gradle Android build adapter (APK/AAB/unit-test builds) honoring
 * BuildPolicy::$allowNetworkDuringBuild (`--offline` enforced when network is disallowed)
 * and storing outputs in BuildArtifactCache with SHA256SUMS.txt verification.
 */
final class GradleAndroidAdapter implements BuildToolchainAdapterInterface
{
    public const string ID = 'gradle-android';

    private const string TASK_PATTERN = '/^:?[A-Za-z0-9:._-]{1,128}$/D';
    private const string MODULE_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    public function id(): string
    {
        return self::ID;
    }

    public function prepare(array $params, BuildPolicy $policy): BuildSpec
    {
        $policy->assertToolchainAllowed(self::ID);

        $gradleBin = isset($params['gradle_bin']) && is_string($params['gradle_bin']) && trim($params['gradle_bin']) !== ''
            ? $params['gradle_bin']
            : 'gradlew';
        $module = isset($params['module']) && is_string($params['module']) && trim($params['module']) !== ''
            ? trim($params['module'])
            : 'app';
        $task = isset($params['task']) && is_string($params['task']) && trim($params['task']) !== ''
            ? trim($params['task'])
            : 'assembleRelease';
        $variant = isset($params['variant']) && is_string($params['variant']) && trim($params['variant']) !== ''
            ? strtolower(trim($params['variant']))
            : (str_contains(strtolower($task), 'debug') ? 'debug' : 'release');
        $projectDir = isset($params['project_dir']) && is_string($params['project_dir']) ? trim($params['project_dir']) : '';
        $version = isset($params['toolchain_version']) && is_string($params['toolchain_version']) && trim($params['toolchain_version']) !== ''
            ? $params['toolchain_version']
            : 'unknown';
        $workspace = isset($params['workspace_path']) && is_string($params['workspace_path']) ? $params['workspace_path'] : '';
        $revision = isset($params['source_revision']) && is_string($params['source_revision']) ? $params['source_revision'] : '';

        if ($workspace === '' || $revision === '') {
            throw new InvalidArgumentException('gradle-android adapter requires workspace_path and source_revision.');
        }
        if (preg_match(self::MODULE_PATTERN, $module) !== 1) {
            throw new InvalidArgumentException("Invalid Gradle module name: '{$module}'.");
        }
        if (preg_match(self::TASK_PATTERN, $task) !== 1) {
            throw new InvalidArgumentException("Invalid Gradle task name: '{$task}'.");
        }
        if ($projectDir !== '' && (str_contains($projectDir, "\0") || str_contains(str_replace('\\', '/', $projectDir), '..'))) {
            throw new InvalidArgumentException('Invalid project_dir: parent traversal and NUL bytes are disallowed.');
        }

        $offline = array_key_exists('offline', $params)
            ? (bool) $params['offline']
            : !$policy->allowNetworkDuringBuild;
        if (!$offline && !$policy->allowNetworkDuringBuild) {
            throw new RuntimeException('gradle-android adapter cannot disable --offline when BuildPolicy disallows network during build.');
        }

        $noDaemon = isset($params['no_daemon']) ? (bool) $params['no_daemon'] : true;

        $qualifiedTask = str_contains($task, ':') ? $task : ":{$module}:{$task}";
        $command = [$gradleBin];
        $flags = ["module={$module}", "task={$qualifiedTask}", "variant={$variant}"];

        if ($projectDir !== '') {
            $command[] = '-p';
            $command[] = $projectDir;
            $flags[] = "project_dir={$projectDir}";
        }
        $command[] = $qualifiedTask;

        if ($noDaemon) {
            $command[] = '--no-daemon';
            $flags[] = 'no_daemon=true';
        }
        if ($offline) {
            $command[] = '--offline';
            $flags[] = 'offline=true';
        } else {
            $flags[] = 'offline=false';
        }

        if (isset($params['gradle_args']) && is_array($params['gradle_args'])) {
            foreach ($params['gradle_args'] as $arg) {
                if (!is_string($arg) || $arg === '' || str_contains($arg, "\0")) {
                    throw new InvalidArgumentException('gradle_args entries must be non-empty strings without NUL bytes.');
                }
                $command[] = $arg;
                $flags[] = "arg={$arg}";
            }
        }

        $defaultApk = isset($params['apk_path']) && is_string($params['apk_path']) && trim($params['apk_path']) !== ''
            ? $params['apk_path']
            : "{$module}/build/outputs/apk/{$variant}/{$module}-{$variant}.apk";
        if (str_contains($defaultApk, "\0") || str_contains(str_replace('\\', '/', $defaultApk), '..')) {
            throw new InvalidArgumentException('Invalid apk_path: parent traversal and NUL bytes are disallowed.');
        }

        /** @var array<string, string> $outputs */
        $outputs = isset($params['expected_outputs']) && is_array($params['expected_outputs']) && $params['expected_outputs'] !== []
            ? $params['expected_outputs']
            : ['apk' => $defaultApk];
        /** @var array<string, string> $inputs */
        $inputs = isset($params['input_files']) && is_array($params['input_files']) ? $params['input_files'] : [];
        /** @var array<string, string> $envOverrides */
        $envOverrides = isset($params['env_overrides']) && is_array($params['env_overrides']) ? $params['env_overrides'] : [];

        $target = isset($params['target']) && is_string($params['target']) && trim($params['target']) !== ''
            ? trim($params['target'])
            : ltrim($qualifiedTask, ':');

        return new BuildSpec(
            toolchainId: self::ID,
            toolchainVersion: $version,
            target: $target,
            workspacePath: $workspace,
            sourceRevision: $revision,
            command: $command,
            expectedOutputs: $outputs,
            inputFiles: $inputs,
            buildFlags: $flags,
            envOverrides: $envOverrides,
            osEnv: isset($params['os_env']) && is_string($params['os_env']) ? $params['os_env'] : 'unknown',
            arch: isset($params['arch']) && is_string($params['arch']) ? $params['arch'] : 'unknown',
            cleanupOutputsAfterCache: (bool) ($params['cleanup_outputs_after_cache'] ?? false),
            provenance: isset($params['provenance']) && is_string($params['provenance']) ? $params['provenance'] : 'measured',
        );
    }
}
