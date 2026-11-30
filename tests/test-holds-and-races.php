<?php
/**
 * Holds, concurrent requests and erasure: each case below reproduces a defect found in
 * the fix check of 0cda2b8 (checkout after a second redirect, double completion, AML
 * holds racing fulfillment, 0.3.x holds, holds after a release, the guest checkout
 * exception, writes after erasure and the eraser order).
 *
 *   php tests/test-holds-and-races.php
 */

require __DIR__ . '/wp-stubs-features.php';
require __DIR__ . '/../didit-verify.php';

if (!function_exists('maybe_unserialize')) {
  function maybe_unserialize($value) { return $value; }
}
if (!function_exists('current_user_can')) {
  function current_user_can($cap, ...$args) { return in_array($cap, $GLOBALS['didit_test_caps'], true); }
}
if (!function_exists('wc_get_orders')) {
  function wc_get_orders($args) {
    $customers = (array) $args['customer'];
    $found = array_values(array_filter($GLOBALS['didit_test_orders'], function ($order) use ($customers) {
      return in_array($order->get_billing_email(), $customers, true) || in_array($order->get_customer_id(), $customers, true);
    }));
    return array_slice($found, ($args['paged'] - 1) * $args['limit'], $args['limit']);
  }
}

$opts = &$GLOBALS['didit_test_options'];
$opts['didit_api_key'] = 'test-only-key';
$plugin = Didit_Verify::init();

/** An order that saves through WooCommerce's hooks: the status gate runs before the save and after it. */
class Didit_Test_Saving_Order extends Didit_Test_Order {
  public $pending = null;
  public $on_save = null;
  public $on_status = null;
  public function get_changes() { return null === $this->pending ? [] : ['status' => $this->pending]; }
  public function get_data() { return ['status' => $this->status]; }
  public function set_status($status) { $this->pending = $status; }
  public function save() {
    Didit_Verify_Actions::gate_status_change($this);
    if (is_callable($this->on_save)) { ($this->on_save)($this); }
    if (null !== $this->pending) { $this->status = $this->pending; $this->pending = null; }
    Didit_Verify_Actions::note_gated($this);
  }
  public function update_status($status, $note = '') {
    if (is_callable($this->on_status)) { ($this->on_status)($this, $status); }
    $this->set_status($status);
    $this->save();
  }
}

function lock_held(int $order_id): bool {
  return array_key_exists('didit_hold_lock_' . $order_id, $GLOBALS['didit_test_options']);
}

function aml_answers(string $status, string $request_id = '') {
  $GLOBALS['didit_test_post_response'] = function () use ($status, $request_id) {
    return ['response' => ['code' => 200], 'body' => json_encode(array_filter(['request_id' => $request_id, 'aml' => ['status' => $status, 'total_hits' => 1]]))];
  };
}

/* ── Finding 3: an AML hold racing fulfillment ── */

// The payment request loaded the order before the screening recorded its result. The gate
// reads the order as stored, so the stale copy cannot move it to processing.
$stored = new Didit_Test_Saving_Order(80, ['total' => 500]);
$stored->status = 'pending';
$paying = clone $stored;
$stored->meta[Didit_Verify_Actions::hold_key('aml')] = 'flagged';
$locked_during_save = null;
$paying->on_save = function () use (&$locked_during_save) { $locked_during_save = lock_held(80); };
$paying->set_status('processing');
$paying->save();
check('on-hold' === $paying->status, 'a payment saved from a copy loaded before the AML result is still held for it');
check(true === $locked_during_save && !lock_held(80), 'the gate holds the order lock while the move to processing is written, then releases it');

// Releasing one order lets only that order through the gate.
$released = new Didit_Test_Saving_Order(81);
$released->status = 'on-hold';
$released->meta['_didit_held'] = 'yes';
$released->meta['_didit_held_from'] = 'processing';
$other = new Didit_Test_Saving_Order(82, ['total' => 500]);
$other->status = 'pending';
$other->meta[Didit_Verify_Actions::hold_key('aml')] = 'flagged';
$released->on_status = function () use ($other) {
  // Another order is paid while the first one is being released (a hook, or a batch).
  $other->set_status('processing');
  $other->save();
};
check(true === Didit_Verify_Actions::release_hold($released, 'released') && 'processing' === $released->status, 'the released order leaves on-hold');
check('on-hold' === $other->status, 'an order saved while another order is released is still gated for its own AML reason');

