<?php

/**
 * Plugin-level functions: autoloader, lifecycle hooks, logging, and admin
 * notices. Kept free of file-scope side effects (no add_action/define calls)
 * so the unit tests can load and exercise the real implementations;
 * wp-google-scholar.php owns all hook registration.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Map WPScholar\Foo to includes/foo.php.
 */
function wp_scholar_autoload( $class ) {
	$prefix   = 'WPScholar\\';
	$base_dir = WP_SCHOLAR_PLUGIN_DIR . 'includes/';

	$len = strlen( $prefix );
	if ( strncmp( $prefix, $class, $len ) !== 0 ) {
		return;
	}

	$relative_class = substr( $class, $len );
	$file           = $base_dir . str_replace( '\\', '/', strtolower( $relative_class ) ) . '.php';

	if ( file_exists( $file ) ) {
		require $file;
	}
}

function wp_scholar_init() {
	load_plugin_textdomain( 'google-scholar-wp', false, dirname( plugin_basename( WP_SCHOLAR_PLUGIN_FILE ) ) . '/languages' );

	$settings = new WPScholar\Settings();
	new WPScholar\Shortcode();
	new WPScholar\Scheduler();
	new WPScholar\RestApi( $settings );
}

function wp_scholar_enqueue_admin_styles( $hook ) {
	// Only load on our settings page
	if ( 'settings_page_scholar-profile-settings' !== $hook ) {
		return;
	}

	wp_enqueue_style(
		'scholar-profile-admin-styles',
		WP_SCHOLAR_PLUGIN_URL . 'assets/css/admin-style.css',
		array(),
		WP_SCHOLAR_VERSION
	);
}

/**
 * Settings every install should have. Missing keys are back-filled on
 * activation so upgrades from older versions get sensible values.
 */
function wp_scholar_default_settings(): array {
	return array(
		'profile_id'        => '',
		'show_avatar'       => '1',
		'show_info'         => '1',
		'show_publications' => '1',
		'show_coauthors'    => '1',
		'update_frequency'  => 'weekly',
		'max_publications'  => '200',
		'update_method'     => 'server',
		'expand_authors'    => '0',
	);
}

function wp_scholar_activate() {
	wp_scholar_log( 'Google Scholar Profile plugin activated - Version: ' . WP_SCHOLAR_VERSION );

	// Settings must exist before the scheduler reads update_method/frequency.
	$options = get_option( 'scholar_profile_settings' );
	if ( ! is_array( $options ) || empty( $options ) ) {
		update_option( 'scholar_profile_settings', wp_scholar_default_settings() );
		wp_scholar_log( 'Default plugin settings created' );
	} else {
		$missing = array_diff_key( wp_scholar_default_settings(), $options );
		if ( ! empty( $missing ) ) {
			update_option( 'scholar_profile_settings', array_merge( $options, $missing ) );
			wp_scholar_log( 'Plugin settings updated with new options' );
		}
	}

	$scheduler = new WPScholar\Scheduler();
	$scheduler->activate();

	// Clear any stale error details on activation
	delete_option( 'scholar_profile_last_error_details' );
}

function wp_scholar_deactivate() {
	wp_scholar_log( 'Google Scholar Profile plugin deactivated' );

	$scheduler = new WPScholar\Scheduler();
	$scheduler->deactivate();

	wp_clear_scheduled_hook( 'scholar_profile_cleanup_errors' );
}

function wp_scholar_uninstall() {
	// Keep everything when the site owner chose to keep the data.
	if ( 'yes' === get_option( 'wp_scholar_keep_data' ) ) {
		return;
	}
	delete_option( 'wp_scholar_keep_data' );

	// Remove per-profile options for any additional profiles before the
	// default profile's ID (needed to find them) is deleted below.
	$settings           = get_option( 'scholar_profile_settings', array() );
	$default_profile_id = is_array( $settings ) ? ( $settings['profile_id'] ?? '' ) : '';
	foreach ( WPScholar\ProfileStore::get_ids( $default_profile_id ) as $profile_id ) {
		if ( $profile_id !== WPScholar\ProfileStore::normalize_id( $default_profile_id ) ) {
			WPScholar\ProfileStore::delete_all( $profile_id, $default_profile_id );
		}
	}

	$options = array(
		'scholar_profile_settings',
		'scholar_profile_data',
		'scholar_profile_last_update',
		'scholar_profile_last_manual_refresh',
		'scholar_profile_data_status',
		'scholar_profile_consecutive_failures',
		'scholar_profile_last_error_details',
		'scholar_profile_next_retry',
		'scholar_profile_profiles_index',
		'scholar_profile_log_level',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Remove all cached images from media library
	$attachments = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'meta_key'       => '_scholar_profile_id',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);

	foreach ( $attachments as $attachment_id ) {
		wp_delete_attachment( $attachment_id, true );
	}

	wp_clear_scheduled_hook( 'scholar_profile_update' );
	wp_clear_scheduled_hook( 'scholar_profile_cleanup_errors' );
}

