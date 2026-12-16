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

## 2026-12-15 傍晚修复（LMS-6000 反馈）

1. **售后 greeting 没变 / 没图 的真正原因**：前端提交表单调 `nv({...R,phone:_e})` 时 `R` 里没有
   consultType → `/lead` 默认当 `pre_sale` → 走 pre_sale early-return（不存 greeting，响应
   187B/压缩后 167B）；第一条 `/chat` 才带 consultType=after_sale（改了 profile），于是走了
   `/chat` 的兜底 `intro_greeting_text()` 旧模板（截图那句 “...To get started...Thanks!”）。
   **不是缓存**，也不是 `nv()` 会补字段（看过源码：原样 JSON.stringify）。
   - fix：JS `nv({...R,consultType:L,phone:_e})`；JS `.22`→`.23`；CF 对整个 zone purge_everything
     （之前只按 URL 清了 `/` 和 js，带 `?dfghjk=...` 的页面没清掉）。
   - 验证：不带 consultType 的 /lead 模拟 → keys 仅 ok,response、0 条消息；带 after_sale →
     greeting + messages（4 bubbles）入库。
2. **清楚就不确认**：`flow_describe` planner 加 `need_confirm`；`need_confirm=false` →
   直接 `answer_confirmed_issue()`（不再问）；只有不清楚才 `stage=confirm`。confirmation 要短。
3. **手册软件链接**：`_lisun_manual_software` meta 不在正文里（31 篇有 URL；LMS-6000 是两条
   myqnapcloud 链接）。新增 `Manual_Index::software_links()` 读 meta，`manual_context()` 附
   `<manual_software_links>`；`prompt_block` 强调只用手册/链接、禁止模型经验，问软件必须给链接。
   - LMS-6000 实测：直接答（没确认）→ 含 myqnap 链接 + portable/D 盘（手册 4.1 原文）。
   - 新探针 `tools/probe-lms-software.php`；`tests/reg_after_sale_flow.php` 加 need_confirm=false 用例；
     `reg_after_sale_frontend` 加 consultType 断言。

## 2026-12-15 晚（第二轮小改）

- **图片点击看大图**：`lisun-upload.js` 加 lightbox（点 `.lisun-img-thumb` → `#lisun-img-lightbox`
  全屏遮罩显示大图；点任意处 / Esc 关闭）；`lisun-upload.css` 加样式；upload 资源版本 `.11`→`.12`。
- **不再提保修日期**：`verified_messages()` 删掉 `warranty_text()` 段；`prompt_block()` 删掉
  `Warranty: ...` 行，改成 “Never mention warranty, warranty dates or coverage — LISUN provides
  after-sales support regardless of warranty status.”（warranty 数据仍存在 state 里，只不展示）。
  售后 AI 不处理 C 类，所以不需要给客户说在保/过保。

## 2026-12-15 晚（第三轮）

- **刷新后气泡合并 / 变少**：`Session::get_session_state()` 原来用 `get_recent_history($sid, 5)`
  （只 5 条、没有 bubbles）。现在取 200 条内全部消息并带 `bubbles`；前端 restore 用
  `recentMessages.flatMap(...)` 按 bubbles 拆回多条（没有 bubbles 的回退 content）。
  headless 验证：带 session cookie + localStorage 后刷新 → 7 个 agent 气泡 + 3 个 user 气泡。
- **点灯箱关小窗**：widget 的 `document.mousedown` 监听判定「点在 widget 外」→ 关闭。
  lightbox 挂 body 被当成外面。现在 lightbox 在 capture 阶段对 `mousedown/pointerdown/touchstart`
  `stopPropagation()`；click 也 capture 处理关闭。
- **移动端没灯箱**：`#lisun-chat-root` 是 `z-index:2147483640` stacking context，面板
  2147483646（相对 root）。之前 lightbox z-index 2147483000 被盖住 → 改 `2147483647`。
  headless 440×956 模拟：elementFromPoint 在灯箱内、mousedown 后小窗仍开、关闭后小窗仍开。
