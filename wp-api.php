<?php

/**
 * Public API for consuming the Sitka Insights API from WordPress code
 *
 * @copyright 2019 SiteCrafting, Inc.
 * @author    Coby Tamayo <ctamayo@sitecrafting.com>
 */

namespace Sitka;

use WP_Query;

use Sitka\Plugin\Paginator;

function client() {
  return apply_filters('sitka/api/client', null);
}

function search(array $params = []) : array {
  return client()->search(apply_filters('sitka/search/params', $params));
}

function completions(array $params) : array {
  return client()->completions($params);
}

function shortcode_redirect_enabled() : bool {
  return apply_filters(
    'sitka/search_shortcode/enabled',
    get_option('sitka_search_enabled') === SITKA_OVERRIDE_METHOD_SHORTCODE
  );
}

function paginate_links(array $response) : string {
  $params = apply_filters(
    'sitka/pagination/construct',
    Paginator::params_from_response($response)
  );

  $paginator = new Paginator();
  $paginator->set_pagination($params);

  // Default to the current query string. The sitka/v2/search REST endpoint
  // overrides this with the search page's query string.
  $url_params = (array) apply_filters('sitka/pagination/url_params', $_GET);
  unset($url_params[TOKEN_PARAM]);

  return apply_filters('sitka/render', 'pagination.php', [
    'paginator'  => $paginator,
    'url_params' => $url_params,
  ]);
}

/**
 * Given a Sitka response array, return a human-readable string of the form:
 * "X-Y of Z results" where:
 *
 * * X is resStart
 * * Y is resEnd
 * * Z is total
 *
 * The given array MUST contain the above keys.
 * @param array $response the Sitka response array
 * @return string the human-readable string
 */
function enumerate_page(array $response) : string {
  return sprintf(
    '%s-%s of %s',
    number_format($response['resStart'] ?? 0),
    number_format($response['resEnd'] ?? 0),
    number_format($response['total'] ?? 0)
  );
}

function enqueue_scripts() {
  // enqueue dependencies
  wp_enqueue_script('jquery-ui-core');
  wp_enqueue_script('jquery-ui-autocomplete');

  // enqueue our AJAX autocomplete script
  wp_enqueue_script(
    'sitka-js',
    SITKA_PLUGIN_JS_ROOT . '/search.js',
    ['jquery', 'jquery-ui-core', 'jquery-ui-autocomplete'],
    /** @version v0.0.2 */
    'v0.0.2',
    $footer = true
  );

  // Provide basic styles for the search form
  wp_register_style(
    'jquery-ui-styles',
    'https://ajax.googleapis.com/ajax/libs/jqueryui/1.8/themes/base/jquery-ui.css'
  );
  wp_enqueue_style('jquery-ui-styles');

  wp_enqueue_style('sitka-insights-search', SITKA_PLUGIN_WEB_PATH . 'css/sitka-insights-search.css');
}


add_filter('sitka/search/params', function(array $params) : array {
  if ($params) {
    // we already have params; no need to set up defaults
    return $params;
  }

  $pageNum = apply_filters('sitka/search/page_num', 1);
  $count   = apply_filters('sitka/search/result_count', 10);
  $offset  = ($pageNum - 1) * $count;

  return [
    'query'        => apply_filters('sitka/search/query', $_GET['s'] ?? ''),
    'resLength'    => $count,
    'resOffset'    => $offset,
    'metaTag'      => apply_filters('sitka/search/meta_tag', ''),
    'literalQuery' => apply_filters('sitka/search/literal_query', ''),
  ];
}, 10);

add_filter('sitka/search/result_count', function() : int {
  static $count;
  if (!isset($count)) {
    $count = (int) get_option('posts_per_page');
  }
  return $count;
}, 1);

add_filter('sitka/search/page_num', function() : int {
  return (int) ($_GET['page_num'] ?? 1);
}, 1);

add_filter('sitka/search/meta_tag', function() : string {
  return '';
}, 1);

add_filter('sitka/search/result/meta_tag_label_map', function($map = []) : array {
  return array_merge($map, [
    '_document' => 'Document',
    'post'      => 'Post',
    'page'      => 'Page',
  ]);
});

