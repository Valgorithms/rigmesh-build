<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder\Adapter;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Build\Builder\BuildSpec;
use Valgorithms\Rigmesh\Build\Builder\BuildToolchainAdapterInterface;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

/**
 * Shell-free CMake build adapter (e.g., native C/C++ bridges, Vulkan ICD proxy).
 */
final class CmakeToolchainAdapter implements BuildToolchainAdapterInterface
{
    public const string ID = 'cmake';

    public function id(): string
    {
        return self::ID;
    }

    public function prepare(array $params, BuildPolicy $policy): BuildSpec
    {
        $policy->assertToolchainAllowed(self::ID);

        $cmakeBin = isset($params['cmake_bin']) && is_string($params['cmake_bin']) && $params['cmake_bin'] !== '' ? $params['cmake_bin'] : 'cmake';
        $buildDir = isset($params['build_dir']) && is_string($params['build_dir']) && $params['build_dir'] !== '' ? $params['build_dir'] : 'build';
        $config = isset($params['config']) && is_string($params['config']) && $params['config'] !== '' ? $params['config'] : 'Release';
        $target = isset($params['target']) && is_string($params['target']) ? $params['target'] : '';
        $version = isset($params['toolchain_version']) && is_string($params['toolchain_version']) ? $params['toolchain_version'] : 'unknown';
        $workspace = isset($params['workspace_path']) && is_string($params['workspace_path']) ? $params['workspace_path'] : '';
        $revision = isset($params['source_revision']) && is_string($params['source_revision']) ? $params['source_revision'] : '';

        if ($target === '' || $workspace === '' || $revision === '') {
            throw new InvalidArgumentException('cmake adapter requires target, workspace_path, and source_revision.');
        }

        $command = [$cmakeBin, '--build', $buildDir, '--config', $config, '--target', $target];
        $flags = ["config={$config}", "build_dir={$buildDir}"];

        /** @var array<string, string> $outputs */
        $outputs = isset($params['expected_outputs']) && is_array($params['expected_outputs']) ? $params['expected_outputs'] : [];
        /** @var array<string, string> $inputs */
        $inputs = isset($params['input_files']) && is_array($params['input_files']) ? $params['input_files'] : [];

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
            osEnv: isset($params['os_env']) && is_string($params['os_env']) ? $params['os_env'] : 'unknown',
            arch: isset($params['arch']) && is_string($params['arch']) ? $params['arch'] : 'unknown',
        );
    }
}
