<?php
/**
 * Checks that run without a verification session: AML screening of the billing name
 * when an order reaches a threshold, and phone or email codes for an order's contact.
 *
 * Every check is off until the admin switches it on. Contact details are always read
 * from the order, never from the browser, so the routes cannot message other numbers.
 */

if (!defined('ABSPATH')) {
  exit;
}

final class Didit_Verify_Actions
{
  const PLACEMENT_HOOK = 'didit_wc_check_placement';
  const AML_HOOK = 'didit_aml_screen_order';
  const MAX_CONTACT_ATTEMPTS = 5;

  public static function init($plugin)
  {
    add_action('rest_api_init', [__CLASS__, 'register_routes']);
    add_action(self::AML_HOOK, [__CLASS__, 'screen_order'], 10, 1);
    add_action('woocommerce_loaded', [__CLASS__, 'wc_hooks']);
  }

  public static function wc_hooks()
  {
    add_action('woocommerce_checkout_order_processed', [__CLASS__, 'maybe_schedule_aml'], 20, 1);
    add_action('woocommerce_store_api_checkout_order_processed', [__CLASS__, 'maybe_schedule_aml'], 20, 1);
    add_action('woocommerce_before_pay_action', [__CLASS__, 'maybe_schedule_draft_aml'], 20, 1);
    add_filter('woocommerce_order_actions', [__CLASS__, 'order_actions'], 10, 1);
    add_action('woocommerce_order_action_didit_aml_screen', [__CLASS__, 'order_action_screen']);
    add_action('woocommerce_order_action_didit_release_hold', [__CLASS__, 'order_action_release']);
    add_filter('woocommerce_payment_complete_order_status', [__CLASS__, 'payment_complete_status'], 99, 3);
    add_action('woocommerce_before_order_object_save', [__CLASS__, 'gate_status_change'], 99, 1);
    add_action('woocommerce_after_order_object_save', [__CLASS__, 'note_gated'], 99, 1);
    add_action('woocommerce_order_status_changed', [__CLASS__, 'enforce_holds'], 21, 4);
    add_action('woocommerce_order_status_changed', [__CLASS__, 'screen_when_placed'], 22, 3);
    add_action(self::PLACEMENT_HOOK, [__CLASS__, 'screen_when_placed']);
    add_action('shutdown', [__CLASS__, 'release_gate_locks']);

    // Both hooks fire only after WooCommerce's own order-detail checks passed: the classic
    // thank-you template and the block confirmation (Additional information block) run
    // woocommerce_thankyou only for a visitor allowed to see the details, and My Account
    // runs woocommerce_view_order only for the order's owner.
    add_action('woocommerce_thankyou', [__CLASS__, 'contact_box_echo'], 12);
    add_action('woocommerce_view_order', [__CLASS__, 'contact_box_echo'], 6);
    // The block summary renders empty when WooCommerce withholds the details (pending
    // email check, wrong account), so the box is added only after non-empty content.
    add_filter('render_block_woocommerce/order-confirmation-summary', [__CLASS__, 'contact_box_block'], 20, 1);
  }

  public static function sanitize_amount($value): float
  {
    return max(0, round((float) $value, 2));
  }

  /* ── Settings ── */

  public static function field_aml()
  {
    printf(
      '<label><input type="checkbox" name="didit_aml_enabled" value="1" %s /> %s</label>
      <p class="description"><strong>%s</strong></p>
      <p style="margin-top:.5rem">%s <input type="number" step="0.01" min="0" name="didit_aml_threshold" value="%s" style="width:8em" /></p>
      <p><label><input type="checkbox" name="didit_aml_monitoring" value="1" %s /> %s</label></p>
      <p><label><input type="checkbox" name="didit_aml_hold" value="1" %s /> %s</label></p>
      <p class="description">%s</p>',
      checked((bool) get_option('didit_aml_enabled', false), true, false),
      esc_html__('Screen the billing name against sanctions and PEP lists', 'didit-verify'),
      esc_html__('Off by default. Each screening is billed to your Didit account.', 'didit-verify'),
      esc_html__('When the order total is at least', 'didit-verify'),
      esc_attr((string) get_option('didit_aml_threshold', 0)),
      checked((bool) get_option('didit_aml_monitoring', false), true, false),
      esc_html__('Keep screened customers under ongoing monitoring', 'didit-verify'),
      checked((bool) get_option('didit_aml_hold', false), true, false),
      esc_html__('Put the order on hold when the screening needs review or is declined', 'didit-verify'),
      esc_html__('Runs in the background after the order is placed, in the store currency. The result appears on the order. Admins can run it again from the order actions.', 'didit-verify')
    );
  }

  public static function field_contact()
  {
    printf(
      '<label><input type="checkbox" name="didit_contact_phone" value="1" %s /> %s</label><br />
      <label><input type="checkbox" name="didit_contact_email" value="1" %s /> %s</label>
      <p class="description">%s</p>',
      checked((bool) get_option('didit_contact_phone', false), true, false),
      esc_html__('Ask customers to confirm the billing phone with a one-time code', 'didit-verify'),
      checked((bool) get_option('didit_contact_email', false), true, false),
      esc_html__('Ask customers to confirm the billing email with a one-time code', 'didit-verify'),
      esc_html__('Shown on the order confirmation page and in My Account → Orders, for classic and block checkout. Codes go only to the contact on the order.', 'didit-verify')
    );
  }

  /* ── AML screening ── */

  public static function maybe_schedule_aml($order)
  {
    $order = is_object($order) ? $order : wc_get_order($order);
    if (!$order || !get_option('didit_aml_enabled', false) || !get_option('didit_api_key', '')
      || !in_array((string) $order->get_meta('_didit_aml_requested'), ['', self::WAITS], true)
      || (float) $order->get_total() < (float) get_option('didit_aml_threshold', 0)
      || '' === self::billing_name($order)) {
      return;
    }
    // WooCommerce or the gateway can still refuse a draft: the hold is recorded now, the
    // billed screening waits until the order is placed.
    $draft = $order->has_status('checkout-draft');
    $order->update_meta_data('_didit_aml_requested', $draft ? self::WAITS : 'yes');
    if (get_option('didit_aml_hold', false)) {
      // Recorded before payment, so WooCommerce never moves the order to processing or
      // completed (and never sends those emails) while the screening is still running.
      self::add_hold_reason($order, 'aml', 'pending');
    }
    $order->save();
    if (!$draft) {
      self::enqueue_screening((int) $order->get_id());
    }
  }

  private static function enqueue_screening(int $order_id)
  {
    if (function_exists('as_enqueue_async_action')) {
      as_enqueue_async_action(self::AML_HOOK, [$order_id], 'didit-verify');
    } else {
      wp_schedule_single_event(time(), self::AML_HOOK, [$order_id]);
    }
  }

  /** Meta value of a request that waits until its draft order is placed. */
  const WAITS = 'draft';

  /** A draft order was placed: the screening it waited for starts, once. */
  public static function screen_when_placed($order_id, $from = '', $to = '')
  {
    if (self::claim_when_placed((int) $order_id, (string) $to, '_didit_aml_requested')) {
      self::enqueue_screening((int) $order_id);
    }
  }

