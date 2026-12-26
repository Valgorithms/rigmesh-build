<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder\Adapter;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Build\Builder\BuildSpec;
use Valgorithms\Rigmesh\Build\Builder\BuildToolchainAdapterInterface;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

/**
 * Shell-free Godot headless export adapter.
 */
final class GodotExportAdapter implements BuildToolchainAdapterInterface
{
    public const string ID = 'godot';

    public function id(): string
    {
        return self::ID;
    }

    public function prepare(array $params, BuildPolicy $policy): BuildSpec
    {
        $policy->assertToolchainAllowed(self::ID);

        $godotBin = isset($params['godot_bin']) && is_string($params['godot_bin']) && $params['godot_bin'] !== '' ? $params['godot_bin'] : 'godot';
        $projectDir = isset($params['project_dir']) && is_string($params['project_dir']) && $params['project_dir'] !== '' ? $params['project_dir'] : '.';
        $preset = isset($params['preset']) && is_string($params['preset']) ? $params['preset'] : '';
        $outputPath = isset($params['output_path']) && is_string($params['output_path']) ? $params['output_path'] : '';
        $debug = (bool) ($params['debug'] ?? false);
        $version = isset($params['toolchain_version']) && is_string($params['toolchain_version']) ? $params['toolchain_version'] : 'unknown';
        $workspace = isset($params['workspace_path']) && is_string($params['workspace_path']) ? $params['workspace_path'] : '';
        $revision = isset($params['source_revision']) && is_string($params['source_revision']) ? $params['source_revision'] : '';

        if ($preset === '' || $outputPath === '' || $workspace === '' || $revision === '') {
            throw new InvalidArgumentException('godot adapter requires preset, output_path, workspace_path, and source_revision.');
        }

        $exportFlag = $debug ? '--export-debug' : '--export-release';
        $command = [$godotBin, '--headless', '--path', $projectDir, $exportFlag, $preset, $outputPath];

        /** @var array<string, string> $outputs */
        $outputs = isset($params['expected_outputs']) && is_array($params['expected_outputs']) && $params['expected_outputs'] !== []
            ? $params['expected_outputs']
            : ['export' => $outputPath];
        /** @var array<string, string> $inputs */
        $inputs = isset($params['input_files']) && is_array($params['input_files']) ? $params['input_files'] : [];

        return new BuildSpec(
            toolchainId: self::ID,
            toolchainVersion: $version,
            target: $preset,
            workspacePath: $workspace,
            sourceRevision: $revision,
            command: $command,
            expectedOutputs: $outputs,
            inputFiles: $inputs,
            buildFlags: [$exportFlag, "preset={$preset}"],
            osEnv: isset($params['os_env']) && is_string($params['os_env']) ? $params['os_env'] : 'unknown',
            arch: isset($params['arch']) && is_string($params['arch']) ? $params['arch'] : 'unknown',
        );
    }
}
