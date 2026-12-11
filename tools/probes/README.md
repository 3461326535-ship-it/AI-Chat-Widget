# 一次性诊断脚本（probes）

这些脚本是在排查具体问题时写的**一次性探针**，不是日常运维工具。
留着是为了以后遇到同类问题能对照当时怎么验的，不要当成正式入口。

| 脚本 | 当时用来查什么 |
|---|---|
| `analyze-chunks.php` | 知识库 chunk 的分布/重复情况 |
| `analyze-standards.php` | 标准条目的抽取质量（第一版） |
| `analyze-standards2.php` | 标准条目抽取质量（第二版，上一版的修订） |
| `count-product-images.php` | 统计产品图片数量，确认"到底有多少张图" |
| `measure-phash.php` | 单图 pHash 距离自测，用来定 `PHASH_MAX_DISTANCE` |
| `probe-figure-match.php` | 图号指纹匹配的命中率 |
| `probe-image-match.php` | 图片匹配的单点验证 |
| `probe-image-vectors.php` | 图片向量是否真的入库 |
| `probe-rag.php` | RAG 分层的实际返回 |
| `probe-vision.php` | 视觉模型能不能读图（连通性） |
| `probe-vision-e2e.php` | 视觉 → 检索的端到端链路 |
| `probe-vision-extract.php` | 视觉抽取（图号/型号）的原始输出 |

需要**长期使用**的工具留在 `tools/` 根目录：构建索引、评测、质量验证、端到端复现。

用法约定：这些脚本都只读或只写各自的临时表，不碰线上数据。
真要重跑其中某一个，先看文件头的注释确认它当时的假设是否还成立。
