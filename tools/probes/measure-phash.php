<?php
/**
 * 验证 pHash 到底有没有区分度（不猜阈值，先看数据）。
 *
 * 用法：
 *   php tools/measure-phash.php --img=path|url   # 单图基准
 *   php tools/measure-phash.php --selftest       # 合成变换：缩放/压缩/加水印
 */

require_once dirname(__DIR__) . '/includes/class-image-phash.php';

$opts = ['img' => '', 'selftest' => false];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (strpos($a, '--img=') === 0) $opts['img'] = substr($a, 6);
    elseif ($a === '--selftest') $opts['selftest'] = true;
}

function ph(string $label, $bin) {
    $h = LISUN_Online_Chat_Image_Phash::from_binary($bin);
    $d = $h === null ? null : LISUN_Online_Chat_Image_Phash::dhash_from_binary($bin);
    printf("  %-28s pHash=%s  dHash=%s\n", $label, $h ?? 'FAIL', $d ?? 'FAIL');
    return [$h, $d];
}

if ($opts['selftest']) {
    // 用一张真实的目录图做基准，然后施加客户实际会产生的变形
    $src = dirname(__DIR__) . '/data/probe-base.png';
    if (!is_file($src)) { fwrite(STDERR, "missing {$src}\n"); exit(2); }
    $orig = file_get_contents($src);
    $img  = imagecreatefromstring($orig);

    echo "基准图: {$src} (" . imagesx($img) . "x" . imagesy($img) . ")\n";
    [$h0, $d0] = ph('原图', $orig);

    // 1. 缩放到 50%
    $s = imagescale($img, (int) (imagesx($img) / 2));
    ob_start(); imagepng($s); $half = ob_get_clean();
    [$h1, $d1] = ph('缩放 50%', $half);

    // 2. JPEG q=60
    ob_start(); imagejpeg($img, null, 60); $jpeg = ob_get_clean();
    [$h2, $d2] = ph('JPEG q60', $jpeg);

    // 3. 加白边（像截图里带页面留白）
    $pad = imagecreatetruecolor(imagesx($img) + 80, imagesy($img) + 80);
    imagefill($pad, 0, 0, imagecolorallocate($pad, 255, 255, 255));
    imagecopy($pad, $img, 40, 40, 0, 0, imagesx($img), imagesy($img));
    ob_start(); imagepng($pad); $padded = ob_get_clean();
    [$h3, $d3] = ph('加白边 40px', $padded);

    // 4. 左上角裁掉 5%
    $cw = (int) (imagesx($img) * 0.95); $ch = (int) (imagesy($img) * 0.95);
    $crop = imagecreatetruecolor($cw, $ch);
    imagecopy($crop, $img, 0, 0, (int) (imagesx($img) * 0.05), (int) (imagesy($img) * 0.05), $cw, $ch);
    ob_start(); imagepng($crop); $cropped = ob_get_clean();
    [$h4, $d4] = ph('裁边 5%', $cropped);

    // 5. 完全不同的图（同尺寸纯色块，模拟"无关产品"下限）
    $solid = imagecreatetruecolor(400, 400);
    imagefill($solid, 0, 0, imagecolorallocate($solid, 12, 90, 200));
    ob_start(); imagepng($solid); $solidBin = ob_get_clean();
    [$h5, $d5] = ph('无关图（纯色）', $solidBin);

    echo "\n汉明距离（相对原图，64 位满距）:\n";
    foreach ([
        '缩放 50%'      => [$h1, $d1],
        'JPEG q60'      => [$h2, $d2],
        '加白边'        => [$h3, $d3],
        '裁边 5%'       => [$h4, $d4],
        '无关图'        => [$h5, $d5],
    ] as $label => [$hp, $hd]) {
        printf("  %-14s pHash=%2d  dHash=%2d\n", $label,
            LISUN_Online_Chat_Image_Phash::distance($h0, $hp),
            LISUN_Online_Chat_Image_Phash::distance($d0, $hd));
    }
    exit(0);
}

if ($opts['img'] !== '') {
    $h = LISUN_Online_Chat_Image_Phash::from_source($opts['img']);
    echo "pHash: ", $h ?? 'FAIL', "\n";
    exit($h === null ? 1 : 0);
}

fwrite(STDERR, "use --selftest or --img=...\n");
exit(2);
