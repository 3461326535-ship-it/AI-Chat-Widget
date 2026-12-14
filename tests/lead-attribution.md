# 线索归因验收

基于 PR #6。升级前备份，部署整个分支后先打开一次 WordPress 后台以执行插件原有的 admin_init 增量迁移。确认 lisun_profiles 表有可空的 lead_attribution 列，清除页面缓存。旧记录不会自动补造广告 ID。回滚代码可保留此列。

- 使用独立浏览器测试账号与测试收件箱，避免向真实客户发信。进入产品页，附带 ?gclid=demo-one&utm_medium=cpc&utm_campaign=demo&utm_term=LED&utm_content=blue ，站内跳到联系页后提交。核对首次、最近、广告、留联页面和标题。真实页面提交可能触发现有邮件或统计逻辑。
- 同一浏览器再次从 ?yclid=demo-two 进入，再经普通来源访问，检查首次来源与最近广告分开。使用新的会话验证新留联，已留联会话保留第一次记录。
- 插件监听配置的业务表单和浮动表单。检查 WPForms 的 Entry ID 和字段名为 GCLID、GBRAID、WBRAID、YCLID、MSCLKID 的非空值。单独保存每笔表单的值，不把不同来源 ID 拼成一次点击。已有 GCLID Preserver 的 wpforms_process_filter 先于完成钩子运行。本插件不改写 WPForms 原始条目。
- 测试聊天留联后在同一个会话提交表单。检查线索 ID 保持一致，表单编号新增。同会话最多保留第一条和最近 19 条表单关联。不同会话不会按邮箱合并。自动保存部分输入不算提交。后台查看不应改变归因。
- 访客端同主机 Cookie 最长回看 30 天，最多 20 个访问节点，超长时优先舍弃旧节点。不会跨子域同步。聊天会话有效期不变。来源为客户端提供的线索，不能证明平台已确认转化。存储页面路径，不保留新 URL 的查询串和片段，另存指定参数。数据库随原有线索保留策略。
- 仅管理员可查看此卡片。接入 WP Consent API 时服从 marketing 状态。未接入时默认启用，请在上线前按站点同意策略配置 lisun_lead_attribution_enabled 过滤器及页面缓存。关闭示例 `add_filter('lisun_lead_attribution_enabled', '__return_false');`。此开关也停止原有访客轨迹采集，不会删除历史数据。
- 本改动无广告平台回传。需在实际 WordPress 和缓存环境完成联调。独立测试运行 `php tests/reg_attribution.php` 和 `node tests/reg_attribution.js`。
