<?php

namespace WPScholar;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

class Shortcode
{
  private $seo_handler;

  public function __construct()
  {
    add_shortcode('scholar_profile', array($this, 'render_profile'));
    $this->seo_handler = new SEO();
  }

  /**
   * The query-string param used for this profile's pagination. The default
   * profile keeps the plain 'scholar_page' param for backward compatibility;
   * additional profiles each get their own so multiple embedded tables on
   * one page don't collide.
   */
  protected function page_arg_for(string $profile_id, string $default_profile_id): string
  {
    return $profile_id === $default_profile_id ? 'scholar_page' : 'scholar_page_' . substr(md5($profile_id), 0, 8);
  }

  /**
   * Display toggles default to on when the option was never saved
   * (e.g. a site upgraded from a version that predates the setting).
   */
  private function is_shown($options, string $key): bool
  {
    return !empty(is_array($options) && array_key_exists($key, $options) ? $options[$key] : '1');
  }

  /**
   * The sort to apply: ?scholar_sort_by/&scholar_sort_order when valid,
   * otherwise the shortcode's sort_by/sort_order attributes.
   *
   * @return array{0: string, 1: string} [sort_by ('' for none), sort_order]
   */
  protected function resolve_sort(array $atts): array
  {
    $valid = array('title', 'year', 'citations');

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display preference, whitelisted below.
    $requested = isset($_GET['scholar_sort_by']) && is_string($_GET['scholar_sort_by']) ? $_GET['scholar_sort_by'] : '';
    if (in_array($requested, $valid, true)) {
      // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared against a fixed value only.
      $order = isset($_GET['scholar_sort_order']) && $_GET['scholar_sort_order'] === 'asc' ? 'asc' : 'desc';
      return array($requested, $order);
    }

    $sort_by = in_array($atts['sort_by'] ?? '', $valid, true) ? $atts['sort_by'] : '';
    $order = strtolower((string) ($atts['sort_order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
    return array($sort_by, $order);
  }

  public function render_profile($atts)
  {
    // Enqueue assets only on pages with this shortcode
    wp_enqueue_style(
      'scholar-profile-styles',
      WP_SCHOLAR_PLUGIN_URL . 'assets/css/style.css',
      array(),
      WP_SCHOLAR_VERSION
    );
    wp_enqueue_script(
      'scholar-profile-sorting',
      WP_SCHOLAR_PLUGIN_URL . 'assets/js/scholar-sorting.js',
      array(),
      WP_SCHOLAR_VERSION,
      true
    );

    // Parse shortcode attributes
    $atts = shortcode_atts(array(
      'profile_id' => '',
      'sort_by' => '',
      'sort_order' => 'desc',
      'per_page' => 20
    ), $atts, 'scholar_profile');

    $options = get_option('scholar_profile_settings', array());
    $options = is_array($options) ? $options : array();
    $default_profile_id = $options['profile_id'] ?? '';
    $profile_id = ProfileStore::normalize_id($atts['profile_id']);
    $profile_id = $profile_id !== '' ? $profile_id : $default_profile_id;

    if ($profile_id === '' || !ProfileStore::is_registered($profile_id, $default_profile_id)) {
      return $this->render_no_data_message(esc_html__('This Scholar profile is not configured on the site.', 'google-scholar-wp'));
    }

    $data = ProfileStore::get_data($profile_id, $default_profile_id);

    // Check data status and display appropriate messages
    $scheduler = new Scheduler();
    $data_status = $scheduler->get_data_status($profile_id);
    $is_data_stale = $scheduler->is_data_stale($profile_id);

    if (!$data) {
      // No data available at all - check for enhanced error details
      if ($data_status['status'] === 'error') {
        return $this->render_enhanced_error_message($data_status['message'], $profile_id, $default_profile_id);
      } else {
        return $this->render_no_data_message(esc_html__('This Scholar profile is configured but has not been fetched yet.', 'google-scholar-wp'));
      }
    }

    // Validate that the data is complete
    if (!$this->validate_display_data($data)) {
      return $this->render_enhanced_error_message(esc_html__('Profile data appears to be incomplete or corrupted.', 'google-scholar-wp'), $profile_id, $default_profile_id);
    }

    // Add SEO enhancements
    $this->seo_handler->add_profile_seo($data, $options);

    // Check if data is stale and should show a warning
    $show_stale_warning = $is_data_stale && ($data_status['status'] === 'stale' || $data_status['status'] === 'error');

    // Apply sorting: a visitor's choice from the table headers (carried in
    // the URL by scholar-sorting.js) overrides the shortcode's default.
    list($sort_by, $sort_order) = $this->resolve_sort($atts);
    if ($sort_by !== '' && !empty($data['publications'])) {
      $data['publications'] = $this->sort_publications($data['publications'], $sort_by, $sort_order);
    }

    // Get current page from URL parameter
    $page_arg = $this->page_arg_for($profile_id, $default_profile_id);
    $current_page = isset($_GET[$page_arg]) ? max(1, intval(sanitize_text_field($_GET[$page_arg]))) : 1;
    $per_page = max(1, min(100, intval($atts['per_page']))); // Limit between 1-100

    // Calculate pagination
    $total_publications = count($data['publications']);
    $total_pages = max(1, (int) ceil($total_publications / $per_page));
    $current_page = min($current_page, $total_pages); // Ensure current page doesn't exceed total

    // Slice publications for current page
    $offset = ($current_page - 1) * $per_page;
    $paged_publications = array_slice($data['publications'], $offset, $per_page);

    // Store pagination info for JavaScript. page_arg tells the sorting
    // script which query param belongs to this table, so it only clears
    // its own pagination state and leaves other embedded profiles alone.
    $pagination_data = array(
      'current_page' => $current_page,
      'total_pages' => $total_pages,
      'per_page' => $per_page,
      'total_publications' => $total_publications,
      'page_arg' => $page_arg
    );

    ob_start();

    // Show stale data warning if needed
    if ($show_stale_warning) {
      $this->render_stale_data_warning($data_status, $profile_id, $default_profile_id);
    }

    // Main wrapper with pagination data
    echo '<div class="scholar-profile" data-pagination="' . esc_attr(wp_json_encode($pagination_data)) . '">';

    // Main content section
    echo '<div class="scholar-main">';
    $this->render_header($data, $options);
    $this->render_publications($data, $options, $paged_publications, $current_page, $total_pages, $per_page, $profile_id, $default_profile_id);
    echo '</div>'; // Close main section

    // Sidebar
    echo '<div class="scholar-sidebar">';
    $this->render_metrics($data);
    $this->render_coauthors($data, $options);
    echo '</div>'; // Close sidebar

    echo '</div>'; // Close profile wrapper

    // Add structured data
    $this->seo_handler->add_structured_data($data, $paged_publications);

    return ob_get_clean();
  }

  /**
   * Render enhanced error message with detailed information when available
   */
  protected function render_enhanced_error_message($message = '', $profile_id = '', $default_profile_id = '')
  {
    // Get detailed error information if available
    $error_details = ProfileStore::get_meta($profile_id, 'last_error_details', null, $default_profile_id);

    $default_message = esc_html__('Unable to display profile data. Please contact the site administrator.', 'google-scholar-wp');
    $display_message = !empty($message) ? $message : $default_message;

    // Check if we have enhanced error details for better user guidance
    if ($error_details && isset($error_details['type'])) {
      $enhanced_message = $this->format_frontend_error_message($error_details);
      if ($enhanced_message) {
        $display_message = $enhanced_message;
      }
    }

    return sprintf(
      '<div class="scholar-error-message">
        <p class="scholar-error">
          <span class="scholar-error-icon">⚠️</span>
          %s
        </p>
      </div>',
      wp_kses($display_message, array(
        'strong' => array(),
        'em' => array(),
        'br' => array()
      ))
    );
  }

  /**
   * Format error message for frontend display (less technical than admin)
   */
  private function format_frontend_error_message($error_details)
  {
    if (!isset($error_details['user_message'])) {
      return null;
    }

    $message = '<strong>' . esc_html($error_details['user_message']) . '</strong>';

    // Add user-friendly suggestions based on error type
    switch ($error_details['type']) {
      case 'blocked_access':
        $message .= '<br><br>' . esc_html__('This is usually temporary. The profile should be accessible again within a few hours.', 'google-scholar-wp');
        break;

      case 'profile_not_found':
        $message .= '<br><br>' . esc_html__('Please verify the profile ID is correct and the profile is publicly accessible.', 'google-scholar-wp');
        break;

      case 'profile_private':
        $message .= '<br><br>' . esc_html__('The profile owner needs to make their Google Scholar profile public for it to be displayed.', 'google-scholar-wp');
        break;

      case 'rate_limited':
        $message .= '<br><br>' . esc_html__('This is temporary - the profile should be available again soon.', 'google-scholar-wp');
        break;

      case 'service_unavailable':
        $message .= '<br><br>' . esc_html__('Google Scholar is temporarily unavailable. Please try refreshing the page in a few minutes.', 'google-scholar-wp');
        break;
    }

    return $message;
  }

  /**
   * Render message when no data is available
   */
  protected function render_no_data_message($message = '')
  {
    $message = $message ?: esc_html__('Google Scholar profile data is not yet available. Please check back later.', 'google-scholar-wp');
    return '<div class="scholar-no-data-message">
      <p class="scholar-info">
        <span class="scholar-info-icon">📚</span>
        ' . esc_html($message) . '
      </p>
    </div>';
  }

  /**
   * Render warning for stale data
   */
  protected function render_stale_data_warning($data_status, $profile_id = '', $default_profile_id = '')
  {
    $last_update = ProfileStore::get_meta($profile_id, 'last_update', 0, $default_profile_id);
    $age_text = '';

    if ($last_update) {
      $age_days = ceil((time() - $last_update) / DAY_IN_SECONDS);
      if ($age_days == 1) {
        $age_text = esc_html__('1 day ago', 'google-scholar-wp');
      } elseif ($age_days < 30) {
        // translators: %d is the number of days
        $age_text = sprintf(esc_html__('%d days ago', 'google-scholar-wp'), $age_days);
      } elseif ($age_days < 365) {
        // translators: %d is the number of months
        $age_text = sprintf(esc_html__('%d months ago', 'google-scholar-wp'), ceil($age_days / 30));
      } else {
        // translators: %d is the number of years
        $age_text = sprintf(esc_html__('%d years ago', 'google-scholar-wp'), ceil($age_days / 365));
      }
    }

    echo '<div class="scholar-stale-warning">
      <p class="scholar-warning">
        <span class="scholar-warning-icon">⚠️</span>
        <strong>' . esc_html__('Data Update Notice:', 'google-scholar-wp') . '</strong> ';

    if ($data_status['status'] === 'stale') {
      echo esc_html__('This profile data may be outdated', 'google-scholar-wp');
      if ($age_text) {
        // translators: %s is when the data was last updated (e.g., "3 days ago")
        echo ' (' . sprintf(esc_html__('last updated %s', 'google-scholar-wp'), esc_html($age_text)) . ')';
      }
      echo '. ' . esc_html__('Automatic updates are currently experiencing issues.', 'google-scholar-wp');
    } elseif ($data_status['status'] === 'error') {
      echo esc_html__('Unable to update this profile data.', 'google-scholar-wp');
      if ($age_text) {
        // translators: %s is when the data is from (e.g., "3 days ago")
        echo ' ' . sprintf(esc_html__('Showing data from %s.', 'google-scholar-wp'), esc_html($age_text));
      }
    }

    echo '</p></div>';
  }

  /**
   * Validate that display data is reasonable
   */
  protected function validate_display_data($data)
  {
    if (!is_array($data)) {
      return false;
    }

    // Check for essential fields
    if (empty($data['name'])) {
      return false;
    }

    // Publications should be an array (even if empty)
    if (!isset($data['publications']) || !is_array($data['publications'])) {
      return false;
    }

    // Citations should be an array
    if (!isset($data['citations']) || !is_array($data['citations'])) {
      return false;
    }

    return true;
  }

  protected function render_header($data, $options)
  {
    if (!$this->is_shown($options, 'show_info')) {
      return;
    }

    echo '<div class="scholar-card scholar-profile-info">
            <div class="scholar-card-content">
                <div class="scholar-profile-header">';

    // Avatar with fallback handling
    if ($this->is_shown($options, 'show_avatar') && !empty($data['avatar'])) {
      // Verify avatar URL is still valid
      $avatar_url = $data['avatar'];
      echo '<div class="scholar-avatar">
                    <img src="' . esc_url($avatar_url) . '" 
                         alt="' . esc_attr($data['name']) . ' profile photo"
                         onerror="this.style.display=\'none\'">
                  </div>';
    }

    // Basic info with name moved here
    echo '<div class="scholar-profile-details">
                <h2 class="scholar-profile-name">' . esc_html($data['name']) . '</h2>';

    if (!empty($data['affiliation'])) {
      echo '<div class="scholar-affiliation">' . esc_html($data['affiliation']) . '</div>';
    }

    // Research interests with links
    if (!empty($data['interests'])) {
      echo '<div class="scholar-profile-interests">
                  <h3>' . esc_html__('Research Interests', 'google-scholar-wp') . '</h3>
                  <div class="scholar-fields">';
      foreach ($data['interests'] as $interest) {
        if (is_array($interest) && !empty($interest['url'])) {
          echo '<a href="' . esc_url($interest['url']) . '" class="scholar-field" target="_blank" rel="noopener noreferrer">' . esc_html($interest['text'] ?? '') . '</a>';
        } else {
          // Fallback for old data format
          echo '<span class="scholar-field">' . esc_html(is_array($interest) ? ($interest['text'] ?? '') : $interest) . '</span>';
        }
      }
      echo '</div></div>';
    }

    echo '</div></div></div></div>';
  }

  protected function render_publications($data, $options, $paged_publications, $current_page, $total_pages, $per_page, $profile_id = '', $default_profile_id = '')
  {
    if (!$this->is_shown($options, 'show_publications')) {
      return;
    }

    // Handle case where publications might be empty
    if (empty($data['publications'])) {
      echo '<div class="scholar-card scholar-publications">
              <div class="scholar-card-header">
                  <h2 class="scholar-card-title">' . esc_html__('Publications', 'google-scholar-wp') . '</h2>
              </div>
              <div class="scholar-card-content">
                  <p class="scholar-no-publications">' . esc_html__('No publications found.', 'google-scholar-wp') . '</p>
              </div>
            </div>';
      return;
    }

    $total_publications = count($data['publications']);
    $start_index = ($current_page - 1) * $per_page + 1;
    $end_index = min($current_page * $per_page, $total_publications);

    echo '<div class="scholar-card scholar-publications">
            <div class="scholar-card-header">
                <h2 class="scholar-card-title">' . esc_html__('Publications', 'google-scholar-wp') . '</h2>';

    // Show publication count and pagination info
    if ($total_pages > 1) {
      echo '<div class="scholar-card-info">' .
        sprintf(
          // translators: %1$d is start index, %2$d is end index, %3$d is total publications
          esc_html__('Showing %1$d-%2$d of %3$d publications', 'google-scholar-wp'),
          (int) $start_index,
          (int) $end_index,
          (int) $total_publications
        ) . '</div>';
    } else {
      echo '<div class="scholar-card-info">' .
        sprintf(
          // translators: %d is the number of publications
          esc_html(_n('%d publication', '%d publications', $total_publications, 'google-scholar-wp')),
          (int) $total_publications
        ) . '</div>';
    }

    echo '</div>
            <div class="scholar-card-content">';

    echo '<table class="scholar-publications-table" data-sortable="true">
                <thead>
                    <tr>
                        <th class="publication-title sortable" data-sort="title" tabindex="0" role="button" aria-label="' . esc_attr__('Sort by title', 'google-scholar-wp') . '">
                            <span class="sort-label">' . esc_html__('Title', 'google-scholar-wp') . '</span>
                            <span class="sort-arrow" aria-hidden="true"></span>
                        </th>
                        <th class="publication-year sortable" data-sort="year" tabindex="0" role="button" aria-label="' . esc_attr__('Sort by year', 'google-scholar-wp') . '">
                            <span class="sort-label">' . esc_html__('Year', 'google-scholar-wp') . '</span>
                            <span class="sort-arrow" aria-hidden="true"></span>
                        </th>
                        <th class="publication-citations sortable" data-sort="citations" tabindex="0" role="button" aria-label="' . esc_attr__('Sort by citations', 'google-scholar-wp') . '">
                            <span class="sort-label">' . esc_html__('Cited by', 'google-scholar-wp') . '</span>
                            <span class="sort-arrow" aria-hidden="true"></span>
                        </th>
                    </tr>
                </thead>
                <tbody class="publications-tbody">';

    foreach ($paged_publications as $pub) {
      $pub = array_merge(array(
        'title' => '',
        'google_scholar_url' => '',
        'year' => '',
        'citations' => 0,
        'citations_url' => ''
      ), is_array($pub) ? $pub : array());
      $citations = (int) $pub['citations'];

      echo '<tr>
                <td class="publication-info">
                    <a href="' . esc_url($pub['google_scholar_url']) . '" 
                       class="scholar-publication-title" 
                       target="_blank" rel="noopener noreferrer">'
        . esc_html($pub['title']) . '</a>';

      if (!empty($pub['authors'])) {
        echo '<div class="scholar-publication-authors">' . esc_html($pub['authors']) . '</div>';
      }

      if (!empty($pub['venue'])) {
        echo '<div class="scholar-publication-venue">' . esc_html($pub['venue']) . '</div>';
      }

      echo '</td>
                <td class="publication-year" data-year="' . esc_attr($pub['year']) . '">'
        . esc_html($pub['year']) . '</td>
                <td class="publication-citations" data-citations="' . esc_attr($citations) . '">';

      if ($citations > 0 && !empty($pub['citations_url'])) {
        echo '<a href="' . esc_url($pub['citations_url']) . '" 
                     target="_blank" rel="noopener noreferrer">'
          . esc_html(number_format_i18n($citations)) . '</a>';
      } else {
        echo (int) $citations;
      }

      echo '</td></tr>';
    }

    echo '</tbody></table>';

    // Render pagination if needed
    if ($total_pages > 1) {
      $this->render_pagination($current_page, $total_pages, $profile_id, $default_profile_id);
    }

    echo '</div></div>';
  }

  protected function render_pagination($current_page, $total_pages, $profile_id = '', $default_profile_id = '')
  {
    // Use WordPress helpers to build URLs — avoids manipulating $_SERVER['REQUEST_URI'] directly
    $page_arg = $this->page_arg_for($profile_id, $default_profile_id);
    $base_url = remove_query_arg($page_arg);

    echo '<nav class="scholar-pagination" role="navigation" aria-label="' . esc_attr__('Publications pagination', 'google-scholar-wp') . '">
            <div class="scholar-pagination-wrapper">';

    // Previous button
    if ($current_page > 1) {
      $prev_url = add_query_arg($page_arg, $current_page - 1, $base_url);
      echo '<a href="' . esc_url($prev_url) . '" class="scholar-pagination-btn scholar-pagination-prev" aria-label="' . esc_attr__('Previous page', 'google-scholar-wp') . '">
                <span aria-hidden="true">‹</span>
                <span class="scholar-pagination-text">' . esc_html__('Previous', 'google-scholar-wp') . '</span>
            </a>';
    } else {
      echo '<span class="scholar-pagination-btn scholar-pagination-prev disabled" aria-hidden="true">
                <span aria-hidden="true">‹</span>
                <span class="scholar-pagination-text">' . esc_html__('Previous', 'google-scholar-wp') . '</span>
            </span>';
    }

    // Page numbers
    echo '<div class="scholar-pagination-numbers">';

    $start_page = max(1, $current_page - 2);
    $end_page = min($total_pages, $current_page + 2);

    // First page + ellipsis if needed
    if ($start_page > 1) {
      $first_url = add_query_arg($page_arg, 1, $base_url);
      echo '<a href="' . esc_url($first_url) . '" class="scholar-pagination-number" aria-label="' . esc_attr__('Go to page 1', 'google-scholar-wp') . '">1</a>';

      if ($start_page > 2) {
        echo '<span class="scholar-pagination-ellipsis" aria-hidden="true">…</span>';
      }
    }

    // Page numbers around current page
    for ($page = $start_page; $page <= $end_page; $page++) {
      if ($page == $current_page) {
        // translators: %d is the page number
        echo '<span class="scholar-pagination-number current" aria-current="page" aria-label="' . sprintf(esc_attr__('Page %d, current page', 'google-scholar-wp'), (int) $page) . '">' . (int) $page . '</span>';
      } else {
        $page_url = add_query_arg($page_arg, $page, $base_url);
        // translators: %d is the page number
        echo '<a href="' . esc_url($page_url) . '" class="scholar-pagination-number" aria-label="' . sprintf(esc_attr__('Go to page %d', 'google-scholar-wp'), (int) $page) . '">' . (int) $page . '</a>';
      }
    }

    // Last page + ellipsis if needed
    if ($end_page < $total_pages) {
      if ($end_page < $total_pages - 1) {
        echo '<span class="scholar-pagination-ellipsis" aria-hidden="true">…</span>';
      }

      $last_url = add_query_arg($page_arg, $total_pages, $base_url);
      // translators: %d is the last page number
      echo '<a href="' . esc_url($last_url) . '" class="scholar-pagination-number" aria-label="' . sprintf(esc_attr__('Go to page %d', 'google-scholar-wp'), (int) $total_pages) . '">' . (int) $total_pages . '</a>';
    }

    echo '</div>';

    // Next button
    if ($current_page < $total_pages) {
      $next_url = add_query_arg($page_arg, $current_page + 1, $base_url);
      echo '<a href="' . esc_url($next_url) . '" class="scholar-pagination-btn scholar-pagination-next" aria-label="' . esc_attr__('Next page', 'google-scholar-wp') . '">
                <span class="scholar-pagination-text">' . esc_html__('Next', 'google-scholar-wp') . '</span>
                <span aria-hidden="true">›</span>
            </a>';
    } else {
      echo '<span class="scholar-pagination-btn scholar-pagination-next disabled" aria-hidden="true">
                <span class="scholar-pagination-text">' . esc_html__('Next', 'google-scholar-wp') . '</span>
                <span aria-hidden="true">›</span>
            </span>';
    }

    echo '</div></nav>';
  }

  protected function render_metrics($data)
  {
    // Check if citations data exists and has meaningful values
    if (empty($data['citations']) || !is_array($data['citations'])) {
      return;
    }

    $metrics = array();
    foreach (array('total', 'h_index', 'i10_index', 'since_2019', 'h_index_2019', 'i10_index_2019') as $key) {
      $metrics[$key] = (int) ($data['citations'][$key] ?? 0);
    }

    // Nothing worth showing for a profile without any citations yet.
    if (array_sum($metrics) === 0) {
      return;
    }

    echo '<div class="scholar-card scholar-metrics">
            <div class="scholar-card-header">
                <h2 class="scholar-card-title">' . esc_html__('Citations', 'google-scholar-wp') . '</h2>
            </div>
            <div class="scholar-card-content">
                <table class="scholar-metrics-table">
                    <thead>
                        <tr>
                            <th></th>
                            <th>' . esc_html__('All', 'google-scholar-wp') . '</th>
                            <th>' . esc_html__('Since 2019', 'google-scholar-wp') . '</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>' . esc_html__('Citations', 'google-scholar-wp') . '</td>
                            <td>' . esc_html(number_format_i18n($metrics['total'])) . '</td>
                            <td>' . esc_html(number_format_i18n($metrics['since_2019'])) . '</td>
                        </tr>
                        <tr>
                            <td>h-index</td>
                            <td>' . esc_html($metrics['h_index']) . '</td>
                            <td>' . esc_html($metrics['h_index_2019']) . '</td>
                        </tr>
                        <tr>
                            <td>i10-index</td>
                            <td>' . esc_html($metrics['i10_index']) . '</td>
                            <td>' . esc_html($metrics['i10_index_2019']) . '</td>
                        </tr>
                    </tbody>
                </table>
            </div>
          </div>';
  }

  protected function render_coauthors($data, $options)
  {
    if (!$this->is_shown($options, 'show_coauthors') || empty($data['coauthors'])) {
      return;
    }

    $coauthor_count = count($data['coauthors']);

    // translators: %d is the number of co-authors
    $coauthor_text = sprintf(_n('%d co-author', '%d co-authors', $coauthor_count, 'google-scholar-wp'), $coauthor_count);

    echo '<div class="scholar-card scholar-coauthors">
            <div class="scholar-card-header">
                <h2 class="scholar-card-title">' . esc_html__('Co-authors', 'google-scholar-wp') . '</h2>
                <div class="scholar-card-info">' . esc_html($coauthor_text) . '</div>
            </div>
            <div class="scholar-card-content">
                <div class="scholar-coauthor-list">';

    foreach ($data['coauthors'] as $coauthor) {
      echo '<div class="scholar-coauthor">
                    <div class="scholar-coauthor-header">';

      // Avatar with fallback handling
      if (!empty($coauthor['avatar'])) {
        echo '<img src="' . esc_url($coauthor['avatar']) . '" 
                       alt="' . esc_attr($coauthor['name']) . '" 
                       class="scholar-coauthor-avatar"
                       onerror="this.style.display=\'none\'">';
      }

      echo '<div class="scholar-coauthor-main">
                        <a href="' . esc_url($coauthor['profile_url']) . '" 
                           class="scholar-coauthor-name"
                           target="_blank" rel="noopener noreferrer">'
        . esc_html($coauthor['name']) . '</a>';

      if (!empty($coauthor['title'])) {
        echo '<div class="scholar-coauthor-affiliation">'
          . esc_html($coauthor['title']) . '</div>';
      }

      echo '</div></div></div>';
    }

    echo '</div></div></div>';
  }

  /**
   * Sort publications by specified field and order
   * Matches Google Scholar behavior with secondary sorting:
   * - Sort by year → secondary sort by citations
   * - Sort by citations → secondary sort by year
   */
  protected function sort_publications($publications, $sort_by, $sort_order = 'desc')
  {
    if (empty($publications) || !is_array($publications)) {
      return $publications;
    }

    $valid_sorts = array('title', 'year', 'citations');
    if (!in_array($sort_by, $valid_sorts)) {
      return $publications;
    }

    $sort_order = strtolower($sort_order) === 'asc' ? 'asc' : 'desc';

    usort($publications, function ($a, $b) use ($sort_by, $sort_order) {
      // Primary sort field
      $value_a = $a[$sort_by] ?? '';
      $value_b = $b[$sort_by] ?? '';

      switch ($sort_by) {
        case 'year':
        case 'citations':
          $value_a = intval($value_a);
          $value_b = intval($value_b);
          break;
        case 'title':
          // strtolower() only folds ASCII, so mixed-case Cyrillic (or any
          // non-Latin) titles would sort uppercase before lowercase.
          $value_a = function_exists('mb_strtolower') ? mb_strtolower(trim((string) $value_a), 'UTF-8') : strtolower(trim((string) $value_a));
          $value_b = function_exists('mb_strtolower') ? mb_strtolower(trim((string) $value_b), 'UTF-8') : strtolower(trim((string) $value_b));
          break;
      }

      // Compare primary field
      $comparison = 0;
      if ($value_a != $value_b) {
        if ($sort_order === 'asc') {
          $comparison = ($value_a < $value_b) ? -1 : 1;
        } else {
          $comparison = ($value_a > $value_b) ? -1 : 1;
        }
      }

      // If primary fields are equal, apply secondary sort (matching Google Scholar)
      if ($comparison === 0) {
        if ($sort_by === 'year') {
          // When sorting by year, secondary sort by citations (descending)
          $citations_a = intval($a['citations'] ?? 0);
          $citations_b = intval($b['citations'] ?? 0);
          $comparison = $citations_b - $citations_a; // Always descending for citations
        } elseif ($sort_by === 'citations') {
          // When sorting by citations, secondary sort by year (descending)
          $year_a = intval($a['year'] ?? 0);
          $year_b = intval($b['year'] ?? 0);
          $comparison = $year_b - $year_a; // Always descending for year
        }
      }

      return $comparison;
    });

    return $publications;
  }
}
