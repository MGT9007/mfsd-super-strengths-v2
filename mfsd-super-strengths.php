<?php
/**
 * Plugin Name: MFSD Super Strengths Cards
 * Description: Family card game — Extended (Phase A+B), Family Short (Phase A), or Memory mode.
 * Version: 6.1.0
 * Author: MisterT9007
 * Requires Plugins: mfsd-content
 */

if (!defined('ABSPATH')) exit;

define('MFSD_SS_VERSION', '6.1.0');
define('MFSD_SS_PATH',    plugin_dir_path(__FILE__));
define('MFSD_SS_URL',     plugin_dir_url(__FILE__));

require_once MFSD_SS_PATH . 'includes/mfsd-shared-helpers.php';    // 6.0.0: copied unchanged from the Week 2 plugins
require_once MFSD_SS_PATH . 'includes/class-ss-content.php';        // 6.0.0 (#19): pure rules
require_once MFSD_SS_PATH . 'includes/class-ss-safeguarding.php';   // 6.0.0 (#19): safeguarding + Steve calls
require_once MFSD_SS_PATH . 'includes/class-ss-commitment.php';     // 6.0.0 (#19): the commitment card
require_once MFSD_SS_PATH . 'includes/class-ss-db.php';
require_once MFSD_SS_PATH . 'includes/class-ss-validator.php';
require_once MFSD_SS_PATH . 'includes/class-ss-game.php';
require_once MFSD_SS_PATH . 'includes/class-ss-memory.php';
require_once MFSD_SS_PATH . 'includes/class-ss-api.php';
require_once MFSD_SS_PATH . 'includes/class-ss-summary.php';
require_once MFSD_SS_PATH . 'includes/class-ss-badges.php';
require_once MFSD_SS_PATH . 'includes/class-ss-demo.php';

final class MFSD_Super_Strengths {

    public static function instance() {
        static $i = null;
        return $i ?: $i = new self();
    }

    private function __construct() {
        register_activation_hook(__FILE__, ['MFSD_SS_DB', 'install']);
        register_activation_hook(__FILE__, [$this, 'activate']);
        add_action('plugins_loaded', [__CLASS__, 'maybe_upgrade_db']);
        add_action('init',          [$this, 'register_assets']);
        add_shortcode('mfsd_super_strengths', [$this, 'shortcode']);
        add_action('rest_api_init', ['MFSD_SS_API', 'register_routes']);
        add_action('admin_menu',    [$this, 'admin_menu']);

        add_filter('stevegpt_plugin_integration_slots', [$this, 'register_stevegpt_slots']);
        add_action('mfsd_ss_turn_timeout_check',       ['MFSD_SS_Memory', 'run_turn_timeout_check']);
        add_action('mfsd_ss_generate_demo_summary',    ['MFSD_SS_Demo',   'generate_demo_ai_summary'], 10, 2);
        if (!wp_next_scheduled('mfsd_ss_turn_timeout_check')) {
            wp_schedule_event(time(), 'hourly', 'mfsd_ss_turn_timeout_check');
        }

        // 6.0.0 (#19): safeguarding source, parent summary refresh on a new flag, commitment card source
        add_filter('mfsd_safeguarding_sources', function ($s) { $s[MFSD_SS_SG::TASK] = 'Super Strengths'; return $s; });
        add_action('mfsd_concern_flag_raised', [$this, 'on_flag_raised'], 10, 3);
        add_filter('mfsd_commitment_sources', ['MFSD_SS_Commitment', 'register_source']);
    }

    /** A new flag on this task (or on its commitment card) means the cached parent summaries must be rewritten. */
    public function on_flag_raised($flag_id, $user_id, $source_task) {
        if ($source_task === 'commitments') {
            // Review minor: only a flag on THIS task's card (Commitments files it under the card id).
            $flag = class_exists('MFSD_SG_Flags') ? MFSD_SG_Flags::get_one((int) $flag_id) : null;
            if (!$flag || !MFSD_SS_SG::owns_card((int) $user_id, (string) ($flag['source_ref'] ?? ''))) return;
        } elseif ($source_task !== MFSD_SS_SG::TASK) {
            return;
        }
        MFSD_SS_SG::clear_parent_summaries((int) $user_id);
    }

