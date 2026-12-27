<?php

namespace WPScholar;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

class SEO
{
  private const JSON_LD_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

  private array $output_hashes = array();
  private array $structured_data_hashes = array();

  public function __construct()
  {
    // Register early so tags land in <head>, before the shortcode runs during the_content.
    add_action('wp_head', array($this, 'maybe_output_scholar_tags'), 5);
  }

  /**
   * Output academic citation meta tags in <head> for pages that contain the shortcode.
   */
  public function maybe_output_scholar_tags(): void
  {
    global $post;
    if (!$post || !has_shortcode($post->post_content, 'scholar_profile')) {
      return;
    }
    $options = get_option('scholar_profile_settings', array());
    $default_id = $options['profile_id'] ?? '';
    $shortcodes = get_shortcode_regex(array('scholar_profile'));
    if (!preg_match_all('/' . $shortcodes . '/s', $post->post_content, $matches)) {
      return;
    }

    $seen = array();
    foreach ($matches[3] as $attrs) {
      $atts = shortcode_parse_atts($attrs);
      $profile_id = ProfileStore::normalize_id($atts['profile_id'] ?? $default_id);
      if (isset($seen[$profile_id]) || !ProfileStore::is_registered($profile_id, $default_id)) {
        continue;
      }
      $data = ProfileStore::get_data($profile_id, $default_id);
      if (!empty($data) && is_array($data)) {
        $this->output_scholar_tags($data);
        $seen[$profile_id] = true;
      }
    }
  }

  /**
   * Add SEO enhancements for scholar profile (called from shortcode).
   * Meta tags are already handled via wp_head; this is kept for any future
   * per-render SEO work.
   */
  public function add_profile_seo($data, $options)
  {
    if (empty($data) || !is_array($data)) {
      return;
    }
  }

  /**
   * Output only Scholar-specific SEO tags
   */
  public function output_scholar_tags($data)
  {
    if (empty($data)) {
      return;
    }

    // Same profile data can reach this method more than once per request
    // (e.g. the same shortcode appearing twice); skip re-emitting identical tags.
    $hash = md5(serialize($data));
    if (isset($this->output_hashes[$hash])) {
      return;
    }
    $this->output_hashes[$hash] = true;

    echo "\n<!-- Scholar Profile Academic Tags -->\n";

    // Academic-specific meta tags that SEO plugins don't handle
    if (!empty($data['name'])) {
      echo '<meta name="citation_author" content="' . esc_attr($data['name']) . '">' . "\n";
    }

    if (!empty($data['affiliation'])) {
      echo '<meta name="citation_author_institution" content="' . esc_attr($data['affiliation']) . '">' . "\n";
    }

    // Research interests as academic keywords
    if (!empty($data['interests']) && is_array($data['interests'])) {
      $keywords = array_filter(array_map(function ($interest) {
        return is_array($interest) ? ($interest['text'] ?? '') : $interest;
      }, $data['interests']));

      if (!empty($keywords)) {
        echo '<meta name="citation_keywords" content="' . esc_attr(implode('; ', $keywords)) . '">' . "\n";
      }
    }

    // Citation metrics
    if (!empty($data['citations']['total'])) {
      echo '<meta name="citation_total" content="' . esc_attr($data['citations']['total']) . '">' . "\n";
      echo '<meta name="citation_h_index" content="' . esc_attr($data['citations']['h_index'] ?? 0) . '">' . "\n";
    }

    // Profile-specific Open Graph properties (academic focus)
    if (!empty($data['name']) && !empty($data['affiliation'])) {
      echo '<meta property="profile:username" content="' . esc_attr(sanitize_title($data['name'])) . '">' . "\n";
    }
  }

  /**
   * Add JSON-LD structured data
   */
  public function add_structured_data($data, $publications = array())
  {
    if (empty($data) || !is_array($data)) {
      return;
    }

    // The same profile embedded twice on a page gets one Person schema.
    $hash = md5(serialize(array($data['name'] ?? '', $data['affiliation'] ?? '')));
    if (isset($this->structured_data_hashes[$hash])) {
      return;
    }
    $this->structured_data_hashes[$hash] = true;

    // Add to footer to avoid conflicts
    add_action('wp_footer', function () use ($data, $publications) {
      $this->output_structured_data($data, $publications);
    });
  }

  /**
   * Output JSON-LD structured data
   */
  private function output_structured_data($data, $publications)
  {
    echo "\n<!-- Scholar Profile Structured Data -->\n";

    // Person schema with academic focus
    $person_schema = array(
      '@context' => 'https://schema.org',
      '@type' => 'Person',
      'name' => $data['name'] ?? '',
      'jobTitle' => 'Researcher'
    );

    if (!empty($data['affiliation'])) {
      $person_schema['affiliation'] = array(
        '@type' => 'Organization',
        'name' => $data['affiliation']
      );
    }

    if (!empty($data['avatar'])) {
      $person_schema['image'] = $data['avatar'];
    }

    if (!empty($data['interests'])) {
      $keywords = array_filter(array_map(function ($interest) {
        return is_array($interest) ? ($interest['text'] ?? '') : $interest;
      }, $data['interests']));
      $person_schema['knowsAbout'] = array_values(array_slice($keywords, 0, 5));
    }

    // Add citation metrics as achievements
    if (!empty($data['citations']['total'])) {
      $person_schema['award'] = sprintf(
        '%s citations, h-index: %s',
        number_format((int) $data['citations']['total']),
        $data['citations']['h_index'] ?? 0
      );
    }

    echo '<script type="application/ld+json">' . "\n";
    // Scraped profile text ends up inside an inline <script> tag. Slashes stay
    // escaped and <, >, &, ' and " are emitted as \u escapes so neither
    // "</script>" nor "<!--" in that text can break out of the tag.
    echo wp_json_encode($person_schema, self::JSON_LD_FLAGS);
    echo "\n" . '</script>' . "\n";

    // Publications as ItemList (simplified)
    if (!empty($publications) && count($publications) > 0) {
      $itemlist_schema = array(
        '@context' => 'https://schema.org',
        '@type' => 'ItemList',
        'name' => 'Publications',
        'numberOfItems' => count($publications),
        'description' => sprintf('%s academic publications', count($publications))
      );

      echo '<script type="application/ld+json">' . "\n";
      echo wp_json_encode($itemlist_schema, self::JSON_LD_FLAGS);
      echo "\n" . '</script>' . "\n";
    }
  }
}
