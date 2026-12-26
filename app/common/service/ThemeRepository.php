<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * 主题包仓库
 *
 * 主题分两层，职责不同，不要混在一个目录里：
 *
 *   public/statics/css/theme/        框架核心主题（随框架升级，不允许主题包改写）
 *     tokens.css                     令牌层：三层变量 + 明暗 + 侧栏 + 结构/材质契约
 *     palettes/{scheme}.css          内置配色包
 *     ui.css                         切换过渡 + 切换器 UI
 *     theme.css                      兼容聚合入口（@import 上列文件）
 *
 *   注意：核心不含任何材质 CSS。材质、场景与圆角/阴影属于具体主题包，
 *   由包的 styles 声明，切换包时动态加载/卸载。 *
 *   public/statics/themes/{id}/      主题包（目录即安装，纯文件、不写库）
 *     theme.json                     清单（字段见 README/教程）
 *     *.css                          追加样式，按 theme.json 的 styles 顺序加载
 *     preview.webp                   预览图（可选）
 *
 * 加载顺序（由 {@see self::renderStyleLinks()} 输出）：
 *   核心样式 → 激活包的 styles（后者覆盖前者，因此主题包不需要 !important 战争）
 *
 * 安全边界（重校验在 packs() 里，渲染路径只做必要判定）：
 *   - 包内禁止 .js / .php / .html 等可执行或可注入内容（只允许样式、图片、字体）；
 *   - 包总体积上限 {@see self::MAX_PACK_BYTES}；
 *   - styles / preview 必须落在包目录内（realpath 校验，防 `../` 越界）。
 *
 * 安装模型：**目录即安装**。没有安装记录、没有启用/禁用状态、不写任何数据库 ——
 * 手动把包目录复制到 public/statics/themes/{id}/，与后期在线安装器（下载 → 校验 →
 * 解压到同名目录）产出的文件树完全相同，效果一致。删目录即卸载。
 *
 * 两档读取，成本不同，别混用：
 *   - {@see self::active()} / {@see self::manifest()}  渲染路径：只读一个 theme.json，
 *     判定「目录存在 + JSON 合法 + contract 一致 + id 一致 + styles 文件存在」；
 *   - {@see self::packs()}                            诊断路径：递归遍历、体积上限、
 *     脚本禁令等重校验，只给 theme:verify（将来的列表 UI）用。
 * 这样每个请求不会去扫全部包，也无需进程内缓存 —— 手动复制在 FPM / Swoole 下都立即生效。
 */
final class ThemeRepository
{
    /** 清单契约版本：字段不兼容变化时 +1，旧包会被 theme:verify 判为不兼容 */
    public const CONTRACT_VERSION = 1;

    /** 内置包 id（无覆盖样式，等价于核心主题默认观感） */
    public const DEFAULT_ID = 'wise-default';

    /** 旧版全局材质配置键（仅用于升级期兼容读取，不再写入） */
    private const LEGACY_MATERIAL_KEY = 'system.theme_material';

    /** 包 id / 目录名规则：小写字母数字与短横线，2~32 位 */
    public const ID_PATTERN = '/^[a-z0-9][a-z0-9-]{1,31}$/';

    /** 包总体积上限（字节）：512 KB */
    public const MAX_PACK_BYTES = 524288;

    /** 主题包类型（展示与筛选用；不参与加载逻辑） */
    public const TYPES = ['palette', 'material', 'mixed'];

    /**
     * 核心样式表（顺序即层叠顺序）
     *
     * 模板不再逐行写 link，统一走 theme_css()，避免「加了配色包忘了改模板」。
     */
    public const CORE_STYLES = [
        'tokens.css',
        'palettes/blue.css',
        'palettes/green.css',
        'palettes/red.css',
        'palettes/purple.css',
        'ui.css',
    ];

    /**
     * 包内禁止的扩展名（脚本 / 模板类，防注入与越权执行）
     *
     * 其余扩展名（md/txt/json/图片/字体）允许存在，但不参与加载。
     */
    public const BLOCKED_EXT = [
        'js', 'mjs', 'cjs', 'php', 'phtml', 'phar', 'html', 'htm', 'xhtml',
        'sh', 'bat', 'cmd', 'ps1', 'exe', 'dll', 'wasm', 'jsp', 'asp', 'aspx',
    ];

