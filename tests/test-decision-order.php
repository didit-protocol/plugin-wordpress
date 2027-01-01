<?php
/**
 * The newest decision of a session is the one stored, whatever the clocks of the shop
 * and of Didit say and in whichever order two requests finish.
 *
 *   php tests/test-decision-order.php
 */

require __DIR__ . '/wp-stubs-features.php';
require __DIR__ . '/../didit-verify.php';

$passed = 0;
$failed = 0;
function expect($condition, $label) {
  global $passed, $failed;
  $condition ? $passed++ : $failed++;
  echo ($condition ? 'PASS ' : 'FAIL ') . $label . "\n";
}

const SECRET = 'test-only-webhook-secret';
$_COOKIE['didit_verification_owner'] = str_repeat('a', 64);
$GLOBALS['didit_test_options']['didit_api_key'] = 'test-only-key';
$GLOBALS['didit_test_options']['didit_webhook_secret'] = SECRET;
$GLOBALS['didit_test_options']['didit_workflow_id'] = 'wf';

/** A session of user 42, not decided yet. */
function new_session(array $fields = []): string {
  static $number = 0;
  $id = sprintf('66666666-6666-4666-8666-%012d', ++$number);
  didit_test_internal('store_session', $id, array_merge(['owner' => hash('sha256', $_COOKIE['didit_verification_owner']), 'user_id' => 42,
    'order_id' => 0, 'event_timestamp' => 0, 'consumed_order_id' => 0, 'status' => 'In Progress', 'workflow_id' => 'wf',
    'placement' => 'default', 'url' => 'https://verify.didit.me/session/test'], $fields));
  $GLOBALS['didit_test_user_meta'] = ['42|_didit_pending_session_id' => $id];
  $GLOBALS['didit_test_api_calls'] = [];
  return $id;
}
function decision($id, $status, $answered_at = null) {
  return ['response' => ['code' => 200], 'headers' => ['date' => gmdate('D, d M Y H:i:s', $answered_at ?: time()) . ' GMT'], 'body' => json_encode(['session_id' => $id, 'session_kind' => 'user', 'status' => $status, 'workflow_id' => 'wf'])];
}
/** Didit's answers in the order they are asked for; the last one repeats. A callable runs during its read. */
function didit_answers(...$answers) {
  $GLOBALS['didit_test_api_response'] = function () use (&$answers) {
    $answer = count($answers) > 1 ? array_shift($answers) : $answers[0];
    return $answer instanceof Closure ? $answer() : $answer;
  };
}
function browser_check($id) {
  return Didit_Verify::init()->rest_save_verification(new Didit_Test_Request(json_encode(['type' => 'completed', 'sessionId' => $id])));
}
function delivery($id, $status, $timestamp) {
  $body = json_encode(['session_id' => $id, 'session_kind' => 'user', 'status' => $status, 'timestamp' => $timestamp, 'webhook_type' => 'status.updated']);
  return Didit_Verify::init()->rest_webhook(new Didit_Test_Request($body, ['X-Signature' => hash_hmac('sha256', $body, SECRET)]));
}
function status_of($id) { return didit_test_internal('stored_session', $id)['status']; }
function verified() { return Didit_Verify::init()->is_user_verified(42); }
function is_503($response) { return is_wp_error($response) && 503 === $response->get_error_data()['status']; }

// The shop's clock runs two minutes ahead of Didit's event time.
$id = new_session();
didit_answers(decision($id, 'Approved'));
browser_check($id);
expect('Approved' === status_of($id) && verified(), 'a browser check records the approval');
didit_answers(decision($id, 'Declined'));
delivery($id, 'Declined', time() - 120);
expect('Declined' === status_of($id) && !verified(), 'shop clock ahead: a later delivery is recorded');

// The shop's clock runs two minutes behind.
$id = new_session();
didit_answers(decision($id, 'Approved'));
delivery($id, 'Approved', time() + 120);
didit_answers(decision($id, 'Declined'));
$result = browser_check($id);
expect('Declined' === status_of($id) && !verified(), 'shop clock behind: a later browser check is recorded');
expect(is_array($result) && 'Declined' === $result['status'], 'and the browser is told the recorded status');

