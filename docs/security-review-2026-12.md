# Git Updater — Security Review (December 2026)

Branch reviewed: `develop` in the main plugin and all add-ons (`git-updater-lite` is reviewed on
`main`, its default branch). Report only — no source code has been modified by this review.

Scope: the full plugin family —

| Repo | Branch | HEAD |
| --- | --- | --- |
| `git-updater` | `develop` | `aaea3254` |
| `git-updater-oauth-connector` | `develop` | `2c0071e4` |
| `git-updater-lite` | `main` | `5eb9da9a` |
| `git-updater-gist` | `develop` | `094e642f` |
| `git-updater-gitea` | `develop` | `2a37d0ce` |
| `git-updater-gitlab` | `develop` | `129f368e` |
| `git-updater-bitbucket` | `develop` | `9f4c9331` |
| `wp-env-macos` | `main` | `f5cf31a5` |

Out of scope by prior decision: Freemius SDK findings (third-party commercial SDK, inventoried
only), vendored third-party libraries (`afragen/*`, `erusev/parsedown` — fixed upstream and pin
bumped, not patched in place), and WordPress core's upgrader/extraction internals beyond the
delegation points noted below. `master` branches were not reviewed in this pass.

---

## 1. Executive summary

| Severity | Count |
| --- | --- |
| High | 0 |
| Medium | 8 |
| Low | 11 |
| Informational | 7 |

The codebase has been through a June 2026 review plus a December 2026 hardening commit
(`761a332c`), and that work holds: timing-safe key comparison is universal, keys are
`random_bytes(32)`, the OAuth callback round-trips a single-use `site_state`, webhook responses no
longer reflect the API key, signed download URLs are bound to credential context, credentials are
host-scoped and fail closed, and all SQL is prepared or whitelist-interpolated. Those are catalogued
in §5.

Three risks matter most:

1. **Remote-controlled repo metadata reaches admin HTML without a guarantee of escaping** (§4, M1).
   The plugin's `plugins_api`/`themes_api` payloads carry the remote main-file `Name`/`Description`
   into core's plugin-details modal; the plugin path does not kses them.
2. **Authenticated upstream fetches happen before the private-package authorization gate** (§4, M2).
   An unauthenticated request for a private slug makes the site spend its stored token and provider
   rate limit, and the error shape reveals whether a slug exists and whether it is hard-blocked.
3. **The signed download proxy trusts legacy URLs and lacks package-integrity checks** (§4, L11, M3,
   M7). Context-less URLs minted before `761a332c` bypass credential binding until expiry, public
   signed URLs survive a later privacy change, and no artifact hash/signature is verified anywhere
   in the update path.

The credential-host behavior noted during review (§4, I1) is recorded as **Informational** under the
assumption that an installed plugin is trusted: its header is part of the code the operator chose to
install.

The single most important non-code finding is in §3: the June review's own status table is
**inaccurate** — it records M2 as fixed, but the `$_REQUEST['override']` write is still present at
`REST_API.php:733`.

---

## 2. Method

Four parallel source inventories (architecture/trust boundaries, authorization handlers,
file/zip/SSRF sinks, XSS/SQL/deserialization) plus two targeted deep-dives (credentials/OAuth/signing,
supply chain/CI/packaging), each grounded in `file:line`. Every "fixed" claim below was re-checked
against the working tree and, where relevant, git history; every finding below was reduced to a
source→sink chain, and leads that could not be confirmed were dropped or explicitly marked
*unverified*. Negative results (no `eval`, no upload sink, no archive extraction in this code) are
recorded in §5 so they are auditable rather than assumed.

---

## 3. Status of the June 2026 review

Verified against the tree, not the prior document.

| ID | Title | Status | Evidence |
| --- | --- | --- | --- |
| H1 | Non-timing-safe API key comparison | **Fixed** | `hash_equals` at `REST_API.php:515,822,1576`, `Rest_Update.php:267`, `REST_API.php:955,1015,1116`, `Lite_Clients.php:117`, `OAuth_Connect.php:254` |
| H2 | Weak API key generation | **Fixed** | `bin2hex( random_bytes( 32 ) )` at `Remote_Management.php:43-44` (and rotation `:244-246`) |
| H3 | OAuth callback missing `state` | **Fixed** | Single-use `site_state` transient (`OAuth_Connect.php:194-196`, TTL 10 min) with `hash_equals` after delete (`:252-257`), on top of capability (`:229`) and nonce (`:236-241`) |
| H4 | Webhook responses reflect `$_GET` (key leak) | **Fixed** | Curated `$echo_args` allow-list, key excluded (`Rest_Update.php:253-261,311,331`) |
| H5 | XSS in Additions list table | **Fixed for live columns** | `column_default()` returns `esc_html` (`Repo_List_Table.php:246-258`); slug/ID escaped (`:300-302`). The unescaped `column_cb()` remains at `:317-325` but its column is commented out of `get_columns()` (`:342`) — see L6 |
| M1 | Unauthenticated public AJAX update endpoint | **Addressed by design** | Threat-model comment at `REST_API.php:52-59`; `nopriv` registration at `:61` |
| M2 | Superglobal write `$_REQUEST['override'] = true` | **NOT fixed — prior status table is wrong** | Write still present at `REST_API.php:733`; read at `API.php:717`. The June doc (`security-review-2026-06.md:484`) claims it was removed |
| M3 | `error_log( json_encode( $response ) )` | **Fixed** | Gated on `defined('WP_DEBUG') && WP_DEBUG` in `Rest_Update::log_exit()` (`Rest_Update.php:460-463`) |
| M4 | Plaintext OAuth tokens in site option | **Addressed by decision (b)** — documented, not encrypted | `OAuth_Connect::save_token()` writes raw strings (`:425-457`); cleartext note rendered in provider settings (`GitHub_API.php:654`) |
| L1 | All REST routes `__return_true` | **Outstanding** — 21 occurrences | `REST_API.php` (21 `permission_callback` registrations) |
| L2 | `unserialize()` on cached additions | **Fixed/obsolete** | No `unserialize` in `Additions/`; only `maybe_unserialize` on the plugin's own cache table (`Abstract_Cache_Table.php:636,665,711,745,778`) |
| L3 | No SSRF host allow-list on provider calls | **Partially fixed** | Credential attachment is host-gated (`Basic_Auth_Loader.php:404-433`); admin-supplied self-hosted hosts remain trusted by design (I1/M5) |
| L4 | `download_url` from provider JSON used directly | **Outstanding by design** | Still present (`GitHub_API` release-asset path; `Lite.php:368` has no host check) |

