<?php

declare(strict_types=1);

namespace wise\command\taglib;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\command\concern\HasJsonOutput;
use wise\taglib\contract\TagProvider;
use wise\taglib\Registry;

/**
 * taglib:list — 列出模板标签库（前缀 / 标签库类 / 提供者 / 归属 / 状态）
 *
 * 两个数据来源，按优先级切换：
 *   1. **运行期注册表**（{@see Registry}）：插件 boot 链 Step 2d 的真实结果，
 *      带「已被系统接受」的语义，是权威视图；
 *   2. **目录扫描兜底**：注册表为空时（插件未启用 / CLI 未 boot 插件），
 *      直接读 `plugins/｛ident｝/config/taglib.php` 的声明。
 *      此时只能说明「作者声明了什么」，不能说明「框架接受了什么」，
 *      故输出里标注为 `declared`，与 `registered` 严格区分。
 *
 * 用法：
 *   php think taglib:list
 *   php think taglib:list --tags          # 展开每个前缀的标签名
 *   php think taglib:list --json          # 供脚本 / AI 消费
 */
class TagLibList extends Command
{
    use HasJsonOutput;

    protected function configure(): void
    {
        $this->setName('taglib:list')
            ->addJsonOption()
            ->addOption('tags', null, Option::VALUE_NONE, '展开每个标签库的标签名与形态')
            ->setDescription('列出模板标签库（前缀 / 类 / 提供者 / 归属 / 是否已注册）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $registered = Registry::all();
        $source     = $registered === [] ? 'scan' : 'runtime';
        $rows       = $source === 'runtime' ? $this->fromRegistry($registered) : $this->scanDeclarations();

        $withTags = (bool) $input->getOption('tags');

        if ($withTags) {
            foreach ($rows as &$row) {
                $row['tags'] = $this->readTags((string) $row['prefix'], $row['lib']);
            }
            unset($row);
        }

        foreach ($rows as &$row) {
            $row['protocol'] = $this->detectProtocol($row['runtime'] ?? null);
        }
        unset($row);

        if ($this->isJsonOutput($input)) {
            $this->writeJson($output, [
                'ok'     => true,
                'source' => $source,
                'errors' => Registry::errors(),
                'count'  => count($rows),
                'items'  => array_values($rows),
            ]);

            return 0;
        }

        $this->renderText($rows, $source, $withTags, $output);

        return 0;
    }

    /**
     * @param array<string, array{prefix:string, lib:string, runtime:?string, owner:string, title:string, enable:mixed}> $defs
     * @return array<int, array<string, mixed>>
     */
    protected function fromRegistry(array $defs): array
    {
        $rows = [];

        foreach ($defs as $def) {
            $rows[] = $def + ['registered' => true];
        }

        return $rows;
    }

    /**
     * 扫描 plugins/｛ident｝/config/taglib.php
     *
     * 该兜底只在注册表为空时使用：插件未启用时不 boot，注册表自然为空，
     * 但作者仍然需要能看到「我声明的标签库长什么样」。
     *
     * 会 include 目标文件：这是**本站已安装插件**的配置（框架 boot 时同样 include），
     * 不是 `plugin:audit` 那种面向不可信包的静态扫描；此处只读声明、不执行任何校验。
     *
     * @return array<int, array<string, mixed>>
     */
    protected function scanDeclarations(): array
    {
        $root = rtrim(str_replace('\\', '/', plugin_path()), '/') . '/';
        $rows = [];

        foreach (glob($root . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $file = $dir . '/config/taglib.php';

            if (!is_file($file)) {
                continue;
            }

            try {
                $defs = include $file;
            } catch (\Throwable) {
                continue;
            }

            if (!is_array($defs)) {
                continue;
            }

            $owner = basename($dir);

            foreach ($defs as $prefix => $def) {
                if (!is_array($def)) {
                    continue;
                }

                $lib     = ltrim(trim((string) ($def['lib'] ?? '')), '\\');
                $runtime = $def['runtime'] ?? null;

                $rows[] = [
                    'prefix'     => strtolower(trim((string) $prefix)),
                    'lib'        => $lib,
                    'runtime'    => $runtime === null || $runtime === '' ? null : ltrim(trim((string) $runtime), '\\'),
                    'owner'      => $owner,
                    'title'      => (string) ($def['title'] ?? $prefix),
                    'enable'     => $def['enable'] ?? true,
                    'registered' => false,
                ];
            }
        }

        return $rows;
    }

    /**
     * 判定该前缀支持的方案
     *
     * B（具名静态方法）恒可用；只有 runtime 实现了 TagProvider 才具备 A（可被通用探测）。
     * runtime 类在「目录扫描」来源下可能未加载，此时按 B 展示，不误报。
     */
    protected function detectProtocol(?string $runtime): string
    {
        if ($runtime === null || $runtime === '' || !class_exists($runtime)) {
            return 'B';
        }

        return is_subclass_of($runtime, TagProvider::class) ? 'A + B' : 'B';
    }

    /**
     * 读标签集：优先单文件标签目录，其次老式标签库的静态 `$tags`
     *
     * 单文件标签的 `$tags` 是分派器构造期动态填充的，反射默认属性读不到，
     * 必须走 {@see Registry::tags()}（懒扫描 + 结果缓存）。
     *
     * @return array<string, mixed>
     */
    protected function readTags(string $prefix, string $lib): array
    {
        $tags = [];

        foreach (Registry::tags($prefix) as $name => $def) {
            if (($def['name'] ?? $name) !== $name) {
                continue;
            }

            $tags[$name] = ['close' => (int) ($def['close'] ?? 1)];

            if (($def['aliases'] ?? []) !== []) {
                $tags[$name]['alias'] = [implode(',', $def['aliases'])];
            }

            if (!empty($def['page'])) {
                $tags[$name]['page'] = 1;
            }
        }

        if ($tags !== [] || $lib === '' || !class_exists($lib)) {
            return $tags;
        }

        try {
            $defaults = (new \ReflectionClass($lib))->getDefaultProperties();
        } catch (\ReflectionException) {
            return [];
        }

        $tags = $defaults['tags'] ?? [];

        return is_array($tags) ? $tags : [];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    protected function renderText(array $rows, string $source, bool $withTags, Output $output): void
    {
        if ($rows === []) {
            $output->writeln('<comment>未发现任何模板标签库声明。</comment>');
            $output->writeln('插件在 <info>config/taglib.php</info> 声明后会出现在这里（格式见 plugin:create 生成的 README）。');

            return;
        }

        $output->writeln(sprintf(
            '<info>taglib:list</info>  %d 个前缀（来源：%s）',
            count($rows),
            $source === 'runtime' ? '运行期注册表' : '目录扫描（插件未启用或未 boot）'
        ));
        $output->writeln('');

        foreach ($rows as $row) {
            $state = $row['registered'] ? '<info>registered</info>' : '<comment>declared  </comment>';

            $output->writeln(sprintf(
                '  <comment>%-6s</comment> %s  %s',
                $row['prefix'],
                $state,
                $this->escape($row['title'])
            ));
            $output->writeln('         lib      ' . $this->escape((string) $row['lib']));
            $output->writeln('         runtime  ' . $this->escape((string) ($row['runtime'] ?? '-')));
            $output->writeln('         protocol ' . $this->escape((string) $row['protocol']));
            $output->writeln('         owner    ' . $this->escape((string) $row['owner']));
            $output->writeln('         enable   ' . $this->escape($this->enableLabel($row['enable'])));

            if ($withTags) {
                $tags = is_array($row['tags'] ?? null) ? $row['tags'] : [];

                $output->writeln('         tags     ' . ($tags === []
                    ? '<comment>（类不可用或未声明）</comment>'
                    : $this->escape(implode(', ', array_keys($tags)))));
            }

            $output->writeln('');
        }

        if ($source === 'scan') {
            $output->writeln('<comment>注：declared 仅代表作者声明，框架是否接受需启用插件后重跑本命令。</comment>');
        }
    }

    /**
     * @param mixed $enable
     */
    protected function enableLabel($enable): string
    {
        if (is_bool($enable)) {
            return $enable ? 'true' : 'false';
        }

        return (string) $enable;
    }

    protected function escape(string $text): string
    {
        return str_replace('<', '\\<', $text);
    }
}
