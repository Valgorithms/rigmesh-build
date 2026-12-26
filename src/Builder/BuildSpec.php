<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder;

use InvalidArgumentException;

/**
 * Validated hermetic build specification (`rigmesh.build.spec.v1`).
 */
final readonly class BuildSpec
{
    public const string SCHEMA = 'rigmesh.build.spec.v1';

    /**
     * @param list<string> $command Shell-free executable and arguments
     * @param array<string, string> $expectedOutputs Map of logical artifact name => workspace-relative path
     * @param array<string, string> $inputFiles Map of logical input name => workspace-relative path hashed into BuildKey
     * @param list<string> $buildFlags Ordered logical flags hashed into BuildKey
     * @param array<string, string> $envOverrides
     */
    public function __construct(
        public string $toolchainId,
        public string $toolchainVersion,
        public string $target,
        public string $workspacePath,
        public string $sourceRevision,
        public array $command,
        public array $expectedOutputs,
        public array $inputFiles = [],
        public array $buildFlags = [],
        public array $envOverrides = [],
        public string $osEnv = 'unknown',
        public string $arch = 'unknown',
        public bool $cleanupOutputsAfterCache = false,
        public string $provenance = 'measured',
    ) {
        if (trim($this->toolchainId) === '' || trim($this->toolchainVersion) === '' || trim($this->target) === '') {
            throw new InvalidArgumentException('BuildSpec requires toolchainId, toolchainVersion, and target.');
        }
        if (trim($this->workspacePath) === '' || trim($this->sourceRevision) === '') {
            throw new InvalidArgumentException('BuildSpec requires workspacePath and sourceRevision.');
        }
        if ($this->command === []) {
            throw new InvalidArgumentException('BuildSpec command must not be empty.');
        }
        foreach ($this->command as $arg) {
            if (!is_string($arg) || $arg === '' || str_contains($arg, "\0")) {
                throw new InvalidArgumentException('BuildSpec command arguments must be non-empty strings without NUL bytes.');
            }
        }
        if ($this->expectedOutputs === []) {
            throw new InvalidArgumentException('BuildSpec requires at least one expected output.');
        }
        foreach ($this->expectedOutputs as $name => $relPath) {
            if (!is_string($name) || trim($name) === '' || !is_string($relPath) || trim($relPath) === '') {
                throw new InvalidArgumentException('BuildSpec expectedOutputs entries must have non-empty names and relative paths.');
            }
        }
        foreach ($this->inputFiles as $name => $relPath) {
            if (!is_string($name) || trim($name) === '' || !is_string($relPath) || trim($relPath) === '') {
                throw new InvalidArgumentException('BuildSpec inputFiles entries must have non-empty names and relative paths.');
            }
        }
        foreach ($this->envOverrides as $k => $v) {
            if (!is_string($k) || $k === '' || str_contains($k, '=') || str_contains($k, "\0") || !is_string($v) || str_contains($v, "\0")) {
                throw new InvalidArgumentException('Invalid BuildSpec envOverrides entry.');
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var list<string> $command */
        $command = isset($data['command']) && is_array($data['command']) ? array_values($data['command']) : [];
        /** @var array<string, string> $expectedOutputs */
        $expectedOutputs = isset($data['expected_outputs']) && is_array($data['expected_outputs']) ? $data['expected_outputs'] : [];
        /** @var array<string, string> $inputFiles */
        $inputFiles = isset($data['input_files']) && is_array($data['input_files']) ? $data['input_files'] : [];
        /** @var list<string> $buildFlags */
        $buildFlags = isset($data['build_flags']) && is_array($data['build_flags']) ? array_values($data['build_flags']) : [];
        /** @var array<string, string> $envOverrides */
        $envOverrides = isset($data['env_overrides']) && is_array($data['env_overrides']) ? $data['env_overrides'] : [];

        return new self(
            toolchainId: isset($data['toolchain_id']) && is_string($data['toolchain_id']) ? $data['toolchain_id'] : '',
            toolchainVersion: isset($data['toolchain_version']) && is_string($data['toolchain_version']) ? $data['toolchain_version'] : '',
            target: isset($data['target']) && is_string($data['target']) ? $data['target'] : '',
            workspacePath: isset($data['workspace_path']) && is_string($data['workspace_path']) ? $data['workspace_path'] : '',
            sourceRevision: isset($data['source_revision']) && is_string($data['source_revision']) ? $data['source_revision'] : '',
            command: $command,
            expectedOutputs: $expectedOutputs,
            inputFiles: $inputFiles,
            buildFlags: $buildFlags,
            envOverrides: $envOverrides,
            osEnv: isset($data['os_env']) && is_string($data['os_env']) ? $data['os_env'] : 'unknown',
            arch: isset($data['arch']) && is_string($data['arch']) ? $data['arch'] : 'unknown',
            cleanupOutputsAfterCache: (bool) ($data['cleanup_outputs_after_cache'] ?? false),
            provenance: isset($data['provenance']) && is_string($data['provenance']) ? $data['provenance'] : 'measured',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'toolchain_id' => $this->toolchainId,
            'toolchain_version' => $this->toolchainVersion,
            'target' => $this->target,
            'workspace_path' => $this->workspacePath,
            'source_revision' => $this->sourceRevision,
            'command' => $this->command,
            'expected_outputs' => $this->expectedOutputs,
            'input_files' => $this->inputFiles,
            'build_flags' => $this->buildFlags,
            'env_override_keys' => array_keys($this->envOverrides),
            'os_env' => $this->osEnv,
            'arch' => $this->arch,
            'cleanup_outputs_after_cache' => $this->cleanupOutputsAfterCache,
            'provenance' => $this->provenance,
        ];
    }
}
