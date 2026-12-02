# LISUN AI 客服 — 问题登记与迭代规划

> 目的：把"业务员抱怨 AI 一直提问"转成可复现、可验收、可回归的条目。
> 原则：**先复现，再修复；修完必须留下回归用例。**

---

## 一、范围界定（重要）

本文档只登记 **LISUN 插件自身的缺陷**。

此前把百度客服截图中的问题（已给邮箱仍追问、指定发邮件却安排电话、原话重复、完整需求后仍问基础问题）误登记为插件缺陷，**已移除**。那只是通用 AI 通病的举例，不是本插件问题。

已确认的插件问题集中在：**AI 无法识别客户说的产品，导致反复追问同一件事。**

---

## 二、已确认的缺陷（对真实代码运行后复现）

| 编号 | 问题 | 严重度 | 状态 |
|---|---|---|---|
| BUG-001 | EUT 词表只覆盖照明/电气，其他业务线全部无法识别 | **致命** | 已复现 |
| BUG-002 | 助手自己说的话被计入"客户已提供的信息" | 高 | 已复现 |
| BUG-003 | 国家检测正则匹配任意两字母，误判率极高 | 高 | 已复现 |

---

### BUG-001：EUT 词表只覆盖照明，导致反复追问（核心问题）

**这就是业务员抱怨的"一直问、问不到点"的直接原因。**

`STAGE_PATTERNS['EUT']` 只有一条正则，词表全是照明/电气类：

```
luminaire|LED|ballast|driver|lamp|module|panel|street light|flood light|
downlight|bulb|tube|fixture|power supply|inverter|adapter|charger|battery|
transformer|capacitor|resistor|surge protector|SPD|switch|socket|plug|
connector|cable|wire|motor|generator|appliance|household|industrial|lighting
```

LISUN 实际业务远不止照明。实测 8 个真实场景：

| 客户表述 | 是否识别 |
|---|---|
| 汽车电子 BCI 测试（ISO 11452-4） | ❌ 未识别 |
| UV-A 计量仪（Class A / Class L） | ❌ 未识别 |
| 温湿度环境试验箱 | ❌ 未识别 |
| 光谱辐射计（200–400nm） | ❌ 未识别 |
| 光伏组件 / PV module | ❌ 未识别 |
| 电源适配器安规 | ❌ 未识别 |
| LED 灯具（IEC 60598） | ✅ 识别 |
| 家电安规 | ✅ 识别 |

**识别率 2/8。**

**后果链条**：

```
客户说 "Need a temperature humidity test chamber"
  → EUT 未识别，core_count 不足
  → 系统判定"还不知道要测什么"
  → 下一句问 "What product(s) do you need to test?"
  → 客户：我刚说了啊
  → 再问一轮仍不识别
  → 业务员收到一份问了三遍还是没搞清楚需求的记录
```

**实测输出**（`tests/repro_eut_miss.php`）：

```
[环境试验箱]
  客户: Need a temperature humidity test chamber for electronic components
  → collected: parameters
  → 下一问: What product(s) do you need to test? (e.g., LED luminaires, ...
  ❌ 典型症状：客户已说明产品，系统仍问 "What product(s) do you need to test?"
```

**根因**：词表是按照明行业写的，但 LISUN 是「照明 + 电气测试仪器」双业务线，还有汽车电子、光伏、环境试验等。

**修复方向**：不能靠不断加词。词表永远追不上客户表述。建议改为：

1. 用**产品目录反查**（`data/products.json` 有 2500+ 产品）——客户说 "test chamber"，直接匹配到产品线
2. 保留少量高频同义词作为补充
3. 识别不出来时，问题应该是「确认用途」而不是「你要测什么」——问法要能推进，不能原地打转

---

### BUG-002：助手消息被计入客户信息

**实测**：

```
客户只问: What do you recommend?
系统检出: EUT, parameters, standards   ← 全部来自 AI 自己的回答
```

**根因**：`build_combined_text()` 把 assistant 消息也拼进检测文本。

**影响**：AI 把自己提到过的产品/标准当成"客户已确认"，可能跳过真实缺口，也可能基于假设做推荐。

**修复方向**：检测只用 user 消息 + 表单字段。

---

### BUG-003：国家检测正则误判

**实测**：`/\b([A-Z]{2})\b/` 把任意两个大写字母当国家。

| 原文 | 结果 |
|---|---|
| CE marked | 认成国家 |
| UL listed | 认成国家 |
| PI 12345 | 认成国家 |
| AI technology | 认成国家 |
| MOQ 1 set | 认成国家 |

**影响**：以为知道客户国家，实际不知道。而国家本来可以直接用 IP 定位（`geo.php` 已有能力），不该占用提问配额。

**修复方向**：改用 IP 定位为主；如需文本兜底，用 ISO 3166 白名单严格匹配。

---

## 三、待验证（设计假设，尚未确认是否违反）

这几条属于**设计层面的判断**，不是已确认缺陷。需要先看真实对话确认。

| 编号 | 待验证 | 判断标准 |
|---|---|---|
| Q-01 | 对话里是否还在问联系方式 | 表单必填姓名/邮箱，若对话再问即为浪费 |
| Q-02 | 是否每题必答后再问 | 检查是否存在"只提问不回答"的轮次 |
| Q-03 | 报价类问题是否只回避不给区间 | 检查是否有实质信息 |

Q-01 说明：表单 19670 为必填，不填无法进入对话。所以对话中再询问姓名/邮箱/城市属于冗余。需实测确认插件是否这么做。

---

## 四、修复顺序

### 第 1 步：BUG-001（核心，直接对应业务员抱怨）

这是唯一直接导致"一直问"的缺陷，优先修。

**做法**：
1. 用 `products.json` 产品名/型号/分类构建 EUT 匹配表
2. 客户提到产品线关键词 → 判定 EUT 已识别
3. 补充测试用例覆盖各业务线

**通过标准**：
- 上表 8 个场景全部识别（对照 LED 那两条也必须保持识别）
- 修复后跑 `tests/run.php` 全绿

**回归要求**：照明类场景识别不能退化。

---

### 第 2 步：BUG-002 / BUG-003（确定性高，改动小）

纯算法问题，不涉及产品决策，可一起修。

**通过标准**：
- BUG-002：assistant 内容不再进入 collected
- BUG-003：CE/UL/PI/AI/MOQ 不再被识别为国家

---

### 第 3 步：Q-01~Q-03 实测

用真实对话验证设计假设，确认后再决定是否建缺陷条目。

---

## 五、验收方式

### 单条验收

```
1. 跑复现脚本 → 必须复现
2. 修代码
3. 再跑 → 必须通过
4. 跑全量回归 → 其他条目不能挂
```

### 发布验收

每次发布前必须给出：

- 本次修了哪几条
- 回归结果（通过数/总数）
- 未修条目及原因

---

## 六、当前基线

```
$ php tests/run.php
repro_eut_miss      ❌ 失败（BUG-001 未修）
repro_stage_detect  ❌ 失败（BUG-002/003 未修）
```

失败是预期的——缺陷尚未修复。修完应全绿。

---

## 附：文件位置

| 文件 | 用途 |
|---|---|
| `tests/run.php` | 回归入口 |
| `tests/repro_eut_miss.php` | BUG-001 复现 |
| `tests/repro_stage_detect.php` | BUG-002/003 复现 |
| `tests/probe_eut_vocab.php` | 词表覆盖探查 |