// Equal clocks: a delivery lands while a browser check is still reading.
$id = new_session();
didit_answers(function () use ($id) {
  didit_answers(decision($id, 'Declined'));
  delivery($id, 'Declined', time());
  return decision($id, 'Approved');
});
$result = browser_check($id);
expect('Declined' === status_of($id) && !verified(), 'a delivery that lands during a slow browser check stays recorded');
expect(is_array($result) && 'Declined' === $result['status'], 'and the slow browser check answers with it');
expect(3 === count($GLOBALS['didit_test_api_calls']), 'the slow browser check asks Didit once more');

// The reverse: a browser check finishes while a delivery is still reading.
$id = new_session();
didit_answers(function () use ($id) {
  didit_answers(decision($id, 'Declined'));
  browser_check($id);
  return decision($id, 'Approved');
});
delivery($id, 'Approved', time() + 1);
expect('Declined' === status_of($id) && !verified(), 'a browser check that finishes during a slow delivery stays recorded');

// The slow read holds the newer decision: it is recorded although another request wrote first.
$id = new_session();
didit_answers(function () use ($id) {
  didit_answers(decision($id, 'Approved'));
  delivery($id, 'Approved', time() + 1);
  didit_answers(decision($id, 'Declined'));
  return decision($id, 'Declined');
});
browser_check($id);
expect('Declined' === status_of($id) && !verified(), 'a slow read with the newer decision is recorded');

// Reopening a session asks Didit too.
$id = new_session();
$GLOBALS['didit_test_options'][Didit_Verify::init()->resume_key(didit_test_internal('verification_owner'))] = $id;
didit_answers(function () use ($id) {
  didit_answers(decision($id, 'Approved'));
  delivery($id, 'Approved', time());
  return decision($id, 'Expired');
});
expect(null === didit_test_internal('resumable_session'), 'a session decided meanwhile is not reopened');
expect('Approved' === status_of($id), 'a delivery that lands while a session is reopened stays recorded');

// So does the workflow lookup of a session from before 0.4.0, also when its read fails.
foreach (['answers' => true, 'fails' => false] as $how => $answers) {
  $id = new_session(['status' => 'Approved', 'workflow_id' => '', 'event_timestamp' => 1]);
  didit_answers(function () use ($id, $answers) {
    didit_answers(decision($id, 'Declined'));
    delivery($id, 'Declined', time());
    return $answers ? decision($id, 'Approved') : new WP_Error('offline');
  });
  Didit_Verify::init()->session_workflow($id, didit_test_internal('stored_session', $id));
  expect('Declined' === status_of($id), "a delivery that lands during a workflow lookup that $how stays recorded");
}

// Didit cannot be read: the signed delivery alone withdraws an approval.
$id = new_session();
didit_answers(decision($id, 'Approved', time() - 121));
browser_check($id);
didit_answers(new WP_Error('offline'));
expect(is_503(delivery($id, 'Declined', time() - 120)) && 'Declined' === status_of($id) && !verified(),
  'shop clock ahead: a delivery whose decision cannot be read still withdraws the approval and is retried');

// Two deliveries carry Didit's own time, so they are compared with each other.
$id = new_session();
didit_answers(decision($id, 'Approved'));
delivery($id, 'Approved', time());
didit_answers(new WP_Error('offline'));
expect(is_503(delivery($id, 'Declined', time() - 60)) && 'Approved' === status_of($id),
  'a delivery older than the last one is not applied without the decision');

// The session changes during every read: nothing is overwritten and the caller retries.
$id = new_session();
$depth = 0;
$GLOBALS['didit_test_api_response'] = function () use ($id, &$depth) {
  if (0 === $depth) {
    $depth++;
    delivery($id, 'Declined', time());
    $depth--;
    return decision($id, 'Approved');
  }
  return decision($id, 'Declined');
};
expect(is_503(browser_check($id)) && 'Declined' === status_of($id), 'a session that keeps changing is left as recorded and the check is retried');
expect(6 === count($GLOBALS['didit_test_api_calls']), 'Didit is asked at most three times per check');

