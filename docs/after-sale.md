# 售后闭环（PI → ERP → 订单产品 → 说明书）

## 流程

1. 客户选择售后（`consultType = after_sale`）。
2. **服务端硬门槛**：`LISUN_Online_Chat_After_Sale::handle()` 在 `handle_chat()` 调用 LLM 之前执行。
   没有已验证的 PI 时只会回复「请提供 Warranty Card 上的 PI」，不调用引擎、不检索、不给排障/保修判断。
3. 消息里识别到 PI（如 `PILS20260654`）→ `LISUN_Online_Chat_ERP::lookup_pi()`：
   - `saleOrder_getOrderIdByOrderCode` → 订单 ID（未找到时 ERP 返回空 body，按未找到处理）
   - `saleOrder_selectById` → 状态、合同日期、发货信息
   - `saleOrderItems_selectByOrderId` → 商品明细（只取 code / name_en / quantity / shipment_quantity / unit；
     价格、成本、利润等一律丢弃，不入库、不传给模型）
4. 验证成功：用自然口吻说「找到了你的订单，上面有 N 件仪器，包括 A、B、C…哪一件有问题？」（不列 10 项编号清单）。
   客户直接用设备名（如 "glow-wire tester"）回答也能定位（`focus_codes` 会按产品名的特征词匹配）；
   状态存 `wp_lisun_pi_checks`（按 session 一行）。
5. 多产品订单先选择型号或列表编号。选择保存在现有验证记录的 JSON 字段 selected_product_code，无需迁移表结构。追问继续使用该设备，可重新选择。未选择时先澄清。售后图片直接传给视觉模型，不执行全站产品图片匹配。
6. 验证从 ERP 查询时间起 24 小时有效，超时需重新提供 PI。切换 PI 时先清除旧验证，查无订单、接口异常或无产品均不会放行。保修状态按当前日期重新计算，合同日估算不能作为已过保的结论。
7. 后续每轮：`After_Sale::handle()` 返回 null，并给 `$profile['piData']` 挂上验证状态。
   `generate_response()` 里售后 + 已验证时：
   - 跳过售前 RAG（目录、案例、标准）；
   - 用 `LISUN_Online_Chat_Manual_Index::search()` 只从**该订单选定设备对应说明书**里取片段；
   - 追加 `prompt_block()` — 只放事实（PI、当前设备、订单型号、保修）。不再堆口吻 bullet。
   - **口吻（2026-12-15 结构重写，非堆规则）**：默认售后 prompt 从 1723 字的
     「Core Rules 1–8 / Be patient and thorough / Diagnose step by step」改成短人设：
     像人发消息 — 1–2 句、一次一件事、只回答被问的、没听到症状就先问「怎么了」、给一步就等回复。
   - 上下文瘦身：说明书片段 5→3；`strip_device_terms()` 在检索前把已知设备名从 query 去掉
     （否则 "glow wire apparatus" 让 5.3/5.2 排前、9.2.1 掉第 4 被截掉）。
     prompt_block 2508→431 字，manual ctx ~5840→2936 字。
   - 选设备：`handle()` 在已选设备后用 `focus_codes($q,$items,2)`，单字 "temperature" 不得换设备
     （之前会把 ZRS-3H 误换成 TMP-8 Multiplex Temperature Tester）；`is_device_selection_only()`
     判断客户只是报了设备名 → 只回一句 `Got it — the … (code). What's it doing?`，不调模型。

## 说明书索引

表 `wp_lisun_manual_chunks`：按 `manual` 文章的 h1–h4 标题切 section，再按 1400 字符切块。

- 数据源仍是 LISUN Manual 插件的 `manual` post_type，不复制/不改写说明书。
- 型号 → 说明书：用 `post_tag` / `manual_model` 里的型号名匹配 ERP 商品 code。
- 建索引：`php tools/index-manual-chunks.php`（demo1: 237 篇 → 7304 块，12 秒）。
- `save_post_manual` 钩子会重建这一篇的索引。
- 检索：`MATCH(section, content) AGAINST (... IN BOOLEAN MODE)`，无结果时 LIKE 兜底；
  无命中给模型返回 h2/h3 章节大纲，让它追问而不是猜。

## 24 个月保修

`LISUN_Online_Chat_ERP::warranty_for()`：

