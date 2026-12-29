<?php
/**
 * WooCommerce Store API (block checkout) verification gate.
 *
 * Simulates WordPress REST routing (including mixed-case routes, trailing-slash
 * query rest_route, _method and X-HTTP-Method-Override method overrides, and
 * Store API /batch subrequests) to ensure checkout verification is enforced
 * inside WooCommerce's Store API checkout lifecycle rather than on outer URL
 * text in rest_authentication_errors.
 *
 *   php tests/test-block-checkout-gate.php
 */

namespace Automattic\WooCommerce\StoreApi\Exceptions {
  if (!class_exists(RouteException::class)) {
    class RouteException extends \Exception {
      private $error_code;
      private $http_status_code;
      public function __construct($error_code, $message, $http_status_code = 400) {
        parent::__construct($message, (int) $http_status_code);
        $this->error_code = $error_code;
        $this->http_status_code = (int) $http_status_code;
      }
      public function getErrorCode() { return $this->error_code; }
    }
  }
}

namespace {
  require __DIR__ . '/wp-stubs-features.php';

  class WooCommerce {}
  class WP_REST_Server {
    public static function get_raw_data() { return $GLOBALS['didit_test_raw_body'] ?? ''; }
  }
  class Didit_Store_Api_Request {
    private $params;
    private $raw;
    public function __construct(array $params = [], string $raw = '') {
      $this->params = $params;
      $this->raw = $raw !== '' ? $raw : json_encode($params);
    }
    public function get_param($key) { return $this->params[$key] ?? null; }
    public function get_json_params() { return $this->params; }
    public function get_body() { return $this->raw; }
  }
  class Didit_Test_Order_Item {
    private $product_id;
    public function __construct($product_id) { $this->product_id = (int) $product_id; }
    public function get_product_id() { return $this->product_id; }
  }
  class Didit_Scoped_Order extends Didit_Test_Order {
    public $items = [];
    public function get_items() { return $this->items; }
  }

  $GLOBALS['didit_test_options']['didit_api_key'] = 'test-only-key';
  $GLOBALS['didit_test_options']['didit_workflow_id'] = 'wf-checkout';
  $GLOBALS['didit_test_options']['didit_placements'] = ['checkout' => 'wf-checkout'];
  $GLOBALS['didit_test_options']['didit_wc_mode'] = 'checkout';
  $GLOBALS['didit_test_options']['didit_wc_scope'] = 'all';

  require __DIR__ . '/../didit-verify.php';
  $plugin = Didit_Verify::init();
  $plugin->wc_hooks();

  $GLOBALS['didit_test_current_user'] = 0;
  $_SERVER['REMOTE_ADDR'] = '198.51.100.77';

  $approved = [];
  $session_seq = 0;
  $GLOBALS['didit_test_post_response'] = function () use (&$session_seq) {
    $session_seq++;
    $id = sprintf('22222222-bbbb-4bbb-8bbb-%012d', $session_seq);
    return ['response' => ['code' => 201], 'body' => json_encode([
      'session_id' => $id,
      'url' => 'https://verify.didit.me/session/' . $id,
    ])];
  };
  $GLOBALS['didit_test_api_response'] = function ($url) use (&$approved) {
    preg_match('#/session/([^/]+)/decision/#', $url, $match);
    return ['response' => ['code' => 200], 'body' => json_encode([
      'session_id' => $match[1],
      'workflow_id' => 'wf-checkout',
      'session_kind' => 'user',
      'status' => !empty($approved[$match[1]]) ? 'Approved' : 'Not Started',
    ])];
  };

