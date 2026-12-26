<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Cache;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Valgorithms\Rigmesh\Build\Key\BuildKey;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;
use Valgorithms\Rigmesh\Storage\PathConfinement;

/**
 * Content-addressed SHA-256 artifact cache storing artifacts alongside
 * `build-manifest.json` and `SHA256SUMS.txt`.
 */
final class BuildArtifactCache
{
    public const string MANIFEST_FILE = 'build-manifest.json';
    public const string CHECKSUMS_FILE = 'SHA256SUMS.txt';
    public const string ARTIFACTS_DIR = 'artifacts';

    private readonly string $cacheDir;

    public function __construct(string $cacheDir)
    {
        $trimmed = rtrim($cacheDir, '\\/');
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            throw new InvalidArgumentException('Cache directory must not be empty.');
        }
        if (is_link($trimmed)) {
            throw new RuntimeException('Refusing symlinked build cache directory.');
        }
        $this->cacheDir = $trimmed;
    }

    public function cacheDir(): string
    {
        return $this->cacheDir;
    }

    /**
     * Atomically store build artifacts, SHA256SUMS.txt, and build-manifest.json under `$manifest->cacheKey`.
     *
     * @param array<string, array{relative_path: string, source_path: string}> $artifactSources Map of logical artifact name => source file + cache relative path
     */
    public function store(BuildManifest $manifest, array $artifactSources, BuildPolicy $policy): BuildManifest
    {
        if (!BuildKey::isValidKey($manifest->cacheKey)) {
            throw new InvalidArgumentException('Invalid cache key.');
        }
        $policy->assertArtifactCountAllowed(count($artifactSources));

        $entryDir = $this->entryDir($manifest->cacheKey);
        if (is_link($entryDir)) {
            throw new RuntimeException('Refusing symlinked cache entry directory.');
        }
        if (!is_dir($entryDir) && !@mkdir($entryDir, 0700, true) && !is_dir($entryDir)) {
            throw new RuntimeException('Unable to create build cache entry directory.');
        }

        $entries = [];
        $checksumLines = [];
        $totalBytes = 0;

        ksort($artifactSources, SORT_STRING);
        foreach ($artifactSources as $name => $info) {
            $relPath = PathConfinement::normalizeVirtualPath($info['relative_path'], false);
            if ($relPath === '') {
                throw new InvalidArgumentException("Artifact '{$name}' requires a non-empty relative path.");
            }
            $sourcePath = $info['source_path'];
            if (is_link($sourcePath) || !is_file($sourcePath)) {
                throw new RuntimeException("Artifact source for '{$name}' does not exist or is a symlink.");
            }

            $size = filesize($sourcePath);
            if ($size === false) {
                throw new RuntimeException("Unable to stat artifact source for '{$name}'.");
            }
            $totalBytes += $size;
            $policy->assertArtifactBytesAllowed($totalBytes);

            $data = (string) file_get_contents($sourcePath);
            $sha = strtolower(hash('sha256', $data));

            $destPath = $entryDir . DIRECTORY_SEPARATOR . self::ARTIFACTS_DIR . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
            $destParent = dirname($destPath);
            if (!is_dir($destParent) && !@mkdir($destParent, 0700, true) && !is_dir($destParent)) {
                throw new RuntimeException("Unable to create cache artifact parent directory for '{$name}'.");
            }
            self::atomicWrite($destPath, $data);

            $entries[] = new ArtifactEntry($name, $relPath, $sha, $size);
            $checksumLines[] = "{$sha}  " . self::ARTIFACTS_DIR . "/{$relPath}";
        }

        $finalManifest = $manifest->withArtifacts($entries);
        $checksumContent = $checksumLines !== [] ? implode("\n", $checksumLines) . "\n" : '';

        self::atomicWrite($entryDir . DIRECTORY_SEPARATOR . self::CHECKSUMS_FILE, $checksumContent);
        self::atomicWrite(
            $entryDir . DIRECTORY_SEPARATOR . self::MANIFEST_FILE,
            json_encode($finalManifest->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        return $finalManifest;
    }

    /**
     * Verify cached manifest and every artifact's size and SHA-256 digest.
     *
     * @return array{valid: bool, cache_key: string, verified_count: int, errors: list<string>}
     */
    public function verify(string $cacheKey, BuildPolicy $policy): array
    {
        if (!BuildKey::isValidKey($cacheKey)) {
            return ['valid' => false, 'cache_key' => $cacheKey, 'verified_count' => 0, 'errors' => ['Invalid cache key format.']];
        }

        $entryDir = $this->entryDir($cacheKey);
        if (is_link($entryDir) || !is_dir($entryDir)) {
            return ['valid' => false, 'cache_key' => $cacheKey, 'verified_count' => 0, 'errors' => ['Cache entry not found.']];
        }

        $manifestPath = $entryDir . DIRECTORY_SEPARATOR . self::MANIFEST_FILE;
        if (is_link($manifestPath) || !is_file($manifestPath)) {
            return ['valid' => false, 'cache_key' => $cacheKey, 'verified_count' => 0, 'errors' => ['Cache manifest missing.']];
        }

        try {
            $manifest = $this->readManifestFile($manifestPath);
        } catch (RuntimeException $e) {
            return ['valid' => false, 'cache_key' => $cacheKey, 'verified_count' => 0, 'errors' => [$e->getMessage()]];
        }

        if ($manifest->cacheKey !== $cacheKey) {
            return ['valid' => false, 'cache_key' => $cacheKey, 'verified_count' => 0, 'errors' => ['Manifest cache key mismatch.']];
        }

        $errors = [];
        $verified = 0;
        $artifactsRoot = $entryDir . DIRECTORY_SEPARATOR . self::ARTIFACTS_DIR;

        foreach ($manifest->artifacts as $artifact) {
            try {
                $path = PathConfinement::resolveWithinRoot($artifactsRoot, $artifact->relativePath, true, false);
            } catch (RuntimeException|InvalidArgumentException $e) {
                $errors[] = "Artifact '{$artifact->name}': " . $e->getMessage();
                continue;
            }

            $size = filesize($path);
            if ($size !== $artifact->sizeBytes) {
                $errors[] = "Artifact '{$artifact->name}' size mismatch (expected {$artifact->sizeBytes}, got " . ($size === false ? 'error' : (string) $size) . ').';
                continue;
            }
            $policy->assertArtifactBytesAllowed($size);

            $actualSha = hash_file('sha256', $path);
            if ($actualSha === false || !hash_equals($artifact->sha256, strtolower($actualSha))) {
                $errors[] = "Artifact '{$artifact->name}' SHA-256 verification failed.";
                continue;
            }

            $verified++;
        }

        return [
            'valid' => $errors === [],
            'cache_key' => $cacheKey,
            'verified_count' => $verified,
            'errors' => $errors,
        ];
    }

    /**
     * Look up a cache entry by key. Throws if digest verification is enabled and fails.
     */
    public function lookup(string $cacheKey, BuildPolicy $policy): ?BuildManifest
    {
        if (!BuildKey::isValidKey($cacheKey)) {
            throw new InvalidArgumentException('Invalid cache key format.');
        }

        $entryDir = $this->entryDir($cacheKey);
        if (!is_dir($entryDir)) {
            return null;
        }
        if (is_link($entryDir)) {
            throw new RuntimeException('Refusing symlinked cache entry directory.');
        }

        $manifestPath = $entryDir . DIRECTORY_SEPARATOR . self::MANIFEST_FILE;
        if (!is_file($manifestPath)) {
            return null;
        }

        if ($policy->verifyCachedDigestsOnRead) {
            $check = $this->verify($cacheKey, $policy);
            if (!$check['valid']) {
                throw new RuntimeException("Cached build '{$cacheKey}' failed integrity verification: " . implode('; ', $check['errors']));
            }
        }

        return $this->readManifestFile($manifestPath);
    }

    public function artifactPath(string $cacheKey, string $relativePath): string
    {
        if (!BuildKey::isValidKey($cacheKey)) {
            throw new InvalidArgumentException('Invalid cache key format.');
        }
        $artifactsRoot = $this->entryDir($cacheKey) . DIRECTORY_SEPARATOR . self::ARTIFACTS_DIR;

        return PathConfinement::resolveWithinRoot($artifactsRoot, $relativePath, true, false);
    }

    /**
     * @return list<string>
     */
    public function listKeys(): array
    {
        if (!is_dir($this->cacheDir)) {
            return [];
        }
        $keys = [];
        $entries = @scandir($this->cacheDir);
        if ($entries === false) {
            return [];
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (BuildKey::isValidKey($name)) {
                $full = $this->cacheDir . DIRECTORY_SEPARATOR . $name;
                if (!is_link($full) && is_dir($full)) {
                    $keys[] = $name;
                }
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Evict oldest cache entries (by built_at_unix) until at most `$maxEntries` remain.
     *
     * @return int Number of evicted entries
     */
    public function prune(int $maxEntries): int
    {
        if ($maxEntries < 0) {
            throw new InvalidArgumentException('maxEntries must be >= 0.');
        }

        $keys = $this->listKeys();
        if (count($keys) <= $maxEntries) {
            return 0;
        }

        $ranked = [];
        foreach ($keys as $key) {
            $manifestPath = $this->entryDir($key) . DIRECTORY_SEPARATOR . self::MANIFEST_FILE;
            $builtAt = 0;
            if (is_file($manifestPath) && !is_link($manifestPath)) {
                try {
                    $builtAt = $this->readManifestFile($manifestPath)->builtAtUnix;
                } catch (RuntimeException) {
                    $builtAt = 0;
                }
            }
            $ranked[] = ['key' => $key, 'built_at' => $builtAt];
        }

        usort($ranked, static fn (array $a, array $b): int => ($a['built_at'] <=> $b['built_at']) ?: strcmp($a['key'], $b['key']));

        $toRemove = count($ranked) - $maxEntries;
        $removed = 0;
        for ($i = 0; $i < $toRemove; $i++) {
            $key = $ranked[$i]['key'];
            if (BuildKey::isValidKey($key)) {
                self::removeTree($this->entryDir($key));
                $removed++;
            }
        }

        return $removed;
    }

    private function entryDir(string $cacheKey): string
    {
        return $this->cacheDir . DIRECTORY_SEPARATOR . $cacheKey;
    }

    private function readManifestFile(string $manifestPath): BuildManifest
    {
        $raw = (string) file_get_contents($manifestPath);
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid build manifest JSON: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Build manifest JSON root must be an object.');
        }

        return BuildManifest::fromArray($decoded);
    }

    private static function atomicWrite(string $path, string $data): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (@file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write cache temp file.');
        }
        if (!@rename($tmp, $path)) {
            @unlink($path);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException('Unable to atomically move cache file into place.');
            }
        }
    }

    private static function removeTree(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $child = $dir . DIRECTORY_SEPARATOR . $item;
                if (is_dir($child) && !is_link($child)) {
                    self::removeTree($child);
                } else {
                    @unlink($child);
                }
            }
        }
        @rmdir($dir);
    }
}
