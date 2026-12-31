<?php
/**
 * Super Strengths 6.0.0 (#19) — the commitment card (SuperStrengths_TechSpec_CHANGES_v5_7_0_Commitments_checked.md,
 * Mark 7 Dec 2026: built as 6.0.0). After the game the STUDENT picks a strength and finishes the sentence
 * "I'll use my [strength] when…". Required: the task completes, and the completion badge and coins are awarded,
 * only when it is saved. Parent players never get a card.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class MFSD_SS_Commitment {

    const SOURCE_REF_PREFIX = 'ss:game';

    /** The student's player row in a completed game (family or demo), or null. */
    public static function student_player( int $game_id, int $uid ): ?array {
        global $wpdb;
        $smg = $wpdb->prefix . MFSD_SS_DB::TBL_SM_GAMES;
        $smp = $wpdb->prefix . MFSD_SS_DB::TBL_SM_PLAYERS;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT p.*, g.status AS game_status, g.game_type, g.student_user_id
             FROM $smp p JOIN $smg g ON g.id = p.game_id
             WHERE p.game_id = %d AND p.user_id = %d AND p.role = 'student'",
            $game_id, $uid
        ), ARRAY_A );
        if ( ! $row || (int) $row['student_user_id'] !== $uid || $row['game_status'] !== 'complete' ) return null;
        return $row;
    }

    /** Picker chips: family picks about the child first (moderated cards, nothing withheld), then their own picks. */
    public static function chips( int $game_id, array $student ): array {
        global $wpdb;
        $smp  = $wpdb->prefix . MFSD_SS_DB::TBL_SM_PLAYERS;
        $smc  = $wpdb->prefix . MFSD_SS_DB::TBL_SM_CARDS;
        $smss = $wpdb->prefix . MFSD_SS_DB::TBL_SM_SELF_STRENGTHS;
        $pid  = (int) $student['id'];
        $held = MFSD_SS_SG::withheld_texts( (int) $student['user_id'] );

        $family = array();
        if ( $student['game_type'] !== 'demo' ) {
            $others = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, display_name FROM $smp WHERE game_id = %d AND id <> %d ORDER BY turn_order ASC, id ASC", $game_id, $pid
            ), ARRAY_A ) ?: array();
            foreach ( $others as $o ) {
                $picks = (array) $wpdb->get_col( $wpdb->prepare(
                    "SELECT strength_text FROM $smc WHERE game_id = %d AND author_player_id = %d AND target_player_id = %d AND flagged = 0 AND approved = 1 ORDER BY id ASC",
                    $game_id, (int) $o['id'], $pid
                ) );
                $family[] = array( 'author' => (string) $o['display_name'], 'strengths' => MFSD_SS_Content::without( $picks, $held ) );
            }
        }
        $own = (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT strength_text FROM $smss WHERE game_id = %d AND player_id = %d ORDER BY id ASC", $game_id, $pid
        ) );
        // Review S4: never strand the child on a required step — if nothing can be offered, the first strengths of the library.
        $chips = MFSD_SS_Content::chips( $family, MFSD_SS_Content::without( $own, $held ) );
        if ( $chips ) return $chips;
        $library = (array) $wpdb->get_col( "SELECT strength_text FROM {$wpdb->prefix}" . MFSD_SS_DB::TBL_STRENGTHS . " WHERE active = 1 ORDER BY strength_text ASC" );
        return MFSD_SS_Content::chips_or_library( array(), MFSD_SS_Content::without( $library, $held ) );
    }

    /** The open Super Strengths card from an earlier game, if any ("You're working on: …"). */
    public static function open_card( int $uid ): ?array {
        if ( ! function_exists( 'mfsd_get_open_commitments' ) ) return null;
        $cards = (array) mfsd_get_open_commitments( $uid, array( 'source_task' => MFSD_SS_SG::TASK ) );
        return $cards ? $cards[0] : null;
    }

    /** What the student's summary screen shows. */
    public static function state( int $game_id, array $student ): array {
        $uid  = (int) $student['user_id'];
        $done = ! empty( $student['commitment_id'] ) || trim( (string) ( $student['commitment_text'] ?? '' ) ) !== '';
        $out  = array(
            'ok'                 => true,
            'done'               => $done,
            'strength'           => (string) ( $student['commitment_strength'] ?? '' ),
            'text'               => (string) ( $student['commitment_text'] ?? '' ),
            'on_home_screen'     => ! empty( $student['commitment_id'] ),
            'working_on'         => null,
            'chips'              => array(),
            'max'                => MFSD_SS_Content::MAX_SENTENCE,
        );
        if ( $done ) return $out;
        $open = self::open_card( $uid );
        if ( $open ) {
            $out['working_on'] = array( 'id' => (int) $open['id'], 'title' => (string) $open['title'] );
            return $out;
        }
        foreach ( self::chips( $game_id, $student ) as $c ) {
            $out['chips'][] = array( 'text' => $c['text'], 'label' => MFSD_SS_Content::picked_by_label( $c['picked_by'] ) );
        }
        return $out;
    }

    /**
     * Saves the commitment (or links the open card from an earlier game when $keep), then completes the task.
     * @return array|WP_Error the new state plus 'completion_slug' (newly awarded badge or '')
     */
    public static function save( int $game_id, array $student, string $strength, string $text, bool $keep ) {
        global $wpdb;
        $smp = $wpdb->prefix . MFSD_SS_DB::TBL_SM_PLAYERS;
        $uid = (int) $student['user_id'];

        if ( ! empty( $student['commitment_id'] ) || trim( (string) ( $student['commitment_text'] ?? '' ) ) !== '' ) {
            return self::state( $game_id, $student ) + array( 'completion_slug' => '' ); // idempotent: never replaced
        }

        if ( $keep ) {
            $open = self::open_card( $uid );
            if ( ! $open ) return new WP_Error( 'no_card', 'Please pick a strength to use this week.', array( 'status' => 400 ) );
            // The card title is "Use my X on purpose: their words" (or the child's own edit of it).
            $title = (string) $open['title'];
            $kept  = preg_match( '/^Use my (.+?) on purpose: (.*)$/u', $title, $m ) ? array( $m[1], $m[2] ) : array( '', $title );
            $fields = array( 'commitment_id' => (int) $open['id'], 'commitment_text' => $kept[1], 'commitment_strength' => $kept[0] );
        } else {
            $chip = MFSD_SS_Content::find_chip( self::chips( $game_id, $student ), $strength );
            if ( ! $chip ) return new WP_Error( 'invalid_strength', 'Please pick one of your strengths.', array( 'status' => 400 ) );
            $text = trim( sanitize_text_field( $text ) );
            $err  = MFSD_SS_Content::sentence_error( $text );
            if ( $err !== '' ) return new WP_Error( 'invalid_text', $err, array( 'status' => 400 ) );

            $card_id = null;
            if ( function_exists( 'mfsd_create_commitment' ) ) {
                // mfsd-commitments runs the safeguarding check on the card text (as Dream & Junk Jobs).
                $res = mfsd_create_commitment( $uid, array(
                    'type'        => 'action',
                    'source_task' => MFSD_SS_SG::TASK,
                    'source_ref'  => self::SOURCE_REF_PREFIX . $game_id,
                    'title'       => MFSD_SS_Content::title( $chip['text'], $text ),
                    'detail'      => MFSD_SS_Content::picked_by_label( $chip['picked_by'] ),
                ) );
                if ( is_wp_error( $res ) ) return new WP_Error( 'card_failed', $res->get_error_message(), array( 'status' => 400 ) );
                $card_id = (int) $res;
            } else {
                MFSD_SS_SG::check( $uid, 'student', 'Commitment', $text, 'commitment', self::SOURCE_REF_PREFIX . $game_id );
            }
            $fields = array( 'commitment_id' => $card_id, 'commitment_text' => $text, 'commitment_strength' => $chip['text'] );
        }

        $wpdb->update( $smp, $fields, array( 'id' => (int) $student['id'] ) );

        // The task completes here, not at the end of the game (v5.7 §5, Mark 23 Oct 2026).
        // Review S3: not gated by the course-management option (the old demo path completed the task without it).
        if ( function_exists( 'mfsd_set_task_status' ) ) {
            mfsd_set_task_status( $uid, MFSD_SS_SG::TASK, 'completed' );
        }
        $slug = MFSD_SS_Badges::award_completion( $uid, $game_id );

        // The parent summary gains "Their commitment": write it fresh next time.
        MFSD_SS_SG::clear_parent_summaries( $uid, $game_id );

        $student = array_merge( $student, $fields );
        return self::state( $game_id, $student ) + array( 'completion_slug' => $slug ?: '' );
    }

    /** For the parent summary prompt: the student's commitment, and whether it is withheld from parents. */
    public static function for_parent( array $student_row ): array {
        $uid  = (int) $student_row['user_id'];
        $cid  = (int) ( $student_row['commitment_id'] ?? 0 );
        $held = false;
        if ( function_exists( 'mfsd_safeguarding_is_withheld' ) ) {
            $held = $cid
                ? mfsd_safeguarding_is_withheld( $uid, 'commitments', (string) $cid )
                : mfsd_safeguarding_is_withheld( $uid, MFSD_SS_SG::TASK, '', 'Commitment' );
        }
        return array(
            'strength' => (string) ( $student_row['commitment_strength'] ?? '' ),
            'text'     => (string) ( $student_row['commitment_text'] ?? '' ),
            'withheld' => $held,
        );
    }

    public static function register_source( $sources ) {
        $sources = is_array( $sources ) ? $sources : array();
        $sources[ MFSD_SS_SG::TASK ] = array(
            'label'  => 'Super Strengths',
            'kind'   => 'Action',
            'icon'   => '💪',
            'colour' => '#C9A227', // beanbag colour to confirm (Super Strengths gold)
            // 6.2.0 (#27): from the Task Order, the old address only as a fallback
            'url'    => function_exists( 'mfsd_get_task_page_url' ) ? mfsd_get_task_page_url( 'super_strengths', '/my-future-self-foundation-course/week-1/super-strengths/' ) : home_url( '/my-future-self-foundation-course/week-1/super-strengths/' ),
        );
        return $sources;
    }
}
