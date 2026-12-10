<?php
/**
 * 图片 → 产品：图号指纹匹配。
 *
 * 为什么不是图片向量：demo1 的图片向量表 607 行、向量 0 条，历史上每次入库
 * 都写成 "[SKIPPED] Multimodal embedding API failed"；而且同类量规的产品照
 * 长得几乎一样，余弦阈值很难标定。
 *
 * 为什么不是「视觉描述 + 语义检索」：把
 * "Figure 1, Figure 2, Figure 5, Figure 11 ..." 丢给语义检索，命中的是
 * 一堆各自含 "Figure 5" 的无关产品（实测 5 条全错）。
 *
 * 真正稳定的是图号集合本身：它是产品规格表的指纹。GNGPL-BS1363 的规格表
 * 正好列出 Figure 1/2/5/11/12/14/15/16/17/23/30/34，而客户发来的主图
 * （12 个子图的拼图）印的正是这些图号 —— 覆盖率 11/12（0.92），
 * 全库第二名只有 0.25。这个匹配可解释、可复算、不花 API 钱。
 *
 * @package lisun-online-chat
 */

if (!defined('LISUN_ONLINE_CHAT_DIR') && defined('ABSPATH')) {
    define('LISUN_ONLINE_CHAT_DIR', dirname(__DIR__) . '/');
}

class LISUN_Online_Chat_Image_Figure_Match {

    const INDEX_FILE = 'data/figure-index.json';

    /** 图号少于这个数就不足以当指纹（"Figure 1" 到处都是）。 */
    const MIN_QUERY_FIGURES = 3;

    /** 至少要覆盖图上这么多比例的图号，才承认是同一个产品。 */
    const MIN_COVERAGE = 0.5;

    /** 第一名要领先第二名这么多，否则算"分不清"，宁可问一句。 */
    const MIN_MARGIN = 0.2;

    /** @var array|null */
    private static $index = null;

    /**
     * 载入并缓存图号索引。
     *
     * @return array code => ['figures'=>string[], 'name'=>string, 'category'=>string]
     */
    public static function index() {
        if (self::$index !== null) return self::$index;

        $dir  = defined('LISUN_ONLINE_CHAT_DIR') ? LISUN_ONLINE_CHAT_DIR : dirname(__DIR__) . '/';
        $path = $dir . self::INDEX_FILE;
        if (!is_file($path)) {
            self::$index = [];
            return self::$index;
        }

        $raw = json_decode((string) file_get_contents($path), true);
        $idx = is_array($raw['index'] ?? null) ? $raw['index'] : [];
        self::$index = $idx;
        return self::$index;
    }

    /**
     * 从任意文本里抽出图号，返回排序去重的字符串数组。
     *
     * @param string $text
     * @return string[]
     */
    public static function figures_of($text) {
        $text = (string) $text;
        $out  = [];
        if (preg_match_all('/\bFigure\s*([0-9]{1,4}[A-Za-z]?)/i', $text, $m)) {
            foreach ($m[1] as $f) $out[strtoupper($f)] = true;
        }
        $keys = array_keys($out);
        sort($keys, SORT_NATURAL);
        return $keys;
    }

    /**
     * 按覆盖率给全库产品排序。
     *
     * @param string[]    $figures 图上的图号
     * @param array|null  $index   默认用缓存索引
     * @return array 每项 code/hit/coverage/precision/name/category/score
     */
    public static function rank($figures, $index = null) {
        $figures = array_values(array_unique(array_map('strtoupper', (array) $figures)));
        if (count($figures) < self::MIN_QUERY_FIGURES) return [];

        $index = $index === null ? self::index() : $index;
        if (empty($index)) return [];

        $total = count($figures);
        $out   = [];
        foreach ($index as $code => $entry) {
            $have = array_flip(array_map('strtoupper', (array) ($entry['figures'] ?? [])));
            $hit  = 0;
            foreach ($figures as $f) {
                if (isset($have[$f])) $hit++;
            }
            if ($hit < 2) continue;

            $out[] = [
                'code'      => (string) $code,
                'hit'       => $hit,
                'coverage'  => $hit / $total,
                'precision' => count($have) > 0 ? $hit / count($have) : 0.0,
                'name'      => (string) ($entry['name'] ?? ''),
                'category'  => (string) ($entry['category'] ?? ''),
                'score'     => round($hit / $total, 4),
                'images'    => array_keys($have),
            ];
        }

        usort($out, function ($a, $b) {
            if ($b['coverage'] !== $a['coverage']) return $b['coverage'] <=> $a['coverage'];
            if ($b['hit'] !== $a['hit'])           return $b['hit'] <=> $a['hit'];
            return $b['precision'] <=> $a['precision'];
        });

        return $out;
    }

