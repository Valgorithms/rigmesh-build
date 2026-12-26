<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Build\Key\BuildKey;

final class BuildKeyTest extends TestCase
{
    public function testComputesDeterministicCanonicalKey(): void
    {
        $a = BuildKey::compute(
            toolchainId: 'cmake',
            toolchainVersion: '3.30.0',
            target: 'sub\\bridge',
            sourceRevision: 'ABCDEF',
            inputDigests: ['b.cpp' => str_repeat('2', 64), 'a.cpp' => str_repeat('1', 64)],
            buildFlags: ['-O2', '-Wall'],
            osEnv: 'windows',
            arch: 'x64',
        );
        $b = BuildKey::compute(
            toolchainId: 'CMAKE',
            toolchainVersion: '3.30.0',
            target: 'sub/bridge',
            sourceRevision: 'abcdef',
            inputDigests: ['a.cpp' => str_repeat('1', 64), 'b.cpp' => str_repeat('2', 64)],
            buildFlags: ['-O2', '-Wall'],
            osEnv: 'WINDOWS',
            arch: 'X64',
        );

        self::assertTrue(BuildKey::isValidKey($a));
        self::assertSame($a, $b);

        $c = BuildKey::compute(
            toolchainId: 'cmake',
            toolchainVersion: '3.30.0',
            target: 'sub/bridge',
            sourceRevision: 'abcdef',
            inputDigests: ['a.cpp' => str_repeat('1', 64), 'b.cpp' => str_repeat('2', 64)],
            buildFlags: ['-Wall', '-O2'],
            osEnv: 'windows',
            arch: 'x64',
        );
        self::assertNotSame($a, $c);
    }

    public function testRejectsInvalidInputDigest(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BuildKey::compute('cmake', '3.30', 'app', 'abc', ['main.c' => 'not-a-sha']);
    }
}