// An order already in processing keeps its status; only its verification status follows.
$order = new Didit_Test_Order(501);
$id = new_session(['user_id' => 0, 'order_id' => 501]);
$order->update_meta_data('_didit_session_id', $id);
didit_answers(decision($id, 'Approved'));
Didit_Verify::init()->confirm_session($id, $order);
didit_answers(decision($id, 'Declined'));
delivery($id, 'Declined', time() - 120);
expect('Declined' === $order->get_meta('_didit_status') && 'processing' === $order->status, 'an order in processing records the later status and stays in processing');

/* ── A decline that follows an approval is the status kept ── */

// The shop's clock runs two seconds ahead.
foreach (['read' => true, 'not read' => false] as $how => $readable) {
  $id = new_session();
  didit_answers(decision($id, 'Approved'));
  browser_check($id);
  didit_answers($readable ? decision($id, 'Declined') : new WP_Error('offline'));
  delivery($id, 'Declined', time() - 2);
  expect('Declined' === status_of($id) && !verified(), "shop clock two seconds ahead: the later decline is recorded, its decision $how");
}

// Equal clocks and a slow browser check; the decline arrives after it.
foreach (['read' => true, 'not read' => false] as $how => $readable) {
  $id = new_session();
  $sent = 0;
  didit_answers(function () use ($id, &$sent) {
    $sent = time();
    sleep(2);
    return decision($id, 'Approved');
  });
  browser_check($id);
  didit_answers($readable ? decision($id, 'Declined') : new WP_Error('offline'));
  delivery($id, 'Declined', $sent);
  expect('Declined' === status_of($id) && !verified(), "slow browser check: a decline that arrives after it is recorded, its decision $how");
}

// The decline arrives during the browser check.
$id = new_session();
didit_answers(function () use ($id) {
  didit_answers(decision($id, 'Declined'));
  delivery($id, 'Declined', time());
  return decision($id, 'Approved');
});
browser_check($id);
expect('Declined' === status_of($id) && !verified(), 'a decline that arrives during the browser check is kept');

/* ── Didit cannot be read ── */

// The shop's clock says nothing here: Didit's own answer time is compared with the delivery's.
$id = new_session();
didit_answers(decision($id, 'Approved'));
browser_check($id);
didit_answers(new WP_Error('offline'));
expect(is_503(delivery($id, 'In Review', time() - 60)) && verified(), 'a delivery sent before Didit\'s last answer does not withdraw the approval, and is retried');
expect(is_503(delivery($id, 'In Review', time() + 1)) && !verified(), 'a delivery sent after it does');

// Without Didit's answer time the delivery is applied.
$id = new_session();
$undated = decision($id, 'Approved');
unset($undated['headers']);
didit_answers($undated);
browser_check($id);
didit_answers(new WP_Error('offline'));
delivery($id, 'In Review', time() - 60);
expect(!verified(), 'after an answer without a time the next delivery is applied');

// A session stored by an earlier version carries the time of the shop's clock.
$id = new_session(['status' => 'Approved', 'session_kind' => 'user', 'event_timestamp' => time() + 120]);
$GLOBALS['didit_test_user_meta']['42|_didit_session_id'] = $GLOBALS['didit_test_user_meta']['42|_didit_confirmed_session_id'] = $id;
expect(verified(), 'an approval stored by an earlier version still counts');
didit_answers(new WP_Error('offline'));
delivery($id, 'Declined', time());
expect('Declined' === status_of($id) && !verified(), 'a session stored by an earlier version accepts the next delivery whatever its stored time');

// A workflow lookup that could not record its answer is asked again, not an hour later.
$id = new_session(['status' => 'Approved', 'workflow_id' => '']);
$changes = 0;
$touch = function () use ($id, &$changes) {
  $stored = didit_test_internal('stored_session', $id);
  didit_test_internal('store_session', $id, array_merge($stored, ['revision' => (string) ++$changes]));
  return decision($id, 'Approved');
};
$GLOBALS['didit_test_api_response'] = $touch;
Didit_Verify::init()->session_workflow($id, didit_test_internal('stored_session', $id));
didit_answers(decision($id, 'Approved'));
expect('wf' === Didit_Verify::init()->session_workflow($id, didit_test_internal('stored_session', $id)), 'a workflow lookup that kept changing is repeated on the next request');