    /** 预览图允许的扩展名 */
    public const PREVIEW_EXT = ['png', 'jpg', 'jpeg', 'webp', 'avif', 'gif', 'svg'];

    /**
     * 主题包根目录（绝对路径，带分隔符）
     */
    public static function root(): string
    {
        return rtrim(public_path(), '/\\') . DIRECTORY_SEPARATOR . 'statics'
            . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR;
    }

    /**
     * 核心主题目录（绝对路径，带分隔符）
     */
    public static function coreDir(): string
    {
        return rtrim(public_path(), '/\\') . DIRECTORY_SEPARATOR . 'statics'
            . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . 'theme' . DIRECTORY_SEPARATOR;
    }

    /**
     * 核心样式 URL（相对站点根）
     */
    public static function coreUrl(string $relative): string
    {
        return '/statics/css/theme/' . ltrim($relative, '/');
    }

    /**
     * 主题包内文件的 URL（相对站点根）
     */
    public static function packUrl(string $id, string $relative): string
    {
        return '/statics/themes/' . $id . '/' . ltrim($relative, '/');
    }

    /**
     * 扫描全部主题包并做完整校验（诊断路径）
     *
     * 会递归遍历包目录（体积统计、脚本禁令、realpath 越界检查），只适合
     * theme:verify / 主题列表这类低频调用；渲染路径请用 {@see self::active()}。
     * 不做进程内缓存：主题包是纯文件，手动复制或在线安装后应当立即生效。
     *
     * @return array<string, array{id:string, dir:string, manifest:array, errors:array<int, string>}>
     */
    public static function packs(): array
    {
        $root = self::root();
        if (!is_dir($root)) {
            return [];
        }

        $packs = [];
        foreach (@scandir($root) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $dir = $root . $name;
            if (!is_dir($dir)) {
                continue;
            }
            $packs[$name] = self::load($name, $dir);
        }
        ksort($packs);

        return $packs;
    }

    /**
     * 仅返回校验通过的主题包（id => 清单）
     *
     * @return array<string, array>
     */
    public static function all(): array
    {
        $valid = [];
        foreach (self::packs() as $id => $pack) {
            if (!$pack['errors']) {
                $valid[$id] = $pack['manifest'];
            }
        }

        return $valid;
    }

    /**
     * 轻量读取单个主题包清单（渲染路径用）
     *
     * 只做四项判定，不做递归遍历与体积检查：
     *   1. id 合规、目录存在、theme.json 存在且是合法 JSON；
     *   2. contract 与框架一致（避免加载不兼容清单）；
     *   3. id 与目录名一致（防止拷错目录名导致样式挂错）；
     *   4. styles 每个文件都是包内已存在的 .css。
     *
     * 任一不满足返回 null，调用方回退默认包 —— 主题问题不能白屏。
     * 返回清单 + `dir`（包绝对目录）。
     *
     * @return array|null
     */
    public static function manifest(string $id): ?array
    {
        if (!preg_match(self::ID_PATTERN, $id)) {
            return null;
        }

        $dir = self::root() . $id;
        $file = $dir . DIRECTORY_SEPARATOR . 'theme.json';
        if (!is_dir($dir) || !is_file($file)) {
            return null;
        }

        $decoded = json_decode((string) @file_get_contents($file), true);
        if (!is_array($decoded)) {
            return null;
        }

        $manifest = self::normalize($decoded, $id);
        if ($manifest['id'] !== $id || $manifest['contract'] !== self::CONTRACT_VERSION) {
            return null;
        }

        foreach ($manifest['styles'] as $relative) {
            if (str_contains($relative, '..') || !str_ends_with(strtolower($relative), '.css')) {
                return null;
            }
            $path = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (!is_file($path)) {
                return null;
            }
        }

        return $manifest + ['dir' => $dir];
    }