- **版本与缓存**：chat.js `.24`，upload `.13`。这次除 CF purge_everything 外，还必须清：
  WP Rocket 页面缓存 (`wp-content/cache/wp-rocket/demo1.lisungroup.com`)、WP Rocket min
  (`wp-content/cache/min/1/wp-content/plugins/lisun-online-chat`)、**nginx fastcgi_cache**
  (`/www/server/fastcgi_cache/*` — 之前一直发 16:07 的旧 HTML，特征 last-modified 不变)。
  `rocket_clean_domain()` / `rocket_clean_minify()` 也要调；清完 HTML 才引新 JS。
  清完后 `/` HTML → chat.js `.24`、upload min `ver=1797323057`。

## 2026-12-15 晚（第四轮：表单已描述问题）

- PI 验证成功后：如果 `profile['application']`（表单 message）有实质内容（非空、非 hi/hello 之类），
  直接 `start_from_form_text()` → `flow_describe()`（走 need_confirm 逻辑：清楚→直接答，不清楚→确认）。
  `merge_verified_followup()` 把 verified 的 3 个气泡去掉最后那句 “What's going on with it?”，
  接上 planner 的结果；不再问一次。
- 多设备订单且表单里看不出型号 → 先 `flow.form_pending` 暂存、照常问 “Which one…”；
  选了设备后消费 pending 走 flow_describe（带 ack “Got it — the X (code).”），不再问 “What's it doing?”。
- 表单留空 → 仍问 “What's going on with it?”。
- 验证：`tests/reg_after_sale_flow.php` 新增 4 组断言；`tools/probe-form-message.php`
  （/lead 写软件问题 → /chat PI → 直接答+link，无 what's going on；空表单→仍问）通过。

## 2026-12-15 晚（第五轮：后台 + 邮件）

- **后台 lead 详情按 bubbles 拆气泡**：`class-leads.php` 的 transcript（`ld-bubble`）按
  `$msg['bubbles']` 逐条渲染（没有 bubbles 回退 content）；sources（参考资料）在气泡之后显示一次。
- **后台链接**：正文里裸 URL 在**文本节点**上自动变 `<a>`（先 render [Image]，再对文字节点 linkify；
  顺序错会把 markdown URL 塞进 img src，搞坏图片）。`Order item` source 的 url 改为产品页：
  products meta `product-no`=code → get_permalink；旧消息 sources url 空时渲染 fallback 也去查。
  （LMS-6000 → /products/integrating-sphere/portable-ccd-spectroradiometer.html）
- **后台灯箱**：`.ld-bubble img` 点击 → `#ld-img-lightbox`（CSS+JS 都在 detail 页面）；
  点任意处/Esc 关闭。headless 验证：11 bubbles、2 imgs、click → display:flex + src 正确。
- **邮件内嵌图 CID**：`class-email.php` `prepare_inline_images($html)` 把
  `<img src="https://.../uploads/...">` → `<a href="原URL" target="_blank"><img src="cid:lisun-img-...@lisungroup.com"></a>`
  并在 PHPMailer 用 `addEmbeddedImage(...,'base64',mime)` 嵌入；不再把这些图重复 addAttachment（文档仍附件）。
  已接入 `send_lead_notification()` 和 `send_customer_recap()`。真发 QQ 测试成功。
- 探针：`tools/probe-admin-detail.php`、`tools/probe-email-inline.php`。

## 2026-12-15 晚（PR #8 review 修复，5 条）

- **P1 内嵌图路径校验**：`url_to_local_path()` 加 `realpath` 限制必须在 uploads 内（拒绝
  `/uploads/lisun-chat/../../../wp-config.php`）；`prepare_inline_images($html,$session_id)` 只嵌
  uploads/lisun-chat 下的**真实 image**（扩展名白名单 + wp_check_filetype + getimagesize + ≤10MB）
  且属于**本会话上传白名单**（`Chat_API::is_session_upload`）或助手自己的 `pi_help_images` 两张图；
  不满足就保留原 remote `<img>`。探针：traversal / 非本会话图片均拒绝。
- **P2 附件透传**：`After_Sale::handle($sid,$query,$profile,$consult_type,$history,$images,$documents)`；
  handle_chat 把 sanitized `$images` + `$documents` 传进来。`self::$attachments` 供
  `flow_describe→llm_json(...,$images)` + planner 的 document 摘录文本，`engine_answer→
  Engine::generate_response(..., $images, $documents, ...)` 使用。
