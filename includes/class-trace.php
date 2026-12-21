<?php
/**
 * Lightweight per-turn trace for the chat request.
 *
 * One JSON record per customer message, appended to a protected daily .php
 * file (a leading "<?php exit; ?>" makes direct HTTP reads return nothing).
 * No database schema. No prompts/responses, PI values, emails or phones are
 * stored by default — only structural summaries and timing.
 */
final class LISUN_Chat_Trace {
    const RETENTION_DAYS = 14;

    private static $current = null;

    public static function enabled() {
        if (defined('LISUN_CHAT_TRACE_DISABLED') && LISUN_CHAT_TRACE_DISABLED) return false;
        if (function_exists('apply_filters')) return (bool) apply_filters('lisun_chat_trace_enabled', true);
        return true;
    }

    private static function uuid() {
        if (function_exists('wp_generate_uuid4')) return wp_generate_uuid4();
        try { return bin2hex(random_bytes(12)); } catch (Throwable $e) { return uniqid('', true); }
    }

    private static function dir() {
        if (defined('LISUN_CHAT_TRACE_DIR')) return rtrim((string) LISUN_CHAT_TRACE_DIR, '/\\');
        if (defined('WP_CONTENT_DIR')) return rtrim(WP_CONTENT_DIR, '/\\') . '/lisun-chat-traces';
        return rtrim(sys_get_temp_dir(), '/\\') . '/lisun-chat-traces';
    }

    public static function begin($entry = 'chat') {
        if (self::$current !== null) return self::$current['turn_id'];
        if (!self::enabled()) return null;
        $now = microtime(true);
        self::$current = [
            'v' => 1,
            'turn_id' => self::uuid(),
            'entry' => (string) $entry,
            'started_at' => gmdate('c', (int) $now),
            't0' => $now,
            'context' => [],
            'events' => [],
        ];
        return self::$current['turn_id'];
    }

    public static function current_id() {
        return self::$current['turn_id'] ?? null;
    }

    public static function context(array $ctx) {
        if (self::$current === null) return;
        foreach ($ctx as $k => $v) {
            if (is_string($k) && (is_scalar($v) || $v === null)) self::$current['context'][$k] = $v;
        }
    }

    private static function at_ms() {
        if (self::$current === null) return 0;
        return max(0, (int) round((microtime(true) - self::$current['t0']) * 1000));
    }

    public static function event($type, array $data = []) {
        if (self::$current === null) return;
        $data['type'] = (string) $type;
        $data['t'] = self::at_ms();
        self::$current['events'][] = $data;
    }

