# 线索归因验收

基于 PR #6。升级前备份，部署整个分支后先打开一次 WordPress 后台以执行插件原有的 admin_init 增量迁移。确认 lisun_profiles 表有可空的 lead_attribution 列，清除页面缓存。旧记录不会自动补造广告 ID。回滚代码可保留此列。

- 使用独立浏览器测试账号与测试收件箱，避免向真实客户发信。进入产品页，附带 ?gclid=demo-one&utm_medium=cpc&utm_campaign=demo&utm_term=LED&utm_content=blue ，站内跳到联系页后提交。核对首次、最近、广告、留联页面和标题。真实页面提交可能触发现有邮件或统计逻辑。
- 同一浏览器再次从 ?yclid=demo-two 进入，再经普通来源访问，检查首次来源与最近广告分开。使用新的会话验证新留联，已留联会话保留第一次记录。
- 插件监听配置的业务表单和浮动表单。检查 WPForms 的 Entry ID 和字段名为 GCLID、GBRAID、WBRAID、YCLID、MSCLKID 的非空值。单独保存每笔表单的值，不把不同来源 ID 拼成一次点击。已有 GCLID Preserver 的 wpforms_process_filter 先于完成钩子运行。本插件不改写 WPForms 原始条目。
- 测试聊天留联后在同一个会话提交表单。检查线索 ID 保持一致，表单编号新增。同会话最多保留第一条和最近 19 条表单关联。不同会话不会按邮箱合并。自动保存部分输入不算提交。后台查看不应改变归因。
- 访客端同主机 Cookie 最长回看 30 天，最多 20 个访问节点，超长时优先舍弃旧节点。不会跨子域同步。聊天会话有效期不变。来源为客户端提供的线索，不能证明平台已确认转化。存储页面路径，不保留新 URL 的查询串和片段，另存指定参数。数据库随原有线索保留策略。
- 仅管理员可查看此卡片。默认由 Zaraz 控制地区策略。Encx 控制广告来源、点击 ID 和留联快照，uzbE 控制页面轨迹及访客技术信息。若同时有 WP Consent API，还需对应 marketing / statistics 授权。服务端默认读取 cf_consent（可通过 lisun_zaraz_consent_cookie 指定自定义名称）。未收到有效授权时不采集相应用途。关闭示例 `add_filter('lisun_lead_attribution_enabled', '__return_false');`。此开关也停止原有访客轨迹采集，不会删除历史数据。
- 本改动无广告平台回传。需在实际 WordPress 和缓存环境完成联调。独立测试运行 `php tests/reg_attribution.php` 和 `node tests/reg_attribution.js`。

## Zaraz 联调

1. 在已启用 Zaraz 的测试域名清除测试浏览器的站点数据并使用带模拟 gclid 的地址。欧盟首次打开不应有插件追踪 Cookie。同页勾选 Advertising 后无需刷新即可提交。非欧盟由 Zaraz 设置默认选择，插件不自行推断地区。
2. 仅勾选 Analytics 时确认只有 lisun_visits，撤销 Analytics 后该 Cookie 消失。仅勾选 Advertising 时确认只有 lisun_landing，撤销后清除。重复通知不重复写入。
3. 核对提交请求是否将 cf_consent JSON 传到 WordPress。若代理未转发、Cookie 名不符或测试域名无 CMP，则不会保存相应归因。未授权时不追溯其他页面。该开关不控制外部 WPForms、广告插件或 Zaraz 自身。

## 站点授权模式

在 LISUN Chat → 设置 → 表单与嵌入 → 归因与授权管理中选择模式，保存并清理页面缓存。现有站默认保留 Zaraz。高级设置允许修改两个用途 ID 与 Cookie 名，既有 lisun_zaraz_consent_cookie 过滤器仍优先。切换到其他模式并保存时会清空独立模式的两个开关。

- Zaraz 和 WordPress Consent API 模式在对应接口缺失时不自动切换到独立模式。WordPress 模式单独读取 marketing 与 statistics。
- 独立模式不使用访客同意接口，两个开关默认关闭。仅用于确认允许该采集方式的站点。测试站可按需分别开启广告和分析。
- 完全关闭后，确认新页面移除 lisun_landing 和 lisun_visits，新的提交不写入归因。历史数据不删除。外部插件不受影响。