// The screening writes its result under the order's lock.
$opts['didit_aml_enabled'] = true;
$opts['didit_aml_threshold'] = 50.0;
$opts['didit_aml_hold'] = true;
$screened = new Didit_Test_Saving_Order(83, ['total' => 500]);
$screened->meta['_didit_aml_requested'] = 'yes';
$lock_at_write = [];
$screened->on_save = function ($order) use (&$lock_at_write) {
  if ('' !== $order->get_meta('_didit_aml')) { $lock_at_write[] = lock_held(83); }
};
aml_answers('Declined', '33333333-3333-4333-8333-000000000083');
Didit_Verify_Actions::screen_order(83);
check($lock_at_write && !in_array(false, $lock_at_write, true), 'the screening result is written while the order lock is held');
check('on-hold' === $screened->status && !lock_held(83), 'a declined screening holds the paid order and releases the lock');
check(['33333333-3333-4333-8333-000000000083'] === $screened->get_meta('_didit_aml_request_ids'), 'the screening keeps its Didit ID so erasure can delete it at Didit');

/* ── Finding 4: holds recorded by 0.3.x ── */

$legacy = new Didit_Test_Saving_Order(84);
$legacy->status = 'on-hold';
$legacy->meta = ['_didit_held' => 'yes', '_didit_requires_verification' => 'yes', '_didit_session_id' => '44444444-4444-4444-8444-000000000084', '_didit_status' => 'Not Started'];
check(['identity'] === Didit_Verify_Actions::hold_reasons($legacy), 'an order held by 0.3.x counts as held for identity verification');
check('on-hold' === Didit_Verify_Actions::payment_complete_status('processing', 84, $legacy), 'payment of an order held by 0.3.x keeps it on hold');
$legacy->set_status('processing');
$legacy->save();
check('on-hold' === $legacy->status && 'yes' === $legacy->get_meta(Didit_Verify_Actions::hold_key('identity')),
  'a status change of an order held by 0.3.x is gated, and the hold becomes an explicit identity reason');
check(false === Didit_Verify_Actions::release_hold($legacy, 'x') && 'on-hold' === $legacy->status, 'nothing else releases it while identity is outstanding');
$legacy->meta['_didit_confirmed_session_id'] = $legacy->meta['_didit_session_id'];
$legacy->meta['_didit_status'] = 'Approved';
Didit_Verify_Actions::remove_hold_reason($legacy, 'identity');
check(true === Didit_Verify_Actions::release_hold($legacy, 'identity verified') && 'processing' === $legacy->status, 'the identity approval releases it');
$approved_before = new Didit_Test_Order(85);
$approved_before->meta = ['_didit_held' => 'yes', '_didit_session_id' => 's', '_didit_confirmed_session_id' => 's', '_didit_status' => 'Approved'];
check([] === Didit_Verify_Actions::hold_reasons($approved_before), 'a 0.3.x hold whose session was approved holds nothing');
$overridden = new Didit_Test_Order(96);
$overridden->status = 'processing';
$overridden->meta = ['_didit_held' => 'yes', '_didit_requires_verification' => 'yes'];
check([] === Didit_Verify_Actions::hold_reasons($overridden), 'a 0.3.x order the merchant already moved out of on-hold by hand is not held again');

/* ── Finding 5: a late AML result after the store released the hold ── */

