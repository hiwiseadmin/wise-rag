<?php
declare(strict_types=1);

namespace wise\wiki\mcp;

use think\facade\Db;
use wise\mcp\contract\ResourceProviderInterface;
use wise\mcp\dto\ResourceDefinition;
use wise\wiki\bridge\RagBridge;
use wise\wiki\model\WikiPage;
use wise\wiki\security\WikiPermissionProvider;

/**
 * MCP 资源提供者：把 wiki 页面以 MCP Resource 暴露
 *
 * 暴露的 URI：
 *   - `wiki://index`               空间与页面清单（JSON，仅 published）
 *   - `wiki://{space}/page/{slug}` 单页全文（text/markdown，仅 published）
 *
 * 只暴露 `published`：review / draft 属于未审核内容，不应被外部客户端读到
 * （与「只有 published 进影子库」同一条发布闸门）。
 */
class WikiResourceProvider implements ResourceProviderInterface
{
    protected ?RagBridge $rag = null;

    public function __construct(?RagBridge $rag = null)
    {
        $this->rag = $rag;
    }

    public function getNamespace(): string
    {
        return 'wiki';
    }

    /**
     * @return ResourceDefinition[]
     */
    public function listResources(): array
    {
        if (!(bool) $this->cfg('wise-rag.wiki.mcp.expose_resources', true)) {
            return [];
        }

        $resources = [
            new ResourceDefinition(
                'wiki://index',
                'Wiki 页面清单',
                '列出全部已发布的 wiki 页面（空间、slug、标题、版本、新鲜度）',
                'application/json',
                fn (): string => $this->indexContent(),
                ['permission' => WikiPermissionProvider::PERMISSION_READ]
            ),
        ];

        $maxPages = max(0, (int) $this->cfg('wise-rag.wiki.mcp.max_page_resources', 100));
        if ($maxPages === 0) {
            return $resources;
        }

        $rows = Db::name('ai_wiki_pages')
            ->where('status', WikiPage::STATUS_PUBLISHED)
            ->order('id', 'asc')
            ->limit($maxPages)
            ->field('id,space_id,slug,title,summary')
            ->select()
            ->toArray();

        if ($rows === []) {
            return $resources;
        }

        $spaceKeys = $this->visibleSpaces(array_map(static fn (array $r): int => (int) $r['space_id'], $rows));

        foreach ($rows as $row) {
            $spaceKey = $spaceKeys[(int) $row['space_id']] ?? '';
            if ($spaceKey === '') {
                continue;
            }

            $slug  = (string) $row['slug'];
            $title = (string) $row['title'];

            $resources[] = new ResourceDefinition(
                "wiki://{$spaceKey}/page/{$slug}",
                $title,
                'wiki 页面《' . $title . '》全文（Markdown）',
                'text/markdown',
                fn (): string => $this->pageContent((int) $row['id']),
                [
                    'permission' => WikiPermissionProvider::PERMISSION_READ,
                    'page_id'    => (int) $row['id'],
                ]
            );
        }

        return $resources;
    }

    protected function indexContent(): string
    {
        $rows = Db::name('ai_wiki_pages')
            ->where('status', WikiPage::STATUS_PUBLISHED)
            ->order('space_id', 'asc')
            ->order('id', 'asc')
            ->field('id,space_id,slug,title,summary,rev_no,staleness,quality_score,update_time')
            ->select()
            ->toArray();

        $spaceKeys = $this->visibleSpaces(array_map(static fn (array $r): int => (int) $r['space_id'], $rows));

        $pages = [];
        foreach ($rows as $r) {
            $spaceKey = $spaceKeys[(int) $r['space_id']] ?? '';
            if ($spaceKey === '') {
                continue;
            }
            $pages[] = [
                'space_key' => $spaceKey,
                'slug'      => (string) $r['slug'],
                'title'     => (string) $r['title'],
                'summary'   => (string) $r['summary'],
                'rev_no'    => (int) $r['rev_no'],
                'staleness' => (int) $r['staleness'],
                'quality'   => (int) $r['quality_score'],
                'updated_at'=> (string) $r['update_time'],
                'uri'       => 'wiki://' . $spaceKey . '/page/' . (string) $r['slug'],
            ];
        }

        return (string) json_encode([
            'count' => count($pages),
            'pages' => $pages,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    protected function pageContent(int $pageId): string
    {
        $page = Db::name('ai_wiki_pages')
            ->where('id', $pageId)
            ->where('status', WikiPage::STATUS_PUBLISHED)
            ->find();

        if (!is_array($page)) {
            return '# 页面不存在或未发布';
        }

        $spaceRow = Db::name('ai_wiki_spaces')->where('id', (int) $page['space_id'])->find();
        if (!is_array($spaceRow) || (string) ($spaceRow['status'] ?? '') !== 'active' || !$this->spaceRowVisible($spaceRow)) {
            return '# 页面不存在或未发布';
        }

        $header = sprintf(
            "> %s（rev%d，更新于 %s）\n\n",
            (string) $page['title'],
            (int) $page['rev_no'],
            (string) ($page['update_time'] ?? '')
        );

        return $header . (string) $page['content_md'];
    }

    /**
     * 可见且 active 的空间（id => space_key）
     *
     * @param int[] $spaceIds
     * @return array<int, string>
     */
    protected function visibleSpaces(array $spaceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $spaceIds))));
        if ($ids === []) {
            return [];
        }

        $rows = Db::name('ai_wiki_spaces')
            ->whereIn('id', $ids)
            ->where('status', 'active')
            ->field('id,space_key,shadow_kb_id,source_kb_id')
            ->select()
            ->toArray();

        $out = [];
        foreach ($rows as $row) {
            if ($this->spaceRowVisible($row)) {
                $out[(int) $row['id']] = (string) $row['space_key'];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $spaceRow
     */
    protected function spaceRowVisible(array $spaceRow): bool
    {
        $kbId = (int) ($spaceRow['shadow_kb_id'] ?? 0) > 0
            ? (int) $spaceRow['shadow_kb_id']
            : (int) ($spaceRow['source_kb_id'] ?? 0);

        $rag = $this->rag ??= app(RagBridge::class);

        return $rag->isKnowledgeBaseVisible($kbId);
    }

    protected function cfg(string $key, mixed $default = null): mixed
    {
        return function_exists('config') ? config($key, $default) : $default;
    }
}
