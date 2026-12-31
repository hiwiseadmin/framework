<?php

declare(strict_types=1);

namespace wise\plugin\config;

/**
 * 插件配置 Schema 归一化器。
 *
 * 职责：把 manifest.json 中形态各异的 config 声明，收敛成统一结构，
 * 并提供默认值提取、写入值校验与必填校验。
 *
 * 规范写法：`config` 是 **tab 数组**，数组顺序即展示顺序（没有 sort）：
 *
 * ```json
 * "config": [
 *     {
 *         "title": "站点设置",
 *         "groups": [
 *             {
 *                 "title": "基础设置",
 *                 "items": {
 *                     "site_name": { "type": "string", "title": "站点名称", "value": "我的网站" }
 *                 }
 *             }
 *         ]
 *     }
 * ]
 * ```
 *
 * 展示规则（由 {@see PluginConfigForm} 执行）：
 *   - tab：仅 1 个且 title 为空 → 不渲染 tab 栏；仅 1 个且有 title → 渲染单标签页；
 *     多于 1 个且 title 为空 → 标签名自动取 `Tab N`。
 *   - group：`groups` 必填且必须是数组（只有一个分区也写数组）；显示规则同 tab ——
 *     单分区空 title 不显示分区标题，多分区空 title 自动取 `Group N`。
 *
 * tab / group 只是展示层容器，**不参与配置取值**；内部标识由序号生成
 * （`tab-1`、`group-1-2`），不需要作者声明 key。
 *
 * 兼容的旧写法（平铺，字段自带 tab/group）：
 *   A. 对象 map + value：  "config": {"key": {"type":"string","title":"x","value":"y"}}
 *   B. 数组 list + name：  "config": [{"name":"enable","type":"radio","value":"1"}]
 *   C. 对象 map + default："config": {"cache_time": {"type":"number","default":3600}}
 * 旧写法继续可用（存量插件与第三方包），但 `plugin:audit` 会提示迁移。
 *
 * 归一化后的字段结构：
 *   [
 *       '配置键' => [
 *           'key'      => string  配置键
 *           'type'     => string  表单类型（见 TYPES）
 *           'title'    => string  显示标题
 *           'value'    => mixed   默认值
 *           'options'  => array   选项（select/radio/checkbox 用）
 *           'tips'     => string  说明文字
 *           'required' => bool    是否必填
 *           'tab'      => string  内部标签页标识（tab-N；旧写法取字段级 tab）
 *           'group'    => string  内部分区标识（group-N-M；旧写法取字段级 group）
 *           'sort'     => int     展示顺序（数组结构由位置生成）
 *       ]
 *   ]
 *
 * 设计约束：本类不依赖框架容器、不触碰数据库，保持纯静态以便直接单测。
 */
class PluginConfigSchema
{
    /**
     * 保留键前缀。
     *
     * 以该前缀开头的键属于框架内部状态（如 PluginStateManager 写入的
     * __state.enabled / __state.installed），不参与业务配置的读写。
     */
    public const RESERVED_PREFIX = '__';

    /**
     * 支持的表单字段类型。
     *
     * 注意：'boolean' 与 'switch' 等价，二者均渲染为开关、均校验为 bool。
     * 保留 'boolean' 是因为存量 manifest（wisecms / shortlink / wiseeditor /
     * workflowdemo 共 6 处）已在使用该写法，不可简单降级为 string ——
     * 否则布尔默认值 true 会被强转为字符串 "1"，语义丢失。
     */
    public const TYPES = [
        'string', 'text', 'textarea', 'number', 'select', 'radio',
        'checkbox', 'switch', 'boolean', 'color', 'date', 'editor', 'image', 'array',
    ];

    /**
     * 布尔型字段类型（渲染为开关，值恒为 bool）。
     */
    public const BOOL_TYPES = ['switch', 'boolean'];

    /**
     * 自动生成的标签页 / 分区标题前缀（title 为空且存在多个时使用）。
     */
    public const TAB_LABEL_PREFIX   = 'Tab ';
    public const GROUP_LABEL_PREFIX = 'Group ';

