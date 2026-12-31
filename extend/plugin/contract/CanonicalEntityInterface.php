<?php

declare(strict_types=1);

namespace plugin\contract;

use think\Request;

/**
 * 实体级常规插件 URL 归一提供者（301 契约）
 *
 * 插件只回答三个问题：
 *   1. 这个请求对应哪个实体？（解析不到就返回 null，不跳）
 *   2. 实体属于哪个业务站点？（site_id，0 = 插件默认首页）
 *   3. 实体在空间内的相对路径是什么？（不含域名与前缀）
 *
 * 域名、前缀、绝对地址一律由 wise-url 的 `wise_url_*()` 按 `app + site_id` 合成；
 * provider 不读 `url_space['prefix']`，也不拼 URL。
 */
interface CanonicalEntityInterface
{
    /**
     * 从常规插件 URL 请求解析实体；null = 不归一（实体不存在 / 跨空间 / 参数不足）
     *
     * @return array<string, mixed>|null
     */
    public function fromRequest(Request $request): ?array;

    /**
     * 实体所属业务站点 id（= 插件内部站点；0 = 插件默认首页）
     *
     * @param array<string, mixed> $entity
     */
    public function siteId(array $entity): int;

    /**
     * 实体在空间内的相对路径（不含前缀，支持空串 = 空间首页）
     *
     * @param array<string, mixed> $entity
     */
    public function path(array $entity): string;

    /**
     * 目标 URL 的查询参数
     *
     * @param array<string, mixed> $entity
     * @return array<string, mixed>
     */
    public function query(array $entity): array;
}
