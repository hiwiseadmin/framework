<?php
declare(strict_types=1);

namespace host\catalog;

use plugin\wisecms\contract\PluginCatalogSourceInterface;
use wise\plugin\market\MarketTokenStore;

/**
 * 市场档案数据源（宿主实现）
 *
 * 归属：`extend/host/` —— 只属于本站的个性化实现，升级框架 / 插件 / 包都不会覆盖。
 * 职责：调用市场接口，把市场字段映射成 wisecms 的契约结构。
 *
 * 取数策略：
 *   1. 优先 `index/catalog`（批量导出，一次返回全部详情字段，无 N+1）；
 *   2. 端点不可用（旧服务端 / 未实现）时回退 `index/list` + 逐条 `index/detail`。
 *
 * 鉴权：在线浏览/档案接口需要会员身份，统一使用站点保存的市场访问令牌
 * （`MarketTokenStore`，个人访问令牌 PAT，需包含 `market:read`），
 * 以 `Authorization: Bearer` 请求头传递。
 *
 * `wisecms` 不知道市场 URL、字段名与鉴权方式；换市场只需改这里（或换一个实现类）。
 */
class MarketCatalogSource implements PluginCatalogSourceInterface
{
    public function name(): string
    {
        return 'market';
    }

    public function fetch(): array
    {
        $config   = (array) config('host.catalog.market', []);
        $endpoint = trim((string) ($config['endpoint'] ?? ''));

        if ($endpoint === '') {
            throw new \RuntimeException(
                '未配置市场接口：请在 .env 设置 MARKET_API_URL，或改 config/host.php 的 catalog.market.endpoint'
            );
        }

        $token = (new MarketTokenStore())->get();

        if ($token === '') {
            throw new \RuntimeException(
                '未配置市场访问令牌：请在后台插件中心「访问令牌」中保存个人访问令牌（市场档案同步需要 market:read 权限）'
            );
        }

        $catalogUrl = $this->deriveEndpoint($endpoint, $config, 'catalog_endpoint', 'catalog');

        if ($catalogUrl !== '') {
            $items = $this->fetchFromCatalog($catalogUrl, $config, $token);

            if ($items !== null) {
                return $items;
            }
        }

        return $this->fetchFromList($endpoint, $config, $token);
    }