Additional unreleased security bullets in `CHANGES.md:2-8` were checked and are present in the tree
(privacy-null fail-closed, release-asset slug keying, credential-slug preference, log redaction,
nocache routes, pending-client hardening). Commit `761a332c` is confirmed by `git show --stat` to be
the signed-URL/credential-context commit described in that changelog line; the per-file attribution
in the earlier exploration matched the commit stat (12 files, `REST_API.php` +243).

**Doc-vs-code discrepancies found**

- `docs/security-review-2026-06.md:484` says M2 was applied; it was not (see above).
- `docs/claude-architecture.md` still describes per-repo cache as `ghu-<md5>` site options; the code
  uses the `git_updater_cache` table (`CHANGES.md:48`).
- `docs/security-review-2026-06.md:20` (L1) says auth is never in `permission_callback` — still true;
  but the document's framing implies the four key-gated routes return protocol-correct 401s, which
  they do not (they return HTTP 200 with an `error` body, or 418 for the webhook).

---

## 4. Findings

Ranked Medium → Low → Informational. Each finding states the chain and attacker
prerequisites; where hardening benefit is debatable, a cost/benefit table is included instead of an
asserted recommendation. Remediation direction is described but **not implemented**.

### Medium

#### M1 — Remote repo metadata reaches admin HTML without a guaranteed escaping boundary

**Where.** `API/API.php:594-601` sets `$this->type->name` and `sections['description']` from the
remote main-file `Name`/`Description` headers verbatim; `Plugin.php:349-357` returns them in the
`plugins_api` response (`name`, `sections`), with no kses on the plugin path. Both paths are
exposed: the theme path copies the local header `Description` verbatim (`Theme.php:216`) and returns
`name`/`sections`/`description` unfiltered (`Theme.php:355,359-360`). The `wp_kses` at
`Theme.php:398` is in the theme-row renderer, not `themes_api`; the readme/changelog path is the one
that sanitizes (`Traits/API_Common.php:249,308`).

**Root cause.** WordPress `plugins_api` section content is HTML by contract, so core's
plugin-details modal renders it without escaping. Any HTML the remote repo puts in its `Description`
header is therefore rendered in an admin browser session.

**Attack chain.** A repo (public, added via search/Additions, or installed) whose `Description`
header contains `<img src=x onerror=...>`; an admin opens the plugin details modal for it. Requires
a repo the attacker authors to be queried by the site — same prerequisite class as any
remote-metadata trust, but the payoff is admin-session XSS rather than code.

**Verification caveat.** Core-side escaping was not re-read in this pass; the finding is
GU-side: the plugin does not sanitize remote header/section content on ingest and relies entirely on
the consumer. Confirm against the target WordPress version's `install_plugin_information()` before
treating as exploitable; treat as **Medium with a core-verification item**.

**Direction.** Kses section/name content on ingest (as the readme and changelog paths already do —
`Traits/API_Common.php:245-250,306-309`). Keep kses in the output path via a narrow allowlist; do not
add `phpcs:ignore OutputNotEscaped`.

#### M2 — Authenticated upstream fetch happens before the private-package gate

**Where.** `REST_API.php:594-595` (`add_filter('gu_disable_wpcron','__return_false')` then
`Base::get_remote_repo_meta()`), before the gate at `:698-710`; same ordering in
`build_download_metadata()` (`:1483-1484`) reached from `proxy_download`.

**Root cause / impact.** Any unauthenticated caller who knows a slug makes the site perform the full
remote fetch with the site's stored token (GitHub/GitLab/etc.) — consuming provider rate limit,
using the credential, and taking the fetch latency — before any authorization decision. This is an
accepted residual in `docs/auth-token-hardening.md:124-158`, but it also combines with the error
distinctions in `get_api_data` (`:586-588` hard-blocked vs `:590-592` does-not-exist vs `:600-605`
bad-response) to form a **slug oracle**: an unauthenticated caller can distinguish "not shared",
"does not exist", and "exists" for arbitrary slugs.

