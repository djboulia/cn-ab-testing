# CN A/B Testing for Elementor

Run A/B tests on Elementor widgets, sections and full pages. Visitors are bucketed on the server by this plugin, browsers remember each visitor's assignment, and exposures are sent to Heap (or any analytics tool) for measuring results. No third-party experiment service is needed.

> Version 2.0 replaces the PostHog integration. Experiments are now defined in WordPress (Settings → A/B Testing) or supplied by other code through a filter.

---

## Requirements

- WordPress 6.0+
- Elementor (free) 3.10+ for the widget and page tests
- Heap installed on the site, if you want exposures sent to Heap

---

## Installation

1. Copy the plugin folder into `wp-content/plugins/cn-ab-testing/`.
2. Activate **CN A/B Testing for Elementor** in _Plugins → Installed Plugins_.
3. Go to **Settings → A/B Testing** and add an experiment.

---

## How it works

```
Browser / app                          WordPress
─────────────                          ─────────
cnab_vid cookie (visitor UUID)  ──►  GET /wp-json/cnab/v1/assignments?vid=<uuid>
                                      bucket visitor into every active experiment
stored in localStorage          ◄──  { "experiments": { "donate_cta": "test" }, "ttl": 300 }
show variant, record exposure
```

1. **Visitor ID.** `cnab-frontend.js` gives each visitor a random UUID in the `cnab_vid` cookie (one year, renewed on each visit).
2. **Bucketing on the server.** The REST endpoint assigns the visitor to a variant of every active experiment. The assignment is deterministic, so the same visitor always gets the same variant. Nothing is stored on the server.
3. **Stored in the browser.** The answer is kept in `localStorage`, so returning visitors are decided instantly. Once it's older than the TTL (default 5 minutes), the script rechecks in the background, so pausing a test takes effect on a later page view. Content never switches in the middle of a page view.
4. **First visit.** The script waits for the endpoint, up to 2.5 seconds. On timeout or error the visitor sees control, and nothing is recorded or stored.
5. **Exposure.** When a visitor actually sees a variant, the script dispatches a `cnab:exposure` DOM event and, unless disabled, calls Heap:
   - `heap.addUserProperties({ exp_<key>: <variant> })`
   - `heap.addEventProperties({ exp_<key>: <variant> })`
   - `heap.track('Experiment Viewed', { experiment: <key>, variant: <variant> })`

6. **Heap property cleanup.** Heap keeps event properties in a cookie across sessions until they are removed, and silently drops all of them past about 4 KB. So once an experiment is paused or removed, the script calls `heap.removeEventProperty('exp_<key>')` for it. Analyze results from the `Experiment Viewed` event (see below), not from `exp_<key>` event properties.

Pages stay fully cacheable: the HTML is identical for every visitor, and only the endpoint response is per-visitor (it sends `Cache-Control: private, no-store`).

### Bucketing

The bucketing uses the same hash scheme as PostHog feature flags, with two independent hashes per experiment:

- **Traffic:** `hash(key, vid) < traffic%` decides whether the visitor is in the experiment at all.
- **Variant:** `hash(key, vid, "variant")` picks a variant from weighted ranges.

`hash` is `sha1("{key}.{vid}{salt}")`, first 15 hex digits, divided by `0xFFFFFFFFFFFFFFF`.

Because the two hashes are independent, raising traffic (e.g. 10% → 50%) only adds visitors. Nobody already in the test changes variant. **Don't change variant weights while a test is running.** That does move people between variants.

---

## Defining experiments

### Settings → A/B Testing

Each experiment has its own card:

| Field | Meaning |
| --- | --- |
| **Experiment key** | Used by widgets and page tests (lowercase letters, numbers, `_` and `-`). Fixed once saved, since changing it would re-bucket visitors and unlink widgets. The card shows how many widgets and page tests use it. |
| **Status** | `Active` experiments are served. `Paused` ones are not (everyone sees control, nothing is recorded). New experiments start paused. |
| **Visitors in experiment** | Percentage of visitors included. Visitors left out see control and are not counted. |
| **Variants** | One row per variant, with a name and a **share of visitors** (%). The first row is always `control`. **+ Add variant** and **Split evenly** help set shares, and the running **Total** turns red if the shares don't add up to 100%. With two variants, changing one share sets the other automatically. |

**Measuring results** (on each card):

- **Goal:** the Heap event that counts as success, e.g. `Goal: Donation completed`.
- **Started on:** filled in automatically the first time the experiment is set to Active. Edit it if you restart a test. The card shows how many days the test has been running.
- **Heap report link:** paste the saved Heap report's URL to get a **View results in Heap** button.
- **How to check results in Heap:** step-by-step instructions filled in with this experiment's key, goal, start date and expected split. It's open until a report link is saved.

