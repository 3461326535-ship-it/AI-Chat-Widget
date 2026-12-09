<?php
/**
 * Model-number recognition rules shared by the reply gate and the eval scorer,
 * plus the bundled "real but not website-listed" ERP code allow-list.
 *
 * Two consumers used to keep separate ideas of what a "model number" is:
 *
 *   - class-engine.php::extract_model_numbers() rejected only a short list of
 *     standards prefixes (IEC/ISO/GB/EN/UL/CIE/ANSI/DIN/JIS/CISPR/IEEE), so
 *     RS-485, RS485, UV-A, TM-30, QTLS20263986 and NMX-J-417-ANCE were taken for
 *     invented model numbers and the whole reply was rewritten into "suitable model".
 *   - class-eval-scorer.php grew its own NON_MODEL_PATTERN for the offline eval
 *     harness, with a different and partly wrong rule set: the bare "LM"
 *     alternative swallowed every LMS-* product code, and the bare "RS"
 *     alternative swallowed the real ERP code RSB-WC1.
 *
 * One pattern here means a token is classified the same way by the live reply
 * gate and by the evaluation metric, so the reported number cannot drift away
 * from production behaviour.
 *
 * Deliberately PHP 8.0 compatible (CI runs 8.0): no 8.1+ functions.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Model_Tokens {

    /**
     * Tokens that look like model numbers but are never LISUN model numbers.
     *
     * Groups:
     *   1. Standards bodies and standard numbers: IEC 61000-4-2, UL 94, GB 2626,
     *      NMX-J-417-ANCE. A trailing digit is allowed, a trailing letter is not,
     *      otherwise "EN55015" would still match but so would a model that merely
     *      starts with those letters.
     *   2. Ingress-protection / impact ratings: IPX5, IP67, IP6K9K, IK07.
     *   3. Interface and protocol names: RS-485, RS485, RS232, USB, LAN, WiFi,
     *      Modbus. These need a boundary so the real ERP code RSB-WC1 is not
     *      misread as an "RS" interface.
     *   4. Metric / light-source type names: UV-A/B/C, TM-30, CRI, CCT, PPFD, LUX, SPD.
     *   5. Quotation / certificate numbers: QTLS20263986.
     *
     * IES LM-79 / LM-80 are two-digit standard numbers while the LISUN products are
     * LMS-* ("LMS-7000"), so only that two-digit shape is excluded.
     *
     * The pattern is prefix-anchored on purpose: "IEC 61000-4-2:2025" and
     * "UL 94" match their standard prefix and then anything after it.
     */
    const NON_MODEL_PATTERN = '/^(?:'
        . '(?:IEC|EN|ISO|UL|GB|BS|DIN|ASTM|CISPR|ANSI|JIS|IEEE|CIE|NMX|SASO|GOST|IRAM|ABNT|SABS|VDE|CSA|IES|ZH|JEITA)(?![A-Z])'
        // Korean standards are written "KS C 1302" (series letter). Requiring that
        // letter keeps the real catalogue codes KS-960 / KS-10 extractable.
        . '|KS[- ]?[A-Z](?![A-Z])'
        // IES LM-79 / LM-80 are two-digit standard numbers; the LISUN products are
        // LMS-* ("LMS-7000"), so only the two-digit standard shape is excluded.
        . '|LM[- ]?[0-9]{2}(?![0-9])'
        . '|IP[- ]?[0-9XK]{1,4}\b'
        . '|(?:RS[- ]?485|RS[- ]?232|RS[- ]?422|USB|LAN|WI-?FI|TCP|MODBUS|CAN(?:BUS)?)(?![A-Z])'
        . '|(?:UV[- ]?[ABC]|TM[- ]?30|CRI|CCT|PPFD|LUX|SPD|IK[- ]?[0-9]{2})(?![A-Z])'
        // Accreditation bodies (A2LA, NVLAP, CNAS, UKAS, ILAC) and China's CMA
        // mark show up in "we are A2LA accredited" style sentences. Treating them
        // as invented model numbers rewrote otherwise correct replies, observed
        // in the 2026-12-09 post-fix run.
        . '|(?:A2LA|NVLAP|CNAS|UKAS|ILAC|CMA)(?![A-Z0-9])'
        . '|QT[A-Z]{0,4}[- ]?[0-9]{4,}'
        . ')/';

    /**
     * Is this token something other than a LISUN model number?
     *
     * @param string $token Raw token as it appears in text (any case, may be
     *                      surrounded by punctuation).
     * @return bool
     */
    public static function is_non_model($token) {
        $token = strtoupper(trim((string) $token, " \t\n\r\0\x0B-"));
        if ($token === '') return true;
        return (bool) preg_match(self::NON_MODEL_PATTERN, $token);
    }

    /**
     * Normalise a code for punctuation-insensitive comparison.
     *
     * @param string $code
     * @return string Upper-case, alphanumeric only
     */
    public static function normalise($code) {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $code));
    }

    /**
     * Codes that really exist in the ERP but are deliberately not published on the
     * website (data/erp-codes.json).
     *
     * Business rule: detail SKUs are not offered on the website ("细分型号不上官网").
     * Recognising one is not the same as inventing one, so the reply gate must not
     * rewrite these into "suitable model" — that was the 2026-12-09 regression that
     * degraded 26 of 88 answers. Codes absent from BOTH the website catalogue and
     * this list are still treated as fabricated.
     *
     * Returns a lookup map holding both the original spelling (upper-cased) and the
     * punctuation-free normalisation, so "ESD-61000-2C" matches "ESD61000-2C".
     *
     * Cost: one file_get_contents() + json_decode() of a ~2.5 KB file per request,
     * cached in a static. A missing/unreadable file yields an empty map, which
     * degrades to the previous strict behaviour instead of letting codes through.
     *
     * @return array<string,bool>
     */
    public static function erp_codes() {
        static $codes = null;
        if ($codes !== null) return $codes;

        $codes = [];
        $path = dirname(__DIR__) . '/data/erp-codes.json';
        if (!is_file($path)) return $codes;

        $raw = json_decode((string) file_get_contents($path), true);
        if (!is_array($raw)) return $codes;
        // Accept {"codes": [...]} as well, so the file can gain provenance keys later.
        if (isset($raw['codes']) && is_array($raw['codes'])) $raw = $raw['codes'];

        foreach ($raw as $code) {
            if (!is_string($code)) continue;
            $code = trim($code);
            if ($code === '') continue;
            $codes[strtoupper($code)] = true;
            $codes[self::normalise($code)] = true;
        }
        return $codes;
    }

    /**
     * Extract model-number candidates from free text.
     *
     * Matches the catalogue's naming convention, e.g. LSG-1890B, ESD61000-2,
     * EMI-9KB, GDJS-015B, LSBCI-40, HVR-LS. Deliberately conservative: a token
     * must contain at least one digit and one letter, and be 4-24 chars.
     *
     * Candidates that are really standards, ratings, interface names, metrics or
     * certificate numbers are dropped by is_non_model() instead of by a second
     * private list.
     *
     * @param string $context
     * @param int    $limit   Maximum candidates returned (0 = unlimited).
     * @return string[]
     */
    public static function extract($context, $limit = 40) {
        if (empty($context)) return [];
        $models = [];

        // Pattern A: PREFIX + optional separator + digits + optional suffix
        //   LSG-1890B / ESD61000-2 / GDJS-015B / LSBCI-40 / EMI-9KB / D-UV-2
        if (preg_match_all('/\b([A-Z]{1,10}-?[0-9][A-Z0-9-]{0,14}[A-Z0-9])\b/', $context, $m)) {
            foreach ($m[1] as $cand) {
                if (preg_match('/^\d/', $cand)) continue;
                if (strlen($cand) < 4 || strlen($cand) > 24) continue;
                // Reject bare unit-like tokens (e.g. "5V", "30KV", "220V")
                if (preg_match('/^[A-Z]{0,3}\d+[A-Z]{0,3}$/', $cand) && !preg_match('/[A-Z]{2,}/', $cand)) continue;
                $models[$cand] = true;
            }
        }

        // Pattern B: multi-segment codes with letters after a separator
        //   HVR-LS / KWB-054D / D-UV-2 / ESD61000-2A
        if (preg_match_all('/\b([A-Z]{1,8}(?:-[A-Z0-9]{1,8}){1,3})\b/', $context, $m2)) {
            foreach ($m2[1] as $cand) {
                // Require at least one letter inside a segment after the first
                if (!preg_match('/-[A-Z0-9]*[A-Z]/', $cand)) continue;
                if (strlen($cand) < 4 || strlen($cand) > 24) continue;
                $models[$cand] = true;
            }
        }

        // Non-maximal suppression: drop any candidate that is a substring of a
        // longer candidate. Without this, "XD-WAT-CI3000" also yields "CI3000",
        // and the short fragment fails the catalogue check, corrupting the reply
        // into "XD-WAT-the recommended model".
        //
        // This runs BEFORE the non-model filter on purpose: an excluded token has
        // to suppress its own fragments. In "NMX-J-417-ANCE" pattern B also finds
        // "J-417-ANCE"; dropping NMX-... first would let that fragment through and
        // rewrite the standard into "suitable model".
        $keys = array_keys($models);
        usort($keys, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });
        $kept = [];
        foreach ($keys as $cand) {
            $shadowed = false;
            foreach ($kept as $long) {
                if (stripos($long, $cand) !== false) { $shadowed = true; break; }
            }
            if (!$shadowed) $kept[] = $cand;
        }

        // Standards, ratings, interface names, metrics and certificate numbers are
        // not model numbers — one shared rule instead of a private prefix list.
        $kept = array_values(array_filter($kept, function ($cand) {
            return !self::is_non_model($cand);
        }));

        if ($limit > 0) $kept = array_slice($kept, 0, (int) $limit);
        return $kept;
    }
}