- 有发货日期：以发货日期起算 24 个月（`basis = ship_date`）。
- 订单未发货（`shipped = false`）：`state = not_started`，保修期尚未开始。
- 已标记发货但没记发货日期：暂以合同日期估算（`basis = contract_date_estimate`），回复中注明是估算。
- 已过期：`state = expired`，给出截止日期。

## 前端不再自己拦 PI（2026-12-15）

`assets/js/lisun-chat.js` 里原来在 `after_sale` 时用 React state `Oe` 做了一次前端兜底：
没检测到「PI …」模式就本地回一段「Thanks for your message. To proceed… need your PI number…」并不发请求。
这个 state 刷新页面 / 关闭重开挂件就丢，而消息记录还在 → 已经验证过的客户会再次被 canned 文案问 PI。

已把这段前端门槛废掉（条件改成 `false`）；所有消息都走后端，由 `class-after-sale.php` 的
服务端硬门槛决定是问 PI 还是进入回答。验证的有效期在服务端（`wp_lisun_pi_checks`，24 小时），
浏览器刷新不影响。为让 Cloudflare 取到新 JS，`class-embed.php` 把聊天脚本版本号加了 `.19`。

## 一次响应 → 多个聊天气泡（messages[]，2026-12-15）

`POST /wp-json/lisun/v1/chat` 的售后响应新增 `messages[]`，同一次请求、同一次模型调用：

```json
{
  "response": "…(完整文本，用于落库/兼容旧前端)…",
  "messages": [
    {"type": "status", "content": "One moment — let me pull up your order."},
    {"type": "text",   "content": "Thanks — I found your order for PI …"},
    {"type": "text",   "content": "Which one are you having trouble with?"}
  ],
  "source": "after_sale",
  "sources": []
}
```

- 前端优先用 `messages[]` 逐条渲染，条与条之间有延迟；`status` 也按**普通气泡**渲染
  （2026-12-15 用户要求：`One moment — let me pull up your order.` 之后按正常气泡渲染就行，
  不再用灰色小字斜体）；
  没有 `messages` 时回退到原来的 `xm(response)` 切分（售前不受影响）。
- `verified_messages()`：状态提示 → 订单信息 → 追问设备。
- 其它售后文案用空行分段（`text_to_messages()` 拆成多条）。
- 模型回答（有 PI 之后）的 `response` 也按空行切成多条 `text`。
- 落库的 `response` 仍是拼好的完整文本；`messages` 只用于显示。

## 参考资料（2026-12-15 修）

在后台线索详情里，助理消息下的「参考资料」由 `LISUN_Online_Chat_Email::filter_referenced_sources()`
按“型号 code 是否出现在回答正文”来筛。自然口吻的售后回答并不重复 ZRS-3H → 5 条说明书来源被全过滤。
现在 `categoryName === 'Manual'` 的来源直接保留（它们就是实际喂给模型的上下文）；
其它产品来源仍按 code-in-text 过滤。

另外两处：

- `After_Sale::is_acknowledgement()` 识别 “ok / ok i get it / thanks / 好的 …”，
  这类闲聊不检索说明书，不会再把 “get” 命中成 Back Side 之类无关章节。
- 当前追问没有关键词（“staying low and steady”）时，`manual_context()` 会用
  `previous_user_query()` 取上一轮真正的问题（跳过当前这条）再搜一次，拿到原来的 5 条
  温度相关说明书片段，而不是空 sources。

注意这里有两层“记忆”：

- **模型上下文**：`generate_response()` 每轮都带 `get_recent_history($sid, 20)` 最近 20 条，一直有；
- **说明书检索（manual_context）**：以前只用当前这句做 query，句子没有关键词就搜不到
  （模型能看到历史，却没拿到对应说明书片段）。所以加了上一轮问题做检索的兜底 query。

## 语义混合召回（2026-12-15）

客服不会按说明书原文说话（中文客户更甚：手册只有英文）。原来的 FULLTEXT 关键词 +
中文→英文查询翻译 + 词覆盖率重排仍是 lexical，换个说法就召不回。