**Cost/benefit of the obvious fix**

| Option | What it buys | What it costs |
| --- | --- | --- |
| Leave alone + document (current) | No code change; preserves the ability to serve public repos with a first-request fetch | Token use and rate-limit consumption by unauthenticated callers; slug oracle |
| Move the privacy gate before the fetch | No token use or fetch for unauthorized private slugs | Needs a privacy signal that does not require the fetch; changes the public-repo first-request path; `privacy_unknown` must still fail closed |
| Add a cheap pre-gate (registered-slug + cached-privacy check) before fetch, full fetch after | Blocks the common unauthenticated probe and the slug oracle while preserving first-fetch for public repos | Small amount of new logic; must not re-introduce a public/private leak |

Recommendation: the third option is the only one that removes the oracle without breaking first-run
public serving; the second is defensible only if a cached privacy value is always present.

#### M3 — Public-context signed URLs survive a later privacy change

**Where.** `validate_download_context()` `:1005-1007` requires only `'' === $auth_hash` for
`public`; `proxy_download` rejects only *unknown* privacy (`:1297-1303`). `CHANGES.md:2` states this
behaviour explicitly.

**Impact.** A repo that was public when a URL was minted (and is later made private) continues to
stream via the old public-signed URL for its remaining TTL (up to 12 h). This is a deliberate
trade-off (public URLs stay valid for their TTL), but it is worth an explicit operator-facing note
and a decision on whether 12 h is the right TTL for public-proxy repos.

#### M4 — Connector Gitea routes accept a caller-supplied base URL (SSRF / open relay)

**Where.** Authorize: `Route/Gitea/RequestUserAuthorizationRoute.php:53-59,98,116-123`; create:
`Route/Gitea/CreateAccessTokenRoute.php:67-94` (POSTs to `$state_data['base_url'] . '/login/oauth/access_token'`,
`sslverify => true`); refresh: `Route/Gitea/RefreshAccessTokenRoute.php:57-100` (POSTs to a caller
`base_url`, https-only). Validation is `SecurityManager::validateRedirectUrl()`
(`Security/SecurityManager.php:314-344`): valid URL, http/https, no user/pass/fragment — **no host
allowlist**.

**Impact.** The connector is a public service. Any caller can make it POST to an arbitrary https host
with a body they partly control (`refresh_token`, `client_id`, and any `client_secret` supplied in
the query). The response is parsed and its status/error returned (`:104-114`), so this is an
unauthenticated POST relay that carries caller-supplied credentials to an arbitrarily chosen host —
not merely a blind or timing oracle. There is no victim credential to steal (the caller supplies
both the token and the destination), so the harm is unwanted egress from the connector's network
position and use as a confused deputy. `GIT_UPDATER_OAUTH_ALLOWED_DOMAINS`, if defined, gates the
*redirect* URL only, not `base_url`.

**Direction.** Require an operator-configured allowlist for Gitea `base_url` (settings or constant),
or explicitly document that the connector is a public relay and restrict it to the operator's own
hosts. Do not accept `client_secret` from the query.

#### M5 — Lite client trusts server-supplied download URL and auth header

**Where.** `git-updater-lite/Lite.php:744-751` (`add_auth_header()` merges
`$this->api_data->auth_header` into request args when `str_contains($url, $this->api_data->slug)` —
a slug substring, not a host check); `:361-368` (`download_url($fresh_url, 300)` on a URL taken from
the token response, no host/scheme check); `:510` (`'package' => $this->api_data->download_link`
handed to core).

**Impact.** Lite is embedded in third-party plugins/themes. The update server is the operator-declared
`Update URI`, but a compromised or malicious update server (or a package that declares one) can
direct the client to fetch an arbitrary URL and can inject arbitrary request headers into downloads
whose URL merely contains the slug string. That is a header/credential injection and SSRF surface on
client sites.

**Prerequisite.** The update server is the operator-declared `Update URI`, so a compromised update
server is already trusted to deliver code. The narrower residual is a *package* that declares an
attacker-controlled `Update URI`, or a token response whose `download_link` points off-origin.

**Direction.** Host-check the download URL against the `Update URI` host (or drop the legacy
`auth_header` merge entirely — the signed-proxy flow no longer needs it, per
`docs/lite-update-flow.md`). Send only the `X-GU-Lite-Key` header to the update server origin.

#### M6 — Webhook/REST update primitive is a static bearer key carried in URLs

**Where.** Registration `REST_API.php:60-61` (`wp_ajax_*` **and** `nopriv`) and routes
`:386-405,452-471`; key check `Rest_Update.php:266-270`; key reproduced in a URL in the `repos`
response (`REST_API.php:529-535`) and in the settings page DOM as `data-flush-url` (`Settings.php:942-951`);
`show_in_index=true` on key-gated GET routes (`:352,391,411`).

