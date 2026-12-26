<?php

declare(strict_types=1);

namespace wise\plugin\tests;

use PHPUnit\Framework\TestCase;
use wise\plugin\config\PluginConfigSchema;

/**
 * 插件配置 schema 归一化测试。
 *
 * 守住三条：
 *  1. tab 数组能摊平为字段表，数组顺序即展示顺序（没有 sort）；
 *  2. tab / group 只是容器，不参与取值，内部标识由序号生成；
 *  3. 旧的平铺写法继续可用，不能被数组结构判定误伤。
 */
class PluginConfigSchemaTest extends TestCase
{
    public function testTabArrayFlattensWithGeneratedIds(): void
    {
        $schema = PluginConfigSchema::normalize($this->tabArrayConfig());

        $this->assertSame(['site_name', 'list_rows', 'feed_enable'], array_keys($schema));

        $this->assertSame('tab-1', $schema['site_name']['tab']);
        $this->assertSame('group-1-1', $schema['site_name']['group']);
        $this->assertSame('我的网站', $schema['site_name']['value']);

        $this->assertSame('tab-2', $schema['feed_enable']['tab']);
        $this->assertSame('group-2-1', $schema['feed_enable']['group']);
        $this->assertSame('boolean', $schema['feed_enable']['type']);
        $this->assertTrue($schema['feed_enable']['value']);
    }

    public function testItemsOrderIsDeclarationOrder(): void
    {
        $schema = PluginConfigSchema::normalize([
            [
                'groups' => [[
                    'items' => [
                        'b_item' => ['type' => 'number'],
                        'a_item' => ['type' => 'number'],
                        'c_item' => ['type' => 'number'],
                    ],
                ]],
            ],
        ]);

        $this->assertSame(['b_item', 'a_item', 'c_item'], array_keys($schema));
    }

    public function testFieldLevelTabGroupAndSortAreIgnored(): void
    {
        $schema = PluginConfigSchema::normalize([
            [
                'groups' => [[
                    'items' => [
                        'page_size' => ['type' => 'number', 'tab' => 'x', 'group' => 'y', 'sort' => 99],
                    ],
                ]],
            ],
        ]);

        $this->assertSame('tab-1', $schema['page_size']['tab']);
        $this->assertSame('group-1-1', $schema['page_size']['group']);
    }

    public function testSingleTabAndGroupWithoutTitleAreHidden(): void
    {
        $meta = PluginConfigSchema::extractMeta([
            ['groups' => [['items' => ['enable' => ['type' => 'boolean']]]]],
        ]);

        $this->assertTrue($meta['tabs']['tab-1']['hidden'], '仅一个 tab 且 title 为空 → 不显示 tab 栏');
        $this->assertTrue($meta['groups']['group-1-1']['hidden'], '仅一个分区且 title 为空 → 不显示分区标题');
    }

    public function testSingleTabAndGroupWithTitleAreVisible(): void
    {
        $meta = PluginConfigSchema::extractMeta([
            [
                'title'  => '站点设置',
                'groups' => [['title' => '基础设置', 'items' => ['enable' => ['type' => 'boolean']]]],
            ],
        ]);

        $this->assertFalse($meta['tabs']['tab-1']['hidden']);
        $this->assertSame('站点设置', $meta['tabs']['tab-1']['title']);
        $this->assertFalse($meta['groups']['group-1-1']['hidden']);
        $this->assertSame('基础设置', $meta['groups']['group-1-1']['title']);
    }

    public function testMultipleTabsAndGroupsWithoutTitlesGetAutoLabels(): void
    {
        $meta = PluginConfigSchema::extractMeta([
            ['groups' => [['items' => ['a' => ['type' => 'string']]], ['items' => ['b' => ['type' => 'string']]]]],
            ['groups' => [['items' => ['c' => ['type' => 'string']]]]],
        ]);

        $this->assertFalse($meta['tabs']['tab-1']['hidden']);
        $this->assertSame('Tab 1', $meta['tabs']['tab-1']['title']);
        $this->assertSame('Tab 2', $meta['tabs']['tab-2']['title']);
        $this->assertSame('Group 1', $meta['groups']['group-1-1']['title']);
        $this->assertSame('Group 2', $meta['groups']['group-1-2']['title']);
    }

    public function testGroupsMustBeArray(): void
    {
        $single = PluginConfigSchema::normalize([
            ['groups' => [['items' => ['a' => ['type' => 'string']]]]],
        ]);
        $multi = PluginConfigSchema::normalize([
            ['groups' => [
                ['items' => ['a' => ['type' => 'string']]],
                ['items' => ['b' => ['type' => 'string']]],
            ]],
        ]);

        $this->assertSame(['a'], array_keys($single));
        $this->assertSame(['a', 'b'], array_keys($multi));
    }