    /**
     * 归一化 manifest 的 config 字段。
     *
     * 非法声明（键名为空、定义非数组、保留键）会被静默跳过，
     * 未知 type 降级为 string，保证输出结构始终可用。
     *
     * @param array $raw manifest.json 的 config 原值（tab 数组 / 平铺 map / 平铺 list / 空数组）
     * @return array<string, array> 归一化 schema（键为配置键，顺序即展示顺序）
     */
    public static function normalize(array $raw): array
    {
        if (self::isTabList($raw)) {
            return self::normalizeTabList($raw);
        }

        $fields = [];

        foreach ($raw as $key => $def) {
            // 形态 B：数组 list，键名藏在 name 字段里
            if (is_int($key) && is_array($def)) {
                $key = (string) ($def['name'] ?? '');
            }

            // 跳过非法声明：键名为空、定义非数组、保留键
            if ($key === '' || !is_array($def) || self::isReserved($key)) {
                continue;
            }

            $key = (string) $key;

            // 展示层级：tab（标签页，可空 = 不分组到标签页）> group（标签页内的分区）
            $fields[$key] = self::normalizeField(
                $key,
                $def,
                (string) ($def['tab'] ?? ''),
                (string) ($def['group'] ?? 'default'),
                (int) ($def['sort'] ?? 0)
            );
        }

        // 同一 tab + 同组内按 sort 升序，其余按 tab/组名升序
        uasort($fields, static fn (array $a, array $b): int =>
            [$a['tab'], $a['group'], $a['sort'], $a['key']] <=> [$b['tab'], $b['group'], $b['sort'], $b['key']]);

        return $fields;
    }

