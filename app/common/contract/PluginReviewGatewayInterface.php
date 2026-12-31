<?php
declare(strict_types=1);

namespace app\common\contract;

/**
 * 插件评价网关（宿主实现）
 *
 * 后台插件中心的「评价」入口需要调用外部评价服务，但框架侧不应认识
 * 任何具体市场（URL、字段、鉴权）。本契约只表达「查状态 / 提交」两件事，
 * 由宿主在 `extend/host/` 实现并在子域服务（PluginService::register）绑定。
 *
 * 返回结构统一为：
 *   ['ok' => bool, 'auth_required' => bool, 'message' => string, 'data' => array]
 * 当 `auth_required === true` 时，`data` 可携带服务端决定的鉴权语义：
 *   `auth_action`（`input_token` / `none`）、`reason`（`token_missing` / `token_invalid` /
 *   `token_expired` / `token_revoked` / `scope_denied` / `member_frozen`）、`required_scope`。
 * 控制器据此映射成功 / 失败 / 需要令牌，不解析任何第三方响应。
 */
interface PluginReviewGatewayInterface
{
    /**
     * 查询评价资格与「我的评价」
     *
     * @param string $ident    插件标识（manifest identifier）
     * @param int    $pluginId 市场插件主键（可选；提供时直接使用，缺省由实现按 ident 解析）
     *
     * @return array{ok:bool, auth_required:bool, message:string, data:array<string,mixed>}
     */
    public function status(string $ident, int $pluginId = 0): array;

    /**
     * 提交 / 修改评价
     *
     * @param array<int, string> $tags
     * @param string             $ident    插件标识（manifest identifier）
     * @param int                $pluginId 市场插件主键（可选；提供时直接使用，缺省由实现按 ident 解析）
     *
     * @return array{ok:bool, auth_required:bool, message:string, data:array<string,mixed>}
     */
    public function submit(string $ident, int $rating, string $content, array $tags, string $version, int $pluginId = 0): array;
}
