# LISUN 客服组件 — React 源码

WordPress 插件里加载的 `assets/js/lisun-chat.js` 是这个目录构建出来的产物。
把源码纳入版本管理，是为了让前端改动可以 review、可以 diff，而不是直接改压缩后的 bundle。

## ⚠️ 当前快照与线上产物存在落差

本目录是原型仓库 `ai.humanlifeos.art_8XtCi.tar.gz` 的 `app/` 快照。
比对线上 `assets/js/lisun-chat.js`（290 KB）与本地构建（235 KB）后确认：
**这段源码比线上产物旧，缺少以下已在线上生效的功能**。

| 功能 | 源码快照 | 线上 bundle |
|---|---|---|
| `presaleGreeting` / `aftersaleGreeting` 可配置话术 | ❌ | ✅ |
| 售前 / 售后 Consult Type 选择器 | ❌ | ✅ |
| 会话恢复 `/session/restore` | ❌ | ✅ |
| 关闭页面时自动提交 `/chat/close` | ❌ | ✅ |
| 售后 PI 号 / Warranty Card 提示 | ❌ | ✅ |

因此**现在不要用本目录的构建产物覆盖线上 bundle**，否则会回退上述功能。
在拿到包含这些功能的源码之前，线上 bundle 的改动仍通过
[`tools/patch-presale-bundle.py`](../tools/patch-presale-bundle.py) 完成，该脚本：

* 只匹配唯一的精确字符串，匹配数不为 1 就失败退出（不会误改）；
* 改完由 `tests/reg_presale_first_turn.php` 断言产物里的行为不变量。

## 补回源码的路径

拿到线上 bundle 对应的那版源码后：

1. 用新版源码替换 `src/`；
2. `npm ci && npm run build:widget`；
3. 确认产物含上表 5 项功能（`grep -c presaleGreeting assets/js/lisun-chat.js` 等）；
4. 删除 `tools/patch-presale-bundle.py` 与其回归断言里的 bundle 字符串检查。

## 构建

```bash
cd frontend
npm ci
npm run build:widget     # → ../assets/js/lisun-chat.js
```

产物必须是 IIFE（无顶层 `import`/`export`），因为
`includes/class-embed.php` 用 `wp_enqueue_script()` 以普通 `<script>` 加载它。

## 目录说明

```
src/widget-main.tsx       组件入口（window.LisunChat.mount）
src/App.tsx               FAB + 面板开关
src/sections/IMessageChat.tsx  iMessage 风格对话主体
src/sections/LeadForm.tsx      预聊天表单
src/lib/api.ts            /chat /lead /chat/close 调用
src/components/ui/        shadcn/ui 组件
```

`server/`（Express + DeepSeek）**没有**纳入本目录：它属于原型侧的服务端，
与本插件的 PHP 后端是两套实现，且其 `.env` / `emailService.ts` 含真实凭据。