add_filter('sitka/search/result/meta_tag_label', function($tag, $_result) : string {
  $map = apply_filters('sitka/search/result/meta_tag_label_map', []);

  return $map[$tag] ?? ucfirst($tag);
}, 10, 2);

/*
 * Spam mitigation (Cloudflare Turnstile / Google reCAPTCHA Enterprise)
 *
 * Flow overview:
 *
 * 1. A visitor submits any search form. js/sitka-spam-mitigation.js adds an
 *    invisible provider token (the `sitka_token` param) unless the visitor
 *    already holds a verified pass (signalled to JS by the hint cookie).
 * 2. On template_redirect, the token is verified ONCE, a signed 12h pass
 *    cookie is issued, and the visitor is 303-redirected to the clean results
 *    URL (no token in it).
 * 3. The [sitka_search] shortcode renders results only for visitors holding
 *    a valid pass. Visitors without one (shared links, bookmarks, expired
 *    passes) get a "pending" shell; the JS then fetches an invisible token and
 *    loads the results in place from the sitka/v2/search REST endpoint.
 */

/**
 * reCAPTCHA Enterprise scores range from 0.0 (likely bot) to 1.0 (likely human).
 * Assessments scoring below this threshold are rejected.
 *
 * 0.5 is the starting point; revisit it with real production scores (the
 * Debug Mode log records each one). Until the Google Cloud project has
 * billing enabled, Enterprise only returns 0.1, 0.3, 0.7 and 0.9, so 0.5
 * passes 0.7 and up. Lowering it only changes anything at 0.3 or below.
 */
const RECAPTCHA_SCORE_THRESHOLD = 0.5;

/**
 * How long a verified pass lasts, in seconds.
 */
const VERIFIED_PASS_TTL = 12 * 60 * 60;

/**
 * The request parameter carrying a provider token.
 */
const TOKEN_PARAM = 'sitka_token';

/**
 * The provider action name, checked server-side to prevent token reuse
 * across actions.
 */
const MITIGATION_ACTION = 'search';

/**
 * The selected spam mitigation provider: "turnstile", "recaptcha", or "off".
 * Off is the default, so sites that haven't set up a provider (including
 * sites upgrading from versions without spam mitigation) search as before.
 */
function mitigation_type() : string {
  $type = get_option('sitka_mitigation_type');

  return in_array($type, ['turnstile', 'recaptcha'], true) ? $type : 'off';
}

/**
 * Whether spam mitigation is turned on and fully configured.
 */
function mitigation_enabled() : bool {
  $type = mitigation_type();

  if ($type === 'off') {
    return false;
  }

  if (empty(get_option('sitka_mitigation_site_key')) || empty(get_option('sitka_mitigation_secret_key'))) {
    return false;
  }

  if ($type === 'recaptcha' && empty(get_option('sitka_mitigation_project_id'))) {
    return false;
  }

  return true;
}

/**
 * Name of the HttpOnly pass cookie. The hint cookie name is this plus "-hint".
 *
 * Some hosts only pass certain cookie names through their edge cache; use the
 * `sitka/spam_mitigation/cookie_name` filter to rename it (e.g. to
 * `STYXKEY_sitka_verified` on Pantheon).
 */
function pass_cookie_name() : string {
  return (string) apply_filters('sitka/spam_mitigation/cookie_name', 'wp-sitka-verified');
}

function hint_cookie_name() : string {
  return pass_cookie_name() . '-hint';
}

/**
 * The path the pass cookie is scoped to: the search page's path, so the pass
 * is only ever sent on search page requests.
 */
function pass_cookie_path() : string {
  $path = wp_parse_url((string) get_option('sitka_search_redirect'), PHP_URL_PATH);
  $path = $path ? untrailingslashit($path) : '';

  return (string) apply_filters('sitka/spam_mitigation/cookie_path', $path ?: '/');
}

