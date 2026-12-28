<?php
/** Super Strengths 6.0.0 (#19): safeguarding, Context-fed prompts and the commitment card — pure parts. */

t( 'only the student player\'s free text is checked', function () {
    eq( MFSD_SS_Content::should_check( 'student' ), true );
    eq( MFSD_SS_Content::should_check( 'parent' ), false );
    eq( MFSD_SS_Content::should_check( 'carer' ), false );
} );

t( 'severity order: moderation > urgent > concern', function () {
    eq( MFSD_SS_Content::max_severity( array( 'concern', 'moderation', 'urgent' ) ), 'moderation' );
    eq( MFSD_SS_Content::max_severity( array() ), '' );
} );

t( 'withheld texts: unreleased moderation only, case-insensitive', function () {
    $flags = array(
        array( 'reason_text' => 'Bad Word', 'severity' => 'moderation', 'released_at' => null ),
        array( 'reason_text' => 'released', 'severity' => 'moderation', 'released_at' => '2026-12-01' ),
        array( 'reason_text' => 'sad', 'severity' => 'concern', 'released_at' => null ),
    );
    eq( MFSD_SS_Content::withheld_texts( $flags ), array( 'bad word' ) );
    eq( MFSD_SS_Content::without( array( 'Kind', 'bad word', 'Brave' ), array( 'bad word' ) ), array( 'Kind', 'Brave' ) );
} );

t( 'Solution Lens from the Content section: agreements and differences, no own words beyond the section', function () {
    $sec = array( 'parent_played' => true, 'cards' => array(
        array( 'picture' => 'DRabbit', 'options' => array( 'Duck', 'Rabbit' ), 'child' => 'Duck', 'parent_differs' => 'Rabbit' ),
        array( 'picture' => 'FaceCup', 'options' => array( 'Chalice', 'Two Faces' ), 'child' => 'Chalice' ),
        array( 'picture' => 'Bites', 'options' => array( 'Shark', 'Leg' ), 'child' => 'their own word' ),
    ) );
    eq( MFSD_SS_Content::lens_from( $sec ), array( 'available' => true, 'agreements' => 2, 'differences' => 'DRabbit: student saw Duck, parent saw Rabbit', 'summary' => '' ) );
    eq( MFSD_SS_Content::lens_from( array( 'parent_played' => false, 'cards' => $sec['cards'] ) )['differences'], 'none' );
    eq( MFSD_SS_Content::lens_from( null ), array( 'available' => false ) );
} );

t( 'Word Association from the Content section: first words, up to the limit', function () {
    $sec = array( 'words' => array(
        array( 'word' => 'Brave', 'their_words' => array( 'lion', 'hero' ) ),
        array( 'word' => 'Team', 'their_words' => array( 'friends' ) ),
    ) );
    eq( MFSD_SS_Content::wa_from( $sec, 5 ), array( 'available' => true, 'top' => "Brave: lion, hero\nTeam: friends" ) );
    eq( MFSD_SS_Content::wa_from( $sec, 5, 3 ), array( 'available' => false ), 'demo needs at least 3 words' );
    eq( MFSD_SS_Content::wa_from( null, 5 ), array( 'available' => false ) );
} );

t( 'commitment chips: family picks first (who picked), then own, deduped, max 6', function () {
    $family = array(
        array( 'author' => 'Mum', 'strengths' => array( 'Kind', 'Funny', 'Brave' ) ),
        array( 'author' => 'Dad', 'strengths' => array( 'kind', 'Patient' ) ),
    );
    $chips = MFSD_SS_Content::chips( $family, array( 'Brave', 'Creative', 'Loyal', 'Honest' ) );
    eq( count( $chips ), 6 );
    eq( $chips[0], array( 'text' => 'Kind', 'picked_by' => array( 'Mum', 'Dad' ) ) );
    eq( $chips[2], array( 'text' => 'Brave', 'picked_by' => array( 'Mum', 'You' ) ), 'own pick merged into the family chip' );
    eq( $chips[4]['text'], 'Creative' );
    eq( $chips[5]['text'], 'Loyal' );
} );