    public function testObjectGroupsIsRejected(): void
    {
        $schema = PluginConfigSchema::normalize([
            ['groups' => ['items' => ['a' => ['type' => 'string']]]],
        ]);

        $this->assertSame([], $schema, 'groups 必须是数组，单对象写法不再接受（由 plugin:audit 报错）');
    }

    public function testSingleTabObjectWithoutOuterArrayIsAccepted(): void
    {
        $schema = PluginConfigSchema::normalize([
            'groups' => [['items' => ['enable' => ['type' => 'boolean']]]],
        ]);

        $this->assertArrayHasKey('enable', $schema);
        $this->assertSame('tab-1', $schema['enable']['tab']);
    }

    public function testGroupsIsRequired(): void
    {
        $schema = PluginConfigSchema::normalize([
            ['items' => ['enable' => ['type' => 'boolean']]],
        ]);

        $this->assertSame([], $schema, '没有 groups 的 tab 不产生任何字段（由 plugin:audit 报错）');
    }

    public function testExtractMetaIsEmptyForLegacyConfig(): void
    {
        $meta = PluginConfigSchema::extractMeta([
            'site_name' => ['type' => 'string', 'tab' => 'basic', 'group' => 'basic'],
        ]);

        $this->assertSame(['tabs' => [], 'groups' => []], $meta);
    }

    public function testLegacyFlatConfigStillNormalized(): void
    {
        $schema = PluginConfigSchema::normalize([
            'site_name' => ['type' => 'string', 'tab' => 'basic', 'group' => 'basic', 'value' => 'x'],
        ]);

        $this->assertArrayHasKey('site_name', $schema);
        $this->assertSame('basic', $schema['site_name']['tab']);
        $this->assertSame('basic', $schema['site_name']['group']);
    }

    public function testLegacyListConfigStillNormalized(): void
    {
        $schema = PluginConfigSchema::normalize([
            ['name' => 'enable', 'type' => 'radio', 'value' => '1', 'options' => ['1' => '启用']],
        ]);

        $this->assertArrayHasKey('enable', $schema);
        $this->assertSame('radio', $schema['enable']['type']);
        $this->assertSame('1', $schema['enable']['value']);
    }

    public function testConfigFieldNamedTabsIsNotMistakenForTabArray(): void
    {
        $schema = PluginConfigSchema::normalize([
            'tabs' => ['type' => 'number', 'title' => '标签页数量', 'value' => 3],
        ]);

        $this->assertArrayHasKey('tabs', $schema);
        $this->assertSame('number', $schema['tabs']['type']);
    }

    public function testConfigFieldNamedGroupsIsNotMistakenForTabList(): void
    {
        $schema = PluginConfigSchema::normalize([
            'groups' => ['type' => 'string', 'title' => '分组数量', 'value' => '3'],
        ]);

        $this->assertArrayHasKey('groups', $schema);
        $this->assertSame('string', $schema['groups']['type']);
    }

    public function testReservedAndInvalidKeysAreSkipped(): void
    {
        $schema = PluginConfigSchema::normalize([
            ['groups' => [['items' => [
                '__state'    => ['type' => 'string'],
                'bad_type'   => ['type' => 'unknown'],
                'not_object' => 'oops',
                'good'       => ['type' => 'number'],
            ]]]],
        ]);

        $this->assertSame(['bad_type', 'good'], array_keys($schema));
        $this->assertSame('string', $schema['bad_type']['type'], '未知 type 降级为 string');
    }

    /**
     * 两个 tab，每个 tab 各有一个分区。
     *
     * @return array<int, array<string, mixed>>
     */
    private function tabArrayConfig(): array
    {
        return [
            [
                'title'  => '站点设置',
                'groups' => [
                    [
                        'title' => '基础设置',
                        'items' => [
                            'site_name' => ['type' => 'string', 'title' => '站点名称', 'value' => '我的网站'],
                            'list_rows' => ['type' => 'number', 'title' => '每页条数', 'value' => 15],
                        ],
                    ],
                ],
            ],
            [
                'title'  => '接口输出',
                'groups' => [
                    [
                        'items' => [
                            'feed_enable' => ['type' => 'boolean', 'title' => '开启订阅', 'value' => true],
                        ],
                    ],
                ],
            ],
        ];
    }
}
