<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Builder;

use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

interface BuildToolchainAdapterInterface
{
    public function id(): string;

    /**
     * @param array<string, mixed> $params
     */
    public function prepare(array $params, BuildPolicy $policy): BuildSpec;
}
