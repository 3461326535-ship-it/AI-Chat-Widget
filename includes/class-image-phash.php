<?php
/**
 * 感知哈希（pHash / dHash）—— 用于判断"这张图是不是我们目录里那张图"。
 *
 * 与视觉 embedding 的分工：
 *   · pHash：同一张图的副本（截图、PDF 复制、缩放、加水印、转码）→ 汉明距离≈0
 *   · embedding：客户自己换角度实拍 → pHash 失效，靠语义向量
 * 两者都要，pHash 在前（本地 GD，零 API 成本）。
 *
 * 实测（2026-12-10，以 GNGPL-BS1363 主图 768×768 为基准）：
 *   缩放 50% → pHash 0 / dHash 0
 *   JPEG q60 → pHash 0 / dHash 1
 *   加白边   → pHash 8 / dHash 6
 *   裁边 5%  → pHash 12 / dHash 10
 *   无关图   → pHash 32 / dHash 20
 *
 * 存储：16 位十六进制字符串（64 bit）。
 *
 * 注意：GD 的函数自 PHP 8.0 起不再需要 imagedestroy()，8.5 起调用会报
 * Deprecated，所以这里一律不调用。
 *
 * @package lisun-online-chat
 */

class LISUN_Online_Chat_Image_Phash {

    /** pHash 缩放边长，DCT 就在这个尺寸上做。 */
    const WORK_SIZE = 32;

    /** 取 DCT 左上多少阶低频系数（8 → 8x8，去掉 DC 剩 63 位）。 */
    const COEFF = 8;

    /**
     * 从图片文件内容算 pHash。
     *
     * @param string $binary 原始图片字节
     * @return string|null   16 位十六进制；失败返回 null
     */
    public static function from_binary($binary) {
        $img = self::decode($binary);
        if ($img === null) return null;

        $n      = self::WORK_SIZE;
        $pixels = self::grayscale_matrix($img, $n);
        if ($pixels === null) return null;

        $dct = self::dct2d($pixels, $n);

        // 取左上 8x8 低频，跳过 DC（$dct[0][0] 是整体亮度，不携带结构信息）
        $low = [];
        for ($y = 0; $y < self::COEFF; $y++) {
            for ($x = 0; $x < self::COEFF; $x++) {
                if ($x === 0 && $y === 0) continue;
                $low[] = $dct[$y][$x];
            }
        }
        if (empty($low)) return null;

        $median = self::median($low);
        $bits   = 0;
        foreach ($low as $i => $v) {
            if ($v > $median) $bits |= (1 << $i);
        }
        return self::hex($bits);
    }

    /**
     * 从图片 URL 或本地路径算 pHash。
     *
     * @param string $source
     * @return string|null
     */
    public static function from_source($source) {
        $binary = self::fetch($source);
        if ($binary === null) return null;
        return self::from_binary($binary);
    }

