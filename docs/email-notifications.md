# 邮件通知与摘要（2026-12-15 修）

用户反馈：客户摘要邮件里第一条我们的气泡没了、气泡被合成一条且固定宽度太长；
后台发完客户摘要再发内部通知后，客户摘要状态被重置成「未发送」；
自动通知没有发。

## 根因 & 修复

### 1. 客户邮件状态被重置（真 bug）

`save_profile()` 一直会写 `customer_email_sent` / `customer_email_sent_at` /
`customer_email_error` / `customer_email_open_count`，但 `row_to_profile()` **从来没读回这些字段**。
所以 `get_profile()` 拿到的数组里没有它们：

- 「重发通知」加载 profile → 保存时 `customer_email_sent` 按 `!empty($profile['customerEmailSent'])` 写成 0，
  把刚才发客户摘要的状态和 sent_at 都清掉；
- 客户打开邮件写 `customerEmailOpened / OpenCount` 也永远存不进去。

修复：`row_to_profile()` 补读 `customerEmailSent / SentAt / Error / OpenCount / Opened / OpenedAt`；
`save_profile()` 新增 `customer_email_opened` / `customer_email_opened_at` 两列（ensure_columns 迁移），
并且对 partial update 加保护：profile 数组里没有该 key 就不碰对应列（避免散落调用把状态擦掉）。

### 2. 邮件里分条消失 + 第一条（status）被吞

多气泡 `messages[]` 只返回给前端，数据库 `wp_lisun_messages.content` 存的是合并后的 response，
没有存 bubbles；邮件从 DB 重建就只剩一段（而且 `One moment — let me pull up your order.` 这条 status 从未入库）。

修复：

- `wp_lisun_messages` 新增 `bubbles LONGTEXT NULL`（JSON：`[{type,content}, …]`）。
- `Session::add_message(..., $sources, $bubbles)` 存 `messages[]`；`handle_chat` 的
  早退路径和正常路径、普通售后生成路径都传 bubbles。
- 邮件 `format_customer_transcript()` / `format_transcript()` 优先按 bubbles 一条条渲染；
  旧消息没有 bubbles 时退回 `After_Sale::text_to_messages(content)`。
  status 也按普通气泡渲染（同日用户要求：`One moment — …` 之后按正常气泡渲染就行；
  前端和两个邮件现在都不再有 status 特殊样式）。内部通知的 sources 附在最后一条气泡下。
- 历史 b646 会话的 661 号消息已用 `verified_messages($state)` 回填 3 个 bubbles。

### 3. 客户邮件气泡太长（固定 460px 拉满）

客户摘要气泡原来是 `max-width:460px;margin-left:auto` 的块级 div，短句也铺满 460px。
改成内部通知一样的 flex（`display:flex;flex-direction:column;align-items:flex-end/flex-start`），
气泡按内容自适应宽度，上限 460px。

### 4. 自动发送失败后永不重试

`/chat/close` 在发送前就把 `email_msg_count = msg_count` 写上；发送失败时 `email_sent` 还是 0，
但 cron `flush_unsent_leads()` 的复查是
`if (!empty($profile['emailSent']) || emailMsgCount >= msg_count) continue;`
→ 发送失败的会话永远被当成「已发」跳过（实测卡了 4 条：10f1 / 90c / c44 / ec905）。

修复：

- `handle_close()` 的去重只在 `email_sent=1` 时生效：`!empty($profile['emailSent']) && msg_count <= emailMsgCount`；
- `flush_unsent_leads()` 只用「emailSent=1 且 emailMsgCount>=msg_count」来跳过，
  `email_sent=0` 的会继续重试。
- 验证：直接执行 `flush_unsent_leads(20)` → 返回 4，4 条 email_sent 都变 1。
  其中 ec905 的客户摘要被 QQ SMTP `535 login frequency limited` 限频挡住（连发 8 封所致，稍后可手动重发）。

### 5. 第一条自我介绍（greeting）没进邮件

用户说的「第一条我们信息」是 **Jacky 的自我介绍**：

> Hi jhibon smith, this is Jacky, the Service Support Engineer here. To get started, could you please provide your PI number? You can find it on the Warranty Card. Thanks!

这条一直是前端本地生成的（`B.aftersaleGreeting.replace(...)` → `ai:jacky_intro`），
根本没调接口、没进 `wp_lisun_messages`。`handle_lead` 只有部分分支会 `add_message` greeting，
b646 这次（/lead 带 message）没走那条；DB 从 660 用户 PILS 开始。

修复：`handle_chat()` 在处理本轮用户消息之前，若 `get_message_count($sid) === 0`
且 `consult_type === 'after_sale'`，按同一配置模板
（`lisun_online_aftersale_greeting` + agent name/title，`{name}` 取 profile name）
`add_message(assistant, greeting)` —— 这样它排在用户消息之前，只加一次。

历史 b646 已回填：插入 id=659、created_at 12:55:35 的 greeting（get_messages 现 11 条，
邮件 HTML 里它在 PILS 之前）。验证：`tools/probe-intro-greeting.php`。

## 本次数据修复

- b646e496…（jhibon smith）：客户摘要 13:02 确实发过（截图），把 `customer_email_sent=1`、
  `customer_email_sent_at` 设为 `email_sent_at`（2026-12-15 05:02:57 UTC），并回填 661 的 bubbles。
- 用修好的 `flush_unsent_leads` 补发了 4 条卡住的会话（邮件通知 + 客户摘要；ec905 的客户摘要被限频）。
