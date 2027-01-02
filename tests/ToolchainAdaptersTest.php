<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use RuntimeException;
use Valgorithms\Rigmesh\Build\Builder\Adapter\ByondDreamMakerAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\CmakeToolchainAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\ComposerPhpUnitAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\GenericCommandAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\GodotExportAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\GradleAndroidAdapter;
use Valgorithms\Rigmesh\Build\Builder\HermeticBuilder;
use Valgorithms\Rigmesh\Build\Cache\BuildArtifactCache;
use Valgorithms\Rigmesh\Build\Job\BuildJobRunner;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;
use Valgorithms\Rigmesh\Build\Process\BuildProcessRunnerInterface;
use Valgorithms\Rigmesh\Jobs\JobDispatcher;
use Valgorithms\Rigmesh\Jobs\JobManager;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;

final class ToolchainAdaptersTest extends TestCase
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

    public function testBuildsShellFreeCommandsForAllAdapters(): void
    {
        $policy = BuildPolicy::default();

        $cmake = (new CmakeToolchainAdapter())->prepare([
            'target' => 'rigmesh_audio_engine',
            'workspace_path' => 'ws',
            'source_revision' => 'abc123',
            'config' => 'Release',
            'expected_outputs' => ['bin' => 'build/rigmesh_audio_engine'],
        ], $policy);
        self::assertSame(['cmake', '--build', 'build', '--config', 'Release', '--target', 'rigmesh_audio_engine'], $cmake->command);

        $godot = (new GodotExportAdapter())->prepare([
            'preset' => 'Linux',
            'output_path' => 'dist/game.x86_64',
            'workspace_path' => 'ws',
            'source_revision' => 'abc123',
        ], $policy);
        self::assertSame(['godot', '--headless', '--path', '.', '--export-release', 'Linux', 'dist/game.x86_64'], $godot->command);

        $byond = (new ByondDreamMakerAdapter())->prepare([
            'dme_file' => 'game.dme',
            'workspace_path' => 'ws',
            'source_revision' => 'abc123',
        ], $policy);
        self::assertSame(['dm', '-max_errors', '0', 'game.dme'], $byond->command);
        self::assertSame('game.dmb', $byond->expectedOutputs['dmb']);

        $generic = (new GenericCommandAdapter())->prepare([
            'target' => 'custom',
            'workspace_path' => 'ws',
            'source_revision' => 'abc123',
            'command' => ['php', '-v'],
            'expected_outputs' => ['out' => 'out.txt'],
        ], $policy);
        self::assertSame(['php', '-v'], $generic->command);

        $phpunit = (new ComposerPhpUnitAdapter())->prepare([
            'php_bin' => 'php',
            'testsuite' => 'offline',
            'filter' => 'BuildKeyTest',
            'extra_args' => ['--display-warnings'],
            'workspace_path' => 'ws',
            'source_revision' => 'abc123',
        ], $policy);
        self::assertSame(
            [
                'php',
                'vendor/phpunit/phpunit/phpunit',
                '-c',
                'phpunit.xml.dist',
                '--log-junit',
                'build/junit.xml',
                '--testsuite',
                'offline',
                '--filter',
                'BuildKeyTest',
                '--display-warnings',
            ],
            $phpunit->command,
        );
        self::assertSame('phpunit:offline', $phpunit->target);
        self::assertSame('build/junit.xml', $phpunit->expectedOutputs['junit']);

        $gradle = (new GradleAndroidAdapter())->prepare([
            'module' => 'app',
            'task' => 'assembleRelease',
            'project_dir' => 'android',
            'gradle_args' => ['--stacktrace'],
            'workspace_path' => 'ws',
            'source_revision' => 'abc123',
        ], $policy);
        self::assertSame(
            ['gradlew', '-p', 'android', ':app:assembleRelease', '--no-daemon', '--offline', '--stacktrace'],
            $gradle->command,
        );
        self::assertSame('app:assembleRelease', $gradle->target);
        self::assertSame('app/build/outputs/apk/release/app-release.apk', $gradle->expectedOutputs['apk']);
    }

    public function testGradleAdapterEnforcesNetworkPolicyAndValidation(): void
    {
        $closedPolicy = BuildPolicy::default();
        $openPolicy = new BuildPolicy(allowNetworkDuringBuild: true);
        $adapter = new GradleAndroidAdapter();

        $onlineSpec = $adapter->prepare([
            'task' => 'assembleDebug',
            'offline' => false,
            'workspace_path' => 'ws',
            'source_revision' => 'rev1',
        ], $openPolicy);
        self::assertNotContains('--offline', $onlineSpec->command);
        self::assertSame('app/build/outputs/apk/debug/app-debug.apk', $onlineSpec->expectedOutputs['apk']);

        $this->expectException(RuntimeException::class);
        $adapter->prepare([
            'task' => 'assembleDebug',
            'offline' => false,
            'workspace_path' => 'ws',
            'source_revision' => 'rev1',
        ], $closedPolicy);
    }

    public function testComposerPhpUnitAdapterRejectsTraversalAndUnlistedToolchain(): void
    {
        $adapter = new ComposerPhpUnitAdapter();
        $restricted = new BuildPolicy(allowedToolchains: ['cmake']);

        try {
            $adapter->prepare(['workspace_path' => 'ws', 'source_revision' => 'rev1'], $restricted);
            self::fail('Expected RuntimeException for disallowed toolchain.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('not allowlisted', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $adapter->prepare([
            'phpunit_config' => '../phpunit.xml.dist',
            'workspace_path' => 'ws',
            'source_revision' => 'rev1',
        ], BuildPolicy::default());
    }

    public function testComposerPhpUnitAndGradleAndroidIntegrateWithArtifactCacheSha256SumsAndJobRunner(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-bld-adp-' . bin2hex(random_bytes(5));
        $ws = $root . DIRECTORY_SEPARATOR . 'ws';
        $cacheDir = $root . DIRECTORY_SEPARATOR . 'cache';
        mkdir($ws, 0700, true);
        $this->tempDirs[] = $root;

        file_put_contents($ws . DIRECTORY_SEPARATOR . 'composer.json', '{"name":"demo/pkg"}');
        file_put_contents($ws . DIRECTORY_SEPARATOR . 'build.gradle.kts', 'android {}');

        $calls = 0;
        $fakeRunner = new class ($calls) implements BuildProcessRunnerInterface {
            public function __construct(public int &$calls)
            {
            }

            public function run(array $argv, string $cwd, array $env = []): array
            {
                $this->calls++;
                if (in_array('--log-junit', $argv, true)) {
                    $out = $cwd . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'junit.xml';
                    @mkdir(dirname($out), 0700, true);
                    file_put_contents($out, '<testsuites tests="4" failures="0"/>');
                } else {
                    $out = $cwd . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'outputs' . DIRECTORY_SEPARATOR . 'apk' . DIRECTORY_SEPARATOR . 'release' . DIRECTORY_SEPARATOR . 'app-release.apk';
                    @mkdir(dirname($out), 0700, true);
                    file_put_contents($out, 'PK-fake-android-apk-bytes');
                }

                return ['exit_code' => 0, 'stdout' => 'BUILD SUCCESSFUL', 'stderr' => ''];
            }
        };

        $cache = new BuildArtifactCache($cacheDir);
        $policy = BuildPolicy::jailed($root, $cacheDir, [ComposerPhpUnitAdapter::ID, GradleAndroidAdapter::ID]);
        $builder = new HermeticBuilder($cache, $fakeRunner);

        $loop = new StreamSelectLoop();
        $jobs = new JobManager();
        $registry = new RunnerRegistry();
        BuildJobRunner::registerAll($registry, $builder, $cache, $policy);

        $dispatcher = new JobDispatcher($jobs, $registry, $loop, localPeerId: 'local', maxConcurrency: 1);
        $dispatcher->start();

        $phpParams = [
            'adapter' => ComposerPhpUnitAdapter::ID,
            'toolchain_version' => '8.6.1',
            'testsuite' => 'offline',
            'workspace_path' => 'ws',
            'source_revision' => 'rev_php_1',
            'input_files' => ['composer' => 'composer.json'],
            'os_env' => 'windows',
            'arch' => 'x86_64',
        ];
        $gradleParams = [
            'adapter' => GradleAndroidAdapter::ID,
            'toolchain_version' => '8.10',
            'module' => 'app',
            'task' => 'assembleRelease',
            'workspace_path' => 'ws',
            'source_revision' => 'rev_apk_1',
            'input_files' => ['gradle' => 'build.gradle.kts'],
            'os_env' => 'linux-native',
            'arch' => 'arm64',
        ];

        $jobs->submit('build.run', $phpParams, jobId: 'job_php_1');
        $jobs->submit('build.run', $phpParams, jobId: 'job_php_2');
        $jobs->submit('build.run', $gradleParams, jobId: 'job_apk_1');
        $jobs->submit('build.run', $gradleParams, jobId: 'job_apk_2');

        $tick = 0;
        $timer = $loop->addPeriodicTimer(0.01, static function () use ($jobs, $loop, &$tick): void {
            $tick++;
            $allDone = true;
            foreach (['job_php_1', 'job_php_2', 'job_apk_1', 'job_apk_2'] as $id) {
                $st = $jobs->status($id);
                if ($st === null || !JobManager::isTerminalState((string) $st['state'])) {
                    $allDone = false;
                    break;
                }
            }
            if ($allDone || $tick > 300) {
                $loop->stop();
            }
        });
        $loop->run();
        $loop->cancelTimer($timer);
        $dispatcher->stop();

        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('job_php_1')['state'] ?? null);
        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('job_php_2')['state'] ?? null);
        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('job_apk_1')['state'] ?? null);
        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('job_apk_2')['state'] ?? null);

        // Only 2 actual builds (1 composer-phpunit + 1 gradle-android); second runs hit cache.
        self::assertSame(2, $calls);

        $phpArt1 = $jobs->artifacts('job_php_1')['artifacts'][0] ?? [];
        $phpArt2 = $jobs->artifacts('job_php_2')['artifacts'][0] ?? [];
        $apkArt1 = $jobs->artifacts('job_apk_1')['artifacts'][0] ?? [];
        $apkArt2 = $jobs->artifacts('job_apk_2')['artifacts'][0] ?? [];

        self::assertFalse((bool) ($phpArt1['cache_hit'] ?? true));
        self::assertTrue((bool) ($phpArt2['cache_hit'] ?? false));
        self::assertFalse((bool) ($apkArt1['cache_hit'] ?? true));
        self::assertTrue((bool) ($apkArt2['cache_hit'] ?? false));

        $phpKey = (string) ($phpArt1['cache_key'] ?? '');
        $apkKey = (string) ($apkArt1['cache_key'] ?? '');

        // Verify SHA256SUMS.txt and BuildArtifactCache::verify() for both cached entries.
        $phpSums = $cacheDir . DIRECTORY_SEPARATOR . $phpKey . DIRECTORY_SEPARATOR . BuildArtifactCache::CHECKSUMS_FILE;
        $apkSums = $cacheDir . DIRECTORY_SEPARATOR . $apkKey . DIRECTORY_SEPARATOR . BuildArtifactCache::CHECKSUMS_FILE;
        self::assertFileExists($phpSums);
        self::assertFileExists($apkSums);
        self::assertStringContainsString('artifacts/build/junit.xml', (string) file_get_contents($phpSums));
        self::assertStringContainsString('artifacts/app/build/outputs/apk/release/app-release.apk', (string) file_get_contents($apkSums));

        $phpVerify = $cache->verify($phpKey, $policy);
        $apkVerify = $cache->verify($apkKey, $policy);
        self::assertTrue($phpVerify['valid']);
        self::assertSame(1, $phpVerify['verified_count']);
        self::assertTrue($apkVerify['valid']);
        self::assertSame(1, $apkVerify['verified_count']);

        // Tamper with cached APK and verify integrity check fails loudly.
        $cachedApkPath = $cache->artifactPath($apkKey, 'app/build/outputs/apk/release/app-release.apk');
        file_put_contents($cachedApkPath, 'corrupted-apk-bytes');
        $tampered = $cache->verify($apkKey, $policy);
        self::assertFalse($tampered['valid']);
        self::assertNotEmpty($tampered['errors']);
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
