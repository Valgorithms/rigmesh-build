<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use Valgorithms\Rigmesh\Build\Builder\HermeticBuilder;
use Valgorithms\Rigmesh\Build\Cache\BuildArtifactCache;
use Valgorithms\Rigmesh\Build\Job\BuildJobRunner;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;
use Valgorithms\Rigmesh\Jobs\JobDispatcher;
use Valgorithms\Rigmesh\Jobs\JobManager;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;

final class BuildJobRunnerTest extends TestCase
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

    public function testExecutesAllBuildWorkloads(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-bld-job-' . bin2hex(random_bytes(5));
        $ws = $root . DIRECTORY_SEPARATOR . 'ws';
        $cacheDir = $root . DIRECTORY_SEPARATOR . 'cache';
        mkdir($ws, 0700, true);
        $this->tempDirs[] = $root;

        $cache = new BuildArtifactCache($cacheDir);
        $policy = BuildPolicy::jailed($root, $cacheDir, ['generic']);
        $builder = new HermeticBuilder($cache);

        $loop = new StreamSelectLoop();
        $jobs = new JobManager();
        $registry = new RunnerRegistry();
        BuildJobRunner::registerAll($registry, $builder, $cache, $policy);

        $dispatcher = new JobDispatcher($jobs, $registry, $loop, localPeerId: 'local', maxConcurrency: 1);
        $dispatcher->start();

        $params = [
            'adapter' => 'generic',
            'toolchain_version' => PHP_VERSION,
            'target' => 'hello',
            'workspace_path' => 'ws',
            'source_revision' => 'rev1',
            'command' => [PHP_BINARY, '-r', 'file_put_contents("hello.txt", "hi");'],
            'expected_outputs' => ['hello' => 'hello.txt'],
        ];

        $jobs->submit('build.key', $params, jobId: 'b_key');
        $jobs->submit('build.run', $params, jobId: 'b_run1');
        $jobs->submit('build.run', $params, jobId: 'b_run2');
        $jobs->submit('build.cache.list', [], jobId: 'b_list');
        $jobs->submit('build.run', ['adapter' => 'godot', 'preset' => 'Linux', 'output_path' => 'x', 'workspace_path' => 'ws', 'source_revision' => 'r'], jobId: 'b_denied');

        self::drainJobs($loop, $jobs, ['b_key', 'b_run1', 'b_run2', 'b_list', 'b_denied']);

        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('b_key')['state'] ?? null);
        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('b_run1')['state'] ?? null);
        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('b_run2')['state'] ?? null);
        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('b_list')['state'] ?? null);
        self::assertSame(JobManager::STATE_FAILED, $jobs->status('b_denied')['state'] ?? null);

        $r1 = $jobs->artifacts('b_run1')['artifacts'][0] ?? [];
        $r2 = $jobs->artifacts('b_run2')['artifacts'][0] ?? [];
        self::assertFalse((bool) ($r1['cache_hit'] ?? true));
        self::assertTrue((bool) ($r2['cache_hit'] ?? false));

        $key = (string) ($r1['cache_key'] ?? '');
        $jobs->submit('build.cache.verify', ['cache_key' => $key], jobId: 'b_ver');
        $jobs->submit('build.cache.prune', ['max_entries' => 0], jobId: 'b_prune');
        self::drainJobs($loop, $jobs, ['b_ver', 'b_prune']);

        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('b_ver')['state'] ?? null);
        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('b_prune')['state'] ?? null);
        self::assertSame(1, $jobs->artifacts('b_prune')['artifacts'][0]['evicted_count'] ?? 0);
    }

    /**
     * @param list<string> $ids
     */
    private static function drainJobs(StreamSelectLoop $loop, JobManager $jobs, array $ids): void
    {
        $tick = 0;
        $timer = $loop->addPeriodicTimer(0.01, static function () use ($jobs, $ids, $loop, &$tick): void {
            $tick++;
            $done = true;
            foreach ($ids as $id) {
                $st = $jobs->status($id);
                if ($st === null || !JobManager::isTerminalState((string) $st['state'])) {
                    $done = false;
                    break;
                }
            }
            if ($done || $tick > 400) {
                $loop->stop();
            }
        });
        $loop->run();
        $loop->cancelTimer($timer);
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
