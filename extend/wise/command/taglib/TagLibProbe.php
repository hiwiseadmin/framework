<?php

declare(strict_types=1);

namespace wise\command\taglib;

use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use wise\command\concern\HasJsonOutput;
use wise\taglib\Prober;

/**
 * taglib:probe — 对单个模板标签做一次真实调用
 *
 * 解决的是「模板里某个标签输出为空，到底是没数据、参数写错、还是插件没启用」这类问题：
 * 不用打开浏览器、不用改模板、不用打断点，一条命令直接拿到行数 / 首行 / 耗时 / 异常。
 *
 * 前提：目标前缀的 runtime 实现了备选协议 {@see \wise\taglib\contract\TagProvider}。
 * 只实现主推方案 B（具名静态方法）的插件无法探测——这是 A 的取舍，不是缺陷，
 * 命令会明确提示「该 runtime 未实现可选协议」而不是假装成功。
 *
 * 用法：
 *   php think taglib:probe cms:arclist
 *   php think taglib:probe cms:arclist --attrs="limit=3,catid=1" --site=1
 *   php think taglib:probe cms:page --json
 *
 * 退出码：0 探测成功；1 前缀未注册 / 未实现协议 / 调用抛异常。
 */
class TagLibProbe extends Command
{
    use HasJsonOutput;

    protected function configure(): void
    {
        $this->setName('taglib:probe')
            ->addArgument('target', Argument::REQUIRED, '标签目标，形如 cms:arclist')
            ->addOption('attrs', null, Option::VALUE_REQUIRED, '标签属性，形如 limit=3,catid=1', '')
            ->addOption('site', null, Option::VALUE_REQUIRED, '站点 ID（写入 ctx.site_id）')
            ->addJsonOption()
            ->setDescription('对单个模板标签做一次真实调用（需已启用插件 + runtime 实现 TagProvider）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $target = trim((string) $input->getArgument('target'));
        $parts  = explode(':', $target, 2);

        $prefix = strtolower(trim($parts[0]));
        $tag    = strtolower(trim($parts[1] ?? ''));

        if ($prefix === '' || $tag === '') {
            $output->error('目标格式应为 <前缀>:<标签>，例如 cms:arclist');

            return 1;
        }

        $ctx = [];
        $site = trim((string) $input->getOption('site'));

        if ($site !== '') {
            $ctx['site_id'] = (int) $site;
        }

        $attrs  = Prober::parseAttrs((string) $input->getOption('attrs'));
        $result = Prober::run($prefix, $tag, $attrs, $ctx);

        if ($this->isJsonOutput($input)) {
            $this->writeJson($output, $result);

            return $result['ok'] ? 0 : 1;
        }

        $output->writeln(sprintf('<info>taglib:probe</info>  %s:%s', $prefix, $tag));
        $output->writeln('  kind     ' . ($result['kind'] !== '' ? $result['kind'] : '-'));
        $output->writeln('  runtime  ' . ($result['runtime'] !== '' ? $result['runtime'] : '-'));

        if (!$result['ok']) {
            $output->writeln('');
            $output->writeln('<error>' . str_replace('<', '\\<', $result['error']) . '</error>');

            return 1;
        }

        $output->writeln(sprintf('  耗时     %.2fms', $result['elapsed']));

        if ($result['kind'] === Prober::KIND_RENDER) {
            $html = $result['html'];
            $output->writeln('  输出     ' . ($html === '' ? '<comment>（空串）</comment>' : ''));
            if ($html !== '') {
                $output->writeln('    ' . str_replace('<', '\\<', mb_substr($html, 0, 300)));
            }

            return 0;
        }

        $output->writeln(sprintf('  行数     %d', $result['count']));

        if ($result['count'] === 0) {
            $output->writeln('  <comment>返回 0 行：可能无数据、属性过滤过严，或标签开关被关闭。</comment>');

            return 0;
        }

        $output->writeln('  首行字段 ' . implode(', ', array_slice(array_keys($result['sample']), 0, 12)));

        return 0;
    }
}
