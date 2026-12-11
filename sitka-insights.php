<?php

/**
 * Plugin Name: Sitka Insights
 * Description: Integrate your WordPress site with the Sitka Insights platform
 * Plugin URI: https://www.sitkainsights.com
 * Author: SiteCrafting, Inc. <hello@sitecrafting.com>
 * Author URI: https://www.sitecrafting.com/
 * Version: 3.1.1
 * Requires PHP: >=7.1
 */

// no script kiddiez
if (!defined('ABSPATH')) {
  return;
}

// Require the composer autoloader, making educated guesses as to where it is.
// If it exists, honor the project-wide autoloader first, but do not treat it
// as mutually exclusive from the plugin's autoloader, since you can't assume
// the project pulls in the Sitka Insights plugin as a dependency.
if (file_exists(ABSPATH . 'vendor/autoload.php')) {
  require_once ABSPATH . 'vendor/autoload.php';
}
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
  require_once __DIR__ . '/vendor/autoload.php';
}

require_once __DIR__ . '/wp-api.php';

use GearLab\Api\Client;
use Sitka\Plugin\AdminPage;
use Sitka\Plugin\Rest\SitkaRestController;

use Swagger\Client\ApiException;


define('SITKA_PLUGIN_WEB_PATH', plugin_dir_url(__FILE__));
define('SITKA_PLUGIN_JS_ROOT', SITKA_PLUGIN_WEB_PATH . 'js');
define('SITKA_PLUGIN_VIEW_PATH', __DIR__ . '/views');

define('SITKA_OVERRIDE_METHOD_SHORTCODE', 'shortcode');

function sitka_default_client() : Client {
  // avoid instantiating the same object twice
  static $client;

  // instantiate a Client instance if we don't have one already
  return $client ?: new Client([
    'key'        => get_option('sitka_api_key'),
    'collection' => get_option('sitka_collection_id'),
    'baseUri'    => apply_filters('sitka/api/base_uri', ''),
  ]);
}

/*
 * Add the main hook for getting an API client instance
 */
add_filter('sitka/api/client', 'sitka_default_client');

add_filter('sitka/api/base_uri', function() {
  $env  = get_option('sitka_environment');

  $uris = [
    'production' => 'https://api.sitkainsights.com',
    'staging'    => 'https://stg-api.sitkainsights.com',
  ];
  // $env = 'staging';

  $uri  = $uris[$env] ?? $uris['production'];

  return $uri;
});

add_filter('sitka/feedback/embed_uri', function() {
  $env  = get_option('sitka_environment');
  $uris = [
    'production' => 'https://dashboard.sitkainsights.com/feedback/embed',
    'staging'    => 'https://stg-dashboard.sitkainsights.com/feedback/embed',
  ];
  // $env = 'staging';
  $uri  = $uris[$env] ?? $uris['production'];

  return $uri;
});

add_filter('sitka/dashboard_uri', function() {

  $env  = get_option('sitka_environment');
  $uris = [
    'production'  => 'https://dashboard.sitkainsights.com',
    'staging'     => 'https://stg-dashboard.sitkainsights.com',
  ];
  // $env = 'staging';
  $uri  = $uris[$env] ?? $uris['production'];

  return $uri;
});


/*
 * Add WP Admin pages (just the one page, actually 🐦)
 */
add_action('admin_menu', function() {
  // Create an admin page responsible for managing the main
  // Sitka Insights credentials
  $page = AdminPage::add_options_page([
    'option_keys' => [
      'sitka_api_key',
      'sitka_site_id',
      'sitka_collection_id',
      'sitka_environment',
      'sitka_search_enabled',
      'sitka_search_redirect',
      'sitka_search_instead_enabled',
      'sitka_search_curated_results_enabled',
      'sitka_mitigation_type',
      'sitka_mitigation_site_key',
      'sitka_mitigation_secret_key',
      'sitka_mitigation_project_id',
      'sitka_debug_mode',
      'sitka_search_ai_results_enabled',
      'sitka_ai_results_heading',
      'sitka_search_ai_results_gen_text_enabled',
    ],
  ]);
  // Process any user updates - only if we're on the sitka-insights settings page
  if ($_POST && isset($_GET['page']) && $_GET['page'] === 'sitka-insights') {
    $page->save_settings($_POST);
    // Redirect to prevent form resubmission
    wp_safe_redirect(add_query_arg('page', 'sitka-insights', admin_url('options-general.php')));
    exit;
  }
  // Render the page
  $page->init()->add_meta_boxes();
});

add_action('admin_enqueue_scripts', function() {
  wp_enqueue_style(
    'sitka-insights-admin-styles',
    SITKA_PLUGIN_WEB_PATH . 'css/sitka-insights-admin.css'
  );
});

/*
 * Add REST Routes
 */
add_action('rest_api_init', function() {
  $controller = new SitkaRestController();
  $controller->register_routes();
});

/*
 * Add JS for autocomplete suggestions.
 */
add_action('wp_enqueue_scripts', function() {
  $enqueue = apply_filters('sitka/search/enqueue_js', !is_admin());
  if ($enqueue) {
    Sitka\enqueue_scripts();
  }

  /*
   * Add invisible spam mitigation to every search form on the site.
   */
  if (!is_admin()) {
    Sitka\enqueue_spam_mitigation();
  }
});

if (class_exists(WP_CLI::class)) {
  $command = new Sitka\WpCli\SitkaCommand();
  WP_CLI::add_command('sitka', $command);
}


/*
 * Add support for the Search UI shortcode.
 */