/* ── A session that is being used for an order or an account ── */

if (!function_exists('maybe_unserialize')) {
  function maybe_unserialize($value) { return $value; }
}
/** The options table as other requests see it, apart from the copies this request cached. */
class Didit_Test_Shared_Options {
  public $options = 'wp_options';
  public $rows = [];
  public function prepare($sql, ...$args) { return [$sql, $args]; }
  public function get_var($q) { return $this->rows[$q[1][0]] ?? null; }
  public function query($q) {
    list($sql, $args) = $q;
    if (0 === strpos($sql, 'INSERT IGNORE') && !isset($this->rows[$args[0]])) {
      $this->rows[$args[0]] = $args[1];
      return 1;
    }
    if (0 === strpos($sql, 'DELETE') && ($this->rows[$args[0]] ?? null) === $args[1]) {
      unset($this->rows[$args[0]]);
      return 1;
    }
    return 0;
  }
}
class Didit_Test_Placed_Order extends Didit_Test_Order {
  public $status = 'pending';
  public $on_save = null;
  public $existed = false;
  public function set_status($status) { $this->status = $status; }
  public function save() { if ($this->on_save) { ($this->on_save)(); } }
}
$plugin = Didit_Verify::init();
$GLOBALS['didit_test_options']['didit_wc_mode'] = 'checkout';
$GLOBALS['didit_test_options']['didit_placements'] = ['checkout' => 'wf', 'registration' => 'wf'];
$GLOBALS['didit_test_options']['didit_registration_enabled'] = true;
$GLOBALS['didit_test_options']['users_can_register'] = true;
$GLOBALS['didit_test_current_user'] = 0;

/** Another request stores this status after the current one read the session. */
function lands_elsewhere($id, $status) {
  $GLOBALS['wpdb'] = new Didit_Test_Shared_Options();
  $GLOBALS['wpdb']->rows[Didit_Verify::init()->session_key($id)] = array_merge(didit_test_internal('stored_session', $id), ['status' => $status, 'revision' => 'elsewhere']);
}
/** What WooCommerce announces while it places an order. */
function fires($hook, ...$args) {
  foreach ($GLOBALS['didit_test_registered_actions'][$hook] ?? [] as $entry) { call_user_func_array($entry[0], $args); }
}
$plugin->wc_hooks();
$place = [
  'classic checkout' => function ($order, $id, $between) use ($plugin) {
    $_POST = ['didit_session_id' => $id];
    $plugin->wc_validate_checkout();
    $between();
    fires($order->existed ? 'woocommerce_resume_order' : 'woocommerce_new_order', $order->get_id());
    $plugin->wc_save_order_meta($order->get_id());
  },
  'block checkout' => function ($order, $id, $between) use ($plugin) {
    $plugin->wc_block_validate_checkout($order, ['extensions' => ['didit-verify' => ['sessionId' => $id]]]);
    $between();
    $plugin->wc_block_save_order_meta($order);
  },
];
$number = 600;
foreach ($place as $where => $run) {
  $id = new_session(['user_id' => 0, 'placement' => 'checkout']);
  didit_answers(decision($id, 'Approved'));
  $order = new Didit_Test_Placed_Order(++$number);
  $refused = false;
  try {
    $run($order, $id, function () use ($id) { lands_elsewhere($id, 'Declined'); });
  } catch (Throwable $e) {
    $refused = true;
  }
  unset($GLOBALS['wpdb']);
  expect($refused, "$where: an approval that ended after validation stops the payment");
  expect('' === $order->get_meta('_didit_confirmed_session_id'), "$where: and the order is not marked approved");
  expect(empty(didit_test_internal('stored_session', $id)['consumed_order_id']), "$where: and the later status is not overwritten");
  if ('classic checkout' === $where) {
    expect('checkout-draft' === $order->status, "$where: the refused order stays a draft, which the order-pay page checks");
  }

  $id = new_session(['user_id' => 0, 'placement' => 'checkout']);
  didit_answers(decision($id, 'Approved'));
  $order = new Didit_Test_Placed_Order(++$number);
  $locked = false;
  $order->on_save = function () use ($id, &$locked) { $locked = $locked || isset($GLOBALS['didit_test_options'][Didit_Verify::init()->session_lock($id)]); };
  // Another request holds the order's lock: the session's holder does not wait for it here.
  $GLOBALS['didit_test_options'][Didit_Verify_Actions::order_lock($number)] = (time() + 30) . '|other';
  $started = microtime(true);
  $run($order, $id, function () {});
  unset($GLOBALS['didit_test_options'][Didit_Verify_Actions::order_lock($number)]);
  expect($id === $order->get_meta('_didit_confirmed_session_id') && 'pending' === $order->status, "$where: a standing approval is recorded on the order");
  expect($locked, "$where: session and order are written under the session's lock");
  expect(microtime(true) - $started < 5, "$where: without waiting for the order's lock");
  didit_answers(decision($id, 'Declined'));
  delivery($id, 'Declined', time());
  expect('Declined' === $order->get_meta('_didit_status'), "$where: a status that arrives next reaches the order");
}

