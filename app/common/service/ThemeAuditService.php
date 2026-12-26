<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * 主题契约审计
 *
 * `theme:verify` 的判定逻辑都放这里，命令只负责输出，便于后续在线的
 * 安装器（下载 → 校验 → 落盘）复用同一套规则，避免两套标准。
 *
 * 四类检查：
 *
 *  1. **核心文件存在**：CORE_STYLES 每个文件都要在，且兼容聚合入口 theme.css
 *     的 @import 必须覆盖它们（否则旧模板加载会少样式）。
 *  2. **核心令牌齐全**：必需令牌（背景/前景/边框/品牌/状态/材质/结构）必须都有声明。
 *     令牌被重命名或误删时，业务样式会静默失效成 ``var()`` 无效值，页面只是“变了样”，
 *     很难定位，所以在 CI 里直接卡住。
 *  3. **配色对比度**：每套配色 × 明暗都要满足 WCAG —— 品牌色对画布 ≥ 3:1（图形/链接），
 *     白字压品牌色 ≥ 4.5:1（按钮文字）；同时校验 `--ws-brand-rgb` 与 `--ws-brand` 同步。
 *  4. **主题包结构**：清单字段 / id 一致性 / 样式文件越界 / 禁止脚本 / 体积上限，
 *     以及“空包”“缺预览图”这类可用性告警。
 *
 * 返回值固定结构（命令的 --json 直接透传）：
 *   ok(bool) / errors(int) / warnings(int) / active(string) / packs(array) /
 *   stats(array) / issues(array<{level,scope,message}>)
 */
final class ThemeAuditService
{
    /** 必填的核心令牌（按用途分组，报错时能直接看出缺哪一类） */
    public const REQUIRED_CORE_TOKENS = [
        '--ws-bg-canvas', '--ws-bg-canvas-rgb', '--ws-bg-surface', '--ws-bg-surface-rgb',
        '--ws-bg-elevated', '--ws-bg-elevated-rgb', '--ws-bg-inset', '--ws-bg-hover', '--ws-bg-active',
        '--ws-fg-default', '--ws-fg-muted', '--ws-fg-subtle', '--ws-fg-inverted',
        '--ws-border-default', '--ws-border-strong',
        '--ws-brand', '--ws-brand-rgb', '--ws-brand-hover', '--ws-brand-active', '--ws-on-brand',
        '--ws-success', '--ws-warning', '--ws-danger', '--ws-info',
        '--ws-radius-sm', '--ws-radius-md', '--ws-radius-lg', '--ws-radius-xl',
        '--ws-shadow-sm', '--ws-shadow-md', '--ws-shadow-lg',
    ];

    /**
     * 主题包每个受支持 modes 必须给出的最小令牌集
     *
     * 核心实色令牌可以作为兜底；但主题包既然声明了某个明暗模式，
     * 就必须把这一组面/文字/边界令牌写全，避免切换包后出现混搭色。
     */
    public const REQUIRED_PACK_TOKENS = [
        '--ws-bg-canvas', '--ws-bg-surface', '--ws-bg-elevated', '--ws-bg-inset',
        '--ws-fg-default', '--ws-fg-muted', '--ws-border-default',
    ];

    /** 每套配色每个明暗分支必须覆盖的令牌 */
    public const REQUIRED_PALETTE_TOKENS = [
        '--ws-brand', '--ws-brand-rgb', '--ws-brand-hover', '--ws-brand-active', '--ws-on-brand',
        '--ws-brand-bg-subtle', '--ws-brand-border-subtle', '--ws-brand-text-emphasis',
    ];

    /** 品牌色对画布的最低对比度（图形 / 链接 / 图标） */
    public const MIN_BRAND_CANVAS = 3.0;

    /** 品牌色上的文字对品牌色的最低对比度（按钮文字，AA 正文） */
    public const MIN_ON_BRAND = 4.5;