add_filter('sitka/render', function($tpl, $data = []) {
  $path = get_template_directory() . '/sitka-insights/' . $tpl;

  if (!file_exists($path)) {
    $path = SITKA_PLUGIN_VIEW_PATH . '/frontend/' . $tpl;
  }

  if (file_exists($path)) {
    ob_start();
    require $path;
    return ob_get_clean();
  }
}, 10, 2);

add_action('init', function() {
  global $wp;
  $wp->add_query_var('sitka_search');
  $wp->add_query_var('sitka_meta_tag');
  $wp->add_query_var('sitka_page_num');
  $wp->add_query_var('sitka_literal_query');

  add_shortcode('sitka_search', function($atts = []) {
    global $post;

    // Override how search paramaters are set in shortcode context.
    Sitka\use_search_params([
      'sitka_search'        => get_query_var('sitka_search'),
      'sitka_meta_tag'      => get_query_var('sitka_meta_tag'),
      'sitka_page_num'      => get_query_var('sitka_page_num'),
      'sitka_literal_query' => get_query_var('sitka_literal_query'),
    ]);

    $searchQuery = apply_filters('sitka/search/query', '');
    $mitigation  = Sitka\mitigation_enabled();

    if ($mitigation && !Sitka\has_verified_pass()) {
      // No verified pass yet (e.g. a shared link or bookmark): never call the
      // Sitka API here. For a query, render a shell; the JS verifies
      // invisibly and loads the results in place.
      if ($searchQuery !== '') {
        Sitka\debug_log(sprintf('shortcode: no valid pass (%s), rendering pending shell for "%s"', Sitka\pass_status(), $searchQuery));
        return Sitka\render_pending_search($post, $searchQuery);
      }

      Sitka\debug_log('shortcode: no valid pass and no query, rendering empty search page');

      return apply_filters('sitka/render', 'search-results.php', [
        'post'     => $post,
        'query'    => '',
        'response' => [],
      ]);
    }

    Sitka\debug_log(sprintf(
      'shortcode: %s, rendering results server-side for "%s"',
      $mitigation ? 'valid pass' : 'spam mitigation off',
      $searchQuery
    ));

    return apply_filters('sitka/render', 'search-results.php', [
      'post'     => $post,
      'query'    => $searchQuery,
      'response' => Sitka\search_or_empty(),
    ]);
  });

  /*
   * Verify any spam mitigation token before the results page renders, and
   * redirect to the configured search page.
   */
  add_action('template_redirect', function() {
    global $wp_query;

    $dest         = get_option('sitka_search_redirect');
    $isWpSearch   = $dest && Sitka\shortcode_redirect_enabled() && $wp_query->is_search();
    $isSitkaQuery = (string) get_query_var('sitka_search') !== '';
    $mitigation   = Sitka\mitigation_enabled();
    $hasToken     = isset($_GET[Sitka\TOKEN_PARAM]) || isset($_POST[Sitka\TOKEN_PARAM]);

    if ($mitigation && ($isWpSearch || $isSitkaQuery)) {
      // Search pages differ per visitor (verified or not), so host page
      // caches must never store and replay them.
      nocache_headers();

      $token = Sitka\request_token();

      Sitka\debug_log(sprintf(
        'search request (%s): token %s',
        $isWpSearch ? '?s= header search' : 'sitka_search',
        Sitka\truncate_token($token)
      ));

      if ($token !== '' && Sitka\has_verified_pass()) {
        Sitka\debug_log('token not verified: request already has a valid pass');
      } elseif ($token !== '') {
        $result = Sitka\verify_spam_mitigation($token);

        if ($result['success']) {
          Sitka\debug_log('token verified, issuing pass');
          Sitka\issue_verified_pass();
        } else {
          // Carry on without a pass: the results page will show the pending
          // shell, whose JS retries once and then shows an error.
          Sitka\debug_log('token rejected: ' . ($result['error'] ?? 'unknown error'));
        }
      }
    }

    if ($isWpSearch) {
      $params = array_merge($_GET, [
        'sitka_search' => get_query_var('s')
      ]);
      unset($params['s'], $params[Sitka\TOKEN_PARAM]);

      if ($mitigation) {
        Sitka\debug_log('redirecting header search to ' . $dest . '?' . http_build_query($params));
      }

      wp_redirect($dest . '?' . http_build_query($params), $mitigation ? 303 : 302);
      exit;
    }

    if ($mitigation && $isSitkaQuery && $hasToken) {
      // Keep single-use tokens out of the address bar, history, and links.
      Sitka\debug_log('redirecting to clean URL ' . remove_query_arg(Sitka\TOKEN_PARAM));
      wp_safe_redirect(remove_query_arg(Sitka\TOKEN_PARAM), 303);
      exit;
    }
  });

  /*
   * Keep search results pages out of search engine indexes when spam
   * mitigation is on, so well-behaved crawlers stop requesting them.
   */
  add_filter('wp_robots', function(array $robots) : array {
    if (Sitka\mitigation_enabled() && (string) get_query_var('sitka_search') !== '') {
      $robots['noindex'] = true;
    }
    return $robots;
  });


  /*
   * Add the Sitka Insights global embed script.
   * This handles polls, alerts, and other frontend functionality.
   */
  add_action('wp_footer', function() {
    echo apply_filters('sitka/render', 'global-embed.js.php', [
      'site_id'      => get_option('sitka_site_id'),
      'feedback_uri' => apply_filters('sitka/feedback/embed_uri', ''),
    ]);
  });
});