    /**
     * 批量导出：分页拉全量（首屏失败返回 null，交给列表回退）
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function fetchFromCatalog(string $catalogUrl, array $config, string $token): ?array
    {
        $limit = max(1, min(500, (int) ($config['limit'] ?? 100)));
        $site  = rtrim((string) ($config['site_url'] ?? ''), '/');
        $items = [];
        $page  = 1;

        while ($page <= 50) {
            $url = $catalogUrl . (str_contains($catalogUrl, '?') ? '&' : '?')
                . http_build_query(['page' => $page, 'limit' => $limit]);

            $payload = $this->requestJson($url, $config, $token);

            if (
                !is_array($payload)
                || (int) ($payload['code'] ?? -1) !== 0
                || !is_array($payload['data']['list'] ?? null)
            ) {
                return $items === [] ? null : $items;
            }

            $rows = $payload['data']['list'];

            foreach ($rows as $row) {
                if (is_array($row)) {
                    $items[] = $this->mapRow($row, $row, $site);
                }
            }

            $total = (int) ($payload['data']['total'] ?? 0);

            if ($rows === [] || count($items) >= $total) {
                break;
            }

            $page++;
        }

        return $items;
    }

    /**
     * 回退：列表 + 按需逐条详情
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchFromList(string $endpoint, array $config, string $token): array
    {
        $query = http_build_query([
            'page'  => 1,
            'limit' => max(1, min(200, (int) ($config['limit'] ?? 100))),
            'sort'  => 'latest',
        ]);
        $url = $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $query;

        $payload = $this->requestJson($url, $config, $token);

        if (
            !is_array($payload)
            || (int) ($payload['code'] ?? -1) !== 0
            || !isset($payload['data']['list'])
            || !is_array($payload['data']['list'])
        ) {
            throw new \RuntimeException('市场接口返回异常（期望 code=0 且包含 data.list）');
        }

        $site       = rtrim((string) ($config['site_url'] ?? ''), '/');
        $detailUrl  = $this->deriveEndpoint($endpoint, $config, 'detail_endpoint', 'detail');
        $withDetail = (bool) ($config['with_detail'] ?? true) && $detailUrl !== '';

        $items = [];

        foreach ($payload['data']['list'] as $row) {
            if (!is_array($row)) {
                continue;
            }

            $ident = trim((string) ($row['identifier'] ?? ''));

            if ($ident === '') {
                continue;
            }

            $detail  = $withDetail ? $this->fetchDetail($detailUrl, $ident, $config, $token) : null;
            $items[] = $this->mapRow($row, $detail, $site);
        }

        return $items;
    }

    /**
     * 市场行（+ 可选详情）→ 契约条目
     *
     * @param array<string, mixed>      $row
     * @param array<string, mixed>|null $detail
     * @return array<string, mixed>
     */
    private function mapRow(array $row, ?array $detail, string $site): array
    {
        $ident    = trim((string) ($row['identifier'] ?? ''));
        $detail   = $detail ?? [];
        $feedback = $detail['feedback_score'] ?? null;

        return [
            'ident'          => $ident,
            'name'           => (string) ($row['name'] ?? ''),
            'version'        => (string) ($row['version'] ?? ''),
            'category'       => (string) ($row['category'] ?? ''),
            'cat_key'        => '',
            'description'    => (string) ($row['description'] ?? ''),
            'rating'         => (string) ($row['rating'] ?? ''),
            'review_count'   => (int) ($row['review_count'] ?? 0),
            'feedback_score' => $feedback === null ? '' : (string) $feedback,
            'icon'           => 'bi bi-box',
            'source_url'     => $site !== '' ? $site . '/market#' . $ident : '',
            'updated_at'     => substr((string) ($row['update_time'] ?? ''), 0, 10),
            'capabilities'   => is_array($detail['capabilities'] ?? null) ? $detail['capabilities'] : [],
            'use_cases'      => is_array($detail['use_cases'] ?? null) ? $detail['use_cases'] : [],
            'limitations'    => is_array($detail['limitations'] ?? null) ? $detail['limitations'] : [],
            'doc_url'        => (string) ($detail['doc_url'] ?? ''),
        ];
    }

    /**
     * 端点推导：显式配置优先，否则把 .../list 换成 .../{segment}
     */
    private function deriveEndpoint(string $listEndpoint, array $config, string $key, string $segment): string
    {
        $configured = trim((string) ($config[$key] ?? ''));

        if ($configured !== '') {
            return $configured;
        }

        if (preg_match('#/list/?$#', $listEndpoint) === 1) {
            return (string) preg_replace('#/list/?$#', '/' . $segment, $listEndpoint);
        }

        return '';
    }

    /**
     * 拉取单条详情（失败返回 null，不影响整批同步）
     *
     * @return array<string, mixed>|null
     */
    private function fetchDetail(string $detailEndpoint, string $ident, array $config, string $token): ?array
    {
        $url = $detailEndpoint . (str_contains($detailEndpoint, '?') ? '&' : '?')
            . http_build_query(['ident' => $ident]);

        $payload = $this->requestJson($url, $config, $token);

        if (
            !is_array($payload)
            || (int) ($payload['code'] ?? -1) !== 0
            || !is_array($payload['data'] ?? null)
        ) {
            return null;
        }

        return $payload['data'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function requestJson(string $url, array $config, string $token): ?array
    {
        $context = stream_context_create([
            'http' => [
                'timeout'       => max(1, (int) ($config['timeout'] ?? 15)),
                'ignore_errors' => true,
                'header'        => "Accept: application/json\r\n"
                    . 'Authorization: Bearer ' . $token . "\r\n",
            ],
        ]);

        $body = @file_get_contents($url, false, $context);

        if ($body === false) {
            return null;
        }

        $payload = json_decode($body, true);

        return is_array($payload) ? $payload : null;
    }
}
