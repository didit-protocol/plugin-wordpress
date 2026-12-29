<?php
/** Guest ownership through session creation, resume and WooCommerce checkout. */
require __DIR__ . '/wp-stubs-features.php';
require __DIR__ . '/../didit-verify.php';

class WooCommerce {}
class WP_REST_Server {
  public static function get_raw_data() { return $GLOBALS['didit_test_raw_body']; }
}

$plugin = Didit_Verify::init();
$opts = &$GLOBALS['didit_test_options'];
$opts['didit_api_key'] = 'test-only-key';
$opts['didit_workflow_id'] = 'wf-checkout';
$opts['didit_placements'] = ['checkout' => 'wf-checkout'];
$opts['didit_wc_mode'] = 'checkout';
$opts['didit_wc_scope'] = 'all';
$opts['didit_vendor_data_prefix'] = 'shop-';
$GLOBALS['didit_test_current_user'] = 0;
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$_SERVER['REQUEST_METHOD'] = 'POST';
$GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/wc/store/v1/checkout']];

// The provider returns the same open session for an identical workflow and vendor.
$sessions = [];
$approved = [];
$GLOBALS['didit_test_post_response'] = function ($url, $args) use (&$sessions, &$approved) {
  $body = json_decode($args['body'], true);
  $key = $body['workflow_id'] . '|' . $body['vendor_data'];
  if (!isset($sessions[$key]) || isset($approved[$sessions[$key]])) {
    $sessions[$key] = sprintf('11111111-aaaa-4aaa-8aaa-%012d', count($GLOBALS['didit_test_api_posts']));
  }
  $id = $sessions[$key];
  return ['response' => ['code' => 201], 'body' => json_encode([
    'session_id' => $id, 'url' => 'https://verify.didit.me/session/' . $id,
  ])];
};
$GLOBALS['didit_test_api_response'] = function ($url) use (&$approved) {
  preg_match('#/session/([^/]+)/decision/#', $url, $match);
  return ['response' => ['code' => 200], 'body' => json_encode([
    'session_id' => $match[1], 'workflow_id' => 'wf-checkout', 'session_kind' => 'user',
    'status' => isset($approved[$match[1]]) ? 'Approved' : 'Not Started',
  ])];
};

function start_checkout($cookie) {
  $_COOKIE['didit_verification_owner'] = $cookie;
  $result = Didit_Verify::init()->rest_create_session(new Didit_Test_Request('{"placement":"checkout"}'));
  check(is_array($result) && !empty($result['sessionId']) && !empty($result['url']), 'checkout session opened');
  return $result;
}

function checkout_allowed($route, $id) {
  $plugin = Didit_Verify::init();
  if ('block' === $route) {
    $request = new Didit_Test_Request(json_encode(['extensions' => ['didit-verify' => ['sessionId' => $id]]]));
    try {
      $plugin->wc_block_validate_checkout(new Didit_Test_Order(999), $request);
      return true;
    } catch (\Throwable $e) {
      return false;
    }
  }
  $_POST = ['didit_session_id' => $id];
  $GLOBALS['didit_test_notices'] = [];
  $plugin->wc_validate_checkout();
  return [] === $GLOBALS['didit_test_notices'];
}

$order_id = 100;
foreach (['user_id', 'custom'] as $mode) {
  $opts['didit_vendor_data_mode'] = $mode;
  foreach (['classic', 'block'] as $route) {
    $case = "$mode $route";
    $GLOBALS['didit_test_transients'] = [];
    $a = hash('sha256', $case . ' A');
    $b = hash('sha256', $case . ' B');
    $first = start_checkout($a);
    $second = start_checkout($b);
    check($first['sessionId'] !== $second['sessionId'] && $first['url'] !== $second['url'], "$case independent sessions and links");
    $post = end($GLOBALS['didit_test_api_posts']);
    $vendor = json_decode($post['args']['body'], true)['vendor_data'];
    check(0 === strpos($vendor, 'custom' === $mode ? 'shop-guest-' : 'guest-')
      && false === strpos($vendor, $b) && false === strpos($vendor, $plugin->verification_owner()), "$case opaque guest identifier");
    $posts = count($GLOBALS['didit_test_api_posts']);
    check($first === start_checkout($a) && $posts === count($GLOBALS['didit_test_api_posts']), "$case first owner resumes locally");
    delete_option($plugin->resume_key($plugin->verification_owner()));
    check($first === start_checkout($a) && $posts + 1 === count($GLOBALS['didit_test_api_posts']), "$case provider retry keeps the same identity");

    $approved[$first['sessionId']] = true;
    check('Approved' === $plugin->confirm_session($first['sessionId']), "$case first decision confirmed");
    $_COOKIE['didit_verification_owner'] = $b;
    check(!checkout_allowed($route, $first['sessionId']) && !checkout_allowed($route, $second['sessionId']),
      "$case second order still needs its own approval");

    foreach ([$a => $first['sessionId'], $b => $second['sessionId']] as $cookie => $id) {
      $_COOKIE['didit_verification_owner'] = $cookie;
      $approved[$id] = true;
      check(checkout_allowed($route, $id), "$case approved owner can check out");
      $order = new Didit_Test_Order(++$order_id);
      if ('block' === $route) {
        $plugin->wc_block_save_order_meta($order);
      } else {
        $plugin->wc_save_order_meta($order_id);
      }
      check($id === $order->get_meta('_didit_confirmed_session_id') && 'Approved' === $order->get_meta('_didit_status'),
        "$case order receives its own decision");
      check(!checkout_allowed($route, $id), "$case order consumes approval");
    }
  }
}

$opts['didit_wc_mode'] = 'after_purchase';
$opts['didit_wc_send_billing'] = false;
$GLOBALS['didit_test_transients'] = [];
$order = new Didit_Test_Order(200);
$request = new Didit_Test_Request(json_encode(['order_id' => 200, 'order_key' => $order->get_order_key()]));
$created = $plugin->rest_create_session($request);
$post = end($GLOBALS['didit_test_api_posts']);
check(is_array($created) && 'order-200' === json_decode($post['args']['body'], true)['vendor_data'], 'guest order keeps its identifier');
$_COOKIE['didit_verification_owner'] = str_repeat('f', 64);
check($created === $plugin->rest_create_session($request), 'order key resumes the same verification');

$GLOBALS['didit_test_current_user'] = 42;
foreach (['user_id' => 'wp-42', 'custom' => 'shop-42', 'user_email' => 'user42@example.test', 'none' => ''] as $mode => $expected) {
  $opts['didit_vendor_data_mode'] = $mode;
  check($expected === didit_test_internal('resolve_vendor_data', $plugin->verification_owner()), "$mode preserves logged-in identifier");
}
