<?php
// Reports whether any disposable test tables were left behind. Read-only.
$cfg = $argv[1] ?? '/www/wwwroot/web1.lisungroup.com/wp-config.php';
if (!is_file($cfg)) { fwrite(STDERR, "config missing\n"); exit(2); }
$src = file_get_contents($cfg);
$get = function ($name) use ($src) {
    if (preg_match('/define\s*\(\s*[\x27"]' . $name . '[\x27"]\s*,\s*[\x27"]([^\x27"]*)/', $src, $m)) return $m[1];
    return '';
};
$db = @new mysqli($get('DB_HOST') ?: 'localhost', $get('DB_USER'), $get('DB_PASSWORD'), $get('DB_NAME'));
if ($db->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
foreach (['it\_%' => 'disposable prefix it_', 'lisun\_it\_%' => 'disposable prefix lisun_it_'] as $like => $label) {
    $res = $db->query("SHOW TABLES LIKE '{$like}'");
    printf("%-26s %d\n", $label, $res ? $res->num_rows : -1);
}
$db->close();