    public function activate() {
        // Deregister snap cron replaced by memory-game cron
        wp_clear_scheduled_hook('mfsd_ss_timeout_check');
    }

    public static function maybe_upgrade_db() {
        $installed = get_option('mfsd_ss_db_version', '0');
        if (version_compare($installed, MFSD_SS_VERSION, '<')) {
            MFSD_SS_DB::install();
            update_option('mfsd_ss_db_version', MFSD_SS_VERSION);
        }
    }

    public function register_assets() {
        wp_register_style('mfsd-ss-css', MFSD_SS_URL . 'assets/mfsd-super-strengths.css', [], MFSD_SS_VERSION);
        wp_register_script('mfsd-ss-js',  MFSD_SS_URL . 'assets/mfsd-super-strengths.js',  [], MFSD_SS_VERSION, true);
    }

    public function shortcode() {
        if (!is_user_logged_in()) {
            return '<p class="ss-error">Please log in to play Super Strengths Cards.</p>';
        }
        // 6.0.0 (#19): safeguarding is required. Without it the child's own words can't be checked, so the task is closed.
        if (!MFSD_SS_SG::available()) {
            return '<p style="text-align:center;padding:40px;color:#555;">' . esc_html(MFSD_SS_SG::UNAVAILABLE_MSG) . '</p>';
        }

        // ── Ordering gate — students only ──────────────────────────────────
        if (function_exists('mfsd_get_task_status') && get_option('mfsd_ss_course_management', 1)) {
            $student_id  = get_current_user_id();
            $viewer_role = get_user_meta($student_id, 'mfsd_role', true) ?: '';

            // Only gate students — parents/teachers/admins always pass through.
            // 6.1.0: the WordPress 'student' role counts (spec #27 3.3); the
            // mfsd_role meta is not written by any MFSD code, so it can't be relied on.
            $viewer      = get_userdata($student_id);
            $is_student  = ($viewer && in_array('student', (array) $viewer->roles, true)) || $viewer_role === 'student';
            if ($is_student) {
                $status = mfsd_get_task_status($student_id, 'super_strengths');

                if ($status === 'locked') {
                    if (function_exists('mfsd_ordering_locked_message')) {
                        return mfsd_ordering_locked_message('super_strengths');
                    }
                    return '<p style="text-align:center;padding:40px;color:#555;">This activity is not available yet. Please complete the previous activity first.</p>';
                }

                if ($status === 'available') {
                    mfsd_set_task_status($student_id, 'super_strengths', 'in_progress');
                }
            }
        }
        // ── End ordering gate ──────────────────────────────────────────────

        wp_enqueue_style('mfsd-ss-css');
        wp_enqueue_script('mfsd-ss-js');

        $user_id   = get_current_user_id();
        $user      = get_userdata($user_id);
        $age       = MFSD_SS_SG::age($user_id); // 6.0.0: from the Content service

        $ft_enabled = false;
        if ($age >= 13 && $age <= 14 && get_option('mfsd_ss_free_text_13_14') === '1') $ft_enabled = true;
        elseif ($age >= 11 && $age <= 12 && get_option('mfsd_ss_free_text_11_12') === '1') $ft_enabled = true;

        $steve_avatar_url = '';
        if (class_exists('SteveGPT_Chatbot')) {
            $avatar_sources = array_filter([
                get_option('mfsd_stevegpt_map_ss_welcome_chat', ''),
                get_option('mfsd_stevegpt_map_ss_demo_chat', ''),
                get_option('mfsd_stevegpt_map_ss_welcome_intro', ''),
            ]);
            foreach ($avatar_sources as $chatbot_id) {
                try {
                    $chatbot_app = SteveGPT_Chatbot::get($chatbot_id)->get_config()['appearance'] ?? [];
                    $url = $chatbot_app['avatar_image'] ?? '';
                    if ($url) { $steve_avatar_url = $url; break; }
                } catch (\Exception $e) {}
            }
        }

        // Build welcome chat context — game-specific info only.
        // Name and age come from SteveGPT's own student context (content_aware), sourced
        // from DOB meta. We must NOT duplicate those fields here or we risk sending a
        // stale/zero mfsd_age value that conflicts with the student context age.
        $demo_enabled  = get_option('mfsd_ss_demo_mode_enabled', '0') === '1';
        $game_mode_str = $demo_enabled ? 'demo' : get_option('mfsd_ss_mode', 'full');
        $ctx_parts     = [
            "The student is currently playing the Super Strengths card game.",
            "Game mode: {$game_mode_str}.",
        ];
        if ($demo_enabled) {
            $demo_secs   = (int) get_option('mfsd_ss_demo_time_limit_mins', 3) * 60;
            $ctx_parts[] = "Demo time limit: {$demo_secs} seconds. Board: 20 tiles (5 student picks + 5 Steve picks, each duplicated into pairs).";
        }
        $welcome_chat_context = implode(' ', $ctx_parts);

        wp_localize_script('mfsd-ss-js', 'MFSD_SS_CFG', [
            'restUrl'              => rest_url('mfsd-ss/v1/'),
            'nonce'                => wp_create_nonce('wp_rest'),
            'userId'               => $user_id,
            'displayName'          => $user->display_name,
            'playerAge'            => $age,
            'ftEnabled'            => $ft_enabled,
            'ftMax'                => (int) get_option('mfsd_ss_free_text_max', 2),
            'ftMinLen'             => (int) get_option('mfsd_ss_free_text_min_len', 3),
            'ftMaxLen'             => (int) get_option('mfsd_ss_free_text_max_len', 40),
            'cardsPerTarget'       => MFSD_SS_DB::CARDS_PER_TARGET,
            'gameMode'             => get_option('mfsd_ss_mode', 'full'),
            // Snap config — passed to JS for display (timer used for client-side countdown)
            'snapMode'             => get_option('mfsd_ss_snap_mode', 'quick_draw'),
            'snapTimer'            => (int) get_option('mfsd_ss_snap_timer', 3),
            'snapQuickDrawTarget'  => (int) get_option('mfsd_ss_snap_quick_draw_target', 5),
            'isMobileHint'         => wp_is_mobile(),
            'badgesUrl'            => home_url('/badges/'),
            'portalUrl'            => home_url('/about/parent-portal-home/'),
            'courseId'             => 1,
            // Memory game (v5) config
            'memoryMode'           => get_option('mfsd_ss_memory_mode', 'first_to_x'),
            'targetMatches'        => (int) get_option('mfsd_ss_memory_target_matches', 5),
            'timeLimitMins'        => (int) get_option('mfsd_ss_memory_time_limit', 5),
            'turnTimeoutMins'      => (int) get_option('mfsd_ss_turn_timeout_mins', 5),
            'demoModeEnabled'      => get_option('mfsd_ss_demo_mode_enabled', '0') === '1',
            'demoTimeLimitMins'    => (int) get_option('mfsd_ss_demo_time_limit_mins', 3),
            'welcomeIntroChatbotId'       => get_option('mfsd_stevegpt_map_ss_welcome_intro', ''),
            'welcomeChatChatbotId'        => get_option('mfsd_stevegpt_map_ss_welcome_chat', ''),
            'studentSummaryChatbotId'     => get_option('mfsd_stevegpt_map_ss_student_summary_chat', ''),
            'parentSummaryChatbotId'      => get_option('mfsd_stevegpt_map_ss_parent_summary_chat', ''),
            'demoChatbotId'               => get_option('mfsd_stevegpt_map_ss_demo_chat', ''),
            'steveAvatarUrl'              => $steve_avatar_url,
            'studentAvatarUrl'            => function_exists('mfsd_get_user_avatar_url') ? mfsd_get_user_avatar_url($user_id) : (get_avatar_url($user_id, ['size' => 80]) ?: ''),
            'welcomeChatContext'          => $welcome_chat_context,
            'commitMax'                   => MFSD_SS_Content::MAX_SENTENCE, // 6.0.0 (#19)
        ]);

        return '<div id="mfsd-ss-root"></div>';
    }