// Erasure takes the order's lock first and releases it before it needs the session's.
$held = null;
$GLOBALS['didit_test_filters'] = [];
$order->on_save = function () use ($id, &$held) { $held = isset($GLOBALS['didit_test_options'][Didit_Verify::init()->session_lock($id)]); };
didit_test_internal('erase_order_results', $order);
expect(false === $held && false === didit_test_internal('stored_session', $id), 'erasure never holds the order\'s and the session\'s lock together');

// Registration.
$id = new_session(['user_id' => 0, 'placement' => 'registration', 'status' => 'Approved', 'session_kind' => 'user']);
$_POST = ['didit_registration_session_id' => $id];
lands_elsewhere($id, 'Declined');
Didit_Verify_Placements::bind_registration_session(77);
unset($GLOBALS['wpdb']);
expect(!$plugin->is_user_verified(77) && empty(didit_test_internal('stored_session', $id)['revision']), 'registration: an approval that ended after validation is neither given to the account nor restored');
$id = new_session(['user_id' => 0, 'placement' => 'registration', 'status' => 'Approved', 'session_kind' => 'user']);
$_POST = ['didit_registration_session_id' => $id];
Didit_Verify_Placements::bind_registration_session(78);
expect($plugin->is_user_verified(78), 'registration: a standing approval is given to the account');

// The order's lock stays busy: the status is not confirmed to Didit until the order has it.
$order = new Didit_Test_Order(701);
$id = new_session(['user_id' => 0, 'order_id' => 701]);
$order->update_meta_data('_didit_session_id', $id);
didit_answers(decision($id, 'Approved'));
$plugin->confirm_session($id, $order);
$lock = Didit_Verify_Actions::order_lock(701);
$GLOBALS['didit_test_options'][$lock] = (time() + 60) . '|other';
didit_answers(decision($id, 'Declined'), function () use ($id, $lock) {
  unset($GLOBALS['didit_test_options'][$lock]);
  return decision($id, 'Declined');
});
$response = delivery($id, 'Declined', time());
expect(is_array($response) && 'Declined' === $order->get_meta('_didit_status'), 'a delivery is accepted only once its order has the status');

// An order that existed before this checkout keeps its status when its payment is stopped.
foreach (['pending', 'failed'] as $status) {
  foreach ('pending' === $status ? ['ended' => false, 'busy' => true] : ['ended' => false] as $why => $busy) {
    $id = new_session(['user_id' => 0, 'placement' => 'checkout']);
    didit_answers(decision($id, 'Approved'));
    $order = new Didit_Test_Placed_Order(++$number);
    $order->status = $status;
    $order->existed = true;
    $refused = false;
    try {
      $place['classic checkout']($order, $id, function () use ($id, $busy) {
        if ($busy) {
          $GLOBALS['didit_test_options'][Didit_Verify::init()->session_lock($id)] = (time() + 60) . '|other';
        } else {
          lands_elsewhere($id, 'Declined');
        }
      });
    } catch (Throwable $e) {
      $refused = true;
    }
    unset($GLOBALS['wpdb'], $GLOBALS['didit_test_options'][Didit_Verify::init()->session_lock($id)]);
    expect($refused && $status === $order->status, "classic checkout: an existing $status order keeps its status when the approval is $why");
  }
}

