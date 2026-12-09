<?php
/**
 * Shared helpers for the LISUN pre-sales evaluation dataset.
 *
 * These helpers are deliberately dependency-free (no WordPress, no mbstring):
 * the dataset builder must run on PHP 8.0 CLI as documented in
 * datasets/corpus-2026-11/README.md.  Keeping catalogue loading, model-code
 * matching and language detection in one place means the builder and the
 * validator cannot drift apart.
 *
 * @package LISUN_Online_Chat
 */

/** Byte-safe character count that works without mbstring. */
function lisun_ds_u_len($s) {
    $n = preg_match_all('/./us', (string) $s, $m);
    return $n === false ? strlen((string) $s) : $n;
}

/** Read a JSON file, failing loudly with the path in the message. */
function lisun_ds_jread($path) {
    if (!is_file($path)) {
        throw new RuntimeException('JSON input not found: ' . $path);
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('Cannot read JSON input: ' . $path);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('Invalid JSON in ' . $path . ': ' . json_last_error_msg());
    }
    return $data;
}

/** Write pretty JSON (UTF-8 kept readable, slashes unescaped). */
function lisun_ds_jwrite($path, $data) {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        throw new RuntimeException('json_encode failed for ' . $path . ': ' . json_last_error_msg());
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create directory: ' . $dir);
    }
    if (file_put_contents($path, $json . "\n") === false) {
        throw new RuntimeException('Cannot write: ' . $path);
    }
}

function lisun_ds_sha256_file($path) {
    return is_file($path) ? hash_file('sha256', $path) : '';
}

/**
 * Union of the website catalogue (data/products.json) and the fuller ERP
 * export.  A code is authoritative only when it exists in at least one of
 * them; the ERP export is additionally reported honestly (it is paging
 * degenerate: many rows, few unique codes).
 *
 * @return array{codes:array<string,array>,categories:string[],stats:array}
 */
function lisun_ds_build_catalogue($productsPath, $erpPath) {
    $codes = [];
    $productsRows = 0;
    $productsCodes = 0;

    $rows = lisun_ds_jread($productsPath);
    foreach ($rows as $r) {
        $productsRows++;
        $code = strtoupper(trim((string) ($r['code'] ?? '')));
        if ($code === '') {
            continue;
        }
        if (!isset($codes[$code])) {
            $productsCodes++;
            $codes[$code] = [
                'code'       => $code,
                'nameEn'     => (string) ($r['nameEn'] ?? ''),
                'nameCn'     => (string) ($r['nameCn'] ?? ''),
                'category'   => (string) ($r['categoryName'] ?? ''),
                'sources'    => ['products.json'],
            ];
        }
    }

    $erpRows = 0;
    $erpCodes = [];
    if ($erpPath !== '' && is_file($erpPath)) {
        $erp = lisun_ds_jread($erpPath);
        $root = isset($erp['root']) && is_array($erp['root']) ? $erp['root'] : [];
        foreach ($root as $row) {
            $erpRows++;
            $code = '';
            $cat = '';
            $en = '';
            $cn = '';
            foreach ((array) $row as $col) {
                if (!is_array($col)) {
                    continue;
                }
                $value = isset($col['columnValues'][0]) ? (string) $col['columnValues'][0] : '';
                switch ((string) ($col['columnName'] ?? '')) {
                    case 'code':
                        $code = strtoupper(trim($value));
                        break;
                    case 'category_name':
                        $cat = $value;
                        break;
                    case 'name_en':
                        $en = $value;
                        break;
                    case 'name_cn':
                        $cn = $value;
                        break;
                }
            }
            if ($code === '') {
                continue;
            }
            $erpCodes[$code] = true;
            if (!isset($codes[$code])) {
                $codes[$code] = [
                    'code'     => $code,
                    'nameEn'   => $en,
                    'nameCn'   => $cn,
                    'category' => $cat,
                    'sources'  => ['erp-export'],
                ];
            } elseif (!in_array('erp-export', $codes[$code]['sources'], true)) {
                $codes[$code]['sources'][] = 'erp-export';
            }
        }
    }

    ksort($codes);
    $categories = [];
    foreach ($codes as $c) {
        if ($c['category'] !== '') {
            $categories[$c['category']] = true;
        }
    }
    ksort($categories);

    $erpOnly = 0;
    foreach ($erpCodes as $code => $unused) {
        if (!in_array('products.json', $codes[$code]['sources'], true)) {
            $erpOnly++;
        }
    }

    return [
        'codes'      => $codes,
        'categories' => array_keys($categories),
        'stats'      => [
            'products_rows'    => $productsRows,
            'products_codes'   => $productsCodes,
            'erp_rows'         => $erpRows,
            'erp_unique_codes' => count($erpCodes),
            'erp_only_codes'   => $erpOnly,
            'union_codes'      => count($codes),
        ],
    ];
}

