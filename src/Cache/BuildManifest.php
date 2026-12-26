<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Cache;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Build\Key\BuildKey;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Immutable manifest describing a cached hermetic build (`rigmesh.build.manifest.v1`).
 */
final readonly class BuildManifest
{
    public const string SCHEMA = 'rigmesh.build.manifest.v1';

    /**
     * @param list<ArtifactEntry> $artifacts
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $cacheKey,
        public string $toolchainId,
        public string $toolchainVersion,
        public string $target,
        public string $sourceRevision,
        public string $osEnv,
        public array $artifacts,
        public int $builtAtUnix,
        public float $durationMs = 0.0,
        public string $provenance = 'measured',
        public array $metadata = [],
    ) {
        if (!BuildKey::isValidKey($this->cacheKey)) {
            throw new InvalidArgumentException('BuildManifest cacheKey must be a 64-character lowercase hex SHA-256 digest.');
        }
        if (trim($this->toolchainId) === '' || trim($this->toolchainVersion) === '' || trim($this->target) === '') {
            throw new InvalidArgumentException('BuildManifest requires toolchainId, toolchainVersion, and target.');
        }
    }

    /**
     * @param list<ArtifactEntry> $artifacts
     */
    public function withArtifacts(array $artifacts): self
    {
        return new self(
            cacheKey: $this->cacheKey,
            toolchainId: $this->toolchainId,
            toolchainVersion: $this->toolchainVersion,
            target: $this->target,
            sourceRevision: $this->sourceRevision,
            osEnv: $this->osEnv,
            artifacts: $artifacts,
            builtAtUnix: $this->builtAtUnix,
            durationMs: $this->durationMs,
            provenance: $this->provenance,
            metadata: $this->metadata,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $artifacts = [];
        if (isset($data['artifacts']) && is_array($data['artifacts'])) {
            foreach ($data['artifacts'] as $entry) {
                if (is_array($entry)) {
                    $artifacts[] = ArtifactEntry::fromArray($entry);
                }
            }
        }

        /** @var array<string, mixed> $metadata */
        $metadata = isset($data['metadata']) && is_array($data['metadata']) ? $data['metadata'] : [];

        return new self(
            cacheKey: isset($data['cache_key']) && is_string($data['cache_key']) ? strtolower($data['cache_key']) : '',
            toolchainId: isset($data['toolchain_id']) && is_string($data['toolchain_id']) ? $data['toolchain_id'] : '',
            toolchainVersion: isset($data['toolchain_version']) && is_string($data['toolchain_version']) ? $data['toolchain_version'] : '',
            target: isset($data['target']) && is_string($data['target']) ? $data['target'] : '',
            sourceRevision: isset($data['source_revision']) && is_string($data['source_revision']) ? $data['source_revision'] : '',
            osEnv: isset($data['os_env']) && is_string($data['os_env']) ? $data['os_env'] : 'unknown',
            artifacts: $artifacts,
            builtAtUnix: isset($data['built_at_unix']) ? (int) $data['built_at_unix'] : 0,
            durationMs: isset($data['duration_ms']) ? (float) $data['duration_ms'] : 0.0,
            provenance: isset($data['provenance']) && is_string($data['provenance']) ? $data['provenance'] : 'measured',
            metadata: $metadata,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'cache_key' => $this->cacheKey,
            'toolchain_id' => $this->toolchainId,
            'toolchain_version' => $this->toolchainVersion,
            'target' => $this->target,
            'source_revision' => $this->sourceRevision,
            'os_env' => $this->osEnv,
            'artifacts' => array_map(static fn (ArtifactEntry $a): array => $a->toArray(), $this->artifacts),
            'built_at_unix' => $this->builtAtUnix,
            'duration_ms' => round($this->durationMs, 3),
            'provenance' => $this->provenance,
            'metadata' => $this->metadata,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toSanitizedArray(): array
    {
        return PrivacySanitizer::sanitizeArray($this->toArray());
    }
}