    public function admin_menu() {
        add_menu_page(
            'Super Strengths Cards', 'Super Strengths', 'manage_options',
            'mfsd-super-strengths', [$this, 'admin_page'],
            'dashicons-awards', 28
        );
    }

    public function admin_page() {
        require_once MFSD_SS_PATH . 'admin/admin-page.php';
    }

    public function register_stevegpt_slots(array $slots): array {
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Welcome intro',
            'option' => 'mfsd_stevegpt_map_ss_welcome_intro',
            'tokens' => ['student_name', 'student_age', 'end_condition'],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Welcome chat',
            'option' => 'mfsd_stevegpt_map_ss_welcome_chat',
            'tokens' => [],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Game strengths summary',
            'option' => 'mfsd_stevegpt_map_ss_game_summary',
            'tokens' => ['student_name', 'strengths_list'],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Student summary',
            'option' => 'mfsd_stevegpt_map_ss_student_summary',
            'tokens' => ['student_name', 'student_age', 'student_self_strengths', 'family_voted_strengths', 'student_sees_parent_strengths', 'lens_context', 'word_assoc_context'],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Parent summary',
            'option' => 'mfsd_stevegpt_map_ss_parent_summary',
            'audience' => 'parent',
            'tokens' => ['parent_name', 'student_name', 'student_age', 'student_self_strengths', 'family_voted_strengths', 'student_sees_parent_strengths', 'word_assoc_context'],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Student summary chat',
            'option' => 'mfsd_stevegpt_map_ss_student_summary_chat',
            'tokens' => [],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Parent summary chat',
            'option' => 'mfsd_stevegpt_map_ss_parent_summary_chat',
            'audience' => 'parent',
            'tokens' => [],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Demo picker',
            'option' => 'mfsd_stevegpt_map_ss_demo_picker',
            'tokens' => ['student_name', 'student_age', 'student_self_strengths', 'strengths_library', 'lens_agreements', 'lens_differences_count', 'lens_differences', 'lens_summary', 'word_assoc_top'],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Demo summary',
            'option' => 'mfsd_stevegpt_map_ss_demo_summary',
            'tokens' => ['student_name', 'student_age', 'student_self_strengths', 'pick_1_text', 'pick_1_source', 'pick_1_rationale', 'pick_2_text', 'pick_2_source', 'pick_2_rationale', 'pick_3_text', 'pick_3_source', 'pick_3_rationale', 'pick_4_text', 'pick_4_source', 'pick_4_rationale', 'pick_5_text', 'pick_5_source', 'pick_5_rationale', 'shared_strengths', 'hidden_strengths', 'pairs_matched', 'total_pairs'],
        ];
        $slots[] = [
            'plugin'    => 'Super Strengths',
            'task_slug' => MFSD_SS_SG::TASK,
            'role'   => 'Demo chat',
            'option' => 'mfsd_stevegpt_map_ss_demo_chat',
            'tokens' => [],
        ];
        return $slots;
    }
}

