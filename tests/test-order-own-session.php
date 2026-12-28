<?php
/** Every order gets its own session, with its own billing details, in every Vendor Data mode. */
require __DIR__ . '/order-sessions-setup.php';

$failed = 0;
foreach ([42, 0] as $customer) {
  foreach (['user_id', 'user_email', 'custom', 'none'] as $mode) {
    list($first, $second) = two_orders($mode, $customer);
    $a = start_order($first);
    $b = start_order($second);
    $expected = is_array($b) ? $GLOBALS['provider'][$b['sessionId']]['body']['expected_details'] : [];
    $own = is_array($a) && is_array($b) && $a['sessionId'] !== $b['sessionId'] && $b['sessionId'] === $second->get_meta('_didit_session_id')
      && 'Second' === ($expected['last_name'] ?? '') && 0 === strpos($expected['address'] ?? '', '2 Second Street');
    $failed += $own ? 0 : 1;
    echo ($own ? 'PASS' : 'FAIL') . " $mode " . ($customer ? 'signed in' : 'guest') . " second order has its own session and details\n";
  }
}
exit($failed ? 1 : 0);
