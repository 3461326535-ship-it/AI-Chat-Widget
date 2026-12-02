# AI-Chat-Widget

LISUN 官网 AI 在线客服 —— WordPress 插件源码。

面向客户的售前 AI 接待系统：客户在官网发起咨询，AI 完成需求澄清、产品问答与线索采集，会话结束后把结构化线索交给业务员跟进。

## 目录结构

```
lisun-online-chat.php      插件入口、激活建表、默认配置
includes/                  业务逻辑（22 个类）
  class-chat-api.php       REST 接口：发消息、上传、地理定位
  class-engine.php         对话引擎，决定这一轮答什么
  class-llm.php            多模型适配（DeepSeek/OpenAI/Claude/Gemini/Grok/豆包）
  class-rag.php            知识检索与结果合并
  class-crawler.php        站点抓取、分块、入库
  class-text-embedding.php 文本向量
  class-image-embedding.php 图片视觉向量（CLIP 多模态）
  class-product-embedding.php 产品语义检索
  class-knowledge-base.php 知识片段管理
  class-session.php        会话、访客画像、地理与来源追踪
  class-lead-form.php      WPForms 9600/19670 集成
  class-leads.php          线索后台管理
  class-email.php          会话邮件推送（售前/售后分流）
  class-settings.php       后台设置页
  class-stage-analyzer.php 对话阶段识别
  class-sales-scripts.php  话术库
  class-document-parser.php PDF/文档解析
  class-validator.php      邮箱/电话校验
  class-wpforms.php        WPForms 钩子
  class-bridge.php         配置桥接
  class-rag-debug.php      检索调试
assets/                    前端聊天组件（含 React UMD 构建产物）
data/                      产品库与配置（敏感文件不入库）
templates/                 感谢页模板
vendor/                    composer 依赖（libphonenumber），随仓库分发
```

## 部署

1. 将 `lisun-online-chat/` 整体放入 `/wp-content/plugins/`
2. WordPress 后台启用插件
3. 进入 **LISUN Chat → Settings** 配置：
   - DeepSeek / 豆包 等模型 API Key
   - 邮件收件人与 SMTP
   - IPGeolocation Key（可选，不填则只用免费 ipapi.co）
4. 用 `[lisun_chat]` 短代码嵌入，或开启全站自动注入

## 本地配置（不入库）

`data/config-bridge.json` 存放模型 Key 与站点地址，**已被 .gitignore 排除**。
部署时手工放置，或通过后台设置页写入；不要提交到仓库。

`data/geo-config.php` 同理，用于 `geo.php` 独立端点：

```php
<?php
return ['ipgeolocation_key' => 'YOUR_KEY'];
```

## 环境要求

- PHP 7.4+
- WordPress 5.8+
- MySQL 5.7+ / MariaDB 10.3+
- 需要 `json`、`mbstring`、`curl` 扩展

## 说明

- 插件版本：见 `lisun-online-chat.php` 头部 `Version`
- 前端资源版本：`LISUN_ONLINE_CHAT_VERSION` 常量
- 修改 `assets/js/*.js` 后需同步递增资源版本号以刷新浏览器缓存
