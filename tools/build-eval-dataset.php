#!/usr/bin/env php
<?php
/**
 * Build the LISUN pre-sales GOLD EVALUATION dataset from the raw ERP email
 * corpus.
 *
 * Scope: this produces evaluation data only.  Nothing here trains, fine-tunes
 * or otherwise touches a model.
 *
 * What it does
 *   1. cleans every extracted Q&A item (wrapper removal, quoting/signature
 *      stripping, PII placeholder normalisation, language tagging),
 *   2. keeps one opener per customer,
 *   3. derives per-case ground truth from the sales reply, cross-checked
 *      against both catalogues, with explicit `unknown` where it cannot be
 *      established,
 *   4. splits customers into a fixed seed dev/test split (no overlap),
 *   5. writes cases.json / dev.json / test.json / manifest.json /
 *      cleaning-report.json / schema.json / README.md.
 *
 * Usage
 *   php tools/build-eval-dataset.php --corpus=/path/corpus_pairs.json
 *   php tools/build-eval-dataset.php --corpus=... --check   # verify on-disk digest
 *
 * Exit codes: 0 = ok, 1 = --check mismatch, 2 = bad input/arguments.
 *
 * @package LISUN_Online_Chat
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/eval-dataset-lib.php';

define('LISUN_DATASET_NAME', 'lisun-presales-corpus-2026-11');
define('LISUN_DATASET_VERSION', '1.0.0');
define('LISUN_DATASET_SEED', 20261130);
define('LISUN_TEST_RATIO_NUM', 3);   // 30 %
define('LISUN_TEST_RATIO_DEN', 10);

/* ───────────────────────────── CLI ───────────────────────────── */

$root = dirname(__DIR__);
$opts = [
    'corpus'       => getenv('LISUN_CORPUS') ?: (dirname($root) . '/corpus-out/corpus_pairs.json'),
    'products'     => $root . '/data/products.json',
    'erp'          => getenv('LISUN_ERP_CATALOGUE') ?: (dirname($root) . '/fullcat/all_products_1816_2026-06-26.json'),
    'ask_fields'   => $root . '/data/ask-fields.json',
    'out'          => $root . '/datasets/corpus-2026-11',
    'seed'         => LISUN_DATASET_SEED,
    'verbose'      => false,
    'check'        => false,
    'help'         => false,
];

foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--corpus=') === 0) {
        $opts['corpus'] = substr($arg, 9);
    } elseif (strpos($arg, '--products=') === 0) {
        $opts['products'] = substr($arg, 11);
    } elseif (strpos($arg, '--erp=') === 0) {
        $opts['erp'] = substr($arg, 6);
    } elseif (strpos($arg, '--ask-fields=') === 0) {
        $opts['ask_fields'] = substr($arg, 13);
    } elseif (strpos($arg, '--out=') === 0) {
        $opts['out'] = substr($arg, 6);
    } elseif (strpos($arg, '--seed=') === 0) {
        $opts['seed'] = (int) substr($arg, 7);
    } elseif ($arg === '--verbose') {
        $opts['verbose'] = true;
    } elseif ($arg === '--check') {
        $opts['check'] = true;
    } elseif ($arg === '--help') {
        $opts['help'] = true;
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\nUse --help.\n");
        exit(2);
    }
}

if ($opts['help']) {
    echo "Build the LISUN pre-sales gold evaluation dataset.\n\n";
    echo "  --corpus=PATH       corpus_pairs.json (required)\n";
    echo "  --products=PATH     data/products.json (default: repo copy)\n";
    echo "  --erp=PATH          ERP catalogue export (default: ../fullcat/...)\n";
    echo "  --ask-fields=PATH   data/ask-fields.json\n";
    echo "  --out=DIR           output directory (default: datasets/corpus-2026-11)\n";
    echo "  --seed=N            split seed (default: " . LISUN_DATASET_SEED . ")\n";
    echo "  --verbose           print every item decision\n";
    echo "  --check             rebuild in memory and compare the on-disk digest\n";
    exit(0);
}

if (!is_file($opts['corpus'])) {
    fwrite(STDERR, "Corpus not found: {$opts['corpus']}\nUse --corpus=PATH.\n");
    exit(2);
}
if (!is_file($opts['products'])) {
    fwrite(STDERR, "Catalogue not found: {$opts['products']}\n");
    exit(2);
}
if (!is_file($opts['ask_fields'])) {
    fwrite(STDERR, "ask-fields.json not found: {$opts['ask_fields']}\n");
    exit(2);
}

/* ─────────────────────── rule registry ─────────────────────── */

/** Rule id => [description, applied at].  Order is the order rules run. */
$RULES = [
    'transcript_without_question' => 'Missed-chat transcript with no "Question :" field.',
    'form_without_message'        => 'Website form submission with no free-text Message/留言内容 field.',
    'platform_without_message'    => 'Alibaba/platform notification with no recoverable customer message body.',
    'empty_after_cleaning'        => 'Nothing left after quoted-thread, signature and artifact removal.',
    'too_short'                   => 'Cleaned question shorter than 6 characters.',
    'attachment_only'             => 'Quote request "for the attached file" with no product, standard or model content.',
    'not_product_inquiry'         => 'Distributor/reseller/partnership request with no product, standard or model.',
    'follow_up'                   => 'Reply inside an existing thread (Re: subject and/or thanks-for-quote markers).',
    'after_sales'                 => 'Calibration/repair/operation or post-order payment question about an owned unit.',
    'no_technical_signal'         => 'No catalogue model, standard, unit spec or product keyword survives cleaning.',
    'additional_item'             => 'Usable item for a customer whose opener was already selected.',
];

/* ─────────────────────── cleaning helpers ─────────────────────── */

function lisun_ds_normalize_newlines($text) {
    $text = str_replace(["\r\n", "\r"], "\n", (string) $text);
    $text = str_replace("\xC2\xA0", ' ', $text);          // NBSP
    $text = str_replace("\xE2\x80\x8B", '', $text);       // zero width space
    return $text;
}

function lisun_ds_extract_chat_question($text) {
    $re = '/^\s*Question\s*:\s*(.+?)(?=\n\s*(?:\[[0-9]{2}:[0-9]{2}\]|Tired of missing chats|Setup AI Assist|Schedule a call))/mis';
    if (preg_match($re, $text, $m)) {
        return trim($m[1]);
    }
    if (preg_match('/^\s*Question\s*:\s*(.+)$/mi', $text, $m)) {
        return trim($m[1]);
    }
    return '';
}

function lisun_ds_looks_like_form($text) {
    if (preg_match('/^\s*留言内容\s*$/mu', $text)) {
        return true;
    }
    if (preg_match('/^\s*姓名\s*$/mu', $text) && preg_match('/留言内容/u', $text)) {
        return true;
    }
    if (preg_match('/^\s*First Name\b/mi', $text)
        && preg_match('/^\s*(?:Family Name|Cell\/WhatsApp|Company|Email)\b/mi', $text)) {
        return true;
    }
    return false;
}

function lisun_ds_extract_source_title($text) {
    if (preg_match('/^\s*Source Title\s*\n\s*(.+)$/mi', $text, $m)) {
        return trim($m[1]);
    }
    return '';
}

function lisun_ds_extract_form_message($text) {
    $stop = '(?:IP Address|Source Title|Source Url|Message Date|GEO Location|User Journey|Entry User Journey|'
        . 'Unique ID|Field ID|Sent from LISUN|Referrer|User took|-?\$-=)';
    $patterns = [
        '/^\s*Message\s+(?!Date\b)(.+?)(?=\n\s*' . $stop . ')/mis',
        '/^\s*留言内容\s*(?:\n|\s+)(.+?)(?=\n\s*' . $stop . ')/mis',
    ];
    foreach ($patterns as $re) {
        if (preg_match($re, $text, $m)) {
            $msg = trim($m[1]);
            if ($msg !== '') {
                return $msg;
            }
        }
    }
    return '';
}

function lisun_ds_platform_boilerplate_patterns() {
    return [
        '/Trade Center/i',
        '/阿里巴巴提醒/',
        '/该买家隐藏/',
        '/Email address of this buyer is hidden/i',
        '/Message Origin does not match/i',
        '/重要提示/',
        '/立即回复/',
        '/^Email Setting\b/i',
        '/^Help center\b/i',
        '/^You received this email\b/i',
        '/^Read our Privacy Policy\b/i',
        '/^Alibaba\.com\b/i',
        '/^26\/F\b/i',
        '/^Tel\s*[:(]/i',
        '/^電話/',
        '/^香港/',
        '/^阿里巴巴/',
        '/^[-+]*\{.*\}\s*[-+]*$/',      // base64 feedback blobs
        '/^-\$-=$/',
        '/\|?\s*Customer Services\s*\|/i',
    ];
}

function lisun_ds_extract_platform_message($text) {
    $lines = explode("\n", $text);
    $kept = [];
    $boiler = lisun_ds_platform_boilerplate_patterns();
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '') {
            continue;
        }
        $skip = false;
        foreach ($boiler as $re) {
            if (preg_match($re, $t)) {
                $skip = true;
                break;
            }
        }
        if (!$skip) {
            $kept[] = $t;
        }
    }
    if (empty($kept)) {
        return '';
    }
    $start = -1;
    foreach ($kept as $i => $line) {
        if (preg_match('/^(?:hi|hello|dear)\b[^,\n]{0,40},?\s+(.+)$/iu', $line, $m)
            && lisun_ds_u_len(trim($m[1])) >= 25) {
            $start = $i;
            break;
        }
    }
    if ($start >= 0) {
        return trim(implode("\n", array_slice($kept, $start)));
    }
    $best = '';
    foreach ($kept as $line) {
        if (lisun_ds_u_len($line) > lisun_ds_u_len($best)) {
            $best = $line;
        }
    }
    return lisun_ds_u_len($best) >= 120 ? $best : '';
}

