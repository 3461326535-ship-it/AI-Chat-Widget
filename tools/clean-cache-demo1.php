<?php
if (PHP_SAPI !== 'cli') exit(1);
define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
if (function_exists('rocket_clean_domain')) { rocket_clean_domain(); echo "rocket_clean_domain OK\n"; } else echo "rocket_clean_domain missing\n";
if (function_exists('rocket_clean_minify')) { rocket_clean_minify(); echo "rocket_clean_minify OK\n"; } else echo "rocket_clean_minify missing\n";