  /**
   * Whether the request in $key waited for this order to be placed and starts now. Read
   * and marked under the order's lock, so it starts once however many requests place it.
   */
  public static function claim_when_placed(int $order_id, string $to, string $key): bool
  {
    $unplaced = ['checkout-draft', 'failed', 'cancelled', 'refunded', 'trash'];
    if (in_array($to, $unplaced, true)) {
      return false;
    }
    $order = wc_get_order($order_id);
    if (!$order || self::WAITS !== $order->get_meta($key)) {
      return false;
    }
    $claimed = Didit_Verify_Lock::with(self::order_lock($order_id), function () use ($order_id, $key, $unplaced) {
      $order = self::fresh_order($order_id);
      if (!$order || self::WAITS !== $order->get_meta($key) || $order->has_status($unplaced)) {
        return false;
      }
      $order->update_meta_data($key, 'yes');
      $order->save();
      $saved = self::fresh_order($order_id);
      return $saved && 'yes' === $saved->get_meta($key) ? true : null;
    }, null, 200);
    // A busy lock or an unfinished save: check placement again, still under the lock.
    if (null === $claimed && function_exists('wp_schedule_single_event')) {
      wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::PLACEMENT_HOOK, [$order_id]);
    }
    return true === $claimed;
  }

  /** Screen a draft order paid on the order-pay page like one placed at checkout. */
  public static function maybe_schedule_draft_aml($order)
  {
    if ($order->has_status('checkout-draft') && 0 === wc_notice_count('error')) {
      self::maybe_schedule_aml($order);
    }
  }

  /** Cancel a queued automatic screening, used when the order's personal data is erased. */
  public static function cancel_screening(int $order_id)
  {
    if ($order_id <= 0) {
      return;
    }
    if (function_exists('as_unschedule_all_actions')) {
      as_unschedule_all_actions(self::AML_HOOK, [$order_id], 'didit-verify');
      as_unschedule_all_actions(self::AML_HOOK, [$order_id]);
    }
    if (function_exists('wp_clear_scheduled_hook')) {
      wp_clear_scheduled_hook(self::AML_HOOK, [$order_id]);
    }
  }

  private static function billing_name($order): string
  {
    $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
    return sanitize_text_field('' !== $name ? $name : (string) $order->get_billing_company());
  }

  /** The same order and name always reuse one screening, so a retried job is never billed twice. */
  public static function idempotency_key(int $order_id, string $name, int $run = 0): string
  {
    return substr(hash('sha256', home_url('/') . '|order|' . $order_id . '|' . $name . '|' . $run), 0, 64);
  }

  public static function order_actions($actions)
  {
    if (get_option('didit_api_key', '')) {
      $actions['didit_aml_screen'] = __('Run Didit AML screening', 'didit-verify');
    }
    global $theorder;
    if (!is_object($theorder) || self::hold_reasons($theorder)) {
      $actions['didit_release_hold'] = __('Release Didit hold (override outstanding checks)', 'didit-verify');
    }
    return $actions;
  }

  public static function order_action_screen($order)
  {
    $order->update_meta_data('_didit_aml_runs', (int) $order->get_meta('_didit_aml_runs') + 1);
    $order->update_meta_data('_didit_aml_requested', 'yes');
    $order->save();
    self::screen_order($order->get_id(), true);
  }

  /**
   * Runs one screening. The background job is the automatic path, so it checks again,
   * when it actually runs, that the admin still wants automatic screening for this order
   * and that the request is still outstanding (erasure removes it): a backlog queued
   * before the setting was turned off, or before the order was erased, must not send
   * billing data. An explicit admin rerun from the order actions ($manual) is allowed.
   */
  public static function screen_order($order_id, $manual = false)
  {
    $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
    if (!$order || 'yes' !== $order->get_meta('_didit_aml_requested')) {
      return;
    }
    if (!$manual && $order->has_status('checkout-draft')) {
      // Not placed yet, or not any more: wait for it again.
      $waits = Didit_Verify_Lock::with(self::order_lock((int) $order->get_id()), function () use ($order_id) {
        $order = self::fresh_order($order_id);
        if (!$order || !$order->has_status('checkout-draft')) {
          return false;
        }
        if ('yes' === $order->get_meta('_didit_aml_requested')) {
          $order->update_meta_data('_didit_aml_requested', self::WAITS);
          $order->save();
        }
        return true;
      }, null, 200);
      if (null === $waits) {
        self::retry_screening((int) $order->get_id());
        return;
      }
      if ($waits) {
        return;
      }
      $order = self::fresh_order($order_id);
      if (!$order || 'yes' !== $order->get_meta('_didit_aml_requested')) {
        return;
      }
    }
    if (!$manual && (!get_option('didit_aml_enabled', false)
      || (float) $order->get_total() < (float) get_option('didit_aml_threshold', 0))) {
      Didit_Verify_Lock::with(self::order_lock((int) $order->get_id()), function () use ($order_id) {
        $order = self::fresh_order($order_id);
        if (!$order || 'yes' !== $order->get_meta('_didit_aml_requested')) {
          return;
        }
        self::add_result_note($order, __('Didit: automatic AML screening skipped because it is no longer enabled for this order.', 'didit-verify'));
        if ('pending' === $order->get_meta(self::hold_key('aml'))) {
          self::remove_hold_reason($order, 'aml');
          $order->save();
          self::release_hold($order, __('Didit: AML screening no longer applies - order released.', 'didit-verify'));
        }
      }, null, 200);
      return;
    }
    $name = self::billing_name($order);
    if ('' === $name) {
      return;
    }
    $is_person = '' !== trim($order->get_billing_first_name() . $order->get_billing_last_name());
    $body = [
      'full_name' => $name,
      'entity_type' => $is_person ? 'person' : 'company',
      'include_ongoing_monitoring' => (bool) get_option('didit_aml_monitoring', false),
      'save_api_request' => true,
      'vendor_data' => $order->get_customer_id() ? 'wp-' . $order->get_customer_id() : 'order-' . $order->get_id(),
    ];
    $data = Didit_Verify_Api::request('POST', '/v3/aml/', $body, [
      'Idempotency-Key' => self::idempotency_key($order->get_id(), $name, (int) $order->get_meta('_didit_aml_runs')),
    ], 60);
    // The call can take a minute. The result is written under the order's lock (the one
    // erasure, releases and the status gate take) over the order as stored now, so it is
    // never written over an erasure or a release that happened meanwhile.
    $order_id = (int) $order->get_id();
    $written = Didit_Verify_Lock::with(self::order_lock($order_id), function () use ($order_id, $data, $body) {
      self::record_screening($order_id, $data, $body);
      return true;
    }, false, 200);
    if (!$written) {
      // The same idempotency key returns this screening again without a second charge.
      self::retry_screening($order_id);
    }
  }

  private static function retry_screening(int $order_id)
  {
    if (function_exists('as_schedule_single_action')) {
      as_schedule_single_action(time() + MINUTE_IN_SECONDS, self::AML_HOOK, [$order_id], 'didit-verify');
    } elseif (function_exists('wp_schedule_single_event')) {
      wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::AML_HOOK, [$order_id]);
    }
  }

  /** Called with the order lock held. */
  private static function record_screening(int $order_id, $data, array $body)
  {
    $order = self::fresh_order($order_id);
    $request_id = is_array($data) && is_string($data['request_id'] ?? null) ? sanitize_text_field($data['request_id']) : '';
    if (!$order || 'yes' !== $order->get_meta('_didit_aml_requested')) {
      // Erased while the screening ran: the screening Didit just stored goes too.
      if ('' !== $request_id) {
        Didit_Verify_Api::delete_session($request_id);
      }
      return;
    }
    if ('' !== $request_id) {
      // Kept so the personal-data eraser can delete the screening at Didit.
      self::remember_didit_id($order, '_didit_aml_request_ids', $request_id);
    }
    if (is_wp_error($data)) {
      self::add_result_note($order, sprintf(
        /* translators: %s: error message. */
        __('Didit: AML screening could not run (%s). Run it again from the order actions.', 'didit-verify'),
        $data->get_error_message()
      ));
      return;
    }
    $aml = is_array($data['aml'] ?? null) ? $data['aml'] : [];
    // The screening response does not repeat the monitoring choice, so record what was requested.
    if (!isset($aml['is_ongoing_monitoring_enabled'])) {
      $aml['is_ongoing_monitoring_enabled'] = $body['include_ongoing_monitoring'];
    }
    $summary = Didit_Verify_Report::aml($aml);
    $summary['screened_at'] = time();
    $order->update_meta_data('_didit_aml', $summary);
    $status = (string) ($summary['status'] ?? '');
    self::add_result_note($order, sprintf(
      /* translators: 1: AML status, 2: number of hits. */
      __('Didit: AML screening of the billing name: %1$s, %2$d hit(s).', 'didit-verify'),
      '' !== $status ? $status : __('no result', 'didit-verify'),
      (int) ($summary['hits_total'] ?? 0)
    ));
    $hold = (bool) get_option('didit_aml_hold', false);
    if ('Approved' === $status) {
      // Only an explicit clean result resolves the AML reason; the order is released only
      // if nothing else is outstanding.
      $had_reason = in_array('aml', self::hold_reasons($order), true);
      self::remove_hold_reason($order, 'aml');
      $order->save();
      if ($had_reason) {
        self::release_hold($order, __('Didit: AML screening cleared - order released.', 'didit-verify'));
      }
      return;
    }
    if (!in_array($status, ['In Review', 'Declined'], true)) {
      // An unusable answer resolves nothing: an outstanding hold stays.
      if (in_array('aml', self::hold_reasons($order), true)) {
        self::add_result_note($order, __('Didit: the AML screening returned no usable result, so the order stays on hold. Run it again from the order actions.', 'didit-verify'));
      }
      $order->save();
      return;
    }
    if ($hold || in_array('aml', self::hold_reasons($order), true)) {
      // The reason is kept whatever the current status, so an identity approval cannot
      // release the order while this result is outstanding. Unpaid orders keep their status
      // and WooCommerce's payment step selects on-hold instead of processing or completed.
      if (!self::add_hold_reason($order, 'aml', 'flagged')) {
        // The merchant released Didit's hold on this order: the result is recorded only.
        self::add_result_note($order, __('Didit: the order is not held for this AML result because the store released the Didit hold.', 'didit-verify'));
        $order->save();
        return;
      }
      $order->save();
      if ($order->has_status(['processing', 'completed'])) {
        self::hold($order, $order->has_status('completed') ? 'completed' : 'processing');
      }
      return;
    }
    $order->save();
  }

  /** Remember a Didit session ID (screening or contact check) on the order. Callers save. */
  public static function remember_didit_id($order, string $key, string $id)
  {
    $ids = $order->get_meta($key);
    $ids = is_array($ids) ? $ids : [];
    if (!in_array($id, $ids, true)) {
      $ids[] = $id;
      $order->update_meta_data($key, $ids);
    }
  }

  /** Every Didit session ID stored on an order: verification sessions, screenings and contact checks. */
  public static function didit_ids($order): array
  {
    $ids = [(string) $order->get_meta('_didit_session_id'), (string) $order->get_meta('_didit_confirmed_session_id')];
    foreach (['_didit_aml_request_ids', '_didit_phone_request_ids', '_didit_email_request_ids'] as $key) {
      $list = $order->get_meta($key);
      foreach (is_array($list) ? $list : [] as $id) {
        $ids[] = (string) $id;
      }
    }
    return array_values(array_unique(array_filter($ids)));
  }

  /* ── Order lock ── */

  /**
   * One lock per order, taken by every writer of Didit's holds (screenings, identity
   * results, releases), by the status gate while an order moves to fulfillment, and by
   * erasure. It is re-entrant within a request, so a writer can save the order it holds.
   */
  public static function order_lock(int $order_id): string
  {
    return 'didit_hold_lock_' . $order_id;
  }

  /**
   * The order as stored now, not a copy this request cached before another request
   * changed it.
   */
  public static function fresh_order($order_id)
  {
    $order_id = (int) $order_id;
    if ($order_id <= 0 || !function_exists('wc_get_order')) {
      return null;
    }
    if (function_exists('wc_get_container') && class_exists('Automattic\WooCommerce\Caches\OrderCache')) {
      try {
        wc_get_container()->get('Automattic\WooCommerce\Caches\OrderCache')->remove($order_id);
      } catch (\Throwable $e) {
        unset($e);
      }
    }
    if (function_exists('clean_post_cache')) {
      clean_post_cache($order_id);
    }
    return wc_get_order($order_id) ?: null;
  }

  /** Outstanding reasons on the order object and on the order as stored now. */
  private static function current_reasons($order): array
  {
    $reasons = self::hold_reasons($order);
    $stored = self::fresh_order($order->get_id());
    if ($stored && $stored !== $order) {
      $reasons = array_values(array_unique(array_merge($reasons, self::hold_reasons($stored))));
    }
    return $reasons;
  }

  /* ── Order holds ── */

  /** Legacy (0.4.0 development) list of reasons in one meta value; read and cleaned up only. */
  const HOLD_REASONS = '_didit_hold_reasons';
  const REASONS = ['identity', 'aml'];

  /**
   * Add a Didit result note to the order and mark it, so uninstall and the personal-data
   * eraser can remove exactly these notes without touching the merchant's own notes.
   *
   * @return int The note (comment) ID, or 0.
   */
  public static function add_result_note($order, string $text): int
  {
    $note_id = (int) $order->add_order_note($text);
    if ($note_id > 0 && function_exists('add_comment_meta')) {
      add_comment_meta($note_id, '_didit_result_note', 1, true);
    }
    return $note_id;
  }

  /** Delete the Didit result notes of one order. Returns the number of notes deleted. */
  public static function delete_result_notes(int $order_id): int
  {
    if ($order_id <= 0 || !function_exists('get_comments')) {
      return 0;
    }
    // WooCommerce hides order notes from comment queries; lift that filter as wc_get_order_notes() does.
    $filter = ['WC_Comments', 'exclude_order_comments'];
    $removed = remove_filter('comments_clauses', $filter, 10);
    $ids = get_comments([
      'post_id' => $order_id,
      'type' => 'order_note',
      'status' => 'any',
      'meta_key' => '_didit_result_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- erasure of a few notes.
      'fields' => 'ids',
      'number' => 0,
    ]);
    // Versions before 0.4.0 did not mark their notes. Those are system notes whose text
    // starts with "Didit:", the untranslated prefix every one of them used. WooCommerce
    // translates a system note's author name, so the author's email tells them apart: a
    // note a person added carries that person's account email.
    $legacy = get_comments([
      'post_id' => $order_id,
      'type' => 'order_note',
      'status' => 'any',
      'number' => 0,
    ]);
    if ($removed) {
      add_filter('comments_clauses', $filter, 10, 1);
    }
    $ids = (array) $ids;
    foreach ((array) $legacy as $note) {
      if (is_object($note) && self::is_legacy_note($note)) {
        $ids[] = (int) $note->comment_ID;
      }
    }
    $deleted = 0;
    foreach (array_unique(array_map('intval', $ids)) as $id) {
      $deleted += wp_delete_comment((int) $id, true) ? 1 : 0;
    }
    return $deleted;
  }

  /** An unmarked note an earlier version of the plugin added: "Didit:" text, not written by a user. */
  public static function is_legacy_note($note): bool
  {
    if (0 !== strpos((string) ($note->comment_content ?? ''), 'Didit:')) {
      return false;
    }
    $email = trim((string) ($note->comment_author_email ?? ''));
    return '' === $email || !function_exists('get_user_by') || !get_user_by('email', $email);
  }

  /** Each reason has its own meta key, so two checks saving the order never overwrite each other's reason. */
  public static function hold_key(string $reason): string
  {
    return '_didit_hold_' . $reason;
  }

  /** Outstanding reasons ('identity', 'aml') for which Didit keeps the order from being fulfilled. */
  public static function hold_reasons($order): array
  {
    $legacy = $order->get_meta(self::HOLD_REASONS);
    $legacy = is_array($legacy) ? $legacy : [];
    if (self::is_legacy_identity_hold($order)) {
      $legacy[] = 'identity';
    }
    return array_values(array_filter(self::REASONS, function ($reason) use ($order, $legacy) {
      return '' !== (string) $order->get_meta(self::hold_key($reason)) || in_array($reason, $legacy, true);
    }));
  }

  /**
   * An order 0.3.x held for identity verification. That version recorded only
   * `_didit_held` (every hold since 0.4.0 also records the status to return to), so the
   * hold stands for identity until the order's own session is approved or the store
   * releases it. An order the merchant already moved out of on-hold by hand under 0.3.x
   * is not held again.
   */
  private static function is_legacy_identity_hold($order): bool
  {
    if ('yes' !== $order->get_meta('_didit_held') || '' !== (string) $order->get_meta('_didit_held_from')
      || '' !== (string) $order->get_meta('_didit_hold_released') || !self::stored_on_hold($order)) {
      return false;
    }
    $confirmed = (string) $order->get_meta('_didit_confirmed_session_id');
    $approved = '' !== $confirmed && $confirmed === (string) $order->get_meta('_didit_session_id')
      && 'Approved' === (string) $order->get_meta('_didit_status');
    return !$approved;
  }

  /** On hold as loaded, before any status change this request has not saved yet. */
  private static function stored_on_hold($order): bool
  {
    if (is_callable([$order, 'get_data'])) {
      $data = $order->get_data();
      if (isset($data['status'])) {
        return 'on-hold' === (string) $data['status'];
      }
    }
    return $order->has_status('on-hold');
  }

  /**
   * Callers save the order. $state is 'yes', or for AML 'pending' (screening running) or
   * 'flagged'. Returns false, and adds nothing, once the store released Didit's hold on
   * the order: "Release Didit hold" is final for every check, including late results.
   */
  public static function add_hold_reason($order, string $reason, string $state = 'yes'): bool
  {
    if (!in_array($reason, self::REASONS, true) || '' !== (string) $order->get_meta('_didit_hold_released')) {
      return false;
    }
    if ($state !== (string) $order->get_meta(self::hold_key($reason))) {
      $order->update_meta_data(self::hold_key($reason), $state);
    }
    return true;
  }

  /** Callers save the order. */
  public static function remove_hold_reason($order, string $reason)
  {
    if ('' !== (string) $order->get_meta(self::hold_key($reason))) {
      $order->delete_meta_data(self::hold_key($reason));
    }
    $legacy = $order->get_meta(self::HOLD_REASONS);
    if (is_array($legacy) && in_array($reason, $legacy, true)) {
      $legacy = array_values(array_diff($legacy, [$reason]));
      if ($legacy) {
        $order->update_meta_data(self::HOLD_REASONS, $legacy);
      } else {
        $order->delete_meta_data(self::HOLD_REASONS);
      }
    }
  }

  /** Put the order on hold for its outstanding reasons, remembering the status to return to. */
  private static function hold($order, string $from)
  {
    self::mark_held($order, $from);
    $order->save();
    $order->update_status('on-hold');
    self::note_held($order);
  }

  /**
   * Record that Didit holds the order and the status to return to. A 0.3.x identity hold
   * becomes an explicit identity reason first, since recording the status to return to
   * is what tells a 0.4.0 hold apart from a 0.3.x one. Callers save.
   */
  private static function mark_held($order, string $to)
  {
    if (self::is_legacy_identity_hold($order)) {
      $order->update_meta_data(self::hold_key('identity'), 'yes');
    }
    $order->update_meta_data('_didit_held', 'yes');
    $order->update_meta_data('_didit_held_from', in_array($to, ['processing', 'completed'], true) ? $to : 'processing');
  }

  private static function note_held($order)
  {
    self::add_result_note($order, sprintf(
      /* translators: %s: list of outstanding checks. */
      __('Didit: order held until these checks are resolved: %s.', 'didit-verify'),
      implode(', ', self::reason_labels(self::hold_reasons($order)))
    ));
  }

  private static function reason_labels(array $reasons): array
  {
    $labels = ['identity' => __('identity verification', 'didit-verify'), 'aml' => __('AML screening', 'didit-verify')];
    return array_map(function ($reason) use ($labels) {
      return $labels[$reason] ?? $reason;
    }, $reasons);
  }

  /**
   * The order Didit itself is moving out of on-hold (0: none), so the status gate lets
   * that one order through. Any other order saved meanwhile is still gated.
   */
  private static $releasing = 0;

  /**
   * Release an order Didit put on hold, but only once no reason is outstanding. The
   * decision is taken under the order's lock against the order as stored now, so two
   * checks finishing together cannot both release, or release over a new reason.
   * Returns true when the order was released.
   */
  public static function release_hold($order, string $note): bool
  {
    $order_id = (int) $order->get_id();
    return (bool) Didit_Verify_Lock::with(self::order_lock($order_id), function () use ($order, $order_id, $note) {
      $order = self::fresh_order($order_id) ?: $order;
      if ('yes' === $order->get_meta('_didit_held') && $order->has_status('on-hold') && !self::hold_reasons($order)) {
        return self::move_out_of_hold($order, $note);
      }
      return false;
    }, false);
  }

  /** Called with the order lock held. */
  private static function move_out_of_hold($order, string $note): bool
  {
    $to = (string) $order->get_meta('_didit_held_from') ?: 'processing';
    $order->delete_meta_data('_didit_held');
    $order->delete_meta_data('_didit_held_from');
    $order->save();
    $previous = self::$releasing;
    self::$releasing = (int) $order->get_id();
    try {
      $order->update_status($to);
    } finally {
      self::$releasing = $previous;
    }
    self::add_result_note($order, $note);
    return true;
  }

  private static function is_releasing($order): bool
  {
    return 0 !== self::$releasing && self::$releasing === (int) $order->get_id();
  }

  /**
   * Order action "Release Didit hold": the only way to fulfill an order while Didit checks
   * are outstanding. Payment notifications and status edits never count as an override.
   */
  public static function order_action_release($order)
  {
    if (!is_object($order) || !current_user_can('edit_shop_orders')) {
      return;
    }
    $order_id = (int) $order->get_id();
    Didit_Verify_Lock::with(self::order_lock($order_id), function () use ($order, $order_id) {
      // The order as stored now, so reasons another request recorded since the order
      // screen was loaded are released too, not left behind on the stored order.
      self::release_by_store(self::fresh_order($order_id) ?: $order);
    }, null, 200);
  }

  /** Called with the order lock held. */
  private static function release_by_store($order)
  {
    $reasons = self::hold_reasons($order);
    foreach (self::REASONS as $reason) {
      self::remove_hold_reason($order, $reason);
    }
    $order->update_meta_data('_didit_hold_released', 'yes');
    $order->save();
    $note = $reasons
      ? sprintf(
        /* translators: 1: user name, 2: list of outstanding checks. */
        __('Didit: hold released by %1$s while these checks were outstanding: %2$s. Didit will not hold this order again for them.', 'didit-verify'),
        wp_get_current_user()->display_name ?? '',
        implode(', ', self::reason_labels($reasons))
      )
      : __('Didit: hold released by the store.', 'didit-verify');
    if ('yes' === $order->get_meta('_didit_held') && $order->has_status('on-hold')) {
      self::move_out_of_hold($order, $note);
    } else {
      self::add_result_note($order, $note);
    }
  }

  /** Status that payment would give an order; 'on-hold' while a Didit reason is outstanding. */
  public static function payment_complete_status($status, $order_id = 0, $order = null)
  {
    $order = is_object($order) ? $order : (function_exists('wc_get_order') ? wc_get_order($order_id) : null);
    if (!$order || !in_array($status, ['processing', 'completed'], true) || !self::current_reasons($order)) {
      return $status;
    }
    self::mark_held($order, (string) $status);
    return 'on-hold';
  }

  /**
   * woocommerce_before_order_object_save: before WooCommerce writes a move to processing
   * or completed (and so before it fires those status actions and emails), keep the order
   * on hold while a Didit reason is outstanding. This covers gateways that set the status
   * themselves and status edits; only release_hold() and the release action pass.
   */
  public static function gate_status_change($order)
  {
    if (!is_object($order) || self::is_releasing($order) || !is_callable([$order, 'get_changes']) || !is_callable([$order, 'get_data'])) {
      return;
    }
    $changes = $order->get_changes();
    $to = isset($changes['status']) ? (string) $changes['status'] : '';
    if (!in_array($to, ['processing', 'completed'], true)) {
      return;
    }
    // The order's lock is held from here until the save is written (note_gated), so a
    // screening or identity result recording a reason either lands before this check
    // and is seen, or after the order is stored as processing and holds it itself.
    $order_id = (int) $order->get_id();
    if ($order_id > 0 && !isset(self::$gate_locks[$order_id]) && Didit_Verify_Lock::enter(self::order_lock($order_id))) {
      self::$gate_locks[$order_id] = true;
    }
    if (!self::current_reasons($order)) {
      return;
    }
    $data = $order->get_data();
    $from = (string) ($data['status'] ?? '');
    self::mark_held($order, $to);
    $order->set_status('on-hold');
    if ('on-hold' === $from) {
      // Already on hold: drop the on-hold to on-hold transition so WooCommerce does not
      // send the on-hold email again.
      self::clear_transition($order);
    }
    self::$gated[(int) $order->get_id()] = true;
  }

  /** Orders the gate kept on hold during this request; a note is added after the save. */
  private static $gated = [];

  /** Orders whose lock the gate took before a save; released once the save is written. */
  private static $gate_locks = [];

  public static function note_gated($order)
  {
    if (!is_object($order)) {
      return;
    }
    $order_id = (int) $order->get_id();
    if (isset(self::$gated[$order_id])) {
      unset(self::$gated[$order_id]);
      self::note_held($order);
    }
    if (isset(self::$gate_locks[$order_id])) {
      unset(self::$gate_locks[$order_id]);
      Didit_Verify_Lock::leave(self::order_lock($order_id));
    }
  }

  /** A save that failed after the gate took the lock must not keep it until it expires. */
  public static function release_gate_locks()
  {
    foreach (array_keys(self::$gate_locks) as $order_id) {
      unset(self::$gate_locks[$order_id]);
      Didit_Verify_Lock::leave(self::order_lock((int) $order_id));
    }
  }

  private static function clear_transition($order)
  {
    try {
      $property = new ReflectionProperty($order, 'status_transition');
      if (PHP_VERSION_ID < 80100) {
        $property->setAccessible(true);
      }
      $property->setValue($order, false);
    } catch (ReflectionException $e) {
      // An order class without the property has no transition to drop.
      unset($e);
    }
  }

  /**
   * woocommerce_order_status_changed: fallback for an order that reached processing or
   * completed without passing the gates above (for example a direct database write).
   * Outstanding reasons are never cleared here: leaving on-hold is not an override.
   */
  public static function enforce_holds($order_id, $from, $to, $order = null)
  {
    static $busy = false;
    $order = is_object($order) ? $order : (function_exists('wc_get_order') ? wc_get_order($order_id) : null);
    if ($busy || !$order || self::is_releasing($order)) {
      return;
    }
    if (!in_array($to, ['processing', 'completed'], true) || !$order->has_status($to)) {
      return;
    }
    $busy = true;
    Didit_Verify_Lock::with(self::order_lock((int) $order->get_id()), function () use ($order, $to) {
      if (self::current_reasons($order)) {
        self::hold($order, (string) $to);
      }
    });
    $busy = false;
  }

  public static function render_order_results($order)
  {
    $aml = $order->get_meta('_didit_aml');
    $rows = [];
    if (is_array($aml) && $aml) {
      $rows[] = $aml;
    }
    foreach (['phone', 'email'] as $channel) {
      $status = (string) $order->get_meta('_didit_' . $channel . '_status');
      if ('Approved' === $status && !self::contact_approved($order, $channel)) {
        $status = __('Contact changed since it was verified', 'didit-verify');
      }
      if ($status) {
        $rows[] = ['type' => $channel, 'status' => $status];
      }
    }
    if ($rows) {
      echo '<div class="didit-admin-order"><strong>' . esc_html__('Didit checks on this order:', 'didit-verify') . '</strong>';
      echo Didit_Verify_Report::render(['checks' => $rows]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper.
      echo '</div>';
    }
  }

  /* ── Phone and email codes ── */

  public static function enabled_channels(): array
  {
    return array_values(array_filter([
      get_option('didit_contact_phone', false) ? 'phone' : '',
      get_option('didit_contact_email', false) ? 'email' : '',
    ]));
  }

  public static function register_routes()
  {
    foreach (['send', 'check'] as $step) {
      register_rest_route('didit/v1', '/contact/' . $step, [
        'methods' => 'POST',
        'callback' => [__CLASS__, 'rest_contact_' . $step],
        'permission_callback' => [__CLASS__, 'contact_permission'],
      ]);
    }
  }

  /**
   * The order key alone is not enough: the request must also carry the access token that
   * contact_box() only hands out after WooCommerce's own order-detail checks passed
   * (only on WooCommerce's authorized order-detail path), and an order with an account needs
   * its logged-in owner.
   */
  public static function contact_permission($request)
  {
    $nonce = $request->get_header('x_wp_nonce');
    if (!$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
      return new WP_Error('rest_forbidden', __('Invalid security token.', 'didit-verify'), ['status' => 403]);
    }
    $order = self::request_order($request);
    $input = $request->get_json_params();
    $access = is_array($input) ? sanitize_text_field((string) ($input['access'] ?? '')) : '';
    if (!$order || '' === $access || !wp_verify_nonce($access, self::access_action($order))
      || ($order->get_customer_id() && get_current_user_id() !== (int) $order->get_customer_id())) {
      return new WP_Error('rest_forbidden', __('Order not found.', 'didit-verify'), ['status' => 403]);
    }
    return true;
  }

  /** Bound to the order and its key, and (through the nonce) to the visitor's login session. */
  private static function access_action($order): string
  {
    return 'didit_contact_' . (int) $order->get_id() . '|' . $order->get_order_key();
  }

  private static function request_order($request)
  {
    $input = $request->get_json_params();
    if (!is_array($input) || !function_exists('wc_get_order')) {
      return null;
    }
    $order = wc_get_order(absint($input['order_id'] ?? 0));
    $key = sanitize_text_field((string) ($input['order_key'] ?? ''));
    return $order && '' !== $key && hash_equals($order->get_order_key(), $key) ? $order : null;
  }

  private static function request_channel($request)
  {
    $input = $request->get_json_params();
    $channel = is_array($input) ? (string) ($input['channel'] ?? '') : '';
    return in_array($channel, self::enabled_channels(), true)
      ? $channel
      : new WP_Error('didit_channel_disabled', __('This check is not available.', 'didit-verify'), ['status' => 400]);
  }

  /** The order's own phone in international format, or its email. Empty when it cannot be determined safely. */
  public static function contact_value($order, string $channel): string
  {
    if ('email' === $channel) {
      return sanitize_email($order->get_billing_email());
    }
    $prefix = '';
    if (function_exists('WC') && WC()->countries && is_callable([WC()->countries, 'get_country_calling_code'])) {
      // A string such as '+44' or '+441534', or a list such as ['+1787', '+1939'].
      $prefix = WC()->countries->get_country_calling_code($order->get_billing_country());
    }
    return self::phone_e164((string) $order->get_billing_phone(), (string) $order->get_billing_country(), $prefix);
  }

  /** Countries whose national numbers start with a trunk 0 that is dropped after the country code. */
  const TRUNK_ZERO = ['AT', 'AU', 'BA', 'BD', 'BE', 'BG', 'CH', 'CN', 'DE', 'EG', 'FI', 'FR', 'GB', 'GG', 'HR', 'ID',
    'IE', 'IL', 'IM', 'IN', 'JE', 'JP', 'KE', 'KR', 'LK', 'ME', 'MK', 'MY', 'NG', 'NL', 'NZ', 'PH', 'PK', 'RO', 'RS',
    'SE', 'SI', 'SK', 'TH', 'TR', 'TW', 'UA', 'VN', 'ZA'];
  /** Countries without a trunk prefix: the national number follows the country code unchanged. */
  const NO_TRUNK = ['CY', 'CZ', 'DK', 'EE', 'ES', 'GR', 'HK', 'IS', 'LU', 'LV', 'MO', 'MT', 'NO', 'PL', 'PT', 'SG'];
  /** Countries whose leading 0 is part of the number and is kept after the country code. */
  const KEEP_ZERO = ['IT', 'SM', 'VA'];
  /**
   * WooCommerce gives some countries their country code plus an area prefix (Jersey
   * +441534, Guernsey +441481, Isle of Man +441624). The country code is the part before
   * the prefix; the prefix is already part of a full national number.
   */
  const SHARED_CODE = ['GG' => '44', 'IM' => '44', 'JE' => '44'];

  /**
   * Convert a billing phone to E.164 without guessing. Numbers written with + or 00 are
   * taken as international. National numbers are converted only for countries whose
   * trunk-prefix rule is known (a trunk 0 is dropped, Italy's leading 0 is kept); anything
   * else returns '' so no code is sent to a possibly different number.
   *
   * @param string|string[] $calling_code WooCommerce calling code(s) of the billing country.
   */
  public static function phone_e164(string $raw, string $country, $calling_code): string
  {
    $raw = trim($raw);
    $digits = (string) preg_replace('/\D+/', '', $raw);
    $codes = array_values(array_filter(array_map(function ($code) {
      return (string) preg_replace('/\D+/', '', (string) $code);
    }, (array) $calling_code)));
    $country = strtoupper($country);
    if ('VA' === $country) {
      $codes = ['39'];
    }
    $number = '';
    if ('' === $digits) {
      return '';
    } elseif (0 === strpos($raw, '+')) {
      $number = $digits;
    } elseif (0 === strpos($digits, '00')) {
      $number = substr($digits, 2);
    } elseif (!$codes) {
      return '';
    } elseif ('1' === $codes[0][0]) {
      // North American Numbering Plan (+1, and territories such as +1787 or +1671): the
      // national number is a 3-digit area code and 7 digits.
      $areas = array_values(array_filter(array_map(function ($code) {
        return substr($code, 1);
      }, $codes)));
      if (10 === strlen($digits) && '1' !== $digits[0]) {
        $number = '1' . $digits;
      } elseif (11 === strlen($digits) && '1' === $digits[0]) {
        $number = $digits;
      } elseif (7 === strlen($digits) && 1 === count($areas) && 3 === strlen($areas[0])) {
        $number = '1' . $areas[0] . $digits;
      }
    } elseif (count($codes) > 1) {
      return '';
    } elseif (in_array($country, self::KEEP_ZERO, true)) {
      $number = $codes[0] . $digits;
    } elseif (isset(self::SHARED_CODE[$country])) {
      $base = self::SHARED_CODE[$country];
      $area = 0 === strpos($codes[0], $base) ? substr($codes[0], strlen($base)) : '';
      $national = '0' === $digits[0] ? substr($digits, 1) : $digits;
      // A full national number (10 digits, e.g. 01534 123456 or 07797 123456) already
      // carries its area; a 6-digit local number gets the island's area prefix.
      if (6 === strlen($national) && '' !== $area) {
        $national = $area . $national;
      }
      $number = $base . $national;
    } elseif (in_array($country, self::TRUNK_ZERO, true)) {
      $number = $codes[0] . ('0' === $digits[0] ? substr($digits, 1) : $digits);
    } elseif (in_array($country, self::NO_TRUNK, true) && '0' !== $digits[0]) {
      $number = $codes[0] . $digits;
    }
    $length = strlen($number);
    return $length >= 8 && $length <= 15 && '0' !== $number[0] ? '+' . $number : '';
  }

  /** A billing phone is present but cannot be turned into an international number safely. */
  private static function phone_needs_international($order): bool
  {
    return '' !== trim((string) $order->get_billing_phone()) && '' === self::contact_value($order, 'phone');
  }

  /** Keyed hash of a normalized contact, used to bind approvals and to count requests per recipient. */
  public static function contact_hash(string $channel, string $value): string
  {
    $secret = function_exists('wp_salt') ? wp_salt('auth') : home_url('/');
    return hash_hmac('sha256', $channel . '|' . strtolower($value), $secret);
  }

  /** Approved, and for the contact that is on the order now (not one a merchant has since replaced). */
  public static function contact_approved($order, string $channel): bool
  {
    $value = self::contact_value($order, $channel);
    $bound = (string) $order->get_meta('_didit_' . $channel . '_verified_hash');
    return 'Approved' === $order->get_meta('_didit_' . $channel . '_status') && '' !== $value && '' !== $bound
      && hash_equals($bound, self::contact_hash($channel, $value));
  }

  const MAX_RECIPIENT_SENDS = 5;
  const MAX_REQUESTER_SENDS = 10;
  const MAX_REQUESTER_CHECKS = 20;

  private static function requester(): string
  {
    if (is_user_logged_in()) {
      return 'u' . get_current_user_id();
    }
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    return 'ip' . $ip;
  }

  /**
   * Budgets checked before every paid call: per order, channel and step; per recipient
   * (across orders) for sends; and per requester (user or IP). All buckets are counted
   * under one lock, and nothing is counted unless every bucket has room.
   */
  private static function over_limit($order, string $channel, string $step, string $value = ''): bool
  {
    $requester = substr(hash('sha256', self::requester()), 0, 32);
    $buckets = ['didit_contact_' . $step . '_' . $channel . '_' . $order->get_id() => self::MAX_CONTACT_ATTEMPTS];
    if ('send' === $step) {
      $buckets['didit_contact_to_' . substr(self::contact_hash($channel, $value), 0, 32)] = self::MAX_RECIPIENT_SENDS;
      $buckets['didit_contact_by_send_' . $requester] = self::MAX_REQUESTER_SENDS;
    } else {
      $buckets['didit_contact_by_check_' . $requester] = self::MAX_REQUESTER_CHECKS;
    }
    return !self::consume($buckets);
  }

  private static function consume(array $buckets): bool
  {
    $token = Didit_Verify_Lock::acquire(self::LOCK, 30);
    if ('' === $token) {
      return false;
    }
    $now = time();
    $ok = true;
    foreach ($buckets as $key => $max) {
      $bucket = get_transient($key);
      if (is_array($bucket) && $bucket[1] > $now && $bucket[0] >= $max) {
        $ok = false;
      }
    }
    if ($ok) {
      foreach (array_keys($buckets) as $key) {
        $bucket = get_transient($key);
        $bucket = is_array($bucket) && $bucket[1] > $now ? [$bucket[0] + 1, $bucket[1]] : [1, $now + HOUR_IN_SECONDS];
        set_transient($key, $bucket, max(1, $bucket[1] - $now));
      }
    }
    Didit_Verify_Lock::release(self::LOCK, $token);
    return $ok;
  }

  const LOCK = 'didit_contact_lock';

  private static function international_error(): WP_Error
  {
    return new WP_Error('didit_phone_not_international', __('We cannot tell the country code of the phone on this order. Please contact the store to update it in international format (for example +44 20 7946 0000).', 'didit-verify'), ['status' => 400]);
  }

  public static function rest_contact_send($request)
  {
    $order = self::request_order($request);
    $channel = self::request_channel($request);
    if (is_wp_error($channel)) {
      return $channel;
    }
    if (self::contact_approved($order, $channel)) {
      return rest_ensure_response(['status' => 'Approved']);
    }
    $value = self::contact_value($order, $channel);
    if ('' === $value) {
      return 'phone' === $channel && self::phone_needs_international($order)
        ? self::international_error()
        : new WP_Error('didit_contact_missing', __('The order has no contact to verify.', 'didit-verify'), ['status' => 400]);
    }
    if (self::over_limit($order, $channel, 'send', $value)) {
      return new WP_Error('rate_limit', __('Too many codes requested. Please try again later.', 'didit-verify'), ['status' => 429]);
    }
    $body = 'phone' === $channel
      ? ['phone_number' => $value, 'vendor_data' => 'order-' . $order->get_id()]
      : ['email' => $value, 'vendor_data' => 'order-' . $order->get_id()];
    // Mark this send as in flight on the order. Erasure removes the mark, so a send
    // that returns after the order's data was erased records nothing.
    $order_id = (int) $order->get_id();
    $flight = bin2hex(random_bytes(8));
    $key = '_didit_' . $channel . '_in_flight';
    $marked = Didit_Verify_Lock::with(self::order_lock($order_id), function () use ($order_id, $key, $flight) {
      $fresh = self::fresh_order($order_id);
      if (!$fresh) {
        return false;
      }
      $marks = $fresh->get_meta($key);
      $marks = is_array($marks) ? $marks : [];
      $marks[] = $flight;
      $fresh->update_meta_data($key, $marks);
      $fresh->save();
      return true;
    }, false);
    if (!$marked) {
      return new WP_Error('didit_busy', __('Something went wrong. Please try again.', 'didit-verify'), ['status' => 503]);
    }
    $data = Didit_Verify_Api::request('POST', '/v3/' . $channel . '/send/', $body, [], 20);
    $request_id = is_array($data) && is_string($data['request_id'] ?? null) ? sanitize_text_field($data['request_id']) : '';
    $status = is_array($data) ? (string) ($data['status'] ?? '') : '';
    $hash = self::contact_hash($channel, $value);
    $recorded = Didit_Verify_Lock::with(self::order_lock($order_id), function () use ($order_id, $key, $flight, $channel, $hash, $request_id, $status) {
      $fresh = self::fresh_order($order_id);
      $marks = $fresh ? $fresh->get_meta($key) : [];
      $marks = is_array($marks) ? $marks : [];
      if (!in_array($flight, $marks, true)) {
        return false;
      }
      $marks = array_values(array_diff($marks, [$flight]));
      if ($marks) {
        $fresh->update_meta_data($key, $marks);
      } else {
        $fresh->delete_meta_data($key);
      }
      if ('' !== $request_id) {
        // Kept so the personal-data eraser can delete the check at Didit.
        self::remember_didit_id($fresh, '_didit_' . $channel . '_request_ids', $request_id);
      }
      // "Retry" means a code was sent again while an earlier one was still pending.
      if (in_array($status, ['Success', 'Retry'], true)) {
        $fresh->update_meta_data('_didit_' . $channel . '_sent_hash', $hash);
      }
      $fresh->save();
      return true;
    }, 'busy', 200);
    if ('busy' === $recorded) {
      return new WP_Error('didit_busy', __('Something went wrong. Please try again.', 'didit-verify'), ['status' => 503]);
    }
    if (!$recorded) {
      // The order's Didit data was erased meanwhile: the check Didit just stored goes too.
      if ('' !== $request_id) {
        Didit_Verify_Api::delete_session($request_id);
      }
      return new WP_Error('didit_contact_not_sent', __('We could not send a code to this contact. Please contact the store.', 'didit-verify'), ['status' => 409]);
    }
    if (is_wp_error($data)) {
      return $data;
    }
    if (!in_array($status, ['Success', 'Retry'], true)) {
      return new WP_Error('didit_contact_not_sent', __('We could not send a code to this contact. Please contact the store.', 'didit-verify'), ['status' => 422]);
    }
    return rest_ensure_response(['status' => 'Sent']);
  }

  public static function rest_contact_check($request)
  {
    $order = self::request_order($request);
    $channel = self::request_channel($request);
    if (is_wp_error($channel)) {
      return $channel;
    }
    $input = $request->get_json_params();
    $code = preg_replace('/[^A-Za-z0-9]/', '', (string) ($input['code'] ?? ''));
    if ('' === $code || strlen($code) > 12) {
      return new WP_Error('didit_code_invalid', __('Enter the code you received.', 'didit-verify'), ['status' => 400]);
    }
    $value = self::contact_value($order, $channel);
    $hash = '' !== $value ? self::contact_hash($channel, $value) : '';
    $sent = (string) $order->get_meta('_didit_' . $channel . '_sent_hash');
    if ('' === $hash || '' === $sent || !hash_equals($sent, $hash)) {
      return new WP_Error('didit_code_stale', __('The contact on this order has changed. Request a new code.', 'didit-verify'), ['status' => 409]);
    }
    if (self::over_limit($order, $channel, 'check')) {
      return new WP_Error('rate_limit', __('Too many attempts. Please try again later.', 'didit-verify'), ['status' => 429]);
    }
    $body = 'phone' === $channel ? ['phone_number' => $value, 'code' => $code] : ['email' => $value, 'code' => $code];
    $data = Didit_Verify_Api::request('POST', '/v3/' . $channel . '/check/', $body, [], 20);
    if (is_wp_error($data)) {
      return $data;
    }
    $result = (string) ($data['status'] ?? '');
    if ('Approved' !== $result) {
      return new WP_Error('didit_code_rejected', __('That code is not valid. Check it or request a new one.', 'didit-verify'), ['status' => 422]);
    }
    // Written under the order's lock, and only while the code sent to this contact is
    // still recorded: erasure removes it, so an approval arriving after the order's data
    // was erased is not written back.
    $order_id = (int) $order->get_id();
    $written = Didit_Verify_Lock::with(self::order_lock($order_id), function () use ($order_id, $channel, $hash) {
      $fresh = self::fresh_order($order_id);
      $sent = $fresh ? (string) $fresh->get_meta('_didit_' . $channel . '_sent_hash') : '';
      if ('' === $sent || !hash_equals($sent, $hash)) {
        return false;
      }
      $fresh->update_meta_data('_didit_' . $channel . '_status', 'Approved');
      $fresh->update_meta_data('_didit_' . $channel . '_verified_hash', $hash);
      self::add_result_note($fresh, 'phone' === $channel
        ? __('Didit: billing phone verified with a one-time code.', 'didit-verify')
        : __('Didit: billing email verified with a one-time code.', 'didit-verify'));
      $fresh->save();
      return true;
    }, 'busy', 200);
    if ('busy' === $written) {
      return new WP_Error('didit_busy', __('Something went wrong. Please try again.', 'didit-verify'), ['status' => 503]);
    }
    if (!$written) {
      return new WP_Error('didit_code_stale', __('The contact on this order has changed. Request a new code.', 'didit-verify'), ['status' => 409]);
    }
    return rest_ensure_response(['status' => 'Approved']);
  }

  /**
   * Defence in depth for the hooks that render the box. Those hooks already run only on
   * WooCommerce's authorized order-detail path (its email check for guests, its login
   * check for account orders); this adds that an order placed with an account is shown
   * only to its logged-in owner (even when woocommerce_order_received_verify_known_shoppers
   * is turned off), and that a guest order needs its own key in the URL.
   */
  public static function customer_can_access($order): bool
  {
    if (!$order) {
      return false;
    }
    $customer_id = (int) $order->get_customer_id();
    if ($customer_id) {
      return get_current_user_id() === $customer_id;
    }
    $url_key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- capability check, not a state change.
    return '' !== $url_key && hash_equals($order->get_order_key(), $url_key);
  }

  /**
   * Build the box. Call it only from a hook WooCommerce runs after its own order-detail
   * checks (see wc_hooks()); it is not an authorization check on its own.
   */
  public static function contact_box($order): string
  {
    static $rendered = [];
    $channels = self::enabled_channels();
    if (!$channels || !$order || isset($rendered[$order->get_id()]) || !self::customer_can_access($order)) {
      return '';
    }
    $rows = '';
    foreach ($channels as $channel) {
      $value = self::contact_value($order, $channel);
      $label = 'phone' === $channel ? __('Phone', 'didit-verify') : __('Email', 'didit-verify');
      if ('' === $value) {
        if ('phone' === $channel && self::phone_needs_international($order)) {
          $rows .= sprintf('<p class="didit-contact-note">%s: %s</p>', esc_html($label), esc_html(self::international_error()->get_error_message()));
        }
        continue;
      }
      if (self::contact_approved($order, $channel)) {
        $rows .= sprintf('<p class="didit-contact-done">%s: %s ✓</p>', esc_html($label), esc_html($value));
        continue;
      }
      $rows .= sprintf(
        '<div class="didit-contact" data-channel="%1$s">
          <p><strong>%2$s</strong> %3$s</p>
          <button type="button" class="button didit-contact-send">%4$s</button>
          <span class="didit-contact-code" hidden>
            <label class="screen-reader-text" for="didit-code-%1$s">%5$s</label>
            <input type="text" inputmode="numeric" autocomplete="one-time-code" id="didit-code-%1$s" maxlength="12" placeholder="%5$s" />
            <button type="button" class="button didit-contact-check">%6$s</button>
          </span>
          <p class="didit-feedback" role="status" aria-live="polite"></p>
        </div>',
        esc_attr($channel),
        esc_html($label),
        esc_html($value),
        esc_html__('Send code', 'didit-verify'),
        esc_attr__('Code', 'didit-verify'),
        esc_html__('Confirm', 'didit-verify')
      );
    }
    if ('' === $rows) {
      return '';
    }
    $rendered[$order->get_id()] = true;
    wp_enqueue_script('didit-contact', DIDIT_VERIFY_URL . 'assets/js/didit-contact.js', [], DIDIT_VERIFY_VERSION, true);
    wp_localize_script('didit-contact', 'diditContact', [
      'restUrl' => esc_url_raw(rest_url('didit/v1/contact/')),
      'nonce' => wp_create_nonce('wp_rest'),
      'orderId' => (int) $order->get_id(),
      'orderKey' => $order->get_order_key(),
      'access' => wp_create_nonce(self::access_action($order)),
      'i18n' => [
        'sent' => __('Code sent. Enter it below.', 'didit-verify'),
        'verified' => __('Verified. Thank you!', 'didit-verify'),
        'error' => __('Something went wrong. Please try again.', 'didit-verify'),
      ],
    ]);
    return sprintf(
      '<section class="didit-verify-wrap didit-contact-box"><h3>%s</h3><p>%s</p>%s</section>',
      esc_html__('Confirm your contact details', 'didit-verify'),
      esc_html__('We send a one-time code to the contact on this order.', 'didit-verify'),
      $rows
    );
  }

  public static function contact_box_echo($order_id)
  {
    echo self::contact_box(wc_get_order($order_id)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
  }

  /** render_block filter of the confirmation summary: empty content means WooCommerce withheld the details. */
  public static function contact_box_block($content)
  {
    if ('' === trim((string) $content) || !function_exists('get_query_var')) {
      return $content;
    }
    $order = wc_get_order(absint(get_query_var('order-received')));
    return $order ? $content . self::contact_box($order) : $content;
  }
}
