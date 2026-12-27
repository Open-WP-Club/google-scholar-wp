<?php

namespace WPScholar\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the plugin-level functions in includes/functions.php
 * (loaded by tests/bootstrap.php, the same file wp-google-scholar.php loads).
 */
class PluginTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    // ==========================================
    // wp_scholar_log_level_allows()
    // ==========================================

    public function test_log_level_allows_same_and_higher_levels(): void
    {
        $this->assertTrue(wp_scholar_log_level_allows('warning', 'warning'));
        $this->assertTrue(wp_scholar_log_level_allows('error', 'warning'));
        $this->assertTrue(wp_scholar_log_level_allows('debug', 'debug'));
    }

    public function test_log_level_blocks_lower_levels(): void
    {
        $this->assertFalse(wp_scholar_log_level_allows('debug', 'info'));
        $this->assertFalse(wp_scholar_log_level_allows('info', 'warning'));
        $this->assertFalse(wp_scholar_log_level_allows('warning', 'error'));
    }

    public function test_log_level_unknown_values_fall_back_to_info(): void
    {
        $this->assertTrue(wp_scholar_log_level_allows('bogus', 'info'));
        $this->assertTrue(wp_scholar_log_level_allows('info', 'bogus'));
        $this->assertFalse(wp_scholar_log_level_allows('debug', 'bogus'));
    }

    public function test_log_is_noop_when_debug_log_disabled(): void
    {
        // WP_DEBUG_LOG is false in the test environment: logging must not
        // touch the database at all.
        Functions\expect('get_option')->never();

        wp_scholar_log('message', 'error');

        $this->addToAssertionCount(1);
    }

    // ==========================================
    // wp_scholar_admin_notices()
    // ==========================================

    private function stubNoticeOptions(int $failures, string $profileId, $errorDetails = false): void
    {
        Functions\when('get_option')->alias(function ($name, $default = false) use ($failures, $profileId, $errorDetails) {
            switch ($name) {
                case 'scholar_profile_consecutive_failures':
                    // Options come back from the database as strings.
                    return (string) $failures;
                case 'scholar_profile_settings':
                    return array('profile_id' => $profileId);
                case 'scholar_profile_last_error_details':
                    return $errorDetails;
            }
            return $default;
        });
        Functions\when('admin_url')->alias(function ($path = '') {
            return 'https://example.com/wp-admin/' . $path;
        });
        Functions\when('wp_kses')->returnArg(1);
    }

    private function renderNotice(): string
    {
        ob_start();
        wp_scholar_admin_notices();
        return ob_get_clean();
    }

    public function test_admin_notice_skipped_without_manage_options(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        Functions\expect('get_option')->never();

        $this->assertSame('', $this->renderNotice());
    }

    public function test_admin_notice_shown_at_failure_threshold(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_current_screen')->justReturn((object) array('id' => 'dashboard'));
        $this->stubNoticeOptions(WP_SCHOLAR_MAX_CONSECUTIVE_FAILURES, 'ABCDEFGHIJKL', array('type' => 'blocked_access'));

        $html = $this->renderNotice();

        $this->assertStringContainsString('notice-warning', $html);
        $this->assertStringContainsString('5 consecutive update failures', $html);
        $this->assertStringContainsString('blocked by Google Scholar', $html);
        $this->assertStringContainsString('page=scholar-profile-settings', $html);
    }

    public function test_admin_notice_skipped_below_threshold(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_current_screen')->justReturn((object) array('id' => 'dashboard'));
        $this->stubNoticeOptions(WP_SCHOLAR_MAX_CONSECUTIVE_FAILURES - 1, 'ABCDEFGHIJKL');

        $this->assertSame('', $this->renderNotice());
    }

    public function test_admin_notice_skipped_without_profile_id(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_current_screen')->justReturn((object) array('id' => 'dashboard'));
        $this->stubNoticeOptions(10, '');

        $this->assertSame('', $this->renderNotice());
    }

    public function test_admin_notice_skipped_on_own_settings_page(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_current_screen')->justReturn((object) array('id' => 'settings_page_scholar-profile-settings'));
        $this->stubNoticeOptions(10, 'ABCDEFGHIJKL');

        $this->assertSame('', $this->renderNotice());
    }

    // ==========================================
    // wp_scholar_cleanup_errors()
    // ==========================================

    public function test_cleanup_deletes_error_details_when_failure_count_is_string_zero(): void
    {
        // Regression: get_option() returns "0" (string) from the database;
        // a strict comparison against int 0 meant cleanup never ran.
        Functions\when('get_option')->alias(function ($name, $default = false) {
            return $name === 'scholar_profile_consecutive_failures' ? '0' : array('type' => 'old');
        });
        Functions\expect('delete_option')->once()->with('scholar_profile_last_error_details');

        wp_scholar_cleanup_errors();
    }

    public function test_cleanup_keeps_error_details_while_failures_remain(): void
    {
        Functions\when('get_option')->alias(function ($name, $default = false) {
            return $name === 'scholar_profile_consecutive_failures' ? '2' : array('type' => 'old');
        });
        Functions\expect('delete_option')->never();

        wp_scholar_cleanup_errors();
    }

    public function test_cleanup_noop_without_error_details(): void
    {
        Functions\when('get_option')->alias(function ($name, $default = false) {
            return $name === 'scholar_profile_consecutive_failures' ? 0 : false;
        });
        Functions\expect('delete_option')->never();

        wp_scholar_cleanup_errors();
    }

    // ==========================================
    // wp_scholar_activate()
    // ==========================================

    public function test_activation_creates_default_settings_on_fresh_install(): void
    {
        $saved = null;
        Functions\when('get_option')->justReturn(false);
        Functions\when('update_option')->alias(function ($name, $value) use (&$saved) {
            if ($name === 'scholar_profile_settings') {
                $saved = $value;
            }
            return true;
        });
        Functions\when('wp_next_scheduled')->justReturn(false);
        Functions\when('wp_schedule_event')->justReturn(true);
        Functions\when('delete_option')->justReturn(true);
        Functions\when('add_filter')->justReturn(true);
        Functions\when('add_action')->justReturn(true);

        wp_scholar_activate();

        $this->assertSame(wp_scholar_default_settings(), $saved);
    }

    public function test_activation_backfills_missing_keys_without_overwriting_existing(): void
    {
        $existing = array('profile_id' => 'ABCDEFGHIJKL', 'show_avatar' => '0', 'update_method' => 'browser');
        $saved = null;
        Functions\when('get_option')->alias(function ($name, $default = false) use ($existing) {
            return $name === 'scholar_profile_settings' ? $existing : $default;
        });
        Functions\when('update_option')->alias(function ($name, $value) use (&$saved) {
            $saved = $value;
            return true;
        });
        Functions\when('wp_next_scheduled')->justReturn(false);
        Functions\when('wp_schedule_event')->justReturn(true);
        Functions\when('wp_clear_scheduled_hook')->justReturn(0);
        Functions\when('delete_option')->justReturn(true);
        Functions\when('add_filter')->justReturn(true);
        Functions\when('add_action')->justReturn(true);

        wp_scholar_activate();

        $this->assertSame('0', $saved['show_avatar']);
        $this->assertSame('browser', $saved['update_method']);
        $this->assertSame('200', $saved['max_publications']);
        $this->assertSame('0', $saved['expand_authors']);
        $this->assertSame(array(), array_diff_key(wp_scholar_default_settings(), $saved));
    }

    // ==========================================
    // wp_scholar_uninstall()
    // ==========================================

    public function test_uninstall_removes_options_attachments_and_cron_events(): void
    {
        Functions\when('get_option')->alias(function ($name, $default = false) {
            if ($name === 'scholar_profile_settings') {
                return array('profile_id' => 'DEFAULTID123');
            }
            if ($name === 'scholar_profile_profiles_index') {
                return array('EXTRAPROFILE1');
            }
            return $default;
        });
        Functions\when('sanitize_text_field')->returnArg(1);

        $deleted = array();
        Functions\when('delete_option')->alias(function ($name) use (&$deleted) {
            $deleted[] = $name;
            return true;
        });
        Functions\expect('get_posts')->once()->andReturn(array(11, 12));
        Functions\expect('wp_delete_attachment')->twice();
        Functions\expect('wp_clear_scheduled_hook')->twice();

        wp_scholar_uninstall();

        $this->assertContains('scholar_profile_settings', $deleted);
        $this->assertContains('scholar_profile_data', $deleted);
        $this->assertContains('scholar_profile_log_level', $deleted);
        $this->assertContains('scholar_profile_next_retry', $deleted);
        // Additional profile's bundled option is removed too.
        $this->assertContains('scholar_profile_profile_' . md5('EXTRAPROFILE1'), $deleted);
    }

    // ==========================================
    // wp_scholar_plugin_row_meta()
    // ==========================================

    public function test_row_meta_adds_links_for_this_plugin_only(): void
    {
        Functions\when('plugin_basename')->justReturn('google-scholar-wp/wp-google-scholar.php');

        $links = wp_scholar_plugin_row_meta(array('x'), 'google-scholar-wp/wp-google-scholar.php');
        $this->assertCount(3, $links);
        $this->assertStringContainsString('rel="noopener noreferrer"', $links['docs']);

        $this->assertSame(array('x'), wp_scholar_plugin_row_meta(array('x'), 'other/other.php'));
    }

    // ==========================================
    // wp_scholar_autoload()
    // ==========================================

    public function test_autoloader_ignores_other_namespaces(): void
    {
        wp_scholar_autoload('SomethingElse\\Settings');
        $this->assertFalse(class_exists('SomethingElse\\Settings', false));
    }

    public function test_autoloader_maps_every_plugin_class_to_an_existing_file(): void
    {
        foreach (array('Settings', 'Shortcode', 'Scheduler', 'Scraper', 'SEO', 'RestApi', 'ProfileStore') as $class) {
            $file = WP_SCHOLAR_PLUGIN_DIR . 'includes/' . strtolower($class) . '.php';
            $this->assertFileExists($file, "Autoloader path for WPScholar\\$class is missing");
        }
    }
}
