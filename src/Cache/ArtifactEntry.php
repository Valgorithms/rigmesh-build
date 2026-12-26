<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Cache;

use InvalidArgumentException;

/**
 * Single cached build artifact metadata record.
 */
final readonly class ArtifactEntry
{
    public function __construct(
        public string $name,
        public string $relativePath,
        public string $sha256,
        public int $sizeBytes,
    ) {
        if (trim($this->name) === '' || str_contains($this->name, "\0")) {
            throw new InvalidArgumentException('Artifact name must be non-empty without NUL bytes.');
        }
        if (trim($this->relativePath) === '' || str_contains($this->relativePath, "\0")) {
            throw new InvalidArgumentException('Artifact relativePath must be non-empty without NUL bytes.');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $this->sha256) !== 1) {
            throw new InvalidArgumentException("Artifact '{$this->name}' sha256 must be 64 lowercase hex characters.");
        }
        if ($this->sizeBytes < 0) {
            throw new InvalidArgumentException("Artifact '{$this->name}' sizeBytes must be >= 0.");
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: isset($data['name']) && is_string($data['name']) ? $data['name'] : '',
            relativePath: isset($data['relative_path']) && is_string($data['relative_path']) ? $data['relative_path'] : '',
            sha256: isset($data['sha256']) && is_string($data['sha256']) ? strtolower($data['sha256']) : '',
            sizeBytes: isset($data['size_bytes']) ? (int) $data['size_bytes'] : 0,
        );
    }

    /**
     * @return array{name: string, relative_path: string, sha256: string, size_bytes: int}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'relative_path' => $this->relativePath,
            'sha256' => $this->sha256,
            'size_bytes' => $this->sizeBytes,
        ];
    }
}
