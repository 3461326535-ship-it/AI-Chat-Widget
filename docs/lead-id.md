# 线索 ID（profiles.lead_id）

**线索 ID 和会话 ID 不是一回事**：

| 字段 | 含义 |
|---|---|
| `wp_lisun_sessions.id` | 会话 ID（`session_id`），聊天线程的 key |
| `wp_lisun_profiles.lead_id` | 线索自己的 UUID |

2026-12-15 之前 `lead` 这个 UUID 只写在 `lead_attribution` 的 JSON 里：
没有独立列、列表搜不到；归因未同意时 `record()` 直接 return，所以连这个 UUID 都不存在。
后台却照样显示“线索 ID”——能看不能用。

现在的规则：

- `save_profile()` 第一次插入 profile 时生成 `lead_id`（不需要任何归因同意）；
  更新 profile 时，若传入的数组没带 `leadId` 不清空已有值。
- `lisun_online_chat_ensure_columns()` 迁移：加列 → 用旧 JSON 的 `lead` 回填
  （原值保持不变）→ 没有的快照生成新的 uuid → `UNIQUE KEY uniq_lead_id`。
- `LISUN_Lead_Attribution::record()` 不再在 JSON 里写第二个 `lead` uuid
  （权威值只有 `profiles.lead_id`）。
- 线索列表搜索（`get_all_leads` 的搜索条件）匹配 `p.lead_id`，支持完整或部分 UUID；
  列表 SELECT 也带 `lead_id`。
- 详情页「线索 ID」读 `$profile['leadId']`。

迁移验证：`tools/probe-lead-id.php`。
