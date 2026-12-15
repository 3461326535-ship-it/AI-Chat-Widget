# 售后流程 v1（2026-12-15 晚）

按用户确认的新流程试改的第一版。

## 状态机（`wp_lisun_pi_checks.data.flow`）

PI 验证成功时初始化：多件订单 `stage=choose_device`；单件订单自动选中该设备，`stage=describe`。

```
choose_device ──选设备──▶ describe ──(LLM 归纳)──▶ confirm ──客户确认──▶ guide
                                                  ▲        │
                                                  └─纠正────┘
guide ──solved──▶ describe（重新开始）
      ──still───▶ guide（下一步，attempts+1；attempts>=3 → handoff）
      ──question▶ guide（engine 直接答这次追问）
      ──new─────▶ describe（当新问题重新归纳）
handoff（终态，后续消息只回 handoff_text，不再 LLM）
```

- `flow.summary = {symptoms:[...], goal}`；`flow.confirmation` 上次发给客户的确认句；
  `flow.attempts` 已给出的手册指导次数；`flow.last_answer` 上一次答复；
  `flow.handoff_reason` (`no_manual_guidance` / `manual_cannot_answer` / `manual_steps_exhausted`)。
- **确认前不答**：`describe` 用 LLM planner 把零散描述归纳成 symptoms+goal，并自己写一句
  确认问题（不限制句式/长度），`stage=confirm`。`confirm` 再让 LLM 判断 confirm/correct/unclear：
  只有 confirm 才进 `answer_confirmed_issue()`；correct → 更新 summary 再确认；unclear → 追问。
- **手册检索门**：确认后先 `manual_context(summary_query)`；`sources` 空 → 直接 handoff。
- **手册答不了**：`prompt_block()` 新加一条：若 excerpts 不能回答（或已没有下一步），模型必须只输出
  `[[HANDOFF]]`。`engine_answer()` 检测到就 handoff。
- **手册走完**：`guide` 阶段客户说 still → 用同一 summary 再问 engine 下一步
  （附“客户已试过上一建议、别重复、没有下一步就 [[HANDOFF]]”）。最多 `MAX_GUIDE_ATTEMPTS = 3` 次，
  到 3 次仍 still → handoff。这是 v1 的近似：没有一个精确的“手册步骤清单”；
  后续可以把命中段落拆成显式步骤数组。（[[HANDOFF]] 可提前触发）
- **转人工**：`handoff()` → stage=handoff，保存；`LISUN_Online_Chat_Email::send_lead_notification()`
  发到售后收件邮箱（`lisun_online_email_recipient_aftersale`，现有 routing）；发送成功则把
  `emailSent/emailSentAt/emailMsgCount` 写上，避免之后再自动发一遍。
  客户只收到：`Thanks for the details — I've passed this to our after-sales team. A specialist will contact you shortly.`
- `manual_map()` 加了 `post_type='manual' AND post_status='publish'` 过滤
  （14954 是 products，不是 manual；之前只是被 tag 关联带出来，没有 chunk）。

## 售后 greeting（半固定）

`After_Sale::greeting_messages($profile)`：

1. 固定自我介绍：`Hi {name}, this is {agent_name}, the {agent_title} here.`
2. LLM 一句承接表单信息（company / message / productInterest），语种跟客户，不提问、不提 PI
3. 问 PI：`share your PI number?...Warranty Card — the two pictures below show where to look.`
4. 两张图片气泡 `[Image](.../uploads/lisun-chat/pi-location-invoice.png)` /
   `pi-location-warranty.png`（和客户自己发的 [Image] 同一渲染）

- `handle_lead()` 对 after_sale 用 greeting_messages() 存一条 assistant message（bubbles=4 条），
  `/lead` 响应新增 `greeting` + `messages`；前端用 `nvRes.messages` 逐条 push（4 个气泡），
  没有 messages 时回退到 `nvRes.greeting` / 旧模板。
- 图片已上传 demo1：`wp-content/uploads/lisun-chat/pi-location-{invoice,warranty}.png`。
- JS 版本 `.21` → `.22`。
- 无 `/lead` 的裸 `/chat` 首条仍走旧的 `intro_greeting_text()` 模板（兜底）。

## 验证

- `tests/reg_after_sale_flow.php`（新，stub LLM/engine）：确认前不答、纠正再确认、
  confirm 才答、still→attempts=2/3、3 次完→handoff、无手册→handoff、handoff 后不再答。
- 真 LLM 探针 `tools/probe-aftersale-flow.php`：
  PI→选 Glow-Wire→描述温度问题→得到确认问句（无建议）→ yes→给手册 knob 答案→
  still→glow-wire 氧化→still→thermocouple→still→handoff 邮件（emailSent=1）。
- `tools/probe-aftersale-handoff.php`：问“上门安装服务”→确认→[[HANDOFF]]→handoff + 邮件。
- `tools/probe-aftersale-greeting.php` / `tools/probe-lead-greeting.php`：greeting 文案、2 图、4 bubbles、入库。
- 全套 `tests/run.php` 28/28。

## v1 还没做 / 已知

- “PI 查不到 / ERP 不可用”仍沿用原来的 not_found/不可用文案（还没自动走 handoff 邮件）。
- 设备切换：客户提到新的型号代码/多词名称 → 重新选设备 + 重置 flow 回到 describe。
- 没有把手册的恢复步骤拆成显式数组（用 engine 再答 + attempts 上限近似“走完”）。