- **P2 history 隔离**：`After_Sale::history_for_order($history,$pi)` 在已验证的普通路径和
  save_verified 后（换 PI 那轮）调用：从本 PI 的 verification marker 切；找不到 marker 就 `[]`。
- **P1 迁移缓存**：transient key `lisun_online_columns_verified_attribution` → `..._v3`（让旧
  install 重新跑 ADD COLUMN）；并把 `lisun_online_chat_ensure_columns` 挂到 `init` 优先级 1
  （不只 admin_init），保证 chat 写 bubbles 前 schema 已升级。
- **P2 guide → new**：先把 `flow` 重置为 describe 并 persist，再调 `flow_describe()`；
  planner 返回 ready=false 时下一句仍在 describe 澄清，而不是拿旧 last_answer 判。
- `tests/reg_after_sale_flow.php` 新增 12 条断言（附件透传/new 重置/PI history 隔离）；探针
  `tools/probe-migration-key.php`；`tools/probe-email-inline.php` 加 traversal/ownership 断言。

## 2026-12-15 晚（review 第二轮：5 条）

- **P1 handoff_pending**：`handoff()` 先设 `handoff_pending` → 发信；成功才 → `handoff`；
  失败返回 `handoff_pending_text()`（不说 “passed this”），`emailSent` 不置 true。
  `handle()` 的 `handoff_pending` 分支下次消息会再调 `attempt_handoff_delivery()` 重试；
  若 cron 已在 handoff 之后补发（`emailSentAt >= handoff_at_ms`）则只晋升状态不重发。
- **P2 close 去重**：新增 `lisun_profiles.email_last_user_msg_id` 列（`emailLastUserMsgId`，
  session 映射/guard）。`handle_close()` 优先比较「最后一条客户消息 id」是否已被某次邮件覆盖；
  没有该字段的老记录回退 `emailMsgCount`。handoff 成功 / close 发送成功 / cron/flush / 后台重发
  成功时都写 `emailLastUserMsgId`。→ AI 的 handoff 回复不再被当成“新内容”触发二次通知。
- **P2 数字误切设备**：`focus_codes(..., $allow_numeric = true)`；handle 里只有未选设备 /
  choose_device 才让纯数字或 first/second 选择，selected 后 `$allow_numeric=false`。纯数字
  input 也跳过“无效编号”提示，直接进 describe/confirm/guide → 被当作症状值。明确型号/名称
  仍可切换。
- **P2 保守兜底分类**：LLM 返回无效时——否定（won't/doesn't/didn't/still…）→ still；
  仅明确「it works / it worked / solved / fixed it / 好了」→ solved；其余 → unclear（继续问）。
  “It won't work.” 不再被正则里的 `work` 误判为 solved。
- **P2 说明书向量维护**：`index_manual()` 先读旧 `content_hash → embedding / embedding_bin`，
  同 hash 的新 chunk 直接复用向量；changed/new chunk 留空并 schedule `lisun_manual_embed_cron`
  （单事件，每轮 `cron_embed_pending()` 处理最多 8 个：Text_Embedding::get_text_embedding
  → Vector_Codec::encode → embedding_bin；有剩且本轮成功就继续 schedule）。
  迁移 transient → `lisun_online_columns_verified_v4`（加新列后重新跑 ALTER）。
- 新增测试断言（reg_after_sale_flow，共 14 条）；线上探针：`probe-review2.php`、
  `probe-embed-change.php`、`probe-close-dedupe.php`；`tests/run.php` 28/28。

## 2026-12-16 早（review 第三轮 7 条）

- **换 PI 不重放旧表单问题**：初次验证用 `form_problem_text($profile)`；若是 replacement PI
  （`$verified` 之前 true）用 `description_from_pi_message($query, $pi)`（去掉 PI 后的本条内容），
  没内容就当空白 → 问 “What's going on with it?”。
- **handoff 成功后的 close 仍补客户 recap**：dedupe 分支若 `customerEmailSent` 为空且 email 有值 →
  `defer_customer_recap()` 在 shutdown 里只发客户 recap（不再只是 return）。
- **删除会话清 `lisun_pi_checks`**：单删 / 批量删都加 delete；每日 retention cleanup 另外
  `DELETE pc FROM lisun_pi_checks pc LEFT JOIN lisun_sessions s ... WHERE s.id IS NULL` 清 orphan。