/**
 * Whether a message at $level passes a minimum level of $min_level.
 * Unknown levels on either side fall back to 'info'.
 */
function wp_scholar_log_level_allows( string $level, string $min_level ): bool {
	$levels = array(
		'debug'   => 0,
		'info'    => 1,
		'warning' => 2,
		'error'   => 3,
	);

	$level_priority = $levels[ $level ] ?? $levels['info'];
	$min_priority   = $levels[ $min_level ] ?? $levels['info'];

	return $level_priority >= $min_priority;
}

/**
 * Log a message when WP_DEBUG_LOG is enabled.
 *
 * @param string|array $message Message to log (string or array/object)
 * @param string $level Log level: 'debug', 'info', 'warning', 'error'
 * @return void
 */
function wp_scholar_log( $message, $level = 'info' ) {
	// WP_DEBUG_LOG may be true or a log file path; both mean "logging on".
	if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
		return;
	}

	// Cache minimum logging level to avoid DB query on every call
	static $cached_min_level = null;
	if ( $cached_min_level === null ) {
		$cached_min_level = (string) get_option( 'scholar_profile_log_level', 'info' );
	}

	// If WP_DEBUG is true, log everything (debug level)
	$min_level = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? 'debug' : $cached_min_level;

	if ( ! wp_scholar_log_level_allows( (string) $level, $min_level ) ) {
		return;
	}

	error_log(
		sprintf(
			'[%s] [Google Scholar Profile] [%s] %s',
			current_time( 'Y-m-d H:i:s' ),
			strtoupper( (string) $level ),
			is_string( $message ) ? $message : print_r( $message, true )
		)
	);
}

/**
 * Admin notice for persistent update failures (shown to admins only).
 */
function wp_scholar_admin_notices() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$consecutive_failures = (int) get_option( 'scholar_profile_consecutive_failures', 0 );
	$options              = get_option( 'scholar_profile_settings' );

	if ( $consecutive_failures < WP_SCHOLAR_MAX_CONSECUTIVE_FAILURES || empty( $options['profile_id'] ) ) {
		return;
	}

	// Don't show on the plugin's own settings page (to avoid duplicate notices)
	$current_screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $current_screen || $current_screen->id === 'settings_page_scholar-profile-settings' ) {
		return;
	}

	$error_details = get_option( 'scholar_profile_last_error_details' );
	$error_type    = is_array( $error_details ) && isset( $error_details['type'] ) ? $error_details['type'] : 'unknown';

	$notice_message = sprintf(
	// translators: %d is the number of consecutive failures
		esc_html__( 'Google Scholar Profile: %d consecutive update failures detected. ', 'google-scholar-wp' ),
		$consecutive_failures
	);

	switch ( $error_type ) {
		case 'blocked_access':
			$notice_message .= esc_html__( 'Your server IP appears to be blocked by Google Scholar.', 'google-scholar-wp' );
			break;
		case 'profile_not_found':
			$notice_message .= esc_html__( 'The configured profile could not be found.', 'google-scholar-wp' );
			break;
		default:
			$notice_message .= esc_html__( 'Please check your configuration.', 'google-scholar-wp' );
			break;
	}

	$notice_message .= sprintf(
		' <a href="%s">%s</a>',
		esc_url( admin_url( 'options-general.php?page=scholar-profile-settings' ) ),
		esc_html__( 'View Settings', 'google-scholar-wp' )
	);

	echo '<div class="notice notice-warning"><p>' . wp_kses(
		$notice_message,
		array(
			'a' => array( 'href' => array() ),
		)
	) . '</p></div>';
}

/**
 * Weekly cleanup: drop retained error details once updates are healthy.
 */
function wp_scholar_cleanup_errors() {
	$error_details = get_option( 'scholar_profile_last_error_details' );
	// Options come back from the database as strings ("0"), so compare as int.
	$consecutive_failures = (int) get_option( 'scholar_profile_consecutive_failures', 0 );

	if ( $consecutive_failures === 0 && $error_details ) {
		delete_option( 'scholar_profile_last_error_details' );
		wp_scholar_log( 'Cleaned up old error details - no recent failures' );
	}
}

/**
 * Add Documentation/Support links to the plugin's row on the Plugins screen.
 */
function wp_scholar_plugin_row_meta( $links, $file ) {
	if ( plugin_basename( WP_SCHOLAR_PLUGIN_FILE ) !== $file ) {
		return $links;
	}

	$row_meta = array(
		'docs'    => sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( 'https://github.com/Open-WP-Club/wp-google-scholar' ),
			esc_html__( 'Documentation', 'google-scholar-wp' )
		),
		'support' => sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( 'https://github.com/Open-WP-Club/wp-google-scholar/issues' ),
			esc_html__( 'Support', 'google-scholar-wp' )
		),
	);

	return array_merge( $links, $row_meta );
}