    /**
     * 阈值判定：只认"够像且明显领先"的第一名，否则返回 null。
     *
     * @param array $ranked rank() 的结果
     * @return array|null   ['code'=>..., 'score'=>..., ...] 或 null
     */
    public static function decide($ranked, $figures = []) {
        if (empty($ranked)) return null;

        $top = $ranked[0];
        if ($top['coverage'] < self::MIN_COVERAGE) return null;

        $second = $ranked[1] ?? null;
        $margin = $second === null ? 1.0 : ($top['coverage'] - $second['coverage']);
        if ($margin < self::MIN_MARGIN) return null;

        $have = array_flip(array_map('strtoupper', (array) ($top['images'] ?? [])));
        $matched = [];
        foreach ((array) $figures as $f) {
            $f = strtoupper((string) $f);
            if (isset($have[$f])) $matched[] = $f;
        }
        $top['matched_figures'] = $matched;
        $top['margin']          = round($margin, 4);
        unset($top['images']);

        return $top;
    }

    /**
     * 视觉抽取用的提示词。要求只报可见信息，禁止推测。
     *
     * @return string
     */
    public static function extraction_prompt() {
        return "You are reading a photo of industrial test equipment. Report ONLY what is literally\n"
            . "printed or plainly visible. Do not guess a product name or a standard.\n"
            . "Answer in exactly this format, one line each, and omit a line when nothing applies:\n"
            . "FIGURES: <every caption like \"Figure 5\" that appears in the image, comma separated>\n"
            . "PRINTED_MODEL: <any printed model/part number>\n"
            . "PRINTED_STANDARD: <any printed standard number>\n"
            . "ITEM_TYPE: <generic description, e.g. \"metal gauge blocks\">\n"
            . "If the image has no printed text at all, answer only: FIGURES: none";
    }

    /**
     * 从图片读出图号并匹配产品。
     *
     * 失败（无视觉提供商、抽取为空、匹配不过阈值）一律返回空 matches，
     * 调用方据此保持"不猜型号"的行为。
     *
     * @param string $image_url
     * @return array ['figures'=>string[], 'matches'=>array, 'reason'=>string, 'raw'=>string]
     */
    public static function identify_from_image($image_url) {
        $empty = ['figures' => [], 'matches' => [], 'reason' => 'no_vision', 'raw' => ''];

        if (!class_exists('LISUN_Online_Chat_LLM_Failover')) return $empty;
        if (!is_string($image_url) || $image_url === '') {
            $empty['reason'] = 'no_image';
            return $empty;
        }

        $failover = new LISUN_Online_Chat_LLM_Failover();
        if (!$failover->has_providers()) return $empty;

        $result = $failover->generate(
            self::extraction_prompt(),
            [['role' => 'user', 'content' => 'List the printed labels in this image.']],
            [$image_url]
        );
        if ($result === null) {
            $empty['reason'] = 'extract_failed';
            return $empty;
        }

        $raw     = (string) ($result['response'] ?? '');
        $figures = self::figures_of($raw);
        if (count($figures) < self::MIN_QUERY_FIGURES) {
            return ['figures' => $figures, 'matches' => [], 'reason' => 'too_few_figures', 'raw' => $raw];
        }

        $ranked  = self::rank($figures);
        $decided = self::decide($ranked, $figures);
        if ($decided === null) {
            return ['figures' => $figures, 'matches' => [], 'reason' => 'ambiguous', 'raw' => $raw];
        }

        return [
            'figures' => $figures,
            'matches' => [$decided],
            'reason'  => 'matched',
            'raw'     => $raw,
        ];
    }
}