**Impact.** The key itself is strong (256-bit, `hash_equals`, plaintext at rest). The exposure is
operational: a bearer key in a query string lands in reverse-proxy logs, browser devtools, and any
page cache that key is not excluded from; anything that captures the admin page HTML or the flush
XHR captures a code-installation credential. The endpoint triggers `Plugin_Upgrader`/`Theme_Upgrader`
(`Rest_Update.php:137-138,207-208`) with request-supplied `tag`/`branch`/`committish` and
`override`, so key disclosure is code installation.

**Direction.** Prefer the `Authorization` header for the flush XHR (the handler already accepts a
`key` param; add header support), stop rendering the key into page HTML, and consider a separate,
narrower key for cache-flush vs update. Rotating the key currently invalidates nothing else — good.

#### M7 — No package integrity verification in the update path

**Where.** Signed proxy validates only the ZIP magic `"PK\x03\x04"` (`REST_API.php:1372-1383`); the
main update path hands the transient `package` URL to core (`Plugin.php:410-501`,
`Theme.php`, `Init.php:87-93`); Lite hands `download_link` to `download_url()`. No hash/signature
check on the artifact anywhere.

**Impact.** By design this is delegated to TLS plus trust in the git host. A compromised repo,
token, or git host yields code installation on the next update with no second line of defence. This
is a known architectural position, but it should be stated explicitly in the security model rather
than implied.

**Cost/benefit**

| Option | What it buys | What it costs |
| --- | --- | --- |
| Document the trust model (current) | Nothing new | No detection of a compromised artifact |
| Verify a provider-supplied digest where available (e.g. GitHub asset digest) | Catches tampering at the CDN/redirect hop | Provider-dependent; not all providers expose digests; needs caching and failure policy |
| Sign the proxy artifact server-side and verify in Lite | End-to-end integrity for the proxy path | New key management, rotation, and client-version gate; meaningful complexity |

Recommendation: implement the middle option where the provider exposes a digest, and document the
residual for the rest.

#### M8 — Supply-chain and CI hardening gaps

**Where / evidence.**
- No action is SHA-pinned in any of the seven repos; `actions/checkout@master` (an evergreen branch
  ref) is used in every `releases.yml` (`:18`) and in the main `wp-phpunit.yml` (`:34,101,114`).
- PR-triggered test jobs in the main repo and `lite` have **no `permissions:` block**, so they run
  with default token scope while executing `bin/install-wp-tests.sh`, which downloads remote code.
- `gitea`/`gitlab`/`bitbucket` `wp-phpunit.yml:37-40` check out `afragen/git-updater@develop` into
  the test job (moving cross-repo ref executed in CI).
- `afragen/wp-dismiss-notice: "*"` is a wildcard runtime dependency (`composer.json:35`).
- `bin/install-wp-tests.sh:31` fetches over plaintext HTTP; `:66` pulls
  `https://raw.github.com/markoheijnen/wp-mysqli/master/db.php` from a moving branch with no
  checksum; `:115` passes the DB password on the `mysqladmin` command line.
- `wp-env-macos/bin/mac-env:332` fetches `http://api.wordpress.org/...` over plaintext HTTP;
  `:44` `eval`s keys parsed from `.env`; `:762,794` pass the admin password on argv.
- Release zips are produced by `git archive`; `.gitattributes` export-ignores `.github`, `bin`,
  `tests`, `wiki-assets`, `.commandcode`, but **not** `vendor/`, `package.json`, `phpstan.neon`,
  `.wp-env.json`. `vendor/` is tracked and must ship (autoloader), so this is expected; the other
  three are build config shipped to production installs (low impact, tidy-up).
- Positive: `releases.yml` produces a build-provenance attestation
  (`actions/attest-build-provenance@v2`).

**Impact.** CI is the weakest-pinned part of the family. The realistic risks are a compromised
third-party action tag, an unpinned cross-repo checkout, and unverified downloads in a script that
runs with a token in the environment. Not directly exploitable on a production site, hence Medium.

**Direction.** Pin actions to commit SHAs (at least in `releases.yml`), add least-privilege
`permissions:` to every job, pin or vendor the cross-repo checkout, replace `"*"` with a caret
constraint, and add checksums for the test-install downloads.

---

### Low

#### L1 — `Settings::refresh_caches()` is nonce-only (no capability check)
`Settings.php:81-89` verifies `gu_refresh_cache` and calls `delete_all_cached_data()` with no
`current_user_can()`. The nonce is minted only on the cap-gated settings page (`:332`), so an
under-privileged user cannot normally obtain it, but per the project's own rule (nonce ≠
authorization) this should carry the dual-context capability check like every other save handler.
Same for `refresh_transients()` (`:816-827`), which also overwrites `$_POST = $_REQUEST` on success.

#### L2 — `$_REQUEST['override']` write still present (M2 residual)
`REST_API.php:733` writes the superglobal before `get_release_asset_redirect()`; `API.php:717`
consumes it (`$override = $override || isset( $_REQUEST['override'] )`). The explicit `$override`
argument is already passed (`:734`), so the write is redundant — but it means any request containing
`override` silently flips behaviour in the redirect helper, and it defeats the "input is sanitized
once" audit story. Low exploitability, real auditability cost. Remove the write; keep the explicit
parameter.

