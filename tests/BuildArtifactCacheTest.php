<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Build\Cache\BuildArtifactCache;
use Valgorithms\Rigmesh\Build\Cache\BuildManifest;
use Valgorithms\Rigmesh\Build\Key\BuildKey;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

final class BuildArtifactCacheTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::rmDirRecursive($dir);
        }
        $this->tempDirs = [];
    }

    public function testStoreVerifyLookupTamperDetectionAndPrune(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-bld-cache-' . bin2hex(random_bytes(5));
        $cacheDir = $root . DIRECTORY_SEPARATOR . 'cache';
        $srcDir = $root . DIRECTORY_SEPARATOR . 'src';
        mkdir($srcDir, 0700, true);
        $this->tempDirs[] = $root;

        $artFile = $srcDir . DIRECTORY_SEPARATOR . 'app.bin';
        file_put_contents($artFile, 'hello-artifact');

        $cache = new BuildArtifactCache($cacheDir);
        $policy = BuildPolicy::default();

        $key1 = BuildKey::compute('generic', '1.0', 't1', 'rev1');
        $key2 = BuildKey::compute('generic', '1.0', 't2', 'rev2');

        $m1 = new BuildManifest($key1, 'generic', '1.0', 't1', 'rev1', 'windows', [], builtAtUnix: 100);
        $m2 = new BuildManifest($key2, 'generic', '1.0', 't2', 'rev2', 'windows', [], builtAtUnix: 200);

        $stored1 = $cache->store($m1, ['bin' => ['relative_path' => 'out/app.bin', 'source_path' => $artFile]], $policy);
        $cache->store($m2, ['bin' => ['relative_path' => 'out/app.bin', 'source_path' => $artFile]], $policy);

        self::assertCount(1, $stored1->artifacts);
        self::assertSame(hash('sha256', 'hello-artifact'), $stored1->artifacts[0]->sha256);

        $sumsFile = $cacheDir . DIRECTORY_SEPARATOR . $key1 . DIRECTORY_SEPARATOR . BuildArtifactCache::CHECKSUMS_FILE;
        self::assertFileExists($sumsFile);
        self::assertStringContainsString('artifacts/out/app.bin', (string) file_get_contents($sumsFile));

        self::assertNotNull($cache->lookup($key1, $policy));
        self::assertTrue($cache->verify($key1, $policy)['valid']);
        self::assertCount(2, $cache->listKeys());

        // Tamper with cached artifact.
        $cachedArt = $cache->artifactPath($key1, 'out/app.bin');
        file_put_contents($cachedArt, 'TAMPERED-BYTES');
        self::assertFalse($cache->verify($key1, $policy)['valid']);

        try {
            $cache->lookup($key1, $policy);
            self::fail('Expected integrity verification failure on tampered artifact.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('integrity', $e->getMessage());
        }

        // Prune oldest entry (key1, built_at=100).
        self::assertSame(1, $cache->prune(1));
        self::assertSame([$key2], $cache->listKeys());
    }

    private static function rmDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($p) && !is_link($p)) {
                self::rmDirRecursive($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }
}