MFSD_Super_Strengths::instance();

/* 6.0.0 (#19): Steve's prompts read the other Week 1 tasks through the Content service. A warning only (as 24l). */
add_action('admin_notices', function () {
    if (function_exists('mfsd_content_result') || !current_user_can('activate_plugins')) return;
    echo '<div class="notice notice-error"><p><strong>Super Strengths needs MFSD Content 1.2.0 or later, active.</strong> '
        . 'Until then Steve\'s prompts get no Solution Lens or Word Association results and use the stored age.</p></div>';
});

/**
 * 5.7.0: a child's Super Strengths results, for other tasks and SteveGPT Content aware.
 *
 * Only once determined: the student's most recent COMPLETED game (family or demo). Returns null before that.
 * Family picks are only cards that passed moderation (flagged = 0, approved = 1). Display names are not returned:
 * family picks carry the picker's role only (data minimisation).
 *
 * @return array|null {
 *   mode: 'family'|'demo', completed_at: string|null,
 *   own: string[]                                  the 5 strengths the child chose for themselves,
 *   family: array<int, array{role: string, strengths: string[]}>  each family member's picks about the child (empty in demo),
 *   family_counts: array<string,int>               each family-picked strength => how many family members picked it,
 *   shared: string[]                               strengths both the child and at least one family member chose
 * }
 */
