<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder\Adapter;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Build\Builder\BuildSpec;
use Valgorithms\Rigmesh\Build\Builder\BuildToolchainAdapterInterface;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

/**
 * Shell-free Composer + PHPUnit build/verification adapter producing cacheable
 * JUnit/report artifacts verified by BuildArtifactCache and SHA256SUMS.txt.
 */
final class ComposerPhpUnitAdapter implements BuildToolchainAdapterInterface
{
    public const string ID = 'composer-phpunit';

    public function id(): string
    {
        return self::ID;
    }

    public function prepare(array $params, BuildPolicy $policy): BuildSpec
    {
        $policy->assertToolchainAllowed(self::ID);

        $phpBin = isset($params['php_bin']) && is_string($params['php_bin']) && trim($params['php_bin']) !== ''
            ? $params['php_bin']
            : 'php';
        $phpunitBin = isset($params['phpunit_bin']) && is_string($params['phpunit_bin']) && trim($params['phpunit_bin']) !== ''
            ? $params['phpunit_bin']
            : 'vendor/phpunit/phpunit/phpunit';
        $phpunitConfig = isset($params['phpunit_config']) && is_string($params['phpunit_config']) && trim($params['phpunit_config']) !== ''
            ? $params['phpunit_config']
            : 'phpunit.xml.dist';
        $junitLog = isset($params['junit_log']) && is_string($params['junit_log']) && trim($params['junit_log']) !== ''
            ? $params['junit_log']
            : 'build/junit.xml';
        $testsuite = isset($params['testsuite']) && is_string($params['testsuite']) ? trim($params['testsuite']) : '';
        $filter = isset($params['filter']) && is_string($params['filter']) ? trim($params['filter']) : '';
        $version = isset($params['toolchain_version']) && is_string($params['toolchain_version']) && trim($params['toolchain_version']) !== ''
            ? $params['toolchain_version']
            : 'unknown';
        $workspace = isset($params['workspace_path']) && is_string($params['workspace_path']) ? $params['workspace_path'] : '';
        $revision = isset($params['source_revision']) && is_string($params['source_revision']) ? $params['source_revision'] : '';
        $target = isset($params['target']) && is_string($params['target']) && trim($params['target']) !== ''
            ? trim($params['target'])
            : ($testsuite !== '' ? "phpunit:{$testsuite}" : 'phpunit');

        if ($workspace === '' || $revision === '') {
            throw new InvalidArgumentException('composer-phpunit adapter requires workspace_path and source_revision.');
        }

        foreach (['phpunit_bin' => $phpunitBin, 'phpunit_config' => $phpunitConfig, 'junit_log' => $junitLog] as $label => $rel) {
            if (str_contains($rel, "\0") || str_contains(str_replace('\\', '/', $rel), '..')) {
                throw new InvalidArgumentException("Invalid {$label}: parent traversal and NUL bytes are disallowed.");
            }
        }

        $command = [$phpBin, $phpunitBin, '-c', $phpunitConfig, '--log-junit', $junitLog];
        $flags = ["config={$phpunitConfig}", "junit={$junitLog}"];

        if ($testsuite !== '') {
            if (str_contains($testsuite, "\0")) {
                throw new InvalidArgumentException('testsuite must not contain NUL bytes.');
            }
            $command[] = '--testsuite';
            $command[] = $testsuite;
            $flags[] = "testsuite={$testsuite}";
        }
        if ($filter !== '') {
            if (str_contains($filter, "\0")) {
                throw new InvalidArgumentException('filter must not contain NUL bytes.');
            }
            $command[] = '--filter';
            $command[] = $filter;
            $flags[] = "filter={$filter}";
        }

        if (isset($params['extra_args']) && is_array($params['extra_args'])) {
            foreach ($params['extra_args'] as $arg) {
                if (!is_string($arg) || $arg === '' || str_contains($arg, "\0")) {
                    throw new InvalidArgumentException('extra_args entries must be non-empty strings without NUL bytes.');
                }
                $command[] = $arg;
                $flags[] = "arg={$arg}";
            }
        }

        /** @var array<string, string> $outputs */
        $outputs = isset($params['expected_outputs']) && is_array($params['expected_outputs']) && $params['expected_outputs'] !== []
            ? $params['expected_outputs']
            : ['junit' => $junitLog];
        /** @var array<string, string> $inputs */
        $inputs = isset($params['input_files']) && is_array($params['input_files']) ? $params['input_files'] : [];
        /** @var array<string, string> $envOverrides */
        $envOverrides = isset($params['env_overrides']) && is_array($params['env_overrides']) ? $params['env_overrides'] : [];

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