/**
 * Cut the trailing website-form / tracking metadata block.
 *
 * Form and chat wrappers are parsed first; a plain mail can still end with a
 * dump of "IP Address / Source Title / GEO Location ..." fields whose values
 * would otherwise leak into the question (and into language detection).
 */
function lisun_ds_cut_metadata_tail($text) {
    if (preg_match(
        '/^\s*(?:IP Address|Source Title|Source Url|Message Date|GEO Location|User Journey|'
        . 'Entry User Journey|Unique ID|Field ID|Referrer|Sent from LISUN)\b/mi',
        $text,
        $m,
        PREG_OFFSET_CAPTURE
    )) {
        $off = (int) $m[0][1];
        $text = $off > 0 ? substr($text, 0, $off) : '';
    }
    return $text;
}

function lisun_ds_strip_quoted_thread($text) {
    $patterns = [
        '/\nOn\s[^\n]{0,250}wrote:\s*(?=\n|$)/i',
        '/\nFrom:\s[^\n]*\n(?:Sent|Date|To):/i',
        '/\n-{2,}\s*Original Message\s*-{2,}/i',
        '/\n_{8,}\s*(?=\n|$)/',
        '/\n在[^\n]{0,120}写道[:：]/u',
        '/\n\d{1,2}\/\d{1,2}\/\d{4}[^\n]{0,80}wrote:/i',
        '/\nSent from my [^\n]*/i',
    ];
    $cut = -1;
    foreach ($patterns as $re) {
        if (preg_match($re, $text, $m, PREG_OFFSET_CAPTURE)) {
            $off = (int) $m[0][1];
            if ($cut === -1 || $off < $cut) {
                $cut = $off;
            }
        }
    }
    if ($cut >= 0) {
        $text = substr($text, 0, $cut);
    }
    return $text;
}

function lisun_ds_signature_line_patterns() {
    return [
        '/^(?:best|kind|warm|many)\s+regards?\b/i',
        '/^regards\s*[,.]?$/i',
        '/^(?:thanks|thank you)(?:\s*&\s*|\s+and\s+)?(?:best\s+)?regards\b/i',
        '/^(?:sayg[ıi]lar[ıi]mla|cordialement|mit freundlichen|atentamente|pozdrawiam|venlig hilsen|met vriendelijke)/iu',
        '/^감사합니다/u',
        '/^--\s*$/',
        '/^_{5,}\s*$/',
        '/^this (?:email|message) and any attachments/i',
        '/^the information (?:contained )?in this (?:email|message)/i',
        '/^confidential(?:ity)? (?:notice|statement)/i',
        '/^sent from (?:my|outlook|iphone|samsung)/i',
        '/^please consider the environment/i',
    ];
}

function lisun_ds_strip_signature($text) {
    $lines = explode("\n", $text);
    $patterns = lisun_ds_signature_line_patterns();
    $cut = count($lines);
    foreach ($lines as $i => $line) {
        if ($i === 0) {
            continue;
        }
        $t = trim($line);
        if ($t === '') {
            continue;
        }
        foreach ($patterns as $re) {
            if (preg_match($re, $t)) {
                if ($i < $cut) {
                    $cut = $i;
                }
                break;
            }
        }
    }
    $text = implode("\n", array_slice($lines, 0, $cut));

    // Inline signature on the last content line ("... Thank you. Best regards, X").
    foreach (['/\b(?:best|kind|warm)\s+regards\b/i', '/\bthanks\s*(?:&|and)\s*regards\b/i'] as $re) {
        if (preg_match($re, $text, $m, PREG_OFFSET_CAPTURE)) {
            $off = (int) $m[0][1];
            if ($off > strlen($text) * 0.4) {
                $text = substr($text, 0, $off);
            }
        }
    }
    return $text;
}

function lisun_ds_artifact_line_patterns() {
    return [
        '/^\s*IP Address\b/i',
        '/^\s*Source (?:Title|Url)\b/i',
        '/^\s*Message Date\b/i',
        '/^\s*GEO Location\b/i',
        '/^\s*User Journey\b/i',
        '/^\s*Entry User Journey/i',
        '/^\s*Unique ID\b/i',
        '/^\s*Field ID\b/i',
        '/^\s*Sent from LISUN\b/i',
        '/^\s*-\$-=\s*$/',
        '/^\s*print sharing button\s*$/i',
        '/^\s*Referrer\b/i',
        '/^\s*User took\b/i',
        '/^\s*(?:GCLID|GBRAID)\b/i',
        '/^\s*Email Setting\b/i',
        '/^\s*Help center\b/i',
        '/^\s*You received this email\b/i',
        '/^\s*Read our Privacy Policy\b/i',
        '/^\s*Alibaba\.com\b/i',
        '/^\s*26\/F\b/i',
        '/^\s*Tel\s*[:(]/i',
        '/^\s*Mob(?:ile)?\s*[:(]/i',
        '/^\s*Phone\s*[:(]/i',
        '/^\s*Fax\s*[:(]/i',
        '/^\s*E\s*:\s*\[/i',
        '/^\s*Email\s*\[/i',
        '/^\s*Email\s*:/i',
        '/^\s*Cell\/WhatsApp/i',
        '/^\s*(?:First|Family) Name\b/i',
        '/^\s*Company\b/i',
        '/^\s*姓名\s*$/u',
        '/^\s*公司\s*$/u',
        '/^\s*手机\/微信\s*$/u',
        '/^\s*电子邮件\s*$/u',
        '/^\s*留言内容\s*$/u',
        '/^\s*電話/',
        '/^\s*香港/',
        '/^\s*阿里巴巴/',
        '/^\s*Trade Center\b/i',
        '/^\s*重要提示/',
        '/^\s*该买家隐藏/',
        '/^\s*Email address of this buyer is hidden/i',
        '/^\s*Message Origin does not match/i',
        '/^\s*【阿里巴巴/',
        '/^\s*立即回复/',
        '/^\s*Sent from (?:my|outlook|iphone|samsung)/i',
        '/^\s*IP:\s*[\d.*]+/i',
        '/^\s*(?:To|From|Sent|Subject|Cc):\s/',
        '/^\s*Adres\s*:/i',
        '/^\s*This email and any attachments/i',
        '/^\s*The information (?:contained )?in this (?:email|message)/i',
        '/^\s*Tired of missing chats\?/i',
        '/^\s*Setup AI Assist\b/i',
        '/^\s*Schedule a call with AI Specialist\b/i',
    ];
}

function lisun_ds_strip_artifacts($text) {
    $lines = explode("\n", $text);
    $out = [];
    $patterns = lisun_ds_artifact_line_patterns();
    foreach ($lines as $line) {
        $t = trim(preg_replace('/[ \t]+/u', ' ', $line));
        if ($t === '') {
            $out[] = '';
            continue;
        }
        $skip = false;
        foreach ($patterns as $re) {
            if (preg_match($re, $t)) {
                $skip = true;
                break;
            }
        }
        if (!$skip && preg_match('/^\[(?:customer|email|phone|price)\]$/i', $t)) {
            $skip = true;
        }
        if (!$skip && preg_match('/^[\s\-_=*~.·•|]+$/u', $t)) {
            $skip = true;
        }
        if (!$skip) {
            $out[] = $t;
        }
    }
    $text = implode("\n", $out);

    // Inline PII and mail artefacts.
    $text = preg_replace('#https?://\S+#i', ' ', $text);
    $text = preg_replace('#\bwww\.[^\s]+#i', ' ', $text);
    $text = preg_replace('/[\w.+\-]+@[\w.\-]+\.[A-Za-z]{2,}/', ' ', $text);
    $text = preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', ' ', $text);
    $text = preg_replace('/\b(?:[0-9a-f]{1,4}:){3,}[0-9a-f]{0,4}\b/i', ' ', $text);
    $text = preg_replace('/[-+]*\{[A-Za-z0-9+\/=]{30,}\}[-+]*/', ' ', $text);
    $text = str_replace('-$-=', ' ', $text);
    $text = preg_replace('/\bprint sharing button\b/i', ' ', $text);
    $text = preg_replace('/\b(?:mob(?:ile)?|cell|tel|phone|fax)\s*[:.]?\s*\+?[\d][\d\s().\-]{7,}\d/i', ' ', $text);
    return $text;
}

function lisun_ds_normalize_placeholders($text) {
    $text = str_ireplace(
        ['[CUSTOMER]', '[EMAIL]', '[PHONE]', '[PRICE]'],
        ['[customer]', '[email]', '[phone]', '[price]'],
        (string) $text
    );
    // Drop a trailing "Firstname Lastname, [customer]" contact line.
    $text = preg_replace(
        '/[.,]?\s*\p{Lu}[\p{L}\'\-]+(?:\s+\p{Lu}[\p{L}\'\-]+){1,2},?\s*\[customer\]\s*$/u',
        '',
        $text
    );
    return $text;
}

function lisun_ds_strip_salutation($text) {
    $lines = explode("\n", $text);
    while (!empty($lines)) {
        $first = trim((string) $lines[0]);
        if ($first === '') {
            array_shift($lines);
            continue;
        }
        $removed = false;
        if (preg_match('/^(?:dear|hello|hi|good (?:morning|afternoon|evening|day)|bonjour|dzie[nń] dobry|hola|hallo|merhaba)\b\s*(.*)$/iu', $first, $m)) {
            $rest = trim($m[1], " \t,，:!.-");
            $words = $rest === '' ? 0 : count(preg_split('/\s+/u', $rest));
            if ($rest === '' || ($words <= 2 && preg_match('/^[\p{L}][\p{L}.\'\/\- ]{0,32}$/u', $rest))) {
                array_shift($lines);
                $removed = true;
            }
        }
        if (!$removed) {
            break;
        }
    }
    return implode("\n", $lines);
}

