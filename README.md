# wiseadmin/wise-rag — 知识库与 RAG 检索包

> 适用：WiseAdmin 1.0+ / PHP 8.1+ / ThinkPHP 8
> 状态：稳定
> 可独立使用：核心服务（检索 / 摄取 / 命令 / 迁移）可独立使用；内置后台路由默认关闭，需宿主控制器基类与鉴权体系就绪后显式开启
> 直接依赖：`topthink/framework`、`wiseadmin/wise-support`
> 可选依赖：`wiseadmin/wise-agent`、`wiseadmin/wise-attachment`、`wiseadmin/wise-mcp`、`topthink/think-queue`、`topthink/think-migration`、`smalot/pdfparser`、`ext-curl`、`ext-mbstring`、`ext-json`
> 生态入口：[WiseAdmin 框架](https://www.wiseadmin.top/) · [文档](https://docs.wiseadmin.top/) · Demo：`composer create-project wiseadmin/framework`

## 它解决什么问题

`wise-rag` 是 WiseAdmin 的“读”侧能力：让业务插件**不写一行检索代码**就能拥有知识库，并让 Agent 自动具备可引用的检索工具。包内同时提供独立的 Wiki 知识编译子系统（命名空间 `wise\wiki`，源码 `src/wiki/`），把知识库碎片编译为可审核、可维护的页面结论。

- 文档摄取：text / markdown / html / pdf，支持 structure / fixed / recursive 分块；
- 检索：向量召回 + 关键词召回（FULLTEXT/ngram，短查询回退 LIKE）+ RRF/加权融合，可选重排；
- 引用溯源：命中结果带 `source`（知识库、标题、URL、页码、标题层级）；
- 权限隔离：`visibility` + `owner_type/owner_id`，`public` 与 system 全局库对所有调用方开放，`private` / `tenant` 必须归属匹配；
- 生态外溢：同一份检索能力可注册为 `wise-agent` 工具与 MCP 工具/资源（资源同样按可见性过滤）；
- Wiki 编译：源知识库取料 → LLM 编译 → 校验 → 落库 → 发布到影子知识库，支持人工审核与增量失效。

## 核心特性

| 能力 | 说明 |
|---|---|
| 多源摄取 | 手工文本 / 上传文件 / 业务表 / 附件；批量索引与 Wiki 重编译支持异步入队（`ingestion.async` / `wiki.queue`） |
| 混合检索 | 向量 + 关键词 + 可选 Reranker；检索日志可观测 |
| 插件零接入 | 插件 `manifest.json` 声明 `ai_schema.knowledge_sources` 即可自动建库、索引、清理 |
| Agent 工具 | `kb.search`、`kb.{kb_key}.search`，权限 `ai.tool.kb_search`；Wiki 另有 `wiki.search` / `wiki.get` / `wiki.upsert` / `wiki.compile` |
| MCP 外溢 | `kb.search` 工具与 `kb://...` 资源；`wiki.search` / `wiki.get` 与 `wiki://...` 资源 |
| 运维闭环 | `wise:rag:stats` / `index` / `prune` / `discover` / `eval`，`wiki:compile` / `doctor` / `stats` / `eval` |
| 后台管理 | 包内视图 `/admin/kb/index`（知识库/文档/知识源/检索调试）与 `/admin/rag/wiki/index`（空间/页面/编译台/检索调试） |

## 安装

```bash
composer require wiseadmin/wise-rag
composer dump-autoload          # 重建服务发现
php think migrate:run           # 创建 ai_kb_* / ai_wiki_* 表
php think menu:sync             # 声明式后台菜单，幂等落库
```

后台路由默认关闭（`wise-rag.web.enable=false`、`wise-rag.wiki.web.enable=false`），避免独立安装时依赖不存在的宿主控制器或未鉴权暴露。在 WiseAdmin 宿主中请在 `config/wise-rag.php` 显式开启：

```php
'web' => ['enable' => true, 'allow_without_auth' => false],
'wiki' => ['web' => ['enable' => true]],
```

未安装 `wise-auth` 时，后台控制器默认拒绝访问（403）；如确需在自定义宿主中放行，可显式设置 `web.allow_without_auth=true` 并自行挂载鉴权中间件。

## 5 分钟最小示例

```php
// 建库（embedding 默认走 config('wise-rag.embedding')；无 actor 时归 system 全局库）
$kbId = wise_rag_create('product_docs', ['name' => '商品文档']);

// 灌入文本（文件摄取走 IngestionService）
wise_rag_ingest($kbId, "# A100\n\n功率 250W。", ['external_id' => 'p100']);

// 检索（返回带 cite 引用的命中；限定 kb 不存在时返回空，不会退化为全库检索）
$hits = wise_rag_search('A100 功率多少', ['product_docs'], 5);
```

后台入口：`插件管理 → 知识库管理`（`/admin/kb/index`）与 `插件管理 → Wiki 知识编译`（`/admin/rag/wiki/index`）。宿主可用 `app/admin/view/wise-rag/**` 同名覆盖包内视图。

## 可见性规则

| 值 | 规则 |
|---|---|
| `public` | 所有调用方可见 |
| `owner_type=system` 且 `owner_id=0` | 系统全局库，所有调用方可见（插件发现创建的知识库默认如此） |
| `private` / `tenant` | 必须 `owner_id > 0` 且与当前 actor 的 `type/id` 精确匹配；不满足时检索与 MCP 资源均不可见 |

后台新建知识库会自动记录当前管理员为归属方（`owner_type=admin, owner_id=<当前管理员>`）。`tenant` 当前按归属匹配处理（未引入独立租户维度），不会对匿名调用方开放。

## 配置项速查

所有配置都在 `config/wise-rag.php`（宿主同名文件覆盖，递归合并）：

| 键 | 默认 | 说明 |
|---|---|---|
| `enable` | `true` | 包总开关（关闭后不注册服务/命令/菜单/路由） |
| `agent.auto_tool` | `true` | 是否自动向 wise-agent 注册检索工具 |
| `agent.tool_cache_ttl` | `60` | 知识库清单缓存秒数，建库/删库自动失效 |
| `ingestion.async` | `true` | 批量索引默认入队；单文档上传/灌文本同步执行 |
| `ingestion.connection` / `queue` | `database` / `default` | think-queue 连接与队列名（经 `Queue::connection()` 生效） |
| `retrieval.hybrid` | `true` | 开启关键词 + 向量混合召回 |
| `retrieval.fusion` | `rrf` | `rrf` 或 `weighted` |
| `retrieval.min_score` | `0.25` | 归一化后的融合分下限 |
| `retrieval.log_enabled` | `false` | 写入 `ai_kb_retrieval_logs` |
| `retrieval.rerank.enabled` | `false` | 打开后调用重排 provider（`rerank.providers.*`） |
| `keyword.driver` / `fallback` | `mysql_fulltext` / `like` | 关键词召回驱动与回退（实际消费此配置） |
| `vector.default` | `database` | 默认零外部依赖；可切 pgvector / redis / qdrant 等 |
| `vector.brute_warn_threshold` | `50000` | 暴力检索规模告警阈值（0 关闭） |
| `vector.stores.database.scan_page_size` | `1000` | 游标分页页大小，控制峰值内存 |
| `parser.max_file_size` | `20MB` | 所有解析入口的单文件大小上限（含附件/表源） |
| `cache.enabled` | `false` | 向量语义缓存（文本 md5 + provider + 模型为键） |
| `stats.cache_ttl` | `60` | 统计概览缓存，计数变更自动失效 |
| `mcp.expose_tools` / `expose_resources` | `true` | MCP 外溢开关（资源按可见性过滤） |
| `web.enable` | `false` | 后台路由开关；宿主需显式开启并配置中间件 |
| `wiki.enable` | `true` | Wiki 子系统开关 |
| `wiki.llm.*` | 见配置 | provider / model / temperature / max_tokens / timeout / retry |
| `wiki.compile.*` | 见配置 | prompt_version / evidence_top_k / sub_queries / max_evidence_chars / max_page_chars / auto_publish / max_pages_per_run / lock_ttl / skip_if_unchanged |
| `wiki.quality.*` | 见配置 | min_citation_coverage / min_confidence / max_staleness_publish |
| `wiki.budget.*` | 见配置 | tokens_per_month / on_exceed(pause\|warn) / price_per_1k_in / price_per_1k_out（按自然月滚动重置） |
| `wiki.search.*` | 见配置 | strategy(page_first\|both_merged) / threshold / top_k |
| `wiki.queue.*` | 见配置 | enabled / connection / queue / max_retry |
| `wiki.mcp.*` | 见配置 | expose_tools / expose_resources / max_page_resources |

## CLI 与运维

| 命令 | 说明 |
|---|---|
| `php think wise:rag:stats` | 知识库 / 源 / 文档 / 分块 / 向量化 / 失败文档概览 |
| `php think wise:rag:index <kb> [--source=] [--async] [--force]` | 重建索引；未指定 `--async` 时遵循 `ingestion.async` |
| `php think wise:rag:prune [--apply]` | 预览/清理孤儿源、文档、分块、过期缓存与损坏向量 |
| `php think wise:rag:discover [--plugin=] [--dump=] [--index]` | 发现插件声明的知识源，可立即索引 |
| `php think wise:rag:eval [cases.json] [--top-k=5] [--json]` | 检索评测，输出 hit_rate / 召回 / MRR / 耗时 |
| `php think wiki:compile --space=<key|id> [--topic=] [--page=] [--dirty] [--limit=] [--dry-run]` | 编译 Wiki 页面（`--limit` 默认取 `wiki.compile.max_pages_per_run`） |
| `php think wiki:doctor [--space=] [--apply] [--staleness]` | 体检与修复；`--staleness` 无 `--apply` 时只重算并报告，不撤下页面 |
| `php think wiki:stats [--space=] [--json]` | Wiki 观测：页面/任务成功率/token 预算/新鲜度分布 |
| `php think wiki:eval [--file=] [--strategy=] [--top-k=] [--json]` | Wiki 检索评测 |

规模建议：分块数超过 `vector.brute_warn_threshold` 且仍使用 `database` 暴力驱动时，`stats` / `prune` 会提示切换到带 ANN 索引的驱动并 `--force` 重建。

## 接入 wise-agent

包启动时会向 `wise-agent` 的 `ToolRegistry` 注册工具，Agent 无需改动：

```bash
php think wise:agent:permissions    # 幂等写入权限 ai.tool.kb_search / ai.tool.wiki_read / ai.tool.wiki_write
# 后台 → 权限管理 → 角色管理 → 分配对应「AI 工具：知识库检索 / Wiki 读取 / Wiki 写入」
```

| 工具名 | 说明 |
|---|---|
| `kb.search` | 全库检索（覆盖全部启用中的可见知识库） |
| `kb.{kb_key}.search` | 单知识库检索，非法字符规范化为 `_` |
| `wiki.search` | 检索 Wiki 页面（`page_first` 默认优先页面结论，`both_merged` 同时返回源碎片） |
| `wiki.get` | 读取已发布 Wiki 页面全文 |
| `wiki.upsert` | 写入 Wiki 页面（只能写 draft，需人工确认发布；不可覆盖人工发布页） |
| `wiki.compile` | 触发单主题编译（调用 LLM，需人工确认） |

- `kb.*` 元数据：`access=read` / `risk=low` / `permission=ai.tool.kb_search` / 免人工确认；`wiki.upsert`/`wiki.compile` 为写/执行类需确认。
- 工具注册在默认命名空间；`wise-agent` 会按 provider 要求把点号映射为下划线下发（如 `kb.search` → `kb_search`），并在执行时自动还原到注册键。
- 返回：`kb.search` 为 `{query, count, results:[{content, score, source:{kb_key,title,url,page,heading}}]}`；`wiki.search` 为 `{query, strategy, space, count, pages, chunks, fallback}`。
- 未安装 wise-agent 时权限与工具注册均为零副作用（`class_exists` 守卫）。

## 插件零接入

插件只需在 `manifest.json` 声明 `ai_schema`，无需写代码（该字段已纳入 `manifest.schema.json`、`plugin:audit` 与 `PluginMetadata`）：

```json
{
  "ai_schema": {
    "knowledge_kb_key": "smartstock_docs",
    "knowledge_sources": [
      {
        "key": "product_docs",
        "title": "商品说明书",
        "provider": "table",
        "config": {
          "table": "smartstock_product",
          "id_field": "id",
          "title_field": "name",
          "content_fields": ["name", "description", "spec"],
          "exclude_fields": ["internal_note"],
          "updated_field": "update_time",
          "where": { "status": 1 },
          "limit": 500
        },
        "sync_mode": "manual",
        "chunk": { "size": 400, "overlap": 60, "splitter": "structure" }
      }
    ]
  }
}
```

支持的知识源：

| provider | 说明 |
|---|---|
| `table` | 业务表字段拼文本，支持 `updated_field` 复合游标增量、`where`、`url_template`；未声明 `content_fields` 时默认跳过密码/密钥/令牌/证件/手机号等敏感列，并支持 `exclude_fields` |
| `attachment` | 附件文件（仅本地可读；云存储跳过，不影响其它来源）；文件必须位于 `storage_root`（未配置时为应用根目录）之内，拒绝目录穿越与外部绝对路径；按自增 ID 增量 |
| `manual` | 人工上传，不自动拉取 |

发现与索引：

```bash
php think wise:rag:discover                       # 扫描声明并幂等落库
php think wise:rag:discover --index               # 发现后立即索引
php think wise:rag:index --source=smartstock:product_docs --async
php think queue:work                              # 异步索引 worker
```

插件卸载时经 `plugin.uninstalled` 事件自动清理其知识源和空知识库（同时兼容历史 `PluginUninstall` 监听）。自定义源实现 `KnowledgeSourceInterface` 后经 `wise-rag.sources.providers.*` 登记即可。

## Wiki 知识编译

Wiki 子系统（`wise\wiki`）把源知识库碎片编译为可审核的页面结论，页面正文是唯一真源，影子知识库仅作可检索索引：

1. 在后台 `/admin/rag/wiki/index` 创建空间（绑定源知识库，自动创建影子知识库并同步可见性/归属）；
2. 通过 `wiki:compile` 或后台触发单主题/单页编译，产物经引用完整性校验后落为 `review` 或 `draft`（`auto_publish=true` 且无质量告警时才直接 `published`）；
3. 人工审核后发布才会进入影子知识库；人工编辑并发布过的页面重编译只生成候选版本，不覆盖正文；
4. 源文档变更通过 `DocumentIndexed` 事件按依赖 hash 增量标脏并（可选）入队重编译，证据指纹未变化时自动跳过；
5. `wiki:doctor` 体检影子文档一致性、孤儿依赖/影子库、残留锁、prompt 漂移、版本/任务保留策略与过期页面。

月度预算：`ai_wiki_spaces.tokens_month` 记录用量所属月份，跨月首次编译自动清零 `tokens_used_month`；LLM 调用无论后续校验/解析是否成功都会计入用量。

## MCP 外溢

经 wise-support 既有扩展点 `MCP_TOOL_PROVIDER` / `MCP_RESOURCE_PROVIDER` 注册，由 wise-mcp 聚合；未安装 wise-mcp 时零副作用。

```bash
php think wise:mcp:discover   # 可见 wise-rag => RagToolProvider / RagResourceProvider，rag.wiki => WikiToolProvider / WikiResourceProvider
```

| 暴露物 | 形态 | 说明 |
|---|---|---|
| `kb.search` | Tool | 只读检索，参数 `query` / `kb[]` / `top_k`（指定的 kb 全部不存在时返回错误，不会退化为全库） |
| `kb://index` | Resource | 可见知识库清单与统计 |
| `kb://{kb_key}/docs` | Resource | 可见知识库的文档清单 |
| `kb://{kb_key}/doc/{id}` | Resource | 可见知识库的单篇全文（分块拼接） |
| `wiki.search` / `wiki.get` | Tool | 只读 Wiki 检索/读页（仅 published 且空间 active/可见） |
| `wiki://index` | Resource | 可见空间下已发布页面清单 |
| `wiki://{space}/page/{slug}` | Resource | 可见空间下已发布页面全文 |

`mcp.max_doc_resources = 0` 时不暴露文档级资源；`wiki.mcp.max_page_resources = 0` 时不暴露页面级资源。资源列表与读取均按当前 actor 的可见性过滤（私有库/非 active 空间不对外暴露）。

## 升级与兼容

### 旧向量列必须重建索引

历史版本的 `ai_kb_chunks.vector` 曾为定长 `BINARY(255)`，float32 序列化结果会被补零或截断（维度 > 63 直接丢数据）。新版本已改为 `BLOB`，但旧数据无法自动还原：

```bash
php think wise:rag:prune --apply                 # ① 标记损坏向量与待重建文档
php think wise:rag:index <kb_key|id> --force     # ② 强制重建
```

顺序不可颠倒，否则幂等逻辑会因 `content_hash` 未变且 `status=indexed` 跳过重建。

### Swoole / 常驻进程

包内已收敛进程级状态，部署侧还需：

1. 开启 cURL 与 sleep 协程 hook（建议 `SWOOLE_HOOK_ALL`），否则 Embedding / Rerank / LLM 调用会阻塞 worker；
2. 配置数据库连接池，并确认事务在协程间隔离；
3. 进程内缓存有上限或 TTL：`cache.drivers.database.memo_limit=500`、`keyword.cache_ttl`、`collection → kb_id` 映射。

## 与其他 wise-* 包的关系

- `wise-support`：提供扩展点、鉴权、限流、Pipeline 等底座；
- `wise-agent`：消费 `kb.*` / `wiki.*` 工具，权限统一走 RBAC；
- `wise-mcp`：把 `kb.search` / `wiki.search` 与 `kb://` / `wiki://` 资源外溢给外部 MCP 客户端；
- `wise-attachment`：可选附件存储依赖（附件知识源仅读取本地可读文件）；
- `wise-operation-log`：后台知识库写操作可接入审计注解。

## 包内测试

源码仓内提供契约与回归护栏（发布包不包含 `tests/`）：

```bash
php tests/verify-contracts.php
php tests/verify-p1.php
# verify-p2 … verify-p11 覆盖 Agent 集成、零接入、混合检索、MCP、事务、脱敏、分页、统计、规模化与常驻进程
php tests/wiki/verify-p0.php … verify-p5.php
phpunit -c phpunit.xml
```

## 目录结构

```text
wise-rag/
├── config/wise-rag.php
├── database/migrations/           # ai_kb_* 与 ai_wiki_* 表
├── public/js/kb.js                # 发布到 /statics/plugins/wise-rag/js/kb.js
├── public/js/wiki.js              # 发布到 /statics/plugins/wise-rag/js/wiki.js
├── view/admin/kb/index.html       # 知识库后台页
├── view/admin/wiki/index.html     # Wiki 后台页
├── tests/                         # 契约自检 / PHPUnit 回归（不随包分发）
└── src/
    ├── rag/                       # wise\rag：client/vector/keyword/splitter/parser/rerank/source/service/command/mcp
    └── wiki/                      # wise\wiki：Wiki 知识编译，bridge/ 是唯一引用 wise\rag 的边界
```

## 许可证

Apache-2.0