    /**
     * 执行全量审计
     *
     * @return array{
     *   ok:bool, errors:int, warnings:int, active:string, packs:array<int,string>,
     *   stats:array<string,mixed>, issues:array<int,array{level:string,scope:string,message:string}>
     * }
     */
    public static function audit(): array
    {
        $issues = array_merge(
            self::coreIssues(),
            self::paletteIssues(),
            self::packIssues()
        );

        $errors = 0;
        $warnings = 0;
        foreach ($issues as $issue) {
            if ($issue['level'] === 'error') {
                $errors++;
            } else {
                $warnings++;
            }
        }

        $packs = array_keys(ThemeRepository::all());
        $active = ThemeRepository::active();

        return [
            'ok'       => $errors === 0,
            'errors'   => $errors,
            'warnings' => $warnings,
            'active'   => (string) ($active['id'] ?? ThemeRepository::DEFAULT_ID),
            'packs'    => $packs,
            'stats'    => [
                'core_styles' => count(ThemeRepository::CORE_STYLES),
                'palettes'    => count(ThemeService::SCHEMES),
                'modes'       => count(ThemeService::MODES),
                'packs'       => count($packs),
            ],
            'issues'   => $issues,
        ];
    }


    /**
     * @return array<int, array{level:string,scope:string,message:string}>
     */
    private static function coreIssues(): array
    {
        $issues = [];
        $dir = ThemeRepository::coreDir();

        $decls = [];
        foreach (ThemeRepository::CORE_STYLES as $relative) {
            $path = $dir . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (!is_file($path)) {
                $issues[] = self::issue('error', 'core', '核心样式缺失：' . $relative);
                continue;
            }
            if ($relative === 'tokens.css') {
                foreach (self::customProperties((string) file_get_contents($path)) as $name => $value) {
                    $decls[$name] = $value;
                }
            }
        }

        $missing = array_values(array_filter(
            self::REQUIRED_CORE_TOKENS,
            static fn (string $name): bool => !array_key_exists($name, $decls)
        ));
        if ($missing) {
            $issues[] = self::issue(
                'error',
                'core',
                sprintf('核心令牌缺失 %d 个：%s', count($missing), implode('、', $missing))
            );
        }

        $aggregator = $dir . 'theme.css';
        if (!is_file($aggregator)) {
            $issues[] = self::issue('error', 'core', '兼容聚合入口缺失：theme.css');
        } else {
            $imports = self::imports((string) file_get_contents($aggregator));
            foreach (ThemeRepository::CORE_STYLES as $relative) {
                $expected = str_replace('\\', '/', $relative);
                $found = false;
                foreach ($imports as $import) {
                    $normalized = str_replace('\\', '/', trim($import, "./\\"));
                    if ($normalized === $expected) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    $issues[] = self::issue(
                        'error',
                        'core',
                        sprintf('theme.css 未 @import %s（旧模板会缺这段样式）', $relative)
                    );
                }
            }
        }

        return $issues;
    }


