<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Policy;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Storage\PathConfinement;

/**
 * Default-closed security and resource policy for hermetic build orchestration and caching.
 */
final readonly class BuildPolicy
{
    /**
     * @param list<string> $allowedToolchains Empty means all registered toolchains are permitted
     */
    public function __construct(
        public ?string $workspaceRootDir = null,
        public ?string $cacheRootDir = null,
        public bool $allowRemoteBuild = false,
        public bool $allowNetworkDuringBuild = false,
        public array $allowedToolchains = [],
        public int $maxArtifactBytes = 536_870_912,
        public int $maxArtifactCount = 64,
        public int $maxTimeoutSeconds = 900,
        public bool $verifyCachedDigestsOnRead = true,
    ) {
        if ($this->workspaceRootDir !== null) {
            if ($this->workspaceRootDir === '' || str_contains($this->workspaceRootDir, "\0")) {
                throw new InvalidArgumentException('workspaceRootDir must be null or a non-empty path without NUL bytes.');
            }
            if (is_link($this->workspaceRootDir)) {
                throw new RuntimeException('Refusing symlinked build workspace root directory.');
            }
        }
        if ($this->cacheRootDir !== null) {
            if ($this->cacheRootDir === '' || str_contains($this->cacheRootDir, "\0")) {
                throw new InvalidArgumentException('cacheRootDir must be null or a non-empty path without NUL bytes.');
            }
            if (is_link($this->cacheRootDir)) {
                throw new RuntimeException('Refusing symlinked build cache root directory.');
            }
        }
        if ($this->maxArtifactBytes < 1) {
            throw new InvalidArgumentException('maxArtifactBytes must be >= 1.');
        }
        if ($this->maxArtifactCount < 1) {
            throw new InvalidArgumentException('maxArtifactCount must be >= 1.');
        }
        if ($this->maxTimeoutSeconds < 1 || $this->maxTimeoutSeconds > 86_400) {
            throw new InvalidArgumentException('maxTimeoutSeconds must be between 1 and 86400.');
        }
    }

    public static function default(): self
    {
        return new self();
    }

    /**
     * @param list<string> $allowedToolchains
     */
    public static function jailed(
        string $workspaceRootDir,
        string $cacheRootDir,
        array $allowedToolchains = [],
    ): self {
        return new self(
            workspaceRootDir: $workspaceRootDir,
            cacheRootDir: $cacheRootDir,
            allowedToolchains: $allowedToolchains,
        );
    }

    public function resolveWorkspaceDir(string $path): string
    {
        if ($this->workspaceRootDir !== null) {
            $resolved = PathConfinement::resolveWithinRoot($this->workspaceRootDir, $path, true);
            if (!is_dir($resolved)) {
                throw new RuntimeException('Build workspace path is not a directory.');
            }

            return $resolved;
        }

        if ($path === '' || trim($path) === '') {
            throw new InvalidArgumentException('Workspace path must not be empty.');
        }
        if (str_contains($path, "\0") || preg_match('/[\x01-\x1F\x7F]/', $path) === 1) {
            throw new InvalidArgumentException('Workspace path contains disallowed control characters.');
        }
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '..') {
                throw new InvalidArgumentException('Workspace path must not contain parent traversal segments (..).');
            }
        }
        if (is_link($path) || !is_dir($path)) {
            throw new RuntimeException('Build workspace directory does not exist or is a symlink.');
        }

        return realpath($path) ?: $path;
    }

    public function resolveWorkspaceFile(string $workspaceDir, string $relativePath, bool $mustExist = true): string
    {
        return PathConfinement::resolveWithinRoot($workspaceDir, $relativePath, $mustExist);
    }

    public function assertToolchainAllowed(string $toolchainId): void
    {
        $id = strtolower(trim($toolchainId));
        if ($this->allowedToolchains !== [] && !in_array($id, array_map('strtolower', $this->allowedToolchains), true)) {
            throw new RuntimeException("Build toolchain '{$toolchainId}' is not allowlisted by BuildPolicy.");
        }
    }

    public function assertArtifactBytesAllowed(int $bytes): void
    {
        if ($bytes < 0 || $bytes > $this->maxArtifactBytes) {
            throw new RuntimeException("Artifact size ({$bytes} bytes) exceeds policy limit ({$this->maxArtifactBytes} bytes).");
        }
    }

    public function assertArtifactCountAllowed(int $count): void
    {
        if ($count < 0 || $count > $this->maxArtifactCount) {
            throw new RuntimeException("Artifact count ({$count}) exceeds policy limit ({$this->maxArtifactCount}).");
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toSanitizedArray(): array
    {
        return [
            'jailed_workspace' => $this->workspaceRootDir !== null,
            'workspace_root_dir' => $this->workspaceRootDir !== null ? PrivacySanitizer::REDACTED : null,
            'cache_root_dir' => $this->cacheRootDir !== null ? PrivacySanitizer::REDACTED : null,
            'allow_remote_build' => $this->allowRemoteBuild,
            'allow_network_during_build' => $this->allowNetworkDuringBuild,
            'allowed_toolchains' => $this->allowedToolchains,
            'max_artifact_bytes' => $this->maxArtifactBytes,
            'max_artifact_count' => $this->maxArtifactCount,
            'max_timeout_seconds' => $this->maxTimeoutSeconds,
            'verify_cached_digests_on_read' => $this->verifyCachedDigestsOnRead,
        ];
    }
}
