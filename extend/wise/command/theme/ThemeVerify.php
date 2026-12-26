<?php
declare(strict_types=1);

namespace wise\command\theme;

use app\common\service\ThemeAuditService;
use app\common\service\ThemeRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use wise\command\concern\HasJsonOutput;

/**
 * theme:verify —— 校验后台主题契约
 *
 * 主题拆成「核心令牌 + 配色包 + 主题包」之后，最容易出的事故是
 * 「改了令牌名 / 漏了明暗分支 / 装了包但清单不合法」，这些在页面上只表现成
 * “颜色有点不对”，排查成本高。本命令把它们变成一条可在 CI 里跑的判定：
 *
 *   A. 核心样式文件齐全，兼容聚合入口 theme.css 的 @import 没漏；
 *   B. 必需令牌（背景/前景/边框/品牌/状态/结构）都有声明；
 *   C. 每套配色 × 明暗：品牌色对画布 ≥ 3:1，品牌色上的文字 ≥ 4.5:1，
 *      `--ws-brand-rgb` 与 `--ws-brand` 同步；
 *   D. 主题包：清单字段 / id 与目录名一致 / 样式文件在包内 / 禁止脚本 / 体积上限，
 *      以及按 supports.modes 检查包内令牌齐全与文字对比度（禁止引用已废弃的材质属性）。
 *
 * 不连库也不写库；主题包扫描是只读操作（激活值读取失败时按默认包处理）。
 *
 * 用法：
 *   php think theme:verify             # 人读
 *   php think theme:verify --strict    # warn 也视为失败（CI）
 *   php think theme:verify --json      # 机器读（stdout 只有 JSON）
 *
 * 退出码：0 通过；1 有 error（`--strict` 下有 warn）。
 */
class ThemeVerify extends Command
{
    use HasJsonOutput;

    protected function configure(): void
    {
        $this->setName('theme:verify')
            ->setDescription('校验后台主题契约（核心令牌 / 配色对比度 / 主题包清单）')
            ->addJsonOption()
            ->addOption('strict', null, Option::VALUE_NONE, 'warn 也视为失败（CI 用）')
            ->setHelp(<<<EOT
校验后台主题契约，覆盖四类问题：

  · 核心样式文件缺失、兼容聚合入口 theme.css 的 @import 漏项；
  · 必需令牌缺失（业务样式会静默失效，只表现为“样式不对”）；
  · 配色对比度不达标（品牌色/画布、品牌色上的文字）、--ws-brand-rgb 未同步；
  · 主题包清单非法、样式越界、包含脚本、体积超限。

<info>php think theme:verify</info>            人读输出
<info>php think theme:verify --strict</info>   warn 也算失败（CI）
<info>php think theme:verify --json</info>     机器读（stdout 只有 JSON）

主题包目录：<info>public/statics/themes/{id}/</info>（清单 theme.json，见 theme.md）。
退出码：0 通过；1 有 error（--strict 下有 warn）。
EOT
            );
    }

    protected function execute(Input $input, Output $output): int
    {
        $report = ThemeAuditService::audit();
        $strict = (bool) $input->getOption('strict');

        if ($this->isJsonOutput($input)) {
            $this->writeJson($output, $report);

            return $this->exitCode($report, $strict);
        }

        $output->writeln('');
        $output->writeln('<info>主题契约校验</info>');
        $output->writeln(sprintf(
            '  核心样式 %d 个 · 配色 %d 套 × 2 种明暗 · 主题包 %d 个',
            $report['stats']['core_styles'],
            $report['stats']['palettes'],
            $report['stats']['packs']
        ));
        $output->writeln('  激活主题包：' . $report['active']);

        if ($report['packs']) {
            $output->writeln('  可用主题包：' . implode(', ', $report['packs']));
        }

        if ($report['issues']) {
            $output->writeln('');
            foreach ($report['issues'] as $issue) {
                $tag = $issue['level'] === 'error' ? 'error' : 'comment';
                $output->writeln(sprintf(
                    '  <%s>[%s]</%s> %s — %s',
                    $tag,
                    strtoupper($issue['level']),
                    $tag,
                    $issue['scope'],
                    $issue['message']
                ));
            }
        }

        $output->writeln('');

        if ($report['errors'] > 0) {
            $output->writeln(sprintf(
                '<error>结果：失败</error>（%d error / %d warn）',
                $report['errors'],
                $report['warnings']
            ));
        } elseif ($report['warnings'] > 0) {
            $output->writeln(sprintf(
                $strict ? '<error>结果：失败（strict）</error>（0 error / %d warn）' : '<comment>结果：通过</comment>（0 error / %d warn）',
                $report['warnings']
            ));
        } else {
            $output->writeln('<info>结果：通过</info>（0 error / 0 warn）');
        }

        $output->writeln('提示：主题包目录 ' . ThemeRepository::root());

        return $this->exitCode($report, $strict);
    }

    /**
     * @param array{errors:int,warnings:int} $report
     */
    private function exitCode(array $report, bool $strict): int
    {
        if ($report['errors'] > 0) {
            return 1;
        }

        return $strict && $report['warnings'] > 0 ? 1 : 0;
    }
}
