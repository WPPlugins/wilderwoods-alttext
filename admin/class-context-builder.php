<?php

/**
 * Compact Website Context Generator for AI Prompts.
 *
 * @package WP_AI_Alt_Generator
 */

if (! defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

if (! class_exists('WP_AI_Alt_Gen_Context_Builder')) {
  class WP_AI_Alt_Gen_Context_Builder
  {
    /**
     * Generates a token-optimized, high-density contextual summary of the website.
     *
     * @return string
     */
    public static function get_site_context()
    {
      $parts = array();

      // 1. Site Name & Tagline (Single line)
      $site_name = wp_strip_all_tags(get_bloginfo('name'));
      $tagline   = wp_strip_all_tags(get_bloginfo('description'));
      $default_taglines = array('just another wordpress site', 'just another wordpress site.');

      if (! empty($tagline) && in_array(strtolower(trim($tagline)), $default_taglines, true)) {
        $tagline = '';
      }

      if (! empty($site_name)) {
        $parts[] = 'Site: ' . $site_name . (! empty($tagline) ? ' | ' . $tagline : '');
      }

      // Determine Front Page ID
      $front_page_id = ('page' === get_option('show_on_front')) ? absint(get_option('page_on_front')) : 0;

      // 2. SEO Description OR Summary
      $seo_desc = self::get_homepage_seo_description($front_page_id);
      if (! empty($seo_desc)) {
        $parts[] = 'Topic: ' . self::truncate_words($seo_desc, 150);
      } else {
        $summary = self::get_homepage_summary($front_page_id);
        if (! empty($summary)) {
          $parts[] = 'Topic: ' . self::truncate_words($summary, 150);
        }
      }

      // 3. Primary Navigation Labels
      $nav_items = self::get_primary_nav_labels();
      if (! empty($nav_items)) {
        $nav_items = array_slice($nav_items, 0, 6);
        $parts[] = 'Nav: ' . implode(', ', $nav_items);
      }

      if (empty($parts)) {
        return '';
      }

      // Clean up all HTML entities (e.g., &#039; -> ')
      $raw_context = implode("\n", $parts);
      return html_entity_decode($raw_context, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Safely query popular SEO plugin meta descriptions.
     */
    private static function get_homepage_seo_description($front_page_id)
    {
      $meta_desc = '';

      // Yoast SEO
      if (defined('WPSEO_VERSION')) {
        if ($front_page_id > 0) {
          $meta_desc = get_post_meta($front_page_id, '_yoast_wpseo_metadesc', true);
        }
        if (empty($meta_desc)) {
          $wpseo_options = get_option('wpseo_titles');
          if (is_array($wpseo_options) && ! empty($wpseo_options['metadesc-home-wp'])) {
            $meta_desc = $wpseo_options['metadesc-home-wp'];
          }
        }
      }

      // Rank Math
      if (empty($meta_desc) && defined('RANK_MATH_VERSION')) {
        if ($front_page_id > 0) {
          $meta_desc = get_post_meta($front_page_id, 'rank_math_description', true);
        }
        if (empty($meta_desc)) {
          $rank_math_options = get_option('rank-math-options-titles');
          if (is_array($rank_math_options) && ! empty($rank_math_options['homepage_description'])) {
            $meta_desc = $rank_math_options['homepage_description'];
          }
        }
      }

      // All in One SEO
      if (empty($meta_desc) && defined('AIOSEO_VERSION')) {
        if ($front_page_id > 0) {
          $meta_desc = get_post_meta($front_page_id, '_aioseo_description', true);
        }
        if (empty($meta_desc)) {
          $aioseo_options = get_option('aioseo_options');
          if (is_string($aioseo_options)) {
            $aioseo_options = json_decode($aioseo_options, true);
          }
          if (is_array($aioseo_options) && ! empty($aioseo_options['searchAppearance']['global']['siteDescription'])) {
            $meta_desc = $aioseo_options['searchAppearance']['global']['siteDescription'];
          }
        }
      }

      // SEOPress
      if (empty($meta_desc) && defined('SEOPRESS_VERSION')) {
        if ($front_page_id > 0) {
          $meta_desc = get_post_meta($front_page_id, '_seopress_titles_desc', true);
        }
        if (empty($meta_desc)) {
          $seopress_titles = get_option('seopress_titles_option');
          if (is_array($seopress_titles) && ! empty($seopress_titles['titles_home_site_desc'])) {
            $meta_desc = $seopress_titles['titles_home_site_desc'];
          }
        }
      }

      return sanitize_text_field(wp_strip_all_tags($meta_desc));
    }

    /**
     * Clean and extract raw homepage content.
     */
    private static function get_homepage_summary($front_page_id)
    {
      if ($front_page_id <= 0) {
        return '';
      }

      $page = get_post($front_page_id);
      if (! $page || empty($page->post_content)) {
        return '';
      }

      $content = strip_shortcodes($page->post_content);
      $content = preg_replace('/<!--\s*m?_?\/?[a-z0-9-]+\s*.*?-->/i', '', $content);
      $content = wp_strip_all_tags($content);
      $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
      $content = preg_replace('/\s+/', ' ', $content);
      $content = trim($content);

      return sanitize_text_field($content);
    }

    /**
     * Extract labels from primary/main theme nav location or block navigation.
     */
    private static function get_primary_nav_labels()
    {
      $locations = get_nav_menu_locations();
      $menu      = null;

      if (isset($locations['primary'])) {
        $menu = wp_get_nav_menu_object($locations['primary']);
      } elseif (isset($locations['main'])) {
        $menu = wp_get_nav_menu_object($locations['main']);
      } elseif (isset($locations['header'])) {
        $menu = wp_get_nav_menu_object($locations['header']);
      } else {
        $all_menus = wp_get_nav_menus();
        if (! empty($all_menus)) {
          $menu = $all_menus[0];
        }
      }

      // Classic Menu Extraction
      if ($menu) {
        $items = wp_get_nav_menu_items($menu->term_id);
        if (! empty($items) && ! is_wp_error($items)) {
          $labels = array();
          foreach ($items as $item) {
            if (! empty($item->title)) {
              $label = sanitize_text_field(wp_strip_all_tags($item->title));
              if (! empty($label) && ! in_array($label, $labels, true)) {
                $labels[] = $label;
              }
            }
          }
          if (! empty($labels)) {
            return $labels;
          }
        }
      }

      // Fallback: Check for Block Navigations (Full Site Editing / Gutenberg)
      $block_navs = get_posts(array(
        'post_type'      => 'wp_navigation',
        'post_status'    => 'publish',
        'posts_per_page' => 1,
      ));

      if (! empty($block_navs)) {
        $content = $block_navs[0]->post_content;
        preg_match_all('/"label":"([^"]+)"/i', $content, $matches);
        if (! empty($matches[1])) {
          return array_unique(array_map('sanitize_text_field', $matches[1]));
        }
      }

      return array();
    }

    /**
     * Helper: Clean word-boundary truncation.
     */
    private static function truncate_words($text, $limit = 150)
    {
      if (mb_strlen($text) <= $limit) {
        return $text;
      }
      $text = mb_substr($text, 0, $limit);
      $last_space = mb_strrpos($text, ' ');
      if ($last_space !== false) {
        $text = mb_substr($text, 0, $last_space);
      }
      return $text . '...';
    }
  }
}