    /**
     * @return array<int, array{level:string,scope:string,message:string}>
     */
    private static function paletteIssues(): array
    {
        $issues = [];
        $dir = ThemeRepository::coreDir() . 'palettes' . DIRECTORY_SEPARATOR;

        $base = self::modeDeclarations(ThemeRepository::coreDir() . 'tokens.css');

        foreach (ThemeService::SCHEMES as $scheme) {
            $path = $dir . $scheme . '.css';
            if (!is_file($path)) {
                $issues[] = self::issue('error', 'palette:' . $scheme, '配色包缺失：palettes/' . $scheme . '.css');
                continue;
            }

            $blocks = self::paletteBlocks((string) file_get_contents($path), $scheme);
            foreach ([ThemeService::MODE_DARK, ThemeService::MODE_LIGHT] as $mode) {
                $scope = 'palette:' . $scheme . '/' . $mode;

                if (empty($blocks[$mode])) {
                    $issues[] = self::issue('error', $scope, '缺少 ' . $mode . ' 分支的配色块');
                    continue;
                }

                $decls = array_merge($base[$mode] ?? [], $blocks[$mode]);

                $missing = array_values(array_filter(
                    self::REQUIRED_PALETTE_TOKENS,
                    static fn (string $name): bool => !array_key_exists($name, $decls)
                ));
                if ($missing) {
                    $issues[] = self::issue('error', $scope, '配色令牌缺失：' . implode('、', $missing));
                }

                $brand = $decls['--ws-brand'] ?? '';
                $brandRgb = $decls['--ws-brand-rgb'] ?? '';
                $expectRgb = self::hexToRgbString($brand);
                if ($expectRgb !== null && $brandRgb !== '' && self::normalizeRgb($brandRgb) !== $expectRgb) {
                    $issues[] = self::issue(
                        'error',
                        $scope,
                        sprintf('--ws-brand-rgb（%s）与 --ws-brand（%s）不同步', $brandRgb, $brand)
                    );
                }

                $canvas = $decls['--ws-bg-canvas'] ?? '';
                $onBrand = $decls['--ws-on-brand'] ?? '';

                $ratio = self::contrastRatio($brand, $canvas);
                if ($ratio === null) {
                    $issues[] = self::issue('warn', $scope, '无法解析品牌色/画布颜色，跳过对比度检查');
                } elseif ($ratio < self::MIN_BRAND_CANVAS) {
                    $issues[] = self::issue('error', $scope, sprintf(
                        '品牌色对画布对比度 %.2f:1，低于 %.1f:1',
                        $ratio,
                        self::MIN_BRAND_CANVAS
                    ));
                }

                $ratio = self::contrastRatio($onBrand, $brand);
                if ($ratio !== null && $ratio < self::MIN_ON_BRAND) {
                    $issues[] = self::issue('error', $scope, sprintf(
                        '品牌色上的文字对比度 %.2f:1，低于 %.1f:1',
                        $ratio,
                        self::MIN_ON_BRAND
                    ));
                }
            }
        }

        return $issues;
    }


    /**
     * @return array<int, array{level:string,scope:string,message:string}>
     */
    private static function packIssues(): array
    {
        $issues = [];

        foreach (ThemeRepository::packs() as $id => $pack) {
            $scope = 'pack:' . $id;

            foreach ($pack['errors'] as $message) {
                $issues[] = self::issue('error', $scope, $message);
            }
            if ($pack['errors']) {
                continue;
            }

            if ($id !== ThemeRepository::DEFAULT_ID && $pack['manifest']['styles'] === []) {
                $issues[] = self::issue('warn', $scope, 'styles 为空：该包不会改变任何观感');
            }
            if ($id !== ThemeRepository::DEFAULT_ID && $pack['manifest']['preview'] === '') {
                $issues[] = self::issue('warn', $scope, '缺少 preview 预览图（供列表/人工识别用）');
            }
            if ($pack['manifest']['contract'] !== ThemeRepository::CONTRACT_VERSION) {
                $issues[] = self::issue('warn', $scope, '清单契约版本与框架不一致，请确认是否需要升级');
            }

            $issues = array_merge($issues, self::packCssIssues($id, $pack));
        }

        return $issues;
    }