    private static function scrub_string($s) {
        $s = trim((string) $s);
        $s = preg_replace('/\bPILS[A-Z0-9-]{3,30}\b/i', '[PI]', $s);
        $s = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $s);
        $s = preg_replace('/(?<!\d)(?:\+?\d[\d\s().-]{6,}\d)(?!\d)/', '[phone]', $s);
        if (mb_strlen($s) > 120) $s = mb_substr($s, 0, 120) . '...';
        return $s;
    }

    private static function scrub($value, $depth = 0) {
        if ($depth > 2) return '[nested]';
        if (is_array($value)) {
            $out = []; $i = 0;
            foreach ($value as $k => $v) {
                if ($i++ >= 8) { $out['...'] = '[more]'; break; }
                $key = is_string($k) ? $k : (string) $k;
                if (preg_match('/^(email|phone|telephone|mobile|whatsapp|password|token|secret|api[_-]?key|pi_number)$/i', $key)) {
                    $out[$key] = '[redacted]';
                    continue;
                }
                $out[$key] = self::scrub($v, $depth + 1);
            }
            return $out;
        }
        if (is_string($value)) return self::scrub_string($value);
        if (is_bool($value) || is_int($value) || is_float($value) || $value === null) return $value;
        return '[' . gettype($value) . ']';
    }

    private static function result_facts(array $result) {
        $counts = [];
        foreach ($result as $k => $v) {
            if (is_array($v)) {
                $keys = array_keys($v);
                $is_list = $keys === range(0, count($keys) - 1);
                if ($is_list && count($v) > 0 && count($counts) < 8) $counts[(string) $k] = count($v);
            }
        }
        $facts = ['ok' => !empty($result['ok']), 'keys' => array_slice(array_keys($result), 0, 20), 'counts' => $counts];
        if (isset($result['error']) && is_scalar($result['error'])) $facts['error'] = self::scrub_string((string) $result['error']);
        return $facts;
    }

    /** Add one executed tool call (arguments are summarised/scrubbed, results only as facts). */
    public static function tool($flow, $step, $name, array $args, array $result, $ms) {
        if (self::$current === null) return;
        self::event('tool_call', [
            'flow' => (string) $flow,
            'step' => (int) $step,
            'name' => self::scrub_string((string) $name),
            'args' => self::scrub($args),
            'ok' => !empty($result['ok']),
            'ms' => max(0, (int) $ms),
            'result' => self::result_facts($result),
        ]);
    }

    public static function guard($flow, $step, $rejected, $reason = '') {
        if (self::$current === null) return;
        self::event('guard', [
            'flow' => (string) $flow,
            'step' => (int) $step,
            'rejected' => (bool) $rejected,
            'reason' => (string) $reason,
        ]);
    }

    private static function response_facts($result) {
        $data = $result; $status = null;
        if (is_object($result)) {
            if (method_exists($result, 'get_status')) $status = $result->get_status();
            if (method_exists($result, 'get_data')) $data = $result->get_data();
        }
        $facts = ['http_status' => $status];
        if (is_array($data)) {
            if (isset($data['source'])) $facts['source'] = (string) $data['source'];
            if (isset($data['sources']) && is_array($data['sources'])) $facts['sources_count'] = count($data['sources']);
            if (!empty($data['messages']) && is_array($data['messages'])) $facts['messages_count'] = count($data['messages']);
            if (isset($data['response'])) $facts['response_chars'] = mb_strlen((string) $data['response']);
        }
        return $facts;
    }

    public static function outcome($result) {
        if (self::$current === null) return;
        self::$current['outcome'] = self::response_facts($result);
    }

    public static function error(Throwable $e) {
        if (self::$current === null) return;
        self::$current['outcome'] = [
            'status' => 'exception',
            'error_class' => get_class($e),
            'file' => basename($e->getFile()) . ':' . $e->getLine(),
        ];
    }

    private static function ensure_dir($dir) {
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $index = $dir . '/index.php';
        if (!is_file($index)) @file_put_contents($index, "<?php // Silence is golden.\n");
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    }

    private static function append($json) {
        $dir = self::dir();
        self::ensure_dir($dir);
        $file = $dir . '/trace-' . gmdate('Ymd') . '.php';
        $prefix = "<?php exit; ?>\n";
        return @file_put_contents($file, (is_file($file) && filesize($file) > 0 ? '' : $prefix) . $json . "\n", FILE_APPEND | LOCK_EX) !== false;
    }

    private static function cleanup() {
        $files = glob(self::dir() . '/trace-*.php');
        if (!is_array($files)) return;
        $cutoff = time() - self::RETENTION_DAYS * 86400;
        foreach ($files as $f) if (@filemtime($f) < $cutoff) @unlink($f);
    }

    /** Finish and persist the current turn. Safe to call in any finally. */
    public static function finish() {
        if (self::$current === null) return null;
        $rec = self::$current;
        self::$current = null;
        $now = microtime(true);
        $rec['duration_ms'] = max(0, (int) round(($now - $rec['t0']) * 1000));
        $rec['ended_at'] = gmdate('c', (int) $now);
        unset($rec['t0']);
        if (empty($rec['outcome']) || !is_array($rec['outcome'])) $rec['outcome'] = [];
        if (empty($rec['outcome']['http_status']) && empty($rec['outcome']['status'])) $rec['outcome']['status'] = 'no_response';
        $json = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            try { self::append($json); self::cleanup(); } catch (Throwable $ignored) {}
        }
        if (function_exists('do_action')) do_action('lisun_chat_trace', $rec);
        return $rec['turn_id'];
    }

    /** Read recent records (oldest first). Used by local probes/admin tooling. */
    public static function recent($limit = 20, $date = null) {
        $limit = max(1, (int) $limit);
        $pattern = $date ? self::dir() . '/trace-' . preg_replace('/\D/', '', (string) $date) . '.php' : self::dir() . '/trace-*.php';
        $files = glob($pattern) ?: [];
        rsort($files);
        $records = [];
        foreach ($files as $f) {
            $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                if (strpos($lines[$i], '<?php') === 0) continue;
                $r = json_decode($lines[$i], true);
                if (is_array($r)) $records[] = $r;
                if (count($records) >= $limit) break 2;
            }
        }
        return array_reverse($records);
    }
}