function lisun_ds_tidy($text) {
    $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = explode("\n", $text);
    $out = [];
    $prev = null;
    foreach ($lines as $line) {
        $line = trim(preg_replace('/[ \t]+/u', ' ', $line));
        if ($line === '') {
            if (!empty($out) && end($out) !== '') {
                $out[] = '';
            }
            continue;
        }
        if ($line === $prev) {
            continue;
        }
        $out[] = $line;
        $prev = $line;
    }
    $text = implode("\n", $out);
    $text = preg_replace("/\n{3,}/", "\n\n", $text);
    $text = preg_replace('/\s+([,.;:!?])/u', '$1', $text);
    $text = preg_replace('/([,;:])\1+/u', '$1', $text);
    return trim($text);
}

function lisun_ds_has_purchase_intent($text) {
    return (bool) preg_match(
        '/\bquot(?:e|ation)s?\b|\bprice\b|\boffer\b|\bpurchase\b|\bprocure\b|\bbuy\b|'
        . '\border (?:it|them|this|the|a|an|now)\b|\bplace an? order\b|\bdevis\b|\bcotiz|\b预算\b|\b报价\b|\b询价\b|'
        . '견적|need (?:a |an |the )?(?:new|another|equipment|machine|system|turntable|upgrade|solution)/iu',
        (string) $text
    );
}

function lisun_ds_is_follow_up($text, $subject) {
    $markers = [
        '/^\s*(?:thank|thanks)\b.{0,120}?\bfor\b.{0,60}\b(?:reply|response|email|quotation|quote|offer|update|follow[- ]?up)\b/is',
        '/thank you for your (?:prompt |kind |fast )?(?:reply|response|email|quotation|quote|offer)/i',
        "/\\b(?:wasn't|was not) able to reply\\b/i",
        '/\bfollowing up\b/i',
        '/\bas (?:i )?(?:have )?(?:listed|requested|discussed|mentioned)\b/i',
        '/\bplease find (?:the )?(?:attached|quotation)\b/i',
        '/\bas requested\b/i',
        '/\b(?:the )?quoted (?:prices?|price|amount|cost)\b/i',
        '/\bQT[A-Z]{2,4}[0-9]{4,}\b/i',
        '/\bwe have (?:already )?(?:completed|approved|submitted) the payment\b/i',
        '/\badvance payment\b/i',
        '/\bbank confirmation\b/i',
    ];
    $marker = false;
    foreach ($markers as $re) {
        if (preg_match($re, $text)) {
            $marker = true;
            break;
        }
    }
    // A "Re:/Fwd:" subject means the customer is replying inside an existing
    // thread; the message then references context the assistant never saw, so
    // it is not a valid first-turn evaluation input.
    if (preg_match('/^\s*(?:re|fw|fwd|aw|回复|答复)\s*[:：]/iu', (string) $subject)) {
        return true;
    }
    return $marker && !lisun_ds_has_purchase_intent($text);
}

function lisun_ds_is_after_sales($text) {
    $owned = (bool) preg_match(
        '/\bwe (?:already )?(?:have|own|purchased|bought)\b|\bour (?:existing|current) (?:machine|unit|device|system)\b/i',
        $text
    );
    $service = (bool) preg_match(
        '/\b(?:due for|needs?|requires?|send|provide|cost of) (?:re)?calibration\b|\bcalibration (?:service|certificate|lab)\b|'
        . '\brecalibrat|\\brepair\b|\bmalfunction|not working|troubleshoot|spare part|replacement part|'
        . '\bhow (?:do|can|should) i\b|\bmanual\b|\btutorial\b|\berror code\b/i',
        $text
    );
    $transaction = (bool) preg_match(
        '/\balready (?:approved|paid|submitted)\b|\badvance payment\b|\bbank confirmation\b|\bconsignee\b|'
        . '\bpayment has been\b|\bregarding the [a-z0-9 \/&\-]{2,40}order\b|\bproforma invoice\b/i',
        $text
    );
    $intent = lisun_ds_has_purchase_intent($text);

    if ($transaction) {
        return true;
    }
    if ($owned) {
        return !$intent;
    }
    if ($service) {
        return !$intent;
    }
    return false;
}

function lisun_ds_is_attachment_only($text, array $catalogue, array $askCfg) {
    if (!preg_match('/\battached (?:file|document|pdf)\b|see (?:the )?attachment/i', $text)) {
        return false;
    }
    if (!empty(lisun_ds_codes_in_text($text, $catalogue))) {
        return false;
    }
    if (lisun_ds_contains_standard($text)) {
        return false;
    }
    return lisun_ds_ask_keyword($text, $askCfg) === '';
}

function lisun_ds_is_not_product_inquiry($text, array $catalogue, array $askCfg) {
    if (!preg_match('/\b(?:distributor|reseller|resale partner|mutual cooperation|partnership|agent|representative)\b/i', $text)) {
        return false;
    }
    if (!empty(lisun_ds_codes_in_text($text, $catalogue))) {
        return false;
    }
    if (lisun_ds_contains_standard($text)) {
        return false;
    }
    return lisun_ds_ask_keyword($text, $askCfg) === '';
}

function lisun_ds_ask_keyword($text, array $askCfg) {
    $hay = ' ' . strtolower((string) $text) . ' ';
    foreach (($askCfg['category_keywords'] ?? []) as $cat => $kws) {
        if ($cat === '_comment' || !is_array($kws)) {
            continue;
        }
        foreach ($kws as $kw) {
            $kw = strtolower(trim((string) $kw));
            if ($kw !== '' && strpos($hay, $kw) !== false) {
                return (string) $cat;
            }
        }
    }
    return '';
}

function lisun_ds_build_signal_lexicon(array $catalogue) {
    $stop = array_flip([
        'tester', 'test', 'testing', 'apparatus', 'device', 'system', 'equipment', 'instrument',
        'instruments', 'machine', 'machines', 'high', 'precision', 'digital', 'automatic',
        'standard', 'standards', 'clause', 'figure', 'type', 'series', 'model', 'with', 'for',
        'and', 'the', 'new', 'multi', 'function', 'portable', 'analysis', 'measurement', 'meter',
        'meters', 'testers', 'calibration', 'calibrator', 'require', 'required', 'requiring',
        'according', 'suitable', 'available', 'various', 'different', 'other', 'others',
        'please', 'kindly', 'contact', 'details', 'information', 'inquiry', 'request',
        'requests', 'quoted', 'quote', 'price', 'prices', 'budget', 'delivery', 'lead',
        'time', 'sample', 'samples', 'order', 'orders', 'customer', 'quality',
    ]);
    $df = [];
    foreach ($catalogue['codes'] as $c) {
        $name = strtolower(preg_replace('/[^A-Za-z]+/', ' ', (string) $c['nameEn']));
        foreach (array_unique(explode(' ', $name)) as $token) {
            if (strlen($token) >= 5) {
                $df[$token] = ($df[$token] ?? 0) + 1;
            }
        }
    }
    $lexicon = [];
    foreach ($df as $token => $count) {
        if ($count <= 25 && !isset($stop[$token])) {
            $lexicon[] = $token;
        }
    }
    sort($lexicon);
    return $lexicon;
}

function lisun_ds_has_technical_signal($text, array $catalogue, array $askCfg, array $lexicon) {
    if (!empty(lisun_ds_codes_in_text($text, $catalogue))) {
        return true;
    }
    if (lisun_ds_contains_standard($text) || lisun_ds_contains_spec($text)) {
        return true;
    }
    if (lisun_ds_ask_keyword($text, $askCfg) !== '') {
        return true;
    }
    if (preg_match('/(?:^|[^A-Za-z])led(?:[^A-Za-z]|$)/i', $text)) {
        return true;
    }
    $lower = strtolower((string) $text);
    foreach ($lexicon as $token) {
        if (strpos($lower, $token) !== false) {
            return true;
        }
    }
    if (preg_match('/\b(?:test|tester|equipment|machine|instrument|meter|chamber|generator|simulator|'
        . 'probe|gauge|fixture|furnace|rack|supply|standard|led|uv|esd|emi|emc|thyristor|diode)\b/iu', $text)) {
        return true;
    }
    if (preg_match('/试验机|试验仪|测试仪|夹具|燃烧|光谱|积分球|探针|量规|照度|亮度|色温|火焰/u', $text)) {
        return true;
    }
    if (preg_match('/시험|장비|견적/u', $text)) {
        return true;
    }
    if (preg_match('/\b\d+\s*[x×*]\s*\d+/iu', $text)) {
        return true;
    }
    return false;
}

/**
 * Clean one raw corpus item.
 *
 * @return array{status:string,rule:string,source_kind:string,text:string,raw_chars:int,context:array}
 */
function lisun_ds_clean_item(array $item, array $catalogue, array $askCfg, array $lexicon) {
    $raw = (string) ($item['question'] ?? '');
    $subject = (string) ($item['q_subject'] ?? '');
    $text = lisun_ds_normalize_newlines($raw);
    $kind = 'mail';
    $context = [];
    $rawChars = lisun_ds_u_len($raw);

    $drop = function ($rule, $text = '') use ($kind, $rawChars, $context) {
        return [
            'status'     => 'dropped',
            'rule'       => $rule,
            'source_kind'=> $kind,
            'text'       => $text,
            'raw_chars'  => $rawChars,
            'context'    => $context,
        ];
    };

    if (preg_match('/missed chat from|conversation started on/i', $text)) {
        $kind = 'chat_transcript';
        $text = lisun_ds_extract_chat_question($text);
        if (trim($text) === '') {
            return $drop('transcript_without_question');
        }
    } elseif (lisun_ds_looks_like_form($text)) {
        $kind = 'form_message';
        $context['source_title'] = lisun_ds_extract_source_title($text);
        $text = lisun_ds_extract_form_message($text);
        if (trim($text) === '') {
            return $drop('form_without_message');
        }
    } elseif (preg_match('/trade center|阿里巴巴提醒|alibaba inquiry notification|email address of this buyer is hidden/i', $text)) {
        $kind = 'platform_message';
        $text = lisun_ds_extract_platform_message($text);
        if (trim($text) === '') {
            return $drop('platform_without_message');
        }
    }

    $text = lisun_ds_cut_metadata_tail($text);
    $text = lisun_ds_strip_quoted_thread($text);
    $text = lisun_ds_strip_signature($text);
    $text = lisun_ds_strip_artifacts($text);
    $text = lisun_ds_normalize_placeholders($text);
    $text = lisun_ds_strip_salutation($text);
    $text = lisun_ds_strip_artifacts($text);
    $text = lisun_ds_tidy($text);

    if ($text === '') {
        return $drop('empty_after_cleaning');
    }
    if (lisun_ds_u_len($text) < 6) {
        return $drop('too_short');
    }
    if (lisun_ds_is_attachment_only($text, $catalogue, $askCfg)) {
        return $drop('attachment_only');
    }
    if (lisun_ds_is_not_product_inquiry($text, $catalogue, $askCfg)) {
        return $drop('not_product_inquiry');
    }
    if (lisun_ds_is_follow_up($text, $subject)) {
        return $drop('follow_up');
    }
    if (lisun_ds_is_after_sales($text)) {
        return $drop('after_sales');
    }
    if (!lisun_ds_has_technical_signal($text, $catalogue, $askCfg, $lexicon)) {
        return $drop('no_technical_signal');
    }

    return [
        'status'      => 'kept',
        'rule'        => '',
        'source_kind' => $kind,
        'text'        => $text,
        'raw_chars'   => $rawChars,
        'context'     => $context,
    ];
}