/* ── A new account whose session is busy ── */

if (!function_exists('wp_schedule_single_event')) {
  function wp_schedule_single_event($time, $hook, $args = []) { $GLOBALS['didit_test_scheduled'][] = [$hook, $args]; return true; }
}
function scheduled($hook, array $args): int {
  return count(array_filter($GLOBALS['didit_test_scheduled'], function ($job) use ($hook, $args) { return [$hook, $args] === $job; }));
}
$account = 80;
/** Registers an account while another request holds the session's lock. */
$register_busy = function () use (&$account): array {
  $id = new_session(['user_id' => 0, 'placement' => 'registration', 'status' => 'Approved', 'session_kind' => 'user']);
  $_POST = ['didit_registration_session_id' => $id];
  $lock = Didit_Verify::init()->session_lock($id);
  $GLOBALS['didit_test_options'][$lock] = (time() + 60) . '|other';
  Didit_Verify_Placements::bind_registration_session(++$account);
  unset($GLOBALS['didit_test_options'][$lock]);
  return [$id, $account];
};
list($id, $user) = $register_busy();
expect(!$plugin->is_user_verified($user), 'registration: a busy session gives nothing yet');
expect(1 === scheduled('didit_bind_registration', [$user]), 'registration: and is tried again');
$owner = $_COOKIE['didit_verification_owner'];
unset($_COOKIE['didit_verification_owner']); // A scheduled event has no visitor.
fires('didit_bind_registration', $user);
$_COOKIE['didit_verification_owner'] = $owner;
expect($plugin->is_user_verified($user), 'registration: the account receives the approval once the session is free');
didit_answers(decision($id, 'Declined'));
delivery($id, 'Declined', time());
expect(!$plugin->is_user_verified($user), 'registration: and later statuses reach it');

/** The same without the ten seconds the request waits for the lock. */
$register_waiting = function () use (&$account): array {
  $id = new_session(['user_id' => 0, 'placement' => 'registration', 'status' => 'Approved', 'session_kind' => 'user']);
  $_POST = ['didit_registration_session_id' => $id];
  update_user_meta(++$account, '_didit_registration_waiting', ['session' => $id, 'owner' => didit_test_internal('verification_owner'), 'since' => time()]);
  return [$id, $account];
};
list($id, $user) = $register_waiting();
didit_answers(decision($id, 'Declined'));
delivery($id, 'Declined', time());
fires('didit_bind_registration', $user);
expect(!$plugin->is_user_verified($user) && 0 === (int) didit_test_internal('stored_session', $id)['user_id'], 'registration: a status that changed meanwhile is judged again');
didit_answers(decision($id, 'Approved'));
delivery($id, 'Approved', time());
fires('didit_bind_registration', $user);
expect(!$plugin->is_user_verified($user), 'registration: and then it is not tried any more');

list($id, $user) = $register_waiting();
Didit_Verify_Placements::bind_registration_session(++$account);
fires('didit_bind_registration', $user);
expect($plugin->is_user_verified($account) && !$plugin->is_user_verified($user), 'registration: one approval still goes to one account');

list($id, $user) = $register_waiting();
$GLOBALS['didit_test_current_user'] = $user;
fires('init');
$GLOBALS['didit_test_current_user'] = 0;
expect($plugin->is_user_verified($user), 'registration: the account\'s own next request finishes it too');

list($id, $user) = $register_waiting();
$GLOBALS['didit_test_options']['didit_placements']['registration'] = 'next';
fires('didit_bind_registration', $user);
expect(!$plugin->is_user_verified($user), 'registration: a retry still requires the selected workflow');
$GLOBALS['didit_test_options']['didit_placements']['registration'] = 'wf';

