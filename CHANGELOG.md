# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.3] - 2026-12-26

### 新增
- Wiki 空间增加 `tokens_month` 字段与跨月滚动计费，月度 token 预算按自然月重置；LLM 失败路径也计入用量（新增迁移 `20261221120000_add_wiki_tokens_month.php`，升级后需执行迁移）。
- 插件 manifest 支持 `ai_schema` 字段声明，支持 wise-rag 知识源零接入声明。

### 修复
- 修复首次 `composer require` 时因 `post-autoload-dump` 早于 `migrate:run` 导致知识库表尚未建立、检索工具注册打印 `SQLSTATE[42S02]` 的问题：按「功能未安装」静默跳过，其他数据库故障仍照常记录日志。
- 修复知识库/Wiki 可见性隔离：`public` 与 system 全局库开放，`private`/`tenant` 必须 owner 匹配；MCP 资源与 Wiki 检索/读页统一过滤，私有库不再被匿名访问。
- 修复关键词驱动配置（`keyword.driver` / `keyword.fallback`）与队列连接配置（`ingestion.connection` / `wiki.queue.connection`）被忽略的问题。
- 修复插件卸载清理监听事件名与负载不匹配导致清理永不执行的问题（改为监听 `plugin.uninstalled`）。
- 修复附件知识源路径约束（拒绝目录穿越与根目录外绝对路径）与分页/游标水位；`TableSource` 默认跳过敏感列。
- 修复 `wiki:doctor --staleness` 在只读模式下撤下页面的问题，补充孤儿影子知识库体检与清理；修复 `wiki:compile --dirty` 失败计数恒为 0、`wiki:compile` 默认批量上限读取配置等问题。

## [1.0.2] - 2026-11-25

### Added
- Initial release

[1.0.2]: https://github.com/hiwiseadmin/wise-rag/releases/tag/v1.0.2

[Unreleased]: https://github.com/hiwiseadmin/wise-rag/compare/v1.0.3...HEAD
[1.0.3]: https://github.com/hiwiseadmin/wise-rag/releases/tag/v1.0.3