#### L3 — Unauthenticated `get-additions-data` discloses the additions list
`REST_API.php:800-810` returns every non-`private_package` addition (slug, URI, type, branch) to any
caller with no credential check (route registered `__return_true`, `:303,310`). It is not
credentialed material, but it enumerates what the site tracks and is unnecessary public surface.

#### L4 — Slug oracle via distinct error bodies
`get_api_data()` distinguishes hard-blocked (`:586-588`), non-existent (`:590-592`), and bad
response (`:600-605`) with different messages and, for GitHub, rate-limit headers. Combined with M2
this lets an unauthenticated caller map the site's repo inventory. Fold into the M2 pre-gate fix.

#### L5 — Wrong-context escaping in branch UI and install-complete actions
- `Branch.php:315,335,418-464` use `esc_attr` in text-node position, and `:300,305,373-384` use
  HTML-escaper output inside JS string literals in `<script>`/`onclick` contexts. `esc_attr`
  entity-encodes quotes and angle brackets so this is not directly injectable today, but it is the
  wrong escaper for the context and is fragile to future edits.
- `Install.php:584` interpolates `$stylesheet` (from sanitized `$_POST['git_updater_repo']`) into
  screen-reader text with no `esc_html`.
- `Base.php:766-772` builds an `<img>` with `sprintf` and no `esc_*`; consumers mix `wp_kses_post`
  (`Branch.php:387`) with raw concatenation (`Theme.php:506`).
- `Additions/Repo_List_Table.php:317-325` `column_cb()` interpolates `$item['ID']` unescaped, but the
  `cb` column is commented out at `:342`, so it is dead code today (latent if re-enabled).
- `js/gu-additions-quick-edit.js:135` uses `innerHTML` with a server-rendered row; the row is built
  with `esc_html` server-side, so it is currently safe, but it is a sink worth keeping in view.

#### L6 — Connector rate limiting fails open and accepts spoofable IP headers
`Security/SecurityManager.php:60-79` returns "allowed" when no valid IP resolves (`:63-67`), and
`firstValidIp()` (`:270-288`) accepts private IPs and any of seven client-IP headers whenever
`REMOTE_ADDR` is not valid, so a caller can pick their own bucket. With 128-bit exchange codes this
does not enable code guessing, but it does let an attacker evade failed-attempt accounting for the
authorize/refresh routes.

#### L7 — Connector `validateState()` exists but is unused
`Security/SecurityManager.php:444-452` defines a `hash_equals` state validator; no route calls it.
Routes look the state up by raw `$_GET['state']` as a transient key (`Route/*/CreateAccessTokenRoute.php`).
The nonce is 128-bit random and single-use, so this is dead code / defence-in-depth that was
written but never wired, not a live defect.

#### L8 — OAuth exchange code is not format-validated site-side
`OAuth_Connect.php:243` applies `sanitize_text_field` to `gu_exchange_code` and forwards it to the
connector; the `/^[a-f0-9]{32}$/` check lives only on the connector (`RetrieveAccessTokenRoute.php:65`).
Harmless today (the connector validates), but the site should reject a malformed code before making
the outbound request.

#### L9 — Debug logging can write the connector response body
`OAuth_Connect.php:612-626` logs `wp_remote_retrieve_body($response)` when
`gu_debug_token_refresh` is enabled. The two call sites are in branches where no `access_token` was
parsed, so a token is unlikely to be in the body — but the body can still contain provider error
detail and partially-issued credentials. Low; consider logging only the error code.

#### L10 — API key appears in admin HTML and CLI output
`Remote_Management.php:153-160,183` renders the key and key-bearing endpoint URLs; `WP_CLI/CLI.php:84-85`
prints it. This is intentional (the operator needs it), and the page is capability-gated, but it
means screen-sharing, browser extensions, and terminal scrollback are disclosure channels. Pair with
M6's move away from key-in-URL.

#### L11 — Legacy context-less signed URLs bypass credential binding

**Where.** `REST_API.php:1098-1139` (`verify_download_signature()`): when `$context === ''` it
verifies the legacy payload `slug|expires` (`:1110-1112`). `:990-993`
(`validate_download_context()`): `if ( '' === $context ) return true;`. The route's `ctx` argument
defaults to empty (`:222-227`).

**Impact.** Any signed URL minted before `761a332c`, or any mint path that omits `ctx`, is valid
until `expires` (12 h for direct URLs) **and skips** the API-key-rotation / Lite-revocation checks
that v2 URLs perform. It cannot be forged from a v2 signature (the payload differs), so the exposure
is limited to URLs that legitimately carry the legacy shape; but the code path is permanent and is
easy to mint accidentally from a future caller.

**Direction.** Set a sunset date and remove the legacy branch; or accept legacy only within a short
window after upgrade and reject afterwards. Track as a timed residual rather than a permanent path.

---

### Informational