t( 'picked-by label', function () {
    eq( MFSD_SS_Content::picked_by_label( array( 'Mum', 'Dad' ) ), 'Picked by Mum and Dad' );
    eq( MFSD_SS_Content::picked_by_label( array( 'Mum', 'Dad', 'You' ) ), 'Picked by Mum, Dad and you' );
    eq( MFSD_SS_Content::picked_by_label( array( 'You' ) ), 'You picked this' );
    eq( MFSD_SS_Content::picked_by_label( array() ), '' );
} );

t( 'commitment text: required, 140 characters, card title trimmed to 140', function () {
    eq( MFSD_SS_Content::sentence_error( '' ), 'Please finish the sentence' );
    eq( MFSD_SS_Content::sentence_error( str_repeat( 'a', 141 ) ), 'Please keep it to 140 characters' );
    eq( MFSD_SS_Content::sentence_error( 'I help Jamie' ), '' );
    eq( MFSD_SS_Content::title( 'Kindness', 'I help Jamie with homework' ), 'Use my Kindness on purpose: I help Jamie with homework' );
    $len = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen'; // review minor: no mbstring on some CLIs
    eq( $len( MFSD_SS_Content::title( 'Kindness', str_repeat( 'x', 140 ) ) ), 140 );
} );

t( 'chosen strength must be one of the chips', function () {
    $chips = array( array( 'text' => 'Kind', 'picked_by' => array( 'Mum' ) ) );
    eq( MFSD_SS_Content::find_chip( $chips, 'kind' ), $chips[0] );
    eq( MFSD_SS_Content::find_chip( $chips, 'Rude' ), null );
} );

t( 'parent prompt commitment section: child\'s words, or (not shown) when withheld', function () {
    $s = MFSD_SS_Content::commitment_section( 'Sam', 'Kindness', 'I help Jamie', false );
    has( $s, '###SECTION:THEIR_COMMITMENT###' );
    has( $s, 'Sam chose to use their Kindness on purpose this week: "I help Jamie"' );
    has( $s, 'confirm it on your home screen' );
    $w = MFSD_SS_Content::commitment_section( 'Sam', 'Kindness', 'secret', true );
    hasnt( $w, 'secret' );
    has( $w, '(not shown)' );
    eq( MFSD_SS_Content::commitment_section( 'Sam', '', '', false ), '' );
} );

t( 'card outcome: the validator decides block/flag, a moderation word also holds the card back (review M1)', function () {
    eq( MFSD_SS_Content::card_outcome( 'allow', '' ), 'keep' );
    eq( MFSD_SS_Content::card_outcome( 'allow', 'concern' ), 'keep', 'concern/urgent: flagged for adults, card kept' );
    eq( MFSD_SS_Content::card_outcome( 'allow', 'moderation' ), 'flag' );
    eq( MFSD_SS_Content::card_outcome( 'flag', '' ), 'flag' );
    eq( MFSD_SS_Content::card_outcome( 'block', 'urgent' ), 'block', 'blocked text is still checked first, and still blocked' );
    eq( MFSD_SS_Content::card_outcome( 'block', 'moderation' ), 'block' );
} );

t( 'picker fallback when nothing can be offered (review S4)', function () {
    $chips = MFSD_SS_Content::chips_or_library( array(), array( 'Brave', 'Kind', 'Patient', 'Funny', 'Calm', 'Loyal', 'Honest' ) );
    eq( count( $chips ), 6 );
    eq( $chips[0], array( 'text' => 'Brave', 'picked_by' => array() ) );
    $have = array( array( 'text' => 'Kind', 'picked_by' => array( 'Mum' ) ) );
    eq( MFSD_SS_Content::chips_or_library( $have, array( 'Brave' ) ), $have );
} );
