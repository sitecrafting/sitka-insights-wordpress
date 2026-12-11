/**
 * Sitka Insights invisible spam mitigation (Turnstile / reCAPTCHA Enterprise)
 *
 * 1. Search form submits: when a visitor focuses a search field, an invisible
 *    provider token is pre-fetched into a hidden field, so the submit itself
 *    is a normal, native submit. Visitors with a verified pass (signalled by
 *    the hint cookie) skip the provider entirely. If the token isn't ready yet,
 *    the submit is held until it is.
 * 2. Pending search pages (opened without a verified pass, e.g. from a shared
 *    link): the results are fetched from the REST endpoint with an invisible
 *    token and inserted in place, with no reload and no click.
 *
 * Written for older browsers too (no optional chaining, no build step).
 */
(function () {
  'use strict';

  var config = window.sitkaSpamMitigation;
  if (!config || !config.siteKey || !config.type) {
    return;
  }

  // Treat tokens as stale a little before the providers expire them
  // (reCAPTCHA: 2 minutes, Turnstile: 5 minutes).
  var TOKEN_MAX_AGE = config.type === 'turnstile' ? 270000 : 100000;
  var PROVIDER_TIMEOUT = 15000;
  var MAX_REFRESHES = 4;
  var BUSY_SAFETY_TIMEOUT = 20000;

  /* ---------------------------------------------------------------------- */
  /* Debug logging (only when the plugin's Debug Mode setting is on)        */
  /* ---------------------------------------------------------------------- */

  var DEBUG = !!config.debug && config.debug !== '0';

  function since() {
    return Math.round(window.performance && performance.now ? performance.now() : 0);
  }

  // log('info' | 'warn' | 'error', message, optional details)
  function log(level, message, details) {
    if (!DEBUG || !window.console) {
      return;
    }
    var fn = console[level] || console.log;
    var line = '[Sitka +' + since() + 'ms] ' + message;
    if (details === undefined) {
      fn.call(console, line);
    } else {
      fn.call(console, line, details);
    }
  }

  function shortToken(token) {
    return token ? String(token).slice(0, 12) + '\u2026 (' + String(token).length + ' chars)' : '(none)';
  }

  function formLabel(form) {
    if (!form || !form.getAttribute) {
      return '(no form)';
    }
    var field = form.querySelector(config.fieldSelector);
    return (form.id ? 'form#' + form.id : 'form') +
      (field ? ' [' + field.getAttribute('name') + ']' : '') +
      ' \u2192 ' + (form.getAttribute('action') || '(same page)');
  }

  /* ---------------------------------------------------------------------- */
  /* Helpers                                                                */
  /* ---------------------------------------------------------------------- */

  function readCookie(name) {
    var parts = document.cookie ? document.cookie.split('; ') : [];
    for (var i = 0; i < parts.length; i++) {
      var eq = parts[i].indexOf('=');
      if (parts[i].slice(0, eq) === name) {
        return decodeURIComponent(parts[i].slice(eq + 1));
      }
    }
    return '';
  }

  // The hint cookie only says "you probably hold a verified pass, skip the
  // token". The server never trusts it: it checks the HttpOnly pass cookie.
  function hasFreshHint(context) {
    var raw = readCookie(config.hintCookie);
    var expires = parseInt(raw, 10);
    var fresh = expires > 0 && expires * 1000 - Date.now() > 60000;

    if (!raw) {
      log('info', 'Hint cookie check (' + context + '): "' + config.hintCookie + '" absent \u2192 token needed');
    } else {
      log('info', 'Hint cookie check (' + context + '): "' + config.hintCookie + '" ' +
        (fresh ? 'fresh' : 'stale') + ', expires ' + new Date(expires * 1000).toLocaleString() +
        ' (' + Math.round((expires * 1000 - Date.now()) / 60000) + ' min left)' +
        (fresh ? ' \u2192 skip token, server checks the HttpOnly pass cookie' : ' \u2192 token needed'));
    }

    return fresh;
  }

  function isSearchForm(form) {
    return !!(form && form.tagName === 'FORM' && form.querySelector(config.fieldSelector));
  }

  function searchForms() {
    var forms = [];
    var fields = document.querySelectorAll(config.fieldSelector);
    for (var i = 0; i < fields.length; i++) {
      if (fields[i].form && forms.indexOf(fields[i].form) === -1) {
        forms.push(fields[i].form);
      }
    }
    return forms;
  }

  function submitButtons(form) {
    return form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');
  }

  function queryParams() {
    var params = {};
    var search = window.location.search.replace(/^\?/, '');
    if (!search) {
      return params;
    }
    search.split('&').forEach(function (pair) {
      var eq = pair.indexOf('=');
      var key = eq === -1 ? pair : pair.slice(0, eq);
      var value = eq === -1 ? '' : pair.slice(eq + 1);
      try {
        params[decodeURIComponent(key.replace(/\+/g, ' '))] = decodeURIComponent(value.replace(/\+/g, ' '));
      } catch (e) {
        // ignore malformed pairs
      }
    });
    return params;
  }

  function onReady(fn) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', fn);
    } else {
      fn();
    }
  }

  /* ---------------------------------------------------------------------- */
  /* Screen reader announcements                                            */
  /* ---------------------------------------------------------------------- */

  var globalStatus = null;

  // A polite live region must exist (empty) before messages are put in it.
  function ensureGlobalStatus() {
    if (!globalStatus) {
      globalStatus = document.createElement('div');
      globalStatus.className = 'sitka-visually-hidden';
      globalStatus.setAttribute('role', 'status');
      globalStatus.setAttribute('aria-live', 'polite');
      document.body.appendChild(globalStatus);
    }
    return globalStatus;
  }

  function announce(region, message) {
    if (!region || !message) {
      return;
    }
    region.textContent = '';
    // A short delay makes repeated messages reliably re-announced.
    setTimeout(function () {
      region.textContent = message;
    }, 100);
  }

  /* ---------------------------------------------------------------------- */
  /* Provider loading and tokens                                            */
  /* ---------------------------------------------------------------------- */

  var providerPromise = null;

  function loadProvider() {
    if (providerPromise) {
      return providerPromise;
    }

    var started = since();

    providerPromise = new Promise(function (resolve, reject) {
      var timer = setTimeout(function () {
        log('error', 'Provider script timed out after ' + PROVIDER_TIMEOUT + 'ms');
        reject(new Error('Sitka: spam mitigation provider timed out'));
      }, PROVIDER_TIMEOUT);

      var done = function () {
        clearTimeout(timer);
        log('info', 'Provider (' + config.type + ') loaded and ready in ' + (since() - started) + 'ms');
        resolve();
      };

      var script = document.createElement('script');
      script.async = true;
      script.onerror = function () {
        clearTimeout(timer);
        log('error', 'Provider script failed to load (blocked by an extension, firewall, or CSP?)', script.src);
        reject(new Error('Sitka: spam mitigation provider failed to load'));
      };

      if (config.type === 'recaptcha') {
        script.src = 'https://www.google.com/recaptcha/enterprise.js?render=' + encodeURIComponent(config.siteKey);
        script.onload = function () {
          if (!window.grecaptcha || !window.grecaptcha.enterprise) {
            clearTimeout(timer);
            log('error', 'reCAPTCHA script loaded but grecaptcha.enterprise is missing');
            reject(new Error('Sitka: reCAPTCHA Enterprise unavailable'));
            return;
          }
          window.grecaptcha.enterprise.ready(done);
        };
      } else {
        window.sitkaTurnstileOnload = done;
        script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=sitkaTurnstileOnload';
      }

      log('info', 'Loading provider script', script.src);
      document.head.appendChild(script);
    });

    // Allow a later attempt after a failure (e.g. a flaky network).
    providerPromise.catch(function () {
      providerPromise = null;
    });

    return providerPromise;
  }

  function turnstileContainer(form) {
    var container = form.querySelector('.sitka-turnstile');
    if (!container) {
      container = document.createElement('div');
      container.className = 'sitka-turnstile';
      // Keep any (rare) interactive challenge before the submit button in
      // reading and focus order.
      var button = submitButtons(form)[0];
      if (button && button.parentNode) {
        button.parentNode.insertBefore(container, button);
      } else {
        form.appendChild(container);
      }
    }
    return container;
  }

  function getTurnstileToken(form) {
    return new Promise(function (resolve, reject) {
      var container = turnstileContainer(form);
      var started = since();
      container.sitkaPending = { resolve: resolve, reject: reject };

      var settle = function (method, value) {
        var pending = container.sitkaPending;
        container.sitkaPending = null;
        if (pending) {
          pending[method](value);
        }
      };

      if (container.sitkaWidgetId === undefined) {
        container.sitkaWidgetId = window.turnstile.render(container, {
          sitekey: config.siteKey,
          action: config.action,
          execution: 'execute',
          appearance: 'interaction-only',
          size: 'flexible',
          // Never let Turnstile add its own field to the (GET) form.
          'response-field': false,
          'refresh-expired': 'manual',
          callback: function (token) {
            log('info', 'Turnstile callback: token received in ' + (since() - started) + 'ms', shortToken(token));
            settle('resolve', token);
          },
          'error-callback': function (code) {
            log('error', 'Turnstile error-callback, code ' + code + ' (see developers.cloudflare.com/turnstile/troubleshooting/client-side-errors/)');
            settle('reject', new Error('Sitka: Turnstile error ' + code));
          },
          'timeout-callback': function () {
            log('warn', 'Turnstile timeout-callback: interactive challenge was not completed in time');
            settle('reject', new Error('Sitka: Turnstile challenge timed out'));
          },
          'before-interactive-callback': function () {
            log('warn', 'Turnstile is showing an interactive challenge to this visitor');
          }
        });
        log('info', 'Turnstile widget rendered (id ' + container.sitkaWidgetId + ') in ' + formLabel(form));
      } else {
        window.turnstile.reset(container.sitkaWidgetId);
        log('info', 'Turnstile widget reset (id ' + container.sitkaWidgetId + ')');
      }

      log('info', 'Turnstile execute() called');
      window.turnstile.execute(container);
    });
  }

  // One in-flight token request per form.
  function getToken(form) {
    if (form.sitkaTokenPromise) {
      return form.sitkaTokenPromise;
    }

    var promise = loadProvider().then(function () {
      if (config.type === 'recaptcha') {
        var started = since();
        log('info', 'reCAPTCHA execute() called (action "' + config.action + '")');
        return Promise.resolve(window.grecaptcha.enterprise.execute(config.siteKey, { action: config.action }))
          .then(function (token) {
            log('info', 'reCAPTCHA token received in ' + (since() - started) + 'ms', shortToken(token));
            return token;
          });
      }
      return getTurnstileToken(form);
    });

    promise.then(null, function (error) {
      log('error', 'Token request failed for ' + formLabel(form), error);
    });

    form.sitkaTokenPromise = promise;
    var clear = function () {
      form.sitkaTokenPromise = null;
    };
    promise.then(clear, clear);

    return promise;
  }

  function tokenInput(form) {
    return form.querySelector('input[name="' + config.tokenParam + '"]');
  }

  function setToken(form, token) {
    var input = tokenInput(form);
    if (!input) {
      input = document.createElement('input');
      input.type = 'hidden';
      input.name = config.tokenParam;
      form.appendChild(input);
    }
    input.value = token;
    input.setAttribute('data-sitka-time', String(Date.now()));
    log('info', 'Token stored in hidden field "' + config.tokenParam + '" of ' + formLabel(form), shortToken(token));
  }

  function clearToken(form) {
    var input = tokenInput(form);
    if (input && input.parentNode) {
      input.parentNode.removeChild(input);
      log('info', 'Token cleared from ' + formLabel(form));
    }
  }

  function hasFreshToken(form) {
    var input = tokenInput(form);
    if (!input || !input.value) {
      return false;
    }
    var age = Date.now() - parseInt(input.getAttribute('data-sitka-time'), 10);
    return age < TOKEN_MAX_AGE;
  }

  /* ---------------------------------------------------------------------- */
  /* Pre-fetching tokens for search forms                                   */
  /* ---------------------------------------------------------------------- */

  function scheduleRefresh(form) {
    clearTimeout(form.sitkaRefreshTimer);
    if ((form.sitkaRefreshes || 0) >= MAX_REFRESHES) {
      return;
    }
    log('info', 'Token refresh scheduled in ' + Math.round(TOKEN_MAX_AGE / 1000) + 's (refresh ' +
      ((form.sitkaRefreshes || 0) + 1) + ' of ' + MAX_REFRESHES + ')');
    form.sitkaRefreshTimer = setTimeout(function () {
      form.sitkaRefreshes = (form.sitkaRefreshes || 0) + 1;
      log('info', 'Token refresh fired (token about to expire)' +
        (document.visibilityState === 'hidden' ? '; tab hidden, will fetch again on next focus' : ''));
      clearToken(form);
      if (document.visibilityState !== 'hidden') {
        prefetch(form);
      }
    }, TOKEN_MAX_AGE);
  }

  function prefetch(form) {
    if (form.sitkaBusy) {
      log('info', 'Prefetch skipped: form is busy submitting');
      return;
    }
    if (hasFreshHint('prefetch')) {
      log('info', 'Prefetch skipped: verified pass (hint cookie) is fresh');
      return;
    }
    if (hasFreshToken(form)) {
      log('info', 'Prefetch skipped: form already has a fresh token');
      return;
    }
    if (form.sitkaTokenPromise) {
      log('info', 'Prefetch skipped: a token request is already in flight');
      return;
    }
    log('info', 'Prefetching token for ' + formLabel(form));
    getToken(form).then(function (token) {
      setToken(form, token);
      scheduleRefresh(form);
    }, function () {
      // Ignore: the submit handler tries again, and the results page falls
      // back to its own check if that fails too.
    });
  }

  document.addEventListener('focusin', function (event) {
    var target = event.target;
    if (target && target.form && target.matches && target.matches(config.fieldSelector)) {
      log('info', 'Search field focused in ' + formLabel(target.form));
      target.form.sitkaRefreshes = 0;
      prefetch(target.form);
    }
  });

  /* ---------------------------------------------------------------------- */
  /* Submitting search forms                                                */
  /* ---------------------------------------------------------------------- */

  // While a search is being verified or the results page is loading, the
  // submit button is aria-disabled (it stays focusable, unlike the native
  // disabled attribute) and further submits are ignored.
  function setBusy(form, busy) {
    form.sitkaBusy = busy;
    clearTimeout(form.sitkaBusyTimer);

    var buttons = submitButtons(form);
    for (var i = 0; i < buttons.length; i++) {
      if (busy) {
        buttons[i].setAttribute('aria-disabled', 'true');
      } else {
        buttons[i].removeAttribute('aria-disabled');
      }
    }

    log('info', (busy ? 'Busy: aria-disabled set on ' : 'Not busy: aria-disabled cleared on ') +
      buttons.length + ' submit button(s) in ' + formLabel(form));

    if (busy) {
      // Safety net in case navigation never happens (e.g. target="_blank").
      form.sitkaBusyTimer = setTimeout(function () {
        log('warn', 'Busy safety timeout: no navigation after ' + BUSY_SAFETY_TIMEOUT + 'ms, re-enabling the form');
        setBusy(form, false);
      }, BUSY_SAFETY_TIMEOUT);
    }
  }

  function nativeSubmit(form) {
    // Bypasses submit listeners (including this one), so analytics and other
    // handlers see exactly one submit event: the original one.
    HTMLFormElement.prototype.submit.call(form);
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!isSearchForm(form)) {
      return;
    }

    log('info', 'Search submitted from ' + formLabel(form));

    if (form.sitkaBusy) {
      log('info', 'Submit ignored: this search is already being verified/submitted');
      event.preventDefault();
      return;
    }

    // Another script is handling this submit; stay out of its way.
    if (event.defaultPrevented) {
      log('warn', 'Submit left alone: another script called preventDefault() on it');
      return;
    }

    clearTimeout(form.sitkaRefreshTimer);

    // Verified pass (sent automatically as an HttpOnly cookie): no token.
    if (hasFreshHint('submit')) {
      log('info', 'Submit path: native submit using the verified pass cookie (no token)');
      clearToken(form);
      setBusy(form, true);
      return;
    }

    // Pre-fetched token already in the form: plain native submit.
    if (hasFreshToken(form)) {
      var input = tokenInput(form);
      log('info', 'Submit path: native submit with pre-fetched token (age ' +
        Math.round((Date.now() - parseInt(input.getAttribute('data-sitka-time'), 10)) / 1000) + 's)',
        shortToken(input.value));
      setBusy(form, true);
      return;
    }

    // Token not ready yet: hold the submit until it is.
    log('info', 'Submit path: held, waiting for a token');
    event.preventDefault();
    setBusy(form, true);
    announce(ensureGlobalStatus(), config.i18n.verifying);

    clearToken(form);
    getToken(form).then(function (token) {
      setToken(form, token);
      log('info', 'Resubmitting with token (native form.submit())');
    }, function () {
      // Submit anyway; the results page runs its own check and shows a
      // clear message if verification still isn't possible.
      log('warn', 'No token available; submitting without one (results page will run its own check)');
      clearToken(form);
    }).then(function () {
      nativeSubmit(form);
    });
  });

  // Coming Back to a page restored from the back/forward cache: reset state,
  // since any token in the form has already been used.
  window.addEventListener('pageshow', function (event) {
    if (!event.persisted) {
      return;
    }
    log('info', 'Page restored from back/forward cache: resetting search forms');
    searchForms().forEach(function (form) {
      setBusy(form, false);
      clearToken(form);
      clearTimeout(form.sitkaRefreshTimer);
    });
  });

  /* ---------------------------------------------------------------------- */
  /* Pending search pages: load results in place                            */
  /* ---------------------------------------------------------------------- */

  // Scripts inserted via innerHTML don't run; re-create them so templates'
  // inline scripts (e.g. AI feedback) work.
  function runScripts(container) {
    var scripts = container.querySelectorAll('script');
    for (var i = 0; i < scripts.length; i++) {
      var old = scripts[i];
      var fresh = document.createElement('script');
      for (var j = 0; j < old.attributes.length; j++) {
        fresh.setAttribute(old.attributes[j].name, old.attributes[j].value);
      }
      fresh.text = old.text;
      old.parentNode.replaceChild(fresh, old);
    }
  }

  function swapContent(content, html) {
    // Don't throw away anything the visitor typed or where they are.
    var field = content.querySelector('input[name="sitka_search"]');
    var keep = null;
    if (field && (document.activeElement === field || field.value !== field.defaultValue)) {
      keep = {
        value: field.value,
        focused: document.activeElement === field,
        start: field.selectionStart,
        end: field.selectionEnd
      };
    }

    content.innerHTML = html;
    runScripts(content);

    if (keep) {
      var replacement = content.querySelector('input[name="sitka_search"]');
      if (replacement) {
        replacement.value = keep.value;
        if (keep.focused) {
          replacement.focus();
          try {
            replacement.setSelectionRange(keep.start, keep.end);
          } catch (e) {
            // not all input types support selection
          }
        }
      }
    }
  }

  function showFailure(shell, content, status, debug) {
    content.setAttribute('aria-busy', 'false');

    var box = document.createElement('div');
    box.className = 'sitka-search-verification-failed';

    var heading = document.createElement('h2');
    heading.textContent = config.i18n.failedHeading;
    box.appendChild(heading);

    var body = document.createElement('p');
    body.textContent = config.i18n.failedBody;
    box.appendChild(body);

    if (debug) {
      var detail = document.createElement('p');
      detail.className = 'sitka-search-verification-debug';
      detail.textContent = debug;
      box.appendChild(detail);
    }

    var retry = document.createElement('button');
    retry.type = 'button';
    retry.className = 'btn sitka-search-retry';
    retry.textContent = config.i18n.retry;
    retry.addEventListener('click', function () {
      // The retry button is about to disappear; keep focus somewhere useful.
      var field = content.querySelector('input[name="sitka_search"]');
      if (field) {
        field.focus();
      }
      box.parentNode.replaceChild(loadingPlaceholder(), box);
      loadPending(shell);
    });
    box.appendChild(retry);

    var loading = content.querySelector('[data-sitka-search-loading]');
    if (loading && loading.parentNode) {
      loading.parentNode.replaceChild(box, loading);
    } else {
      content.appendChild(box);
    }

    announce(status, config.i18n.failedHeading + '. ' + config.i18n.failedBody);
  }

  function loadingPlaceholder() {
    var p = document.createElement('p');
    p.className = 'sitka-search-loading';
    p.setAttribute('data-sitka-search-loading', '');
    p.textContent = config.i18n.loading;
    return p;
  }

  function loadPending(shell) {
    var content = shell.querySelector('[data-sitka-search-content]');
    var status = shell.querySelector('[data-sitka-search-status]');
    var form = content.querySelector('form') || content;

    content.setAttribute('aria-busy', 'true');
    announce(status, config.i18n.loading);

    var params = queryParams();
    log('info', 'Pending page: no verified pass on the server; loading results in place for "' +
      (params.sitka_search || '') + '" (page id ' + shell.getAttribute('data-page-id') + ')');

    getToken(form).then(function (token) {
      log('info', 'POST ' + config.endpoint, { token: shortToken(token), params: params });
      return fetch(config.endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json'
        },
        body: JSON.stringify({
          token: token,
          page_id: parseInt(shell.getAttribute('data-page-id'), 10) || 0,
          params: params
        })
      }).then(function (res) {
        log(res.ok ? 'info' : 'warn', 'Endpoint responded HTTP ' + res.status);
        return res.json().then(function (body) {
          if (!res.ok || !body || !body.success) {
            if (body && typeof body === 'object') {
              body.httpStatus = res.status;
            }
            throw body || {};
          }
          return body;
        });
      });
    }).then(function (body) {
      log('info', 'Results loaded in place: ' + body.summary);
      hasFreshHint('after endpoint response, expecting new cookies');
      swapContent(content, body.html);
      content.setAttribute('aria-busy', 'false');
      announce(status, body.summary);
    }).catch(function (error) {
      log('error', 'Loading results in place failed', {
        httpStatus: error && error.httpStatus,
        code: error && error.code,
        debug: error && error.debug,
        error: error instanceof Error ? error.message : undefined
      });
      showFailure(shell, content, status, error && error.debug);
    });
  }

  onReady(function () {
    ensureGlobalStatus();

    log('info', 'Spam mitigation debug logging on (turn off with the Debug Mode setting)', {
      provider: config.type,
      siteKey: config.siteKey,
      fieldSelector: config.fieldSelector,
      searchForms: searchForms().length,
      endpoint: config.endpoint,
      hintCookie: config.hintCookie
    });
    hasFreshHint('page load');

    var shells = document.querySelectorAll('[data-sitka-search-pending]');
    for (var i = 0; i < shells.length; i++) {
      loadPending(shells[i]);
    }
  });
})();
