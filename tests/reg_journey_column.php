<?php
// Exercise the actual list-table dispatch, not just the stats helper.
class WP_List_Table {}
function esc_html($value) { return htmlspecialchars($value); }
function esc_attr($value) { return htmlspecialchars($value); }
require_once dirname(__DIR__) . '/includes/class-leads.php';

$table = (new ReflectionClass(LISUN_Online_Leads_Table::class))->newInstanceWithoutConstructor();
foreach (['' => '&mdash;', 'invalid' => '&mdash;', '[{"ts":1000},{"ts":121000}]' => '2 页 / 2 分钟'] as $json => $expected) {
    $html = $table->column_default(['page_visits' => $json], 'journey');
    if (strpos($html, $expected) === false) throw new RuntimeException($html);
}
echo "Journey column passed\n";