- **software links 不受 chunk 命中限制**：`manual_context()` 先算 `$links` 再判 `!$chunks`。
  no-chunk 但 links 有 → context 附 `<manual_software_links>` 并返回 synthetic source（score 1）
  让 answer gate 放行；engine prompt 的 prompt_block 已允许用链接。
- **verify 边界存入 state**：`flow.verify_msg_id` = 验证那条 assistant message 的 id。
  `Session::add_message()` 现在 return insert id（捕获于 prune 前）；handle_chat 调
  `After_Sale::note_verification_boundary($sid, $new_msg_id)`。`get_recent_history` SELECT 加 `id`；
  `history_for_order($history, $state)` 优先按 `id >= verify_msg_id` 过滤（窗口超出也不丢），
  只有 legacy 没有 boundary 才 fallback marker。
- **still 下一步带最新细节**：`$q = summary … + "\nCustomer's latest reply: " . $query` 再附
  next-step 指令 → manual 检索和 answer engine 都能看到新报错（如 E42）。
- 「embedding 丢失」上轮 `b8abb7a` 已修（hash 复用 + cron 补向量），本轮回复说明。

## 2026-12-16 上午（review 第四轮 2 条）

- **after-sale 表初始化前置**：`lisun_online_chat_ensure_after_sale_schema` 也挂
  `init` 优先级 1（原来只有 admin_init）→ `/chat` REST 之前 `lisun_pi_checks` 就存在；
  另外 `lisun_online_chat_activate()` 末尾也调 `After_Sale::ensure_schema()`。
- **重置 flow 保留 verification boundary**：新增 `reset_flow_keeping_boundary($state,$stage)`，
  在 device switch / start_from_form_text / guide→solved / guide→new 四处改用（都保留
  `verify_msg_id`）。只有 `save_verified()` 换单才重新建 boundary。
  （否则 guide→new 澄清的 assistant 消息会被 `note_verification_boundary` 当新 boundary，
  把客户刚描述的新问题挤出历史。）
- 测试：`reg_after_sale_flow` 增加 assertion（new 重置后 verify_msg_id 仍 800）；probe-review4。

## 2026-12-16 上午（review 第五轮 2 条）

- **澄清期间保留表单描述**：`flow_describe()` 在 `ready=false` 时把本轮描述累计存进
  `state.flow.pending_description`（并 persist）；下一次 planner prompt 里带
  “Earlier description from the customer: …”；ready 后清掉。避免表单描述只在第一轮出现、
  下一轮“Only when starting.”时丢失原症状。
- **embedding 失败批也要重排**：`cron_embed_pending()` 现在只要 `left > 0` 就 schedule；
  `$done=0` 时 fail_count 累加（cap 8），延迟 `30 * 2^(n-1)` 秒（cap 3600）；有进展重置失败计数。
  `index_manual()` 新排队时也 reset fail count。
- 测试断言：`new problem vague` → store pending → `It does not start` → lastUser 含
  “Earlier description from the customer: new problem vague” → ready 后字段清空。

## 2026-12-16 上午（review 第六轮 2 条）

- **初始 PI 消息里的症状**：初始验证优先 `description_from_pi_message($query,$pi)`，没有才 fallback
  `form_problem_text($profile)`；replacement PI 仍只用当条消息描述。
- **附件跨确认轮**：`flow_describe`（ready=false 及 summary/确认处）把 `self::$attachments`
  存为 `flow.pending_attachments`；`flow_confirm` 入口在当轮无附件时恢复 images/documents；
  `answer_confirmed_issue` 设 guide 时清掉 pending。→ yes-only 确认轮 engine 仍拿到原截图/文档。

## 2026-12-16（review 第七轮 1 条）

- `restore_pending_attachments($state)` 提取成 helper，**flow_describe 入口** / flow_confirm /
  answer_confirmed_issue 都调用：附件在 describe 轮保存，ready=false 澄清（纯文本）之后直接
  need_confirm=false 回答的路径（不走 flow_confirm）也能在 planner 和 engine 拿到原附件。

## 2026-12-16（review 第八轮 2 条）

- **PI-only 套话回退表单**：`description_from_pi_message()` 剩余文本若只是填充词
  （here/is/my/pi/number/please/see/photo…）→ `is_pi_boilerplate()` 判为 ''；
  初始验证会 fallback 到 `profile.application`，不会把 “Here is my” 当症状。