/**
 * Model codes present in a text.
 *
 * Matching is exact and boundary-aware: "ESD61000-2C" does NOT match the
 * catalogue code "ESD61000-2", because a variant that sales mentions but the
 * catalogue does not list must stay `unknown` rather than be guessed.
 * Codes shorter than $minLen are ignored (the catalogue contains codes such as
 * "T5" and "WT-1" that would otherwise match ordinary text).
 *
 * @return string[] codes ordered by first mention
 */
function lisun_ds_codes_in_text($text, array $catalogue, $minLen = 4) {
    $haystack = strtoupper((string) $text);
    if ($haystack === '') {
        return [];
    }
    $hits = [];
    foreach ($catalogue['codes'] as $code => $info) {
        if (strlen($code) < $minLen) {
            continue;
        }
        $re = '/(?<![A-Z0-9])' . preg_quote($code, '/') . '(?![A-Z0-9])/';
        if (preg_match($re, $haystack, $m, PREG_OFFSET_CAPTURE)) {
            $hits[] = [$code, $m[0][1]];
        }
    }
    usort($hits, function ($a, $b) {
        if ($a[1] === $b[1]) {
            return strcmp($a[0], $b[0]);
        }
        return $a[1] < $b[1] ? -1 : 1;
    });
    $out = [];
    foreach ($hits as $hit) {
        $out[] = $hit[0];
    }
    return $out;
}

/** True when the text cites a test standard (IEC 61032, UL 94, ISO 10605...). */
function lisun_ds_contains_standard($text) {
    $text = (string) $text;
    $org = 'IEC|EN|ISO|UL|GB\/T|GB|BS|DIN|ASTM|CISPR|ANSI|JIS|IEEE|CIE|KS|SASO|GOST|VDE|CSA';
    if (preg_match('/\b(?:' . $org . ')\s?[-–\/]?\s?\d{2,5}(?:[-–.]\d{1,4})*/i', $text)) {
        return true;
    }
    if (preg_match('/\bDIN\s+(?:class|classification|klasse)/i', $text)) {
        return true;
    }
    return false;
}

/** True when the text cites a numeric limit with a unit (10 kV, 350 nm...). */
function lisun_ds_contains_spec($text) {
    return (bool) preg_match(
        '/\b\d+(?:[.,]\d+)?\s*(?:kv|v|ma|a|kw|w|nm|lx|mm|cm|kg|hz|khz|mhz|ghz|°c|degc|pa|bar|lm|uw\/cm2|µw\/cm2)\b/iu',
        (string) $text
    );
}

/**
 * Heuristic language tag.  Script detection is reliable; Latin-script
 * detection uses a small set of distinctive words and is labelled as such.
 *
 * @return array{0:string,1:string,2:string} language, confidence, basis
 */
