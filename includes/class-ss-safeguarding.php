<?php
/**
 * Super Strengths 6.0.0 (#19) — safeguarding (mfsd-safeguarding) and Steve calls with a safeguarding context
 * (Safeguarding Prompt Layer §3, §7). The pure rules are in MFSD_SS_Content.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class MFSD_SS_SG {

    const TASK            = 'super_strengths';
    const UNAVAILABLE_MSG = "Steve's having a quick break. Your strengths are saved, so try again in a few minutes.";
    const WAITING_MSG     = "This card is waiting for a quick check from your teacher or admin. Your other cards are saved — please pick another strength for now.";

    public static function available(): bool {
        return function_exists( 'mfsd_safeguarding_check' );
    }

    /** True for a student account (the role Super Strengths gives the child is 'student'). */
    public static function is_student_user( int $uid ): bool {
        if ( $uid <= 0 ) return false;
        if ( get_user_meta( $uid, 'mfsd_role', true ) === 'student' ) return true;
        $u = get_userdata( $uid );
        return $u && in_array( 'student', (array) $u->roles, true );
    }

    /**
     * Keyword check on the CHILD's own text, on save, before any AI call. mfsd_safeguarding_check() raises the
     * flag itself (repeats of the same text are merged into one flag). Returns the severity ('' if none).
     */
    public static function check( int $uid, string $player_role, string $item, string $text, string $field, string $ref = '' ): string {
        if ( ! MFSD_SS_Content::should_check( $player_role ) || trim( $text ) === '' || ! self::available() ) return '';
        $hit = mfsd_safeguarding_check( $uid, self::TASK, $item, $text, array( 'field' => $field, 'source_ref' => $ref ) );
        return $hit ? (string) ( $hit['severity'] ?? '' ) : '';
    }

    public static function ctx( string $kind, int $child_id, array $extra = array() ): array {
        return array_merge( array( 'kind' => $kind, 'source_task' => self::TASK, 'user_id' => $child_id ), $extra );
    }

    /**
     * Flags a parent may see: not closed, unreleased moderation left out. Review minor: also the flags Commitments
     * raised on this task's own commitment card (filed under 'commitments' with the card id), as Dream & Junk Jobs.
     */
    public static function parent_flags( int $student_uid ): array {
        if ( ! function_exists( 'mfsd_get_open_concern_flags' ) ) return array();
        $flags = (array) mfsd_get_open_concern_flags( $student_uid, self::TASK );
        foreach ( (array) mfsd_get_open_concern_flags( $student_uid, 'commitments' ) as $f ) {
            if ( self::owns_card( $student_uid, (string) ( $f['source_ref'] ?? '' ) ) ) $flags[] = $f;
        }
        return $flags;
    }

    /** True when $card_ref (a Commitments card id) is a Super Strengths card of this student. */
    public static function owns_card( int $student_uid, string $card_ref ): bool {
        if ( $card_ref === '' || ! ctype_digit( $card_ref ) ) return false;
        global $wpdb;
        $smp = $wpdb->prefix . MFSD_SS_DB::TBL_SM_PLAYERS;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM $smp WHERE user_id = %d AND role = 'student' AND commitment_id = %d", $student_uid, (int) $card_ref
        ) ) > 0;
    }

    /** Lower-cased texts of this child's unreleased moderation flags on Super Strengths. */
    public static function withheld_texts( int $student_uid ): array {
        if ( ! function_exists( 'mfsd_get_concern_flags' ) ) return array();
        return MFSD_SS_Content::withheld_texts( (array) mfsd_get_concern_flags( $student_uid, self::TASK, false, true ) );
    }

    /**
     * One Steve task call. Uses the slot chatbot's prompt template when it has one (tokens), else $fallback_prompt.
     * Every call carries a safeguarding context. Returns '' when not configured or on error.
     */
    public static function steve( string $option, string $fallback_prompt, array $tokens, int $user_id, array $ctx ): string {
        $chatbot_id = (string) get_option( $option, '' );
        if ( $chatbot_id === '' || ! class_exists( 'SteveGPT_Chatbot' ) ) return '';
        try {
            $chatbot = SteveGPT_Chatbot::get( $chatbot_id );
            $config  = $chatbot->get_config();
            $prompt  = ! empty( $config['prompt_template'] ) ? $chatbot->render_prompt( $tokens ) : $fallback_prompt;
        } catch ( \Throwable $e ) {
            error_log( '[SuperStrengths] SteveGPT task error (' . $option . '): ' . $e->getMessage() );
            return '';
        }
        return mfsd_steve_query( $chatbot, $prompt, $user_id, $option, $ctx );
    }

    /** Drops the cached parent summaries of this child's games, so the next one is written fresh. */
    public static function clear_parent_summaries( int $student_uid, int $game_id = 0 ): void {
        global $wpdb;
        $smg  = $wpdb->prefix . MFSD_SS_DB::TBL_SM_GAMES;
        $smsu = $wpdb->prefix . MFSD_SS_DB::TBL_SM_SUMMARIES;
        $sql  = "DELETE su FROM $smsu su JOIN $smg g ON g.id = su.game_id
                 WHERE g.student_user_id = %d AND su.summary_type NOT IN ('student','demo')";
        $args = array( $student_uid );
        if ( $game_id ) { $sql .= ' AND su.game_id = %d'; $args[] = $game_id; }
        $wpdb->query( $wpdb->prepare( $sql, $args ) );
    }

    /** Other tasks' results through the Content service (24i): flagged or withheld items are already gone. */
    public static function result( int $uid, string $key ): ?array {
        return function_exists( 'mfsd_content_result' ) ? mfsd_content_result( $uid, $key ) : null;
    }

    public static function age( int $uid ): int {
        if ( function_exists( 'mfsd_content_age' ) ) {
            $a = mfsd_content_age( $uid );
            if ( $a ) return (int) $a;
        }
        return (int) get_user_meta( $uid, 'mfsd_age', true );
    }
}
