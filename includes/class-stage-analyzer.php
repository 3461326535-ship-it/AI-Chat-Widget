<?php
/**
 * Three-Stage Conversation State Machine + Follow-up Quota
 *
 * Prevents the AI from asking too many questions (过度追问，喋喋不休).
 * Core rule: stage 1→2→3 sequential, max 1 proactive question per stage,
 * if core info (EUT + parameters/standards) reaches threshold → STOP asking, recommend directly.
 *
 * Stage 1: Technical Lock — determine product model (EUT, parameters, standards)
 * Stage 2: Business Info — quote specifics (budget, self-use/resale, country/region)
 * Stage 3: Details/Options — fine-tune after model (size, single LED, voltage, misc)
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Stage_Analyzer {

    /**
     * Detection patterns for each information category.
     *
     * Each key maps to a regex tested against the combined text of
     * user messages in conversation history + profile fields.
     */
    const STAGE_PATTERNS = [
        // Stage 1 — Technical Lock
        'EUT' => [
            '/\b(luminaire|LED|ballast|driver|lamp|module|panel|street\s*light|flood\s*light|downlight|bulb|tube|fixture|power\s*supply|inverter|adapter|charger|battery|transformer|capacitor|resistor|surge\s*(?:protector|protective\s*device)|SPD|switch|socket|plug|connector|cable|wire|motor|generator|appliance|household|industrial|lighting)\b/i',
            // A named test instrument is also a concrete product interest: do not
            // ask the generic product question again for non-lighting enquiries.
            '/\b(?:automotive\s+electronics|electronic\s+components?|BCI\s+test\s+system|UV[\s-]*[ABC]?\s+meters?|(?:temperature\s+humidity\s+)?test\s+chambers?|spectroradiometers?|photovoltaic\s+(?:panels?|modules?))\b/i',
        ],
        'parameters' => [
            '/\b\d+[\s-]*(?:V|volt|voltage|A|amp|ampere|W|watt|kW|kilo\s*watt|Hz|hertz|kHz|MHz|lumen|lx|lux|cd|candela|K|kelvin|[°º]C|mm|cm|m\b)/i',
            '/\b(voltage|current|power|frequency|temperature|wattage|luminous\s*flux|flux|illuminance|intensity|brightness|color\s*temperature|CCT|CRI|power\s*factor|THD|efficiency|watt|volt|amp|ohm|resistance|capacitance|inductance)\b/i',
        ],
        'standards' => [
            '/\b(IEC|UL|EN|GB|BS|ISO|IEEE|ANSI|DIN|JIS|CISPR|AS|NZS|SASO|SABS|GOST|NOM|IRAM|ABNT)\s*\d[\w.\/-]*\b/i',
            '/\b(standard|compliance|certification|safety\s*test|EMC\s*test|performance\s*test)\b/i',
        ],

        // Stage 2 — Business Info
        'budget' => [
            '/\b(budget|price\s*range|cost|approximately|around|about|roughly|less\s*than|more\s*than|between|up\s*to)\s*\$?\d[\d,kK.]*\s*(?:USD|EUR|RMB|CNY|dollars?|yuan)?\b/i',
            '/\b\$?\d[\d,kK.]+\s*(?:USD|EUR|RMB|CNY|dollars?|yuan|budget)\b/i',
            '/\b(budget|cost\s*range|price\s*range|how\s*much|what\s*(?:is|are)\s*(?:the|your)\s*price|inexpensive|economy|premium|high[\s-]*end)\b/i',
        ],
        'usage_type' => [
            '/\b(?:for|own)\s*(?:my|our|personal|own)\s*(?:use|lab|laboratory|factory|company|business|testing|production)\b/i',
            '/\b(resell|resale|distributor|dealer|agent|wholesale|retail|end[\s-]*user|OEM|private\s*label|brand)\b/i',
            '/\b(?:we|I)\s*(?:are|am)\s*(?:a|an)\s*(?:manufacturer|factory|lab|laboratory|testing\s*(?:lab|house|center|facility)|distributor|importer|trader|agent)\b/i',
        ],
        'country' => [
            '/\b(?:country|region|located|based|from)[\s:]+([A-Z][a-z]+(?:\s[A-Z][a-z]+){0,3})/i',
            '/\b(?:I|we)(?:\'m|\s+am|\s+are)\s+(?:in|from)\s+([A-Z][a-z]+(?:\s[A-Z][a-z]+){0,3})/i',
            // Bare two-letter tokens (UL, CE, UV, AI, OK) are not country
            // evidence. Profile countries are explicitly labelled by the builder.
        ],

        // Stage 3 — Details / Options
        'product_size' => [
            '/\b(\d+[\s-]*(?:mm|cm|m|inch|inches|ft|feet|meter|centimeter|millimeter))\s*(?:x|\*|by|×)\s*(\d+[\s-]*(?:mm|cm|m|inch|inches|ft|feet))\b/i',
            '/\b(?:product|item|sample|DUT|EUT)\s*(?:size|dimension|diameter|length|width|height|weight|maximum|max|up\s*to)\b/i',
            '/\b(?:how\s*(?:big|large|small|heavy)|what\s*(?:size|dimension)|maximum\s*(?:size|dimension|diameter))\b/i',
        ],
        'single_led' => [
            '/\b(single\s*LED|individual\s*LED|one\s*LED|each\s*LED|per\s*LED|LED\s*chip|LED\s*package|LED\s*die|LED\s*component|single\s*chip|single\s*emitter)\b/i',
            '/\b(?:test|measure|evaluate)\s*(?:single|individual|each|one|per)\s*(?:LED|chip|emitter|diode)\b/i',
        ],
        'voltage_detail' => [
            '/\b(?:input|output|operating|working|rated|nominal|test)\s*(?:voltage|current|power)\b/i',
            '/\b(?:AC|DC|single[\s-]*phase|three[\s-]*phase|1[\s-]*phase|3[\s-]*phase)\b/i',
            '/\b\d{2,4}\s*V\s*(?:AC|DC|50Hz|60Hz)\b/i',
        ],
        'other_details' => [
            '/\b(accessory|accessories|fixture|fixtures|holder|mount|mounting|clamp|adapter|connector|cable|software|calibration|certificate|training|installation|warranty)\b/i',
        ],
    ];

    /**
     * Stage descriptions for prompt generation.
     */
    const STAGE_LABELS = [
        1 => 'Technical Discovery',
        2 => 'Business Context',
        3 => 'Configuration Details',
    ];

    const STAGE_PURPOSES = [
        1 => 'Determine the right product model for their testing needs',
        2 => 'Understand their business context for proper quotation',
        3 => 'Fine-tune accessories and configuration',
    ];

    /**
     * Analyze conversation to determine current stage and whether quota is exhausted.
     *
     * Uses a pending-queue model: when the user partially answers a stage's
     * questions, remaining items are queued and asked in subsequent rounds
     * without jumping topics or locking prematurely.
     *
     * @param array $profile  Customer profile (camelCase keys)
     * @param array $history  Recent chat messages [['role'=>'user'|'assistant','content'=>'...'], ...]
     * @return array {
     *   stage: int (1-4),
     *   locked: bool,
     *   questions_asked: int,
     *   core_count: int,
     *   collected: string[],
     *   pending: string[],         // items still queued for this stage
     *   next_question: string,
     *   stage_purpose: string,
     * }
     */
    public static function analyze($profile, $history) {
        $max_questions    = (int) get_option('lisun_online_stage_max_questions', 1);
        $core_threshold   = (int) get_option('lisun_online_stage_core_threshold', 2);

        // Read current stage state from profile
        $current_stage    = (int) ($profile['conversationStage'] ?? 0);
        $questions_asked  = (int) ($profile['stageQuestionsAsked'] ?? 0);
        $pending_raw      = $profile['stagePendingQuestions'] ?? '';
        $pending          = [];

        // Decode pending queue (JSON array of item keys, e.g. ["parameters","standards"])
        if (is_string($pending_raw) && !empty($pending_raw)) {
            $decoded = json_decode($pending_raw, true);
            if (is_array($decoded)) $pending = $decoded;
        } elseif (is_array($pending_raw)) {
            $pending = $pending_raw;
        }

        // If never started, begin at stage 1
        if ($current_stage < 1) {
            $current_stage = 1;
            $questions_asked = 0;
            $pending = [];
        }

        // If already completed (stage 4), stay completed
        if ($current_stage >= 4) {
            return [
                'stage'           => 4,
                'locked'          => true,
                'questions_asked' => $questions_asked,
                'core_count'      => 3,
                'collected'       => ['EUT', 'parameters', 'standards', 'budget', 'usage_type', 'country'],
                'pending'         => [],
                'next_question'   => '',
                'stage_purpose'   => 'Wrap up and collect contact info',
            ];
        }

        // Build combined text from user messages for pattern detection
        $combined_text = self::build_combined_text($history, $profile);

        // Detect what info has been collected
        $collected = self::detect_collected($combined_text, $current_stage);

        // Count core info (Stage 1 items: EUT, parameters, standards)
        $core_items = array_intersect($collected, ['EUT', 'parameters', 'standards']);
        $core_count = count($core_items);

        // ── Decision Logic (priority order) ──

        // Rule 1: Core info threshold met → STOP asking, recommend directly
        if ($core_count >= $core_threshold && $current_stage === 1) {
            return [
                'stage'           => $current_stage,
                'locked'          => true,
                'questions_asked' => $questions_asked,
                'core_count'      => $core_count,
                'collected'       => $collected,
                'pending'         => [],
                'next_question'   => '',
                'stage_purpose'   => 'Core requirements identified — recommend product directly',
            ];
        }

        // Determine which items are still missing for the current stage
        $stage_items = self::get_stage_items($current_stage);
        $missing = array_diff($stage_items, $collected);

        // The per-stage question quota applies even when a pending queue exists.
        // Previously pending items were processed first, bypassing max_questions
        // and allowing the bot to keep asking after the intended limit.
        if ($questions_asked >= $max_questions && !empty($missing)) {
            return [
                'stage'           => $current_stage,
                'locked'          => true,
                'questions_asked' => $questions_asked,
                'core_count'      => $core_count,
                'collected'       => $collected,
                'pending'         => [],
                'next_question'   => '',
                'stage_purpose'   => 'Question quota exhausted — recommend based on what is known',
            ];
        }

        // ── Pending Queue processing ──
        // Remove items the user just answered from the pending queue
        if (!empty($pending)) {
            $pending = array_values(array_diff($pending, $collected));
        }

        // If we have pending items from a previous round, prioritize them
        if (!empty($pending)) {
            $next_pending = reset($pending);
            // Remove from queue (will be re-added with remaining if partial answer)
            $pending = array_values(array_slice($pending, 1));
            return [
                'stage'           => $current_stage,
                'locked'          => false,
                'questions_asked' => $questions_asked,
                'core_count'      => $core_count,
                'collected'       => $collected,
                'pending'         => $pending,
                'next_question'   => self::pick_question_by_key($next_pending),
                'stage_purpose'   => self::STAGE_PURPOSES[$current_stage] ?? '',
            ];
        }

        // ── Stage progression ──

        // Rule 2: Current stage complete (all items collected) → advance to next stage
        if (empty($missing)) {
            $next_stage = $current_stage + 1;
            if ($next_stage > 3) {
                // All stages complete
                return [
                    'stage'           => 4,
                    'locked'          => true,
                    'questions_asked' => 0,
                    'core_count'      => $core_count,
                    'collected'       => $collected,
                    'pending'         => [],
                    'next_question'   => '',
                    'stage_purpose'   => 'All details collected — wrap up and collect contact info',
                ];
            }
            // Fresh stage — queue all items
            $next_items = self::get_stage_items($next_stage);
            $next_missing = array_diff($next_items, $collected);
            $first_q = reset($next_missing);
            $remaining = array_values(array_slice($next_missing, 1));
            return [
                'stage'           => $next_stage,
                'locked'          => false,
                'questions_asked' => 0,
                'core_count'      => $core_count,
                'collected'       => $collected,
                'pending'         => $remaining,
                'next_question'   => self::pick_question_by_key($first_q),
                'stage_purpose'   => self::STAGE_PURPOSES[$next_stage] ?? '',
            ];
        }

        // Rule 4: Can ask one question — queue the rest
        $first_missing = reset($missing);
        $remaining = array_values(array_slice($missing, 1));
        return [
            'stage'           => $current_stage,
            'locked'          => false,
            'questions_asked' => $questions_asked,
            'core_count'      => $core_count,
            'collected'       => $collected,
            'pending'         => $remaining,
            'next_question'   => self::pick_question_by_key($first_missing),
            'stage_purpose'   => self::STAGE_PURPOSES[$current_stage] ?? '',
        ];
    }

    /**
     * Build the stage-aware instruction string for the system prompt.
     *
     * Includes bubble-behavior splitting rules:
     * - Bubble 1: value/confirmation (recommend product, acknowledge answer)
     * - Bubble 2: exactly ONE question (never split a sentence across bubbles)
     * - Total under 80 characters when possible
     * - After sending, stay quiet — don't send follow-up messages
     *
     * @param array  $stage_result  Result from analyze()
     * @param string $consult_type  'pre_sale', 'after_sale', or ''
     * @return string Instruction block to append to system prompt
     */
    public static function build_stage_instruction($stage_result, $consult_type = '') {
        // Only apply stage control to pre-sale conversations
        if ($consult_type === 'after_sale') {
            return '';
        }

        $stage   = $stage_result['stage'];
        $locked  = $stage_result['locked'];
        $purpose = $stage_result['stage_purpose'];
        $next_q  = $stage_result['next_question'];
        $pending = $stage_result['pending'] ?? [];
        $collected = implode(', ', $stage_result['collected']);
        $pending_str = !empty($pending) ? implode(', ', $pending) : '';

        $bubble_rules = "REPLY FORMAT (critical):
- Use 1-3 concise sentences. Prioritize a useful answer over an arbitrary character count.
- If answering a question: give the answer/value first, then if needed ask your ONE question.
- NEVER split a sentence across multiple messages.
- After your reply, STOP. Do not send follow-up bubbles.\n";

        if ($locked && $stage >= 4) {
            // All stages complete — wrap up
            return "CONVERSATION STATE: All requirements collected ({$collected}).\n"
                . "STOP asking technical or business questions.\n"
                . "Recommend the most suitable product model(s) based on everything you know.\n"
                . "The pre-chat form already captured contact details. For a quotation, say the sales team will follow up using details on file; do not ask for them again.\n"
                . $bubble_rules
                . "Do NOT ask any more discovery questions.";
        }

        if ($locked) {
            // Quota exhausted or core info met — force recommendation
            $pending_note = $pending_str ? " Still need: {$pending_str} — ask ONLY if user volunteers info." : '';
            return "CONVERSATION STATE: Core requirements identified ({$collected}).\n"
                . "STOP repeating unanswered discovery questions.{$pending_note}\n"
                . "Recommend the best grounded option using a clearly labelled typical assumption for any missing detail, and invite a brief correction.\n"
                . "The pre-chat form already captured contact details. For a quotation, use those on file; do not request them again.\n"
                . $bubble_rules
                . "Do NOT repeat a discovery question the customer did not answer.";
        }

        // Can ask ONE question
        $label = self::STAGE_LABELS[$stage] ?? "Stage {$stage}";
        $pending_note = $pending_str ? " After they answer, still need: {$pending_str}." : '';
        // Do not append a full stop after a question that already ends with "?".
        $q_text = rtrim((string) $next_q);
        $q_text = preg_match('/[?.!]$/', $q_text) ? $q_text : $q_text . '.';
        return "CONVERSATION STATE: {$label} — {$purpose}.\n"
            . "Already collected: {$collected}.\n"
            . "Ask ONE question only: {$q_text}{$pending_note}\n"
            . "After they answer, move to the next item. Do NOT ask multiple questions.\n"
            . $bubble_rules;
    }

    /* ══════════════════════════════════════════════════════════════
       Internal Helpers
       ══════════════════════════════════════════════════════════════ */

    /**
     * Build combined searchable text from conversation history and profile.
     *
     * @param array $history
     * @param array $profile
     * @return string
     */
    private static function build_combined_text($history, $profile) {
        $parts = [];

        // User messages from history
        foreach ($history as $msg) {
            if (($msg['role'] ?? '') === 'user') {
                $parts[] = $msg['content'] ?? '';
            }
        }

        // Profile fields
        if (!empty($profile['productInterest'])) {
            $pi = is_array($profile['productInterest'])
                ? implode(' ', $profile['productInterest'])
                : $profile['productInterest'];
            $parts[] = $pi;
        }
        if (!empty($profile['country'])) {
            $parts[] = 'country: ' . $profile['country'];
        }
        if (!empty($profile['application'])) {
            $parts[] = $profile['application'];
        }

        // Only customer-provided information counts as collected. Assistant
        // suggestions or questions do not mean the customer confirmed a DUT,
        // parameter, standard or price (regression: repro_stage_detect).
        return implode("\n", $parts);
    }

    /**
     * Detect which information items have been collected.
     *
     * @param string $combined_text
     * @param int    $current_stage  Only check up to and including current stage items
     * @return string[] Array of detected item keys
     */
    private static function detect_collected($combined_text, $current_stage) {
        $collected = [];

        // Always check all stages (user might provide future-stage info proactively)
        foreach (self::STAGE_PATTERNS as $item => $patterns) {
            foreach ($patterns as $pattern) {
                if (@preg_match($pattern, $combined_text)) {
                    $collected[] = $item;
                    break;
                }
            }
        }

        return $collected;
    }

    /**
     * Get the list of information items for a given stage.
     *
     * @param int $stage
     * @return string[]
     */
    private static function get_stage_items($stage) {
        switch ($stage) {
            case 1: return ['EUT', 'parameters', 'standards'];
            case 2: return ['budget', 'usage_type', 'country'];
            case 3: return ['product_size', 'single_led', 'voltage_detail', 'other_details'];
            default: return [];
        }
    }

    /**
     * Pick the next question to ask based on stage and already-collected info.
     *
     * @param int      $stage
     * @param string[] $collected
     * @return string Human-readable question suggestion for the LLM
     */
    private static function pick_question($stage, $collected) {
        $items = self::get_stage_items($stage);
        $missing = array_diff($items, $collected);

        if (empty($missing)) {
            return 'wrap up and transition to collecting contact info';
        }

        return self::pick_question_by_key(reset($missing));
    }

    /**
     * Map an item key to its human-readable question.
     *
     * @param string|false $key
     * @return string
     */
    private static function pick_question_by_key($key) {
        if (empty($key)) {
            return 'wrap up and transition to collecting contact info';
        }

        $question_map = [
            'EUT'             => 'What product(s) do you need to test? (e.g., LED luminaires, drivers, ballasts, surge protectors)',
            'parameters'      => 'What are the key electrical or optical parameters? (e.g., voltage range, power, luminous flux)',
            'standards'       => 'Which testing standards do you follow? (e.g., IEC 60598, UL 1598, GB 7000)',
            'budget'          => 'What is your approximate budget range for this instrument?',
            'usage_type'      => 'Is this for your own lab use, or are you a distributor/reseller?',
            'country'         => 'Which country are you based in? (This helps us with shipping and local support)',
            'product_size'    => 'What is the maximum size of the products you need to test?',
            'single_led'      => 'Do you need to test individual LED components, or complete luminaires?',
            'voltage_detail'  => 'What input voltage do your products operate at? (AC/DC, voltage range)',
            'other_details'   => 'Any other special requirements or accessories needed?',
        ];

        return $question_map[$key] ?? 'Ask one relevant question about their testing needs';
    }
}