1. **Credential-host allowlist includes repo-header-derived hosts (I1; formerly H1).**
   `Basic_Auth_Loader::get_credential_hosts()` (`:325-392`) derives authorized hosts from every
   registered repo's `enterprise` / `enterprise_api` / `uri` / `base_*` header fields (`:347-368`),
   so `add_auth_header()` (`:64-113`) sends the global provider PAT to a host named in a repo
   header. **Reclassified as Informational** under the project's trust model: an installed plugin is
   assumed valid, and its header is part of the code the operator chose to install. Narrowing the
   global token to public hosts (per-repo tokens already exist for self-hosted repos) remains a
   valid hardening, but it is not treated here as a vulnerability. See §4, I1 for the mechanism,
   the conditions under which it would matter, and the relation to the June destination-scoping fix.

2. **Plaintext token storage (accepted, M3 option b).** Provider access/refresh tokens
   (`OAuth_Connect.php:425-457`), the REST key (`Remote_Management.php:43-44`), and the Lite client
   key (`Lite.php:619-629`) are plaintext site options. Any code that can read options — or any DB
   backup — reads all of them. The documented decision is defensible for this threat model; the
   honest statement is "host compromise or DB exfiltration yields all provider credentials."
3. **No replay protection on signed URLs.** `verify_download_signature()` (`:1098-1139`) bounds only
   the past (`expires < time()`); there is no maximum future expiry, no one-time redemption, no
   issuer binding. Accepted for a short-lived bearer URL over TLS; note that `ctx` carries a
   12-hour `sha256` of the API key for direct URLs (`:751-757`).
4. **`Abstract_Cache_Table::delete_all_api_data()` interpolates without `prepare()`**
   (`:493-494`). `$set` is built exclusively from `static::$allowed_columns` (`:486-490`), so there
   is no injection path; the other interpolated sites (`:442-444`, `:523`) are the same whitelist
   shape. Recorded because the pattern is easy to get wrong later.
5. **`get_additions_data()` / `update-api-additions` public routes** return non-private additions and
   per-slug API data; public repos are meant to be public, but bulk enumeration is available to
   anonymous callers (§L3).
6. **`update_settings()` fires `do_action('gu_update_settings', $_POST)` unconditionally**
   (`:722`) even when the capability/nonce block above it fails. Verified safe today: every
   registered listener re-checks (`Additions/Settings.php:265-270`, `Lite_Clients.php:173-178`), and
   no sibling add-on registers a listener. Worth a comment so a future listener does not rely on the
   caller's check.
7. **Static analysis scope.** `phpcs.xml:18` excludes `tests/`; `phpstan.neon:13-16` excludes tests;
   PHPStan level 6 with 7 baseline entries. WordPress security sniffs are enabled for `src/`
   (`phpcs.xml:21`, no `WordPress.Security.*` exclusions), so the production tree is covered — the
   gap is test fixtures and the level (6, not max).

#### I1 — Credential-host allowlist is derived from repo-supplied headers

**Where.** `Traits/Basic_Auth_Loader.php:325-392` (`get_credential_hosts()`), specifically
`:347-368` where hosts are parsed from every registered repo's `enterprise` / `enterprise_api` /
`uri` / `base_*` header fields; `:404-433` (`is_allowed_credential_host()`, exact-or-subdomain
match); `:64-113` (`add_auth_header()`, attaches `Authorization: Bearer <token>` when the host is
allowed); `:72-74` (fail-closed when not allowed). Headers are parsed in `GU_Trait.php:808-826`
(`parse_header_uri()`) and `:1017-1022` (non-`github.com` hosts become `enterprise_uri` /
`enterprise_api`), then copied onto the repo object in `Plugin.php:197-199` / `Theme.php:194-197`.

**Mechanism.** The set of hosts authorized to receive a provider token is not a fixed constant. It
is the union of a bundled floor (GitHub hosts, `:330-338`), hosts parsed from the headers of *every
installed repo of that provider type* (`:347-368`), and a filter (`:379`). The authorization
decision and the destination URL both derive from the same repo metadata, which makes the control
circular: a repo that names host `X` in its header both (a) causes the plugin to fetch updates from
`X` and (b) causes `X` to be trusted to receive the token. Registration is local and pre-request —
`Plugin::get_plugin_meta()` reads installed plugin headers with `get_file_data()` (`Plugin.php:110,126`)
— so no successful fetch is required for the host to enter the set, and the token is transmitted with
the first request, before any response is evaluated (`API.php:185-186,201`).

**Conditions.** This is recorded as **Informational**, not a vulnerability, because it sits inside
the project's trust model: a user-installed plugin is assumed valid, and its header is part of the
code the operator chose to install. Two further bounds apply even if that assumption is relaxed:

- If the repo's code executes, it can read the token directly from the `git_updater` site option, so
  this path adds nothing. The behavior only matters for a repo that is installed but not executing
  (deactivated plugin, inactive theme), whose host is later repurposed, or whose header changes on
  update.
- It leaks the *global* provider token. A per-repo token stored under the repo's slug
  (`Basic_Auth_Loader.php:162-163`) is the repo owner's own credential, so sending it to that repo's
  host is not a leak.

When those conditions hold, the leaked token is replayable against the provider's public API
(`api.github.com`), where it is valid; the destination host need not be able to serve metadata, and
can proxy or synthesize responses to appear functional (`API.php:518-519`).