/* ─────────────────── ground-truth derivation ─────────────────── */

function lisun_ds_reply_slugs($reply) {
    $slugs = [];
    if (preg_match_all('#/products/[a-z0-9\-]+/([a-z0-9.\-]+)\.html#i', (string) $reply, $m)) {
        foreach ($m[1] as $slug) {
            $slugs[strtolower($slug)] = true;
        }
    }
    return array_keys($slugs);
}

function lisun_ds_reply_url_categories($reply) {
    $cats = [];
    if (preg_match_all('#/products/([a-z0-9\-]+)/[a-z0-9.\-]+\.html#i', (string) $reply, $m)) {
        foreach ($m[1] as $segment) {
            $cats[strtolower($segment)] = true;
        }
    }
    return array_keys($cats);
}

function lisun_ds_map_slug_to_code($slug, array $catalogue) {
    $needle = preg_replace('/[^a-z0-9]+/', '', strtolower((string) $slug));
    if (strlen($needle) < 10) {
        return '';
    }
    $hits = [];
    foreach ($catalogue['codes'] as $code => $info) {
        $name = preg_replace('/[^a-z0-9]+/', '', strtolower((string) $info['nameEn']));
        if ($name !== '' && strpos($name, $needle) !== false) {
            $hits[] = $code;
        }
    }
    return count($hits) === 1 ? $hits[0] : '';
}

function lisun_ds_normalize_label($value) {
    return preg_replace('/[^a-z0-9]+/', '', strtolower((string) $value));
}

function lisun_ds_clean_reply($reply) {
    $text = lisun_ds_normalize_newlines($reply);
    $text = lisun_ds_strip_quoted_thread($text);
    $text = lisun_ds_strip_signature($text);
    $lines = explode("\n", $text);
    $out = [];
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '') {
            $out[] = '';
            continue;
        }
        if (preg_match('/LISUN is the leader|We are the CIE supportive|All our products are authenticated|'
            . 'LISUN products have been sold|please learn LISUN more here|We are professional on|'
            . 'You may download the E-Catalog/i', $t)) {
            continue;
        }
        $out[] = $t;
    }
    $text = implode("\n", $out);
    $text = lisun_ds_strip_salutation($text);
    $text = lisun_ds_normalize_placeholders($text);
    return lisun_ds_tidy($text);
}

/**
 * Fields sales ask for in a reply.  Evidence is the first matching line so a
 * reviewer can audit the mapping.
 */
function lisun_ds_detect_asked_fields($reply) {
    $detectors = [
        'eut'             => ['/what (?:product|kind of products?|test sample|sample|EUT|DUT)\b/i', '/what product you need to test/i', '/what .{0,20}\(EUT\)/i'],
        'standard'        => ['/which (?:specific |detail )?(?:IEC|EN|ISO|standard)/i', '/standards? .{0,30}(?:meet|comply)/i', '/IEC\/EN\/ISO/i', '/standard and clause/i'],
        'parameter'       => ['/what (?:relevant )?parameters?/i', '/parameters? .{0,25}(?:measure|test)/i', '/what (?:max\.? )?(?:output )?(?:voltage|current|impedance|level|range)/i', '/test level/i', '/rated current/i'],
        'budget'          => ['/\bbudget\b/i', '/target price|price range/i'],
        'company'         => ['/company (?:name|address)/i', '/formal company/i'],
        'resale'          => ['/resell|resale|for your company use|end user/i'],
        'dut_size'        => ['/maximum (?:size|weight)/i', '/dimensions? and weight/i', '/length\*width/i', '/DUT (?:size|dimensions|weight)/i'],
        'ip_level'        => ['/\bIP (?:level|rating)s?\b/i'],
        'lead_time'       => ['/lead time|delivery time/i'],
        'material'        => ['/material or product/i', '/what material/i'],
        'power_input'     => ['/single-phase|three-phase|waveform/i'],
        'led_driver'      => ['/LED (?:power )?driver/i'],
        'goniometry'      => ['/type [CA] (?:goniometry|goniometer)/i'],
        'plug_type'       => ['/plug or socket/i', '/gauge type/i'],
    ];
    $lines = preg_split('/\n/', (string) $reply);
    $found = [];
    foreach ($detectors as $key => $patterns) {
        foreach ($patterns as $re) {
            $evidence = '';
            foreach ($lines as $line) {
                if (preg_match($re, $line)) {
                    $evidence = trim($line);
                    break;
                }
            }
            if ($evidence !== '' || preg_match($re, $reply)) {
                if (lisun_ds_u_len($evidence) > 180) {
                    $evidence = substr($evidence, 0, 180) . '…';
                }
                $found[$key] = [
                    'field'    => $key,
                    'evidence' => $evidence,
                ];
                break;
            }
        }
    }
    ksort($found);
    return array_values($found);
}

function lisun_ds_classify_ask_prompt($prompt) {
    $t = strtolower((string) $prompt);
    if (strpos($t, 'eut') !== false || strpos($t, 'will you test') !== false || strpos($t, 'product will you test') !== false) {
        return 'eut';
    }
    if (strpos($t, 'clause') !== false || strpos($t, 'standard') !== false) {
        return 'standard';
    }
    if (strpos($t, 'ip level') !== false) {
        return 'ip_level';
    }
    if (strpos($t, 'driver') !== false || strpos($t, 'aging') !== false) {
        return 'led_driver';
    }
    if (strpos($t, 'dimension') !== false || strpos($t, 'maximum size') !== false
        || strpos($t, 'maximum luminaire') !== false || strpos($t, 'maximum dut size') !== false) {
        return 'dut_size';
    }
    if (strpos($t, 'three-phase') !== false || strpos($t, 'single-phase') !== false || strpos($t, 'waveform') !== false) {
        return 'power_input';
    }
    if (strpos($t, 'material') !== false || strpos($t, 'horizontal, vertical') !== false) {
        return 'material';
    }
    if (strpos($t, 'parameter') !== false || strpos($t, 'range') !== false || strpos($t, 'level') !== false
        || strpos($t, 'rated current') !== false || strpos($t, 'flux') !== false || strpos($t, 'output power') !== false
        || strpos($t, 'power rating') !== false) {
        return 'parameter';
    }
    if (strpos($t, 'luminaire') !== false) {
        return 'dut_size';
    }
    if (strpos($t, 'plug or socket') !== false || strpos($t, 'gauge type') !== false) {
        return 'plug_type';
    }
    return 'other';
}

function lisun_ds_ask_fields_for(array $askCfg, $category, $question) {
    if ($category !== '' && isset($askCfg['by_category'][$category])) {
        return [$category, (array) $askCfg['by_category'][$category]['must_ask']];
    }
    $flame = isset($askCfg['flame_and_fire']) ? $askCfg['flame_and_fire'] : null;
    if (is_array($flame) && !empty($flame['keywords'])) {
        $hay = strtolower((string) $question);
        foreach ((array) $flame['keywords'] as $kw) {
            if ($kw !== '' && strpos($hay, strtolower((string) $kw)) !== false) {
                return ['flame_and_fire', (array) $flame['must_ask']];
            }
        }
    }
    return ['default', (array) ($askCfg['default']['must_ask'] ?? [])];
}