- **两张 PI 示意图豁免 7 天清理**：`lisun_online_cleanup_images()` 的 keep 列表加
  `pi-location-invoice.png` / `pi-location-warranty.png`；其它文件仍按 7 天删。
  探针：同名的 8 天旧文件保留、普通旧文件删除、原图仍在。

## 2026-12-16（review 第九轮 2 条）

- **等多设备选择时也保留附件**：`start_from_form_text` 多设备分支（form_pending）同时把
  `pending_attachments` 存下；设备选中分支在 `reset_flow_keeping_boundary` 前 capture、
  reset 后恢复，使选中 + 确认后 planner/engine 都能拿到原图/文档。
- **after-sale prompt 迁移只认完整旧默认**：`is_legacy_aftersale_default()` 比较
  whitespace-normalized md5（完整旧默认 1723 字符，git 5877985^）才替换为新 default 并
  update_option；管理员定制过、还带 “Be patient and thorough” 的 prompt 不动。
  新增 `tests/reg_after_sale_prompt_migration.php`（legacy fixture `legacy_aftersale_prompt.txt`）。

## 2026-12-16（review 第十轮 2 条）

- **混合选设备回复也消费 form_pending**：`stage=describe` 且有 form_pending 时，
  selection-only 用 pending；mixed（“AA-12, only during startup”）用 `pending + "\n" + query`
  合并后送 planner；form_pending 清掉。
- **澄清时新附件与 pending 合并**：`restore_pending_attachments()` 不再仅空时恢复 →
  images 合并去重后 cap 3；documents 按 json md5 去重合并；`flow_confirm` 把合并集写回
  `state.flow.pending_attachments` 并 persist。

## 2026-12-16（review 第十一轮 3 条）

- **inline-image closure 捕获 session_id**：`prepare_inline_images()` 的
  `<img>` callback `use` 加 `$session_id` → 本会话上传的图通过 ownership 校验并嵌 CID；
  其他 session 的图仍不嵌。
- **数字澄清回复送 planner**：`is_device_selection_only(..., $allow_numeric)`；
  已选设备后 `$numeric_ok=false` → “220” 不再当设备选择 ack，走 `flow_describe()`。
- **失败 handoff 背景重试**：`flush_unsent_leads()` join `lisun_pi_checks`，select
  JSON `flow.stage='handoff_pending'`（即使 email_sent=1），跳过 emailSent dedupe；
  成功发送后调用 `After_Sale::mark_handoff_delivered($sid)` → stage=handoff（避免每轮重发）。
  线上 probe 用真实 flush 发 QQ 验证：sent=1 → stage handoff、不再 pending。

## 2026-12-16（review 第十三轮 2 条）

- **handoff 成功后补发未发 recap**：`attempt_handoff_delivery()` 成功分支若 email 有值、
  `customerEmailSent` 空 → 调 `LISUN_Online_Chat_API::defer_customer_recap()`（改为 public；
  shutdown 里发）。客户成功转人工后直接离开（不 close）也能收到 recap。
- **上传归属持久化**：`remember_upload()` 写 per-session WP option（`lisun_uploads_<md5>`，
  保留 7 天与附件 retention 一致）并保留 1h transient 缓存；`is_remembered_upload()` 无
  transient 时 fallback option 并检查 7 天窗口。延迟邮件仍可嵌 CID。
  probe-review13：删 transient 后 `is_session_upload` true、`prepare_inline_images` 嵌 1 个 CID。

## 2026-12-16（review 第十四轮 1 条）

- **upload ownership option 过期**：每日 `lisun_online_daily_cleanup` 挂
  `lisun_online_chat_cleanup_upload_ownership()`：扫 `lisun_uploads_%` options，
  session 已不存在 → delete_option；所有 entry 超 7 天 → delete_option；有 7 天内 entry → 保留。
- 单删 / 批量删 lead 时也 `delete_option('lisun_uploads_'.md5($sid))`。
- probe-review14：新 entry 保留、过期 entry 删、orphan option 删、hook 已注册。

## 2026-12-16（review 第十五轮 1 条）

