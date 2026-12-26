<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

final class BuildPolicyTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $this->tempDirs = [];
    }

    public function testJailedPolicyEnforcesWorkspaceConfinementAndRedactsRoots(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-bld-pol-' . bin2hex(random_bytes(5));
        $ws = $root . DIRECTORY_SEPARATOR . 'proj';
        $cache = $root . DIRECTORY_SEPARATOR . 'cache';
        mkdir($ws, 0700, true);
        mkdir($cache, 0700, true);
        $this->tempDirs = [$ws, $cache, $root];

        $policy = BuildPolicy::jailed($root, $cache, ['cmake', 'generic']);
        self::assertSame(realpath($ws), $policy->resolveWorkspaceDir('proj'));

        $sanitized = $policy->toSanitizedArray();
        self::assertTrue($sanitized['jailed_workspace']);
        self::assertSame(PrivacySanitizer::REDACTED, $sanitized['workspace_root_dir']);
        self::assertSame(PrivacySanitizer::REDACTED, $sanitized['cache_root_dir']);

        $this->expectException(InvalidArgumentException::class);
        $policy->resolveWorkspaceDir('../outside');
    }

    public function testToolchainAndArtifactCaps(): void
    {
        $policy = new BuildPolicy(
            allowedToolchains: ['cmake'],
            maxArtifactBytes: 1024,
            maxArtifactCount: 2,
        );
        $policy->assertToolchainAllowed('cmake');
        $policy->assertArtifactBytesAllowed(1024);
        $policy->assertArtifactCountAllowed(2);

        $this->expectException(RuntimeException::class);
        $policy->assertToolchainAllowed('godot');
    }
}
