# BT Portal

Boomer T's employee portal. Schedule board, online stores, quote tab, redirect tool,
contacts, exchange tracking, vendors, OMG and Chipply scanners, Blank Orders, BT Accounts orders, Bruce Art, Halftoner, day notes, backups, and the
`[bt_schedule]` shortcode.

- Site: boomerts.com, page `/employees/`
- Current version: **0.61.0**. Constant `BTP_VERSION`, function prefix `btp_`.
- Repo: `strummer95/bt-portal`

## Environment (read this before anything else)

**Boomer T's Ink & Thread is a separate company from Duck and Rabbit Co.** It is Dillon's
dad's shop. It runs on **AWS Lightsail Bitnami WordPress + Elementor**, NOT IONOS. Never
conflate it with PresStora or any Duck and Rabbit project, and never make BT depend on
PresStora at runtime.

**Dillon works only through the WordPress dashboard.** No SSH, no SFTP, no server file
access. Everything ships as a plugin update. That constraint drives the whole release
process below.

Brand: navy `#27267e`, pink/magenta `#e535ab`, Oswald.

## Release process

Every version bump touches four places, and **they must all match** or WordPress loops
forever trying to install an update it already has:

1. `Version:` in the `bt-portal/bt-portal.php` plugin header
2. `BTP_VERSION` in the same file
3. `version` in `manifest.json`
4. The version inside the zip you build

Steps:

1. Edit files under `bt-portal/`.
2. Bump the header `Version:` and `BTP_VERSION` together.
3. `node --check` any touched JS and `php -l` any touched PHP. The container does now carry
   a PHP binary (8.4), so lint rather than brace-auditing by hand.
4. Build both zips at the repo root: `bt-portal-X.Y.Z.zip` and plain `bt-portal.zip`.
   Zip the `bt-portal/` folder, not its contents, and exclude `.DS_Store`.
5. Update `manifest.json`: `version`, `download_url` pointed at the **versioned** raw URL
   (`https://raw.githubusercontent.com/strummer95/bt-portal/main/bt-portal-X.Y.Z.zip`), and
   prepend a changelog entry.
6. Commit and push to `main`.
7. Dillon goes to **BT Portal → Check for updates** (the panel at the bottom of the
   BT Portal page), then **Plugins → Update Now**.

Run `php tests/release.test.php` before you commit. It checks all four spots agree, that
both zips exist and declare the right version inside, and that the manifest still parses.

**`changelog` in `manifest.json` is ONE HTML STRING, not a list.** The 0.60.2 release
prepended an entry to it as though it were a list, which exploded the whole history into
83,088 single-character entries and took the file from 83 KB to 749 KB. The version and the
download URL were still right, so the update itself worked and nothing looked wrong until
somebody opened the Updates panel. Prepend with string concatenation:
`m['changelog'] = new_entry + m['changelog']`. The release test now fails on that shape.

Why versioned zips and not GitHub Releases: `uploads.github.com` is blocked from the
container, so release assets cannot be attached. The updater reads `manifest.json` through
`api.github.com` with `Accept: application/vnd.github.raw`, which reflects a push instantly
with no CDN delay.

Write the changelog in plain language for shop staff, not developers. Look at the existing
entries in `manifest.json` and match that voice: what changed, what it means for the person
using it, and what actually caused it when a bug is being fixed.

## Structure

`bt-portal/bt-portal.php` is the loader. Includes, in load order:

`users.php` (portal logins, login gate, identity) · `vendors-seed.php` · `vendors.php` ·
`db.php` (tables, migrations, nightly CSV and DB backup crons) · `rest.php` (all
`boomerts/v1` endpoints) · `shortcode.php` (the frontend app, 4800 lines) · `head.php` ·
`redirect.php` (`/stores/` redirects, `[bt_redirect_tab]`) · `woo.php` ·
`dtf-jobs.php` (DTF Studio orders → Transfers cards) · `exchanges.php` ·
`exchange-mail.php` · `exchanges-diag.php` · `omg-scanner.php` · `printavo.php` ·
`chipply-barcoder.php` (hidden) · `chipply-scanner.php` · `blank-orders.php` · `bruce-art.php` · `routing.php` (`/employees/<tab>`
deep links) · `bt-admin.php` · `admin.php` · `updater.php`

The plugin is a port of the old BT-Sched WPCode snippets (1 = DB, 2 = API, 3 = Frontend,
4 = Adminbar), which is why the file comments reference snippet numbers.

`includes/bt-admin.php` is **byte-identical across bt-portal, bt-catalog, bt-quote,
bt-accounts and bt-dtf**. Whichever plugin loads first defines `bt_admin_updates_panel()`; the rest
skip it via `function_exists`. Do not fork it. If it changes, re-copy it into all five in
the same release round. Anything plugin-specific goes above the panel, in that plugin's own
code.

**Where the update check lives is a fixed rule across the BT plugins:** the shared panel
is the last thing on the plugin's own top-level admin page. Never a separate Updates
submenu. BT Transfers was the one exception until its 0.7.5 and it is not coming back.

## Other > Accounts (0.51.0)

