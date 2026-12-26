<?php
declare(strict_types=1);

namespace wise\rag\support;

use wise\rag\model\KnowledgeBase;

/**
 * 知识库可见性判定（检索 / MCP 资源 / Wiki 统一口径）
 *
 * 规则：
 *  - `public`：所有调用方可见；
 *  - `owner_type = system` 且 `owner_id <= 0`：系统全局库，所有调用方可见；
 *  - `private` / `tenant`：必须 `owner_id > 0` 且与当前 actor 的 type/id 精确匹配；
 *  - 其余情况（含缺失 owner 的私有库）一律拒绝，避免默认私有库被匿名检索。
 */
final class KnowledgeVisibility
{
    /**
     * @param array{type?:string, id?:int}|null $actor 省略时读取 ActorContext::current()
     */
    public static function isVisible(KnowledgeBase $kb, ?array $actor = null): bool
    {
        $visibility = (string) ($kb->visibility ?: KnowledgeBase::VISIBILITY_PRIVATE);
        if ($visibility === KnowledgeBase::VISIBILITY_PUBLIC) {
            return true;
        }

        $ownerType = (string) ($kb->owner_type ?? '');
        $ownerId   = (int) ($kb->owner_id ?? 0);

        if ($ownerType === 'system' && $ownerId <= 0) {
            return true;
        }

        if ($ownerId <= 0) {
            return false;
        }

        $actor ??= ActorContext::current();
        $actorType = (string) ($actor['type'] ?? '');
        $actorId   = (int) ($actor['id'] ?? 0);

        return $actorId > 0 && $actorType === $ownerType && $actorId === $ownerId;
    }

    /**
     * 按数据行判定（Db::name 查询结果）
     *
     * @param array<string, mixed> $row
     * @param array{type?:string, id?:int}|null $actor
     */
    public static function isVisibleRow(array $row, ?array $actor = null): bool
    {
        $visibility = (string) ($row['visibility'] ?? KnowledgeBase::VISIBILITY_PRIVATE);
        if ($visibility === KnowledgeBase::VISIBILITY_PUBLIC) {
            return true;
        }

        $ownerType = (string) ($row['owner_type'] ?? '');
        $ownerId   = (int) ($row['owner_id'] ?? 0);

        if ($ownerType === 'system' && $ownerId <= 0) {
            return true;
        }
        if ($ownerId <= 0) {
            return false;
        }

        $actor ??= ActorContext::current();
        $actorType = (string) ($actor['type'] ?? '');
        $actorId   = (int) ($actor['id'] ?? 0);

        return $actorId > 0 && $actorType === $ownerType && $actorId === $ownerId;
    }
}