$GLOBALS['didit_test_caps'] = ['edit_shop_orders'];
$late = new Didit_Test_Saving_Order(86, ['total' => 500]);
$late->status = 'on-hold';
$late->meta = ['_didit_aml_requested' => 'yes', Didit_Verify_Actions::hold_key('aml') => 'pending', '_didit_held' => 'yes', '_didit_held_from' => 'processing'];
Didit_Verify_Actions::order_action_release($late);
check('processing' === $late->status && 'yes' === $late->get_meta('_didit_hold_released'), 'the store releases the order while the screening is pending');
aml_answers('Declined');
Didit_Verify_Actions::screen_order(86);
check('processing' === $late->status && [] === Didit_Verify_Actions::hold_reasons($late), 'a declined screening arriving after the release does not hold the order again');
check('Declined' === $late->get_meta('_didit_aml')['status'] && false !== strpos(end($late->notes), 'released the Didit hold'), 'the result is still recorded, with a note saying why the order is not held');
check(false === Didit_Verify_Actions::add_hold_reason($late, 'identity') && '' === $late->get_meta(Didit_Verify_Actions::hold_key('identity')),
  'no check adds a hold reason after the release');

// The store releases from an order screen loaded before a screening recorded its reason.
$stale_release = new Didit_Test_Saving_Order(95, ['total' => 500]);
$stale_release->status = 'on-hold';
$stale_release->meta = ['_didit_held' => 'yes', '_didit_held_from' => 'processing', Didit_Verify_Actions::hold_key('identity') => 'yes'];
$screen_copy = clone $stale_release;
$stale_release->meta[Didit_Verify_Actions::hold_key('aml')] = 'flagged';
Didit_Verify_Actions::order_action_release($screen_copy);
check('processing' === $stale_release->status && [] === Didit_Verify_Actions::hold_reasons($stale_release) && 'yes' === $stale_release->get_meta('_didit_hold_released'),
  'releasing from a stale order screen releases the stored order and every reason recorded since');

/* ── Finding 2: two requests confirming the same session ── */

/** The options table, apart from the copy a request cached: enough for the locks and fresh reads. */
class Didit_Test_Options_Db {
  public $options = 'wp_options';
  public $rows = [];
  public function prepare($sql, ...$args) { return [$sql, $args]; }
  public function query($q) {
    list($sql, $args) = $q;
    if (0 === strpos($sql, 'INSERT IGNORE')) {
      if (isset($this->rows[$args[0]])) { return 0; }
      $this->rows[$args[0]] = $args[1];
      return 1;
    }
    if (0 === strpos($sql, 'UPDATE')) {
      if (($this->rows[$args[1]] ?? null) !== $args[2]) { return 0; }
      $this->rows[$args[1]] = $args[0];
      return 1;
    }
    if (0 === strpos($sql, 'DELETE')) {
      if (($this->rows[$args[0]] ?? null) !== $args[1]) { return 0; }
      unset($this->rows[$args[0]]);
      return 1;
    }
    return 0;
  }
  public function get_var($q) { return $this->rows[$q[1][0]] ?? null; }
}
$db = new Didit_Test_Options_Db();
$GLOBALS['wpdb'] = $db;
$session = '55555555-5555-4555-8555-000000000001';
$key = $plugin->session_key($session);
$record = ['owner' => str_repeat('a', 64), 'user_id' => 0, 'order_id' => 0, 'status' => 'In Review', 'event_timestamp' => 100,
  'placement' => 'checkout', 'workflow_id' => 'wf', 'session_kind' => 'user', 'session_id' => $session];
// Request A read the record (and the request cached it) before taking the lock ...
$opts[$key] = $record;
// ... while request B confirmed the approval and stored it.
$db->rows[$key] = array_merge($record, ['status' => 'Approved', 'event_timestamp' => 200]);
$GLOBALS['didit_test_actions'] = [];
check(true === $plugin->apply_confirmed_status($session, $record, 'Approved', 201), 'the second confirmation takes the session lock');
$completed = array_filter($GLOBALS['didit_test_actions'], function ($a) { return 'didit_verification_completed' === $a[0]; });
check([] === $completed, 'a second request confirming the same approval does not fire completion again');

// A session erased while its decision was being read is not written back.
$erased = '55555555-5555-4555-8555-000000000002';
$erased_key = $plugin->session_key($erased);
$opts[$erased_key] = array_merge($record, ['session_id' => $erased]);
$GLOBALS['didit_test_actions'] = [];
$plugin->apply_confirmed_status($erased, $opts[$erased_key], 'Approved', 300);
check(!isset($db->rows[$erased_key]) && 'In Review' === get_option($erased_key)['status'] && 100 === get_option($erased_key)['event_timestamp']
  && [] === $GLOBALS['didit_test_actions'],
  'a confirmation arriving after the session was erased stores nothing and fires nothing');