function lisun_ds_derive_ground_truth(array $case, $reply, $question, array $catalogue, array $askCfg, $sourceContext = '') {
    $replyCodes = lisun_ds_codes_in_text($reply, $catalogue);
    $urlCodes = [];
    foreach (lisun_ds_reply_slugs($reply) as $slug) {
        $code = lisun_ds_map_slug_to_code($slug, $catalogue);
        if ($code !== '') {
            $urlCodes[] = $code;
        }
    }
    $urlCodes = array_values(array_unique($urlCodes));
    $questionCodes = lisun_ds_codes_in_text($question, $catalogue);

    $codes = [];
    $codesBasis = 'unknown';
    $codesConfidence = 'unknown';
    if (!empty($replyCodes) || !empty($urlCodes)) {
        $codes = array_values(array_unique(array_merge($replyCodes, $urlCodes)));
        $codesBasis = empty($replyCodes) ? 'reply_product_url' : 'sales_reply';
        $codesConfidence = 'high';
    } elseif (lisun_ds_has_purchase_intent($question) && !empty($questionCodes)) {
        $codes = $questionCodes;
        $codesBasis = 'question_model';
        $codesConfidence = 'medium';
    }

    $products = [];
    foreach ($codes as $code) {
        $info = $catalogue['codes'][$code];
        $products[] = [
            'code'     => $code,
            'nameEn'   => $info['nameEn'],
            'category' => $info['category'],
        ];
    }

    $category = '';
    $categoryBasis = 'unknown';
    if (!empty($codes)) {
        $category = (string) $products[0]['category'];
        $categoryBasis = 'code';
    }
    if ($category === '') {
        $wanted = [];
        foreach (lisun_ds_reply_url_categories($reply) as $segment) {
            $norm = lisun_ds_normalize_label($segment);
            foreach ($catalogue['categories'] as $candidate) {
                if ($norm !== '' && lisun_ds_normalize_label($candidate) === $norm) {
                    $wanted[] = $candidate;
                }
            }
        }
        $wanted = array_values(array_unique($wanted));
        if (!empty($wanted)) {
            $category = $wanted[0];
            $categoryBasis = 'reply_product_url_category';
        }
    }
    if ($category === '') {
        $kw = lisun_ds_ask_keyword($question, $askCfg);
        if ($kw !== '') {
            $category = $kw;
            $categoryBasis = 'question_keywords';
        }
    }
    if ($category === '' && $sourceContext !== '') {
        $kw = lisun_ds_ask_keyword($sourceContext, $askCfg);
        if ($kw !== '') {
            $category = $kw;
            $categoryBasis = 'form_source_title';
        }
    }
    if ($category === '') {
        $kw = lisun_ds_ask_keyword($reply, $askCfg);
        if ($kw !== '') {
            $category = $kw;
            $categoryBasis = 'reply_keywords';
        }
    }

    $asked = lisun_ds_detect_asked_fields($reply);
    list($askCategory, $mustAsk) = lisun_ds_ask_fields_for($askCfg, $category, $question);
    $detectedKeys = [];
    foreach ($asked as $entry) {
        $detectedKeys[$entry['field']] = true;
    }
    $mapped = [];
    foreach ($mustAsk as $index => $prompt) {
        $field = lisun_ds_classify_ask_prompt($prompt);
        if ($field !== 'other' && isset($detectedKeys[$field])) {
            $mapped[] = [
                'index' => $index,
                'field' => $field,
                'text'  => (string) $prompt,
            ];
        }
    }

    $unknown = [];
    if (empty($codes)) {
        $unknown[] = 'expected_codes';
    }
    if ($category === '') {
        $unknown[] = 'expected_category';
    }
    if (empty($asked)) {
        $unknown[] = 'asked_fields';
    }

    return [
        'expected_codes'         => $codes,
        'expected_codes_basis'   => $codesBasis,
        'expected_code_confidence' => $codesConfidence,
        'expected_products'      => $products,
        'expected_family'        => empty($products) ? null : (string) $products[0]['nameEn'],
        'expected_category'      => $category === '' ? null : $category,
        'category_basis'         => $categoryBasis,
        'codes_in_question'      => $questionCodes,
        'asked_fields'           => $asked,
        'ask_fields_category'    => $askCategory,
        'mapped_must_ask'        => $mapped,
        'unknown_fields'         => $unknown,
    ];
}

/* ─────────────────────── split + assembly ─────────────────────── */

function lisun_ds_split(array $cases, $seed) {
    $byCustomer = [];
    foreach ($cases as $case) {
        $byCustomer[(string) $case['com_id']][] = $case;
    }
    $customers = array_keys($byCustomer);
    sort($customers, SORT_STRING);

    $total = count($customers);
    $testSize = max(1, (int) round($total * LISUN_TEST_RATIO_NUM / LISUN_TEST_RATIO_DEN));
    if ($testSize > $total) {
        $testSize = $total;
    }

    $nonEn = [];
    $en = [];
    foreach ($customers as $comId) {
        if ($byCustomer[$comId][0]['language'] === 'en') {
            $en[] = $comId;
        } else {
            $nonEn[] = $comId;
        }
    }

    $state = (int) $seed;
    $nonEnShuffled = lisun_ds_shuffle($nonEn, $state);
    $enShuffled = lisun_ds_shuffle($en, $state);

    $quotaNonEn = (int) round(count($nonEn) * LISUN_TEST_RATIO_NUM / LISUN_TEST_RATIO_DEN);
    if ($quotaNonEn > count($nonEn)) {
        $quotaNonEn = count($nonEn);
    }
    if ($quotaNonEn > $testSize) {
        $quotaNonEn = $testSize;
    }
    $quotaEn = $testSize - $quotaNonEn;
    if ($quotaEn > count($en)) {
        $quotaEn = count($en);
    }

    $testCustomers = array_merge(
        array_slice($nonEnShuffled, 0, $quotaNonEn),
        array_slice($enShuffled, 0, $quotaEn)
    );

    // If the language quotas could not fill the test size, top up from whatever is left.
    if (count($testCustomers) < $testSize) {
        $used = array_flip($testCustomers);
        $rest = array_values(array_filter(array_merge($nonEnShuffled, $enShuffled), function ($id) use ($used) {
            return !isset($used[$id]);
        }));
        $state2 = $state + 1;
        $rest = lisun_ds_shuffle($rest, $state2);
        foreach ($rest as $id) {
            if (count($testCustomers) >= $testSize) {
                break;
            }
            $testCustomers[] = $id;
        }
    }

    $testCustomers = array_values(array_unique($testCustomers));
    sort($testCustomers, SORT_STRING);
    $used = array_flip($testCustomers);
    $devCustomers = [];
    foreach ($customers as $id) {
        if (!isset($used[$id])) {
            $devCustomers[] = $id;
        }
    }

    $dev = [];
    $test = [];
    foreach ($cases as $case) {
        if (isset($used[(string) $case['com_id']])) {
            $test[] = $case;
        } else {
            $dev[] = $case;
        }
    }

    return [
        'dev'            => $dev,
        'test'           => $test,
        'dev_customers'  => $devCustomers,
        'test_customers' => $testCustomers,
        'test_size'      => $testSize,
    ];
}

/* ─────────────────────────── main ─────────────────────────── */