function lisun_ds_detect_language($text) {
    $text = (string) $text;
    if (preg_match('/\p{Hangul}/u', $text)) {
        return ['ko', 'high', 'script'];
    }
    if (preg_match('/\p{Han}/u', $text)) {
        return ['zh', 'high', 'script'];
    }
    if (preg_match('/\p{Arabic}/u', $text)) {
        return ['ar', 'high', 'script'];
    }
    if (preg_match('/\p{Cyrillic}/u', $text)) {
        return ['ru', 'high', 'script'];
    }
    if (preg_match('/\p{Thai}/u', $text)) {
        return ['th', 'high', 'script'];
    }

    $distinctive = [
        'es' => ['/lux[óo]metro/iu', '/\bnecesito\b/iu', '/\bcotizar\b/iu', '/\bequipos? de\b/iu', '/\bbuen(?:os)? d[ií]as?\b/iu'],
        'fr' => ['/\bbonjour\b/iu', '/\bdevis\b/iu', '/\bpouvez[- ]vous\b/iu', '/\bcordialement\b/iu'],
        'pl' => ['/\bdzie[nń] dobry\b/iu', '/\bprosz[eę] o\b/iu', '/\bzgodnie z\b/iu', '/\bprobierczy\b/iu'],
        'pt' => ['/\bor[çc]amento\b/iu', '/\bpreciso\b/iu', '/\bcota[çc][ãa]o\b/iu'],
        'de' => ['/\bangebot\b/iu', '/\bbitte\b/iu', '/\bger[äa]t\b/iu'],
        'tr' => ['/\bmerhaba\b/iu', '/\bteklif\b/iu', '/\bfiyat\b/iu'],
        'it' => ['/\bpreventivo\b/iu', '/\bbuongiorno\b/iu'],
    ];
    foreach ($distinctive as $lang => $patterns) {
        foreach ($patterns as $re) {
            if (preg_match($re, $text)) {
                return [$lang, 'medium', 'keywords'];
            }
        }
    }

    $scored = [
        'fr' => ['/\b(?:pouvez|nous|vous|merci|appareil|caractéristiques|demande)\b/iu', 2],
        'es' => ['/\b(?:para|prueba|medidor|luminarias?|gracias|saludos|art[íi]culo|drivers?)\b/iu', 3],
        'pl' => ['/\b(?:oferta|ofert[eę]|sonda|pozdrawiam|urządzenie)\b/iu', 2],
        'pt' => ['/\b(?:equipamento|obrigado|ol[áa])\b/iu', 2],
        'de' => ['/\b(?:preis|freundlichen|gr[üu][ßs]e)\b/iu', 2],
    ];
    $best = '';
    $bestCount = 0;
    foreach ($scored as $lang => $rule) {
        $n = preg_match_all($rule[0], $text, $m);
        if ($n !== false && $n >= $rule[1] && $n > $bestCount) {
            $best = $lang;
            $bestCount = $n;
        }
    }
    if ($best !== '') {
        return [$best, 'low', 'stopwords'];
    }

    $asciiWords = preg_match_all('/[A-Za-z]{2,}/', $text, $m);
    return ['en', $asciiWords !== false && $asciiWords >= 4 ? 'high' : 'low', 'default'];
}

/**
 * Canonical digest of a case list: sorted by id, JSON with fixed flags.
 * Any change to a case changes the digest; generation timestamps are kept out
 * of the cases themselves, so rebuilding the same inputs is byte-stable.
 */
function lisun_ds_digest_cases(array $cases) {
    usort($cases, function ($a, $b) {
        return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
    });
    $json = json_encode($cases, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return hash('sha256', (string) $json);
}

/** Deterministic 31-bit LCG so splits do not depend on the PHP version. */
function lisun_ds_lcg_next(&$state) {
    $state = (int) (($state * 1103515245 + 12345) & 0x7fffffff);
    return $state;
}

/** Fisher-Yates using the LCG; returns a new array with keys preserved. */
function lisun_ds_shuffle(array $items, &$state) {
    $out = array_values($items);
    for ($i = count($out) - 1; $i > 0; $i--) {
        $j = lisun_ds_lcg_next($state) % ($i + 1);
        $tmp = $out[$i];
        $out[$i] = $out[$j];
        $out[$j] = $tmp;
    }
    return $out;
}

/** Percentage string with one decimal, locale independent. */
function lisun_ds_pct($num, $den) {
    if ($den <= 0) {
        return '0.0';
    }
    return number_format(($num * 100.0) / $den, 1, '.', '');
}
