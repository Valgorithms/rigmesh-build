<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Key;

use InvalidArgumentException;
use RuntimeException;

/**
 * Deterministic canonical SHA-256 content-addressed cache key builder (`rigmesh.build.key.v1`).
 */
final class BuildKey
{
    public const string SCHEMA = 'rigmesh.build.key.v1';

    private const string HEX64_PATTERN = '/^[a-f0-9]{64}$/D';

    /**
     * @param array<string, string> $inputDigests Map of logical input name => 64-hex SHA-256 digest
     * @param list<string> $buildFlags Ordered compiler/exporter flags
     */
    public static function compute(
        string $toolchainId,
        string $toolchainVersion,
        string $target,
        string $sourceRevision,
        array $inputDigests = [],
        array $buildFlags = [],
        string $osEnv = 'unknown',
        string $arch = 'unknown',
    ): string {
        $tcId = strtolower(trim($toolchainId));
        $tcVer = trim($toolchainVersion);
        $tgt = str_replace('\\', '/', trim($target));
        $rev = strtolower(trim($sourceRevision));
        $os = strtolower(trim($osEnv));
        $ar = strtolower(trim($arch));

        if ($tcId === '' || $tcVer === '' || $tgt === '' || $rev === '') {
            throw new InvalidArgumentException('toolchainId, toolchainVersion, target, and sourceRevision are required.');
        }

        $normalizedInputs = [];
        foreach ($inputDigests as $name => $digest) {
            if (!is_string($name) || trim($name) === '' || str_contains($name, "\0")) {
                throw new InvalidArgumentException('Input digest keys must be non-empty strings without NUL bytes.');
            }
            $hex = strtolower(trim($digest));
            if (preg_match(self::HEX64_PATTERN, $hex) !== 1) {
                throw new InvalidArgumentException("Input digest for '{$name}' must be a 64-character hex SHA-256 digest.");
            }
            $normalizedInputs[str_replace('\\', '/', trim($name))] = $hex;
        }
        ksort($normalizedInputs, SORT_STRING);

        $normalizedFlags = [];
        foreach ($buildFlags as $flag) {
            if (str_contains($flag, "\0")) {
                throw new InvalidArgumentException('Build flags must not contain NUL bytes.');
            }
            $normalizedFlags[] = trim($flag);
        }

        $material = json_encode([
            'schema' => self::SCHEMA,
            'toolchain_id' => $tcId,
            'toolchain_version' => $tcVer,
            'target' => $tgt,
            'source_revision' => $rev,
            'os_env' => $os,
            'arch' => $ar,
            'inputs' => $normalizedInputs,
            'flags' => $normalizedFlags,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash('sha256', $material);
    }

    /**
     * Compute SHA-256 digests for a map of logical names to concrete files (refusing symlinks).
     *
     * @param array<string, string> $namedPaths
     * @return array<string, string>
     */
    public static function hashFiles(array $namedPaths): array
    {
        $digests = [];
        foreach ($namedPaths as $name => $path) {
            if (!is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException('Input file key must be a non-empty string.');
            }
            if (is_link($path) || !is_file($path)) {
                throw new RuntimeException("Input file for '{$name}' does not exist or is a symlink.");
            }
            $sha = hash_file('sha256', $path);
            if ($sha === false) {
                throw new RuntimeException("Unable to hash input file for '{$name}'.");
            }
            $digests[str_replace('\\', '/', trim($name))] = strtolower($sha);
        }
        ksort($digests, SORT_STRING);

        return $digests;
    }

    public static function isValidKey(string $key): bool
    {
        return preg_match(self::HEX64_PATTERN, $key) === 1;
    }
}