unset($GLOBALS['wpdb']);

/* ── Finding 7: in-flight work finishing after erasure ── */

$opts['didit_contact_phone'] = true;
$opts['didit_contact_email'] = true;
$_SERVER['REMOTE_ADDR'] = '198.51.100.70';
$GLOBALS['didit_test_current_user'] = 0;
$GLOBALS['didit_test_requests'] = [];
function contact_request($order, $channel, array $extra = []) {
  return new Didit_Test_Request(json_encode(array_merge(['order_id' => $order->get_id(), 'order_key' => $order->get_order_key(), 'channel' => $channel], $extra)));
}
// A code is sent while the order's Didit data is erased.
$sending = new Didit_Test_Order(87, ['email' => 'erase-me@example.test']);
$GLOBALS['didit_test_post_response'] = function ($url) use ($plugin, $sending) {
  didit_test_internal('erase_order_results', $sending);
  return ['response' => ['code' => 200], 'body' => json_encode(['status' => 'Success', 'request_id' => '77777777-7777-4777-8777-000000000087'])];
};
$sent = Didit_Verify_Actions::rest_contact_send(contact_request($sending, 'email'));
check(is_wp_error($sent) && '' === $sending->get_meta('_didit_email_sent_hash') && '' === $sending->get_meta('_didit_email_request_ids'),
  'a code sent while the order was erased leaves nothing on the order');
$deleted = array_map(function ($r) { return $r['url']; }, $GLOBALS['didit_test_requests']);
check(in_array('https://verification.didit.me/v3/session/77777777-7777-4777-8777-000000000087/delete/', $deleted, true),
  'and the check Didit stored for that send is deleted at Didit');

// A code is checked while the order's Didit data is erased.
$checking = new Didit_Test_Order(88, ['email' => 'check-me@example.test']);
$checking->meta['_didit_email_sent_hash'] = Didit_Verify_Actions::contact_hash('email', 'check-me@example.test');
$GLOBALS['didit_test_post_response'] = function () use ($checking) {
  didit_test_internal('erase_order_results', $checking);
  return ['response' => ['code' => 200], 'body' => json_encode(['status' => 'Approved', 'request_id' => '77777777-7777-4777-8777-000000000088'])];
};
$checked = Didit_Verify_Actions::rest_contact_check(contact_request($checking, 'email', ['code' => '123456']));
check(is_wp_error($checked) && '' === $checking->get_meta('_didit_email_status') && '' === $checking->get_meta('_didit_email_verified_hash'),
  'an approval arriving after the order was erased is not written back');

// Without erasure the send and the check record their result and the Didit ID.
$normal = new Didit_Test_Order(89, ['email' => 'keep@example.test']);
$GLOBALS['didit_test_post_response'] = function ($url) {
  $status = false !== strpos($url, '/send/') ? 'Success' : 'Approved';
  return ['response' => ['code' => 200], 'body' => json_encode(['status' => $status, 'request_id' => '77777777-7777-4777-8777-000000000089'])];
};
Didit_Verify_Actions::rest_contact_send(contact_request($normal, 'email'));
Didit_Verify_Actions::rest_contact_check(contact_request($normal, 'email', ['code' => '123456']));
check('Approved' === $normal->get_meta('_didit_email_status') && ['77777777-7777-4777-8777-000000000089'] === $normal->get_meta('_didit_email_request_ids')
  && '' === $normal->get_meta('_didit_email_in_flight'), 'a normal send and check record the approval and the Didit ID, and clear the in-flight mark');

// A screening finishing after erasure: nothing written, and its Didit screening deleted.
$GLOBALS['didit_test_requests'] = [];
$late_screen = new Didit_Test_Order(90, ['total' => 500]);
$late_screen->meta['_didit_aml_requested'] = 'yes';
$GLOBALS['didit_test_post_response'] = function () use ($late_screen) {
  didit_test_internal('erase_order_results', $late_screen);
  return ['response' => ['code' => 200], 'body' => json_encode(['request_id' => '33333333-3333-4333-8333-000000000090', 'aml' => ['status' => 'Declined']])];
};
Didit_Verify_Actions::screen_order(90);
check([] === $late_screen->meta && [] === array_filter($late_screen->notes), 'a screening finishing after erasure writes no result, note or hold');
check(in_array('https://verification.didit.me/v3/session/33333333-3333-4333-8333-000000000090/delete/', array_column($GLOBALS['didit_test_requests'], 'url'), true),
  'and the screening Didit stored is deleted at Didit');