function request_user_agent() : string {
  return (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
}

/**
 * Issue a signed pass cookie (HttpOnly, search page path only) plus an
 * unsigned hint cookie (readable by JS, site-wide) holding just the expiry.
 */
function issue_verified_pass() : void {
  $expires = time() + VERIFIED_PASS_TTL;
  $pass    = Plugin\VerificationPass::sign($expires, request_user_agent(), wp_salt('auth'));

  $common = [
    'expires'  => $expires,
    'secure'   => is_ssl(),
    'samesite' => 'Lax',
  ];

  setcookie(pass_cookie_name(), $pass, $common + [
    'path'     => pass_cookie_path(),
    'httponly' => true,
  ]);

  setcookie(hint_cookie_name(), (string) $expires, $common + [
    'path'     => '/',
    'httponly' => false,
  ]);

  // Make the pass visible to the rest of this request, too.
  $_COOKIE[pass_cookie_name()] = $pass;
  pass_status(true);

  debug_log(sprintf(
    'issued pass cookie "%s" (path %s, HttpOnly) and hint cookie "%s" (path /), expiring %s%s',
    pass_cookie_name(),
    pass_cookie_path(),
    hint_cookie_name(),
    gmdate('Y-m-d H:i:s', $expires) . ' UTC',
    is_ssl() ? ', Secure' : ', NOT Secure (request is not HTTPS)'
  ));
}

/**
 * Status of the current request's pass cookie: valid, missing, malformed,
 * expired, or bad-signature (different browser/User-Agent, tampered, or
 * rotated salts). Checked (and debug-logged) once per request.
 *
 * @param bool $refresh re-check, e.g. after a pass was just issued
 */
function pass_status(bool $refresh = false) : string {
  static $status = null;

  if ($status !== null && !$refresh) {
    return $status;
  }

  $value  = $_COOKIE[pass_cookie_name()] ?? '';
  $value  = is_string($value) ? $value : 'malformed';
  $status = Plugin\VerificationPass::status($value, request_user_agent(), wp_salt('auth'), time());

  if (!$refresh) {
    $expires = Plugin\VerificationPass::expiry($value);
    debug_log(sprintf(
      'pass cookie "%s" checked on %s: %s%s',
      pass_cookie_name(),
      $_SERVER['REQUEST_URI'] ?? '(unknown URI)',
      $status,
      $expires ? sprintf(' (expires %s UTC)', gmdate('Y-m-d H:i:s', $expires)) : ''
    ));
  }

  return $status;
}

/**
 * Whether the current request carries a valid, unexpired pass cookie for
 * this browser.
 */
function has_verified_pass() : bool {
  return pass_status() === 'valid';
}

/**
 * A shortened token, safe for logs.
 */
function truncate_token(string $token) : string {
  return $token === '' ? '(none)' : substr($token, 0, 12) . '… (' . strlen($token) . ' chars)';
}

/**
 * The provider token sent with the current request, if any.
 */
function request_token() : string {
  $token = $_GET[TOKEN_PARAM] ?? $_POST[TOKEN_PARAM] ?? '';

  return is_string($token) ? sanitize_text_field(wp_unslash($token)) : '';
}

/**
 * Hostnames a provider token may have been issued on.
 */
function allowed_token_hostnames() : array {
  $hosts = array_filter(array_unique([
    wp_parse_url(home_url(), PHP_URL_HOST),
    wp_parse_url(site_url(), PHP_URL_HOST),
  ]));

  return (array) apply_filters('sitka/spam_mitigation/allowed_hostnames', array_values($hosts));
}

function debug_enabled() : bool {
  return get_option('sitka_debug_mode') == '1';
}

function debug_log(string $message) : void {
  if (debug_enabled()) {
    error_log('Sitka spam mitigation: ' . $message);
  }
}

/**
 * Whether the given Turnstile secret is one of Cloudflare's dummy testing
 * secrets, which report a placeholder hostname and action.
 */
function is_turnstile_test_secret(string $secret) : bool {
  return (bool) preg_match('/^[123]x0+AA$/', $secret);
}

/**
 * Verify spam mitigation token (reCAPTCHA Enterprise or Turnstile)
 *
 * @param string $token The token received from the client
 * @param string $remote_ip Optional: The user's IP address
 * @return array Response with 'success' boolean and optional 'error' message
 */
function verify_spam_mitigation($token, $remote_ip = null) : array {
  $mitigation_type = mitigation_type();
  $secret_key = get_option('sitka_mitigation_secret_key');

  if (!mitigation_enabled()) {
    return [
      'success' => false,
      'error' => 'Spam mitigation not configured'
    ];
  }

  if (empty($token)) {
    return [
      'success' => false,
      'error' => 'No token provided'
    ];
  }

  $remote_ip = $remote_ip ?: ($_SERVER['REMOTE_ADDR'] ?? '');
  $allowed_hosts = allowed_token_hostnames();

  if ($mitigation_type === 'turnstile') {
    // Verify Cloudflare Turnstile token
    $started = microtime(true);
    $response = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
      'body' => [
        'secret' => $secret_key,
        'response' => $token,
        'remoteip' => $remote_ip,
      ],
    ]);
    debug_log(sprintf('Turnstile siteverify responded in %dms', (microtime(true) - $started) * 1000));

    if (is_wp_error($response)) {
      return [
        'success' => false,
        'error' => 'Failed to verify token: ' . $response->get_error_message()
      ];
    }

    $body = json_decode(wp_remote_retrieve_body($response), true) ?: [];

    if (empty($body['success'])) {
      $error = isset($body['error-codes']) ? implode(', ', (array) $body['error-codes']) : 'Invalid token';
      debug_log('Turnstile rejected token: ' . $error);

      return [
        'success' => false,
        'error' => $error,
      ];
    }

    // Cloudflare's dummy testing secrets report placeholder hostname/action.
    if (!is_turnstile_test_secret($secret_key)) {
      if (!in_array($body['hostname'] ?? '', $allowed_hosts, true)) {
        debug_log('Turnstile hostname mismatch: ' . ($body['hostname'] ?? '(none)'));
        return ['success' => false, 'error' => 'Token issued for another hostname'];
      }
      if (($body['action'] ?? '') !== MITIGATION_ACTION) {
        debug_log('Turnstile action mismatch: ' . ($body['action'] ?? '(none)'));
        return ['success' => false, 'error' => 'Token issued for another action'];
      }
    }

    debug_log(sprintf(
      'Turnstile accepted token (hostname %s, action %s%s)',
      $body['hostname'] ?? '(none)',
      ($body['action'] ?? '') ?: '(none)',
      is_turnstile_test_secret($secret_key) ? ', dummy test secret: hostname/action checks skipped' : ''
    ));

    return ['success' => true, 'error' => null];

  } elseif ($mitigation_type === 'recaptcha') {
    // Verify Google reCAPTCHA Enterprise token
    $project_id = get_option('sitka_mitigation_project_id');
    $api_key = $secret_key; // API key stored in secret_key field

    if (empty($project_id)) {
      return [
        'success' => false,
        'error' => 'reCAPTCHA Enterprise Project ID not configured'
      ];
    }

    $site_key = get_option('sitka_mitigation_site_key');

    // Create assessment using reCAPTCHA Enterprise API
    $assessment_data = [
      'event' => [
        'token' => $token,
        'siteKey' => $site_key,
        'userIpAddress' => $remote_ip,
        'expectedAction' => MITIGATION_ACTION,
      ]
    ];

    $started = microtime(true);
    $response = wp_remote_post(
      sprintf(
        'https://recaptchaenterprise.googleapis.com/v1/projects/%s/assessments?key=%s',
        rawurlencode($project_id),
        rawurlencode($api_key)
      ),
      [
        'headers' => [
          'Content-Type' => 'application/json',
        ],
        'body' => wp_json_encode($assessment_data),
      ]
    );
    debug_log(sprintf('reCAPTCHA assessment responded in %dms', (microtime(true) - $started) * 1000));

    if (is_wp_error($response)) {
      return [
        'success' => false,
        'error' => 'Failed to verify token: ' . $response->get_error_message()
      ];
    }

    $body = json_decode(wp_remote_retrieve_body($response), true) ?: [];

    // Verify token validity
    $token_properties = $body['tokenProperties'] ?? [];
    $is_valid = ($token_properties['valid'] ?? false) === true;

    if (!$is_valid) {
      $error = $token_properties['invalidReason'] ?? ($body['error']['message'] ?? 'Invalid token');
      debug_log('reCAPTCHA rejected token: ' . $error);

      return [
        'success' => false,
        'error' => $error,
      ];
    }

    if (($token_properties['action'] ?? '') !== MITIGATION_ACTION) {
      debug_log('reCAPTCHA action mismatch: ' . ($token_properties['action'] ?? '(none)'));
      return ['success' => false, 'error' => 'Token issued for another action'];
    }

    if (!in_array($token_properties['hostname'] ?? '', $allowed_hosts, true)) {
      debug_log('reCAPTCHA hostname mismatch: ' . ($token_properties['hostname'] ?? '(none)'));
      return ['success' => false, 'error' => 'Token issued for another hostname'];
    }

    // Get risk analysis
    $risk_analysis = $body['riskAnalysis'] ?? [];
    $score = (float) ($risk_analysis['score'] ?? 0); // 0.0 to 1.0 (higher is more likely human)
    $reasons = $risk_analysis['reasons'] ?? [];
    $success = $score >= RECAPTCHA_SCORE_THRESHOLD;

    debug_log(sprintf(
      'reCAPTCHA score %.1f (threshold %.1f, %s) reasons: %s',
      $score,
      RECAPTCHA_SCORE_THRESHOLD,
      $success ? 'passed' : 'rejected',
      $reasons ? implode(', ', (array) $reasons) : 'none'
    ));

    return [
      'success' => $success,
      'score' => $score,
      'reasons' => $reasons,
      'error' => !$success ? 'Score too low (possible bot)' : null
    ];
  }

  return [
    'success' => false,
    'error' => 'Unknown mitigation type'
  ];
}