**Remove** marks an experiment for removal when you save (**Undo remove** reverses it). If shares don't add up to 100% when you save, they're applied in proportion and a notice says so.

General settings:

- **Send exposures to Heap:** on by default.
- **Recheck interval:** the TTL in seconds (default 300). `0` checks on every page view.

### From code (e.g. a feature-flag plugin)

```php
add_filter('cnab_experiments', function (array $experiments) {
    $experiments['donate_cta'] = [
        'key'      => 'donate_cta',
        'status'   => 'active',
        'traffic'  => 100,
        'variants' => [
            ['key' => 'control', 'weight' => 50],
            ['key' => 'test',    'weight' => 50],
        ],
    ];
    return $experiments;
});
```

Filtered entries are validated the same way as ones entered in the admin. Optional `goal`, `started_at` (`Y-m-d`) and `report_url` keys are shown to people analyzing results.

---

## Widget A/B tests (section/widget level)

1. In the Elementor editor, search for **A/B Test** (under the _A/B Testing_ category) and drag it onto the canvas.
2. In the **Experiment** panel, choose the experiment from the **Experiment** dropdown. It lists every experiment set up under Settings → A/B Testing, with its variants in brackets, and marks paused ones.
3. Build the control content in the first variant and the test content in the second.
4. The second variant's **name** is its variant key and must match a variant in the experiment (default `test`).

The editor preview shows a warning when no experiment is chosen, when the experiment isn't set up or is paused, or when the second variant's name doesn't match any of the experiment's variants.

5. **Count Exposure When:** with **Shown on the page** (the default), the exposure is recorded as soon as the variant is revealed. Choose **Scrolled into view** for tests below the fold. The exposure is then recorded only once the variant is at least half visible (or fills half the screen), so visitors who never scroll that far aren't counted. That makes real differences easier to detect.

Both variants are in the HTML but hidden. The script reveals the one the visitor is assigned and removes the other. If the assigned variant doesn't match any widget variant, control is shown and nothing is recorded (a warning is logged to the console).

## Page-level A/B tests (redirect)

1. Create the variant page (B) as a normal page.
2. Edit the control page (A) in the regular WordPress editor (not Elementor) and fill in the **A/B Page Test** box in the sidebar:
   - **Experiment:** choose from the experiments set up under Settings → A/B Testing.
   - **Redirect visitors in variant:** lists that experiment's variants other than control, e.g. `test`.
   - **Variant Page URL:** the B page
3. Update the page.

Visitors assigned the variant key are sent to the B page with `location.replace()`. The current query string (UTM parameters, etc.) is carried over.

- Returning visitors are redirected before the page paints.
- On a first visit, page A is hidden until the assignment arrives, up to 2.5 seconds.
- The exposure is recorded on page B, using marker parameters (`cnab_exp`, `cnab_v`) that are removed from the address bar straight away.
- Visitors who open a shared B link without being assigned to B are not counted.

---

## REST API (for external and mobile apps)

```
GET /wp-json/cnab/v1/assignments?vid=<uuid>

200 {
  "vid": "3f2a9c1e-7b4d-4c2a-9e1f-0a1b2c3d4e5f",
  "experiments": { "donate_cta": "test", "hero_test": null },
  "ttl": 300
}
```

- Lists every active experiment. `null` means the visitor is outside the traffic allocation: show control and record nothing.
- Paused or unknown experiments are not listed.
- `vid` is any UUID the client keeps per visitor. Web clients use the `cnab_vid` cookie; mobile apps should generate one on install and keep it. If it's missing or invalid, the endpoint generates one and returns it.
- Cache the response for `ttl` seconds. Show the stored answer immediately, and recheck in the background once it has expired.
- Cross-origin requests are allowed by WordPress's default REST CORS handling. Make sure your CDN never caches `/wp-json/cnab/*`.

Recommended client behavior matches `assets/js/cnab-frontend.js`: send the same Heap property and event names (`exp_<key>`, `Experiment Viewed`) so one Heap report covers every platform.

### JavaScript API on the site

```js
cnab.getVariant('donate_cta').then(function (variant) { /* 'control' | 'test' | null */ });
cnab.trackExposure('donate_cta', 'test');   // only if you render the variant yourself
document.addEventListener('cnab:exposure', function (e) { /* e.detail.experiment, e.detail.variant */ });
```

### Hooks

