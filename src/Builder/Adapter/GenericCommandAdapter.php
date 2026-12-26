<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder\Adapter;

use Valgorithms\Rigmesh\Build\Builder\BuildSpec;
use Valgorithms\Rigmesh\Build\Builder\BuildToolchainAdapterInterface;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

final class GenericCommandAdapter implements BuildToolchainAdapterInterface
{
    public const string ID = 'generic';

    public function id(): string
    {
        return self::ID;
    }

    public function prepare(array $params, BuildPolicy $policy): BuildSpec
    {
        $policy->assertToolchainAllowed(self::ID);

        return BuildSpec::fromArray([
            ...$params,
            'toolchain_id' => isset($params['toolchain_id']) && is_string($params['toolchain_id']) && $params['toolchain_id'] !== ''
                ? $params['toolchain_id']
                : self::ID,
            'toolchain_version' => isset($params['toolchain_version']) && is_string($params['toolchain_version']) && $params['toolchain_version'] !== ''
                ? $params['toolchain_version']
                : 'unknown',
        ]);
    }
}