/**
 * Point the sitka/search/* filters at the given search parameters, as used
 * by the [sitka_search] shortcode and the sitka/v2/search REST endpoint.
 *
 * @param array $vars keys: sitka_search, sitka_meta_tag, sitka_page_num,
 * sitka_literal_query
 */
function use_search_params(array $vars) : void {
  add_filter('sitka/search/query', function() use ($vars) {
    return $vars['sitka_search'] ?? '';
  });
  add_filter('sitka/search/meta_tag', function() use ($vars) {
    return $vars['sitka_meta_tag'] ?? '';
  });
  add_filter('sitka/search/page_num', function() use ($vars) {
    return ((int) ($vars['sitka_page_num'] ?? 0)) ?: 1;
  });
  add_filter('sitka/search/page_num_param', function() {
    return 'sitka_page_num';
  });
  add_filter('sitka/search/literal_query', function() use ($vars) {
    return $vars['sitka_literal_query'] ?? '';
  });
}

/**
 * Run a search for the currently configured search params, returning an
 * empty response on API errors.
 */
function search_or_empty() : array {
  $started = microtime(true);

  try {
    $response = search();

    debug_log(sprintf(
      'Sitka API search responded in %dms (%d results on this page, AI results %s)',
      (microtime(true) - $started) * 1000,
      count($response['results'] ?? []),
      empty($response['aiResult']) ? 'not included' : 'included'
    ));

    return $response;
  } catch (\Swagger\Client\ApiException $e) {
    $message = sprintf('Sitka API error: %s', redact_api_key($e->getMessage()));
    last_search_error($message);
    do_action('sitka/api/error/api_exception', $message);
  } catch (\InvalidArgumentException $e) {
    $message = sprintf('Error setting up Sitka client: %s', redact_api_key($e->getMessage()));
    last_search_error($message);
    do_action('sitka/api/error/invalid_client_args', $message);
  }

  if (debug_enabled()) {
    error_log(last_search_error());
  }

  return [];
}

