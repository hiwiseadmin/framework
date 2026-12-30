<?php

declare(strict_types=1);

namespace plugin\attribute;

/**
 * 声明「该前台方法存在 URL 空间的规范地址」（实体级简化写法）
 *
 * 用法：
 *   #[CanonicalEntity(MyEntityProvider::class)]
 *   public function detail($slug = '') { }
 *
 * - 不写路径模板，路径由 provider 按实体给出（只含前缀之后的部分）；
 * - 不需要类级 provider：空间按 `app + site_id` 由 wise-url 查表定位；
 * - 目标 URL 由 `wise_url_entry()` 合成，插件不读 prefix、不拼域名。
 *
 * 未声明本注解的方法一律不跳转，新增方法默认安全。
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class CanonicalEntity
{
    /**
     * @param string $provider 实现 {@see \plugin\contract\CanonicalEntityInterface} 的类名
     */
    public function __construct(public string $provider)
    {
    }
}
