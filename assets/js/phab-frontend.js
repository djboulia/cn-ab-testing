/**
 * phab-frontend.js
 *
 * Applies A/B test assignments on the page. Bucketing happens on the server
 * (GET /wp-json/phab/v1/assignments); this script only:
 *
 *  1. Keeps a stable visitor ID in a cookie.
 *  2. Stores the visitor's assignments in localStorage so returning visitors
 *     are decided instantly, and rechecks with the server once the stored
 *     answer is older than its TTL (so a stopped test stops on a later view).
 *  3. Reveals the matching variant of each A/B widget ([data-phab-flag]).
 *  4. Runs a page-level test (redirect) when phabConfig.pageTest is set.
 *  5. Records exposures: a "phab:exposure" DOM event, and — unless disabled —
 *     Heap user/event properties `exp_<key>` plus an "Experiment Viewed" event.
 *
 * Rules:
 *  - No assignment (test paused, visitor outside traffic, server slow or
 *    unreachable) → show control and record nothing.
 *  - Content never switches in the middle of a page view; a changed answer
 *    is used from the next page view.
 *
 * Public API (for custom code): window.phab.getVariant(key) → Promise<string|null>,
 * window.phab.visitorId, window.phab.refresh().
 */
(function (window, document) {
  "use strict";

  var cfg = window.phabConfig || {};
  var ENDPOINT = cfg.endpoint || "/wp-json/phab/v1/assignments";
  var COOKIE = cfg.cookieName || "phab_vid";
  var TIMEOUT_MS = cfg.timeoutMs || 2500;
  var STORE_KEY = "phab_assignments";
  var UUID_RE =
    /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
  var PARAM_EXP = "phab_exp";
  var PARAM_VARIANT = "phab_v";

  function has(obj, key) {
    return Object.prototype.hasOwnProperty.call(obj, key);
  }

  // ---------------------------------------------------------------------------
  // Visitor ID
  // ---------------------------------------------------------------------------

  function readCookie(name) {
    var m = document.cookie.match(
      new RegExp("(?:^|; )" + name.replace(/[.$?*|{}()[\]\\/+^]/g, "\\$&") + "=([^;]*)")
    );
    return m ? decodeURIComponent(m[1]) : "";
  }

  function writeCookie(name, value) {
    var parts = [
      name + "=" + encodeURIComponent(value),
      "path=/",
      "max-age=31536000",
      "SameSite=Lax",
    ];
    if (cfg.cookieDomain) parts.push("domain=" + cfg.cookieDomain);
    if (window.location.protocol === "https:") parts.push("Secure");
    document.cookie = parts.join("; ");
  }

  function newUuid() {
    var c = window.crypto;
    if (c && typeof c.randomUUID === "function") return c.randomUUID();
    var b = new Uint8Array(16);
    if (c && c.getRandomValues) {
      c.getRandomValues(b);
    } else {
      for (var i = 0; i < 16; i++) b[i] = Math.floor(Math.random() * 256);
    }
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    var h = "";
    for (var j = 0; j < 16; j++) h += (b[j] + 0x100).toString(16).slice(1);
    return (
      h.slice(0, 8) + "-" + h.slice(8, 12) + "-" + h.slice(12, 16) + "-" +
      h.slice(16, 20) + "-" + h.slice(20)
    );
  }

  function getVisitorId() {
    var id = (readCookie(COOKIE) || "").toLowerCase();
    if (!UUID_RE.test(id)) id = newUuid().toLowerCase();
    writeCookie(COOKIE, id); // (re)write to roll the one-year expiry forward
    return id;
  }

  var VID = getVisitorId();

  // ---------------------------------------------------------------------------
  // Stored assignments
  // ---------------------------------------------------------------------------

  function loadStore() {
    try {
      var s = JSON.parse(window.localStorage.getItem(STORE_KEY) || "null");
      if (s && s.vid === VID && s.experiments && typeof s.experiments === "object") {
        return s;
      }
    } catch (e) {
      /* storage blocked or corrupt: behave like a first visit */
    }
    return null;
  }

  function saveStore(s) {
    try {
      window.localStorage.setItem(STORE_KEY, JSON.stringify(s));
    } catch (e) {
      /* ignore */
    }
  }

  var store = loadStore();

  function isFresh(s) {
    return !!s && Date.now() - s.fetchedAt < (s.ttl || 0) * 1000;
  }

  var inflight = null;

  function refresh() {
    if (inflight) return inflight;
    var url =
      ENDPOINT + (ENDPOINT.indexOf("?") >= 0 ? "&" : "?") + "vid=" + encodeURIComponent(VID);
    inflight = window
      .fetch(url, { credentials: "omit", cache: "no-store" })
      .then(function (r) {
        if (!r.ok) throw new Error("HTTP " + r.status);
        return r.json();
      })
      .then(function (d) {
        if (!d || !d.experiments || typeof d.experiments !== "object") {
          throw new Error("unexpected response");
        }
        store = {
          vid: VID,
          fetchedAt: Date.now(),
          ttl: typeof d.ttl === "number" ? d.ttl : 300,
          experiments: d.experiments,
        };
        saveStore(store);
        inflight = null;
        return store;
      });
    inflight.catch(function (e) {
      inflight = null;
      if (window.console) console.warn("phab: could not load assignments:", e);
    });
    return inflight;
  }

  function refreshIfStale() {
    if (!isFresh(store)) refresh().catch(function () {});
  }

  /**
   * Answer from storage without waiting, when storage can answer.
   * @return {{decided: boolean, variant: (string|null)}}
   */
  function lookupNow(key) {
    if (store && has(store.experiments, key)) {
      return { decided: true, variant: store.experiments[key] || null };
    }
    // A fresh answer that doesn't list the key means the test isn't running.
    if (isFresh(store)) return { decided: true, variant: null };
    return { decided: false, variant: null };
  }

  /**
   * Resolve a key, waiting for the server (up to the timeout) only when
   * storage can't answer. `decided: false` means we timed out or failed.
   * @return {Promise<{decided: boolean, variant: (string|null)}>}
   */
  function resolve(key) {
    var now = lookupNow(key);
    if (now.decided) {
      refreshIfStale();
      return Promise.resolve(now);
    }
    var network = refresh().then(function (s) {
      return { decided: true, variant: has(s.experiments, key) ? s.experiments[key] || null : null };
    });
    var timeout = new Promise(function (r) {
      setTimeout(function () {
        r({ decided: false, variant: null });
      }, TIMEOUT_MS);
    });
    return Promise.race([network, timeout]).catch(function () {
      return { decided: false, variant: null };
    });
  }

  // ---------------------------------------------------------------------------
  // Exposure tracking
  // ---------------------------------------------------------------------------

  var tracked = {};

  function sendToHeap(detail, retried) {
    var heap = window.heap;
    if (heap && typeof heap.track === "function") {
      var props = {};
      props["exp_" + detail.experiment] = detail.variant;
      try {
        if (typeof heap.addUserProperties === "function") heap.addUserProperties(props);
        if (typeof heap.addEventProperties === "function") heap.addEventProperties(props);
        heap.track("Experiment Viewed", {
          experiment: detail.experiment,
          variant: detail.variant,
        });
      } catch (e) {
        if (window.console) console.warn("phab: Heap call failed:", e);
      }
      return;
    }
    // Heap may load after this script; try once more when the page has loaded.
    if (!retried) {
      if (document.readyState === "complete") {
        setTimeout(function () { sendToHeap(detail, true); }, 0);
      } else {
        window.addEventListener("load", function () { sendToHeap(detail, true); });
      }
    }
  }

  function trackExposure(key, variant) {
    if (!key || !variant || tracked[key]) return;
    tracked[key] = true;
    var detail = { experiment: key, variant: variant };
    try {
      document.dispatchEvent(new CustomEvent("phab:exposure", { detail: detail }));
    } catch (e) {
      /* old browsers without CustomEvent constructor */
    }
    if (cfg.heap !== false) sendToHeap(detail, false);
  }

  // ---------------------------------------------------------------------------
  // Page-level tests
  // ---------------------------------------------------------------------------

  var HIDE_ID = "phab-hide-page";

  function hidePage() {
    if (document.getElementById(HIDE_ID)) return;
    var style = document.createElement("style");
    style.id = HIDE_ID;
    style.textContent = "html{visibility:hidden!important}";
    (document.head || document.documentElement).appendChild(style);
  }

  function showPage() {
    var el = document.getElementById(HIDE_ID);
    if (el && el.parentNode) el.parentNode.removeChild(el);
  }

  /** Variant URL + the current query string (UTMs etc.) + our marker params. */
  function buildVariantUrl(target, key, variant) {
    var url;
    try {
      url = new URL(target, window.location.href);
    } catch (e) {
      return null;
    }
    var current = new URLSearchParams(window.location.search);
    current.forEach(function (value, name) {
      if (!url.searchParams.has(name)) url.searchParams.set(name, value);
    });
    url.searchParams.set(PARAM_EXP, key);
    url.searchParams.set(PARAM_VARIANT, variant);
    if (!url.hash && window.location.hash) url.hash = window.location.hash;
    return url.toString();
  }

  /** @return {boolean} true when redirecting. */
  function applyPageTest(test, result) {
    var variant = result.decided ? result.variant : null;
    if (variant && variant === test.variant) {
      var target = buildVariantUrl(test.url, test.experiment, variant);
      if (target) {
        window.location.replace(target);
        return true;
      }
    }
    if (variant === "control") {
      trackExposure(test.experiment, variant);
    } else if (variant && window.console) {
      console.warn(
        'phab: page test "' + test.experiment + '" assigned "' + variant +
          '", which this page does not handle; showing control.'
      );
    }
    return false;
  }

  function runPageTest(test) {
    if (!test || !test.experiment || !test.url) return;

    var now = lookupNow(test.experiment);
    if (now.decided) {
      refreshIfStale();
      applyPageTest(test, now);
      return;
    }

    hidePage();
    resolve(test.experiment).then(function (result) {
      if (!applyPageTest(test, result)) showPage();
    });
  }

  /**
   * On the variant page of a page test: record the exposure that the
   * redirect handed over, then tidy the marker params out of the URL.
   */
  function handleRedirectLanding() {
    var params;
    try {
      params = new URLSearchParams(window.location.search);
    } catch (e) {
      return;
    }
    var key = params.get(PARAM_EXP);
    var variant = params.get(PARAM_VARIANT);
    if (!key || !variant) return;

    // Only count it when this visitor really is in that variant (shared or
    // bookmarked links carry the params too).
    var now = lookupNow(key);
    if (now.decided && now.variant === variant) trackExposure(key, variant);

    params.delete(PARAM_EXP);
    params.delete(PARAM_VARIANT);
    if (window.history && window.history.replaceState) {
      var qs = params.toString();
      window.history.replaceState(
        window.history.state,
        "",
        window.location.pathname + (qs ? "?" + qs : "") + window.location.hash
      );
    }
  }

  // ---------------------------------------------------------------------------
  // Widget tests
  // ---------------------------------------------------------------------------

  function variantOf(el) {
    return el.getAttribute("data-phab-variant") || "control";
  }

  function hideEl(el) {
    el.style.visibility = "hidden";
    el.style.height = "0";
    el.style.overflow = "hidden";
  }

  function showEl(el) {
    el.style.visibility = "";
    el.style.height = "";
    el.style.overflow = "";
    el.style.display = "";
  }

  function applyWidgetGroup(key, els, result) {
    var assigned = result.decided ? result.variant : null;
    var matched = false;
    if (assigned) {
      for (var i = 0; i < els.length; i++) {
        if (variantOf(els[i]) === assigned) matched = true;
      }
      if (!matched && window.console) {
        console.warn(
          'phab: experiment "' + key + '" assigned "' + assigned +
            '" but no widget variant has that name; showing control.'
        );
      }
    }
    var show = matched ? assigned : "control";
    els.forEach(function (el) {
      if (variantOf(el) === show) {
        showEl(el);
      } else {
        el.style.display = "none";
      }
    });
    if (matched) trackExposure(key, assigned);
  }

  function runWidgetTests() {
    var groups = {};
    var nodes = document.querySelectorAll("[data-phab-flag]");
    Array.prototype.forEach.call(nodes, function (el) {
      hideEl(el);
      var key = el.getAttribute("data-phab-flag") || "";
      (groups[key] = groups[key] || []).push(el);
    });

    Object.keys(groups).forEach(function (key) {
      if (!key) {
        // Widget without an experiment key: always show control.
        applyWidgetGroup(key, groups[key], { decided: false, variant: null });
        return;
      }
      resolve(key).then(function (result) {
        applyWidgetGroup(key, groups[key], result);
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Boot
  // ---------------------------------------------------------------------------

  window.phab = {
    visitorId: VID,
    getVariant: function (key) {
      return resolve(key).then(function (r) {
        return r.decided ? r.variant : null;
      });
    },
    trackExposure: trackExposure,
    refresh: refresh,
  };

  if (cfg.pageTest) runPageTest(cfg.pageTest);

  function onReady() {
    handleRedirectLanding();
    runWidgetTests();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", onReady);
  } else {
    onReady();
  }
})(window, document);