/* ── An update that may be older than the confirmed decision, while Didit cannot be read ── */

function completions($id): array {
  return array_map(function ($call) { return $call[3]; }, array_values(array_filter($GLOBALS['didit_test_actions'], function ($call) use ($id) {
    return 'didit_verification_completed' === $call[0] && $id === $call[2];
  })));
}
$GLOBALS['didit_test_current_user'] = 42;
foreach (['Approved', 'Declined'] as $now) {
  $id = new_session();
  didit_answers(decision($id, 'Approved'));
  browser_check($id);
  didit_answers(new WP_Error('offline'));
  expect(is_503(delivery($id, 'In Review', time() - 10)) && !verified(), "update of uncertain age: nothing is granted meanwhile ($now)");
  expect('Approved' === (didit_test_internal('stored_session', $id)['confirmed_status'] ?? ''), "update of uncertain age: the confirmed decision is kept apart ($now)");
  expect(1 === scheduled('didit_reconcile_session', [$id, 1]), "update of uncertain age: Didit is asked again ($now)");
  fires('didit_reconcile_session', $id, 1);
  expect(!verified() && 1 === scheduled('didit_reconcile_session', [$id, 2]), "update of uncertain age: and again while it cannot be read ($now)");
  didit_answers(decision($id, $now));
  fires('didit_reconcile_session', $id, 2);
  expect(('Approved' === $now) === verified() && $now === status_of($id) && !isset(didit_test_internal('stored_session', $id)['confirmed_status']),
    "update of uncertain age: Didit's answer settles it ($now)");
  expect(('Approved' === $now ? ['Approved'] : ['Approved', 'Declined']) === completions($id), "update of uncertain age: completion is announced only for confirmed changes ($now)");
}
$id = new_session();
didit_answers(decision($id, 'Declined'));
browser_check($id);
didit_answers(new WP_Error('offline'));
delivery($id, 'In Review', time() - 10);
expect('Declined' === status_of($id), 'update of uncertain age: a confirmed decline is not replaced');

expect(1 === scheduled('didit_reconcile_session', [$id, 1]), 'the confirmed decline is checked again too');
$id = new_session(['status' => 'Declined', 'session_kind' => 'user', 'event_timestamp' => time()]);
delivery($id, 'In Review', time() - 10);
expect('Declined' === status_of($id) && 1 === scheduled('didit_reconcile_session', [$id, 1]),
  'a decline from an earlier version is kept until checked');

// A record of an earlier version: its time is not comparable, so its approval is kept apart too.
$id = new_session(['status' => 'Approved', 'session_kind' => 'user', 'event_timestamp' => time()]);
$GLOBALS['didit_test_user_meta']['42|_didit_session_id'] = $GLOBALS['didit_test_user_meta']['42|_didit_confirmed_session_id'] = $id;
delivery($id, 'In Review', time() - 60);
expect(!verified() && 'Approved' === (didit_test_internal('stored_session', $id)['confirmed_status'] ?? ''), 'a record of an earlier version keeps its approval apart as well');
didit_answers(decision($id, 'Approved'));
fires('didit_reconcile_session', $id, 1);
expect(verified() && [] === completions($id), 'and has it back once Didit confirms it, without a second announcement');
$GLOBALS['didit_test_current_user'] = 0;

/* ── A save that did not finish ── */

