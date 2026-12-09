# 型号门禁：识别真实 ERP 型号，只拦真正的编造

> 2026-12-09。对应业务反馈：88 封真实客户邮件复跑时，26 条回复被门禁改写成
> "suitable model" 加一句 "Let me confirm the exact model"。

## 一、根因

`includes/class-engine.php` 的回复后置门禁把"不在 `data/products.json` 里"直接
当成"AI 编造"，于是把两类完全合法的文本也改写了：

1. **真实存在、但没上官网的 ERP 细分型号**
   业务规则是"细分型号不上官网，只在 ERP 里"（`data/products.json` 只有 730 个
   主型号 code）。实测被拦的 15 个真实型号：
   `ESD61000-2C`、`LSP-3KVAS`、`LSG-1800B`、`LSG-1800A`、`LSG-1700B`、
   `LSG-1800BCCD`、`LMS-7000VIS-NIR`、`LMS-7000UV-VIS-NIR`、`EMI-9KC`、
   `RSB-WC1`、`RSB-WC2`、`LS-DDT2-AB`、`OSP3202E`、`SUG255PX-20KV`、`T440V100A`。
   其中 `ESD61000-2C` 会被"变体回退"改写成 `ESD61000-2`（另一个真实型号），
   `LMS-7000UV-VIS-NIR` 会被改成 `LMS-7000` —— 比写成 "suitable model" 更危险。

2. **根本不是型号的令牌**
   `extract_model_numbers()` 里只有一份手工维护的 7 个标准前缀（IEC/ISO/GB/EN/
   UL/CIE/ANSI/DIN/JIS/CISPR/IEEE），挡不住接口名、指标名、证书号、更多标准组织：
   `UV-A`、`RS485`、`RS-485`、`TM-30`、`QTLS20263986/38/06`（报价/证书号）、
   `NMX-J-417-ANCE`（墨西哥标准）。

3. **两套判定互相打架**
   评测器 `includes/class-eval-scorer.php` 另有一份 `NON_MODEL_PATTERN`，而且写错
   了两处：裸 `LM` 会把所有 `LMS-*` 产品当成 IES LM-79 标准，裸 `RS` 会把真实 ERP
   型号 `RSB-WC1` 当成 RS-485 接口。线上门禁又识别不了 IEC/RS485。于是"评测口径"
   和"线上行为"长期对不上。

## 二、修复设计

### 1. 一份共享判定：`includes/class-model-tokens.php`（新增）

- `LISUN_Online_Chat_Model_Tokens::NON_MODEL_PATTERN` —— 唯一的"不是型号"规则：
  标准组织/标准号（含 NMX、KS、SASO、GOST、IRAM、ABNT、SABS、VDE、CSA、IES、
  LM-79/80、TM-30、ZH、JEITA）、IP/IK 等级、接口协议（RS-485/RS485/RS232/USB/
  LAN/WiFi/Modbus）、指标名（UV-A/B/C、CRI、CCT、PPFD、LUX、SPD）、
  QT 开头的报价/证书号。
- `is_non_model($token)` —— 供线上门禁与评测器共同调用。
- `normalise($code)` —— 标点无关比较（`ESD-61000-2` ≡ `ESD61000-2`）。
- `extract($text, $limit)` —— 型号抽取（原 `extract_model_numbers()` 的正则、
  子串抑制、长度/单位过滤整体迁移过来），先做子串抑制再剔除"不是型号"，
  这样 `NMX-J-417-ANCE` 会连带吞掉它自己的碎片 `J-417-ANCE`，不会误改写。
- `erp_codes()` —— 下面这份 ERP 白名单的懒加载。

`class-engine.php::extract_model_numbers()`、`known_erp_codes()`、
`normalise_code()` 都改成薄封装；`class-eval-scorer.php` 删掉自己的常量，
改调共享判定。全仓库只剩一套规则。

### 2. ERP 型号白名单：`data/erp-codes.json`（新增）

- **内容**：115 个代码的纯字符串数组，**没有任何产品文本**，2457 字节。
- **来源**：
  1. ERP 导出的 `code` 列（100 个）；
  2. 业务确认的 15 个 ERP 细分型号（见上）。
     之所以要人工补：磁盘上那份 `all_products_1816_2026-06-26.json` 标称
     `total=1816`，但实际 `root` 是 1900 行 = 同一页 100 个产品重复 19 次
     （导出器分页失效），其中只能找到 `LSP-3KVAS`、`ESD61000-2C` 两个目标代码。
     换成完整导出后重跑生成脚本即可，不需要改代码。