    /**
     * dHash：9x8 灰度，比较左右相邻像素。对整体亮度/对比度变化更稳，作 pHash 补充。
     *
     * @param string $binary
     * @return string|null
     */
    public static function dhash_from_binary($binary) {
        $img = self::decode($binary);
        if ($img === null) return null;

        $w = 9; $h = 8;
        $sw = imagesx($img); $sh = imagesy($img);
        if ($sw < 1 || $sh < 1) return null;

        $small = imagecreatetruecolor($w, $h);
        imagecopyresampled($small, $img, 0, 0, 0, 0, $w, $h, $sw, $sh);

        $bits = 0; $i = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w - 1; $x++) {
                $a = self::luma(imagecolorat($small, $x, $y));
                $b = self::luma(imagecolorat($small, $x + 1, $y));
                if ($a > $b) $bits |= (1 << $i);
                $i++;
            }
        }
        return self::hex($bits);
    }

    /**
     * 一次拿到两种哈希。
     *
     * @param string $binary
     * @return array ['phash'=>string|null, 'dhash'=>string|null]
     */
    public static function hashes_from_binary($binary) {
        return [
            'phash' => self::from_binary($binary),
            'dhash' => self::dhash_from_binary($binary),
        ];
    }

    /**
     * 两个十六进制哈希的汉明距离（0 = 完全相同，64 = 完全相反）。
     *
     * @param string $a
     * @param string $b
     * @return int 无法比较时返回 64
     */
    public static function distance($a, $b) {
        $a = (string) $a; $b = (string) $b;
        if ($a === '' || $b === '' || strlen($a) !== strlen($b)) return 64;

        $d = 0;
        for ($i = 0; $i < strlen($a); $i++) {
            $d += self::popcount4(hexdec($a[$i]) ^ hexdec($b[$i]));
        }
        return $d;
    }

    /* ── 内部实现 ───────────────────────────────────────────── */

    private static function decode($binary) {
        if (!is_string($binary) || $binary === '') return null;
        if (!function_exists('imagecreatefromstring')) return null;
        $img = @imagecreatefromstring($binary);
        return $img === false ? null : $img;
    }

    /**
     * 缩放到 n×n 并转灰度矩阵（0..255）。
     */
    private static function grayscale_matrix($img, $n) {
        $sw = imagesx($img); $sh = imagesy($img);
        if ($sw < 1 || $sh < 1) return null;

        $small = imagecreatetruecolor($n, $n);
        imagecopyresampled($small, $img, 0, 0, 0, 0, $n, $n, $sw, $sh);

        $m = [];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $m[$y][$x] = self::luma(imagecolorat($small, $x, $y));
            }
        }
        return $m;
    }

    private static function luma($rgb) {
        $r = ($rgb >> 16) & 0xFF;
        $g = ($rgb >> 8) & 0xFF;
        $b = $rgb & 0xFF;
        return 0.299 * $r + 0.587 * $g + 0.114 * $b;
    }

    /**
     * 二维 DCT-II（按定义直接算，32×32 足够快）。
     */
    private static function dct2d(array $m, $n) {
        // 预计算余弦表，避免 n^4 次 cos()
        $cos = [];
        for ($u = 0; $u < $n; $u++) {
            for ($x = 0; $x < $n; $x++) {
                $cos[$u][$x] = cos((2 * $x + 1) * $u * M_PI / (2 * $n));
            }
        }

        // 先按行，再按列
        $rows = [];
        for ($y = 0; $y < $n; $y++) {
            for ($u = 0; $u < $n; $u++) {
                $s = 0.0;
                for ($x = 0; $x < $n; $x++) {
                    $s += $m[$y][$x] * $cos[$u][$x];
                }
                $rows[$y][$u] = $s;
            }
        }

        $out = [];
        for ($v = 0; $v < $n; $v++) {
            for ($u = 0; $u < $n; $u++) {
                $s = 0.0;
                for ($y = 0; $y < $n; $y++) {
                    $s += $rows[$y][$u] * $cos[$v][$y];
                }
                $out[$v][$u] = $s;
            }
        }
        return $out;
    }

    private static function median(array $values) {
        sort($values);
        $c = count($values);
        if ($c === 0) return 0;
        $mid = intdiv($c, 2);
        return ($c % 2 === 1) ? $values[$mid] : (($values[$mid - 1] + $values[$mid]) / 2);
    }

    private static function hex($bits) {
        // 固定 16 位，避免高位 0 被截断导致长度不一致
        return sprintf('%016x', $bits);
    }

    private static function popcount4($nibble) {
        static $t = [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4];
        return $t[$nibble & 0xF];
    }

    private static function fetch($source) {
        $source = (string) $source;
        if ($source === '') return null;

        if (is_file($source)) {
            $c = @file_get_contents($source);
            return $c === false ? null : $c;
        }
        if (!preg_match('#^https?://#i', $source)) return null;

        if (function_exists('wp_remote_get')) {
            $res = wp_remote_get($source, ['timeout' => 15]);
            if (is_wp_error($res)) return null;
            if ((int) wp_remote_retrieve_response_code($res) !== 200) return null;
            $body = wp_remote_retrieve_body($res);
            return ($body === '' || $body === null) ? null : $body;
        }

        $ctx = stream_context_create(['http' => ['timeout' => 15, 'user_agent' => 'lisun-image-index/1.0']]);
        $c = @file_get_contents($source, false, $ctx);
        return $c === false ? null : $c;
    }
}