    /**
     * 归一化包 id（只做格式判定，不查目录）
     *
     * 供 ThemeService 在 Cookie / 保存接口入口处过滤非法值。
     *
     * @param mixed $id
     */
    public static function normalizeId(mixed $id): string
    {
        $id = is_string($id) ? trim($id) : '';

        return preg_match(self::ID_PATTERN, $id) === 1 ? $id : '';
    }

    /**
     * 当前生效的主题包
     *
     * 优先级与其他主题维度一致：
     *   客户端 Cookie（切换包时 JS 立即写入）> 当前用户覆盖 > 网站级配置 > 内置默认包。
     *
     * 返回的数组在清单基础上多一个 `dir`（包绝对目录），供加载样式用。
     *
     * @param array|null $clientOverrides 可选客户端覆盖（pack）
     * @return array
     */
    public static function active(?array $clientOverrides = null): array
    {
        $id = self::normalizeId($clientOverrides['pack'] ?? '');

        if ($id === '') {
            $id = self::clientPackFromCookie();
        }

        if ($id === '') {
            try {
                $isUser = ConfigService::currentAdminId() > 0;
                $id = self::normalizeId(ConfigService::get(
                    ThemeService::KEY_PACK,
                    '',
                    'system',
                    $isUser
                ));
                if ($id === '') {
                    $legacy = trim((string) ConfigService::get(
                        self::LEGACY_MATERIAL_KEY,
                        '',
                        'system',
                        $isUser
                    ));
                    if ($legacy === 'glass') {
                        $id = 'wise-glass';
                    }
                }
            } catch (\Throwable) {
                $id = self::DEFAULT_ID;
            }
        }

        if ($id !== '' && ($pack = self::manifest($id)) !== null) {
            return $pack;
        }

        if ($id !== self::DEFAULT_ID && ($pack = self::manifest(self::DEFAULT_ID)) !== null) {
            return $pack;
        }

        return self::fallback();
    }

