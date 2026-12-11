<?php

/*
 * Search page shell shown while results load in place.
 *
 * Rendered by the [sitka_search] shortcode when spam mitigation is enabled
 * and the visitor has no verified pass yet (e.g. they opened a shared link or
 * a bookmark). js/sitka-spam-mitigation.js runs an invisible verification,
 * fetches the results from the sitka/v2/search REST endpoint, and replaces
 * this markup with the rendered search-results.php template.
 *
 * Elements marked [data-sitka-search-loading] are replaced with an error
 * message if verification fails.
 */

$post        = $data['post'] ?? $GLOBALS['post'] ?? null;
$searchQuery = stripslashes($data['query'] ?? '');

?>
<section class="sitka-search-form-container">
  <div class="container">
    <div class="global-search">
      <h5>Search</h5>
      <form role="search" method="get" id="searchform" class="searchform sitka-search-form" action="<?= esc_url(get_permalink($post)) ?>">
        <input
          type="text"
          value="<?= esc_attr($searchQuery) ?>"
          name="sitka_search"
          id="search-term"
          placeholder="Enter keyword or phrase"
          title="Enter keyword or phrase"
        />
        <button id="searchsubmit" type="submit" class="btn"><span>Search</span></button>
        <?= Sitka\recaptcha_disclosure() ?>
      </form>
    </div><!-- global-search -->
  </div><!-- container -->
</section>

<section class="sitka-search-results-container">
  <div class="container">
    <p class="sitka-search-loading" data-sitka-search-loading>
      <?= esc_html(apply_filters('sitka/search/loading_message', __('Loading results…'), $searchQuery)) ?>
    </p>
    <noscript>
      <p><?= esc_html(apply_filters(
        'sitka/search/noscript_message',
        __('Search results need JavaScript turned on so we can confirm you are not an automated program.'),
        $searchQuery
      )) ?></p>
    </noscript>
  </div>
</section>
