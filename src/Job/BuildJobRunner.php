<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Job;

use InvalidArgumentException;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Build\Builder\Adapter\ByondDreamMakerAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\CmakeToolchainAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\ComposerPhpUnitAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\GenericCommandAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\GodotExportAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\GradleAndroidAdapter;
use Valgorithms\Rigmesh\Build\Builder\BuildToolchainAdapterInterface;
use Valgorithms\Rigmesh\Build\Builder\HermeticBuilder;
use Valgorithms\Rigmesh\Build\Cache\BuildArtifactCache;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;
use Valgorithms\Rigmesh\Jobs\JobExecutionContext;
use Valgorithms\Rigmesh\Jobs\JobRunnerInterface;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * `rigmesh-jobs` runner executing `build.*` workloads under BuildPolicy confinement.
 */
final class BuildJobRunner implements JobRunnerInterface
{
    /** @var list<string> */
    public const array WORKLOADS = [
        'build.key',
        'build.run',
        'build.cache.list',
        'build.cache.verify',
        'build.cache.prune',
    ];

    /** @var array<string, BuildToolchainAdapterInterface> */
    private array $adapters = [];

    /**
     * @param list<BuildToolchainAdapterInterface> $adapters
     */
    public function __construct(
        private readonly HermeticBuilder $builder,
        private readonly BuildArtifactCache $cache,
        private readonly BuildPolicy $policy,
        array $adapters = [],
    ) {
        $list = $adapters !== [] ? $adapters : [
            new GenericCommandAdapter(),
            new CmakeToolchainAdapter(),
            new GodotExportAdapter(),
            new ByondDreamMakerAdapter(),
            new ComposerPhpUnitAdapter(),
            new GradleAndroidAdapter(),
        ];
        foreach ($list as $adapter) {
            $this->adapters[$adapter->id()] = $adapter;
        }
    }

    /**
     * @param list<BuildToolchainAdapterInterface> $adapters
     */
    public static function registerAll(
        RunnerRegistry $registry,
        HermeticBuilder $builder,
        BuildArtifactCache $cache,
        BuildPolicy $policy,
        array $adapters = [],
    ): self {
        $runner = new self($builder, $cache, $policy, $adapters);
        foreach (self::WORKLOADS as $workloadId) {
            $registry->register($workloadId, $runner);
        }

        return $runner;
    }

    public function execute(JobExecutionContext $context): PromiseInterface
    {
        try {
            return resolve(match ($context->workloadId) {
                'build.key' => $this->runKey($context),
                'build.run' => $this->runBuild($context),
                'build.cache.list' => $this->runCacheList($context),
                'build.cache.verify' => $this->runCacheVerify($context),
                'build.cache.prune' => $this->runCachePrune($context),
                default => throw new InvalidArgumentException("Unsupported build workload: '{$context->workloadId}'."),
            });
        } catch (Throwable $e) {
            return reject($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runKey(JobExecutionContext $context): array
    {
        $spec = $this->prepareSpec($context->params);
        $info = $this->builder->computeKey($spec, $this->policy);
        $data = [
            'cache_key' => $info['cache_key'],
            'toolchain_id' => $spec->toolchainId,
            'target' => $spec->target,
            'input_digests' => $info['input_digests'],
        ];
        $context->attachArtifact(['kind' => 'build_key', ...$data]);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function runBuild(JobExecutionContext $context): array
    {
        $spec = $this->prepareSpec($context->params);
        $result = $this->builder->build($spec, $this->policy);
        $data = $result->toSanitizedArray();
        $context->attachArtifact(['kind' => 'build_result', ...$data]);
        $context->log(sprintf(
            "Build '%s' (%s) completed (cache_hit=%s, %.2f ms).",
            $spec->target,
            $spec->toolchainId,
            $result->cacheHit ? 'true' : 'false',
            $result->durationMs,
        ));

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function runCacheList(JobExecutionContext $context): array
    {
        $keys = $this->cache->listKeys();
        $data = ['count' => count($keys), 'keys' => $keys];
        $context->attachArtifact(['kind' => 'build_cache_list', ...$data]);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function runCacheVerify(JobExecutionContext $context): array
    {
        $key = self::requireString($context->params, 'cache_key');
        $res = $this->cache->verify($key, $this->policy);
        $context->attachArtifact(['kind' => 'build_cache_verify', ...$res]);
        if (!$res['valid']) {
            throw new RuntimeException("Cached build '{$key}' verification failed: " . implode('; ', $res['errors']));
        }

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    private function runCachePrune(JobExecutionContext $context): array
    {
        $maxEntries = isset($context->params['max_entries']) ? (int) $context->params['max_entries'] : 10;
        $evicted = $this->cache->prune($maxEntries);
        $data = ['max_entries' => $maxEntries, 'evicted_count' => $evicted, 'remaining_count' => count($this->cache->listKeys())];
        $context->attachArtifact(['kind' => 'build_cache_prune', ...$data]);

        return $data;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function prepareSpec(array $params): \Valgorithms\Rigmesh\Build\Builder\BuildSpec
    {
        $adapterId = isset($params['adapter']) && is_string($params['adapter']) && $params['adapter'] !== ''
            ? $params['adapter']
            : GenericCommandAdapter::ID;
        $adapter = $this->adapters[$adapterId] ?? null;
        if ($adapter === null) {
            throw new RuntimeException("Unknown build adapter: '{$adapterId}'.");
        }

        return $adapter->prepare($params, $this->policy);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function requireString(array $params, string $key): string
    {
        $val = $params[$key] ?? null;
        if (!is_string($val) || trim($val) === '' || str_contains($val, "\0")) {
            throw new RuntimeException("Missing or invalid parameter '{$key}'.");
        }

        return $val;
    }
}