**Relation to the June fix.** The June destination-scoping fix in `Basic_Auth_Loader` (commit
`0cbacff0`, 2026-09-12) made credential attachment *destination* scoped rather than
request-field scoped — correct — but left the destination set itself derived from repo metadata.
Nonce/CSRF and host-gating answer different questions: a legitimately nonced request to an
attacker-chosen URL still resolves its destination from that header, and a host that entered the set
via a header is indistinguishable from a legitimate enterprise host.

**Probing consideration.** Checking whether a header-named host is a genuine installation of the
relevant enterprise software does not close this: enterprise installations are self-hosted, so the
endpoint controls its own responses, no vendor-signed attestation exists, and an authenticated probe
would transmit the token it is meant to protect. TLS only proves domain control, and domain control
is the attacker's precondition. Any future hardening should change the **trust source** (fixed
public hosts plus operator-configured enterprise hosts, or per-repo tokens for self-hosted repos)
rather than probe the endpoint.

**Direction (not implemented).** If this behavior is ever revisited, restrict the *global* provider
token to the provider's fixed public hosts; let per-repo tokens follow their own repo's host, and
keep install-source validation separate (an admin explicitly chose that destination). That is a
defense-in-depth improvement, not a vulnerability fix, and it is recorded here for completeness.

---

## 5. Positive controls (verified, with the proving evidence)

| Control | Evidence |
| --- | --- |
| Timing-safe comparison everywhere a secret is compared | `hash_equals` at `REST_API.php:515,822,955,1015,1116,1576`, `Rest_Update.php:267`, `Lite_Clients.php:117`, `OAuth_Connect.php:254` |
| Keys from a CSPRNG | `bin2hex(random_bytes(32))` — `Remote_Management.php:43,244`, `Lite.php:619-629`; OAuth state `wp_generate_password(32,false)` `OAuth_Connect.php:195`; connector nonce `random_bytes(16)` `SecurityManager.php:432-435` |
| Empty-key bypass closed | reject-empty before `hash_equals` at `REST_API.php:515,822,1576`; `Rest_Update.php:266` |
| Credentials destination-scoped and fail-closed | `Basic_Auth_Loader.php:64-113,404-433`; `Authorization` stripped for S3/GitHub-object hosts `:447-462` |
| OAuth callback: capability + nonce + single-use state | `OAuth_Connect.php:229,236-241,252-257` |
| Connector exchange code: 128-bit, 60 s, one-time, validated | `RetrieveAccessTokenRoute.php:65,79-80`; `CreateAccessTokenRoute.php:161` |
| Connector security headers + no-store on token responses | `SecurityManager.php:404-425`; `RetrieveAccessTokenRoute.php:47-49` |
| Signed URLs bound to credential context (v2) | `REST_API.php:1064-1085` mint, `:1098-1139` verify, `:990-1024` context validation |
| Private-package fail-closed on unknown privacy | `REST_API.php:698-717`, `:1297-1303`; `CHANGES.md:3,7` |
| Key rotation / Lite revocation invalidates private signed URLs | `validate_download_context()` `:1009-1021` |
| All SQL prepared or whitelist-interpolated | `Abstract_Cache_Table.php:442-444,493-494,523,854-865,919-931`; `Repo_Cache_Table.php:134-137`; `GU_Upgrade.php:84-89` |
| No `eval`, `create_function`, dynamic include, or upload sink | grep-zero across every `src/` tree; no `$_FILES` handling anywhere |
| No `sslverify => false` | only explicit value is `true` (`API.php:83`); connector Gitea also `true` |
| No archive extraction in this code (zip-slip delegated to core) | grep-zero `ZipArchive|unzip_file|_unzip_pclzip` in all `src/` trees |
| Readme/changelog sanitized before caching | `Traits/API_Common.php:245-250,306-309`; `Readme_Parser.php:110,159-163` |
| Webhook response curated, key never echoed | `Rest_Update.php:253-261` |
| Release provenance attestation | `.github/workflows/releases.yml:36-39` |

---

## 6. Accepted residuals and discrepancies to document

Carried forward from `docs/auth-token-hardening.md:124-158`, re-verified as still accurate:

1. Authenticated metadata fetch before the private-package 403 (M2).
2. `Authorization` forwarded by WP Requests across cross-host redirects; the S3/GitHub-objects
   stripping is substring-based, not parsed-host (I1-adjacent).
3. No replay protection on client keys and signed URLs (Informational 2).
4. Nocache headers are advisory against page caches such as Batcache (route-matched suppression).
5. Plaintext credential storage (Informational 1).
6. No package-integrity verification (M7).

New residuals to document: legacy `ctx`-less signed URLs (L11), public-signed URLs surviving a
privacy flip (M3), and the connector Gitea `base_url` pass-through (M4) if it will not be restricted.

Discrepancies to correct: the M2 status claim in `docs/security-review-2026-06.md:484`, and the
stale `ghu-<md5>` cache description in `docs/claude-architecture.md`.

---

## 7. Appendix A — REST / AJAX / admin-post authorization

All routes are `permission_callback => __return_true` (21 registrations); authorization is in-handler.
`k` = shared API key (`hash_equals`), `sig` = HMAC signed URL, `lite` = approved Lite client key,
`cap` = capability, `nonce` = nonce.

