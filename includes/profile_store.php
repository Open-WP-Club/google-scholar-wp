<?php

namespace WPScholar;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * Stores additional Scholar profiles without changing the legacy default
 * profile options used by existing installations.
 *
 * Each additional profile gets its own option (data/status/meta bundled
 * together) instead of sharing one big option, so a cron scrape of profile
 * A and an admin import of profile B never read-modify-write the same row.
 * ponytail: writes to the SAME profile from two overlapping requests can
 * still race (last write wins) - add per-profile locking if that's ever
 * hit in practice.
 */
class ProfileStore
{
  private const INDEX_OPTION_NAME = 'scholar_profile_profiles_index';
  private const PROFILE_OPTION_PREFIX = 'scholar_profile_profile_';

  public static function normalize_id($profile_id): string
  {
    return sanitize_text_field(trim((string) $profile_id));
  }

  public static function is_valid_id($profile_id): bool
  {
    $profile_id = self::normalize_id($profile_id);
    return strlen($profile_id) >= 8
      && strlen($profile_id) <= 20
      && preg_match('/^[a-zA-Z0-9_-]+$/', $profile_id) === 1;
  }

  private static function option_name_for(string $profile_id): string
  {
    return self::PROFILE_OPTION_PREFIX . md5($profile_id);
  }

  private static function get_record(string $profile_id): array
  {
    $record = get_option(self::option_name_for($profile_id), array());
    return is_array($record) ? $record : array();
  }

  private static function update_record(string $profile_id, array $record): void
  {
    // Not autoloaded: a profile's publication list can be large and is only
    // needed on pages that render that profile, not on every request.
    update_option(self::option_name_for($profile_id), $record, false);
  }

  public static function get_ids($default_id = ''): array
  {
    $ids = array();
    $default_id = self::normalize_id($default_id);
    if ($default_id !== '' && self::is_valid_id($default_id)) {
      $ids[] = $default_id;
    }

    $index = get_option(self::INDEX_OPTION_NAME, array());
    foreach ((is_array($index) ? $index : array()) as $profile_id) {
      if (self::is_valid_id($profile_id) && !in_array($profile_id, $ids, true)) {
        $ids[] = $profile_id;
      }
    }

    return $ids;
  }

  public static function set_registered_ids(array $profile_ids, $default_id = ''): array
  {
    $default_id = self::normalize_id($default_id);
    $ids = array();
    foreach ($profile_ids as $profile_id) {
      $profile_id = self::normalize_id($profile_id);
      if (!self::is_valid_id($profile_id) || $profile_id === $default_id || in_array($profile_id, $ids, true)) {
        continue;
      }
      $ids[] = $profile_id;
    }

    // Drop stored data for profiles that are no longer registered.
    $previous_index = get_option(self::INDEX_OPTION_NAME, array());
    foreach (array_diff(is_array($previous_index) ? $previous_index : array(), $ids) as $removed_id) {
      delete_option(self::option_name_for($removed_id));
    }

    update_option(self::INDEX_OPTION_NAME, $ids);
    return $ids;
  }

  /**
   * The default profile's data lives in unkeyed options, so changing the
   * primary Profile ID must move it: otherwise the new ID would show (and
   * be validated against) the old profile's data. An additional profile
   * promoted to primary brings its record along; a former primary kept in
   * the additional list keeps its data. Call before set_registered_ids(),
   * which drops the promoted profile's own record.
   */
  public static function change_default_id($old_default_id, $new_default_id, array $additional_ids): void
  {
    $old_default_id = self::normalize_id($old_default_id);
    $new_default_id = self::normalize_id($new_default_id);
    if ($old_default_id === $new_default_id) {
      return;
    }

    $meta_keys = array('last_update', 'consecutive_failures', 'last_error_details', 'next_retry', 'last_manual_refresh');

    $old_record = array();
    $data = get_option('scholar_profile_data', null);
    if ($data !== null && $data !== false) {
      $old_record['data'] = $data;
    }
    $status = get_option('scholar_profile_data_status', null);
    if (is_array($status)) {
      $old_record['status'] = $status;
    }
    foreach ($meta_keys as $key) {
      $value = get_option('scholar_profile_' . $key, null);
      if ($value !== null && $value !== false) {
        $old_record[$key] = $value;
      }
    }

    $index = get_option(self::INDEX_OPTION_NAME, array());
    $was_additional = $new_default_id !== '' && in_array($new_default_id, is_array($index) ? $index : array(), true);
    $new_record = $was_additional ? self::get_record($new_default_id) : array();

    self::delete_all('');

    if (isset($new_record['data'])) {
      update_option('scholar_profile_data', $new_record['data']);
    }
    if (isset($new_record['status'])) {
      update_option('scholar_profile_data_status', $new_record['status']);
    }
    foreach ($meta_keys as $key) {
      if (isset($new_record[$key])) {
        update_option('scholar_profile_' . $key, $new_record[$key]);
      } else {
        delete_option('scholar_profile_' . $key);
      }
    }

    $keeps_old = $old_default_id !== '' && in_array($old_default_id, array_map(array(self::class, 'normalize_id'), $additional_ids), true);
    if ($keeps_old && !empty($old_record)) {
      self::update_record($old_default_id, $old_record);
    }
  }

