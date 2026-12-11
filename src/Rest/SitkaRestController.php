<?php

/**
 * Sitka\Rest\SitkaRestController class
 *
 * @copyright 2019 SiteCrafting, Inc.
 * @author    Coby Tamayo <ctamayo@sitecrafting.com>
 */

namespace Sitka\Plugin\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

use Sitka;

/**
 * Base controller for Sitka Insights REST API integration
 */
class SitkaRestController {
  const API_NAMESPACE = 'sitka/v2';

  public function register_routes() {
    register_rest_route(static::API_NAMESPACE, '/completions', [
      'methods' => 'GET',
      'callback' => [$this, 'completions_action'],
      'permission_callback' => '__return_true'
    ]);

    // Fallback used by js/sitka-spam-mitigation.js to load results in place
    // for visitors without a verified pass. Public: the spam mitigation
    // token in the request body is the gate.
    register_rest_route(static::API_NAMESPACE, '/search', [
      'methods' => 'POST',
      'callback' => [$this, 'search_action'],
      'permission_callback' => '__return_true',
      'args' => [
        'token' => [
          'type'     => 'string',
          'required' => false,
          'default'  => '',
        ],
        'page_id' => [
          'type'     => 'integer',
          'required' => false,
          'default'  => 0,
        ],
        'params' => [
          'type'     => 'object',
          'required' => true,
        ],
      ],
    ]);
  }

  public function search_action(WP_REST_Request $request) : WP_REST_Response {
    // Only scalar values from the search page's query string, minus any token.
    $params = [];
    foreach ((array) $request->get_param('params') as $key => $value) {
      if (is_string($key) && is_scalar($value)) {
        $params[sanitize_key($key)] = sanitize_text_field((string) $value);
      }
    }
    unset($params[Sitka\TOKEN_PARAM]);

    $query = $params['sitka_search'] ?? '';

    Sitka\debug_log(sprintf(
      'REST sitka/v2/search: query "%s", page %d, token %s',
      $query,
      (int) $request->get_param('page_id'),
      Sitka\truncate_token((string) $request->get_param('token'))
    ));

    if ($query === '') {
      return $this->no_store(new WP_REST_Response([
        'success' => false,
        'code'    => 'missing_query',
      ], 400));
    }

    if (Sitka\mitigation_enabled()) {
      $result = Sitka\verify_spam_mitigation((string) $request->get_param('token'));

      if (!$result['success']) {
        Sitka\debug_log('REST sitka/v2/search: token rejected: ' . ($result['error'] ?? 'unknown error'));

        return $this->no_store(new WP_REST_Response([
          'success' => false,
          'code'    => 'verification_failed',
          // Only expose the reason when the site is in debug mode.
          'debug'   => Sitka\debug_enabled() ? ($result['error'] ?? null) : null,
        ], 403));
      }

      // Later page loads (refresh, Back, pagination, new searches) are
      // rendered server-side without another check.
      Sitka\debug_log('REST sitka/v2/search: token verified, issuing pass');
      Sitka\issue_verified_pass();
    }

    Sitka\use_search_params($params);

    // Pagination links must point at the search page, not this endpoint.
    add_filter('sitka/pagination/url_params', function() use ($params) {
      return $params;
    });

    $post = get_post((int) $request->get_param('page_id'));
    $GLOBALS['post'] = $post;

    $response = Sitka\search_or_empty();

    $html = apply_filters('sitka/render', 'search-results.php', [
      'post'     => $post,
      'query'    => $query,
      'response' => $response,
    ]);

    return $this->no_store(new WP_REST_Response([
      'success' => true,
      'html'    => $html,
      'summary' => Sitka\results_summary($response, $query),
    ]));
  }

  protected function no_store(WP_REST_Response $response) : WP_REST_Response {
    $response->header('Cache-Control', 'no-store, private');
    return $response;
  }

  public function completions_action(WP_REST_Request $request) : WP_REST_Response {
    if (empty($_GET['prefix']) && empty($_GET['term'])) {
      return new WP_REST_Response([
        'success' => false,
        'data'    => [],
        'error'   => 'The `prefix` or `term` GET parameter is required',
      ], 400);
    }

    $response = Sitka\completions([
      // honor either prefix or term, the jquery-ui-autocomplete key
      'prefix' => $_GET['prefix'] ?? $_GET['term'],
    ]);

    if (!isset($response['results'])) {
      // support taking action from theme code when results are empty
      do_action('sitka/api/completions/empty_results', $response);

      return new WP_REST_Response([
        'success' => false,
        'data'    => [],
        'error'   => 'Bad response from Sitka API',
      ], 500);
    }

    // Map each result to just a string that the client-side code expects
    $completions = array_map(function(array $result) : string {
      return $result['title'] ?? '';
    }, $response['results'] ?? []);

    // Return completions
    return new WP_REST_Response($completions);
  }
}