/**
 * Get (or, with an argument, set) the error from the most recent failed
 * search in this request, for the debug panel.
 */
function last_search_error(?string $message = null) : string {
  static $last = '';
  if ($message !== null) {
    $last = $message;
  }
  return $last;
}

/**
 * Remove the API key from error messages (Guzzle includes the request URL).
 */
function redact_api_key(string $message) : string {
  return preg_replace('/([?&]key=)[^&\s`"]+/', '$1[redacted]', $message);
}

/**
 * A human-readable summary of a search response, for screen reader
 * announcements.
 */
function results_summary(array $response, string $query) : string {
  if (empty($response['results'])) {
    return sprintf(__('No results for %s'), $query);
  }

  return sprintf(
    __('Showing %1$s results for %2$s'),
    enumerate_page($response),
    $query
  );
}

/**
 * Whether to hide Google's floating reCAPTCHA badge. The badge is fixed to
 * the viewport corner, where it can cover content and focused elements when
 * zoomed. Google permits hiding it only when its disclosure text is shown in
 * the user flow instead; see recaptcha_disclosure().
 */
function hide_recaptcha_badge() : bool {
  return (bool) apply_filters('sitka/spam_mitigation/hide_recaptcha_badge', true);
}

/**
 * Google's required reCAPTCHA disclosure, for display near search forms when
 * the floating badge is hidden. Themes should also print this near any
 * header search form.
 */
