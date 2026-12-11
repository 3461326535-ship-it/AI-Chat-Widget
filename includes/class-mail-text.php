<?php
/**
 * 邮件正文切分：只保留客户本次写的内容，去掉引用历史与签名。
 *
 * 为什么需要
 *   1. 评测：拿整封邮件当"客户提问"，等于把客户的问题和我们自己上一封的营销
 *      模板一起喂进去。实测 EMI 那条，用整封 1859 字符检索，产品行被
 *      cases_single 挤到后面；用截断后的干净提问，EMI-9KB 稳居第 1。
 *   2. 线上：同一段引用历史会污染查询向量。我们自己的模板（"LISUN is the
 *      leader… Goniophotometer, Integrating Sphere…"）和 cases_single 案例块高度
 *      相似，于是案例块抢走了产品行的名额。
 *
 * 所以切分规则必须是**一份实现，两处共用**：评测数据集构建 + 线上查询清洗。
 * 判断逻辑移植自用户早前写的控制台脚本 extractLatestContent()，并补上了中文、
 * 西语、德语、俄语等客户邮件里常见的引用分隔标记。
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Mail_Text {

    /**
     * 引用历史的分隔标记。
     *
     * 取"最早出现"的那个作为截断点——和原脚本一致。
     */
    const QUOTE_PATTERNS = [
        // 英文
        '/-{3,}\s*Original Message\s*-{3,}/i',
        '/-{3,}\s*Original message\s*-{3,}/i',
        '/_{10,}/',
        '/^On\s+.+wrote:\s*$/im',
        // 中文
        '/-{3,}\s*原始邮件\s*-{3,}/u',
        '/-{3,}\s*原始郵件\s*-{3,}/u',
        '/^在\s*.+写道[:：]\s*$/mu',
        // 西语 / 葡语
        '/^Enviado el:\s*.+$/im',
        // 德语
        '/^Gesendet:\s*.+$/im',
        // 法语
        '/^Envoyé de mon\b/mu',
        // 韩语
        '/^보낸 사람[:：]/mu',
        '/^보낸날짜[:：]/mu',
    ];

    /**
     * 邮件头名。单个 "Date:" 不足以判定为引用历史 —— 客户粘贴的测试报告、
     * 规格表里本来就可能有一行以 Date / To 开头。只有"至少两个不同的头
     * 紧挨在一起"才是真的邮件头块。
     */
    const HEADER_NAMES = [
        'From', 'Sent', 'To', 'Cc', 'Bcc', 'Subject', 'Date', 'Reply-To',
        '发件人', '收件人', '抄送', '主题', '发件时间',
        // 西语 / 葡语
        'De', 'Para', 'Enviado', 'Enviado el', 'Asunto', 'Assunto',
        // 德语
        'Von', 'An', 'Gesendet', 'Betreff',
        // 法语 / 意大利语
        'Objet', 'Oggetto',
        // 俄语
        'От', 'Кому', 'Отправлено', 'Тема',
    ];

    /** 两个邮件头之间最多隔多少字符仍算"同一块"（真实邮件头通常几十字符一行）。 */
    const HEADER_BLOCK_MAX_GAP = 600;

    /**
     * 找出"邮件头块"的位置：至少两个不同的头名紧邻出现。
     *
     * 这样既能认出真正的引用历史（From + Sent + To + Subject），
     * 又不会被客户正文里单独一行 `Date: 2026-03-01` 骗到。
     *
     * @param string $text
     * @return int|null 块起始偏移；没有邮件头块时返回 null
     */
    private static function header_block_offset($text) {
        $hits = [];
        foreach (self::HEADER_NAMES as $name) {
            $pattern = '/^' . preg_quote($name, '/') . '\s*[:：]/imu';
            if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as $row) {
                    $hits[] = ['pos' => $row[1], 'name' => $name];
                }
            }
        }
        if (count($hits) < 2) return null;

        usort($hits, function ($a, $b) { return $a['pos'] <=> $b['pos']; });

        for ($i = 0; $i < count($hits) - 1; $i++) {
            $gap      = $hits[$i + 1]['pos'] - $hits[$i]['pos'];
            $similar  = $hits[$i + 1]['name'] === $hits[$i]['name'];
            if ($gap <= self::HEADER_BLOCK_MAX_GAP && !$similar) {
                return $hits[$i]['pos'];
            }
        }
        return null;
    }

    /**
     * 只保留最新一段内容。
     *
     * @param string $text 邮件或消息全文
     * @return string 干净正文；原文没有引用标记时原样返回（trim 后）
     */
    public static function latest_content($text) {
        $text = (string) $text;
        if (trim($text) === '') return '';

        $candidates = [];

        foreach (self::QUOTE_PATTERNS as $pattern) {
            if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                $candidates[] = $m[0][1];
            }
        }
        $header = self::header_block_offset($text);
        if ($header !== null) $candidates[] = $header;

        // 取最早的截断点，且要求它前面确实还有正文。否则说明整段本身就是
        // 引用（例如客户只转发了旧邮件），那就原样返回，绝不返回空串 ——
        // 之前用 `$pos === 0` 判断，开头多一个换行就会把一个完整提问清空。
        $splitAt = null;
        foreach ($candidates as $pos) {
            if (trim(substr($text, 0, $pos)) === '') continue;
            if ($splitAt === null || $pos < $splitAt) $splitAt = $pos;
        }

        $latest = $splitAt === null ? $text : substr($text, 0, $splitAt);
        $latest = trim($latest);

        return $latest === '' ? trim($text) : $latest;
    }

    /**
     * 判断这段文本是不是"客户本轮的提问"。
     *
     * 用于评测集筛选：切分后如果只剩客套话/签名，就不该当测试用例。
     *
     * @param string $text
     * @return bool
     */
    public static function looks_like_inquiry($text) {
        $t = trim((string) $text);
        // 中文一句话的信息量比英文高，"请报价"这种 17 个字符就是完整需求，
        // 所以阈值按字符数放宽到 10；纯客套由下面的正则兜。
        if (mb_strlen($t) < 10) return false;
        // 纯客套：thank you / regards / 单独一句 thanks
        if (preg_match('/^(dear\s+\w+,?\s*)?(thank(s| you)[^.!?]*[.!]?\s*)?(best|kind)\s+regards/i', $t)) {
            $rest = preg_replace('/^(dear\s+\w+,?\s*)?(thank(s| you)[^.!?]*[.!]?\s*)?(best|kind)\s+regards.*$/is', '', $t);
            if (trim((string) $rest) === '') return false;
        }
        // 至少要有"想要/需要/请报价/能不能"之类的意向信号，或是明确的问句
        $signals = '/\b(need|want|would like|require|looking for|interested|quote|quotation|price|'
                 . 'please|could you|can you|do you|how much|recommend|suggest)\b|'
                 . '需要|想|请问|报价|多少钱|推荐|是否|能不能/i';
        if (preg_match($signals, $t)) return true;
        // 中文邮件用全角问号，只查半角会漏掉"你们有 EMI-9KB 吗？"
        return strpos($t, '?') !== false || strpos($t, '？') !== false;
    }
}