  /**
   * Simulates WordPress REST authentication (outer request only) followed by
   * WooCommerce Store API Checkout::get_route_post_response() hooks.
   * Returns ['status' => int, 'code' => string, 'order' => ?Didit_Scoped_Order].
   */
  function dispatch_store_api_checkout(array $opts): array {
    $_SERVER['REQUEST_METHOD'] = $opts['outer_method'] ?? 'POST';
    $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => $opts['outer_route'] ?? '/wc/store/v1/checkout']];
    $GLOBALS['didit_test_raw_body'] = $opts['outer_raw_body'] ?? json_encode($opts['subrequest_body'] ?? []);

    // 1. WordPress runs rest_authentication_errors once for the outer HTTP request.
    $auth = null;
    foreach ($GLOBALS['didit_test_registered_filters']['rest_authentication_errors'] ?? [] as $entry) {
      $auth = call_user_func($entry[0], $auth);
    }
    if (is_wp_error($auth)) {
      $data = $auth->get_error_data();
      return ['status' => (int) ($data['status'] ?? 403), 'code' => $auth->get_error_code(), 'order' => null];
    }

    // 2. WordPress resolves route (case-insensitive, trailing-slash trimmed, method override / batch)
    //    and dispatches to WooCommerce Store API Checkout::get_route_post_response().
    $subrequests = $opts['batch_subrequests'] ?? [
      ['order' => $opts['order'] ?? new Didit_Scoped_Order(500), 'body' => $opts['subrequest_body'] ?? []],
    ];
    $results = [];
    foreach ($subrequests as $sub) {
      $order = $sub['order'];
      $req = new Didit_Store_Api_Request($sub['body']);
      try {
        foreach ($GLOBALS['didit_test_registered_actions']['woocommerce_store_api_checkout_update_order_from_request'] ?? [] as $entry) {
          call_user_func($entry[0], $order, $req);
        }
        foreach ($GLOBALS['didit_test_registered_actions']['woocommerce_store_api_checkout_order_processed'] ?? [] as $entry) {
          call_user_func($entry[0], $order);
        }
        $results[] = ['status' => 200, 'code' => '', 'order' => $order];
      } catch (\Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e) {
        $results[] = ['status' => $e->getCode(), 'code' => $e->getErrorCode(), 'order' => null];
      } catch (\Throwable $e) {
        $results[] = ['status' => (int) ($e->getCode() ?: 500), 'code' => 'exception', 'order' => null];
      }
    }
    return count($results) === 1 ? $results[0] : ['status' => 207, 'responses' => $results];
  }

  // Unverified anonymous shopper: control + all 6 reported bypass forms must be refused with 403.
  $_COOKIE['didit_verification_owner'] = str_repeat('a', 64);
  $unverified_cases = [
    'control: plain POST /wc/store/v1/checkout' => [
      'outer_method' => 'POST',
      'outer_route' => '/wc/store/v1/checkout',
    ],
    'bypass 1: capital letter /wc/store/v1/Checkout' => [
      'outer_method' => 'POST',
      'outer_route' => '/wc/store/v1/Checkout',
    ],
    'bypass 2: uppercase /wc/store/v1/CHECKOUT' => [
      'outer_method' => 'POST',
      'outer_route' => '/wc/store/v1/CHECKOUT',
    ],
    'bypass 3: trailing slash query rest_route /wc/store/v1/checkout/' => [
      'outer_method' => 'POST',
      'outer_route' => '/wc/store/v1/checkout/',
    ],
    'bypass 4: PUT with _method=POST' => [
      'outer_method' => 'PUT',
      'outer_route' => '/wc/store/v1/checkout',
    ],
    'bypass 5: PUT with X-HTTP-Method-Override: POST' => [
      'outer_method' => 'PUT',
      'outer_route' => '/wc/store/v1/checkout',
    ],
    'bypass 6: POST /wc/store/v1/batch wrapping POST /wc/store/v1/checkout' => [
      'outer_method' => 'POST',
      'outer_route' => '/wc/store/v1/batch',
      'outer_raw_body' => json_encode(['requests' => [['method' => 'POST', 'path' => '/wc/store/v1/checkout', 'body' => []]]]),
      'subrequest_body' => [],
    ],
  ];

  $oid = 500;
  foreach ($unverified_cases as $label => $case) {
    $case['order'] = new Didit_Scoped_Order(++$oid);
    $res = dispatch_store_api_checkout($case);
    check(
      403 === $res['status'] && 'didit_verification_required' === $res['code'],
      "$label is refused with 403 didit_verification_required (got {$res['status']} {$res['code']})"
    );
  }

  // Approved shopper: direct checkout AND batched checkout both succeed and attach session meta.
  $_COOKIE['didit_verification_owner'] = str_repeat('b', 64);
  $created = $plugin->rest_create_session(new Didit_Test_Request('{"placement":"checkout"}'));
  $sid1 = $created['sessionId'];
  $approved[$sid1] = true;
  $plugin->confirm_session($sid1);

  $direct_order = new Didit_Scoped_Order(++$oid);
  $direct_res = dispatch_store_api_checkout([
    'outer_method' => 'POST',
    'outer_route' => '/wc/store/v1/checkout',
    'order' => $direct_order,
    'subrequest_body' => ['extensions' => ['didit-verify' => ['sessionId' => $sid1]]],
  ]);
  check(200 === $direct_res['status'] && $sid1 === $direct_order->get_meta('_didit_confirmed_session_id'),
    'approved shopper passes direct Store API checkout and attaches session');

  // Batch with 2 checkout subrequests: 1st has valid session, 2nd tries to piggyback without verification.
  $_COOKIE['didit_verification_owner'] = str_repeat('c', 64);
  $GLOBALS['didit_test_transients'] = [];
  $created2 = $plugin->rest_create_session(new Didit_Test_Request('{"placement":"checkout"}'));
  $sid2 = $created2['sessionId'];
  $approved[$sid2] = true;
  $plugin->confirm_session($sid2);

  $batch_o1 = new Didit_Scoped_Order(++$oid);
  $batch_o2 = new Didit_Scoped_Order(++$oid);
  $batch_res = dispatch_store_api_checkout([
    'outer_method' => 'POST',
    'outer_route' => '/wc/store/v1/batch',
    'outer_raw_body' => json_encode(['requests' => [
      ['method' => 'POST', 'path' => '/wc/store/v1/checkout', 'body' => ['extensions' => ['didit-verify' => ['sessionId' => $sid2]]]],
      ['method' => 'POST', 'path' => '/wc/store/v1/checkout', 'body' => []],
    ]]),
    'batch_subrequests' => [
      ['order' => $batch_o1, 'body' => ['extensions' => ['didit-verify' => ['sessionId' => $sid2]]]],
      ['order' => $batch_o2, 'body' => []],
    ],
  ]);
  check(
    200 === $batch_res['responses'][0]['status'] && $sid2 === $batch_o1->get_meta('_didit_confirmed_session_id'),
    'approved shopper succeeds inside a Store API batch subrequest (reading extensions from subrequest, not outer raw body)'
  );
  check(
    403 === $batch_res['responses'][1]['status'] && 'didit_verification_required' === $batch_res['responses'][1]['code'],
    'second unverified subrequest in the same batch is refused and cannot reuse block_session_id'
  );

  // Defense-in-depth: wc_block_save_order_meta alone refuses an unverified order if validation never ran.
  $_COOKIE['didit_verification_owner'] = str_repeat('d', 64);
  $bypass_order = new Didit_Scoped_Order(++$oid);
  $blocked_direct = false;
  try {
    $plugin->wc_block_save_order_meta($bypass_order);
  } catch (\Automattic\WooCommerce\StoreApi\Exceptions\RouteException $e) {
    $blocked_direct = (403 === $e->getCode() && 'didit_verification_required' === $e->getErrorCode());
  }
  check($blocked_direct, 'wc_block_save_order_meta also refuses an unverified order when validation did not run');

  // Product scope: non-required product passes without verification; required product is refused.
  $GLOBALS['didit_test_options']['didit_wc_scope'] = 'include';
  $GLOBALS['didit_test_post_meta'][777]['_didit_verify'] = 'yes';
  $unscoped_order = new Didit_Scoped_Order(++$oid);
  $unscoped_order->items = [new Didit_Test_Order_Item(111)];
  $res_unscoped = dispatch_store_api_checkout(['order' => $unscoped_order]);
  check(200 === $res_unscoped['status'], 'unverified shopper can place a Store API order containing only non-required products');

  $scoped_order = new Didit_Scoped_Order(++$oid);
  $scoped_order->items = [new Didit_Test_Order_Item(777)];
  $res_scoped = dispatch_store_api_checkout(['order' => $scoped_order, 'outer_route' => '/wc/store/v1/CHECKOUT']);
  check(403 === $res_scoped['status'] && 'didit_verification_required' === $res_scoped['code'],
    'unverified shopper is refused for a required product even on uppercase /CHECKOUT');

  // Already-verified existing order (order-pay via Store API) is allowed without re-verifying.
  $already_verified = new Didit_Scoped_Order(++$oid);
  $already_verified->items = [new Didit_Test_Order_Item(777)];
  $already_verified->meta['_didit_session_id'] = $sid1;
  $already_verified->meta['_didit_confirmed_session_id'] = $sid1;
  $already_verified->meta['_didit_status'] = 'Approved';
  $res_paid = dispatch_store_api_checkout(['order' => $already_verified]);
  check(200 === $res_paid['status'], 'already-verified order passes Store API checkout retry');

  // Order-pay page: a draft order needs verification; every other order stays payable.
  // Runs the registered hook, so every case below also fails when nothing is hooked.
  $order_pay = function (Didit_Scoped_Order $order): bool {
    $GLOBALS['didit_test_notices'] = [];
    $hooked = $GLOBALS['didit_test_registered_actions']['woocommerce_before_pay_action'] ?? [];
    check([] !== $hooked, 'the order-pay action is checked');
    foreach ($hooked as $entry) {
      call_user_func($entry[0], $order);
    }
    return 0 === wc_notice_count('error');
  };
  $pay_order = function (string $status, int $product_id, array $meta = []) use (&$oid): Didit_Scoped_Order {
    $order = new Didit_Scoped_Order(++$oid);
    $order->status = $status;
    $order->items = [new Didit_Test_Order_Item($product_id)];
    $order->meta = $meta;
    return $order;
  };
  $order_pay_refused = function (string $status, int $product_id, array $meta = []) use ($order_pay, $pay_order): bool {
    return !$order_pay($pay_order($status, $product_id, $meta));
  };
  $verified_meta = [
    '_didit_session_id' => $sid1,
    '_didit_confirmed_session_id' => $sid1,
    '_didit_status' => 'Approved',
  ];
  check($order_pay_refused('checkout-draft', 777), 'order-pay refuses a draft order that still needs verification');
  check(!$order_pay_refused('checkout-draft', 777, $verified_meta), 'order-pay accepts a draft order that is already verified');
  check(!$order_pay_refused('checkout-draft', 111), 'order-pay accepts a draft order with only non-required products');
  check(!$order_pay_refused('pending', 777), 'order-pay accepts an order created by the shop');
  check(!$order_pay_refused('failed', 777), 'order-pay accepts a retry after a failed payment');

  // A shopper who verified in this browser pays a draft order without a second check.
  $verify_browser = function (string $seed) use ($plugin, &$approved): string {
    $_COOKIE['didit_verification_owner'] = str_repeat($seed, 64);
    $GLOBALS['didit_test_transients'] = [];
    $created = $plugin->rest_create_session(new Didit_Test_Request('{"placement":"checkout"}'));
    $approved[$created['sessionId']] = true;
    $plugin->confirm_session($created['sessionId']);
    return $created['sessionId'];
  };
  $sid3 = $verify_browser('e');
  $draft = $pay_order('checkout-draft', 777);
  check($order_pay($draft) && $sid3 === $draft->get_meta('_didit_confirmed_session_id') && 'Approved' === $draft->get_meta('_didit_status'),
    'order-pay accepts a draft order of a shopper who verified in this browser and records the verification on it');
  check($order_pay($draft), 'and accepts it again when the payment is retried');
  check($order_pay_refused('checkout-draft', 777), 'the same verification does not pay a second draft order');
  $approved[$verify_browser('f')] = false;
  check($order_pay_refused('checkout-draft', 777), 'order-pay refuses when Didit no longer approves the verification of this browser');

  // The page itself: neither the payment form nor a gateway's receipt page is shown for
  // a draft order that skipped checkout.
  $page_payable = function (Didit_Scoped_Order $order, bool $form): bool {
    $_GET = $form ? ['pay_for_order' => 'true'] : [];
    $GLOBALS['didit_test_registered_filters']['woocommerce_order_needs_payment'] = [];
    foreach ($GLOBALS['didit_test_registered_actions']['before_woocommerce_pay'] ?? [] as $entry) {
      call_user_func($entry[0]);
    }
    $hooked = $GLOBALS['didit_test_registered_filters']['woocommerce_order_needs_payment'];
    check([] !== $hooked, 'the order-pay page is checked');
    $payable = true;
    foreach ($hooked as $entry) {
      $payable = call_user_func($entry[0], $payable, $order);
    }
    $_GET = [];
    return (bool) $payable;
  };
  $_COOKIE['didit_verification_owner'] = str_repeat('0', 64);
  check(!$page_payable($pay_order('checkout-draft', 777), false), 'the receipt page is not shown for an unverified draft order');
  check(!$page_payable($pay_order('checkout-draft', 777), true), 'the payment form is not shown for an unverified draft order');
  check($page_payable($pay_order('checkout-draft', 777, $verified_meta), false), 'the receipt page is shown for a verified draft order');
  check($page_payable($pay_order('checkout-draft', 111), false), 'the receipt page is shown for a draft order with only non-required products');
  check($page_payable($pay_order('pending', 777), false) && $page_payable($pay_order('failed', 777), true), 'the page is unchanged for every other order');
  $verify_browser('1');
  check($page_payable($pay_order('checkout-draft', 777), true), 'the payment form is shown to a shopper who verified in this browser');
  check(!$page_payable($pay_order('checkout-draft', 777), false), 'the receipt page waits until that verification is on the order');

  // Verification after purchase: a draft order is marked like an order placed at checkout.
  $GLOBALS['didit_test_options']['didit_wc_mode'] = 'after_purchase';
  $GLOBALS['didit_test_options']['didit_wc_hold'] = true;
  $GLOBALS['didit_test_registered_actions'] = [];
  $plugin->wc_hooks();
  $draft = $pay_order('checkout-draft', 777);
  check($page_payable($draft, true) && !$page_payable($draft, false), 'after purchase: a draft order starts at the payment form');
  check($order_pay($draft) && 'yes' === $draft->get_meta('_didit_requires_verification') && ['identity'] === Didit_Verify_Actions::hold_reasons($draft),
    'after purchase: a draft order paid on the order-pay page is marked and held for verification');
  check($page_payable($draft, false), 'after purchase: the receipt page follows once the order is marked');
  foreach ([['pending', 777], ['checkout-draft', 111]] as $case) {
    $other = $pay_order(...$case);
    check($order_pay($other) && [] === $other->meta, "after purchase: a {$case[0]} order with product {$case[1]} is left alone");
  }

  // AML screening also starts for a draft order, but not for one that was refused.
  $GLOBALS['didit_test_options']['didit_wc_mode'] = 'off';
  $GLOBALS['didit_test_options']['didit_aml_enabled'] = true;
  $GLOBALS['didit_test_options']['didit_aml_hold'] = true;
  $GLOBALS['didit_test_registered_actions'] = [];
  $plugin->wc_hooks();
  Didit_Verify_Actions::wc_hooks();
  $draft = $pay_order('checkout-draft', 777);
  check($order_pay($draft) && ['aml'] === Didit_Verify_Actions::hold_reasons($draft), 'a draft order paid on the order-pay page is screened');
  $pending = $pay_order('pending', 777);
  check($order_pay($pending) && [] === $pending->meta, 'an order in another status is not screened again');
  $GLOBALS['didit_test_options']['didit_wc_mode'] = 'checkout';
  $GLOBALS['didit_test_registered_actions'] = [];
  $plugin->wc_hooks();
  Didit_Verify_Actions::wc_hooks();
  $_COOKIE['didit_verification_owner'] = str_repeat('0', 64);
  $draft = $pay_order('checkout-draft', 777);
  check(!$order_pay($draft) && '' === $draft->get_meta('_didit_aml_requested'), 'a refused draft order is not screened');

  echo $GLOBALS['didit_test_passed'] . " passed\n";
}
