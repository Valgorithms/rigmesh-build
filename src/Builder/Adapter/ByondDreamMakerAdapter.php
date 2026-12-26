<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder\Adapter;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Build\Builder\BuildSpec;
use Valgorithms\Rigmesh\Build\Builder\BuildToolchainAdapterInterface;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

/**
 * Shell-free BYOND DreamMaker build adapter generalizing rigmesh-byond's HermeticBuilder.
 */
final class ByondDreamMakerAdapter implements BuildToolchainAdapterInterface
{
    public const string ID = 'byond';

    public function id(): string
    {
        return self::ID;
    }

    public function prepare(array $params, BuildPolicy $policy): BuildSpec
    {
        $policy->assertToolchainAllowed(self::ID);

        $dmBin = isset($params['dm_bin']) && is_string($params['dm_bin']) && $params['dm_bin'] !== '' ? $params['dm_bin'] : 'dm';
        $dmeFile = isset($params['dme_file']) && is_string($params['dme_file']) ? $params['dme_file'] : '';
        $version = isset($params['toolchain_version']) && is_string($params['toolchain_version']) ? $params['toolchain_version'] : 'unknown';
        $workspace = isset($params['workspace_path']) && is_string($params['workspace_path']) ? $params['workspace_path'] : '';
        $revision = isset($params['source_revision']) && is_string($params['source_revision']) ? $params['source_revision'] : '';

        if ($dmeFile === '' || $workspace === '' || $revision === '') {
            throw new InvalidArgumentException('byond adapter requires dme_file, workspace_path, and source_revision.');
        }

        $dmbDefault = preg_replace('/\.dme$/i', '.dmb', $dmeFile) ?? ($dmeFile . '.dmb');
        /** @var array<string, string> $outputs */
        $outputs = isset($params['expected_outputs']) && is_array($params['expected_outputs']) && $params['expected_outputs'] !== []
            ? $params['expected_outputs']
            : ['dmb' => $dmbDefault];
        /** @var array<string, string> $inputs */
        $inputs = isset($params['input_files']) && is_array($params['input_files']) ? $params['input_files'] : [];

        return new BuildSpec(
            toolchainId: self::ID,
            toolchainVersion: $version,
            target: $dmeFile,
            workspacePath: $workspace,
            sourceRevision: $revision,
            command: [$dmBin, '-max_errors', '0', $dmeFile],
            expectedOutputs: $outputs,
            inputFiles: $inputs,
            buildFlags: ['-max_errors', '0'],
            osEnv: isset($params['os_env']) && is_string($params['os_env']) ? $params['os_env'] : 'unknown',
            arch: isset($params['arch']) && is_string($params['arch']) ? $params['arch'] : 'unknown',
            cleanupOutputsAfterCache: (bool) ($params['cleanup_outputs_after_cache'] ?? false),
        );
    }
}