function recaptcha_disclosure() : string {
  if (!mitigation_enabled() || mitigation_type() !== 'recaptcha' || !hide_recaptcha_badge()) {
    return '';
  }

  $html = sprintf(
    '<p class="sitka-recaptcha-disclosure">%s <a href="https://policies.google.com/privacy">%s</a> %s <a href="https://policies.google.com/terms">%s</a> %s</p>',
    esc_html__('This site is protected by reCAPTCHA and the Google'),
    esc_html__('Privacy Policy'),
    esc_html__('and'),
    esc_html__('Terms of Service'),
    esc_html__('apply.')
  );

  return (string) apply_filters('sitka/spam_mitigation/recaptcha_disclosure', $html);
}

/**
 * Enqueue the site-wide spam mitigation script, which adds invisible tokens
 * to search form submissions and loads results in place on pending pages.
 * The provider's own script is loaded lazily by this script.
 */
function enqueue_spam_mitigation() : void {
  if (!mitigation_enabled()) {
    return;
  }

  wp_enqueue_script(
    'sitka-spam-mitigation',
    SITKA_PLUGIN_JS_ROOT . '/sitka-spam-mitigation.js',
    [],
    '1.0.0',
    true
  );

  wp_localize_script('sitka-spam-mitigation', 'sitkaSpamMitigation', [
    'type'          => mitigation_type(),
    'siteKey'       => get_option('sitka_mitigation_site_key'),
    'action'        => MITIGATION_ACTION,
    'tokenParam'    => TOKEN_PARAM,
    'hintCookie'    => hint_cookie_name(),
    'endpoint'      => rest_url('sitka/v2/search'),
    'fieldSelector' => apply_filters(
      'sitka/spam_mitigation/field_selector',
      '[name="s"], [name="sitka_search"]'
    ),
    'debug'         => debug_enabled(),
    'i18n'          => [
      'verifying'     => __('Verifying search…'),
      'loading'       => __('Loading results…'),
      'failedHeading' => __('We couldn’t verify this search'),
      'failedBody'    => __('Something prevented us from confirming you are not an automated program. Please try again.'),
      'retry'         => __('Try again'),
    ],
  ]);

  // Self-contained styles, so they apply even if a theme dequeues the
  // plugin's search stylesheet.
  wp_register_style('sitka-spam-mitigation', false);
  wp_enqueue_style('sitka-spam-mitigation');

  $css = '.sitka-visually-hidden{position:absolute!important;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}'
    . '.sitka-turnstile{margin:.5rem 0}'
    . '.sitka-recaptcha-disclosure{font-size:.8125rem}';

  if (mitigation_type() === 'recaptcha' && hide_recaptcha_badge()) {
    $css .= '.grecaptcha-badge{visibility:hidden}';
  }

  wp_add_inline_style('sitka-spam-mitigation', $css);
}

/**
 * Render the "pending" search page shell for visitors without a verified
 * pass. The JS replaces [data-sitka-search-content] with real results.
 *
 * @param \WP_Post|null $post the search page
 * @param string $query the search query
 */
function render_pending_search($post, string $query) : string {
  $inner = apply_filters('sitka/render', 'search-pending.php', [
    'post'  => $post,
    'query' => $query,
  ]);

  return sprintf(
    '<div class="sitka-search" data-sitka-search-pending data-page-id="%d">'
      . '<div class="sitka-visually-hidden" role="status" aria-live="polite" data-sitka-search-status></div>'
      . '<div class="sitka-search__content" aria-busy="true" data-sitka-search-content>%s</div>'
    . '</div>',
    $post->ID ?? 0,
    $inner
  );
}
