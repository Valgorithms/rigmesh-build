<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder;

use Valgorithms\Rigmesh\Build\Cache\BuildManifest;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Result of a HermeticBuilder invocation (`rigmesh.build.result.v1`).
 */
final readonly class BuildResult
{
    public const string SCHEMA = 'rigmesh.build.result.v1';

    public function __construct(
        public string $cacheKey,
        public bool $cacheHit,
        public BuildManifest $manifest,
        public float $durationMs = 0.0,
        public string $stdoutExcerpt = '',
        public string $provenance = 'measured',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toSanitizedArray(): array
    {
        return PrivacySanitizer::sanitizeArray([
            'schema' => self::SCHEMA,
            'cache_key' => $this->cacheKey,
            'cache_hit' => $this->cacheHit,
            'manifest' => $this->manifest->toArray(),
            'duration_ms' => round($this->durationMs, 3),
            'stdout_excerpt' => substr($this->stdoutExcerpt, 0, 1000),
            'provenance' => $this->provenance,
        ]);
    }
}