    /**
     * 判断 config 声明是否为「tab 数组」结构。
     *
     * 兼容两种书写：顶层直接是数组（多个 tab），或单个 tab 对象（省略外层数组）。
     * 旧写法里的配置项定义一定带 `type`，据此与「tab 容器」区分。
     */
    public static function isTabList(array $raw): bool
    {
        if ($raw === []) {
            return false;
        }

        if (!array_is_list($raw)) {
            return self::looksLikeTab($raw);
        }

        foreach ($raw as $tab) {
            if (is_array($tab) && self::looksLikeTab($tab)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断一个对象是否像「tab 容器」。
     *
     * 旧平铺写法里可能存在名为 `groups` / `items` 的配置项（字段定义必带 `type`），
     * 因此同时要求：没有 `type`，且 `groups` 是分区容器（不是字段定义）。
     */
    protected static function looksLikeTab(array $tab): bool
    {
        if (array_key_exists('type', $tab)) {
            return false;
        }

        if (!array_key_exists('groups', $tab)) {
            return array_key_exists('items', $tab) && is_array($tab['items']);
        }

        $groups = $tab['groups'];

        if (!is_array($groups) || array_key_exists('type', $groups)) {
            return false;
        }

        if (array_is_list($groups)) {
            return $groups !== [] && is_array($groups[0]);
        }

        // 单对象 groups 已不支持，但仍识别为 tab 容器，交给 plugin:audit 报「必须是数组」
        return array_key_exists('items', $groups) || array_key_exists('title', $groups);
    }

    /**
     * 提取 tab / group 的展示元数据（标题、顺序、是否隐藏标题）。
     *
     * 输出形态与旧的 `config_tabs` / `config_groups` 一致（`{key: {title, sort, hidden}}`），
     * 供 {@see \wise\plugin\config\PluginConfigForm::render()} 直接消费：
     *   - `hidden = true` → 该容器不显示（单 tab / 单 group 且 title 为空）；
     *   - 多容器且 title 为空 → 标题自动生成 `Tab N` / `Group N`。
     *
     * @param array $raw manifest.json 的 config 原值
     * @return array{tabs: array<string, array{title?:string,sort:int,hidden:bool}>, groups: array<string, array{title?:string,sort:int,hidden:bool}>}
     */
    public static function extractMeta(array $raw): array
    {
        if (!self::isTabList($raw)) {
            return ['tabs' => [], 'groups' => []];
        }

        $tabList  = array_values(array_filter(self::tabList($raw), 'is_array'));
        $tabCount = count($tabList);

        $tabs   = [];
        $groups = [];

        foreach ($tabList as $tabIndex => $tab) {
            $tabNo  = $tabIndex + 1;
            $tabKey = 'tab-' . $tabNo;
            $title  = self::titleOf($tab);

            if ($tabCount > 1) {
                $tabs[$tabKey] = [
                    'title'  => $title !== '' ? $title : self::TAB_LABEL_PREFIX . $tabNo,
                    'sort'   => $tabNo * 10,
                    'hidden' => false,
                ];
            } else {
                $tabs[$tabKey] = ['sort' => 10, 'hidden' => $title === ''];
                if ($title !== '') {
                    $tabs[$tabKey]['title'] = $title;
                }
            }

            $groupList  = array_values(self::groupsOf($tab));
            $groupCount = count($groupList);

            foreach ($groupList as $groupIndex => $group) {
                $groupNo  = $groupIndex + 1;
                $groupKey = 'group-' . $tabNo . '-' . $groupNo;
                $gTitle   = self::titleOf($group);

                if ($groupCount > 1) {
                    $groups[$groupKey] = [
                        'title'  => $gTitle !== '' ? $gTitle : self::GROUP_LABEL_PREFIX . $groupNo,
                        'sort'   => $groupNo * 10,
                        'hidden' => false,
                    ];
                } else {
                    $groups[$groupKey] = ['sort' => 10, 'hidden' => $gTitle === ''];
                    if ($gTitle !== '') {
                        $groups[$groupKey]['title'] = $gTitle;
                    }
                }
            }
        }

        return ['tabs' => $tabs, 'groups' => $groups];
    }

    /**
     * 取 tab 容器列表（兼容省略外层数组的单 tab 对象）。
     *
     * @return array<int, array>
     */
    public static function tabList(array $raw): array
    {
        return array_is_list($raw) ? $raw : [$raw];
    }

    /**
     * 取一个 tab 下的分区列表。
     *
     * `groups` 必填且必须是数组（只有一个分区也写数组），保证结构统一。
     *
     * @return array<int, array>
     */
    public static function groupsOf(array $tab): array
    {
        $groups = $tab['groups'] ?? null;

        if (!is_array($groups) || !array_is_list($groups) || $groups === []) {
            return [];
        }

        return array_values(array_filter($groups, 'is_array'));
    }

    /**
     * 取一个分区下的配置项集合。
     *
     * @return array
     */
    public static function itemsOf(array $group): array
    {
        $items = $group['items'] ?? null;

        return is_array($items) ? $items : [];
    }

    /**
     * 归一化 tab 数组结构。
     *
     * tab / group 的位置即展示顺序与内部标识，忽略字段级的 `tab` / `group` / `sort`。
     *
     * @param array $raw tab 数组（已由 {@see self::isTabList()} 判定）
     * @return array<string, array>
     */
    protected static function normalizeTabList(array $raw): array
    {
        $fields = [];

        foreach (array_values(array_filter(self::tabList($raw), 'is_array')) as $tabIndex => $tab) {
            $tabNo  = $tabIndex + 1;
            $tabKey = 'tab-' . $tabNo;

            foreach (array_values(self::groupsOf($tab)) as $groupIndex => $group) {
                $groupNo  = $groupIndex + 1;
                $groupKey = 'group-' . $tabNo . '-' . $groupNo;

                $items = [];
                $order = 0;

                foreach (self::itemsOf($group) as $key => $def) {
                    $order += 10;

                    if (is_int($key) && is_array($def)) {
                        $key = (string) ($def['name'] ?? '');
                    }

                    $key = (string) $key;
                    if ($key === '' || !is_array($def) || self::isReserved($key)) {
                        continue;
                    }

                    $items[$key] = self::normalizeField($key, $def, $tabKey, $groupKey, $order);
                }

                foreach ($items as $key => $field) {
                    $fields[$key] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * 读取容器声明的标题（去空白）。
     */
    protected static function titleOf(array $def): string
    {
        $title = $def['title'] ?? null;

        return is_scalar($title) ? trim((string) $title) : '';
    }

    /**
     * 把单个字段定义归一化为统一结构。
     *
     * @param string $key   配置键
     * @param array  $def   manifest 中的字段定义
     * @param string $tab   所属标签页
     * @param string $group 所属分区
     * @param int    $sort  排序值
     * @return array
     */
    protected static function normalizeField(string $key, array $def, string $tab, string $group, int $sort): array
    {
        $type = (string) ($def['type'] ?? 'string');
        if (!in_array($type, self::TYPES, true)) {
            $type = 'string';
        }

        return [
            'key'      => $key,
            'type'     => $type,
            'title'    => (string) ($def['title'] ?? $key),
            // 默认值：value 优先，回退 default，再回退类型零值
            'value'    => $def['value'] ?? $def['default'] ?? self::emptyValue($type),
            'options'  => (array) ($def['options'] ?? []),
            'tips'     => (string) ($def['tips'] ?? $def['description'] ?? ''),
            'required' => (bool) ($def['required'] ?? false),
            'tab'      => $tab,
            'group'    => $group,
            'sort'     => $sort,
        ];
    }

    /**
     * 提取 schema 中的默认值映射。
     *
     * @param array $schema 已归一化的 schema
     * @return array<string, mixed>
     */
    public static function defaults(array $schema): array
    {
        return array_map(static fn (array $field): mixed => $field['value'], $schema);
    }

    /**
     * 按字段类型校验并强转待写入的值。
     *
     * 策略是「收敛」而非「拒绝」：非法值回退到该字段的默认值，
     * 保证存储层数据始终类型正确，避免脏值流入业务代码。
     *
     * @param array $field 单个归一化字段定义
     * @param mixed $value 待写入值
     * @return mixed 校验后的值
     */
    public static function validate(array $field, mixed $value): mixed
    {
        switch ($field['type']) {
            case 'number':
                return is_numeric($value) ? $value + 0 : ($field['value'] + 0);

            case 'switch':
            case 'boolean':
                // 表单未勾选时不提交，故 null 视为 false
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);

            case 'checkbox':
                $value = is_array($value)
                    ? array_values($value)
                    : ($value === '' || $value === null ? [] : [$value]);
                // 仅保留 options 中声明过的选项，防止注入任意值
                $allowed = array_map('strval', array_keys($field['options']));
                return array_values(array_intersect(array_map('strval', $value), $allowed));

            case 'select':
            case 'radio':
                $value = (string) $value;
                return array_key_exists($value, $field['options']) ? $value : (string) $field['value'];

            case 'array':
                return is_array($value) ? $value : (array) $field['value'];

            default:
                return is_scalar($value) ? (string) $value : (string) $field['value'];
        }
    }

    /**
     * 校验必填项。
     *
     * @param array $schema 已归一化的 schema
     * @param array $values 待保存的值（键为配置键）
     * @return string[] 缺失的必填字段标题列表，为空表示校验通过
     */
    public static function validateRequired(array $schema, array $values): array
    {
        $missing = [];

        foreach ($schema as $key => $field) {
            if (empty($field['required'])) {
                continue;
            }

            $value = $values[$key] ?? null;
            if ($value === null || $value === '' || $value === [] || $value === false) {
                $missing[] = $field['title'];
            }
        }

        return $missing;
    }

    /**
     * 判断给定键是否为框架保留键。
     *
     * @param string $key 配置键
     * @return bool true 表示是保留键，禁止业务读写
     */
    public static function isReserved(string $key): bool
    {
        return str_starts_with($key, self::RESERVED_PREFIX);
    }

    /**
     * 按类型返回零值。
     *
     * @param string $type 已校验过的类型
     * @return mixed
     */
    protected static function emptyValue(string $type): mixed
    {
        return match ($type) {
            'number'            => 0,
            'switch', 'boolean' => false,
            'checkbox', 'array' => [],
            default             => '',
        };
    }
}
