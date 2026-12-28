<?php
/**
 * Super Strengths 6.0.0 (#19) — safeguarding rules, the other tasks' results from the Content service
 * (mfsd-content), and the commitment card. Week 1 retrofits spec §1, §5; commitment card spec v5.7 §2–§4.
 *
 * Only the STUDENT player's own words are checked; family members' cards are adult text.
 *
 * Pure part (tests/test-content.php), no WordPress.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class MFSD_SS_Content {

    const MAX_SENTENCE = 140;
    const MAX_CHIPS    = 6;
    const SEVERITY_ORDER = array( '' => 0, 'concern' => 1, 'urgent' => 2, 'moderation' => 3 );

    public static function should_check( string $player_role ): bool {
        return $player_role === 'student';
    }

    public static function max_severity( array $severities ): string {
        $best = '';
        foreach ( $severities as $s ) {
            $s = (string) $s;
            if ( ( self::SEVERITY_ORDER[ $s ] ?? 0 ) > self::SEVERITY_ORDER[ $best ] ) $best = $s;
        }
        return $best;
    }

    private static function lower( string $t ): string {
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $t ) ) : strtolower( trim( $t ) );
    }

    /** Lower-cased texts with an unreleased MODERATION flag: never shown to a parent or another task. */
    public static function withheld_texts( array $flags ): array {
        $out = array();
        foreach ( $flags as $f ) {
            if ( ( $f['severity'] ?? '' ) === 'moderation' && empty( $f['released_at'] ) ) {
                $t = self::lower( (string) ( $f['reason_text'] ?? '' ) );
                if ( $t !== '' ) $out[ $t ] = true;
            }
        }
        return array_keys( $out );
    }

    /** $texts without any whose lower-cased form is in $blocked. */
    public static function without( array $texts, array $blocked ): array {
        return array_values( array_filter( $texts, function ( $t ) use ( $blocked ) {
            return ! in_array( self::lower( (string) $t ), $blocked, true );
        } ) );
    }

    /**
     * The old lens context shape, from the Content service's 'solution_lens' section (flagged own words are
     * already gone there). Steve's earlier Solution Lens summary is not carried (results map: not carried).
     */
    public static function lens_from( ?array $section ): array {
        if ( ! $section || empty( $section['cards'] ) ) return array( 'available' => false );
        $agree = 0;
        $diffs = array();
        if ( ! empty( $section['parent_played'] ) ) {
            foreach ( (array) $section['cards'] as $c ) {
                if ( isset( $c['parent_differs'] ) ) {
                    $diffs[] = ( $c['picture'] ?? '' ) . ': student saw ' . ( $c['child'] ?? '' ) . ', parent saw ' . $c['parent_differs'];
                } else {
                    $agree++;
                }
            }
        }
        return array(
            'available'   => true,
            'agreements'  => $agree,
            'differences' => $diffs ? implode( '; ', $diffs ) : 'none',
            'summary'     => '',
        );
    }

    /** "word: a, b, c" lines from the Content service's 'word_association' section (newest first). */
    public static function wa_from( ?array $section, int $max, int $min = 1 ): array {
        $words = $section ? array_slice( (array) ( $section['words'] ?? array() ), 0, $max ) : array();
        if ( count( $words ) < $min || ! $words ) return array( 'available' => false );
        $lines = array();
        foreach ( $words as $w ) $lines[] = ( $w['word'] ?? '' ) . ': ' . implode( ', ', (array) ( $w['their_words'] ?? array() ) );
        return array( 'available' => true, 'top' => implode( "\n", $lines ) );
    }

    /**
     * Commitment picker chips (v5.7 §2): family picks first, deduplicated case-insensitively, each with who
     * picked it; then the student's own picks ("You"). At most MAX_CHIPS.
     * @param array $family [ [ 'author' => display name, 'strengths' => string[] ], … ]
     */
    public static function chips( array $family, array $own ): array {
        $by = array();
        foreach ( $family as $f ) {
            foreach ( (array) ( $f['strengths'] ?? array() ) as $t ) {
                $t = trim( (string) $t ); $k = self::lower( $t );
                if ( $k === '' ) continue;
                if ( ! isset( $by[ $k ] ) ) $by[ $k ] = array( 'text' => $t, 'picked_by' => array() );
                if ( ! in_array( (string) $f['author'], $by[ $k ]['picked_by'], true ) ) $by[ $k ]['picked_by'][] = (string) $f['author'];
            }
        }
        foreach ( $own as $t ) {
            $t = trim( (string) $t ); $k = self::lower( $t );
            if ( $k === '' ) continue;
            if ( ! isset( $by[ $k ] ) ) $by[ $k ] = array( 'text' => $t, 'picked_by' => array() );
            if ( ! in_array( 'You', $by[ $k ]['picked_by'], true ) ) $by[ $k ]['picked_by'][] = 'You';
        }
        return array_slice( array_values( $by ), 0, self::MAX_CHIPS );
    }

    /**
     * Review M1: what happens to a card. The safeguarding check always runs first (so blocked text — swearing,
     * a phone number — still raises a flag); then the validator's block/flag stands, and a moderation word holds
     * the card back like the validator's flag. Returns 'keep' | 'flag' | 'block'.
     */
    public static function card_outcome( string $validator_action, string $severity ): string {
        if ( $validator_action === 'block' ) return 'block';
        if ( $validator_action === 'flag' || $severity === 'moderation' ) return 'flag';
        return 'keep';
    }

    /** Review S4: if nothing can be offered (e.g. everything withheld), the first strengths of the library, so the child isn't stuck. */
    public static function chips_or_library( array $chips, array $library ): array {
        if ( $chips ) return $chips;
        $out = array();
        foreach ( array_slice( array_values( $library ), 0, self::MAX_CHIPS ) as $t ) $out[] = array( 'text' => (string) $t, 'picked_by' => array() );
        return $out;
    }

    public static function find_chip( array $chips, string $text ): ?array {
        foreach ( $chips as $c ) if ( self::lower( $c['text'] ) === self::lower( $text ) ) return $c;
        return null;
    }

    public static function picked_by_label( array $names ): string {
        if ( ! $names ) return '';
        if ( $names === array( 'You' ) ) return 'You picked this';
        $names = array_map( function ( $n ) { return $n === 'You' ? 'you' : $n; }, $names );
        $last  = array_pop( $names );
        return 'Picked by ' . ( $names ? implode( ', ', $names ) . ' and ' . $last : $last );
    }

    /** '' when the child's sentence is fine, otherwise the message to show. */
    public static function sentence_error( string $text ): string {
        $text = trim( $text );
        if ( $text === '' ) return 'Please finish the sentence';
        $len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
        if ( $len > self::MAX_SENTENCE ) return 'Please keep it to 140 characters';
        return '';
    }

    /** The card title (v5.7 §3), trimmed to 140 characters. */
    public static function title( string $strength, string $text ): string {
        $t = 'Use my ' . trim( $strength ) . ' on purpose: ' . trim( $text );
        return function_exists( 'mb_substr' ) ? mb_substr( $t, 0, self::MAX_SENTENCE ) : substr( $t, 0, self::MAX_SENTENCE );
    }

    /** The parent summary's "Their commitment" section (v5.7 §4); '' when there is no commitment yet. */
    public static function commitment_section( string $child, string $strength, string $text, bool $withheld ): string {
        if ( trim( $strength ) === '' && trim( $text ) === '' ) return '';
        $words = $withheld ? '(not shown)' : $text;
        $p  = "THEIR COMMITMENT: {$child} chose to use their {$strength} on purpose this week: \"{$words}\"\n";
        $p .= "After the other sections, add ###SECTION:THEIR_COMMITMENT###: the commitment in {$child}'s own words; in plain adult language, "
            . "why using a strength on purpose matters; one or two low-cost ways the parent can notice it happening; and end with: "
            . "\"When you see it happen, confirm it on your home screen. That's when {$child} earns their coins.\"\n\n";
        return $p;
    }
}
