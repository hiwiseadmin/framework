<?php

declare(strict_types=1);

namespace wise\plugin\tests;

use PHPUnit\Framework\TestCase;
use think\console\Command;
use wise\plugin\command\lifecycle\PluginList;

/**
 * `plugin:list` 命令的对外契约测试。
 *
 * 守的是容易被"顺手整理"破坏的三件事：
 *  1. 命令名 —— 脚本、文档与 CI 回归清单都按名字调用，改名即静默失效；
 *  2. 无别名 —— 历史名 `plugin:scan` 已废弃，不得再复活成第二个入口；
 *  3. 只读形态 —— 不吃插件名参数，唯一的副作用入口是显式 `--refresh`。
 */
class PluginListCommandTest extends TestCase
{
    private function command(): PluginList
    {
        return new PluginList();
    }

    public function testNameIsPluginList(): void
    {
        $this->assertSame('plugin:list', $this->command()->getName());
    }

    public function testLegacyScanAliasIsNotRegistered(): void
    {
        $this->assertSame(
            [],
            $this->command()->getAliases(),
            'plugin:scan 已废弃：别名会让旧命令名悄悄复活'
        );
    }

    public function testAcceptsNoArguments(): void
    {
        $this->assertSame([], $this->command()->getDefinition()->getArguments());
    }

    public function testRefreshIsAFlag(): void
    {
        $definition = $this->command()->getDefinition();

        $this->assertTrue($definition->hasOption('refresh'), '缺少 --refresh');

        $refresh = $definition->getOption('refresh');

        $this->assertFalse($refresh->acceptValue(), '--refresh 必须是开关，不能被赋予值');
        $this->assertFalse($refresh->isArray());
    }

    public function testDescriptionMentionsListing(): void
    {
        $description = $this->command()->getDescription();

        $this->assertNotSame('', $description, '命令必须带描述，否则 php think list 里是空白行');
        $this->assertStringContainsString('列出', $description);
    }

    public function testIsAnEnabledConsoleCommand(): void
    {
        $command = $this->command();

        $this->assertInstanceOf(Command::class, $command);
        $this->assertTrue($command->isEnabled(), '命令被禁用就不会进 php think list');
    }
}