- **确认 planner 也看证据**：`flow_confirm()` 的 `llm_json` 调用现在 append
  `planner_documents_text()` 并传 `self::$attachments['images']` → 客户纠正 summary 时
  带截图/文档也能被确认 planner 读到（之前只有 flow_describe 有）。

## 2026-12-16（review 第十六轮 2 条）

- **预选设备阶段 intake 累积**：同一阶段再来症状时 form_pending 追加不覆盖（`\n` 连接）；
  附件走 `restore_pending_attachments()` 合并去重后回写 pending_attachments。
- **yes/no 澄清回复回 planner**：`$selection_only = !empty($focus) && is_device_selection_only(...)`；
  消息没有实际设备匹配时，不会走 “Got it — … What's it doing?” 的确认 ack，而进 `flow_describe()`。

## 2026-12-16 下午（最新线索 54f434af 的 4 个反馈）

1. **首条 greeting 太快**：`/lead` 返回的 `messages[]` 在 built JS 里 `forEach` 一次性塞入，不走 chunk delay。
   改成逐个 push + `await` 下一个 bubble 的 `Am(length)`（读后台 chunkDelayBase/PerChar/Max）；
   chat JS 版本 `.24`→`.25`。
2. **售后文案**：新增售后专用 options `lisun_online_widget_nudge_msg_aftersale` /
   `lisun_online_widget_close_msg_aftersale`（service team），config 传 `aftersaleNudgeMsg` /
   `aftersaleCloseMsg`；`handle_close` 售后走 `close_text_for()`（close + dedupe 文案都 service team）；
   JS nudge/close 不再 hardcode，读 config。
3. **PILS 被写成 LS**：`description_from_pi_message()` 原来只删匹配到的第一个 PI，双 PI 消息
   “PILS20210314 and PILS20250297” 剩余 “and PILS20250297” 进入 form_pending → planner 写成
   LS20250297。现在剥离所有 `PILS…` token + 前导连接词（只用于症状文字提取，不改 pi_number）。
4. **英文上下文出中文**：`enforce_reply_language()`：最近用户消息是英文而输出含汉字 → 用
   `llm_text` 改写成英文，失败走英文 fallback；应用于 describe/confirm/guide 回复、engine_answer、
   greeting ack。

## 2026-12-16 下午（新发现 4 条）

1. **换单输错 PI 后不再复用旧表单描述**：`save_verified()` 写 `form_used=1`；换单时不再 delete state，
   而写一个只有 `{form_used:1}` 的 tombstone（`invalidate_verification()`，get_state 仍返回 null）。
   下次正确 PI 走 initial 分支时，若 `form_description_used($sid)` 为真则**不用表单描述**。
2. **主动切换设备清旧附件**：focus switch 分支里只有 `!$has_device`（首次选择）才恢复
   `form_pending` / `pending_attachments`；已选设备后的主动切换让 reset 清掉旧设备的 pending 附件。
3. **选设备同轮上传的附件不丢**：selection-only ack 返回前 `restore_pending_attachments()` 合并本轮附件
   到 `state.flow.pending_attachments` 并 persist → 下一轮 describe planner 能收到图/文档。
4. **close 发送成功后同步 handoff 状态**：`handle_close` shutdown 成功发 lead 邮件时调用
   `After_Sale::mark_handoff_delivered($sid)` → stage handoff，避免 flush cron 再当 handoff_pending 重发。
   probe-review17 验证：handoff_pending → handle_close → stage handoff、不再 pending。

## 2026-12-16 傍晚（文案配置化 + 小窗文字同步 transcript）

- **转人工长 fallback 移除**：`/chat` fail 时不再调用旧 `chatEngine` 的 `.*` sales 话术；改用配置
  `lisun_online_fallback_msg`（`fallbackMsg`，默认一句 "Sorry, I'm having a temporary connection issue — please try again in a moment."）。
- **固定文案抽配置**：`After_Sale::fixed_text()` 读 `lisun_online_aftersale_*` options；handoff / handoff_pending
  默认缩短为一句；ask_pi / not_found({pi}) / unavailable / no_products / invalid_number / which_device /
  clarify / confirm_unclear / guide_unclear / solved / manual_unavailable 均可后台改。字段加在
  「挂件内容」区。