    /**
     * 读取 Cookie 中客户端最近选择的主题包（兼容旧 material=glass 映射）
     */
    private static function clientPackFromCookie(): string
    {
        try {
            $raw = \think\facade\Cookie::get(ThemeService::COOKIE_KEY);
            if (!is_string($raw) || $raw === '') {
                return '';
            }
            $decoded = json_decode(rawurldecode($raw), true);
            if (!is_array($decoded)) {
                $decoded = json_decode($raw, true);
            }
            if (!is_array($decoded)) {
                return '';
            }

            $pack = self::normalizeId($decoded['pack'] ?? '');
            if ($pack === '' && (string) ($decoded['material'] ?? '') === 'glass') {
                return self::normalizeId('wise-glass');
            }

            return $pack;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 指定主题包的样式 URL（带版本号，包更新后浏览器不会吃旧缓存）
     *
     * @return array<int, string>
     */
    public static function packStyleUrls(string $id): array
    {
        $pack = self::manifest($id);

        return $pack === null ? [] : self::styleUrlsFromManifest($pack);
    }

    /**
     * 由已读取的清单生成样式 URL（避免重复读 theme.json）
     *
     * @param array $pack 含 dir / id / version / styles 的清单
     * @return array<int, string>
     */
    private static function styleUrlsFromManifest(array $pack): array
    {
        $dir = (string) ($pack['dir'] ?? '');
        $id = (string) ($pack['id'] ?? '');
        $urls = [];
        foreach ((array) ($pack['styles'] ?? []) as $relative) {
            $relative = trim((string) $relative);
            if ($relative === '' || $dir === '' || $id === '') {
                continue;
            }
            $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (!is_file($path)) {
                continue;
            }
            $urls[] = self::packUrl($id, $relative)
                . '?v=' . rawurlencode((string) ($pack['version'] ?? '') . '.' . (int) filemtime($path));
        }

        return $urls;
    }

    /**
     * 当前激活包的样式 URL
     *
     * @return array<int, string>
     */
    public static function activeStyleUrls(): array
    {
        try {
            $pack = self::active();
        } catch (\Throwable) {
            return [];
        }

        return self::styleUrlsFromManifest($pack);
    }

    /**
     * 前端切换器所需的包清单（id => name/styles）
     *
     * 走轻量 manifest()（只读每个包的一个 theme.json），避免每个页面渲染
     * 都触发递归体积/文件校验；清单不合法/目录缺失的包自然被跳过。
     *
     * @return array<string, array{name:string, styles:array<int,string>}>
     */
    public static function packsMap(): array
    {
        $root = self::root();
        if (!is_dir($root)) {
            return [];
        }

        $map = [];
        foreach (@scandir($root) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $manifest = self::manifest($name);
            if ($manifest === null) {
                continue;
            }
            $map[$name] = [
                'name'   => (string) ($manifest['name'] ?? $name),
                'styles' => self::styleUrlsFromManifest($manifest),
            ];
        }
        ksort($map);

        return $map;
    }

    /**
     * 主题设置页目录数据（只读）
     *
     * 返回全部校验通过的包，含预览图 URL、官方标记、支持的明暗/侧栏及中文标签。
     * 这是设置页/未来主题市场卡片列表的唯一数据源；不写库、不做安装状态。
     *
     * @return array<int, array{
     *     id:string, name:string, version:string, author:string, description:string,
     *     previewUrl:string, official:bool, is_default:bool, styles:array<int,string>,
     *     modes:array<int,string>, sidebars:array<int,string>,
     *     mode_labels:array<int,string>, sidebar_labels:array<int,string>
     * }>
     */
    public static function catalog(): array
    {
        $modeLabels = ['light' => '亮色', 'dark' => '暗色', 'auto' => '自动'];
        $sidebarLabels = ['auto' => '侧栏跟随', 'light' => '侧栏亮色', 'dark' => '侧栏深色'];

        $list = [];
        foreach (self::packs() as $id => $pack) {
            if ($pack['errors']) {
                continue;
            }
            $manifest = $pack['manifest'] + ['dir' => (string) $pack['dir']];
            $modes = array_values(array_intersect(
                is_array($manifest['supports']['modes'] ?? null) ? $manifest['supports']['modes'] : ThemeService::MODES,
                ThemeService::MODES
            ));
            $sidebars = array_values(array_intersect(
                is_array($manifest['supports']['sidebars'] ?? null) ? $manifest['supports']['sidebars'] : ThemeService::SIDEBARS,
                ThemeService::SIDEBARS
            ));

            $list[] = [
                'id'             => (string) $id,
                'name'           => (string) (($manifest['name'] ?? '') !== '' ? $manifest['name'] : $id),
                'version'        => (string) ($manifest['version'] ?? ''),
                'author'         => (string) ($manifest['author'] ?? ''),
                'description'    => (string) ($manifest['description'] ?? ''),
                'previewUrl'     => self::previewUrl($manifest),
                'official'       => !empty($manifest['official']),
                'is_default'     => $id === self::DEFAULT_ID,
                'styles'         => (array) ($manifest['styles'] ?? []),
                'modes'          => $modes,
                'sidebars'       => $sidebars,
                'mode_labels'    => array_values(array_map(
                    static fn (string $m): string => $modeLabels[$m] ?? $m,
                    $modes
                )),
                'sidebar_labels' => array_values(array_map(
                    static fn (string $m): string => $sidebarLabels[$m] ?? $m,
                    $sidebars
                )),
            ];
        }

        return $list;
    }

    /**
     * 主题包预览图 URL（带版本 + mtime cache-bust）；缺失或越界返回空串
     *
     * @param array $manifest
     */
    private static function previewUrl(array $manifest): string
    {
        $id = (string) ($manifest['id'] ?? '');
        $preview = trim((string) ($manifest['preview'] ?? ''));
        $dir = (string) ($manifest['dir'] ?? '');
        if ($id === '' || $preview === '' || $dir === '') {
            return '';
        }

        $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $preview);
        if (!is_file($path)) {
            return '';
        }

        return self::packUrl($id, $preview)
            . '?v=' . rawurlencode((string) ($manifest['version'] ?? '') . '.' . (int) filemtime($path));
    }

    /**
     * 模板辅助：输出全部主题样式 <link>
     *
     * 核心样式用全局资源版本号（AssetVersion，清缓存时自增）；
     * 主题包样式用「包版本 + 文件 mtime」，安装/升级后立即生效。
     *
     * @param string $indent 每行前缀，便于模板输出缩进
     */
    public static function renderStyleLinks(string $indent = ''): string
    {
        $version = rawurlencode((string) AssetVersion::get());

        $lines = [
            $indent . '<!-- 主题：令牌 → 配色 → 切换器 UI → 当前主题包（顺序即层叠顺序；由 theme_css() 输出） -->',
        ];
        foreach (self::CORE_STYLES as $relative) {
            $lines[] = $indent . '<link rel="stylesheet" href="'
                . htmlspecialchars(self::coreUrl($relative), ENT_QUOTES, 'UTF-8')
                . '?v=' . $version . '">';
        }
        $pack = self::active();
        $packId = (string) ($pack['id'] ?? self::DEFAULT_ID);
        foreach (self::styleUrlsFromManifest($pack) as $url) {
            $lines[] = $indent . '<link rel="stylesheet" data-ws-theme-pack="'
                . htmlspecialchars($packId, ENT_QUOTES, 'UTF-8') . '" href="'
                . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">';
        }

        return implode("\n", $lines);
    }

    /**
     * 兜底清单：主题包目录整体缺失时也要能出样式（只输出核心样式）
     *
     * @return array
     */
    private static function fallback(): array
    {
        return [
            'id'          => self::DEFAULT_ID,
            'name'        => '默认主题',
            'version'     => '0.0.0',
            'contract'    => self::CONTRACT_VERSION,
            'type'        => 'mixed',
            'author'      => '',
            'description' => '',
            'preview'     => '',
            'official'    => false,
            'styles'      => [],
            'requires'    => [],
            'supports'    => [],
            'dir'         => '',
        ];
    }

    /**
     * 加载单个包目录（读清单 + 校验），错误不抛出，交给 theme:verify / 列表展示
     *
     * @return array{id:string, dir:string, manifest:array, errors:array<int, string>}
     */
    private static function load(string $name, string $dir): array
    {
        $errors = [];
        $manifest = [];

        $file = $dir . DIRECTORY_SEPARATOR . 'theme.json';
        if (!is_file($file)) {
            $errors[] = '缺少 theme.json';
        } else {
            $decoded = json_decode((string) @file_get_contents($file), true);
            if (!is_array($decoded)) {
                $errors[] = 'theme.json 不是合法的 JSON 对象';
            } else {
                $manifest = self::normalize($decoded, $name);
                $errors = self::validate($name, $dir, $manifest);
            }
        }

        if (!$manifest) {
            $manifest = self::normalize([], $name);
        }

        return [
            'id'       => $name,
            'dir'      => $dir,
            'manifest' => $manifest,
            'errors'   => $errors,
        ];
    }

    /**
     * 补齐清单默认值，保证下游不用做 isset 判断
     */
    private static function normalize(array $raw, string $name): array
    {
        $styles = [];
        foreach ((array) ($raw['styles'] ?? []) as $item) {
            if (is_string($item) && trim($item) !== '') {
                $styles[] = trim($item);
            }
        }

        return [
            'id'          => (string) ($raw['id'] ?? $name),
            'name'        => (string) ($raw['name'] ?? ''),
            'version'     => (string) ($raw['version'] ?? ''),
            'contract'    => is_numeric($raw['contract'] ?? null) ? (int) $raw['contract'] : 0,
            'type'        => (string) ($raw['type'] ?? 'mixed'),
            'author'      => (string) ($raw['author'] ?? ''),
            'description' => (string) ($raw['description'] ?? ''),
            'preview'     => (string) ($raw['preview'] ?? ''),
            'official'    => !empty($raw['official']),
            'styles'      => $styles,
            'requires'    => is_array($raw['requires'] ?? null) ? $raw['requires'] : [],
            'supports'    => is_array($raw['supports'] ?? null) ? $raw['supports'] : [],
        ];
    }

    /**
     * 清单与目录校验
     *
     * @return array<int, string> 错误信息（空数组 = 通过）
     */
    private static function validate(string $name, string $dir, array $m): array
    {
        $errors = [];

        if (!preg_match(self::ID_PATTERN, $name)) {
            $errors[] = '目录名不合法：只允许小写字母 / 数字 / 短横线，2~32 位';
        }
        if ($m['id'] !== $name) {
            $errors[] = sprintf('id 必须与目录名一致（id=%s，目录=%s）', $m['id'], $name);
        }
        if ($m['name'] === '') {
            $errors[] = '缺少 name';
        }
        if (!preg_match('/^\d+\.\d+\.\d+$/', $m['version'])) {
            $errors[] = 'version 必须是 x.y.z（如 1.0.0）';
        }
        if ($m['contract'] !== self::CONTRACT_VERSION) {
            $errors[] = sprintf('contract 必须为 %d（当前为 %d）', self::CONTRACT_VERSION, $m['contract']);
        }
        if (!in_array($m['type'], self::TYPES, true)) {
            $errors[] = 'type 必须是 ' . implode(' / ', self::TYPES);
        }

        $modes = $m['supports']['modes'] ?? [];
        $sidebars = $m['supports']['sidebars'] ?? [];
        if (!is_array($modes) || array_diff($modes, ThemeService::MODES)) {
            $errors[] = 'supports.modes 只允许：' . implode(' / ', ThemeService::MODES);
        }
        if (!is_array($sidebars) || array_diff($sidebars, ThemeService::SIDEBARS)) {
            $errors[] = 'supports.sidebars 只允许：' . implode(' / ', ThemeService::SIDEBARS);
        }

        foreach ($m['styles'] as $relative) {
            if (str_contains($relative, '..') || !str_ends_with(strtolower($relative), '.css')) {
                $errors[] = sprintf('styles 非法路径（只允许包内 .css）：%s', $relative);
                continue;
            }
            if (!self::isInside($dir, $relative)) {
                $errors[] = sprintf('styles 文件不存在或越出包目录：%s', $relative);
            }
        }

        if ($m['preview'] !== '') {
            $ext = strtolower(pathinfo($m['preview'], PATHINFO_EXTENSION));
            if (str_contains($m['preview'], '..') || !in_array($ext, self::PREVIEW_EXT, true)) {
                $errors[] = sprintf('preview 必须是包内图片（%s）：%s', implode('/', self::PREVIEW_EXT), $m['preview']);
            } elseif (!self::isInside($dir, $m['preview'])) {
                $errors[] = sprintf('preview 文件不存在或越出包目录：%s', $m['preview']);
            }
        }

        $total = 0;
        foreach (self::files($dir) as $file) {
            $relative = ltrim(str_replace($dir, '', $file), '/\\');
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $total += (int) @filesize($file);

            if ($relative === 'theme.json') {
                continue;
            }
            if (in_array($ext, self::BLOCKED_EXT, true)) {
                $errors[] = sprintf('主题包不允许包含脚本/模板文件：%s', $relative);
            }
        }
        if ($total > self::MAX_PACK_BYTES) {
            $errors[] = sprintf(
                '主题包体积 %d KB 超过上限 %d KB',
                (int) ceil($total / 1024),
                (int) (self::MAX_PACK_BYTES / 1024)
            );
        }

        return $errors;
    }

    /**
     * relative 解析后是否仍位于 base 目录内（防 `../` 与符号链接逃逸）
     */
    private static function isInside(string $base, string $relative): bool
    {
        $baseReal = realpath($base);
        $target = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $targetReal = realpath($target);

        if ($baseReal === false || $targetReal === false) {
            return false;
        }

        return $targetReal === $baseReal
            || str_starts_with($targetReal, rtrim($baseReal, '/\\') . DIRECTORY_SEPARATOR);
    }

    /**
     * 递归列出包内文件（绝对路径）
     *
     * @return array<int, string>
     */
    private static function files(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
