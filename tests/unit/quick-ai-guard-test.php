<?php
/**
 * Quick Add AI photo guardrails: image size, per-minute and per-day limits.
 *
 * @package Xophz_Compass_Bazaar
 */

require_once dirname( __DIR__ ) . '/support/harness.php';
$bazaar_root = dirname( dirname( __DIR__ ) );
require_once $bazaar_root . '/admin/class-xophz-compass-bazaar-admin-quick-add.php';

$QA = 'Xophz_Compass_Bazaar_Admin_Quick_Add';

// Decoded size from base64 text, without decoding it.
check( 'ai guard: size of empty', $QA::ai_decoded_size( '' ), 0 );
check( 'ai guard: size of 4 chars', $QA::ai_decoded_size( 'QUJD' ), 3 );
check( 'ai guard: size with one pad', $QA::ai_decoded_size( 'QUI=' ), 2 );
check( 'ai guard: size with two pads', $QA::ai_decoded_size( 'QQ==' ), 1 );

// Verdicts.
check( 'ai guard: normal photo passes', $QA::ai_guard_refusal( 500000, 0, 0 ), null );
check( 'ai guard: exactly at the size cap passes', $QA::ai_guard_refusal( $QA::AI_IMAGE_MAX_BYTES, 0, 0 ), null );
$big = $QA::ai_guard_refusal( $QA::AI_IMAGE_MAX_BYTES + 1, 0, 0 );
check( 'ai guard: one byte over the cap is refused', $big['code'] ?? '', 'image_too_large' );

check( 'ai guard: last request of the minute passes', $QA::ai_guard_refusal( 1000, $QA::AI_PER_MINUTE - 1, 0 ), null );
$fast = $QA::ai_guard_refusal( 1000, $QA::AI_PER_MINUTE, 0 );
check( 'ai guard: minute limit reached is refused', $fast['code'] ?? '', 'ai_slow_down' );

check( 'ai guard: last request of the day passes', $QA::ai_guard_refusal( 1000, 0, $QA::AI_PER_DAY - 1 ), null );
$day = $QA::ai_guard_refusal( 1000, 0, $QA::AI_PER_DAY );
check( 'ai guard: day limit reached is refused', $day['code'] ?? '', 'ai_daily_limit' );

// The day limit outranks the minute limit, so the cashier is told the real reason.
$both = $QA::ai_guard_refusal( 1000, $QA::AI_PER_MINUTE, $QA::AI_PER_DAY );
check( 'ai guard: day limit wins over minute limit', $both['code'] ?? '', 'ai_daily_limit' );

// Limits can be raised or lowered by a filter.
$tight = $QA::ai_guard_refusal( 1000, 2, 0, [ 'per_minute' => 2 ] );
check( 'ai guard: filtered minute limit applies', $tight['code'] ?? '', 'ai_slow_down' );
check( 'ai guard: filtered size cap applies', ( $QA::ai_guard_refusal( 600, 0, 0, [ 'max_bytes' => 500 ] )['code'] ?? '' ), 'image_too_large' );

// A refusal always carries a message the cashier can read.
check( 'ai guard: refusal has a message', is_string( $fast['message'] ?? null ) && '' !== $fast['message'], true );

// Out of credit refuses, with plain words; credit left (or unknown) does not.
$broke = $QA::ai_guard_refusal( 1000, 0, 0, [], 0.0 );
check( 'ai guard: no credit left is refused', $broke['code'] ?? '', 'ai_out_of_credit' );
check( 'ai guard: credit left passes', $QA::ai_guard_refusal( 1000, 0, 0, [], 0.01 ), null );
check( 'ai guard: unknown credit passes', $QA::ai_guard_refusal( 1000, 0, 0 ), null );

// Gas gauge: $5 bought, some used. Price per token is learned from real use once there is enough of it.
$fresh = $QA::ai_credit_view( 5.0, 0, 0, 0.000001 );
check( 'credit: nothing used yet, falls back to the table price', [ $fresh['left_usd'], $fresh['tokens_left'], $fresh['share_left'] ], [ 5.0, 5000000, 1.0 ] );
$used = $QA::ai_credit_view( 5.0, 1000000, 4000000, 0.000001 );
check( 'credit: $1 spent over 4M tokens leaves $4 at $0.25 per M', [ $used['left_usd'], $used['tokens_left'], $used['share_left'] ], [ 4.0, 16000000, 0.8 ] );
$few = $QA::ai_credit_view( 5.0, 500, 900, 0.000002 );
check( 'credit: too few tokens to learn from, uses the table price', $few['tokens_left'], (int) floor( ( 5.0 - 0.0005 ) / 0.000002 ) );
$gone = $QA::ai_credit_view( 5.0, 6000000, 9000000, 0.000001 );
check( 'credit: overspent never goes negative', [ $gone['left_usd'], $gone['tokens_left'], $gone['share_left'] ], [ 0.0, 0, 0.0 ] );
$none = $QA::ai_credit_view( 0.0, 0, 0, 0.000001 );
check( 'credit: no credit set shows empty', [ $none['left_usd'], $none['share_left'] ], [ 0.0, 0.0 ] );
check( 'credit: no price known means no token guess', $QA::ai_credit_view( 5.0, 0, 0, 0.0 )['tokens_left'], 0 );
