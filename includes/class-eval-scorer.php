<?php
/**
 * 语料评测的评分器：把一次 AI 回复判成可统计的指标。
 *
 * 单独成类是为了能被单元测试直接调用——如果评分逻辑本身没测过，
 * tools/eval-corpus.php 报出来的百分比就没有意义。
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Eval_Scorer {

    /**
     * 目录里真实存在的型号 → 品类。
     *
     * @param string $productsJson data/products.json 路径
     * @return array<string,string>
     */
    public static function catalogue_codes($productsJson = '') {
        if ($productsJson === '') $productsJson = dirname(__DIR__) . '/data/products.json';
        if (!is_file($productsJson)) return [];
        $rows = json_decode((string) file_get_contents($productsJson), true);
        $codes = [];
        foreach ((array) $rows as $r) {
            $c = strtoupper(trim((string) ($r['code'] ?? '')));
            if ($c !== '') $codes[$c] = (string) ($r['categoryName'] ?? '');
        }
        return $codes;
    }

    /**
     * 从客户原话猜期望品类（用 ask-fields.json 的 category_keywords）。
     *
     * @param string $question
     * @param array  $askCfg ask-fields.json 解析后的数组
     * @return string 猜不出时返回空串
     */
    public static function expected_category($question, array $askCfg) {
        $hay = ' ' . strtolower((string) $question) . ' ';
        foreach (($askCfg['category_keywords'] ?? []) as $cat => $kws) {
            if ($cat === '_comment') continue;
            foreach ((array) $kws as $kw) {
                $kw = strtolower(trim((string) $kw));
                if ($kw !== '' && strpos($hay, $kw) !== false) return (string) $cat;
            }
        }
        return '';
    }

    /**
     * 给一次回复打分。
     *
     * @param string $reply
     * @param array  $sources 接口返回的 sources
     * @param array  $codes   catalogue_codes() 的结果
     * @param string $expectedCategory
     * @return array
     */
    public static function score_reply($reply, array $sources, array $codes, $expectedCategory = '') {
        $reply = (string) $reply;
        $upper = strtoupper($reply);

        // 1) 提到了哪些真实型号
        $found = [];
        foreach ($codes as $code => $cat) {
            if (preg_match('/(?<![A-Z0-9])' . preg_quote($code, '/') . '(?![A-Z0-9])/', $upper)) {
                $found[] = $code;
            }
        }

        // 2) 回复里形似型号、但目录里没有的 → 编造
        preg_match_all('/\b[A-Z]{2,6}[- ]?[A-Z0-9]{1,6}[- ]?\d[A-Z0-9-]*\b/', $reply, $m);
        $hallucinated = [];
        foreach (array_unique($m[0] ?? []) as $cand) {
            $norm = preg_replace('/[^A-Z0-9]/', '', strtoupper($cand));
            if (strlen($norm) < 4) continue;      // 太短，多为单位/标准号前缀
            $hit = false;
            foreach ($codes as $code => $cat) {
                if (preg_replace('/[^A-Z0-9]/', '', $code) === $norm) { $hit = true; break; }
            }
            if (!$hit) $hallucinated[] = $cand;
        }

        // 3) 索要联系方式（表单已收集，属硬伤）
        $asksContact = preg_match(
            '/\b(your (e-?mail|phone|phone number|name|company)|share your (e-?mail|phone)|'
            . 'what is your (e-?mail|phone|company)|could you (share|provide) your (e-?mail|phone|contact))/i',
            $reply
        ) === 1;

        $topCategory = isset($sources[0]['categoryName']) ? (string) $sources[0]['categoryName'] : '';
        $expectedCategory = (string) $expectedCategory;

        return [
            'questions'         => substr_count($reply, '?'),
            'asks_contact'      => $asksContact,
            'codes_found'       => array_values(array_unique($found)),
            'grounded'          => count($found) > 0,
            'hallucinated'      => array_values(array_unique($hallucinated)),
            'expected_category' => $expectedCategory,
            'top_category'      => $topCategory,
            'category_match'    => $expectedCategory !== '' && $topCategory !== ''
                                   && strcasecmp($expectedCategory, $topCategory) === 0,
            'reply_len'         => mb_strlen($reply),
        ];
    }

    /**
     * 汇总一组评分结果。
     *
     * @param array $results score_reply() 的数组
     * @return array
     */
    public static function summarise(array $results) {
        $n = count($results);
        if ($n === 0) {
            return ['cases' => 0, 'grounded_rate' => null, 'hallucination_rate' => null,
                    'asks_contact_rate' => null, 'multi_question_rate' => null,
                    'category_match_rate' => null, 'category_cases' => 0];
        }
        $count = function ($key) use ($results) {
            return count(array_filter($results, function ($r) use ($key) { return !empty($r[$key]); }));
        };
        $catable = array_filter($results, function ($r) { return ($r['expected_category'] ?? '') !== ''; });
        $catHit  = count(array_filter($catable, function ($r) { return !empty($r['category_match']); }));

        return [
            'cases'               => $n,
            'grounded_rate'       => round($count('grounded') / $n, 3),
            'hallucination_rate'  => round($count('hallucinated') / $n, 3),
            'asks_contact_rate'   => round($count('asks_contact') / $n, 3),
            'multi_question_rate' => round(count(array_filter($results, function ($r) {
                return ($r['questions'] ?? 0) > 1;
            })) / $n, 3),
            'category_match_rate' => $catable ? round($catHit / count($catable), 3) : null,
            'category_cases'      => count($catable),
        ];
    }
}
