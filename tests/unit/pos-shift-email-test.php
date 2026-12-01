<?php
/**
 * POS shift summary email: when wp_mail fails, staff see WordPress's own
 * reason (from wp_mail_failed), not only "Failed to send email."
 *
 * @package Xophz_Compass_Bazaar
 */

require_once dirname( __DIR__ ) . '/support/harness.php';
$root = dirname( dirname( __DIR__ ) );
require_once $root . '/includes/core/class-xophz-compass-bazaar-core-autoloader.php';
Xophz_Compass_Bazaar_Core_Autoloader::register( $root );

$S = 'Xophz_Compass_Bazaar_Admin_Pos_Shift';

check(
  'email fail: WordPress reason is shown',
  $S::email_failure_message( 'SMTP Error: Could not authenticate.' ),
  "Email not sent: SMTP Error: Could not authenticate. Check the site's email (SMTP) settings."
);
check(
  'email fail: reason is trimmed of tags and space',
  $S::email_failure_message( "  <b>Could not instantiate mail function.</b>\n" ),
  "Email not sent: Could not instantiate mail function. Check the site's email (SMTP) settings."
);
check(
  'email fail: no reason falls back to plain words',
  $S::email_failure_message( '' ),
  "Email not sent. WordPress gave no reason. Check the site's email (SMTP) settings."
);

bazaar_test_standalone( __FILE__ );
