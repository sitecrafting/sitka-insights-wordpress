# Setting up reCAPTCHA Enterprise for testing

How to create reCAPTCHA Enterprise test keys for the Sitka Insights plugin's spam mitigation, then check that searches pass or are blocked as expected.

reCAPTCHA Enterprise has no public "always pass" keys like Cloudflare Turnstile's `1x00000000000000000000AA`. Instead, you create your own keys with a **fixed testing score**. Every token from such a key gets that score, so one key can always pass and another always fail. The Google Cloud Console can't set a testing score, so these steps use the `gcloud` command-line tool.

**Before you start:**

* **Google Cloud project:** you need access to a work Google Cloud project, or permission to create one.
* **Cloud CLI:** `gcloud` is already installed on this Mac with `brew install --cask google-cloud-sdk`. On another machine, install it first.

## 1. Sign in

```sh
gcloud auth login
```

This opens a browser to approve your Google account. Use your work account.

## 2. Pick (or create) a project and enable the APIs

```sh
gcloud projects list                         # see projects you can use
gcloud config set project YOUR_PROJECT_ID    # use an existing project
# or create one:
# gcloud projects create sitka-recaptcha-test
# gcloud config set project sitka-recaptcha-test

gcloud services enable recaptchaenterprise.googleapis.com apikeys.googleapis.com
```

The project ID goes into the plugin's **Project ID** field. Project IDs are unique across all of Google Cloud, so a new one may need a different name.

## 3. Create test site keys with fixed scores

```sh
gcloud recaptcha keys create --web --integration-type=score \
  --display-name="Sitka test: always human" \
  --domains=my-wp-site.lndo.site --testing-score=1.0

gcloud recaptcha keys create --web --integration-type=score \
  --display-name="Sitka test: always bot" \
  --domains=my-wp-site.lndo.site --testing-score=0.0
```

* **Site key:** each command prints a name like `projects/…/keys/6Lc…`. The last part, `6Lc…`, is the **Site Key**. To see the keys again, run `gcloud recaptcha keys list`.
* **Domains:** `--domains` must match the site you test on. Separate several with commas, for example `--domains=my-wp-site.lndo.site,staging.example.com`.
* **Scores near the cutoff:** `--testing-score` accepts any value from 0.0 to 1.0. To test right at the plugin's cutoff (0.5), make extra keys with scores such as 0.3 and 0.7.

## 4. Create an API key limited to reCAPTCHA

```sh
gcloud services api-keys create --display-name="Sitka test" \
  --api-target=service=recaptchaenterprise.googleapis.com
```

The output includes a `keyString`, which goes into the plugin's **API Key / Secret** field. Treat it like a password: don't commit it or paste it into tickets or chat.

## 5. Enter the keys in WordPress

Go to **Settings → Sitka Insights → Spam Mitigation** and fill in:

| Field | Value |
|---|---|
| Mitigation Type | reCAPTCHA Enterprise |
| Site Key | the "always human" `6Lc…` key from step 3 |
| Project ID | the project ID from step 2 |
| API Key / Secret | the `keyString` from step 4 |

Also set **Debug Mode** to Enable while testing.

## 6. Test

Watch the server log from the **WordPress site root**, not the plugin folder, because the plugin folder has its own `.lando.yml`:

```sh
cd /Users/kramercanfield/Sites/accessibility_wp_site
lando logs -s appserver | grep "Sitka spam"
```

1. **Pass:** with the "always human" key, search in a new private window. Results should load. The log should show `reCAPTCHA score 1.0 (threshold 0.5, passed)`. The browser console shows `[Sitka …]` lines for each step.
2. **Fail:** switch the Site Key to the "always bot" key, save, and search in a **new** private window. This needs a new window because the 12-hour pass cookie from step 1 would otherwise skip the check. The search should be blocked, and the log should show a score of 0.0.

When you're done, set Debug Mode back to Disable.

## Troubleshooting

* **"Invalid key type":** the key is a checkbox key, or it came from the old v2/v3 console at `google.com/recaptcha/admin`. Create score-based keys as in step 3.
* **Hostname rejected:** the site's domain isn't in the key's `--domains`. Update the domain list for the key, or create a new key.
* **"API not enabled" or permission errors:** rerun the `gcloud services enable` command from step 2, and check that your account has access to the project.

## Notes on scores and billing

* **Billing:** basic use is free, so testing doesn't need billing. Without billing, real (non-test) keys only return 0.1, 0.3, 0.7 or 0.9. The plugin's 0.5 cutoff (`RECAPTCHA_SCORE_THRESHOLD` in `wp-api.php`) therefore passes 0.7 and up.
* **Early scores:** Google warns that scores on staging and in the first 7 days after setup can differ from long-term production scores. Tune the cutoff with production traffic, using the scores Debug Mode writes to the log.

## References

* [reCAPTCHA FAQ: testing keys](https://docs.cloud.google.com/recaptcha/docs/faq)
* [TestingOptions API reference](https://docs.cloud.google.com/php/docs/reference/cloud-recaptcha-enterprise/latest/V1.TestingOptions)
* [Interpret assessments for websites](https://docs.cloud.google.com/recaptcha/docs/interpret-assessment-website)



notes


- Mitigation Type: reCAPTCHA Enterprise
- Site Key: 6LdYoUQuAAAAAGZK9d8vajQ1PaxbWOJZlb91xjMR (always passes), or 6Lffj0QuAAAAANyCrXiFKUQz_vG4ofV_LFZoupSl to test blocking
- Project ID: stellar-fx-517322-e4
- API Key / Secret: the output of gcloud services api-keys get-key-string c45fef64-10fa-49cc-90f9-cbfd06c4f115

Saving overwrites your Turnstile Site Key and Secret, so keep the Turnstile test keys handy (1x00000000000000000000AA / 1x0000000000000000000000000000000AA) in case you switch back. When you're ready to test, use a new private window each time and run lando logs -s appserver | grep "Sitka spam" from the site root to see the scores.
