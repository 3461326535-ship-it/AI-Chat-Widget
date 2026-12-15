<?php
/** Admin-only detail partial. Variables: $sid, $profile. */
if (!defined('ABSPATH') || !current_user_can('manage_options')) return;
$attr = LISUN_Lead_Attribution::load($sid);
$touches = $attr['touches'] ?? [];
$entries = $attr['entries'] ?? [];
$form_ids = $attr['form_ids'] ?? [];
$paid = $touches['paid'] ?? [];
$rows = [];
$channels = [];
foreach (['first', 'last', 'paid'] as $key) {
    if (!empty($touches[$key])) $channels[$key] = LISUN_Lead_Attribution::channel($touches[$key]);
}
if ($channels && count(array_unique($channels)) === 1) {
    $rows['访问来源'] = reset($channels);
} else {
    foreach (['first' => '首次来源', 'last' => '最近来源', 'paid' => '最近广告'] as $key => $label) {
        if (isset($channels[$key])) $rows[$label] = $channels[$key];
    }
}
if ($form_ids && !in_array(LISUN_Lead_Attribution::channel(['ids' => $form_ids]), $channels, true)) {
    $rows['表单来源'] = LISUN_Lead_Attribution::channel(['ids' => $form_ids]);
}
$rows['点击标识'] = implode(' · ', array_map('strtoupper', array_keys($form_ids + ($paid['ids'] ?? []))));
$rows['广告系列'] = $paid ? ($paid['utm']['utm_campaign'] ?? '') : ($touches['last']['utm']['utm_campaign'] ?? '');
$landing = $touches['first']['url'] ?? '';
$rows['首次落地'] = parse_url($landing, PHP_URL_PATH);
$rows['留联页面'] = ($attr['page']['title'] ?? '') ?: parse_url($attr['page']['url'] ?? '', PHP_URL_PATH);
$rows['留联方式'] = ['chat' => '聊天中留联', 'widget' => '聊天组件表单', 'wpforms' => 'WPForms'][$attr['via'] ?? ''] ?? '';
if (!empty($attr['time'])) {
    $rows['留联时间'] = wp_date('Y-m-d H:i', $attr['time']);
    if (isset($touches['first']['ts'])) {
        $minutes = (int) floor(($attr['time'] - $touches['first']['ts'] / 1000) / 60);
        if ($minutes >= 0) {
            $rows['转化用时'] = $minutes ? ($minutes >= 1440 ? floor($minutes / 1440) . ' 天 ' : '')
                . ($minutes >= 60 ? floor(($minutes % 1440) / 60) . ' 小时 ' : '') . ($minutes % 60) . ' 分钟' : '不到 1 分钟';
        }
    }
}
$geo = implode(' · ', array_filter([$profile['geoCountry'] ?? '', $profile['geoRegion'] ?? '', $profile['geoCity'] ?? '']));
$rows['IP 定位'] = $geo;
$groups = [];
foreach (['first' => '首次访问', 'last' => '最近访问', 'paid' => '最近广告'] as $key => $label) {
    if (empty($touches[$key])) continue;
    $hit = $touches[$key];
    if ($key !== 'first' && $hit === ($touches['first'] ?? [])) continue;
    if ($key === 'paid' && $hit === ($touches['last'] ?? [])) continue;
    $groups[$label] = ['时间' => wp_date('Y-m-d H:i:s', (int) ($hit['ts'] / 1000)), 'URL' => $hit['url'],
        'Referrer' => $hit['referrer']] + $hit['ids'] + $hit['utm'];
}
if (!empty($attr['form_ids']) && !$entries) $groups['表单字段'] = $attr['form_ids'];
foreach ($entries as $id => $entry) {
    $groups['WPForms #' . (int)$id] = ['表单 ID' => $entry['form'], '时间' => wp_date('Y-m-d H:i:s', $entry['time'])] + $entry['ids'];
}
$lead_id = (string) ($profile['leadId'] ?? ($attr['lead'] ?? ''));
$groups['技术信息'] = ['线索 ID' => $lead_id, '会话 ID' => $sid, '留联 URL' => $attr['page']['url'] ?? '',
    'IP' => $profile['ipAddress'] ?? '', 'User Agent' => $profile['userAgent'] ?? ''];
if (!$attr) {
    $groups['历史采集'] = ['URL' => $profile['landingUrl'] ?? '', 'Referrer' => $profile['referrer'] ?? '',
        'utm_source' => $profile['utmSource'] ?? '', 'utm_medium' => $profile['utmMedium'] ?? '', 'utm_campaign' => $profile['utmCampaign'] ?? ''];
}
?>
<section class="ld-card ld-attribution">
    <h2>营销归因 <span class="ld-pill"><?php echo $attr ? '首次留联时' : '暂无留联快照'; ?></span></h2>
    <?php if (!$attr): ?><p>未记录留联时的来源，可展开查看已有数据。</p><?php endif; ?>
    <table><tbody>
    <?php foreach (array_filter($rows) as $label => $value): ?>
        <tr><th><?php echo esc_html($label); ?></th><td><?php echo esc_html($value); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <details>
        <summary>归因与技术详情</summary>
        <?php foreach ($groups as $heading => $values): if (!array_filter($values)) continue; ?>
            <h3><?php echo esc_html($heading); ?></h3>
            <?php foreach ($values as $key => $value): if ($value === '' || $value === null) continue; ?>
                <div class="ld-raw">
                    <label><?php echo esc_html(strtoupper($key)); ?><input readonly value="<?php echo esc_attr($value); ?>" onclick="this.select()"></label>
                    <button type="button" class="button">复制</button>
                </div>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </details>
</section>
<script>
document.querySelectorAll('.ld-raw button').forEach(button => {
    button.addEventListener('click', async () => {
        const input = button.parentElement.querySelector('input');
        try {
            await navigator.clipboard.writeText(input.value);
            button.textContent = '已复制';
        } catch {
            input.select();
            button.textContent = '请手动复制';
        }
        setTimeout(() => button.textContent = '复制', 1800);
    });
});
</script>