try {
    $corpus = lisun_ds_jread($opts['corpus']);
    $askCfg = lisun_ds_jread($opts['ask_fields']);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

if (empty($corpus['conversations']) || !is_array($corpus['conversations'])) {
    fwrite(STDERR, "Corpus has no conversations: {$opts['corpus']}\n");
    exit(2);
}

$catalogue = lisun_ds_build_catalogue($opts['products'], $opts['erp']);
$lexicon = lisun_ds_build_signal_lexicon($catalogue);
$corpusHash = lisun_ds_sha256_file($opts['corpus']);

$decisions = [];
$byCustomer = [];
$rawItems = 0;
$customerIds = [];

foreach ($corpus['conversations'] as $conv) {
    $comId = (string) ($conv['com_id'] ?? '');
    if ($comId === '') {
        continue;
    }
    $customerIds[$comId] = true;
    $index = 0;
    foreach (($conv['items'] ?? []) as $item) {
        $index++;
        $rawItems++;
        $cleaned = lisun_ds_clean_item((array) $item, $catalogue, $askCfg, $lexicon);
        $record = [
            'com_id'      => $comId,
            'item_index'  => $index,
            'source_kind' => $cleaned['source_kind'],
            'raw_chars'   => $cleaned['raw_chars'],
            'status'      => $cleaned['status'],
            'rule'        => $cleaned['rule'],
        ];
        $decisions[] = $record;
        $byCustomer[$comId][] = ['item' => $item, 'cleaned' => $cleaned, 'index' => $index];
    }
}

$cases = [];
$openers = 0;
$customersWithOpener = 0;
$customersWithoutOpener = [];

foreach ($byCustomer as $comId => $entries) {
    $selected = null;
    foreach ($entries as $entry) {
        if ($entry['cleaned']['status'] !== 'kept') {
            continue;
        }
        if ($selected === null) {
            $selected = $entry;
            continue;
        }
        // Usable, but this customer already has an opener.
        foreach ($decisions as &$decision) {
            if ($decision['com_id'] === (string) $comId && $decision['item_index'] === $entry['index']) {
                $decision['status'] = 'dropped';
                $decision['rule'] = 'additional_item';
                break;
            }
        }
        unset($decision);
    }
    if ($selected === null) {
        $customersWithoutOpener[] = (string) $comId;
        continue;
    }

    $customersWithOpener++;
    $openers++;
    $item = (array) $selected['item'];
    $question = (string) $selected['cleaned']['text'];
    $reply = lisun_ds_clean_reply((string) ($item['answer'] ?? ''));
    $rawReply = (string) ($item['answer'] ?? '');
    list($language, $languageConfidence, $languageBasis) = lisun_ds_detect_language($question);

    $case = [
        'id'                 => 'c-' . $comId . '-' . sprintf('%02d', $selected['index']),
        'com_id'             => (string) $comId,
        'item_index'         => $selected['index'],
        'source_kind'        => $selected['cleaned']['source_kind'],
        'source_ref'         => 'conversations[com_id=' . $comId . ']/items[' . $selected['index'] . ']',
        'q_date'             => (string) ($item['q_date'] ?? ''),
        'q_subject'          => lisun_ds_tidy(lisun_ds_normalize_placeholders(lisun_ds_normalize_newlines((string) ($item['q_subject'] ?? '')))),
        'question'           => $question,
        'question_chars'     => lisun_ds_u_len($question),
        'raw_question_chars' => (int) $selected['cleaned']['raw_chars'],
        'source_context'     => $selected['cleaned']['context']['source_title'] ?? null,
        'language'           => $language,
        'language_confidence'=> $languageConfidence,
        'language_basis'     => $languageBasis,
        'flags'              => [
            'contains_standard'          => lisun_ds_contains_standard($question),
            'contains_model_in_question' => !empty(lisun_ds_codes_in_text($question, $catalogue)),
            'is_multi_question'          => substr_count($question, '?') > 1,
        ],
        'ground_truth'       => [],
        'sales_reply'        => $reply,
        'sales_reply_raw_chars' => lisun_ds_u_len($rawReply),
        'review'             => ['reviewed' => false, 'note' => ''],
    ];
    $case['ground_truth'] = lisun_ds_derive_ground_truth(
        $case,
        $reply,
        $question,
        $catalogue,
        $askCfg,
        (string) ($case['source_context'] ?? '')
    );
    $cases[] = $case;
}

// Stable case order: by customer id, then item index.
usort($cases, function ($a, $b) {
    $cmp = strcmp((string) $a['com_id'], (string) $b['com_id']);
    return $cmp !== 0 ? $cmp : ((int) $a['item_index'] - (int) $b['item_index']);
});

// Merge manual review notes when present (case id => note).
$notesPath = rtrim($opts['out'], '/\\') . '/review-notes.json';
$reviewNotes = [];
if (is_file($notesPath)) {
    try {
        $reviewNotes = lisun_ds_jread($notesPath);
    } catch (RuntimeException $e) {
        fwrite(STDERR, "WARN: cannot read review notes: " . $e->getMessage() . "\n");
    }
}
$reviewedCount = 0;
foreach ($cases as &$case) {
    $id = (string) $case['id'];
    if (isset($reviewNotes[$id]) && is_array($reviewNotes[$id])) {
        $note = (string) ($reviewNotes[$id]['note'] ?? '');
        $case['review'] = [
            'reviewed' => true,
            'verdict'  => (string) ($reviewNotes[$id]['verdict'] ?? 'reviewed'),
            'note'     => $note,
        ];
        $reviewedCount++;
    }
}
unset($case);

// Split.
$split = lisun_ds_split($cases, (int) $opts['seed']);
$dev = $split['dev'];
$test = $split['test'];

// Rule counts (disjoint: one primary rule per dropped item).
$ruleCounts = [];
foreach ($RULES as $rule => $desc) {
    $ruleCounts[$rule] = 0;
}
foreach ($decisions as $decision) {
    if ($decision['status'] === 'dropped') {
        $rule = $decision['rule'];
        if (!isset($ruleCounts[$rule])) {
            $ruleCounts[$rule] = 0;
        }
        $ruleCounts[$rule]++;
    }
}
$totalDropped = 0;
foreach ($ruleCounts as $n) {
    $totalDropped += $n;
}

// Coverage.
$coverage = [
    'with_expected_codes'   => 0,
    'with_expected_category'=> 0,
    'with_asked_fields'     => 0,
    'all_unknown'           => 0,
];
$codesByBasis = [];
$categoryByBasis = [];
$languages = [];
$sourceKinds = [];
foreach ($cases as $case) {
    $gt = $case['ground_truth'];
    if (!empty($gt['expected_codes'])) {
        $coverage['with_expected_codes']++;
        $basis = (string) $gt['expected_codes_basis'];
        $codesByBasis[$basis] = ($codesByBasis[$basis] ?? 0) + 1;
    }
    if ($gt['expected_category'] !== null && $gt['expected_category'] !== '') {
        $coverage['with_expected_category']++;
        $basis = (string) $gt['category_basis'];
        $categoryByBasis[$basis] = ($categoryByBasis[$basis] ?? 0) + 1;
    }
    if (!empty($gt['asked_fields'])) {
        $coverage['with_asked_fields']++;
    }
    if (empty($gt['expected_codes']) && ($gt['expected_category'] === null || $gt['expected_category'] === '')) {
        $coverage['all_unknown']++;
    }
    $languages[$case['language']] = ($languages[$case['language']] ?? 0) + 1;
    $sourceKinds[$case['source_kind']] = ($sourceKinds[$case['source_kind']] ?? 0) + 1;
}
ksort($languages);
ksort($sourceKinds);
ksort($codesByBasis);
ksort($categoryByBasis);

$digestCases = lisun_ds_digest_cases($cases);
$digestDev = lisun_ds_digest_cases($dev);
$digestTest = lisun_ds_digest_cases($test);

$manifest = [
    'dataset'      => LISUN_DATASET_NAME,
    'version'      => LISUN_DATASET_VERSION,
    'generated_at' => gmdate('c'),
    'builder'      => 'tools/build-eval-dataset.php',
    'scope'        => 'Gold evaluation dataset for pre-sales answer quality. No model training is involved.',
    'inputs'       => [
        'corpus'      => [
            'path_basename' => basename($opts['corpus']),
            'sha256'        => $corpusHash,
            'date_range'    => $corpus['meta']['range'] ?? null,
            'customers'     => $corpus['meta']['customers'] ?? null,
            'pairs'         => $corpus['meta']['pairs'] ?? null,
        ],
        'products'    => [
            'path_basename' => basename($opts['products']),
            'sha256'        => lisun_ds_sha256_file($opts['products']),
        ],
        'erp_catalogue' => [
            'path_basename' => basename($opts['erp']),
            'sha256'        => lisun_ds_sha256_file($opts['erp']),
        ],
        'ask_fields'  => [
            'path_basename' => basename($opts['ask_fields']),
            'sha256'        => lisun_ds_sha256_file($opts['ask_fields']),
        ],
    ],
    'catalogue'    => $catalogue['stats'],
    'counts'       => [
        'raw_items'               => $rawItems,
        'customers'               => count($customerIds),
        'customers_with_opener'   => $customersWithOpener,
        'openers'                 => count($cases),
        'dev_cases'               => count($dev),
        'test_cases'              => count($test),
        'languages'               => $languages,
        'source_kinds'            => $sourceKinds,
        'customers_without_opener'=> count($customersWithoutOpener),
    ],
    'cleaning'     => [
        'rules'                => $ruleCounts,
        'rule_descriptions'    => $RULES,
        'dropped_total'        => $totalDropped,
        'kept_total'           => count($cases),
        'identity_check'       => ($totalDropped + count($cases) === $rawItems),
        'customers_without_opener' => $customersWithoutOpener,
    ],
    'split'        => [
        'unit'              => 'customer',
        'method'            => 'Customers sorted as strings, deterministic LCG (1103515245/12345, seed '
                               . (int) $opts['seed'] . ') Fisher-Yates, stratified en/non-en so the test split '
                               . 'keeps some non-English cases; test size = round(30%).',
        'seed'              => (int) $opts['seed'],
        'ratio'             => '3/10',
        'dev_customers'     => $split['dev_customers'],
        'test_customers'    => $split['test_customers'],
    ],
    'ground_truth' => [
        'cases'                  => count($cases),
        'with_expected_codes'    => $coverage['with_expected_codes'],
        'with_expected_category' => $coverage['with_expected_category'],
        'with_asked_fields'      => $coverage['with_asked_fields'],
        'all_unknown'            => $coverage['all_unknown'],
        'expected_codes_pct'     => lisun_ds_pct($coverage['with_expected_codes'], count($cases)),
        'expected_category_pct'  => lisun_ds_pct($coverage['with_expected_category'], count($cases)),
        'asked_fields_pct'       => lisun_ds_pct($coverage['with_asked_fields'], count($cases)),
        'codes_by_basis'         => $codesByBasis,
        'category_by_basis'      => $categoryByBasis,
        'reviewed_cases'         => $reviewedCount,
        'review_notes_file'      => is_file($notesPath) ? 'review-notes.json' : null,
    ],
    'digests'      => [
        'algorithm' => 'sha256 over cases sorted by id, json_encode(JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)',
        'cases'     => $digestCases,
        'dev'       => $digestDev,
        'test'      => $digestTest,
    ],
];

$casesFile = [
    'dataset' => LISUN_DATASET_NAME,
    'version' => LISUN_DATASET_VERSION,
    'seed'    => (int) $opts['seed'],
    'cases'   => $cases,
];
$devFile = [
    'dataset' => LISUN_DATASET_NAME,
    'version' => LISUN_DATASET_VERSION,
    'seed'    => (int) $opts['seed'],
    'split'   => 'dev',
    'cases'   => $dev,
];
$testFile = [
    'dataset' => LISUN_DATASET_NAME,
    'version' => LISUN_DATASET_VERSION,
    'seed'    => (int) $opts['seed'],
    'split'   => 'test',
    'cases'   => $test,
];

$cleaningReport = [
    'dataset'        => LISUN_DATASET_NAME,
    'raw_items'      => $rawItems,
    'openers'        => count($cases),
    'dropped_total'  => $totalDropped,
    'rules'          => $ruleCounts,
    'rule_descriptions' => $RULES,
    'decisions'      => $decisions,
];

/* ─────────────────── check mode / write ─────────────────── */

if ($opts['check']) {
    $manifestPath = rtrim($opts['out'], '/\\') . '/manifest.json';
    if (!is_file($manifestPath)) {
        fwrite(STDERR, "No manifest to check at {$manifestPath}\n");
        exit(2);
    }
    $onDisk = lisun_ds_jread($manifestPath);
    $problems = [];
    if (($onDisk['digests']['cases'] ?? '') !== $digestCases) {
        $problems[] = 'cases digest differs: on-disk ' . ($onDisk['digests']['cases'] ?? '(none)') . ' vs rebuilt ' . $digestCases;
    }
    if (($onDisk['digests']['dev'] ?? '') !== $digestDev) {
        $problems[] = 'dev digest differs';
    }
    if (($onDisk['digests']['test'] ?? '') !== $digestTest) {
        $problems[] = 'test digest differs';
    }
    if ((int) ($onDisk['split']['seed'] ?? -1) !== (int) $opts['seed']) {
        $problems[] = 'seed differs: on-disk ' . ($onDisk['split']['seed'] ?? '(none)') . ' vs ' . (int) $opts['seed'];
    }
    if (($onDisk['counts']['openers'] ?? -1) !== count($cases)) {
        $problems[] = 'opener count differs';
    }
    if (!empty($problems)) {
        fwrite(STDERR, "DATASET CHECK FAILED\n");
        foreach ($problems as $problem) {
            fwrite(STDERR, "  - {$problem}\n");
        }
        exit(1);
    }
    echo "DATASET CHECK OK: {$digestCases}\n";
    exit(0);
}

$outDir = rtrim($opts['out'], '/\\');
lisun_ds_jwrite($outDir . '/cases.json', $casesFile);
lisun_ds_jwrite($outDir . '/dev.json', $devFile);
lisun_ds_jwrite($outDir . '/test.json', $testFile);
lisun_ds_jwrite($outDir . '/manifest.json', $manifest);
lisun_ds_jwrite($outDir . '/cleaning-report.json', $cleaningReport);
lisun_ds_jwrite($outDir . '/schema.json', lisun_ds_build_schema());

/* README is generated so the numbers cannot drift from the data. */
file_put_contents($outDir . '/README.md', lisun_ds_render_readme($manifest, $cases));

/* ───────────────────────── console report ───────────────────────── */

echo str_repeat('=', 78), "\n";
echo "LISUN pre-sales evaluation dataset: " . LISUN_DATASET_NAME . " v" . LISUN_DATASET_VERSION . "\n";
echo str_repeat('=', 78), "\n\n";

printf("Raw corpus : %d items / %d customers (%s .. %s)\n",
    $rawItems,
    count($customerIds),
    (string) ($corpus['meta']['range'][0] ?? '?'),
    (string) ($corpus['meta']['range'][1] ?? '?')
);
printf("Catalogue  : union %d codes (products.json %d, ERP unique %d, ERP-new %d)\n",
    $catalogue['stats']['union_codes'],
    $catalogue['stats']['products_codes'],
    $catalogue['stats']['erp_unique_codes'],
    $catalogue['stats']['erp_only_codes']
);
echo "\nCleaning rules (items removed):\n";
foreach ($ruleCounts as $rule => $count) {
    printf("  %-34s %3d\n", $rule, $count);
}
printf("  %-34s %3d\n", 'TOTAL dropped', $totalDropped);
printf("  %-34s %3d\n", 'kept as openers', count($cases));
printf("  %-34s %3d\n", 'identity (dropped+kept=raw)',
    ($totalDropped + count($cases) === $rawItems) ? 1 : 0);

echo "\nOpeners     : " . count($cases) . " cases from " . $customersWithOpener . " customers";
if (!empty($customersWithoutOpener)) {
    echo " (" . count($customersWithoutOpener) . " customers had no usable opener)";
}
echo "\n";

$langParts = [];
foreach ($languages as $lang => $n) {
    $langParts[] = "{$lang}:{$n}";
}
echo "Languages   : " . implode(', ', $langParts) . "\n";
printf("Split       : dev %d / test %d (seed %d, no customer overlap)\n", count($dev), count($test), (int) $opts['seed']);
printf("GT coverage : codes %d/%d (%s%%), category %d/%d (%s%%), asked_fields %d/%d (%s%%), all-unknown %d\n",
    $coverage['with_expected_codes'], count($cases), lisun_ds_pct($coverage['with_expected_codes'], count($cases)),
    $coverage['with_expected_category'], count($cases), lisun_ds_pct($coverage['with_expected_category'], count($cases)),
    $coverage['with_asked_fields'], count($cases), lisun_ds_pct($coverage['with_asked_fields'], count($cases)),
    $coverage['all_unknown']
);
printf("Reviewed    : %d/%d cases carry a manual note\n", $reviewedCount, count($cases));
echo "Digest      : {$digestCases}\n";
echo "\nWrote " . $outDir . "/{cases,dev,test,manifest,cleaning-report,schema}.json + README.md\n";

if ($opts['verbose']) {
    echo "\nPer-item decisions:\n";
    foreach ($decisions as $decision) {
        printf("  %-7s #%d  %-16s %-28s raw=%d\n",
            $decision['com_id'],
            $decision['item_index'],
            $decision['source_kind'],
            $decision['status'] === 'dropped' ? 'DROP:' . $decision['rule'] : 'KEPT',
            $decision['raw_chars']
        );
    }
    echo "\nKept openers:\n";
    foreach ($cases as $case) {
        printf("  %s  %-2s  %-16s %s\n",
            $case['id'],
            $case['language'],
            $case['source_kind'],
            str_replace("\n", ' ', substr($case['question'], 0, 110))
        );
    }
}

exit(0);

/* ─────────────────── schema + README renderers ─────────────────── */

function lisun_ds_build_schema() {
    $caseProps = [
        'id'                  => ['type' => 'string', 'pattern' => '^c-[0-9]+-[0-9]{2}$'],
        'com_id'              => ['type' => 'string'],
        'item_index'          => ['type' => 'integer', 'minimum' => 1],
        'source_kind'         => ['type' => 'string', 'enum' => ['mail', 'chat_transcript', 'form_message', 'platform_message']],
        'source_ref'          => ['type' => 'string'],
        'q_date'              => ['type' => 'string'],
        'q_subject'           => ['type' => 'string'],
        'question'            => ['type' => 'string', 'minLength' => 6],
        'question_chars'      => ['type' => 'integer', 'minimum' => 6],
        'raw_question_chars'  => ['type' => 'integer', 'minimum' => 0],
        'language'            => ['type' => 'string', 'enum' => ['en', 'zh', 'ko', 'es', 'pl', 'fr', 'pt', 'de', 'it', 'tr', 'ar', 'ru', 'th']],
        'language_confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
        'language_basis'      => ['type' => 'string', 'enum' => ['script', 'keywords', 'stopwords', 'default']],
        'flags'               => ['type' => 'object'],
        'ground_truth'        => ['type' => 'object'],
        'sales_reply'         => ['type' => 'string'],
        'sales_reply_raw_chars' => ['type' => 'integer'],
        'review'              => ['type' => 'object'],
    ];
    return [
        '$schema'    => 'http://json-schema.org/draft-07/schema#',
        'title'      => 'LISUN pre-sales gold evaluation cases',
        'description'=> 'Evaluation dataset only. No model training is involved.',
        'type'       => 'object',
        'required'   => ['dataset', 'version', 'seed', 'cases'],
        'properties' => [
            'dataset' => ['type' => 'string'],
            'version' => ['type' => 'string'],
            'seed'    => ['type' => 'integer'],
            'split'   => ['type' => 'string', 'enum' => ['dev', 'test']],
            'cases'   => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'required'   => ['id', 'com_id', 'item_index', 'source_kind', 'question', 'language', 'flags', 'ground_truth'],
                    'properties' => $caseProps,
                ],
            ],
        ],
    ];
}

