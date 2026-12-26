<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Build\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Build\Builder\Adapter\ByondDreamMakerAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\CmakeToolchainAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\GenericCommandAdapter;
use Valgorithms\Rigmesh\Build\Builder\Adapter\GodotExportAdapter;
use Valgorithms\Rigmesh\Build\Policy\BuildPolicy;

final class ToolchainAdaptersTest extends TestCase
{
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
    }
}
