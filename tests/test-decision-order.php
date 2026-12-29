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
function decision($id, $status) {
  return ['response' => ['code' => 200], 'body' => json_encode(['session_id' => $id, 'session_kind' => 'user', 'status' => $status, 'workflow_id' => 'wf'])];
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
didit_answers(decision($id, 'Approved'));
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

echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