function lisun_ds_render_readme(array $manifest, array $cases) {
    $datasetName = (string) $manifest['dataset'];
    $datasetVersion = (string) $manifest['version'];
    $n = (int) $manifest['counts']['openers'];
    $dev = (int) $manifest['counts']['dev_cases'];
    $test = (int) $manifest['counts']['test_cases'];
    $raw = (int) $manifest['counts']['raw_items'];
    $customers = (int) $manifest['counts']['customers'];
    $withOpener = (int) $manifest['counts']['customers_with_opener'];
    $gt = $manifest['ground_truth'];
    $cat = $manifest['catalogue'];

    $langParts = [];
    foreach ($manifest['counts']['languages'] as $lang => $count) {
        $langParts[] = "`{$lang}` {$count}";
    }
    $srcParts = [];
    foreach ($manifest['counts']['source_kinds'] as $kind => $count) {
        $srcParts[] = "`{$kind}` {$count}";
    }

    $rules = '';
    foreach ($manifest['cleaning']['rules'] as $rule => $count) {
        $desc = (string) ($manifest['cleaning']['rule_descriptions'][$rule] ?? '');
        $rules .= '| `' . $rule . '` | ' . $desc . ' | ' . $count . " |\n";
    }

    $langTable = '';
    foreach ($manifest['counts']['languages'] as $lang => $count) {
        $langTable .= "| `{$lang}` | {$count} |\n";
    }

    $unknownList = [];
    foreach ($cases as $case) {
        if (empty($case['ground_truth']['expected_codes']) && ($case['ground_truth']['expected_category'] === null || $case['ground_truth']['expected_category'] === '')) {
            $unknownList[] = $case['id'];
        }
    }
    $unknownText = empty($unknownList) ? 'none' : implode(', ', $unknownList);

    $codesBasis = '';
    foreach ($gt['codes_by_basis'] as $basis => $count) {
        $codesBasis .= "`{$basis}` {$count}; ";
    }
    $categoryBasis = '';
    foreach ($gt['category_by_basis'] as $basis => $count) {
        $categoryBasis .= "`{$basis}` {$count}; ";
    }

    $seed = (int) $manifest['split']['seed'];
    $this_lang = implode(', ', $langParts);
    $this_src = implode(', ', $srcParts);
    $this_test_customers = implode(', ', $manifest['split']['test_customers']);
    $this_dev_customers = implode(', ', $manifest['split']['dev_customers']);
    $this_codes_basis = rtrim($codesBasis, '; ');
    $this_category_basis = rtrim($categoryBasis, '; ');
    $customersWithoutOpener = (int) $manifest['counts']['customers_without_opener'];
    $splitMethod = (string) $manifest['split']['method'];
    $gtCodes = (int) $gt['with_expected_codes'];
    $gtCodesPct = (string) $gt['expected_codes_pct'];
    $gtCategory = (int) $gt['with_expected_category'];
    $gtCategoryPct = (string) $gt['expected_category_pct'];
    $gtFields = (int) $gt['with_asked_fields'];
    $gtFieldsPct = (string) $gt['asked_fields_pct'];
    $gtAllUnknown = (int) $gt['all_unknown'];
    $reviewed = (int) $gt['reviewed_cases'];
    $pctPerCase = (int) round(100 / max(1, $test));
    $catProductsRows = (int) $cat['products_rows'];
    $catProductsCodes = (int) $cat['products_codes'];
    $catErpRows = (int) $cat['erp_rows'];
    $catErpCodes = (int) $cat['erp_unique_codes'];
    $catErpOnly = (int) $cat['erp_only_codes'];
    $catUnion = (int) $cat['union_codes'];

    return <<<MD
# LISUN pre-sales gold evaluation dataset (`{$datasetName}`)

Version **{$datasetVersion}** · generated by `tools/build-eval-dataset.php` ·
seed **{$seed}**.

> **Scope:** this is a *gold evaluation dataset* for measuring pre-sales answer
> quality. It contains no training data. Nothing in this directory trains,
> fine-tunes or proposes training a model.

## Why this exists

The raw ERP corpus (`corpus_pairs.json`, {$raw} Q&A items from {$customers}
customers) cannot be used as an evaluation set directly: most items are missed-chat
transcripts, website-form dumps, signature blocks or follow-up replies, and the
question text still contains mail artefacts. This directory is the cleaned,
versioned, split and validated derivative of that corpus.

## Files

| File | What it is |
|---|---|
| `cases.json` | All usable opener cases with ground truth (`{$n}` cases). |
| `dev.json` | Dev split (`{$dev}` cases), same item schema. |
| `test.json` | Test split (`{$test}` cases), same item schema, no customer overlap with dev. |
| `manifest.json` | Provenance, input hashes, rule counts, split seed, coverage, digests. |
| `cleaning-report.json` | Per-item decision log: kept / dropped + primary rule. |
| `schema.json` | JSON Schema (draft-07) for `cases.json` / `dev.json` / `test.json`. |
| `review-notes.json` | Optional manual review notes, merged into `review` on rebuild. |

## Case schema

```json
{
  "id": "c-3382-01",
  "com_id": "3382",
  "item_index": 1,
  "source_kind": "chat_transcript",
  "source_ref": "conversations[com_id=3382]/items[1]",
  "q_date": "Nov 24, 2026 4:16:05 PM",
  "q_subject": "...",
  "question": "Please quote 1 set of LS-B12. Thank you.",
  "question_chars": 33,
  "language": "en",
  "language_confidence": "high",
  "language_basis": "default",
  "flags": {
    "contains_standard": false,
    "contains_model_in_question": true,
    "is_multi_question": false
  },
  "ground_truth": {
    "expected_codes": ["LS-B12"],
    "expected_codes_basis": "reply_product_url",
    "expected_code_confidence": "high",
    "expected_products": [{"code": "LS-B12", "nameEn": "...", "category": "..."}],
    "expected_family": "...",
    "expected_category": "Gauges for Plugs and Sockets",
    "category_basis": "code",
    "codes_in_question": ["LS-B12"],
    "asked_fields": [{"field": "standard", "evidence": "..."}],
    "ask_fields_category": "Gauges for Plugs and Sockets",
    "mapped_must_ask": [{"index": 0, "field": "standard", "text": "..."}],
    "unknown_fields": []
  },
  "sales_reply": "Regarding your inquiry, ...",
  "sales_reply_raw_chars": 1517,
  "review": {"reviewed": true, "verdict": "verified", "note": "..."}
}
```

### Ground-truth semantics

* `expected_codes` — catalogue codes (exact, boundary-aware) that appear in the
  **sales reply**, or map from a product-page URL in the reply. A code is only
  accepted if it exists in `data/products.json` or the ERP export. A variant
  that is not in a catalogue (for example `ESD61000-2C` vs the catalogue's
  `ESD61000-2`) is deliberately **not** guessed.
* `expected_codes_basis` — `sales_reply` | `reply_product_url` |
  `question_model` (customer named an existing catalogue model and asked for a
  quote, but sales replied with a template) | `unknown`.
* `expected_category` — authoritative catalogue category derived from the
  expected code, else from a category segment in a reply product URL, else from
  `data/ask-fields.json` keywords in the question, else from those keywords in
  the reply, else `null` with `category_basis: "unknown"`.
* `asked_fields` — selection questions sales actually asked, with the first
  matching line as evidence.
* `mapped_must_ask` — the same fields mapped onto the relevant
  `ask-fields.json` `must_ask` entry where a mapping exists (indices refer to
  that category's array; `ask_fields_category` says which array).
* `unknown_fields` — explicitly records what could not be established. No field
  is invented to fill the gap.

## Cleaning rules

Each raw item gets exactly one primary outcome. Counts below are from the
current build; the ordering is the order the rules run.

| Rule | What it removes | Items |
|---|---|---|
{$rules}
Recovered wrappers are not counted as removals: a missed-chat `Question :` line,
a website-form `Message`/`留言内容` field and an Alibaba notification body are
extracted **before** the quality gates, and the case keeps `source_kind` =
`chat_transcript` / `form_message` / `platform_message`.

## Counts

| Metric | Value |
|---|---|
| Raw Q&A items | {$raw} |
| Customers in corpus | {$customers} |
| Customers with a usable opener | {$withOpener} |
| Usable openers (cases) | {$n} |
| Dev / test | {$dev} / {$test} |
| Customers with no usable opener | {$customersWithoutOpener} |

Languages: {$this_lang}

Source kinds: {$this_src}

### Cases by language

| Language | Cases |
|---|---|
{$langTable}

## Split

* Unit: **customer** (a customer is never in both splits).
* Seed: **{$seed}**.
* Method: `{$splitMethod}`.
* Test customers: `{$this_test_customers}`.
* Dev customers: `{$this_dev_customers}`.

## Ground-truth coverage

| Field | Cases | Coverage |
|---|---|---|
| Catalogue-verified expected codes | {$gtCodes} / {$n} | {$gtCodesPct}% |
| Expected category | {$gtCategory} / {$n} | {$gtCategoryPct}% |
| Asked selection fields | {$gtFields} / {$n} | {$gtFieldsPct}% |
| Both codes and category unknown | {$gtAllUnknown} / {$n} | — |

Codes by basis: {$this_codes_basis}
Category by basis: {$this_category_basis}

Cases where both code and category are unknown: {$unknownText}.

Manually reviewed cases: **{$reviewed} / {$n}**.

## Catalogue cross-check

| Source | Rows | Unique codes |
|---|---|---|
| `data/products.json` | {$catProductsRows} | {$catProductsCodes} |
| ERP export (`all_products_1816_2026-06-26.json`) | {$catErpRows} | {$catErpCodes} |
| Union used for validation | — | {$catUnion} |

The ERP export is paging-degenerate: {$catErpRows} rows contain only
{$catErpCodes} unique codes ({$catErpOnly} codes not
already in `products.json`). It therefore does **not** broaden ground truth in
this build; that is reported rather than hidden.

## Rebuild and validate

Requires the raw corpus (read-only input, never modified) and a PHP 8.0+ CLI.

```powershell
# PHP 8.0 binary used by this project
\$php = 'D:\\20261127-temp\\php80\\bin\\php.exe'

# rebuild (deterministic: same inputs + seed => same digest)
& \$php tools/build-eval-dataset.php \\
  --corpus=D:\\20261127-temp\\corpus-out\\corpus_pairs.json

# verify the checked-in files still match a fresh build
& \$php tools/build-eval-dataset.php --corpus=... --check

# schema / leakage / catalogue / digest validation (fails loudly)
& \$php tools/validate-dataset.php

# the project regression suite must stay green
& \$php tests/run.php
```

`--check` compares the digest of a freshly rebuilt `cases.json`, `dev.json` and
`test.json` against `manifest.json` and exits non-zero on any drift.

## Known limitations

1. **The usable sample is small.** {$n} cases out of {$raw} raw items
   ({$customers} customers). The test split has only {$test} cases, so one
   flipped case moves test accuracy by roughly {$pctPerCase}
   percentage points. Treat percentages from the test split as directional
   only; use the dev split for iteration and do not tune on test.
2. **Sales replies are often templates.** Many replies are the standard
   "what product / which standard / budget" template. Where the reply names no
   catalogue code, expected codes stay `unknown` instead of being inferred;
   only {$gtCodes} of {$n} cases have catalogue-verified codes.
3. **Category ground truth is only partly derivable.** It is guaranteed when a
   code exists; otherwise it relies on ask-field keywords or a reply URL, and
   `category_basis` records which. {$gtAllUnknown} cases have neither codes
   nor a category.
4. **Some replies never name a product.** A useful model answer cannot be
   checked against a code in those cases; they still test whether the assistant
   asks the right selection questions.
5. **Language tagging is heuristic** for Latin-script cases (`language_basis`
   says `keywords`, `stopwords` or `default`). Script-based tags (zh/ko/ar) are
   reliable.
6. **Recovered openers are second-hand by one step.** Form/transcript/Alibaba
   wrappers were removed, but the customer text is extracted from a notification
   body; a truncated or oddly formatted notification could lose context.
7. **The corpus is a 3-month window** (2026-09-01..2026-11-30) from one ERP
   mailbox. It is not a random sample of all customers or product lines.

## How to grow the set (recommended)

1. **Widen the window** to 12 months and keep the same pipeline. Volume is the
   main constraint: the 88 raw pairs yielded only {$n} openers.
2. **Capture first-contact mails directly** instead of reconstructing them from
   thread exports; that removes the wrapper-extraction step and should roughly
   double usable openers.
3. **Ask sales to label expected codes** for the cases where the reply is a
   template. A 10-minute pass over the `unknown_fields` cases would raise code
   coverage substantially and is more reliable than text inference.
4. **Prefer numeric reply facts over generated prose** in future corpus pulls
   (quotation lines, product page, model) — they make ground truth derivable
   automatically.
5. Keep the dev/test split frozen per dataset version; add new cases to a new
   version directory (`datasets/corpus-YYYY-MM/`) rather than silently growing
   this one.

## Versioning

`1.0.0` — first cleaned, split and validated derivative of
`corpus_pairs.json` (2026-09-01..2026-11-30). Digest and rule counts are in
`manifest.json`; rebuilds with the same inputs and seed are byte-identical for
`cases.json` / `dev.json` / `test.json`.
MD;
}

function mb_substr_safe($text, $length) {
    if (lisun_ds_u_len($text) <= $length) {
        return $text;
    }
    if (preg_match('/^.{0,' . $length . '}/us', $text, $m)) {
        return $m[0] . '…';
    }
    return substr($text, 0, $length);
}