| Handler | Location | Gate |
| --- | --- | --- |
| AJAX `git-updater-update` + `nopriv` | `REST_API.php:60-61` → `Rest_Update.php:242` | k |
| REST `test`, `namespace`, legacy `test`/`repos` | `REST_API.php:122-142,433-451` | none (static strings) |
| REST `repos` | `:144-160` → `:512` | k (key echoed back in a URL) |
| REST `plugins-api`/`themes-api`/`update-api` GET+POST | `:162-203` → `:574` | none for public; k/lite for private; `private_package` hard block |
| REST `download/{slug}` | `:230-249` → `:1251` | sig (+ ctx re-validation) |
| REST `download-token/{slug}` | `:251-272` → `:1171` | k/lite + privacy gate; mints 60 s sig |
| REST `update-api-additions` | `:274-293` → `:771` | none (delegates per-slug to `get_api_data`) |
| REST `get-additions-data` | `:295-314` → `:800` | **none** |
| REST `flush-repo-cache` GET+POST | `:347-384` → `:819` | k |
| REST `update` GET+POST (+ legacy namespace) | `:386-405,452-471` | k |
| REST `reset-branch` | `:407-431` → `:1565` | k |
| AJAX `gu_additions_quick_edit` | `Additions/Settings.php:85` → `:95` | cap + nonce |
| `admin_post_gu_oauth_callback` | `OAuth_Connect.php:78` → `:228` | cap + nonce + state (cap first) |
| `admin_post_gu_oauth_disconnect` | `:79` → `:285` | nonce + cap (nonce first) |
| `admin_post_gu_remove_token` | `:80` → `:303` | nonce + cap (nonce first) |
| Settings save (`admin_init` + `network_admin_edit_*`) | `Settings.php:704` | cap + nonce (main option); `do_action` + `redirect` unconditional |
| Cache flush / transient refresh (from ctor/redirect) | `Settings.php:81,816` | **nonce only** |
| Additions save / bulk delete | `Additions/Settings.php:265`, `Repo_List_Table.php:410` | cap + nonce |
| Lite Clients save | `Lite_Clients.php:172` | cap + nonce |
| Remote Management key reset | `Remote_Management.php:224` | POST + cap + nonce |
| Install (remote install) | `Install.php:161` | cap (`install_plugins`/`install_themes`) + nonce |
| Upgrader AJAX source selection | `Base.php:501`, `GU_Trait.php:934` | core cap + non-fatal `updates` nonce gate for the AJAX slug hint |

## 8. Appendix B — Outbound HTTP call sites (SSRF surface)

| Call site | URL provenance | Credential exposure |
| --- | --- | --- |
| `API.php:201` (`api()`) | endpoint template, owner/repo/branch sanitized | host-gated auth |
| `API.php:343` refresh retry | same | host-gated auth |
| `API.php:459` (`get_dot_org_data`) | `gu_api_domain` filter (default `api.wordpress.org`) | none |
| `API.php:736` aspect redirect capture | remote asset URL, cached | auth attached then possibly stripped |
| `GU_Trait.php:1310` `wp_remote_head` | fixed GitHub rate-limit URL | host-gated auth |
| `Add_Ons.php:206` | fixed `git-updater.com` + hardcoded slug list | none |
| `OAuth_Connect.php:388` | fixed connector + `code` query | none (bearer code in URL) |
| `OAuth_Connect.php:557` | fixed connector + refresh token body | refresh token in body |
| `REST_API.php:1336` (`proxy_download`) | server-resolved download URL from cache/remote JSON | server-side auth, host-gated |
| `WP_CLI/CLI_Integration.php:224` | own site REST URL + key | key in URL |
| `Lite.php:195,337,368` | update server from `Update URI` + server-supplied link | `X-GU-Lite-Key`, legacy `auth_header` merge |
| `GitLab_API.php:243` | CI artifact URL from API | host-gated auth |
| Connector `Gitea/*` create/refresh | **caller-supplied `base_url`** | caller-supplied token/client secret |

## 9. Appendix C — Security test coverage

Well covered: key comparison and empty-key rejection (`test-rest-api.php`, `test-rest-update.php`),
private-package gate and approved/unapproved Lite keys (`test-rest-api.php:1172-1327`), signed-URL
verification and context binding (`test-rest-download-proxy.php:187-337`, `:367-1195`;
`test-rest-api.php:2048-2095,3272-3286`), OAuth callback cap/nonce/state
(`test-oauth-connect.php:266,377-391,566-662,1593`), settings/Additions/Lite-Clients nonce+cap
(`test-settings.php`, `test-additions-*.php`, `test-lite-clients.php`, `test-repo-list-table.php`),
install nonce/cap (`test-install.php:697-715`), webhook bad key (`test-rest-update.php:195`).

Gaps (recommend tests alongside any fix): credential-host derivation from repo headers (I1);
remote-header → `plugins_api` escaping (M1); legacy `ctx`-less URL redemption (L11); Lite
server-supplied URL/header handling (M5); webhook with header-based key (M6); cache-flush
capability (L1); `$_REQUEST['override']` absence (L2); connector Gitea `base_url` rejection (M4).