- **加载成本**：只在"回复里出现官网目录没有的代码"时才读，`file_get_contents`
  + `json_decode` 一个 2.4 KB 文件，单次进程内 `static` 缓存，实测 < 0.1 ms。
  文件缺失/损坏时返回空表，行为退回修复前的严格模式（不会因此放行编造）。
- **重新生成**：
  ```
  php tools/build-erp-codes.php --erp=/path/all_products_1816_2026-06-26.json
  ```
  脚本内置断言：`LSG-5060`、`ZRS-3HN`、`D-UV-2`、`XD-80X`、`LSG-6800` 绝不允许
  出现在输出里。

### 3. 门禁语义

`find_unverified_models()` 现在只有在代码**同时不在官网目录和 ERP 白名单**时才返回，
才触发改写/追加确认语。ERP 真实型号只被"识别"，不会被替换、也不会被降级成
"suitable model"；编造型号照旧拦截。

## 三、效果

- 23 个已知误报令牌（15 ERP + 8 非型号）：修复前 23/23 被拦，修复后 0/23。
  证据见 `tests/reg_no_false_block.php` 第 7~9 节。
- 5 个已知编造型号：修复后仍 5/5 被拦（含 `LSG-5060` / `ZRS-3HN` / `D-UV-2` /
  `XD-80X` / `LSG-6800`）。
- 保存的 88 条回复里，25 条带门禁改写尾巴（服务端日志记录 26 条，日志不在本机）；
  用新门禁复跑这 88 条，需要改写的回复为 0。
- 同一批回复用 `tools/eval-rescore.php` 复评：编造型号率 63.6% → 0.0%
  （评测器只取 16 条可用开场）；对全部 88 条按同一口径重算为 1.1%，剩下的一条是
  `AC 85`（电压范围被评分器正则切开），属于评分器口径问题，与门禁无关。

## 四、测试

```
php tests/run.php                                              # 14/14
php -d extension_dir=D:\ext -d extension=mbstring tests\reg_no_false_block.php
```

`tests/reg_no_false_block.php` 新增：
第 7 节（16 个标准/等级/接口/指标/证书号令牌不当作型号）、
第 8 节（15 个 ERP 型号识别但不改写、白名单自检、编造型号不在白名单）、
第 9 节（`ESD61000-2C` 与 `IEC 61000-4-2` 同句时不互相误伤，只替换 `LSG-5060`）、
第 10 节（评分器与门禁共用同一判定）。

`tests/reg_model_rewrite.php` 新增 5 条 ERP 型号"不进替换流程、原文完整保留"。

PHP 8.0.30 与 8.5.5 均通过；编码回归 `reg_encoding` 通过。

## 五、残余风险与有意不改的部分

1. **标准前缀形状的令牌不再当型号**：`IP1000`、`UV-305` 这类会被当成等级/指标而不是
   型号，因此不会被门禁拦截。真实目录里 `EN62471-C`、`IK01-07` 也属于这个形状 ——
   它们不会被改写（安全方向），但也不会进入提示词"允许型号"列表。
2. **只收录了快照里有的 ERP 代码**：白名单是数据文件，ERP 新增细分型号需要重跑
   `tools/build-erp-codes.php`，否则仍按编造处理（保守方向）。
3. **未列入白名单的真实变体仍走父型号回退**：例如 `ESD61000-2A` 目前仍被替换成
   `ESD61000-2`（`tests/reg_model_rewrite.php` 与 `tests/reg_no_false_block.php`
   第 4/5 节锁定的既有行为）。业务确认后可加入白名单，代码不用改。
4. **ERP 独有型号会原样出现在回复里**：门禁不再改写它，但"细分型号不上官网"是
   销售策略而不是安全边界，本次没有在回复层面做额外拦截（按要求只做"不破坏"）。
5. **不做模糊/家族匹配**：不会因为 `LSG-1890B` 存在就放行 `LSG-1899B`，否则编造
   拦截会被削弱。
