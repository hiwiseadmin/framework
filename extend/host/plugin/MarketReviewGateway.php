<?php
declare(strict_types=1);

namespace host\plugin;

use app\common\contract\PluginReviewGatewayInterface;
use wise\plugin\market\MarketTokenClient;
use wise\plugin\market\MarketTokenStore;

/**
 * 评价网关（宿主实现）
 *
 * 归属：`extend/host/`。市场地址、访问令牌与响应结构都留在这里；
 * 框架侧只通过 `PluginReviewGatewayInterface` 调用，不认识 wise-market。
 *
 * 鉴权：使用插件中心保存的站点访问令牌（`MarketTokenStore`，`Authorization: Bearer`），
 * 调用市场会员 API `/api/market/member/reviewMine` / `reviewSubmit`（需 `market:review` scope）。
 * 评价身份即令牌所属会员；不再依赖会员 Web 会话 Cookie。
 */
final class MarketReviewGateway implements PluginReviewGatewayInterface
{
    public function status(string $ident, int $pluginId = 0): array
    {
        return $this->call($ident, $pluginId, 'GET', 'api/market/member/reviewMine', []);
    }

    public function submit(string $ident, int $rating, string $content, array $tags, string $version, int $pluginId = 0): array
    {
        return $this->call($ident, $pluginId, 'POST', 'api/market/member/reviewSubmit', [
            'rating'  => $rating,
            'content' => $content,
            'tags'    => array_values($tags),
            'version' => $version,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{ok:bool, auth_required:bool, message:string, data:array<string,mixed>}
     */
    private function call(string $ident, int $pluginId, string $method, string $path, array $payload): array
    {
        $store = new MarketTokenStore();
        $token = $store->get();

        if ($token === '') {
            return $this->authFailure(
                '未配置市场访问令牌：请在插件中心「访问令牌」中配置个人访问令牌（评价需包含 market:review 权限）',
                ['auth_action' => 'input_token', 'reason' => 'token_missing']
            );
        }

        $base = MarketTokenClient::resolveBaseUrl();

        if ($base === '') {
            return $this->failure('未配置市场地址：请在 config/plugin.php 设置 service_url');
        }

        try {
            $client = new MarketTokenClient($base, $token);
        } catch (\Throwable $e) {
            return $this->failure('初始化市场客户端失败：' . $e->getMessage());
        }

        if ($pluginId <= 0) {
            $detail = $client->get('api/market/index/detail', ['ident' => $ident]);

            if (empty($detail['ok'])) {
                return $this->fromFailure($detail);
            }

            $pluginId = (int) ($detail['data']['id'] ?? 0);

            if ($pluginId <= 0) {
                return $this->failure('插件不存在或未上架');
            }
        }

        $payload['plugin_id'] = $pluginId;

        try {
            $result = $method === 'POST'
                ? $client->post($path, $payload)
                : $client->get($path, $payload);
        } catch (\Throwable $e) {
            return $this->failure('市场不可达：' . $e->getMessage());
        }

        if (!empty($result['ok'])) {
            $message = (string) ($result['message'] ?? '');

            return [
                'ok'            => true,
                'auth_required' => false,
                'message'       => $message !== '' ? $message : 'ok',
                'data'          => (array) ($result['data'] ?? []),
            ];
        }

        return $this->fromFailure($result);
    }

    /**
     * 市场失败结果 → 网关契约结构（鉴权失败透传服务端 auth_* 语义）
     *
     * @param array<string, mixed> $result MarketTokenClient 返回结构
     *
     * @return array{ok:bool, auth_required:bool, message:string, data:array<string,mixed>}
     */
    private function fromFailure(array $result): array
    {
        $message = trim((string) ($result['message'] ?? ''));
        $message = $message !== '' ? $message : '评价服务返回异常';

        if (!empty($result['auth']) || !empty($result['data']['auth_required'])) {
            $auth = (array) ($result['auth'] ?? $result['data']);

            return $this->authFailure($message, $auth);
        }

        return $this->failure($message);
    }

    /**
     * @param array<string, mixed> $auth
     *
     * @return array{ok:bool, auth_required:bool, message:string, data:array<string,mixed>}
     */
    private function authFailure(string $message, array $auth): array
    {
        $data = ['auth_required' => true];

        foreach (['auth_action', 'reason', 'required_scope'] as $key) {
            if (isset($auth[$key]) && $auth[$key] !== '') {
                $data[$key] = $auth[$key];
            }
        }

        if (!isset($data['auth_action'])) {
            $data['auth_action'] = 'input_token';
        }

        return [
            'ok'            => false,
            'auth_required' => true,
            'message'       => $message,
            'data'          => $data,
        ];
    }

    /**
     * @return array{ok:bool, auth_required:bool, message:string, data:array<string,mixed>}
     */
    private function failure(string $message): array
    {
        return [
            'ok'            => false,
            'auth_required' => false,
            'message'       => $message,
            'data'          => [],
        ];
    }
}
