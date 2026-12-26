<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder;

use RuntimeException;
use Valgorithms\Rigmesh\Build\Cache\BuildArtifactCache;
use Valgorithms\Rigmesh\Build\Cache\BuildManifest;
use Valgorithms\Rigmesh\Build\Key\BuildKey;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;
use Valgorithms\Rigmesh\Build\Process\BuildProcessRunnerInterface;
use Valgorithms\Rigmesh\Build\Process\ProcOpenBuildRunner;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Content-addressed hermetic build orchestrator reusable across BYOND, Godot,
 * C/C++ native bridges, Vulkan ICD, and Android builds.
 */
final class HermeticBuilder
{
    private readonly BuildProcessRunnerInterface $runner;

    public function __construct(
        private readonly BuildArtifactCache $cache,
        ?BuildProcessRunnerInterface $runner = null,
    ) {
        $this->runner = $runner ?? new ProcOpenBuildRunner();
    }

    /**
     * Resolve workspace, hash declared inputs, and compute deterministic BuildKey.
     *
     * @return array{cache_key: string, workspace_dir: string, input_digests: array<string, string>}
     */
    public function computeKey(BuildSpec $spec, BuildPolicy $policy): array
    {
        $policy->assertToolchainAllowed($spec->toolchainId);
        $workspaceDir = $policy->resolveWorkspaceDir($spec->workspacePath);

        $inputPaths = [];
        foreach ($spec->inputFiles as $name => $relPath) {
            $inputPaths[$name] = $policy->resolveWorkspaceFile($workspaceDir, $relPath, true);
        }
        $inputDigests = BuildKey::hashFiles($inputPaths);

        $cacheKey = BuildKey::compute(
            toolchainId: $spec->toolchainId,
            toolchainVersion: $spec->toolchainVersion,
            target: $spec->target,
            sourceRevision: $spec->sourceRevision,
            inputDigests: $inputDigests,
            buildFlags: $spec->buildFlags,
            osEnv: $spec->osEnv,
            arch: $spec->arch,
        );

        return [
            'cache_key' => $cacheKey,
            'workspace_dir' => $workspaceDir,
            'input_digests' => $inputDigests,
        ];
    }

    public function build(BuildSpec $spec, BuildPolicy $policy): BuildResult
    {
        $policy->assertArtifactCountAllowed(count($spec->expectedOutputs));
        $keyInfo = $this->computeKey($spec, $policy);
        $cacheKey = $keyInfo['cache_key'];
        $workspaceDir = $keyInfo['workspace_dir'];

        $cached = $this->cache->lookup($cacheKey, $policy);
        if ($cached !== null) {
            return new BuildResult(
                cacheKey: $cacheKey,
                cacheHit: true,
                manifest: $cached,
                durationMs: 0.0,
                provenance: $cached->provenance,
            );
        }

        $cleanupPaths = [];
        $t0 = hrtime(true);

        try {
            $res = $this->runner->run($spec->command, $workspaceDir, $spec->envOverrides);
            $durationMs = (hrtime(true) - $t0) / 1_000_000.0;

            if (($res['exit_code'] ?? -1) !== 0) {
                $detail = PrivacySanitizer::sanitizeString(substr(trim(($res['stderr'] ?? '') . "\n" . ($res['stdout'] ?? '')), 0, 2000));
                throw new RuntimeException(
                    sprintf("Hermetic build '%s' (%s) failed (exit %d)%s", $spec->target, $spec->toolchainId, (int) ($res['exit_code'] ?? -1), $detail !== '' ? ": {$detail}" : '.'),
                );
            }

            $sources = [];
            foreach ($spec->expectedOutputs as $name => $relPath) {
                $resolved = $policy->resolveWorkspaceFile($workspaceDir, $relPath, true);
                if ($spec->cleanupOutputsAfterCache) {
                    $cleanupPaths[] = $resolved;
                }
                $sources[$name] = [
                    'relative_path' => $relPath,
                    'source_path' => $resolved,
                ];
            }

            $manifest = new BuildManifest(
                cacheKey: $cacheKey,
                toolchainId: $spec->toolchainId,
                toolchainVersion: $spec->toolchainVersion,
                target: $spec->target,
                sourceRevision: $spec->sourceRevision,
                osEnv: $spec->osEnv,
                artifacts: [],
                builtAtUnix: time(),
                durationMs: $durationMs,
                provenance: $spec->provenance,
                metadata: [
                    'arch' => $spec->arch,
                    'input_count' => count($keyInfo['input_digests']),
                    'flag_count' => count($spec->buildFlags),
                ],
            );

            $stored = $this->cache->store($manifest, $sources, $policy);

            return new BuildResult(
                cacheKey: $cacheKey,
                cacheHit: false,
                manifest: $stored,
                durationMs: $durationMs,
                stdoutExcerpt: PrivacySanitizer::sanitizeString(substr((string) ($res['stdout'] ?? ''), 0, 1000)),
                provenance: $spec->provenance,
            );
        } finally {
            foreach ($cleanupPaths as $path) {
                if (is_file($path) && !is_link($path)) {
                    @unlink($path);
                }
            }
        }
    }
}