// Erasure writes under the order lock, the one result writers take.
$erasing = new Didit_Test_Saving_Order(91);
$erasing->meta = ['_didit_status' => 'Approved'];
$erase_locked = null;
$erasing->on_save = function () use (&$erase_locked) { $erase_locked = lock_held(91); };
didit_test_internal('erase_order_results', $erasing);
check(true === $erase_locked && [] === $erasing->meta && !lock_held(91), 'erasure removes the order\'s results while holding the order lock');

/* ── Finding 6: the guest checkout exception ── */

$GLOBALS['didit_test_current_user'] = 0;
$opts['didit_require_login'] = true;
$opts['didit_wc_mode'] = 'checkout';
$opts['didit_wc_scope'] = 'all';
$opts['didit_placements'] = ['checkout' => 'wf-checkout'];
$opts['didit_workflow_id'] = 'wf-checkout';
if (!class_exists('WooCommerce')) { class WooCommerce {} }
$permission = function (array $body) use ($plugin) {
  return $plugin->rest_check_permission(new Didit_Test_Request(json_encode($body), ['X-WP-Nonce' => 'test-nonce-wp_rest']));
};
check(true === $permission(['placement' => 'checkout']), 'a guest with a cart that needs checking can start the checkout verification');
foreach (['default', 'my_account', 'business'] as $placement) {
  $refused = $permission(['placement' => $placement]);
  check(is_wp_error($refused) && 401 === $refused->get_error_data()['status'], "the guest checkout exception does not open the $placement placement");
}
$refused = $permission([]);
check(is_wp_error($refused), 'a request naming no placement is not taken for checkout');
$stored_acct = '66666666-6666-4666-8666-000000000001';
$_COOKIE['didit_verification_owner'] = str_repeat('6', 64);
$plugin->store_session($stored_acct, ['owner' => hash('sha256', str_repeat('6', 64)), 'user_id' => 0, 'order_id' => 0, 'status' => 'Not Started', 'placement' => 'default']);
$refused = $plugin->rest_check_verify_permission(new Didit_Test_Request(json_encode(['type' => 'completed', 'sessionId' => $stored_acct]), ['X-WP-Nonce' => 'test-nonce-wp_rest']));
check(is_wp_error($refused), 'a guest cannot confirm a session of another placement because the cart needs checking');

/* ── Finding 1: checkout after a second hosted redirect ── */

$_COOKIE['didit_verification_owner'] = str_repeat('1', 64);
$GLOBALS['didit_test_transients'] = [];
$checkout_session = '11111111-aaaa-4aaa-8aaa-000000000001';
$GLOBALS['didit_test_post_response'] = function () use ($checkout_session) {
  return ['response' => ['code' => 201], 'body' => json_encode(['session_id' => $checkout_session, 'url' => 'https://verify.didit.me/session/x'])];
};
$GLOBALS['didit_test_api_response'] = function ($url) {
  preg_match('#/session/([^/]+)/decision/#', $url, $m);
  return ['response' => ['code' => 200], 'body' => json_encode(['session_id' => rawurldecode($m[1]), 'status' => 'Approved', 'workflow_id' => 'wf-checkout', 'session_kind' => 'user'])];
};
$created = $plugin->rest_create_session(new Didit_Test_Request(json_encode(['placement' => 'checkout', 'return_url' => 'https://example.test/checkout/'])));
check($checkout_session === ($created['sessionId'] ?? ''), 'the checkout verification starts');
// First return from the hosted page: the checkout is confirmed in the browser.
$plugin->confirm_session($checkout_session);
// Second hosted redirect (registration) and return: the checkout page reloads and its field is empty.
$_POST = ['didit_session_id' => ''];
$GLOBALS['didit_test_notices'] = [];
$plugin->wc_validate_checkout();
check([] === $GLOBALS['didit_test_notices'], 'after a second redirect the classic checkout still finds this browser\'s approved checkout session');
ob_start();
$plugin->wc_checkout_field();
$html = ob_get_clean();
check(false !== strpos($html, 'didit-verified') && false !== strpos($html, 'data-session-id="' . $checkout_session . '"')
  && false !== strpos($html, 'name="didit_session_id" id="didit_session_id" value="' . $checkout_session . '"'),
  'the reloaded classic checkout shows the verification as done and carries its session');
