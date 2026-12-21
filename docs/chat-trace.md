# Chat trace（轻量 per-turn tracing）

目标：每一轮客户消息能串起「请求 → 模型/工具步骤 → guard → final source」，先看清 loop 的实际行为，不碰 parallel tool execution。

## 记录什么

- `turn_id`、`started_at` / `ended_at`、`duration_ms`
- `context`：session 的 sha256 短 hash、`consult_type`、消息长度、有无图片/文档
- `events`：
  - `timing`：`LISUN_Chat_Timing::measure` 每个阶段（name/ms）
  - `tool_call`：`flow`（`pre_sale` / `after_sale_verified` / `after_sale_unverified`）、`step`、name、脱敏后的 args 摘要、ok、ms、result facts（keys / list counts / error）；不存 tool result 原文
  - `guard`：哪个 flow 的第几步有没有被拒
- `outcome`：http_status、source、sources_count、messages_count、response_chars（或 exception class + 文件:行）
- 不记录 prompt、response 原文、PI、邮箱、电话原文；args 里命中 PI/邮箱/电话会变成 `[PI]` / `[email]` / `[phone]`，敏感 key 直接 `[redacted]`。

## 存储

- `WP_CONTENT_DIR/lisun-chat-traces/trace-YYYYMMDD.php`，每天一个文件；`.php` 开头 `<?php exit; ?>`，直接 HTTP 读取不会输出。
- JSONL：一行一条 `v=1` record；按 mtime 自动删除 14 天前文件。
- 没有 DB schema 变更。写入失败静默，不影响对话。
- 关闭：`add_filter('lisun_chat_trace_enabled', '__return_false');` 或定义 `LISUN_CHAT_TRACE_DISABLED`。
- 自定义目录：定义 `LISUN_CHAT_TRACE_DIR`。

## 读取

```
php tools/chat-trace.php --limit=10
php tools/chat-trace.php --limit=1 --json
```

或在 WordPress 里 `LISUN_Chat_Trace::recent(10)` / `recent(10, '20261221')`。
外接 hook：`do_action('lisun_chat_trace', $record)` 在每条 trace 落盘后触发。