if (!function_exists('mfsd_ss_lower')) {
    function mfsd_ss_lower(string $t): string {
        return function_exists('mb_strtolower') ? mb_strtolower($t) : strtolower($t);
    }
}
if (!function_exists('mfsd_get_super_strengths')) {
    function mfsd_get_super_strengths(int $user_id): ?array {
        global $wpdb;
        if ($user_id <= 0 || !class_exists('MFSD_SS_DB')) return null;

        $smg  = $wpdb->prefix . MFSD_SS_DB::TBL_SM_GAMES;
        $smp  = $wpdb->prefix . MFSD_SS_DB::TBL_SM_PLAYERS;
        $smss = $wpdb->prefix . MFSD_SS_DB::TBL_SM_SELF_STRENGTHS;
        $smc  = $wpdb->prefix . MFSD_SS_DB::TBL_SM_CARDS;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $smg)) !== $smg) return null;

        $game = $wpdb->get_row($wpdb->prepare(
            "SELECT id, game_type, completed_at FROM $smg
             WHERE student_user_id = %d AND status = 'complete'
             ORDER BY COALESCE(completed_at, created_at) DESC, id DESC LIMIT 1",
            $user_id
        ), ARRAY_A);
        if (!$game) return null;
        $gid = (int) $game['id'];

        $players = $wpdb->get_results($wpdb->prepare(
            "SELECT id, user_id, role FROM $smp WHERE game_id = %d ORDER BY turn_order ASC, id ASC", $gid
        ), ARRAY_A) ?: array();
        $student_pid = 0;
        foreach ($players as $p) {
            if ($p['role'] === 'student' && (int) $p['user_id'] === $user_id) { $student_pid = (int) $p['id']; break; }
        }
        if (!$student_pid) return null;

        // 6.0.0 (#19): anything withheld by safeguarding (unreleased moderation) is never shared with another task.
        $held = class_exists('MFSD_SS_SG') ? MFSD_SS_SG::withheld_texts($user_id) : array();
        $own = MFSD_SS_Content::without(array_values(array_unique(array_filter(array_map('trim', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT strength_text FROM $smss WHERE game_id = %d AND player_id = %d ORDER BY id ASC", $gid, $student_pid
        ))), 'strlen'))), $held);

        $family = array();
        $counts = array();
        if ($game['game_type'] !== 'demo') {
            $roles = array('parent' => 'Parent', 'carer' => 'Carer', 'sibling' => 'Sibling', 'other' => 'Family member');
            foreach ($players as $p) {
                $pid = (int) $p['id'];
                if ($pid === $student_pid) continue;
                $picks = MFSD_SS_Content::without(array_values(array_unique(array_filter(array_map('trim', (array) $wpdb->get_col($wpdb->prepare(
                    "SELECT strength_text FROM $smc
                     WHERE game_id = %d AND author_player_id = %d AND target_player_id = %d AND flagged = 0 AND approved = 1
                     ORDER BY id ASC",
                    $gid, $pid, $student_pid
                ))), 'strlen'))), $held);
                if (!$picks) continue;
                $family[] = array('role' => $roles[$p['role']] ?? 'Family member', 'strengths' => $picks);
                foreach ($picks as $t) {
                    $k = mfsd_ss_lower($t);
                    if (!isset($counts[$k])) $counts[$k] = array('text' => $t, 'n' => 0);
                    $counts[$k]['n']++;
                }
            }
        }

        $family_counts = array();
        foreach ($counts as $c) $family_counts[$c['text']] = $c['n'];
        arsort($family_counts);

        $shared = array();
        foreach ($own as $t) if (isset($counts[mfsd_ss_lower($t)])) $shared[] = $t;

        return array(
            'mode'          => $game['game_type'] === 'demo' ? 'demo' : 'family',
            'completed_at'  => $game['completed_at'],
            'own'           => $own,
            'family'        => $family,
            'family_counts' => $family_counts,
            'shared'        => $shared,
        );
    }
}