    /**
     * 主题包 CSS 契约校验：按 supports.modes 检查令牌齐全与基本对比度
     *
     * @param array{id:string,dir:string,manifest:array,errors:array} $pack
     * @return array<int, array{level:string,scope:string,message:string}>
     */
    private static function packCssIssues(string $id, array $pack): array
    {
        $styles = $pack['manifest']['styles'] ?? [];
        if (!$styles) {
            return [];
        }

        $scope = 'pack:' . $id;
        $issues = [];
        $css = '';
        foreach ($styles as $relative) {
            $path = rtrim($pack['dir'], '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $css .= (string) (is_file($path) ? file_get_contents($path) : '');
        }

        foreach (['data-ws-material', 'data-ws-glass'] as $legacy) {
            if (str_contains($css, $legacy)) {
                $issues[] = self::issue('error', $scope, sprintf('包 CSS 不得再引用已废弃的 %s（材质属于包内部实现）', $legacy));
            }
        }

        $modes = $pack['manifest']['supports']['modes'] ?? ThemeService::MODES;
        $scopePrefix = 'html[data-ws-theme="' . $id . '"]';

        foreach ($modes as $mode) {
            $decls = [];
            foreach (self::rules($css) as $rule) {
                $selector = $rule['selector'];
                if (!str_contains($selector, $scopePrefix)
                    || !str_contains($selector, 'data-bs-theme="' . $mode . '"')) {
                    continue;
                }
                $decls = array_merge($decls, $rule['decls']);
            }

            $missing = array_values(array_filter(
                self::REQUIRED_PACK_TOKENS,
                static fn (string $name): bool => !array_key_exists($name, $decls)
            ));
            if ($missing) {
                $issues[] = self::issue('error', $scope . '/' . $mode, '包令牌缺失：' . implode('、', $missing));
                continue;
            }

            $fg = self::resolveValue($decls['--ws-fg-default'], $decls);
            $bg = self::resolveValue($decls['--ws-bg-surface'], $decls);
            $ratio = self::contrastRatio($fg, $bg);
            if ($ratio === null) {
                $issues[] = self::issue('error', $scope . '/' . $mode, '包文字/面对比度无法解析（值需为色值或可解析的 var 链）');
            } elseif ($ratio < 4.5) {
                $issues[] = self::issue('error', $scope . '/' . $mode, sprintf(
                    '包内文字对玻璃面对比度 %.2f:1，低于 4.5:1',
                    $ratio
                ));
            }
        }

        return $issues;
    }

    /**
     * 解析值里的 var(--x[, fallback]) 引用（只看声明集合内的简单链）
     *
     * @param array<string, string> $decls
     */
    private static function resolveValue(string $value, array $decls, int $depth = 0): string
    {
        if ($depth > 5 || !str_contains($value, 'var(')) {
            return trim($value);
        }

        return trim((string) preg_replace_callback(
            '/var\(\s*(--[a-z0-9-]+)\s*(?:,\s*([^)]+))?\)/i',
            static function (array $m) use ($decls, $depth): string {
                $resolved = $decls[$m[1]] ?? ($m[2] ?? '');
                return $resolved === '' ? $m[0] : self::resolveValue((string) $resolved, $decls, $depth + 1);
            },
            $value
        ));
    }


    /**
     * 取文件中所有自定义属性声明（同名后者覆盖前者）
     *
     * @return array<string, string>
     */
    private static function customProperties(string $css): array
    {
        $props = [];
        foreach (self::rules($css) as $rule) {
            foreach ($rule['decls'] as $name => $value) {
                if (str_starts_with($name, '--')) {
                    $props[$name] = $value;
                }
            }
        }

        return $props;
    }

    /**
     * 取明暗模式块（[data-bs-theme="dark"] / light）的声明
     *
     * @return array<string, array<string,string>>
     */
    private static function modeDeclarations(string $file): array
    {
        $result = [];

        if (!is_file($file)) {
            return $result;
        }

        foreach (self::rules((string) file_get_contents($file)) as $rule) {
            if (preg_match('/^\[data-bs-theme="(dark|light)"\]$/', trim($rule['selector']), $m)) {
                $result[$m[1]] = array_merge($result[$m[1]] ?? [], $rule['decls']);
            }
        }

        return $result;
    }

    /**
     * 取某配色的 dark / light 声明（同选择器多块合并）
     *
     * @return array<string, array<string,string>>
     */
    private static function paletteBlocks(string $css, string $scheme): array
    {
        $result = [];
        $needle = '[data-color-scheme="' . $scheme . '"]';

        foreach (self::rules($css) as $rule) {
            $selector = trim($rule['selector']);
            if (!str_contains($selector, $needle)) {
                continue;
            }
            if (!preg_match('/\[data-bs-theme="(dark|light)"\]/', $selector, $m)) {
                continue;
            }
            $result[$m[1]] = array_merge($result[$m[1]] ?? [], $rule['decls']);
        }

        return $result;
    }

    /**
     * 极简 CSS 规则解析（只服务本仓库的主题文件）
     *
     * 说明：不做嵌套上下文还原，用途是「查令牌存在性 / 取配色块」，
     * 不是通用 CSS 解析器。`@media` 内的规则会被并入外层选择器，但主题
     * 令牌与配色块都不在 @media 内，故不影响判定。
     *
     * @return array<int, array{selector:string, decls:array<string,string>}>
     */
    private static function rules(string $css): array
    {
        $css = (string) preg_replace('/\/\*[\s\S]*?\*\//', '', $css);
        $rules = [];

        if (!preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER)) {
            return $rules;
        }

        foreach ($matches as $match) {
            $selector = trim($match[1]);
            $decls = [];
            foreach (explode(';', $match[2]) as $chunk) {
                $pos = strpos($chunk, ':');
                if ($pos === false) {
                    continue;
                }
                $name = trim(substr($chunk, 0, $pos));
                $value = trim(substr($chunk, $pos + 1));
                if ($name === '' || $value === '' || str_contains($value, 'url(')) {
                    continue;
                }
                $decls[$name] = $value;
            }
            $rules[] = ['selector' => $selector, 'decls' => $decls];
        }

        return $rules;
    }

