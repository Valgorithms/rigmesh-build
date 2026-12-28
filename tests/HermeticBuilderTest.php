<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Build\Builder\BuildSpec;
use Valgorithms\Rigmesh\Build\Builder\HermeticBuilder;
use Valgorithms\Rigmesh\Build\Cache\BuildArtifactCache;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;
use Valgorithms\Rigmesh\Build\Process\BuildProcessRunnerInterface;
use Valgorithms\Rigmesh\Build\Process\ProcOpenBuildRunner;

final class HermeticBuilderTest extends TestCase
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

    public function testCacheMissBuildsOnceAndCacheHitSkipsRunnerAndCleansUp(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-bld-herm-' . bin2hex(random_bytes(5));
        $ws = $root . DIRECTORY_SEPARATOR . 'ws';
        $cacheDir = $root . DIRECTORY_SEPARATOR . 'cache';
        mkdir($ws, 0700, true);
        $this->tempDirs[] = $root;
        file_put_contents($ws . DIRECTORY_SEPARATOR . 'main.src', 'v1');

        $calls = 0;
        $fakeRunner = new class ($calls) implements BuildProcessRunnerInterface {
            public function __construct(public int &$calls)
            {
            }

            public function run(array $argv, string $cwd, array $env = []): array
            {
                $this->calls++;
                file_put_contents($cwd . DIRECTORY_SEPARATOR . 'out.bin', 'built-bytes');

                return ['exit_code' => 0, 'stdout' => 'ok', 'stderr' => ''];
            }
        };

        $cache = new BuildArtifactCache($cacheDir);
        $builder = new HermeticBuilder($cache, $fakeRunner);
        $policy = BuildPolicy::jailed($root, $cacheDir);

        $spec = new BuildSpec(
            toolchainId: 'generic',
            toolchainVersion: '1.0',
            target: 'app',
            workspacePath: 'ws',
            sourceRevision: 'deadbeef',
            command: ['fake-cc'],
            expectedOutputs: ['app' => 'out.bin'],
            inputFiles: ['src' => 'main.src'],
            cleanupOutputsAfterCache: true,
        );

        $first = $builder->build($spec, $policy);
        self::assertFalse($first->cacheHit);
        self::assertSame(1, $calls);
        self::assertFileDoesNotExist($ws . DIRECTORY_SEPARATOR . 'out.bin');
        self::assertFileExists($cache->artifactPath($first->cacheKey, 'out.bin'));

        $second = $builder->build($spec, $policy);
        self::assertTrue($second->cacheHit);
        self::assertSame($first->cacheKey, $second->cacheKey);
        self::assertSame(1, $calls);
    }

    public function testRealProcOpenBuildRunnerAndSanitizedFailure(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-bld-proc-' . bin2hex(random_bytes(5));
        $ws = $root . DIRECTORY_SEPARATOR . 'ws';
        $cacheDir = $root . DIRECTORY_SEPARATOR . 'cache';
        mkdir($ws, 0700, true);
        $this->tempDirs[] = $root;

        $builder = new HermeticBuilder(new BuildArtifactCache($cacheDir));
        $policy = BuildPolicy::jailed($root, $cacheDir);

        $okSpec = new BuildSpec(
            toolchainId: 'generic',
            toolchainVersion: PHP_VERSION,
            target: 'gen-artifact',
            workspacePath: 'ws',
            sourceRevision: 'rev1',
            command: [PHP_BINARY, '-r', 'file_put_contents("artifact.txt", "real-php-build"); echo "built";'],
            expectedOutputs: ['txt' => 'artifact.txt'],
        );

        $res = $builder->build($okSpec, $policy);
        self::assertFalse($res->cacheHit);
        self::assertSame('real-php-build', file_get_contents($ws . DIRECTORY_SEPARATOR . 'artifact.txt'));

        $failSpec = new BuildSpec(
            toolchainId: 'generic',
            toolchainVersion: PHP_VERSION,
            target: 'fail-artifact',
            workspacePath: 'ws',
            sourceRevision: 'rev2',
            command: [PHP_BINARY, '-r', 'fwrite(STDERR, "error connecting to 192.168.1.42"); exit(3);'],
            expectedOutputs: ['txt' => 'missing.txt'],
        );

        try {
            $builder->build($failSpec, $policy);
            self::fail('Expected build failure.');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString('192.168.1.42', $e->getMessage());
            self::assertStringContainsString('[REDACTED_IP]', $e->getMessage());
        }
    }

    public function testProcOpenBuildRunnerReportsSanitizedSpawnError(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-bld-spawn-' . bin2hex(random_bytes(5));
        mkdir($root, 0700, true);
        $this->tempDirs[] = $root;

        $runner = new ProcOpenBuildRunner();
        $missingBin = PHP_OS_FAMILY === 'Windows'
            ? 'C:\\Users\\alice\\nonexistent-rigmesh-dir\\missing-tool.exe'
            : '/home/alice/nonexistent-rigmesh-dir/missing-tool';
        $res = $runner->run([$missingBin], $root);

        self::assertSame(-1, $res['exit_code']);
        self::assertStringContainsString('Failed to execute build command: ' . basename($missingBin), $res['stderr']);
        self::assertStringNotContainsString('alice', $res['stderr']);
        self::assertMatchesRegularExpression('/\(.+\)/', $res['stderr']);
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