The pane only hosts BT Accounts' `[bta_staff_orders]`; all of its logic, REST and styling
live in the bt-accounts repo (`includes/staff-orders.php`). The menu item and pane render
only when that shortcode exists and the user has `bta_handle_orders`, which is granted per
person under BT Accounts > Shop staff, not by portal role. `btSwitchTab()` falls back to
Schedule when a tab's pane is missing, so `/employees/accounts` is safe for everyone.

`window.btpNewJob(prefill, onCreated)` (0.52.0) opens the normal New Job window with
`orderNum`, `customer`, `dueDate`, `notes`, `lineItems`, `dept` filled in, and after a
successful POST calls `onCreated` with the saved row. `btCloseModal()` clears the
hand-off, so cancel calls nothing. BT Accounts' Create job card button is the caller.

Sub-addresses (0.53.0): a second rewrite rule maps `/employees/<tab>/<item>/` to the page
with `btp_tab` + `btp_item` (`?tab=x&item=y` without pretty permalinks). JS helpers
`btpCurrentItem()` and `btpSetItem(tab, item)`; `btTabFromUrl()` reads only the first
segment. `btSwitchTab()` calls the Accounts loader after its pushState, so the tab always
reads the settled address. Only Accounts uses items so far (order number, lowercased).

## The browser tab's title (0.57.6)

The tab read `boomerts.com/employees/` because nothing on the page ever set a title and a
browser falls back to the address when there is none. `btp_document_title()` in `routing.php`
builds `Schedule · Boomer T's Portal` from `btp_portal_title()` (option `btp_portal_title`,
filterable, so renaming it needs no release) and `btp_tab_labels()`.

`head.php` sets it **two ways on purpose, and which one fires is the theme's call**: a theme
declaring `title-tag` support has WordPress render the tag and only wants the text, which is the
`pre_get_document_title` filter; a theme that does not declare it renders no tag at all, so
nothing passed to that filter is ever printed and we echo one. The echo is guarded on
`current_theme_supports('title-tag')`, so the page can never end up with two.

`btSetTitle()` in `shortcode.php` keeps it in step after that, called at the end of
`btSwitchTab()`, since switching tabs never reloads the page. A tab id with no label falls back
to the portal name alone, so a new tab added without a label entry degrades quietly.

## Auth model

Portal logins replaced a shared WordPress page password and a "Who are you?" name dropdown.

- Roles: `bt_portal_user` (everyday staff: schedule, stores, exchanges, scanners, quote,
  redirect) and `bt_portal_admin` (manages portal logins only, not a WordPress admin).
- Old dropdown names survive as `btp_legacy_name` user meta so `created_by`,
  `woo_completed_by` and day-note authors stay continuous. The header shows legacy name if
  set, else display name.
- Admin screen: **BT Portal → Portal Users**. In-portal account panel opens from the header
  name.
- New accounts get a generated readable password like `KTM-8412`, shown on screen and
  emailed. No links to expire. Characters ambiguous when read aloud (O/0, I/1) are avoided.
- Five failed attempts triggers a 15 minute cooldown; **Unlock** on Portal Users clears it.
- The portal page is excluded from page caching, since it renders the signed-in name.
- The login field reads "Username or email" (0.61.0) and accepts either — `sanitize_user()`
  passes `@`/`.` through untouched, and WP core's `authenticate` filter chain already resolves
  an email to the matching account, so `wp_signon()` needed no change, only the label.
- **Forgot password (0.61.0, AUTH-1).** `btp_forgot_form_html()` / `btp_handle_forgot()` in
  `users.php` is a portal-native `?btp_action=forgot` screen, reached from "Forgot your
  password?" on the login screen and "SEND ME A NEW LINK" on an expired set-password link.
  It does not invent a second token system: it still calls core's `retrieve_password()`, which
  is already a random key, sha256-hashed via `wp_hash_password()`, 1-hour TTL
  (`password_reset_expiration`), single-use, and already redirected to the portal's own
  set-password screen by the existing `btp_reset_message` filter. What this adds on top:
  - Identical response ("If that account has portal access, a reset link is on its way")
    whether the identifier matches no account, an account with no portal access, or a real
    portal account — core's own lost-password screen instead answers "Invalid username or
    email", which is an existence leak by wording.
  - Rate limiting on the request itself, which core has none of: 3 attempts per account per
    hour, 10 per IP per 15 minutes (`btp_forgot_rate_limited`/`_bump`), transient-based like
    the existing failed-login cooldown. A rate-limited request still shows the success message,
    on purpose — a different message under rate-limiting would itself leak existence.
  - Accepts username or email (`btp_find_user_by_login_or_email`), matching the login field.
  - **wp-login.php?action=lostpassword still exists and is not rate-limited by this plugin.**
    It's WP core, reachable directly, and this plugin can't disable it without blocking
    WordPress administrators out of their own lost-password flow. Everyone with portal access
    is also a WP user, so in principle someone could bypass the portal's cooldown by using the
    bare core URL instead. Left alone rather than patched blind: throttling a core AJAX/POST
    hook from a plugin, untestable against real WP core in this environment, on a site with no
    shell access to fix a mistake, was judged riskier than the gap itself. Flagged for Dillon.

### Google sign-in (0.60.0)

