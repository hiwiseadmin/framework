<?php

declare(strict_types=1);

namespace wise\plugin\tests;

use PHPUnit\Framework\TestCase;
use wise\plugin\adapter\PluginControllerResolver;

/**
 * 插件控制器多级解析契约
 *
 * 关键契约（改这里等于改鉴权边界）：
 *   1. 根级优先：`/plugin/{ident}/{controller}` 历史上是后台控制器，
 *      不能被同名 index 级前台控制器顶替；
 *   2. 点号/反斜杠是显式层级，不回退；
 *   3. 非法标识/路径一律返回 null（调用方按「不存在」处理）。
 */
final class PluginControllerResolverTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/fixtures/plugin_fixture.php';
    }

    public function testImplicitFallbackRootThenIndex(): void
    {
        self::assertSame('plugin\fixture\controller\Both', PluginControllerResolver::resolve('fixture', 'both'));

        self::assertSame('plugin\fixture\controller\RootOnly', PluginControllerResolver::resolve('fixture', 'root_only'));

        self::assertSame('plugin\fixture\controller\index\IndexOnly', PluginControllerResolver::resolve('fixture', 'index_only'));
        self::assertSame('plugin\fixture\controller\index\IndexOnly', PluginControllerResolver::resolve('fixture', 'indexOnly'));
    }

    public function testControllerSuffix(): void
    {
        self::assertSame('plugin\fixture\controller\SuffixedController', PluginControllerResolver::resolve('fixture', 'suffixed'));
    }

    public function testExplicitLevelIsHonored(): void
    {
        self::assertSame('plugin\fixture\controller\index\Both', PluginControllerResolver::resolve('fixture', 'index.both'));
        self::assertSame('plugin\fixture\controller\index\Both', PluginControllerResolver::resolve('fixture', 'index\Both'));
        self::assertSame('plugin\fixture\controller\admin\Page', PluginControllerResolver::resolve('fixture', 'admin.page'));
    }

    public function testExplicitLevelDoesNotFallBack(): void
    {
        self::assertSame(
            ['index\Both', 'index\BothController'],
            PluginControllerResolver::candidates('index.both')
        );
    }

    public function testCandidatesDocumentRootFirstOrder(): void
    {
        self::assertSame(
            ['Both', 'BothController', 'index\Both', 'index\BothController'],
            PluginControllerResolver::candidates('both')
        );
    }

    public function testUnknownControllerReturnsNull(): void
    {
        self::assertNull(PluginControllerResolver::resolve('fixture', 'missing'));
        self::assertNull(PluginControllerResolver::resolve('fixture', 'index.missing'));
        self::assertNull(PluginControllerResolver::resolve('fixture', ''));
    }

    public function testRejectsIllegalInput(): void
    {
        foreach (['../Etc', '..\Etc', 'a/b', 'a b', '.hidden', '9lives'] as $bad) {
            self::assertNull(PluginControllerResolver::resolve('fixture', $bad), 'controller: ' . $bad);
        }

        foreach (['', '../x', 'Fixture', 'fi x', 'fixture/../x'] as $bad) {
            self::assertNull(PluginControllerResolver::resolve($bad, 'both'), 'ident: ' . $bad);
        }
    }

    public function testDepthLimit(): void
    {
        self::assertSame([], PluginControllerResolver::candidates('a.b.c.d'));
    }

    /**
     * 守卫与调度器必须共用解析器
     *
     * 只要其中一个改回「自己拼类名」，就会出现「调度器能进、守卫不认识」的
     * 静默越权（守卫解析失败会直接放行）。这里用源码断言把耦合固化。
     */
    public function testDispatcherAndGuardShareTheResolver(): void
    {
        $src = dirname(__DIR__, 4) . '/app/plugin/';

        $dispatcher = (string) file_get_contents($src . 'dispatch/PluginDispatch.php');
        self::assertStringContainsString('PluginControllerResolver::resolve', $dispatcher);
        self::assertStringNotContainsString('$controllerLayer', $dispatcher);

        $guard = (string) file_get_contents($src . 'middleware/PluginAdminAuth.php');
        self::assertStringContainsString('PluginControllerResolver::resolve', $guard);
        self::assertStringNotContainsString('Str::studly', $guard);
    }
}
