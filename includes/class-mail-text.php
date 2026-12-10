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
        '/^From:\s*.+$/im',
        '/^Sent:\s*.+$/im',
        '/^To:\s*.+$/im',
        '/^Subject:\s*.+$/im',
        '/^Date:\s*.+$/im',
        '/^On\s+.+wrote:\s*$/im',
        // 中文
        '/-{3,}\s*原始邮件\s*-{3,}/u',
        '/-{3,}\s*原始郵件\s*-{3,}/u',
        '/^发件人[:：]/mu',
        '/^发件时间[:：]/mu',
        '/^在\s*.+写道[:：]\s*$/mu',
        // 西语 / 葡语
        '/^De:\s*.+$/im',
        '/^Enviado el:\s*.+$/im',
        '/^Enviado:\s*.+$/im',
        // 德语 / 法语
        '/^Von:\s*.+$/im',
        '/^Gesendet:\s*.+$/im',
        '/^Envoyé de mon/u',
        // 俄语
        '/^От:\s*.+$/imu',
        '/^Отправлено:\s*.+$/imu',
        // 韩语
        '/^보낸 사람[:：]/mu',
        '/^보낸날짜[:：]/mu',
    ];

    /**
     * 只保留最新一段内容。
     *
     * @param string $text 邮件或消息全文
     * @return string 干净正文；原文没有引用标记时原样返回（trim 后）
     */
    public static function latest_content($text) {
        $text = (string) $text;
        if (trim($text) === '') return '';

        $splitAt = null;
        foreach (self::QUOTE_PATTERNS as $pattern) {
            if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                $pos = $m[0][1];
                if ($pos === 0) continue;               // 整段以引用标记开头：不是客户正文
                if ($splitAt === null || $pos < $splitAt) $splitAt = $pos;
            }
        }

        $latest = $splitAt === null ? $text : substr($text, 0, $splitAt);
        return trim($latest);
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
        return strpos($t, '?') !== false;
    }
}