/** Orders whose changes other requests see only after a save that worked. */
class Didit_Test_Stored_Order extends Didit_Test_Placed_Order {
  public static $rows = [];
  public static $failing = false;
  public function __construct($id) { parent::__construct($id); $this->status = 'checkout-draft'; self::$rows[$id] = clone $this; }
  public function save() { if (!self::$failing) { self::$rows[$this->id] = clone $this; } }
  public function get_items() { return []; }
}
if (!function_exists('clean_post_cache')) {
  function clean_post_cache($id) {
    if (isset(Didit_Test_Stored_Order::$rows[$id])) { $GLOBALS['didit_test_orders'][$id] = clone Didit_Test_Stored_Order::$rows[$id]; }
  }
}
$block = function ($order, $id) use ($place): bool {
  try { $place['block checkout']($order, $id, function () {}); } catch (Throwable $e) { return false; }
  return true;
};
$load = function ($number) { return Didit_Verify_Actions::fresh_order($number); };
$approve_browser = function (string $seed): string {
  $_COOKIE['didit_verification_owner'] = str_repeat($seed, 64);
  $id = new_session(['user_id' => 0, 'placement' => 'checkout', 'session_kind' => 'user']);
  $GLOBALS['didit_test_options'][Didit_Verify::init()->checkout_key(didit_test_internal('verification_owner'))] = $id;
  didit_answers(decision($id, 'Approved'));
  browser_check($id);
  return $id;
};
$id = $approve_browser('b');
new Didit_Test_Stored_Order(801);
new Didit_Test_Stored_Order(802);
Didit_Test_Stored_Order::$failing = true;
expect(!$block($load(801), $id), 'an order that could not be saved with its approval is not paid');
Didit_Test_Stored_Order::$failing = false;
expect(801 === didit_test_internal('stored_session', $id)['consumed_order_id'], 'its session is already given to that order');
expect(!$block($load(802), $id), 'and pays no other order');
expect($block($load(801), $id) && 'Approved' === $load(801)->get_meta('_didit_status'), 'the next attempt for the same order finishes it');
$id = $approve_browser('c');
new Didit_Test_Stored_Order(803);
$GLOBALS['didit_test_notices'] = [];
Didit_Test_Stored_Order::$failing = true;
$plugin->wc_validate_order_pay($load(803));
expect(1 === wc_notice_count('error'), 'order-pay: the same order is not paid before its approval is saved');
Didit_Test_Stored_Order::$failing = false;
$GLOBALS['didit_test_notices'] = [];
$plugin->wc_validate_order_pay($load(803));
expect(0 === wc_notice_count('error') && 'Approved' === $load(803)->get_meta('_didit_status'), 'order-pay: and is paid once it is');
didit_answers(decision($id, 'Declined'));
Didit_Test_Stored_Order::$failing = true;
expect(is_503(delivery($id, 'Declined', time())), 'a delivery whose order could not be saved is retried');
Didit_Test_Stored_Order::$failing = false;
expect(is_array(delivery($id, 'Declined', time())) && 'Declined' === $load(803)->get_meta('_didit_status'), 'and accepted once the order has the status');

/* ── Continuing a session that is decided meanwhile ── */

$continue = function (Closure $during) use ($plugin) {
  $_COOKIE['didit_verification_owner'] = str_repeat('d', 64);
  $GLOBALS['didit_test_transients'] = [];
  $id = new_session(['user_id' => 0, 'placement' => 'checkout']);
  $GLOBALS['didit_test_options'][$plugin->resume_key(didit_test_internal('verification_owner'))] = $id;
  $during($id);
  $GLOBALS['didit_test_api_posts'] = [];
  return [$id, $plugin->rest_create_session(new Didit_Test_Request('{"placement":"checkout"}'))];
};
list($id, $answer) = $continue(function ($id) {
  didit_answers(function () use ($id) {
    didit_answers(decision($id, 'Declined'));
    delivery($id, 'Declined', time());
    return decision($id, 'In Progress');
  });
});
expect($id !== (is_array($answer) ? $answer['sessionId'] ?? '' : '') && 'Declined' === status_of($id), 'a session decided while it is read is not opened again');
list($id, $answer) = $continue(function ($id) {
  $changes = 0;
  $GLOBALS['didit_test_api_response'] = function () use ($id, &$changes) {
    didit_test_internal('store_session', $id, array_merge(didit_test_internal('stored_session', $id), ['revision' => 'change-' . ++$changes]));
    return decision($id, 'In Progress');
  };
});
expect(is_503($answer) && [] === $GLOBALS['didit_test_api_posts'], 'a session that keeps changing asks the shopper to try again and starts no second one');
list($id, $answer) = $continue(function ($id) { didit_answers(decision($id, 'In Progress')); });
expect($id === ($answer['sessionId'] ?? ''), 'an open session that did not change is continued');

echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
