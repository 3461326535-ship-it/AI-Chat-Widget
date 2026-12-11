<?php
/**
 * 语料评测的评分器：把一次 AI 回复判成可统计的指标。
 *
 * 单独成类是为了能被单元测试直接调用——如果评分逻辑本身没测过，
 * tools/eval-corpus.php 报出来的百分比就没有意义。
 *
 * "什么不是型号"的判定与线上回复门禁共用同一份实现，见
 * includes/class-model-tokens.php。此前两边各写一套，评分器把 LMS-* 当成
 * IES LM-79 标准号、把 RSB-WC1 当成 RS-485 接口，线上又识别不了 IEC/RS485，
 * 指标和线上行为因此长期对不上。
 *
 * @package LISUN_Online_Chat
 */

require_once __DIR__ . '/class-model-tokens.php';

class LISUN_Online_Chat_Eval_Scorer {

    /**
     * 这条语料能不能当"客户开场问题"来评测。
     *
     * ERP 语料是按邮件线程抽的，里面混着签名块、"Missed chat from..." 转录、
     * 地址、表单字段转储。拿它们当开场会污染指标。
     *
     * 不用"必须含问号"来判：真实的询价信常常是
     * "We would also like a quotation for automotive transient test equipment."
     * 这种陈述句，按问号过滤会把它误杀（实测会丢掉 20+ 条有效请求）。
     *
     * @param string $question
     * @return bool
     */
    public static function is_usable_opener($question) {
        $q = trim((string) $question);
        if (mb_strlen($q) < 40 || mb_strlen($q) > 1500) return false;

        $noise = [
            '/missed chat/i',
            '/conversation started on/i',
            '/email address of this buyer is hidden/i',
            '/^\s*trade center/i',
            '/IP Address\s*[:：]/i',
            '/First Name.*Family Name/is',        // 表单字段转储
            '/Cell\/WhatsApp/i',
            '/^(best|kind)\s+regards/i',
            '/^(production|sales|purchasing)\s+(engineer|manager)/i',
            '/^carretera\s+de/i',
            '/^\s*yes,?\s*all right/i',
        ];
        foreach ($noise as $pat) {
            if (preg_match($pat, $q)) return false;
        }
        return true;
    }

    /**
     * 从语料里挑出真正可评测的"开场问题"：每个客户只取第一封，并排掉噪声。
     *
     * @param array $cases [['com_id'=>string,'question'=>string], ...]
     * @return array 过滤后的同结构数组
     */
    public static function select_openers(array $cases) {
        $seen = [];
        $out  = [];
        foreach ($cases as $case) {
            $comId = (string) ($case['com_id'] ?? '');
            $q     = (string) ($case['question'] ?? '');
            if ($comId !== '') {
                if (isset($seen[$comId])) continue;   // 只要第一封
                $seen[$comId] = true;
            }
            if (!self::is_usable_opener($q)) continue;
            $out[] = $case;
        }
        return $out;
    }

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
     * @param string $question 客户原话（用于排除客户自己提到的编号）
     * @param string $savedCategory 报告里已保存的品类证据（离线复评用）
     * @return array
     */
    public static function score_reply($reply, array $sources, array $codes, $expectedCategory = '', $question = '', $savedCategory = '') {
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
        //
        // 用线上门禁同一份提取器（Model_Tokens::extract）。之前这里自写了一条
        // 要求"必须含数字"的正则，会漏掉 D-UV-2（首段只有 1 个字母）和
        // HVR-FAKE（整段没有数字）这类编造型号，让评测的编造率虚低。
        $candidates = LISUN_Online_Chat_Model_Tokens::extract($reply);
        $hallucinated = [];
        $asked = strtoupper(trim((string) $question));
        $erp = LISUN_Online_Chat_Model_Tokens::erp_codes();
        foreach ($candidates as $cand) {
            $token = strtoupper(trim($cand));
            $norm  = preg_replace('/[^A-Z0-9]/', '', $token);
            if (strlen($norm) < 4) continue;      // 太短，多为单位/标准号前缀
            // 标准号、IP/IK 等级、接口名、指标名、证书号不是型号
            if (LISUN_Online_Chat_Model_Tokens::is_non_model($token)) continue;
            // ERP 里真实存在、只是没上官网的细分型号也不算编造（与线上门禁同一份清单）
            if (isset($erp[$token]) || isset($erp[$norm])) continue;
            // 客户自己在问题里提过的，不算 AI 编造
            if ($asked !== '' && strpos($asked, $token) !== false) continue;
            $hit = false;
            foreach ($codes as $code => $cat) {
                if (preg_replace('/[^A-Z0-9]/', '', $code) === $norm) { $hit = true; break; }
            }
            // Real ERP SKU (not on the website) is not a fabrication.
            if (!$hit && isset($erp[strtoupper($token)])) $hit = true;
            if (!$hit && isset($erp[LISUN_Online_Chat_Model_Tokens::normalise($token)])) $hit = true;
            if (!$hit) $hallucinated[] = $cand;
        }

        // 3) 索要联系方式（表单已收集，属硬伤）
        $asksContact = preg_match(
            '/\b(your (e-?mail|phone|phone number|name|company)|share your (e-?mail|phone)|'
            . 'what is your (e-?mail|phone|company)|could you (share|provide) your (e-?mail|phone|contact))/i',
            $reply
        ) === 1;

        // 只有来源带真实产品 code 时，categoryName 才是"产品品类"；
        // 文本块（cases_single / standards_single）的 categoryName 会退回
        // source_type，拿它比品类没有意义，所以这类样本不参与品类统计。
        $topCategory = '';
        foreach ($sources as $src) {
            if (!empty($src['code']) && !empty($src['categoryName'])) {
                $topCategory = (string) $src['categoryName'];
                break;
            }
        }
        // 离线复评：保存的报告里只有 top_category，没有产品 code，重建出的
        // source 过不了上面那道"必须有 code"的检查，品类指标会被清零。
        // 这时用显式传入的已保存品类，保住这项独立指标。
        if ($topCategory === '' && (string) $savedCategory !== '') {
            $topCategory = (string) $savedCategory;
        }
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
        // 品类命中只统计"检索到真实产品行"的样本：文本块的 categoryName 会
        // 退回 source_type，拿它比品类是假指标，宁可分母为 0（输出 null）。
        $catable = array_filter($results, function ($r) {
            return ($r['expected_category'] ?? '') !== '' && ($r['top_category'] ?? '') !== '';
        });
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
