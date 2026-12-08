<?php
/**
 * Local regressions must use real Unicode semantics, never byte-based mb_* stubs.
 * Example: php -d extension_dir=D:\ext -d extension=mbstring tests/reg_vector_codec.php
 * For tests/run.php, enable mbstring in php.ini: child processes do not inherit -d.
 */
if (!extension_loaded('mbstring')) {
    fwrite(STDERR, "ERROR: regression tests require the real PHP mbstring extension; enable it in php.ini (no byte-based substitutes).\n");
    exit(2);
}