$block = $plugin->wc_block_checkout_field('<div>actions</div>');
check(false !== strpos($block, 'data-session-id="' . $checkout_session . '"'), 'the block checkout button carries the session for the script to send');
$placed = new Didit_Test_Order(92);
$plugin->wc_save_order_meta(92);
check($checkout_session === $placed->get_meta('_didit_session_id') && 'Approved' === $placed->get_meta('_didit_status'),
  'the order placed after the second redirect carries the checkout approval');
check('' === $plugin->visitor_checkout_approval(), 'once an order used it, the approval is not offered again');
// Another browser's empty field finds nothing.
$_COOKIE['didit_verification_owner'] = str_repeat('2', 64);
$GLOBALS['didit_test_notices'] = [];
$plugin->wc_validate_checkout();
check(1 === count($GLOBALS['didit_test_notices']), 'another browser without a checkout approval is still asked to verify');

// Block checkout: the order is placed through the Store API with no session in its data.
if (!class_exists('WP_REST_Server')) {
  class WP_REST_Server { public static function get_raw_data() { return $GLOBALS['didit_test_raw_body']; } }
}
$_COOKIE['didit_verification_owner'] = str_repeat('3', 64);
$block_session = '11111111-aaaa-4aaa-8aaa-000000000003';
$GLOBALS['didit_test_post_response'] = function () use ($block_session) {
  return ['response' => ['code' => 201], 'body' => json_encode(['session_id' => $block_session, 'url' => 'https://verify.didit.me/session/y'])];
};
$GLOBALS['didit_test_transients'] = [];
$plugin->rest_create_session(new Didit_Test_Request(json_encode(['placement' => 'checkout'])));
$plugin->confirm_session($block_session);
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/wc/store/v1/checkout']];
$GLOBALS['didit_test_raw_body'] = json_encode(['extensions' => []]);
check(null === $plugin->wc_block_validate_checkout(null), 'after a second redirect the block checkout still finds this browser\'s approved checkout session');
$block_order = new Didit_Test_Order(94);
$plugin->wc_block_save_order_meta($block_order);
check($block_session === $block_order->get_meta('_didit_session_id'), 'the block checkout order carries the checkout approval');

/* ── Finding 9: Didit's eraser runs before WooCommerce's ── */

$wc_eraser = ['eraser_friendly_name' => 'WooCommerce Customer Orders', 'callback' => function ($email, $page) {
  foreach ($GLOBALS['didit_test_orders'] as $order) {
    if ($order->get_billing_email() === $email) { $order->data['email'] = 'deleted@site.invalid'; }
  }
  return ['items_removed' => true, 'items_retained' => false, 'messages' => [], 'done' => true];
}];
$erasers = $plugin->register_eraser(['woocommerce-customer-orders' => $wc_eraser]);
check(['didit-verify', 'woocommerce-customer-orders'] === array_keys($erasers), 'Didit\'s eraser comes first in the list WordPress runs in order');
$guest_order = new Didit_Test_Order(93, ['email' => 'guest-erase@example.test', 'customer_id' => 0]);
$guest_order->meta = ['_didit_status' => 'Approved', '_didit_report' => ['checks' => []], '_billing_note' => 'merchant'];
foreach ($erasers as $eraser) {
  call_user_func($eraser['callback'], 'guest-erase@example.test', 1);
}
check(['_billing_note' => 'merchant'] === $guest_order->meta, 'the guest order\'s Didit results are erased before WooCommerce anonymises its email');

echo $GLOBALS['didit_test_passed'] . " passed\n";
