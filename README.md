# Sitka Insights for WordPress

![Travis CI build status](https://api.travis-ci.org/sitecrafting/sitka-insights-wordpress.svg?branch=main)

Integrate your WordPress site seamlessly with the Sitka Insights suite.

## Installation

### Installing Manually

Go to the GitHub [releases page](https://github.com/sitecrafting/sitka-insights-wordpress/releases/) and download the .zip archive of the latest release. Make sure you download the release archive, **not** the source code archive. For example, if the latest release is called `v2.x.x`, click the download link that says **sitka-insights-v2.x.x.zip**. (You can also use the `tar.gz` archive if you want - they are the same code.)

Once downloaded and unzipped, place the extracted directory in `wp-content/plugins`. Activate the plugin from the WP Admin as you normally would.

### Installing via Composer

Add the requirement to your composer.json:

```sh
composer require sitecrafting/sitka-insights-wordpress --prefer-dist
```

*NOTE:* if you are tracking your WordPress codebase as one big monorepo, the `--prefer-dist` flag is important! It tells Composer to find and download the .zip archive instead of the full Git repository. Without this flag, it will create the plugin directory as a [Git submodule](https://git-scm.com/book/en/v2/Git-Tools-Submodules) and strange things will happen.

## Upgrading from 2.x to 3.x

For an existing 2.x site this is close to a drop-in upgrade. No settings are
renamed or removed, there is nothing to migrate, and every feature added in 3.x
is disabled by default — upgrade and change nothing, and the site behaves as it
did on 2.x.

Four things are worth checking first.

### Theme overrides of `search-results.php` will hide the new features

Curated Results and AI Search are both rendered from inside
`views/frontend/search-results.php`. If your theme overrides that file (see
[Theme overrides](#theme-overrides)), the override keeps working exactly as it
did on 2.x — and the new sections simply never appear, with no error or warning
explaining why.

To use either feature, re-apply your customisations on top of the 3.x version of
`search-results.php`. Overrides of `search-result.php` and `pagination.php` are
unaffected.

### `composer require` needs `minimum-stability: dev` on 3.1.x

3.1.x depends on `sitecrafting/gearlab-tools-php` at a development branch rather
than a tagged release, which Composer refuses under its default
`minimum-stability` of `stable`:

```
sitecrafting/sitka-insights-wordpress 3.1.0 requires
sitecrafting/gearlab-tools-php dev-swaggerhub-gearlab-tools-v4.0.0 -> found
... but it does not match your minimum-stability.
```

Installing from the release archive (see **Installing Manually** above) is
unaffected, and is the recommended route. If you need the Composer install, add
this to your root `composer.json`:

```json
"minimum-stability": "dev",
"prefer-stable": true
```

Be aware that this lowers the stability floor for your whole project, not just
for this plugin. Version 3.0.x installs normally and needs none of this.

### Guzzle moved from 6 to 7

As of 3.0.2 the plugin is built against Guzzle 7 in place of 6.5, along with
`guzzlehttp/psr7` 2.x and `psr/http-message` 2.0. These are major version bumps
with breaking API changes. From 3.1.1, `sitecrafting/gearlab-tools-php` requires
Guzzle 7.15.2 or later, the first version clear of the Guzzle and psr7 security
advisories published in 2026, and the release archive bundles 7.16.1.

If your project has its own Composer autoloader, two are registered: yours and
the plugin's bundled one. Composer puts each autoloader at the front of the
queue as it registers, and the plugin's normally registers after yours, so the
bundled copy answers first for any class not yet loaded. Your project's copy is
used only for classes something loaded earlier in the request. A project that
pins Guzzle 6 can therefore end up with Guzzle 6 and 7 classes mixed in one
request, which can fail at runtime. Check your project-level Composer
dependencies, and bring Guzzle to 7.15.2 or later, before upgrading.

### A site set to the Staging environment stays there, silently

The **Staging** option was removed from the settings screen in 3.0.0, but the
`sitka_environment` option is still read and still routes to the staging API and
dashboard. A site saved as `staging` under 2.x keeps talking to staging after
the upgrade, and the settings screen no longer shows that it is doing so.

If you are not certain which environment a site is on, check the
`sitka_environment` option, then select **Production** and save.

### What 3.x adds

* **Curated Results** (3.0.0) — results promoted from the Sitka Dashboard,
  rendered above the main result list.
* **AI Search** (3.1.0, beta) — AI-generated answer text, source links, and
  thumbs up/down feedback. The 3.1.0 release archive bundled an older
  `gearlab-tools-php` without AI support, so it works from 3.1.1.
* Fixes for PHP 8.2+ dynamic property deprecation warnings (3.0.0, 3.0.1).
* Fixes for a duplicate HTML `id` on the "Did you mean" setting, and a PHP
  warning raised on search pages that had no spelling suggestion.
* 3.1.1: Guzzle 7.15.2 or later (security fixes), a release archive without
  development tools such as PHPUnit, and a fix for a PHP warning on the search
  results page.

Curated Results and AI Search are each gated twice: enable them under
**Settings > Sitka Insights**, *and* have them enabled for your collection in
the Sitka Dashboard. Ask SiteCrafting if you are unsure whether your collection
is set up for them.

## Usage

### Getting Started

After installing and activating the plugin, go to the *Sitka Insights* section of the WP Admin. Enter your *API Key*, *Collection ID*, and *Base URI* as provided by Sitka. All settings are required.

### Search

With Sitka Insights, you can override the default WordPress search functionality, which is extremely limited by default, with results from the ElasticSearch crawler that powers Sitka Search. To do this you must first enter your settings as described above, in **Getting Started**.

Once you've entered your Sitka Insights settings, but before enabling overriding WordPress search globally, you can test from the command line to see if you get results. To do this, run `wp sitka search <search term>`. You should see a JSON object like this:

```json
{"results": [{"url": "https://www.example.com/example-page", "title": "Example Page", "snippet": "Some content"}, ...]}
```

Once you've entered the settings above correctly, you're ready to enable Sitka Insights Search to override the default WP search. Enable the option **Override default WordPress search** and save the settings again. You should now see a basic search results page rendered by Sitka Insights whenever you perform a search.

#### Search Shortcode

Out of the box, you can use the `[sitka_search]` shortcode in any RTE that supports shortcodes. This is the recommended approach for most cases.

However, basic searches (using WordPress's standard `s` query param), will still render your theme's default search.php template (assuming there is one). You can redirect global searches to the page your shortcode lives on in the Settings. Go to **Settings > Sitka Insights** and select **Redirect searches to a specific page**. Type the URI, e.g. `/search`, in the text box that appears.

Save your changes and you're good to go! Default searches will now redirect to your page. Note that all query string parameters will be preserved *except* `s`, which will be renamed to `sitka_search` to avoid conflicting with WordPress's default functionality.

#### Using the Sitka WordPress API directly

If you want a bit more control, you can use the provided WordPress API directly. Place something like the following in your theme at `search.php`:

```php
// NOTE: the client may throw an exception!
use Swagger\Client\ApiException;

// Call out to the API
try {
  // search with some sensible defaults
  $response = Sitka\search();
} catch (ApiException $e) {
  error_log($e->getMessage());
  $response = [];
}

wp_header();

// Render results
<?php if (empty($response['results'])) : ?>
  <p>Sorry, no results for <?= $response['originalQueryPhrase'] ?? ' that search term.' ?></p>
<?php else : ?>
  <?php foreach (($response['results'] ?? []) as $result) : ?>
    <article class="search-result">
      <h1><a href="<?= $result['url'] ?>"><?= $result['title'] ?></a></h1>
      <p><?= $result['snippet'] ?></p>
    </article>
  <?php endforeach; ?>
<?php endif; ?>

<?= Sitka\paginate_links($response) ?>

<?php wp_footer(); ?>
```

For more custom behavior, you can pass params directly to `Sitka\search()`:

```php
use Swagger\Client\ApiException;

// Override your site's pagination settings.
$count = 25;

// Note that we can't use $paged here, because WordPress core won't
// necessarily report the same number of pages as Sitka, leading to 404s
// in cases where Sitka has more result pages than WP would.
$page_offset = ($_GET['page_num'] ?? 1) - 1;


// Call out to the API
try {
  $response = Sitka\search([
    // Pass the user's search term to the API.
    'query'     => get_query_var('my_search_param'),
    // Tell the API how many results we want per page.
    'resLength' => $count,
    // Tell the API which page of results we want.
    'resOffset' => $page_offset * $count,
    // Tell the API to only return results of a certain type
    'metaKey'   => $_GET['my_content_type'],
  ]);
} catch (ApiException $e) {
  error_log($e->getMessage());
  $response = [];
}

// Render results
foreach (($response['results'] ?? []) as $result) : ?>
  <article class="search-result">
    <h1><a href="<?= $result['url'] ?>"><?= $result['title'] ?></a></h1>
    <p><?= $result['snippet'] ?></p>
  </article>
<?php endforeach; ?>

<?= Sitka\paginate_links($response) ?>
```

### Theme overrides

When rendering frontend code, such as markup for search results, Sitka checks the root directory of your theme (where your `style.css` lives) for a special `sitka-insights` folder. If a given file, for example `search-result.php`, exists within this folder, Sitka renders that version instead. Otherwise, it renders its own [default implementation](https://github.com/sitecrafting/sitka-insights-wordpress/tree/main/views/frontend).

Sitka works out of the box without any theme overrides, but if you need to customize the markup rendered, this is how to do it.

There are currently three frontend files you can override from your theme:

* `search-result.php` renders a single search result
* `search-results.php` renders all search results, wrapped in a container element.
* `pagination.php` renders the pagination 

When you do this, Sitka will `require` your theme file, setting a variable called `$data` which is an array of all the data available to you inside your override template. This will vary between templates.

### Spam Mitigation

Sitka Insights includes built-in support for spam mitigation on search forms and other forms using either **Cloudflare Turnstile** or **Google reCAPTCHA Enterprise**.

Spam mitigation is **Off by default**. Sites that haven't chosen a provider, including sites upgrading from earlier versions, search exactly as before: no checks, no extra scripts, no cookies. The provider keys are only required once you pick Turnstile or reCAPTCHA.

**Important:** This plugin uses reCAPTCHA Enterprise, not the deprecated reCAPTCHA v3. If you're currently using reCAPTCHA v3, you should migrate to reCAPTCHA Enterprise.

#### Configuration

1. Go to **Settings > Sitka Insights** in the WP Admin
2. Scroll to the **Spam Mitigation** section
3. Change **Mitigation Type** from **Off** to Turnstile or reCAPTCHA Enterprise
4. Enter your credentials:
   - **For Turnstile**: Site Key and Secret Key
   - **For reCAPTCHA Enterprise**: Site Key, Project ID, and API Key
5. Save settings

The instructions for obtaining keys for each service are displayed in the admin panel when you select a mitigation type.

#### reCAPTCHA Enterprise Setup

⚠️ **Important:** You MUST use **reCAPTCHA Enterprise** (not the old reCAPTCHA v2/v3 from google.com/recaptcha/admin). Keys from the old admin console will NOT work with this plugin and will show "Invalid key type" errors.

1. Go to [Google Cloud Console](https://console.cloud.google.com/) (NOT the old reCAPTCHA admin console)
2. Create a new project or select an existing one from the dropdown at the top of the page
3. **Find your Project ID:** Click on the project dropdown at the top. You'll see your project name and below it the **Project ID** (e.g., "my-project-12345"). This is what you'll enter in the Sitka settings - NOT the project name.
4. Navigate to [reCAPTCHA Enterprise](https://console.cloud.google.com/security/recaptcha) in the left sidebar menu (under "Security")
5. Click **"Enable API"** if not already enabled - this is required!
6. Click **"Create Key"** and configure:
   - **Display name:** Give it a name (e.g., "My Website")
   - **Platform type:** Choose "Website"
   - **Domains:** Add your domain(s) without http:// (e.g., "example.com")
   - **Integration type:** Select **"Score-based"** - this is the ONLY type that works with this plugin
   - **Important:** Do NOT select "Checkbox" - it will cause "Invalid key type" errors
7. After creating the key, copy the **Site Key** displayed
8. Go to [APIs & Services > Credentials](https://console.cloud.google.com/apis/credentials)
9. Click "Create Credentials" > "API Key"
10. (Recommended) Click "Restrict Key" and select "reCAPTCHA Enterprise API" only for better security
11. Copy the **API Key**

**What to enter in Sitka Insights settings:**
- **Site Key:** From the reCAPTCHA Enterprise key you created (step 7)
- **Project ID:** Your Google Cloud Project ID from step 3 (looks like "my-project-12345", NOT the project name)
- **API Key:** From the credentials page (step 11)

**Common Issues:**

| Error | Cause | Solution |
|-------|-------|----------|
| **"Invalid key type"** | 1) Using a key from the old reCAPTCHA admin console (google.com/recaptcha/admin)<br>2) Created a "Checkbox" key instead of "Score-based" | 1) Delete the key and create a new one in Google Cloud Console's reCAPTCHA Enterprise section<br>2) Delete the key and create a new "Score-based" key |
| **"API not enabled"** | reCAPTCHA Enterprise API is not enabled for your project | Go to the reCAPTCHA Enterprise page and click "Enable API" |
| **"Invalid project ID"** | Using project name instead of project ID | Use the unique project ID (e.g., "my-project-12345"), not the display name |
| **403 Forbidden** | API Key doesn't have permission | Make sure the API Key has reCAPTCHA Enterprise API enabled in its restrictions |

**Note:** The old reCAPTCHA v2/v3 from google.com/recaptcha/admin is NOT compatible with this implementation. You must use reCAPTCHA Enterprise from the Google Cloud Console.

#### How search protection works

Once spam mitigation is configured, **every search form on the site is protected automatically**. That includes the theme's header search box (`name="s"`) and the `[sitka_search]` results page form (`name="sitka_search"`). There is nothing to add to forms or templates, and people never see a challenge, an extra click, or a page reload.

1. **Before the search.** When someone focuses a search field, the plugin fetches an invisible token from Turnstile or reCAPTCHA Enterprise in the background and adds it to the form. The provider's script is only loaded at that point, so pages where nobody searches don't load it.
2. **On submit.** The form submits normally with the token. Before the results page renders, the server verifies the token **once** and sets a signed **verification cookie** that lasts 12 hours. It then redirects to the clean results URL (`/search/?sitka_search=…`), so tokens never appear in the address bar, browser history, or shared links.
3. **Every page load after that** (refresh, Back, pagination, "Search instead for", new searches) is rendered on the server using the cookie, with no further provider call.
4. **Results links opened without the cookie** (a link someone shared, a bookmark, or a visit more than 12 hours later) show the search form and "Loading results…". The plugin runs the same invisible check and loads the results in place from the `sitka/v2/search` REST endpoint, again with no reload and no click.

Visitors who never pass a check (for example, scripts and bots) get no results, and **the Sitka API is never called for them**.

If a real person can't be verified (for example, their browser blocks the provider), they see a "We couldn't verify this search" message with a **Try again** button, never a misleading "No results".

#### Cookies

| Cookie | Purpose | Lifetime | Notes |
|--------|---------|----------|-------|
| `wp-sitka-verified` | Signed proof that this browser passed a spam-mitigation check | 12 hours | `HttpOnly`, `Secure`, `SameSite=Lax`, scoped to the search page's path. Tied to the browser's User-Agent. Stores no personal data and nothing on the server. |
| `wp-sitka-verified-hint` | Holds only the verification cookie's expiry time, so the search script can skip fetching a token | 12 hours | Readable by JavaScript. Grants nothing by itself. |

Both are **strictly necessary security cookies** (bot protection for a service the visitor requested), so they don't require consent. List them in the site's cookie or privacy policy, and in any consent tool, under "Necessary".

Rotating the WordPress salts in `wp-config.php` invalidates every verification cookie at once.

**Renaming the cookies for your host.** Some hosts' edge caches only pass certain cookie names through to WordPress. Use the `sitka/spam_mitigation/cookie_name` filter (the hint cookie name is this plus `-hint`):

```php
// Pantheon passes custom cookies prefixed with STYXKEY_
add_filter('sitka/spam_mitigation/cookie_name', function() {
  return 'STYXKEY_sitka_verified';
});
```

Before launch, confirm on staging that both cookies reach WordPress and that the search page isn't served from cache:

* **Pantheon:** confirm which cookie prefixes reach PHP (`STYXKEY_` is the documented prefix for custom cookies).
* **Cloudflare:** cookies aren't stripped, but sites using APO or a "Cache Everything" rule need a cache-bypass rule for the search page path.
* **Other hosts:** check whether a page cache sits in front of WordPress and whether it strips or ignores custom cookies.

#### Caching and indexing

When spam mitigation is on, search requests send no-cache headers (via `nocache_headers()`) and a `noindex` robots directive. A cached copy of a verified visitor's results page must never be served to someone else, because that would bypass the check.

#### Google reCAPTCHA badge

By default the floating reCAPTCHA badge is hidden: it is fixed to the corner of the screen, where it can cover content and focused elements when zoomed. Google allows hiding it only if its disclosure text is shown in the user flow instead. The plugin prints that text under the results page search form. **Themes must also print it near any header search form:**

```php
<?= Sitka\recaptcha_disclosure() ?>
```

To show Google's badge instead, return `false` from the `sitka/spam_mitigation/hide_recaptcha_badge` filter.

#### Analytics

* **Tracking search terms in GA4:** GA4 enhanced measurement's site search only recognizes `q`, `s`, `search`, `query`, and `keyword` by default. To report Sitka searches, go to **GA4 Admin → Data streams → Enhanced measurement → Site search → Show advanced settings** and add `sitka_search` as an additional query parameter.
* **Form submit tracking:** in most cases the submit is a normal, native submit, so `form_start` and `form_submit` are unaffected. If someone submits before the invisible token is ready (for example, an immediate Enter), the plugin briefly holds the submit and then resubmits it. In that case, Google Tag Manager "Form Submission" triggers with **Check Validation** or **Wait for Tags** turned on may not fire. Turn those options off on search-form triggers.

#### Customizing

| Filter | Default | Purpose |
|--------|---------|---------|
| `sitka/spam_mitigation/field_selector` | `[name="s"], [name="sitka_search"]` | Which form fields mark a form as a search form to protect |
| `sitka/spam_mitigation/cookie_name` | `wp-sitka-verified` | Verification cookie name (see above) |
| `sitka/spam_mitigation/cookie_path` | Path of the "Redirect searches to" URL | Path the verification cookie is scoped to |
| `sitka/spam_mitigation/allowed_hostnames` | Site and home URL hosts | Hostnames a provider token may be issued for |
| `sitka/spam_mitigation/hide_recaptcha_badge` | `true` | Hide Google's floating badge (show the disclosure instead) |
| `sitka/spam_mitigation/recaptcha_disclosure` | Google's standard text | Disclosure markup |
| `sitka/search/loading_message` | "Loading results…" | Text shown while results load in place |
| `sitka/search/noscript_message` | (explanation) | Text shown when JavaScript is off |

The "Loading results…" page shell is rendered from `search-pending.php`, which can be overridden from your theme like other templates. Theme overrides of `search-results.php` keep working: the in-place results are rendered from the same template.

**Incompatibility:** Jetpack Instant Search takes over `name="s"` search forms when enabled, and conflicts with Sitka search.

#### Score threshold (reCAPTCHA Enterprise)

reCAPTCHA Enterprise scores range from 0.0 (likely a bot) to 1.0 (likely human). Searches scoring below `Sitka\RECAPTCHA_SCORE_THRESHOLD` (in `wp-api.php`) are rejected. The value is hard-coded on purpose. It starts at **0.5** and should be revisited with real production scores. Google warns that scores on staging and in the first 7 days after setup can differ from long-term production scores. Until the Google Cloud project has billing enabled, Enterprise only returns 0.1, 0.3, 0.7 and 0.9, so 0.5 passes scores of 0.7 and up. With **Debug Mode** on, every assessment's score and reasons are written to the PHP error log.

#### Debugging

Turn on **Debug Mode** in Settings → Sitka Insights (never leave it on in production). Then:

* **Browser console:** every step is logged with a `[Sitka +Nms]` prefix:
  * provider script loading
  * Turnstile/reCAPTCHA execute and callbacks, including error codes
  * token prefetch, refresh and storage (tokens are shortened)
  * hint cookie checks
  * which path each search submit took (verified pass, pre-fetched token, or held for a token)
  * in-place result loading
* **PHP error log:** lines prefixed `Sitka spam mitigation:`. They cover:
  * pass cookie checks, with the reason when invalid: `missing`, `malformed`, `expired`, or `bad-signature` (different browser/User-Agent, tampered, or rotated salts)
  * cookies issued
  * token verification results, including reCAPTCHA scores
  * redirects and REST endpoint requests
  * Sitka API errors, with the API key redacted
  * how long the Turnstile siteverify / reCAPTCHA assessment call and the Sitka API search call took (`responded in Nms`)

  On Lando, run `lando logs -s appserver | grep "Sitka spam"` from the WordPress site's root (not this plugin's folder, which has its own `.lando.yml`), or enable `WP_DEBUG_LOG` to write them to `wp-content/debug.log`.
* **On-page debug panel:** the search page shows the provider, the pass cookie status and expiry, the cookie path, and whether the hint cookie was sent.

#### Testing keys

* **Turnstile dummy keys** (always pass / always block / force a challenge): site keys `1x00000000000000000000AA`, `2x00000000000000000000AB`, and `3x00000000000000000000FF`, with secret key `1x0000000000000000000000000000000AA`. Hostname and action checks are skipped for Cloudflare's dummy secrets.
* **reCAPTCHA Enterprise fixed-score keys:** `gcloud recaptcha keys create --web --testing-score=0.3 …`

#### Verifying tokens in your own code

`Sitka\verify_spam_mitigation($token)` is available for other forms. Tokens must be issued with the `search` action and for one of the allowed hostnames:

```php
$result = Sitka\verify_spam_mitigation($token);

if ($result['success']) {
  // reCAPTCHA Enterprise also returns $result['score'] and $result['reasons']
} else {
  $error = $result['error'] ?? 'Verification failed';
}
```

### Pagination

Sitka implements its own logic for paginating results that, unlike the core `paginate_links()` function, is not coupled to WordPress's internal query logic. In fact, it is much simpler to use than the built-in WordPress function.

Here is the default return value (**not** echoed output) of the function when there are ten pages of results (and the user is on page 1):

```html
<div class="pagination">
  <span aria-current="page" class="page-numbers current">1</span>    
  <a class="page-numbers" href="?s=doctor&amp;page_num=2">2</a>
  <a class="page-numbers" href="?s=doctor&amp;page_num=3">3</a>
  <span class="page-numbers dots">…</span>
  <a class="page-numbers" href="?s=doctor&amp;page_num=10">10</a>
  <a class="page-numbers next" href="?s=doctor&amp;page_num=2" rel="next">Next</a>
</div>
```

#### Customizing pagination markup

You can override this markup using a standard Theme Override (see the previous section about this).

Here is the default implementation:

```php
<?php

$url_params    = $data['url_params']; // this is just $_GET by default
$paginator = $data['paginator']; // A Sitka\Plugin\Paginator instance
$markers   = $paginator->page_markers($url_params);

/* START MARKUP */
if ($paginator->page_count() > 1) : ?>
  <div class="pagination">
    <?php foreach ($markers as $marker) : ?>
      <?php if (!empty($marker['previous'])) : ?>
        <a class="page-numbers prev" href="<?= $paginator->previous_page_url($url_params) ?>" rel="prev">Previous</a>
      <?php endif; ?>

      <?php if (!empty($marker['current'])) : ?>
        <span aria-current="page" class="page-numbers current"><?= $marker['page_num'] ?></span>
      <?php elseif (!empty($marker['filler'])) : ?>
        <span class="page-numbers dots">…</span>
      <?php elseif (!empty($marker['page_num'])) : ?>
        <a class="page-numbers" href="<?= $marker['url'] ?>"><?= $marker['page_num'] ?></a>
      <?php endif ?>

      <?php if (!empty($marker['next'])) : ?>
        <a class="page-numbers next" href="<?= $paginator->next_page_url($url_params) ?>" rel="next">Next</a>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
```

`$paginator` is an object that implements most of the complex logic for which prev/next/number links, or "markers," should be displayed. Note that almost all the information you need about each marker lives inside the marker array itself.

Crucially, remember to always pass the `$url_params` array to the Paginator methods `page_markers()`, `previous_page_url()` and `next_page_url()`. Otherwise your links will be wrong.

Here's an example markers array, returned when we're on **page 4** of the results, with **25 total** pages:

```
// NOTE: Normally you are simply passed the $url_params array; you typically
// won't build it yourself. This is just for demonstration purposes.
$url_params = [
  's'        => 'doctor',
  'page_num' => 4,
];

$paginator->page_markers($url_params);

// result:
[
  [
    'text'     => 'Previous',
    'url'      => '?s=doctor&page_num=3',
    'previous' => true,
  ],
  [
    'page_num' => 1,
    'current'  => false,
    'url'      => '?s=doctor&page_num=1',
  ],
  [
    'page_num' => 2,
    'current'  => false,
    'url'      => '?s=doctor&page_num=2',
  ],
  [
    'page_num' => 3,
    'current'  => false,
    'url'      => '?s=doctor&page_num=3',
  ],
  [
    'page_num' => 4,
    'current'  => true,
    'url'      => '?s=doctor&page_num=4',
  ],
  [
    'page_num' => 5,
    'current'  => false,
    'url'      => '?s=doctor&page_num=5',
  ],
  [
    'page_num' => 6,
    'current'  => false,
    'url'      => '?s=doctor&page_num=6',
  ],
  [
    'text'     => '...',
    'filler'   => true,
  ],
  [
    'page_num' => 25,
    'current'  => false,
    'url'      => '?s=doctor&page_num=25',
  ],
  [
    'text'     => 'Next',
    'url'      => '?s=doctor&page_num=5',
    'next'     => true,
  ],
]
```

#### Customizing pagination parameters

If the template markup is fine but you need to affect the pagination *logic* itself, you probably want the `sitka/pagination/construct` filter, so named because it controls the array passed to the `Sitka\Plugin\Paginator::__construct` method. This hook can be used to customize things like:

* the number of "nearby" or "adjacent" pages next to the current page number to display (default is 2) before a "filler" marker with a `…` is displayed
* the total page count and current page number, in case you need to override those for some reason

Here's an example of overriding the number adjacent pages rendered:

```php
add_filter('sitka/pagination/construct', function(array $ctor_args) {
  return array_merge($ctor_args, [
    'display_adjacent' => 3, // override the default of 2
  ]);
});
```

### Search Autocomplete

In addition to providing superior search results, Sitka Insights also adds search autocomplete to your search template out of the box. You don't need to do anything to make this work, although you may want to override the default [`jquery-ui-autocomplete`](https://api.jqueryui.com/autocomplete/) styles.

The only assumption this module makes about your HTML is that the search input can be found at the selector `form [name="s"]`, i.e. a form element whose `name` attribute is `"s"`. Because of how WordPress search is implemented, this assumption will hold true unless your search functionality is overriding WordPress core in an advanced way.

For the curious, this feature works by registering a custom WP REST route at `/wp-json/sitka/v2/completions` and telling `jquery-ui-autocomplete` to grab its autocomplete suggestions from that route.

### WP-CLI Custom Commands

The plugin implements WP-CLI commands for major Sitka Insights REST endpoints, such as search:

```bash
wp sitka search tacos
wp sitka s tacos # `s` is an alias for `search`
wp sitka completions
wp sitka c taco # `c` is an alias for `completions`
```

This will automatically use the credentials you've configured in the plugin settings.

Run `wp sitka --help` to list subcommands.

As with other WordPress options, you can configure the plugin options with `wp option`:

```bash
wp option get sitka_api_key
wp option get sitka_collection_id
wp option get sitka_base_uri
wp option get sitka_enabled
wp option set sitka_api_key supersecure
wp option set sitka_collection_id 12345
wp option set sitka_environment production
wp option set sitka_enabled 1
```

## Development

To build a new release use the script `./bin/create-release.sh`

Make sure all your changes are committed then run this script and follow the prompts: 

```sh
./bin/create-release.sh
```

This script will: 

* Request a new version number
* Update the version in the `sitka-insights.php` file
* Update the `composer.json` file:
  * Change the `version` value
  * Update the `dist.url` value to match the download URL from the release
* Create a tag with the version number
* Create `.zip` and `.tar.gz` archives. 
* Create a GitHub release and upload the built assets

### Prerequisites

The script requires the following tools to be installed:

- **git** - Version control
- **gh** (GitHub CLI) - For creating releases. Install from https://cli.github.com/
- **jq** - JSON processor for updating composer.json
- **zip** - For creating . zip archives
- **tar** - For creating .tar.gz archives
