<?php
/**
 * Quick Add Gemini calls: a short pause and one retry when Google is busy
 * (429/5xx), the next model on 404, and plain words for staff when it fails.
 *
 * @package Xophz_Compass_Bazaar
 */

require_once dirname( __DIR__ ) . '/support/harness.php';
$bazaar_root = dirname( dirname( __DIR__ ) );
require_once $bazaar_root . '/admin/class-xophz-compass-bazaar-admin-quick-add.php';

$QA = 'Xophz_Compass_Bazaar_Admin_Quick_Add';

/** A fake Gemini that answers from a script, recording each model asked and each pause. */
function gemini_script( array $answers ): array {
  $log = (object) [ 'asked' => [], 'paused' => [] ];
  $post = function ( string $model ) use ( &$answers, $log ) {
    $log->asked[] = $model;
    return array_shift( $answers ) ?? [ 'code' => 500, 'body' => '' ];
  };
  $pause = function ( int $ms ) use ( $log ) { $log->paused[] = $ms; };
  return [ $post, $pause, $log ];
}

$ok = [ 'code' => 200, 'body' => json_encode( [
  'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => '{"title":"Lantern"}' ] ] ] ] ],
  'usageMetadata' => [ 'promptTokenCount' => 10, 'candidatesTokenCount' => 5 ],
] ) ];
$busy      = [ 'code' => 503, 'body' => '{"error":{"message":"The model is overloaded."}}' ];
$too_many  = [ 'code' => 429, 'body' => '' ];
$no_model  = [ 'code' => 404, 'body' => '' ];
$bad_key   = [ 'code' => 400, 'body' => '{"error":{"message":"API key not valid. Please pass a valid API key.","status":"INVALID_ARGUMENT"}}' ];

// One busy answer, then success: the same model is asked again after a pause.
[ $post, $pause, $log ] = gemini_script( [ $busy, $ok ] );
$r = $QA::gemini_with_retry( [ 'm1', 'm2' ], $post, $pause );
check( 'retry: 503 then 200 succeeds', $r['text'] ?? null, '{"title":"Lantern"}' );
check( 'retry: same model asked twice', $log->asked, [ 'm1', 'm1' ] );
check( 'retry: paused once before the retry', count( $log->paused ), 1 );
check( 'retry: answer names the model and tokens', [ $r['model'], $r['input_tokens'], $r['output_tokens'] ], [ 'm1', 10, 5 ] );

// Busy twice on a model: move on to the next one.
[ $post, $pause, $log ] = gemini_script( [ $busy, $too_many, $ok ] );
$r = $QA::gemini_with_retry( [ 'm1', 'm2' ], $post, $pause );
check( 'retry: busy twice moves to the next model', $log->asked, [ 'm1', 'm1', 'm2' ] );
check( 'retry: next model answers', $r['model'] ?? null, 'm2' );

// A missing model is skipped at once, with no pause.
[ $post, $pause, $log ] = gemini_script( [ $no_model, $ok ] );
$r = $QA::gemini_with_retry( [ 'm1', 'm2' ], $post, $pause );
check( 'retry: 404 skips to the next model', $log->asked, [ 'm1', 'm2' ] );
check( 'retry: 404 does not pause', $log->paused, [] );

// Busy everywhere: plain words, not "Gemini HTTP 503".
[ $post, $pause, $log ] = gemini_script( [ $busy, $busy, $busy, $busy ] );
$r = $QA::gemini_with_retry( [ 'm1', 'm2' ], $post, $pause );
check( 'busy: code', $r['error_code'] ?? null, 'gemini_busy' );
check( 'busy: plain message', $r['message'] ?? null, "Google's AI is busy right now (HTTP 503: The model is overloaded.). Try again in a minute, or type the name." );

// Rate limited everywhere.
[ $post, $pause, $log ] = gemini_script( [ $too_many, $too_many ] );
$r = $QA::gemini_with_retry( [ 'm1' ], $post, $pause );
check( 'rate limit: code', $r['error_code'] ?? null, 'gemini_rate_limited' );

// A rejected key stops at once and says where to fix it.
[ $post, $pause, $log ] = gemini_script( [ $bad_key, $ok ] );
$r = $QA::gemini_with_retry( [ 'm1', 'm2' ], $post, $pause );
check( 'bad key: no retry, no other model', $log->asked, [ 'm1' ] );
check( 'bad key: code', $r['error_code'] ?? null, 'gemini_bad_key' );
check(
  'bad key: says where to fix it',
  $r['message'] ?? null,
  'Google rejected the Gemini API key. Update it under Settings > Connectors.'
);

// Network failure is treated like busy: paused retry.
[ $post, $pause, $log ] = gemini_script( [ [ 'transport_error' => 'cURL error 28' ], $ok ] );
$r = $QA::gemini_with_retry( [ 'm1' ], $post, $pause );
check( 'network: retried after a pause', [ $log->asked, count( $log->paused ), $r['model'] ?? null ], [ [ 'm1', 'm1' ], 1, 'm1' ] );

bazaar_test_standalone( __FILE__ );

// Provider order: only keyed providers, best first; "next" walks that list.
$keys = [ 'google' => '', 'openai' => 'k1', 'anthropic' => 'k2' ];
$configured = $QA::ai_configured_providers( $keys );
check( 'providers: only those with a key, in order', $configured, [ 'openai', 'anthropic' ] );
check( 'providers: next after the first', $QA::ai_next_provider( $configured, 'openai' ), 'anthropic' );
check( 'providers: nothing after the last', $QA::ai_next_provider( $configured, 'anthropic' ), '' );
check( 'providers: unknown provider has no next', $QA::ai_next_provider( $configured, 'google' ), '' );
check( 'providers: none configured', $QA::ai_configured_providers( [] ), [] );

// A connection failure is not "busy": the real reason is shown.
$cut = [ 'transport_error' => 'cURL error 6: Could not resolve host: generativelanguage.googleapis.com' ];
[ $post, $pause, $log ] = gemini_script( [ $cut, $cut, $cut, $cut ] );
$r = $QA::gemini_with_retry( [ 'm1', 'm2' ], $post, $pause );
check( 'unreachable: code', $r['error_code'] ?? null, 'gemini_unreachable' );
check( 'unreachable: message names the cause', $r['message'] ?? null, "This server could not reach Google's AI (cURL error 6: Could not resolve host: generativelanguage.googleapis.com). Try again, or type the name." );
check( 'detail: connection error text', $QA::gemini_failure_detail( $cut ), 'cURL error 6: Could not resolve host: generativelanguage.googleapis.com' );
check( 'detail: http code and Google words', $QA::gemini_failure_detail( [ 'code' => 503, 'body' => '{"error":{"message":"Overloaded"}}' ] ), 'HTTP 503: Overloaded' );