- **小窗出现的文字同步后台+邮件**：新增 `POST /lisun/v1/chat/transcript` + JS `lisunSyncTranscript()`：
  nudge、fallback、close fallback 显示即落库（dedupe last same）。`handle_close` 把 close / dup_close 文案也
  add_message，并刷新 `$messages` 让 shutdown 邮件读到 → 邮件与后台记录包含结束语。
  JS 版本 `.25`→`.26`。
- probe-review18：14 个 options seeded；transcript 接受 nudge 且不重复；close reply 已入 transcript 且
  emailMsgCount 含它。

## 2026-12-16 晚（手册正文 gate）

- **共用答案门**：`engine_answer()`（首答和 still/question 追问都走）在调模型前调
  `manual_context($profile,$query,$history)`，用 `manual_context_can_answer()` 判定：
  有 `<manual_excerpt>` → 放行；没有 excerpt 且只有链接 → 仅当 `is_software_download_request()`（software/download/install 等）才放行；
  否则 `handoff(... 'manual_cannot_answer')`，不调用排障模型。
- `answer_confirmed_issue()` 的原 `empty($ctx['sources'])` 判定也改用同一个 predicate。
- `manual_context()` 现在仅对明确下载请求附 `<manual_software_links>`（非下载请求即使 links 存在也不进 context/sources）。
- 修复：gate 前先 `$profile['piData']=$state`（handle() 开头 unset 过，flow_guide still 分支以前靠 engine_answer 内部 set，gate 挪前要自己 set）。
- 测试：无 chunk + links + 非下载 → handoff 且 Engine 未调用；still + hits=[] → handoff 且 Engine 未调用；software 明确请求仍 guide。

## 2026-12-16 晚（下载 intent 改由现有 LLM 判断，独立分支）

- **不再用关键词判断下载意图**：删掉 `is_software_download_request()` / `manual_context_can_answer()`。
  `flow_describe` / `flow_confirm` / `flow_guide` 三个已有 planner JSON 输出新增 `intent`：
  `download | troubleshoot | unclear`，由模型结合上下文判断“这一轮”想做什么（历史提过下载不算）。
  state 存 `flow.intent`。
- `engine_answer` 的共用 gate 改为三路：
  - `intent=download` → `software_links_reply()` 直接回选中型号的下载链接（`lisun_online_aftersale_download_text`，`{code}/{links}` 占位），**不调 Engine**；
  - `intent=unclear` 且有下载链接 → 一句澄清 `lisun_online_aftersale_download_clarify_text`，不调 Engine；
  - 其余：必须 `manual_context_has_body()` 有 `<manual_excerpt>`，否则 handoff，不调 Engine。
- `manual_context()` 只有在 `flow.intent === 'download'` 时才附 `<manual_software_links>`。
- `answer_confirmed_issue()` 的首答 gate 去掉，统一由 `engine_answer()` 判断（首答/追问共用）。
- 测试新增：明确下载 → 直出链接且 Engine 调用数不变；`驱动呢？` intent=unclear → 澄清句无 Engine；
  `软件打不开`（前一轮刚给过下载链接）→ troubleshoot，仅链接 → handoff 且 Engine 未调用。
- 新 options 已 seed；probe-review19 验证旧 keyword helper 不存在。

## 2026-12-16 晚（引擎复用 gate 已校验的手册 context）

- 入口 `engine_answer()` 校验通过的 `$ctx`（context + sources）现作为可选第 9 个参数
  传给 `Engine::generate_response(..., $manual_context_override)`；Engine 的 after_sale 分支
  若收到 array 就直接用，不再调 `After_Sale::manual_context()` 二次查询。其它调用方传 null →
  保持旧行为（自动查）。
- 这样索引在两次查询间重建导致第二次查空时，模型仍拿到已通过 gate 的同一份正文和来源。
- 回归：mock `Manual_Index::search` 第一次有 hits、第二次返回 []；断言 Engine 收到带
  `<manual_excerpt>` + sources 的 manual context、`manualRequery===0`、`searchCount===1`。

## v1 还没做 / 已知

- “PI 查不到 / ERP 不可用”仍沿用原来的 not_found/不可用文案（还没自动走 handoff 邮件）。
- 设备切换：客户提到新的型号代码/多词名称 → 重新选设备 + 重置 flow 回到 describe。
- 没有把手册的恢复步骤拆成显式数组（用 engine 再答 + attempts 上限近似“走完”）。