| Hook | Purpose |
| --- | --- |
| `cnab_experiments` (filter) | Add, replace or remove experiment definitions. |
| `cnab_assignments` (filter) | Adjust a visitor's assignments before they are returned, e.g. force a variant for QA or exclude internal traffic (set to `null`). Receives `$assignments, $visitor_id`. |
| `cnab_frontend_config` (filter) | Adjust `window.cnabConfig` (endpoint, `timeoutMs`, `heap`; optionally `cookieDomain`, e.g. `.example.org`, to share the visitor ID with subdomains, which isn't needed when everything is served from one hostname). |

---

## Measuring results in Heap

### Name your goal elements

Give the element you're measuring (e.g. the donate button) the **same stable name in every variant**, so one Heap event definition matches it whatever the variant changes:

- Elementor Pro: Advanced → **Attributes**, e.g. `data-heap|donate-cta`. Define the Heap event with the selector `[data-heap="donate-cta"]`.
- Elementor free: Advanced → **CSS Classes**, e.g. `goal-donate-cta`. Use the selector `.goal-donate-cta`.

Don't put the variant name on the element. Heap already knows the visitor's variant from `Experiment Viewed`. Heap's autocaptured clicks are retroactive, so the definition also covers clicks recorded before you created it.

Prefer the real outcome over a click where you can, for example a donation confirmation or thank-you page view. Server-side events (Heap's track API) only connect to visitors you have identified with `heap.identify()`.

### Analyze

1. Build a **funnel** that starts with `Experiment Viewed` where `experiment = donate_cta` and ends with your goal event. Count **unique users**.
2. **Group by** `variant`, and set the date range to start when the test went live.
3. Check the split is close to the configured weights. A large difference usually means a caching or setup problem.
4. Exclude internal traffic, using Heap's IP filters or the `cnab_assignments` filter (set staff to `null`).
5. Run for full weeks, and use a significance calculator on the counts before declaring a winner.

---

## Tests

```
php tests/run-tests.php
```

Runs without WordPress. It checks the bucketing against fixed vectors in `tests/fixtures/vectors.json` (generated by an independent Python implementation, `tests/generate-vectors.py`), as well as distribution, traffic-ramp stability and config parsing. Any port of the bucketing (to another plugin, or a mobile app) should reproduce `vectors.json` exactly.

---

## File structure

```
cn-ab-testing/
├── cn-ab-testing.php               # Bootstrap & autoloader
├── includes/
│   ├── Bucketing.php               # Deterministic bucketing (no WordPress dependencies)
│   ├── Experiments.php             # Experiment config, validation, cnab_experiments filter
│   ├── RestApi.php                 # GET /wp-json/cnab/v1/assignments
│   ├── Frontend.php                # Enqueues cnab-frontend.js + window.cnabConfig
│   ├── PageVariant.php             # Page test config for the current request
│   └── Admin/
│       ├── Settings.php            # Settings → A/B Testing (experiment editor)
│       └── PageMeta.php            # Per-page "A/B Page Test" meta box
├── widgets/
│   └── cnab-container.php          # Elementor A/B Test widget
├── assets/css/admin-settings.css   # Experiment editor styles
├── assets/js/
│   ├── admin-settings.js           # Experiment editor (add/remove, shares, totals)
│   ├── cnab-frontend.js            # Client: visitor ID, stored assignments, reveal/redirect, exposures
│   ├── editor/index.js             # Elementor editor integration
│   └── frontend/handlers/cnab-container.js
└── tests/
    ├── run-tests.php
    ├── generate-vectors.py
    └── fixtures/vectors.json
```

---

## Upgrading from 1.x (PostHog)

Version 2.0 renames everything from the old `phab` (PostHog A/B) prefix to `cnab`, and has no automatic migration. Anything set up with 1.x has to be set up again:

| 1.x | 2.0 |
| --- | --- |
| Elementor widget `phab-container` ("PostHog A/B Test") | `cnab-container` ("A/B Test"). Old widgets no longer render; replace them with the new widget. |
| Page test meta `_phab_page_test` | `_cnab_page_test`. Re-enter page tests in the **A/B Page Test** box. |
| Option `phab_settings` (PostHog key and host) | `cnab_settings`. Create experiments under **Settings → A/B Testing**. |
| Plugin folder `posthog-ab-elementor/`, main file `posthog-ab-elementor.php` | `cn-ab-testing/cn-ab-testing.php`. WordPress sees this as a new plugin: deactivate and delete the old one, then activate this one. |
| PHP namespace `PHAB\`, hooks `phab_*` | `CNAB\`, hooks `cnab_*` |
| Text domain `posthog-ab` | `cn-ab-testing` |

PostHog is no longer loaded. Remove its snippet if you added it anywhere else.