  public static function is_registered($profile_id, $default_id = ''): bool
  {
    $profile_id = self::normalize_id($profile_id);
    return $profile_id !== '' && in_array($profile_id, self::get_ids($default_id), true);
  }

  public static function get_data($profile_id, $default_id = '')
  {
    $profile_id = self::normalize_id($profile_id);
    if ($profile_id === '' || $profile_id === self::normalize_id($default_id)) {
      return get_option('scholar_profile_data');
    }

    return self::get_record($profile_id)['data'] ?? null;
  }

  public static function set_data($profile_id, array $data, $default_id = ''): void
  {
    $profile_id = self::normalize_id($profile_id);
    if ($profile_id === '' || $profile_id === self::normalize_id($default_id)) {
      update_option('scholar_profile_data', $data);
      return;
    }

    $record = self::get_record($profile_id);
    $record['data'] = $data;
    self::update_record($profile_id, $record);
  }

  public static function get_status($profile_id, $default_id = ''): array
  {
    $profile_id = self::normalize_id($profile_id);
    if ($profile_id === '' || $profile_id === self::normalize_id($default_id)) {
      $status = get_option('scholar_profile_data_status', self::default_status());
      return is_array($status) ? $status : self::default_status();
    }

    $status = self::get_record($profile_id)['status'] ?? null;
    return is_array($status) ? $status : self::default_status();
  }

  public static function set_status($profile_id, array $status, $default_id = ''): void
  {
    $profile_id = self::normalize_id($profile_id);
    if ($profile_id === '' || $profile_id === self::normalize_id($default_id)) {
      update_option('scholar_profile_data_status', $status);
      return;
    }

    $record = self::get_record($profile_id);
    $record['status'] = $status;
    self::update_record($profile_id, $record);
  }

  public static function get_meta($profile_id, string $key, $default = 0, $default_id = '')
  {
    $profile_id = self::normalize_id($profile_id);
    if ($profile_id === '' || $profile_id === self::normalize_id($default_id)) {
      return get_option('scholar_profile_' . $key, $default);
    }

    return self::get_record($profile_id)[$key] ?? $default;
  }

  public static function set_meta($profile_id, string $key, $value, $default_id = ''): void
  {
    $profile_id = self::normalize_id($profile_id);
    if ($profile_id === '' || $profile_id === self::normalize_id($default_id)) {
      update_option('scholar_profile_' . $key, $value);
      return;
    }

    $record = self::get_record($profile_id);
    $record[$key] = $value;
    self::update_record($profile_id, $record);
  }

  public static function delete_meta($profile_id, string $key, $default_id = ''): void
  {
    $profile_id = self::normalize_id($profile_id);
    if ($profile_id === '' || $profile_id === self::normalize_id($default_id)) {
      delete_option('scholar_profile_' . $key);
      return;
    }

    $record = self::get_record($profile_id);
    if (isset($record[$key])) {
      unset($record[$key]);
      self::update_record($profile_id, $record);
    }
  }

  /**
   * Wipe everything stored for a profile (data, status, and all meta).
   */
  public static function delete_all($profile_id, $default_id = ''): void
  {
    $profile_id = self::normalize_id($profile_id);
    if ($profile_id === '' || $profile_id === self::normalize_id($default_id)) {
      delete_option('scholar_profile_data');
      delete_option('scholar_profile_last_update');
      delete_option('scholar_profile_data_status');
      delete_option('scholar_profile_consecutive_failures');
      return;
    }

    delete_option(self::option_name_for($profile_id));
  }

  private static function default_status(): array
  {
    return array(
      'status' => 'unknown',
      'message' => 'No status information available',
      'timestamp' => 0,
      'consecutive_failures' => 0
    );
  }
}
