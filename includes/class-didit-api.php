<?php
/**
 * Small client for the Didit verification API, shared by the plugin's features.
 *
 * The API key never leaves the server and is never logged.
 */

if (!defined('ABSPATH')) {
  exit;
}

final class Didit_Verify_Api
{
  const BASE_URL = 'https://verification.didit.me';

  /**
   * Call the API and return the decoded body.
   *
   * @param string     $method  GET or POST.
   * @param string     $path    Path starting with /v3/.
   * @param array|null $body    JSON body for POST.
   * @param array      $headers Extra headers (for example Idempotency-Key).
   * @param int        $timeout Seconds.
   * @return array|WP_Error Decoded JSON object, or an error that is safe to show to an admin.
   */
  public static function request(string $method, string $path, $body = null, array $headers = [], int $timeout = 15)
  {
    $api_key = (string) get_option('didit_api_key', '');
    if ('' === $api_key) {
      return new WP_Error('didit_not_configured', __('Add your Didit API key first.', 'didit-verify'), ['status' => 503]);
    }
    $args = [
      'headers' => array_merge(['x-api-key' => $api_key, 'Accept' => 'application/json'], $headers),
      'timeout' => $timeout,
    ];
    $url = self::BASE_URL . $path;
    if ('POST' === $method) {
      $args['headers']['Content-Type'] = 'application/json';
      $args['body'] = wp_json_encode(null === $body ? new stdClass() : $body);
      $response = wp_remote_post($url, $args);
    } else {
      $response = wp_remote_get($url, $args);
    }
    if (is_wp_error($response) || !is_array($response)) {
      return new WP_Error('didit_unreachable', __('Didit could not be reached. Please try again.', 'didit-verify'), ['status' => 503]);
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode((string) wp_remote_retrieve_body($response), true);
    if (401 === $code || 403 === $code) {
      return new WP_Error('didit_unauthorized', __('Didit rejected the API key. Check it in the Connection settings.', 'didit-verify'), ['status' => $code]);
    }
    if ($code < 200 || $code >= 300 || !is_array($data)) {
      return new WP_Error('didit_api_error', __('Didit returned an error. Please try again.', 'didit-verify'), ['status' => $code ?: 502]);
    }
    return $data;
  }

  /** Session IDs this request already deleted at Didit, so one erasure never asks twice. */
  private static $deleted = [];

  /**
   * Delete one Didit session (a verification, an AML screening or a phone or email
   * check: each is stored at Didit as a session) as a privacy erasure, which also purges
   * any face template kept for the person. Returns true once Didit confirms the session
   * no longer exists (deleted now, or already gone), false when that is not confirmed.
   */
  public static function delete_session(string $session_id): bool
  {
    if (1 !== preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i', $session_id)) {
      return true;
    }
    if (isset(self::$deleted[$session_id])) {
      return true;
    }
    $api_key = (string) get_option('didit_api_key', '');
    if ('' === $api_key || !function_exists('wp_remote_request')) {
      return false;
    }
    $response = wp_remote_request(self::BASE_URL . '/v3/session/' . rawurlencode($session_id) . '/delete/', [
      'method' => 'DELETE',
      'headers' => [
        'x-api-key' => $api_key,
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        // A retry after a lost response gets the first answer instead of a 404.
        'Idempotency-Key' => substr(hash('sha256', home_url('/') . '|erase|' . $session_id), 0, 64),
      ],
      'body' => wp_json_encode(['deletion_instruction' => 'privacy_erasure']),
      'timeout' => 20,
    ]);
    if (is_wp_error($response) || !is_array($response)) {
      return false;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    // 404: no session with this ID exists any more at Didit.
    if (in_array($code, [200, 202, 204, 404], true)) {
      self::$deleted[$session_id] = true;
      return true;
    }
    return false;
  }

  /**
   * Delete several sessions at Didit. Returns the IDs Didit did not confirm as deleted.
   *
   * @param string[] $session_ids
   * @return string[]
   */
  public static function delete_sessions(array $session_ids): array
  {
    $failed = [];
    foreach (array_unique(array_filter(array_map('strval', $session_ids))) as $session_id) {
      if (!self::delete_session($session_id)) {
        $failed[] = $session_id;
      }
    }
    return $failed;
  }
}