Verified against Google's own `tokeninfo` endpoint (`btp_verify_google_id_token()` in
`users.php`) — aud/iss/exp/`email_verified` all checked — rather than local JWKS, so there is
no new dependency in the zip. `BTP_GOOGLE_CLIENT_ID` (wp-config) or the `btp_google_client_id`
option (set on **BT Portal → Portal Users**, WordPress admin only) holds the OAuth Web client
ID; it is not a secret, it ships to the browser by design. The button is hidden everywhere
until one is set.

First sign-in auto-links onto an existing portal account only when the verified Google email
matches that account's own email and it has no Google link yet — never by email alone without
that match, never creating a new account. After that, sign-in is by `sub` alone and always
"remembered" (`wp_set_auth_cookie($id, true, ...)`, no checkbox on this path). The in-portal
account panel (open from the header name) also offers **Link Google account** / **Unlink**
while already signed in with a password; linking there has no email-match requirement, only a
409 if that Google `sub` is already linked to a *different* portal account. Unlinking never
locks anyone out — the password still works. A failed Google sign-in buys the same per-IP 15
minute cooldown as a failed password one, keyed separately so the two don't share a budget.

The sub -> user mapping lives in its own table (`wp_btp_google_links`, `PRIMARY KEY
(google_sub)`), not usermeta: usermeta has no cross-row unique index, so a plain
check-then-`update_user_meta()` left a race where two concurrent claims (e.g. the login
auto-link and the account panel's Link button firing at once) could both see "unclaimed" and
both win, linking one Google account to two portal logins. `btp_google_sub_claim()` does a
single `INSERT ... ON DUPLICATE KEY UPDATE` instead, so the table's own key decides the one
winner. The cooldown counters (`btp_bump_fail_counter()`) use the same atomic-upsert idiom for
the same reason — plain `get_transient()`/`set_transient()` is a read-then-write, so concurrent
failures can undercount and stretch past 5 attempts before locking.

## Security issue fixed, pending Dillon's confirmation before deploy

`includes/rest.php` used to register the legacy `boomerts/v1` routes with
`permission_callback => __return_true`, which meant **unauthenticated read and write**:
jobs (GET/POST/PUT/DELETE, status, reorder, sort), stores, store-categories, contacts,
day-notes, closed-days. Backups were already locked to a `bt_portal_backups` capability
in 0.27.0 because a restore silently replaces the entire board.

All of the above now require `btp_rest_can_access` (logged in + `bt_portal_access`),
the same gate `/account` already uses — the portal's own `btFetch()` already sends the
`wp_rest` nonce and relies on the login cookie, so no frontend change was needed.

Checked for customer-facing callers before changing this: no shortcode or JS in this
plugin calls these routes outside the signed-in portal tabs (Jobs, Stores, Contacts,
etc.), and none of bt-catalog, bt-quote, bt-spiritwear, bt-dtf, or bt-accounts reference
them — they use unrelated `boomerts/v1` routes (`catalog`, `quote`, `price`,
`bridge/style`) registered by those plugins. No search can rule out an external page
outside this org's repos, so **Dillon should confirm nothing public depends on anonymous
access to these specific routes before this ships.** The exchange routes and the Woo
order-completion route still use the nonce-only `btp_ex_perm`/`btp_woo_perm` model, since
those are the ones confirmed customer-facing.

## Secrets (this repo is public)

No password, login, token or key goes in this repo, not even in a seed or a note. Vendor
passwords are typed into the Vendors tab (stored encrypted). API keys go in wp-config.php
constants (`BTP_ANTHROPIC_KEY`, `BTP_PRINTAVO_TOKEN`) or in the encrypted options the admin
pages save. Never set `BT_VENDOR_KEY` to a new value on a live site: every stored password
would stop decrypting. `includes/updater.php` only accepts a `download_url` on
`raw.githubusercontent.com/strummer95/bt-portal/`.

## A new column needs a NEW migration gate (0.60.2)

Each migration in `db.php` is `add_action('init', ...)` with `if (get_option('<gate>')) return;` at
the top. **Adding a column to a migration whose gate is already set means it is never created**,
on any site that has run that migration - which is every site.

0.60.1 added `line_items` inside the `bt_schedule_db_migrated_v3` block. Every live site returned at
line one of that function, the ALTER never ran, and because `btp_create_job()` named `line_items`,
`$wpdb->insert` failed and **saving any new job came back "Error saving job. Please try again."**
Dillon hit it the next morning and a refresh could not help: there was no column.

- `line_items` now has its own gate, `bt_schedule_jobs_line_items_col`.
- `btp_jobs_cols()` / `btp_jobs_fields()` in `rest.php` filter both job writes through `SHOW COLUMNS`
  (cached per request), so a column the table does not have loses that one field instead of the
  whole save. `dtf-jobs.php` has filtered its insert this way since 0.55.0; this is the same guard on
  the main path. If the columns cannot be read at all, the fields are passed through unchanged.
- `created_by` is created by an **ungated self-heal** in `shortcode.php` (SHOW COLUMNS ... LIKE on
  every load). That pattern always runs and is the safest of the three.
- `tests/migrations.test.php` reads db.php's gates as text and fails if `line_items` is created by a
  spent gate; it fails on the 0.60.1 source and passes on this one.

## Things that will bite you

- **Modal id collisions with BT Quote.** The Quote tab renders BT Quote's
  `[bt_quick_quote]` shortcode inside the portal, so both plugins' markup is on the same
  page. A shared `btModalOverlay` id once made clicking a job card open BT Quote's hidden
  overlay instead. Portal ids and classes are `btp-` prefixed now. Keep it that way, and
  never reuse a bare `bt-` id.
- **The portal CSS reset** (`#bt-schedule-app *`) once outranked BT Quote's stylesheet and
  flattened the quote tool. It is wrapped in `:where()` so it contributes zero specificity
  and skips the `.bt-tool` subtree. Don't raise it.
- **Deep links need a permalink flush.** After updating, open the portal once to register
  the page. If a deep link 404s, Settings → Permalinks → Save once. Routing is built from
  whichever page holds the shortcode, not a hardcoded "employees".
- **Vendor passwords** are encrypted at rest with a key written to the uploads folder,
  falling back to the database if that folder is not writable. A silent failure there once
  regenerated the key on every page load, which would have made every stored password
  decrypt to nothing. Don't undo the fallback.
- **The exchanges query fix.** Comparing a text `meta_value` against an unquoted number
  forced a full scan of the order-item table on every load, ignoring the index, and got
  slower with every order ever placed until it hit the 30 second limit. Quote the value.
  Results are cached five minutes.
- **Don't delete `exchanges-diag.php`.** It exists because the exchanges failure took nine
  releases to pin down.

- **Synology Drive art paths (0.50.0, 0.50.1).** One Mac user works off site through
  Synology Drive, so his art paths arrive as
  `/Users/<n>/Library/CloudStorage/SynologyDrive-<connection>/...`. He only needs to
  *save* links; production PCs open them. `BT_ART_SYNC_HOST` plus
  `BT_ART_SYNC_FOLDER_TO_SHARE` convert them to UNC. The real server path is
  `\\BoomerTs\BTServer\1 - ARTWORK\...`: the synced `1 - ARTWORK` folder sits **inside**
  the BTServer share, it is not a share itself. Any other synced folder needs its own
  map line; do not go back to guessing the top folder is the share.

## Not in this repo (don't hunt for it)

These live on the site as snippets, not in any GitHub repo:

- **Customer exchange form, the exchange slip template, and the admin print slip.** One
  WPCode snippet (Universal/PHP, shortcode `[bt_exchange_form]`, functions `bt_exchange_*`).
  This plugin only **reads** the order meta that snippet writes (`_bt_exchange_items`,
  `_bt_original_order`, `_bt_school_team`). Before locking down the legacy
  `boomerts/v1` routes above, check whether that form calls any of them.
- **Spirit wear lead page** (`[bt_spiritwear]`, boomerts.com/spiritwear) and its
  **fundraiser clone** (`[bt_fundraiser]`). Code Snippets PHP. Fields `sw_*` / `fr_*`,
  leads email orders@boomerts.com, Meta conversion fires on `?sw=thanks`.

If a change is needed in one of these, say so and hand Dillon the snippet code to paste.
Don't create a repo copy of it.

## Repo hygiene

There are **38 versioned zips** committed at the repo root and the `.git` directory is
6.6 MB. Every release adds another. Worth pruning old ones at some point, but check with
Dillon first: `manifest.json` only points at the current one, so older zips are dead weight
rather than load-bearing.

## Working notes

- Compact, always. Dillon flags too much whitespace on every project.
- Text sizing errs UP: table body 15px or larger, headers and badges 13px or larger.
- Terse and results-first. Ship the actual deliverable, not narration.

## Other > Bruce Art (0.54.0)

`includes/bruce-art.php`, shortcode `[bt_bruce_art]`, tab id `bruceart`, slug `bruce-art`.
Hosts the Bruce site iframe embed (`boomerts.sites.askbruce.ai`) behind the portal login.
The SDK script is injected by `window.btpBruceArtLoad()`, which `btSwitchTab()` calls on
open, so it never loads on other tabs and the iframe is built while visible (resizeToFit
measures a real width). The SDK reads `embedContainer`, NOT `container`; without it it appends a new div to <body> (0.54.0 bug). Pane has no min-height on purpose: the fill sizing subtracts space below the iframe. Container id is `btp-bruce-embed`, not Bruce's stock
`bruce-embed`, to stay clear of the future catalog/quote Bruce embed. Site and SDK URLs are
`BTP_BRUCE_SITE_URL` / `BTP_BRUCE_SDK_URL` constants with filters. Hiding the embed does not
lock the Bruce site's own public URL.

## DTF Studio orders on the board (0.55.0)

`includes/dtf-jobs.php` writes the Transfers job card when a gang sheet order is paid for.
Before that, a card only existed if somebody read the new order email and typed one.

- Fires on `woocommerce_payment_complete` and the processing and completed status hooks.
  An unpaid order (pending, on hold) is deliberately left off the board.
- Recognises a DTF order from the gang sheet meta BT Transfers writes on the line items,
  including the public `Sheet File` / `Sheet Size` keys older orders carry.
- **Due date: today before 2pm, next day after, then rolled forward.** The roll is not
  cosmetic. `btGetWeekDays()` builds five columns from Monday, so a card dated Saturday or
  Sunday is in the table and on no column at all. Days at 0% capacity are skipped for the
  same reason; a day at reduced capacity is still open and is used.
- Dedup is three-sided and all three are load-bearing: `_btp_dtf_job_id` on the order, a
  lookup by `woo_order_id`, and **a lookup by order number against any Transfers card**.
  The last one is what sees a card somebody typed by hand, which carries neither of the
  other two.
- **Never hook `woocommerce_order_status_completed` here.** 0.55.0 did, and it duplicated
  every hand-typed card on day one: `btp_woo_complete()` calls
  `$order->update_status('completed')`, which fires that hook *synchronously, before*
  `woo.php` stamps `woo_order_id` on the card being completed. So the Complete Order
  button built a second card for the job it had just finished. Completion is the end of a
  job, never a reason to schedule one. Completed, cancelled, refunded, failed and trashed
  orders are all refused outright now.
- **The cutoff runs on `BTP_DTF_TZ` (America/Chicago), not WordPress's timezone** (0.55.2).
  This site's WP timezone is still UTC, the Lightsail default, so `current_time()` reads five
  hours ahead of the shop: 2pm fired at 9am and everything ordered between 9am and 2pm local
  went to the next day. Evening orders came out right by accident, because the UTC date had
  already rolled forward while the hour still read early and the two errors cancelled, which
  is why it surfaced only on a late-morning order. `btp_dtf_due_date_for($date, $hour)` holds
  the rule and is pure, so it can be tested without a clock.
- An order whose billing name is in `btp_dtf_inhouse_names` (Dillon Johnson) is carded as
  **In House Transfers** (0.55.2); shop work should not carry an owner's name into production.
- `btp_dtf_jobs_since` (0.55.1) records when the feature first ran. An order created before
  it is ignored forever, so a status change on an old order cannot drop it on today's
  board — which is how the pre-0.55.0 backlog landed on the 23rd.
- Reuses `woo_order_id` (from `woo.php`) and `auto_kind` (from `store-schedule.php`), so
  there is no migration. The insert is filtered through `SHOW COLUMNS` so an older table
  still gets its card.
- **Nothing here updates or deletes a card after it is written.** Once it is on the board it
  belongs to production. A cancelled or refunded order leaves its card standing.
- **Duplicate warning on hand-typed cards (0.55.5).** Saving a *new* job whose order number
  matches an `auto_kind = 'dtf'` card asks first (`btConfirmDtfDuplicate()` in
  `shortcode.php`, `GET /jobs/dtf-match` in `rest.php`, held to `btp_rest_can_access`). It
  searches the whole table, not the loaded week. **DTF cards only, on purpose:** Printavo
  jobs go on several days and Dillon does not want a popup for those. A failed lookup saves
  without asking. Edits never ask.

- **Account codes: whose name goes on the card (0.57.5).** Two people at the same business
  order under their own names, and the board needs to say the business. `btp_dtf_account_codes`
  (option, with a filter, seeded `tua15 => Team Up`) maps a discount code on the order to the
  customer name, so anyone there is covered the first time they order and a new account is one
  option entry. `btp_dtf_account_names` maps a billing name the same way and exists only as the
  backstop for an order that forgets the code. In House still wins over both.
  **Billing company is deliberately not consulted.** It is customer-entered, blank as often as
  not, and preferring it would quietly rename every other business order on the board. Note the
  no-update rule above still holds: cards already written keep the name they were written with,
  so a mis-named card is fixed by hand.

## Overdue list (0.56.0)

The red "jobs from previous weeks need attention" bar opens `#btpOverdueModal` (`btOpenOverdueList()` in
`shortcode.php`) instead of jumping to the oldest week. Same filter as `btCheckOverdue()`: due before this
Monday and not Complete/Notify Customer. Status saves go through the existing `POST /jobs/<id>/status`
one at a time (bulk included). Finished rows stay struck through until close; closing refreshes the week
only if something changed. **Go to** reuses `btSearchJump()`. `btGoToOverdue()` is now unused but kept.

0.56.1: cards with a blank due date are stored as `0000-00-00` (NOT NULL date column), sit on no week,
and were inflating the red bar. The list groups them last under "No due date" with Delete (no Done / Go to).
`btp_valid_due_date()` in `rest.php` now refuses POST and full PUT `/jobs` without a real Y-m-d date, and
the New Job form requires Due Date.

0.56.2, cause confirmed on a local WordPress + MariaDB running 0.55.5: any POST `/jobs` with no JSON body
(empty, form-encoded, or a plain GET with `?_method=POST`) inserted an all-blank `0000-00-00` card, and a
full PUT with no body wiped a real card to the same blank (`updated_at` later than `created_at`). The portal
UI cannot produce either (customer + dept required). Refused writes are logged to option
`btp_rejected_job_writes` (last 50: time, IP, user agent, referer, login). `GET /jobs/blank-history`
(`btp_rest_can_access`) looks each no-date card up by id in backups taken since the last restore (a restore
re-ids every card) and returns the newest non-blank version; the list offers Restore (full PUT of those
fields). Bulk delete covers only cards the backups show were always blank. The routes were later locked
down to `btp_rest_can_access` in 0.56.4 (see "Security issue fixed" above).

## Other > Blank Orders (0.57.0)

`includes/blank-orders.php`, shortcode `[bt_blank_orders]`, tab id `blanks`, slug `blank-orders` (alias
`blanks`). Phone camera flips through red-circled OMG/Chipply sheets; each photo is read server side by the
Claude API (`BTP_BLANKS_MODEL`, default `claude-opus-5-5`, JSON schema output, `fallbacks: "default"` with a
retry without it if the beta is ever refused). Raw `wp_remote_post`, not the PHP SDK: no Composer in a zip.

- Key: `BTP_ANTHROPIC_KEY` in wp-config, else option `btp_blanks_api_key` encrypted with the vendor key
  (`btp_vendor_encrypt`). Admin page BT Portal > Blank Orders has Save / Test / Remove. Never sent to the browser.
- Tables `bt_blank_batches`, `bt_blank_pages`, `bt_blank_items`. Code map is option `btp_blank_codes`
  (code => vendor, style, name), seeded with 5100 => S&S C2 Sport 5100.
- Photos in `uploads/btp-blanks/<batch>/<random>.jpg`, served only by `GET /blanks/pages/<id>/image` behind
  `btp_rest_can_access`. Bitnami ignores .htaccess, so the random name is the real protection for a direct URL.
- One page per read request, driven by the browser (2 at a time). A page is claimed (`status = reading`)
  before the API call so two screens never pay twice; a claim older than 5 minutes counts as dead.
- Re-reading a page replaces every line from that page, corrections included (the screen warns). Lines
  added by hand have `page_id = 0` and are never touched.
- Auto capture thresholds were measured on mock sheets, see the comment at the top of the file. Do not
  switch the same-page test back to a plain pixel difference: it cannot tell a new sheet from a nudged one.
- `btSwitchTab()` calls `btpBlanksLoad()` on open and `btpBlanksLeave()` on every other tab, which stops the
  camera. The camera also stops when the page is hidden.
- Testing locally: WordPress on SQLite works (sqlite-database-integration drop-in). The default block theme
  texturizes inline scripts (`&&` becomes `&#038;&#038;`) and breaks every portal tab; turn off
  `run_wptexturize` there. The live site renders through Elementor's blank template and does not do this.
  Chromium's `--use-file-for-fake-video-capture=<y4m>` drives the auto capture end to end.

## Other > Follow Up (0.59.0)

`includes/followup.php` (rules + Printavo sync), `includes/followup-mail.php` (the email and
Microsoft Graph), `includes/followup-page.php` (REST, admin screen, `[bt_follow_up]`). Tab id
`followup`, slug `follow-up` (alias `followup`). Tables `bt_fu_orders`, `bt_fu_cards`, `bt_fu_log`.
No AI anywhere in this feature.

- **Who shows up.** Orders group into (contact email, event) and the group's **last** order decides:
  its month and day rolled to the nearest time that date comes round, due if that lands between
  `btp_fu_lookback_days` (14) days PAST and `btp_fu_window_days` (45) days out. Checking the last order and not any order is what stops an
  event that already moved to June from reappearing every November - there is a test for exactly
  that. A **card is a person**, not an event, so somebody running three teams gets one card and one
  email listing all three, and the card sorts on its soonest event.
- **Reorders drop out on their own.** Any order for the same email *or the same company* due later
  than the order that opened the window counts, which is what catches the reorder placed by the
  athletic director instead of the coach. The card is kept and marked, never deleted.
- **Event names are a guess**, from imprint details first (that text is what goes on the garment),
  then line item descriptions, then the nickname. A rename is stored in `event_manual`, a column the
  sync never writes, so it survives every later sync.
- **A rename moves the whole event, not one invoice** (`btp_fu_rename_targets()`). Renaming a single
  order splits its group, and the orders left behind regroup under the old name as a phantom second
  event on the same card, due the same week. Found in testing; do not 'simplify' the endpoint back
  to a one-row update.
- **Empty dates.** `date_create_immutable('')` is *now*, not a failure, so a row with no due date
  read as due today. Every date entry point goes through `btp_fu_is_ymd()` first.
- **Sync.** Reuses the existing `BT Portal > Printavo` credentials through `btp_printavo_gql()`;
  there is no second place to put a token. Backfill walks backwards a year at a time from today to
  2020-01-01, a few pages per cron run, keeping its place in `btp_fu_sync_state`; then it flips to
  daily and only asks for what changed. `first` is capped at 25 by Printavo and the complexity
  budget is 25000, so every nested connection carries its own `first` - without those the whole
  query is rejected rather than trimmed.
- **The query shape is written to Printavo's documented API and has not been run against the live
  one from a dev machine** (the container cannot reach printavo.com, same as bt-catalog's supplier
  calls). `btp_fu_nodes()` accepts `nodes` or `edges { node }` for that reason, and the admin screen
  has **Run one batch now** which surfaces the real error. Confirm against the live API before
  trusting a backfill.

### Layout (0.59.1)

Built to match **Online Stores**, because that is the shape Dillon reads: fixed table, condensed
uppercase headers on `--g100`, collapsible dark group headers (Due now / Next 2 weeks / Later), and
the same card fallback under 640px. Row columns are order #, last year's date, customer,
organization, nickname, event, status. Clicking a row opens the panel underneath it - contact, past
orders, notes and history on the left, the editable email and the Send / Replied / Not this year /
Snooze / Reset buttons on the right. No modal, so nothing to come back from.

Two things that bit, both fixed:
- The row rule (`white-space:nowrap; overflow:hidden`) is inherited by the detail `<td>` as well, and
  the email ran straight out of the side of the table. `.fu-detail > td` resets all three.
- The table and the phone cards each render their own copy of the panel, so a draft written into one
  lands in the hidden one half the time. `panelsOf()` returns both and everything writes to both.

### Which way the mail goes out (0.59.1)

`btp_fu_transport()`: **`wp` by default**, `graph` optional. WordPress is the default because the
portal already sends exchange notices through `wp_mail()` and they arrive, so the page is usable the
day it lands with nothing to set up. Graph is the upgrade for when outreach starts landing in junk,
which is a risk this mail carries and the exchange notices do not: an exchange notice goes to
somebody waiting for it.

**Whether `wp_mail()` is good enough here is a fact about the site, not about this code.** An SMTP
plugin pointed at Microsoft 365 is already authenticated and Graph adds nothing; raw PHP `mail()`
off the Lightsail box is not authenticated for boomerts.com at all and sending outreach that way is
how a domain's reputation gets damaged. The From and Reply-To are both set to
`btp_fu_sender()`, but a relay is free to rewrite From - which is why Reply-To is set too, since a
reply is the entire point. **BT Portal > Follow Up > Send me a test** settles it in one go.

### Ignore: one-off jobs (0.59.2)

Table `bt_fu_ignored`, keyed **(contact_email, event_key)**, unique. Distinct from `not_this_year`,
which is a decision about one cycle on the card and lapses with it; this is a decision about the
event and does not. Keyed on the event and not on the person, so ignoring the 5K somebody ran once
does not also bury their team shirts every November.

`btp_fu_cards_from_rows()` takes the ignored set as its fourth argument and **keeps** ignored events
rather than dropping them, flagging each `ignored` and the card `all_ignored`. That is what lets the
Ignored filter list them and the panel offer **follow up again**; a card is only hidden from the
working filters when every one of its due events is ignored. The button sits next to the event in
the expanded panel, not with the card-wide buttons, because one card can hold a one-off and
something that comes round every year.

**Where the button lives (0.59.3).** Dillon looked for it in the row with Send / Replied / Not this
year / Snooze / Reset and it was not there, and said he could not tell what the ignore was tied to.
It is now **Never again** in that row, acting on every event on the card, with a line underneath
naming what it will stop and how it differs from Not this year. The per-event links stay, but only
render when a card carries more than one event; on a single-event card they said the same thing
twice. The word "event" is not shown to anyone - the prompt names the actual events and the person.

### Sending from orders@boomerts.com

orders@ is a Microsoft 365 **shared mailbox**, so there is no password to send with. Mail goes
through Graph `sendMail` on an app registration, `saveToSentItems` on so the shop's own Sent Items
shows what went out. What Dillon has to set up, once:

1. **Entra admin centre > App registrations > New registration.** Single tenant. No redirect URI.
   Copy the **Application (client) ID** and **Directory (tenant) ID**.
2. **API permissions > Add > Microsoft Graph > Application permissions > `Mail.Send`**, then
   **Grant admin consent**. Application, not Delegated: there is no signed-in user on a cron.
3. **Certificates & secrets > New client secret.** Copy the value immediately; it is shown once.
   Note the expiry - sending stops dead on the day it lapses.
4. **Narrow it to the one mailbox.** `Mail.Send` as an application permission is otherwise every
   mailbox in the tenant. In Exchange Online PowerShell:
   `New-ApplicationAccessPolicy -AppId <client id> -PolicyScopeGroupId orders@boomerts.com
   -AccessRight RestrictAccess -Description "BT Portal Follow Up"`.
   Check it with `Test-ApplicationAccessPolicy -Identity orders@boomerts.com -AppId <client id>`.
5. **BT Portal > Follow Up**: paste tenant, client, secret, confirm the sender, press **Test the
   connection**. The secret is stored with `btp_vendor_encrypt()` and never reaches the browser.

A 403 on send almost always means step 4 does not cover this mailbox; the error says so in words
rather than leaving a status code.

**Why not SMTP AUTH**, since it is fewer steps: Microsoft disables SMTP AUTH per tenant by default,
a shared mailbox has no password so it needs a licensed account to send as it, that account's
password would then sit in the database, and basic auth cannot be scoped to one mailbox the way an
ApplicationAccessPolicy can. Longer to set up once, narrower forever.

### The email

Template is an option, first line `Subject:`, placeholders `{First}` `{Event}` `{Month}`
`{STORE_LINE}`. Several events reuse the single-event wording rather than needing a second
template: `{Event}` becomes "A, B and C" and `{Month}` becomes "season", so "your {Event} shirts
last {Month}" reads correctly either way. The subject is the one special case, because
"A, B and C shirts" is a poor subject line, so it becomes "Your shirts from last year".
`{STORE_LINE}` is only filled in when the event is at least `btp_fu_store_weeks` (6) weeks out,
because an online store takes time to set up. No name on file reads "Hi there,", never "Hi ,".
**Nothing sends itself**: Send opens an editable preview, a person clicks, and the send is logged
on the card. The recipient is NOT taken from the browser, so an edited preview cannot be re-aimed.

### Amount filter and bulk Never again (0.59.4, 0.59.5)

0.59.4 took the popup off Never again at Dillon's request; it acts on click. 0.59.5 adds a **Last order
under $** box next to the filter pills and a **Total** column. An event's amount is its last order
(`e.orders[0].total`). A card passes if any event is under, the row then shows that event, and the bulk
button (`POST /followup/ignore-bulk`, items of email + cycle + event key, cap 1000) touches only the
events that are under, so a $45 polo does not take an $850 yearly order on the same card with it.
On the Ignored pill the same button undoes. Bulk is click-twice-within-5s, not a popup. The page's
`.fu-btn` click handler is scoped to `[data-act]` so it does not swallow the bulk button.

### The list starts BEFORE last year's date (0.60.4)

`btp_fu_next_anniversary()` only ever returned a future date and
`btp_fu_days_out_if_due()` threw away anything negative, so a customer fell off the list on
the morning their date went by. The person most worth calling vanished, and the top of the
list was always somebody whose date had not arrived. Dillon: "i want it to go 1 year and 2
week back, and then keep going from there ... so the top one should be from about 54 weeks
ago ... so i can see whats coming up". He corrected himself mid-thought, and the correction
is the spec: from 54 weeks ago the list moves **forward** in time, not further back.

- `btp_fu_anniversary_from($due, $today, $lookback)` is the real function now;
  `btp_fu_next_anniversary()` is a wrapper passing 0, so every old caller behaves as before.
- **Its loop starts a year EARLY (`$i = -1`), not at the current year.** In January the
  nearest anniversary belongs to *last* year: on 2027-01-05 a December 28th event's nearest
  date is 2026-12-28, which a loop beginning at 2027 can never reach. Without that the
  lookback silently does nothing for the first fortnight of every year.
- `days_out` can now be **negative**, and `btp_fu_bucket()` gives those their own
  `passed` bucket. **A bucket with no entry in the JS `GROUPS` list renders nowhere**, so
  adding a bucket means adding it there too - and to the filter pills.
- `cycle_year` comes off `next_due`, so a passed card keeps the SAME key it had in the
  45 days before the date (`email|2026`, not `|2027`). That is what makes "Emailed" on the
  20th still show on the 26th. Changing how `next_due` is derived would silently orphan
  every stored card state.
- Sorting did not change: cards were always ordered by `next_due` ascending, which is
  already forward in time. Only the start of the range moved.
- The status line says both ends ("14 days past to 45 days ahead"); "in the next 45 days"
  stopped being true.
- `tests/followup-lookback.test.php` runs the real builder with no WordPress and no clock,
  and fails four ways on the 0.60.3 source. The behavioural checks come first on purpose so
  that run reports real failures rather than a fatal on a missing function.

### Time frame filter (0.60.3)

`btp_fu_next_anniversary()` rolls a due date forward to the next time that date comes round,
**for ever**. An event last ordered in 2021 and never repeated still produced a card every
year, so people who stopped ordering years ago sat in the list next to the ones who ordered
last season. Dillon: "i dont want to see stuff from 2 years ago by default".

`Last ordered within` (`#fuYears`) sits with the amount box: 1 year (default), 2, 3, 4, 5+.

- **Client side, like the amount box.** The server still sends every due card; nothing about
  `btp_fu_build_cards()` or the REST payload changed.
- **The age is counted off the YEAR PARTS of `last_due` and `next_due`, not a day count.**
  The anniversary roll makes them a whole number of years apart by construction, so the
  subtraction is exact. An order 354 days old is one year back; a day count would floor it
  to zero and the default would hide the very people it is meant to show.
- **"5+ years" carries the value 99**, not a flag. No event is 99 anniversaries old, so "no
  limit" falls out of the same `<=` test and there is no special case to get wrong.
- **Widening is cumulative.** 3 years means the last three years, not only the third.
- `visibleEvents()` is the one gate - age and amount together. The row's lead event, the
  bulk Never again plan, and the count all read it, so what is on screen, what the header
  claims and what the bulk button would touch cannot disagree. Do not let any of them go
  back to reading `underEvents()` directly.
- **The status line counts the filtered list** (`4 of 30 customer(s)`), and `setStatusLine()`
  is called from `render()` rather than only from `load()` for that reason. With a filter on
  by default, a header claiming 30 above four rows reads as a broken list.
- An empty list says how many people the time frame is holding back and how to see them,
  rather than "Nobody to chase here" - which would be a lie, and sends somebody hunting for
  a bug that is not there.
- `tests/followup-years.test.js` lifts the two rules out of the page and covers the 354-day
  case, the cumulative widening, and 5+ meaning no limit.

## Other > Halftoner (0.60.0)

The tool is its own plugin, **BT Halftoner** (`strummer95/bt-halftoner`, shortcode `[bt_halftoner]`), the
same arrangement as the Quote tab and BT Quote. The portal only hosts it: menu item and pane render
when `shortcode_exists('bt_halftoner')`, tab id `halftoner`, slug `halftoner` (alias `halftone`).
`btSwitchTab()` calls `window.bthShow()` on open so the previews redraw at a real width. All of the
halftone logic, and its notes, live in that repo. An early 0.60.0 build had the tool inside the portal;
it was moved out before release at Dillon's request.