    /**
     * 取 @import 路径列表
     *
     * @return array<int, string>
     */
    private static function imports(string $css): array
    {
        if (!preg_match_all('/@import\s+url\(\s*["\']?([^"\')]+)["\']?\s*\)/', $css, $matches)) {
            return [];
        }

        return array_map('trim', $matches[1]);
    }

    /**
     * 颜色对比度（WCAG 2.x）
     *
     * @return float|null 无法解析时返回 null
     */
    public static function contrastRatio(string $foreground, string $background): ?float
    {
        $a = self::parseColor($foreground);
        $b = self::parseColor($background);
        if ($a === null || $b === null) {
            return null;
        }

        $la = self::relativeLuminance($a);
        $lb = self::relativeLuminance($b);
        $light = max($la, $lb);
        $dark = min($la, $lb);

        return round(($light + 0.05) / ($dark + 0.05), 2);
    }

    /**
     * @return array{0:float,1:float,2:float}|null
     */
    private static function parseColor(string $value): ?array
    {
        $value = trim($value);

        if (preg_match('/^#([0-9a-f]{3})$/i', $value, $m)) {
            return [
                hexdec(str_repeat($m[1][0], 2)) / 255,
                hexdec(str_repeat($m[1][1], 2)) / 255,
                hexdec(str_repeat($m[1][2], 2)) / 255,
            ];
        }
        if (preg_match('/^#([0-9a-f]{6})$/i', $value, $m)) {
            return [
                hexdec(substr($m[1], 0, 2)) / 255,
                hexdec(substr($m[1], 2, 2)) / 255,
                hexdec(substr($m[1], 4, 2)) / 255,
            ];
        }
        if (preg_match('/^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $value, $m)) {
            return [(float) $m[1] / 255, (float) $m[2] / 255, (float) $m[3] / 255];
        }

        return null;
    }

    /**
     * @param array{0:float,1:float,2:float} $rgb
     */
    private static function relativeLuminance(array $rgb): float
    {
        $linear = array_map(static function (float $channel): float {
            return $channel <= 0.03928
                ? $channel / 12.92
                : (($channel + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    /**
     * `#rrggbb` → `r, g, b`（用于与 --ws-brand-rgb 比较）
     */
    private static function hexToRgbString(string $value): ?string
    {
        $rgb = self::parseColor($value);
        if ($rgb === null) {
            return null;
        }

        return sprintf(
            '%d, %d, %d',
            (int) round($rgb[0] * 255),
            (int) round($rgb[1] * 255),
            (int) round($rgb[2] * 255)
        );
    }

    /**
     * 归一化 rgb 三元组字符串（去掉多余空格）
     */
    private static function normalizeRgb(string $value): string
    {
        $parts = preg_split('/[\s,]+/', trim($value)) ?: [];
        $parts = array_map(static fn (string $part): int => (int) $part, $parts);

        return implode(', ', array_slice($parts, 0, 3));
    }

    /**
     * @return array{level:string,scope:string,message:string}
     */
    private static function issue(string $level, string $scope, string $message): array
    {
        return ['level' => $level, 'scope' => $scope, 'message' => $message];
    }
}