- 向量：`wp_lisun_manual_chunks.embedding_bin`（float32 × 2048，约 8KB/块），用
  `LISUN_Online_Chat_Text_Embedding::get_text_embedding()`（Doubao 多模态 embedding，
  和知识块同一个）。建库：`php tools/embed-manual-chunks.php --batch=16`
  （curl_multi 16 并发，7304 块约 15 分钟；`embedding_bin IS NULL` 断点续跑）。
  重建说明书索引后新 chunk 没有向量 → 关键词照常能查；重跑脚本补齐。
- query：`Manual_Index::search_semantic($query,$codes,5)` 直接 embed 原句 → 在选定设备
  的手册块里算 cosine（≥0.25）。
- **混合，不是纯语义**：`After_Sale::search_manual_chunks()` 同时拿 keyword top3
  （中文会先翻译成英文再搜）与 semantic top5。keyword top1 的 coverage ≥0.6 → 直接信
  keyword；否则 `fuse_chunks()` 用 keyword 排名加分 0.35/0.20/0.10 + cosine 融合取 top3。
- 为什么：全量 embed 后实测「色密度值明显偏低什么情况」semantic top5 = 4.3.3 的设置
  界面（0.492 / 0.475）、1322、1337、1338 — 正确故障行 1336 (0.381) 不在 top5；
  而 keyword（翻译 + 词覆盖重排）把 1336 排第 1、coverage 6/6=1.0，所以这个场景信 keyword。
  反过来「温度上不去 / 温度升不上去」→ 语义 top1 = 9.2.1（0.495 / 0.498）；
  「加热不行」→ top3 里也有 9.2.1。语义补的就是这种 keyword 弱的改写。
- 没有直接用售前 `wp_lisun_knowledge_chunks` 的向量：那张表没有说明书正文
  （source_type 只有 product_parent 748 / cases_single 1289 / standards_single 347 /
  product_child 5185（未 embed）/ manual_correction 1）；crawler 的 post_types 是
  ['products','standards','cases']，不含 manual。所以复用的是同一套 embedding 函数
  (`Text_Embedding::get_text_embedding`) 与 `Vector_Codec`；向量放在 manual_chunks
  自己的表上，因为售后检索要先用订单选中的设备的 manual_id 圈定范围。
- `search()` 本身也改了：FULLTEXT 取 30 候选 → 按 query 词覆盖率（term coverage）
  重排 → top3（否则 MySQL rel 会把反复出现 "color density" 的 4.3.3 顶到前面，
  真正的故障行只排第 7）；中文 query 无命中时 `translate_search_query()` 用 LLM
  翻成英文再搜（transient 12h 缓存）。

## 设置

后台「对话策略」标签页 →「ERP 售后验证」卡片：ERP 地址 / 账号 / 密码。

选项：`lisun_online_erp_url`、`lisun_online_erp_user`、`lisun_online_erp_pass`。

**全部只从后台设置读取**，代码里没有默认地址或默认账号；三项任一为空即视为未配置
（`lookup_pi()` 返回 `not_configured`，不会回退到写死的地址）。

## 关键文件

| 文件 | 作用 |
|---|---|
| `includes/class-erp.php` | ERP HTTP 登录（JSESSIONID）+ PI 查询 + 订单产品 + 保修计算 |
| `includes/class-manual-index.php` | 说明书分块索引、型号→说明书映射、检索 |
| `includes/class-after-sale.php` | 售后闸门、验证状态、确认文案、说明书上下文、prompt block |

## 测试

- `tests/reg_after_sale.php`（纯逻辑）：PI 提取、ERP 响应解析、白名单字段、24 月保修、
  section 切分、chunk、查询词、focus codes。
- `tools/probe-after-sale.php`（demo1）：闸门、真实 ERP 查询、无效 PI、验证状态、检索。
- `tools/probe-after-sale-chat.php`：真实 `WP_REST_Request` → `handle_chat()` 全链路（LLM）。
- `tools/probe-after-sale-prompt.php`：用 `pre_http_request` 拦截 LLM 调用，检查 system prompt。

## 已知限制

- ERP 状态名是中文（如「采购中」），目前不发给客户，仅用于内部判断。
- 发货日期字段目前样例订单为空；保修从发货日期起算的逻辑已实现，待有发货数据的订单验证。
- 说明书图片（img）只保留 alt 文本，暂不展示原图。

离线多轮测试：`php tests/reg_after_sale_session.php`，使用模拟 ERP 缓存、数据库、说明书索引及模型提供商。
