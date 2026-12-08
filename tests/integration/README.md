# 真实数据库集成验证（opt-in）

两个脚本都需要显式环境变量才会运行，否则 `exit 2`（不算通过）：

| 脚本 | 验证内容 |
|---|---|
| [mysql-codec.php](<mysql-codec.php>) | 真 MySQL 上的 INSTANT 加列、JSON→二进制迁移、BLOB 往返、损坏数据回退 |
| [vector-wpdb.php](<vector-wpdb.php>) | 真 WordPress `wpdb` 下的公共 codec API（需要一套独立 WP 安装） |

两者都不使用反射或假的数据库对象：被测代码是仓库里的
`LISUN_Online_Chat_Vector_Codec` 本体。

## 快速验证脚本

* [run-on-host.sh](<run-on-host.sh>) — 从某台 Linux 主机的 `wp-config.php`
  读取数据库账号，跑 `mysql-codec.php`。凭据只进入环境变量，不回显。
* [check-leftovers.php](<check-leftovers.php>) — 只读检查是否残留一次性表
  （`it_%` / `lisun_it_%`）。

## 安全边界

* `LISUN_RUN_MYSQL_CODEC=1` 与 `LISUN_MYSQL_ALLOW_DISPOSABLE_DB=1` 必须同时设置。
* 主机名只接受 `localhost` / `127.0.0.1`。
* **模式 A**：账号可 `CREATE DATABASE` → 建 `lisun_it_<12hex>` 独立库，结束 `DROP DATABASE`。
* **模式 B**（WordPress 账号通常没有建库权限，通过 `LISUN_MYSQL_DB` 指定已有库）：
  只创建 `it_<12hex>_lisun_*` 随机前缀表，`finally` 里按**精确名字**逐张 `DROP TABLE`；
  不使用 `CREATE TABLE IF NOT EXISTS`，不引用任何已有表。
* 断言失败也会走 `finally` 清理。强杀进程可能残留表，用 `check-leftovers.php` 查、按名删除。
* 不要在存有业务数据的生产库上跑；应使用独立测试库或测试站。

## 实测结果（2026-12-08，MySQL 8.0.45 / PHP 8.2.36）

在测试站 `web1.lisungroup.com` 的库上用模式 B 跑通，**15 项断言全绿**，跑完
`check-leftovers.php` 显示残留表为 0：

```
== 1. 运行时探测不得执行 DDL ==
PASS 探测报告三张表都缺列
PASS 探测后列仍不存在（没有偷偷 ALTER）

== 2. 显式离线 DDL：ALGORITHM=INSTANT 真实可用 ==
PASS 三张表都能 INSTANT 加列（无需表拷贝）
PASS 探测现在报告列已存在

== 3. JSON → 二进制迁移，且保留 JSON 回滚副本 ==
PASS 迁移处理了 1 条（坏 JSON 被跳过）
PASS 统计：二进制 1 / 遗留 1
PASS JSON 回滚副本原样保留
PASS 二进制列字节数 = 维数 × 4
PASS 读回向量误差 < 1e-6 — maxDiff=0.00e+0
PASS 重复迁移幂等（不再处理）

== 4. 损坏 / 维度不符时回退 JSON ==
PASS 截断二进制回退到 JSON
PASS 维度不符回退到 JSON
PASS 非有限值回退到 JSON

== 5. 二进制内容不需要格式标记也能读回 ==
PASS 首字节为 0x00 的向量仍可解码
```

由此确认：MySQL 8.0.45 支持 `ALGORITHM=INSTANT ADD COLUMN`（不触发表拷贝，
`ensure_binary_column()` 已退化为只读探测），并且二进制列与 JSON 列可长期共存。

## 仍未覆盖

`vector-wpdb.php`（真 WordPress 引导）在本机没有可用的独立 WP 安装 + 测试库，
**没有执行**；本机也没有 MySQL 服务。它要求另备一套 WP 环境：

```bash
LISUN_RUN_WP_INTEGRATION=1 LISUN_ALLOW_DISPOSABLE_TABLES=1 \
LISUN_TEST_WP_LOAD=/path/to/wp-load.php LISUN_TEST_DB_NAME=lisun_test \
php -d extension=mbstring -d extension=mysqli tests/integration/vector-wpdb.php
```

未覆盖的范围：完整 RAG 排序质量、引擎对话流程、插件激活钩子、HTTP 端点。
