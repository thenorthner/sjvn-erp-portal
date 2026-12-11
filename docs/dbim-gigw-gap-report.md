# SJVN ERP Portal: DBIM v3 + GIGW 3.0 Gap Report

Audit of the current code in `/Users/kshitijsharma/Downloads/sjvn` against `docs/dbim-gigw-checklist.md`. Audit date: 10.12.2026.

Method:
- Read every shared partial, every page and every PHP endpoint.
- Probed the running dev server (`php -S localhost:8000 -t .`, PHP 8.5.8) with `curl -I` and `curl`. No data-changing request was sent; findings on `update.php`, `save_user.php` and `delete.php` come from reading the code.
- Computed contrast ratios with the WCAG formula.
- `file:line` refers to the file as it is today.

Status labels:
- **MEETS**: the item is satisfied.
- **PARTIAL**: some of the item is done; the rest is listed under "Change".
- **MISSING**: nothing exists for the item.
- **CONFLICTS**: something exists and contradicts the rule. It must be changed, not just added to.
- **SILENT**: the checklist marks the item as not required. The note records what the code does.
- **UNVERIFIED**: depends on production hosting or files that cannot be checked from this code.
- **n.a.**: the feature does not exist in the portal.

WP = the work package that owns the fix (see Part C).

---

## Part A. Summary

Totals for Part B (220 rows): **MEETS 41**, **PARTIAL 47**, **MISSING 73**, **CONFLICTS 38**, SILENT 7, UNVERIFIED 7, n.a. 7. The portal is a well-built accessible base with the wrong brand system and serious security holes. No item is out of reach.

### A.1 Blockers (fix before anything else ships)

1. **`load.php` returns every user's name, email, phone, employee ID, department and role to anyone, without signing in.** The file has no session or role check (`load.php:1-5`). `curl http://localhost:8000/load.php` returns the full users table as HTML. GIGW 5.3.1 A(l); DPDP. → WP4b
2. **`update.php` has no authentication and builds SQL from raw `$_POST` values** (`update.php:4-36`). An anonymous POST can set any user's `role='admin'` or `password`, and every field is open to SQL injection. Not exercised, because exercising it would change data. GIGW 5.3.1 A(l), A(p); 4.3.1 S8. → WP4b
3. **PHP source and dev files are web-readable:**
   - `.taste-skill/about.php.review-bak`, `contact.php.orig` and `portal.php.orig` are served as plain text. `curl` returns `<?php session_start(); ...`.
   - `setup.sql` (with test logins in a comment), `hash.php`, `docs/*.md`, `.taste-skill/build.json`, `shots/*.png` and `partials/*.php` all return 200.
   - GIGW 5.3.1 A(c), A(g). → WP4
4. **Sessions:**
   - The cookie is `Set-Cookie: PHPSESSID=…; path=/`, with no `HttpOnly`, `Secure` or `SameSite`.
   - `session.use_strict_mode` is Off.
   - The session ID is not regenerated after login (`login.php:85-88`, `149-152`).
   - There is no CSRF protection anywhere, and delete is a GET (`delete.php:15-22`).
   - GIGW 5.3.1 A(e); ASVS. → WP4 + WP4b
5. **Errors and fingerprinting:**
   - `display_errors=STDOUT` and `X-Powered-By: PHP/8.5.8`.
   - DB errors are echoed to the browser (`save_user.php:62`, `update.php:41`, `delete.php:33`, `login.php:135`).
   - Unknown URLs return **200 with the home page** (`curl /nope.php` → 200, 28 KB home). There is no custom 404/403/500 page.
   - GIGW 5.3.1 A(c), A(d). → WP4
6. **The database runs as `root` with an empty password, and the credentials are in the source** (`db.php:6`). GIGW 5.3.1 B(c), A(b). → WP4
7. **No CAPTCHA, no login rate limit, and new users' plaintext passwords are emailed** (`save_user.php:41-56`). GIGW 5.3.1 A(f), A(k). → WP4b
8. **Brand identity conflicts with DBIM on every page:** off-palette colours (#1a4be0, #111111, sky ground), Instrument Sans and DM Mono instead of Noto Sans, no Header 3 / Lockup 3B, a footer that is not the Fig 33 footer, and pill buttons. → WP1, WP2, WP3
9. **Mandatory pages are absent:**
   - Help, Sitemap, Feedback, Website Policies (Copyright, Hyperlinking, Privacy, Terms), Archives, Related Links, Cookie Settings and Search.
   - Also missing: the National Portal link, "Last updated on", the lineage statement, the cookie banner and Hindi.
   - → WP3, WP6, WP7
10. **Wrong and broken documents:**
    - "Litigation management", "MDCC" and two other manual entries open `pdf/TCS Tech Proposal_Odisha GRIDCO MBC` (`pdf.php:21-22,85,113`). That looks like a vendor proposal for another utility, not an SJVN manual.
    - 5 manuals point to a `pdfs/` folder that does not exist (`pdf.php:16,27-29`, plus `o16`), and the library shows them as "File missing".
    - The footer links to `http://127.0.0.1:5000/` (`footer.php:37`).
    - `documents.php`, which the user dashboard fetches (`user_dashboard.php:315`), does not exist.
    - GIGW 5.4.7, 5.4.8, 5.1.3. → WP5, WP4b, WP3

### A.2 What already works (keep it)
- `password_hash`/`password_verify`, and prepared statements in `login.php`.
- Real TOTP second factor (`totp.php`, `login.php:64-174`).
- `htmlspecialchars` on most output.
- One shared header and footer include, so nav order and labels are mostly consistent.
- A visible `:focus-visible` ring (`system.css:200`).
- `role="status"`/`aria-live` on dynamic messages.
- Labelled form fields with correct `autocomplete` tokens.
- Escape closes the mega menu and the PDF viewer.
- Pause controls on animated loops.
- Good alt text, and licensed photographs with a credits page.
- UTF-8 throughout.
- No zoom lock.
- No uppercase paragraphs.

---

## Part B. Item-by-item audit

### B.1 Design tokens

#### 1.1 Primary colour group

| # | Checklist item | Status | Evidence | Change needed | WP |
|---|---|---|---|---|---|
| 1.1a | One DBIM colour group across all pages | **CONFLICTS** | `partials/head.php:38-42` accent `#1a4be0`, ink `#111111`, inverse `#111111`. `system.css:101` sky ground `#c6d3df/#d6e0e9/#3f6a92`. `map.php` has its own navy/cyan/gold palette. None of these is a DBIM group. | Replace the `:root` block in `head.php` with the Blue group tokens (table below). Remove `data-ground="sky"` from `<html>` (`head.php:12`), or remap the `--ground-*` variables in `system.css` to V4 `#A3BBF3` / V5 `#D2DFFF`. Delete `map.php` (decision D16). | WP1, WP5 |
| 1.1b | All other colours from the functional palette | **CONFLICTS** | `sjvn.css`: 34 `#fde8e6/#b42318`, 39 `#e7f4ec/#17673f`, 42 `#fdf0dc/#8a5300`, 108 `#b42318`, 129 `#fbe6e3/#8f1d12`, 187 `#a3271b`, 189-190. `system.css:1249` error `#d92d20` mix. `admin_dashboard.php:71`, `login.php:212`, `calender.php:92` use hard-coded reds and greens. Surface `#f4f4f4` and muted `#6b6b6b` are not in Table 1. | Map: success `#198754`, error `#DC3545`, warning `#FFC107` (with `#150202` text), info `#0D6EFD` (icons and borders only), surface Linen `#EBEAEA` or V5 `#D2DFFF`, muted Grey 03 `#606060`. Replace every hard-coded hex in `sjvn.css`/`system.css` with these tokens, and every inline hex in the pages. | WP1 (css), WP4b/WP5 (page `<style>` blocks) |
| 1.1c | Group complements the brand colour (Blue) | **PARTIAL** | The intent is right ("SJVN's own blue", `head.php:5`), but `#1a4be0` is not `#162F6A`. | As 1.1a. | WP1 |
| 1.1d | Text-on-colour per Fig 17 (V3 carries no text) | **PARTIAL** | Today the accent pill `.hol-tile__when` has white text on `#1a4be0` (6.72:1, `sjvn.css:230`) and `.cal-days .hol` has white text on the accent (`sjvn.css:109`). These pass now, but the mapping must be re-checked after the switch. | After the switch: white on `#162F6A`/`#214AAB` only; `#150202` or `#162F6A` on `#A3BBF3`/`#D2DFFF`; never text on `#5279D7`. | WP1 |
| 1.1e | Every text and UI pair meets 4.5:1 / 3:1 | **CONFLICTS** | Text passes: ink 18.9:1, muted 5.33:1, muted on `#f4f4f4` 4.85:1. **UI boundaries fail:** `--line-strong` is about 1.56:1 on white (`system.css:154`). Input borders (`system.css:1242`), OTP boxes (`sjvn.css:134`), the library search box (`sjvn.css:68`) and the secondary button border all use it. | Input, select and textarea borders use Grey 03 `#606060` (6.29:1 on white, 5.24:1 on Linen). Grey 02 `#8E8E8E` gives only 2.73:1 on Linen, so do not use it on surface grounds. Keep Linen for decorative card and table borders. | WP1 |

#### 1.2 Functional palette

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 1.2a | Body text Deep Earthy Brown `#150202` | **CONFLICTS** | `--p-ink: #111111` (`head.php:39`) | `--p-ink: #150202` | WP1 |
| 1.2b | Deep Blue `#1D0A69` not used | **MEETS** | Not present | n.a. | n.a. |
| 1.2c | Links in key colour (or `#0D6EFD`) | **CONFLICTS** | `a { color: inherit; text-decoration: none; }` (`system.css:175`). `.link` uses ink colour (`system.css:482`). | Links in body text: `color: #162F6A; text-decoration: underline;` On dark grounds: white plus underline. | WP1 |
| 1.2d | Status colours from Table 1 | **CONFLICTS** | As 1.1b | As 1.1b | WP1 |
| 1.2e | No white text on Linen | **MEETS** | Not present | Keep | n.a. |

#### 1.3 Typography

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 1.3a | Noto Sans | **CONFLICTS** | `head.php:30` loads Instrument Sans + DM Mono from Google Fonts. `head.php:43-45` sets them as `--font-*`. `map.php` uses Rajdhani and DM Sans. `credits.html:9` uses system-ui. | Self-host Noto Sans (400/500/600/700) and Noto Sans Devanagari as WOFF2 in `assets/fonts/`, with `@font-face` and `font-display: swap`. Set `--font-display` and `--font-text` to `"Noto Sans", "Noto Sans Devanagari", sans-serif`. Drop DM Mono: set `--font-mono` to Noto Sans with `font-variant-numeric: tabular-nums` (Noto Sans Mono is acceptable only for code samples). Remove the Google Fonts `<link>`s (`head.php:28-30`). | WP1 |
| 1.3b | Weights 400/500/600/700 only | **PARTIAL** | The variable axis is 400..700, which is OK. `--display-stretch: 96%` (`head.php:49`) and the `wdth` axis are not DBIM. `.nav__logo` uses 600, fine. | Remove `--display-stretch` and the `wdth` axis. Headings use 600 or 700. | WP1 |
| 1.3c | Noto Sans Devanagari for Hindi | **MISSING** | No Hindi anywhere | Load it (1.3a) and use it through `:lang(hi)`. | WP1 |
| 1.3d | UTF-8 | **MEETS** | `head.php:14`; `Content-type: text/html; charset=UTF-8`; `setup.sql:3` utf8mb4 | Also call `mysqli_set_charset($conn,'utf8mb4')` in `db.php`. | WP4 |
| 1.3e | Left-aligned body; table text left, numbers right, headers centred | **PARTIAL** | Body is left (centred heads are forced left, `system.css` `.section-head--center`). Admin table: all `th` are `text-align:left` (`sjvn.css:176`); the `td.num` cells (employee ID, phone, `load.php:53-54`) are not right-aligned. | `.tbl th { text-align:center }`, `.tbl td.num { text-align:right }`. Phone and employee ID are identifiers, so left-aligning them is defensible; decide and document. | WP1 |
| 1.3f | No all-caps sentences | **MEETS** | No `text-transform: uppercase` in `sjvn.css`/`system.css` | Keep. Short labels such as "USEFUL LINKS" may use caps. | n.a. |
| 1.3g | Real text, not images of text | **MEETS** | The hero "ERP window" is HTML (`index.php:58-85`) | Keep | n.a. |
| 1.3h | DBIM type scale (H1 36/24, H2 24/20, H3 20/16, P1 16/14, P2 14/12, Small 12/10) | **CONFLICTS** | `system.css:67-78`, `115`: `--t-h1` clamp 38→72px, `--t-h2` 30→48, `--t-h3` 24 (28 at 1024+), `--t-lead` 18/20, `--t-card` 18/20, `--t-label` 13, `--t-stat` 28→38. `.hol-tile__day` 40px (`sjvn.css:227`), `.otp input` 24px, `.ct-links a` 17px (`contact.php:27`), 9-11px inside decorative mock-ups. | Replace with: `--t-h1:2.25rem`, `--t-h2:1.5rem`, `--t-h3:1.25rem`, `--t-body:1rem`, `--t-small:.875rem`, `--t-label:.75rem`. Mobile (<640px): `1.5rem/1.25rem/1rem/.875rem/.75rem/.625rem`. Map `--t-lead` to `--t-body` and `--t-card` to `--t-h3`. Map `--t-stat` to `--t-h2` (Semi-Bold). Remove every page-level px font size and use the tokens. | WP1 (tokens), WP5/WP4b (page `<style>` blocks) |
| 1.3i | Breakpoint documented (SILENT) | **SILENT** | Kit uses 639/640 and 1023/1024 (`system.css:107-115`) | Document "mobile = below 640px" as the project decision (D20). | WP1 |
| 1.3j | Sizes in rem; text resizes to 200% | **PARTIAL** | Every token is in px. Browser zoom works (no `user-scalable=no`, `head.php:15`), but the on-page A+/A− controls (2.3) need rem. | Convert all type tokens and spacing tokens to rem so that `html{font-size}` scaling works. | WP1 |
| 1.3k | Line height 1.2-1.5 | **CONFLICTS** | `h1` 1.04, `h2` 1.1 (`system.css:186-187`); `.t-stat` 1; body 1.55 | Headings 1.25, body 1.5, labels 1.4. | WP1 |
| 1.3l | Survives text-spacing overrides; no fixed-height text boxes | **CONFLICTS** | Sections have a fixed `height: calc(var(--h)*100svh)` at 1280px and up (`system.css:223`). The hero is fixed at `100svh`. `.btn` has a fixed `height:44px` with `white-space:nowrap` (`system.css:427-430`). `.nav` is fixed at 72px. Calendar cells are fixed at 28px or 21px (`sjvn.css:106`, `calender.php:114`). With 1.5× line height and 2× paragraph spacing, content overflows into the next section. | Change section and hero `height` to `min-height` at every width. Buttons: `min-height` with `height:auto`, and allow wrapping. Calendar cells: `min-height`. Test with the WCAG text-spacing bookmarklet at 1280, 1440 and 390px widths. | WP1 |
| 1.3m | Heading hierarchy without skips | **PARTIAL** | Pages go h1→h2→h3. `index.php:66` `<h4>` and `:81` `<h5>` sit inside the decorative mock-up (`aria-hidden`), but they read out of order with CSS off. `footer.php:23` h2, then h3 columns. | Change the mock-up headings to `<div>`/`<b>`. | WP5 |
| 1.3n | Moderate line length | **MEETS** | `.section-head p { max-width:60ch }` | Keep | n.a. |

#### 1.4 Icons

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 1.4a | Icons from the DBIM Toolkit (or the same style) | **PARTIAL** | Lucide line icons served from local files (`partials/icons.php:2`, `assets/icons/ui-*.svg`, 2px stroke) | Swap to DBIM Toolkit line icons where an equivalent exists. Keep Lucide only where the Toolkit has no icon, and record it in `assets/icons/icons-credits.json`. | WP1 (icon files), WP2 (header icons) |
| 1.4b | One style (Line) | **MEETS** | All `ui-*.svg` are stroke icons. The SAP and Google Authenticator brand logos are logos, not icons. | Keep | n.a. |
| 1.4c | Sizes 24/32/48/64 only | **CONFLICTS** | `.ic-tile svg` 22px (`sjvn.css:63`), `.app-nav svg` 18 (`sjvn.css:154`), `.portal-row__host svg` 16 (`sjvn.css:219`), `--icon:16px` (`system.css:82`), header chevron 12px (`header.php:10`), `.auth__step .ic` 16 (`login.php:195`), `.tfa .ic` 16 (`admin_dashboard.php:70`) | Two icon tokens, `--ic-sm: 24px` and `--ic-md: 32px`, with each SVG drawn in a 20px live area plus 2px padding. Use them everywhere. A chevron inside a nav link may stay inline-text size only if you treat it as a text glyph; otherwise make it 24px. | WP1 (css), WP2 (header) |
| 1.4d | PNG/WEBP/SVG | **MEETS** | SVG | Keep | n.a. |
| 1.4e | Icon colour `#162F6A` or white only | **CONFLICTS** | `.ic-tile` uses the accent `#1a4be0` (`sjvn.css:62`); muted grey icons `.lib-search svg` (`sjvn.css:70`); green `.tfa--on` (`admin_dashboard.php:71`); `.portal-row__ic` accent | Every icon is `color:#162F6A`, or `#fff` on V1/V2 grounds. Status meaning goes in text, never in icon colour alone. | WP1, WP4b |
| 1.4f | Never stretched | **MEETS** | `width:auto` and `height` set | Keep | n.a. |
| 1.4g | Icons on images: 80% black overlay | **n.a.** | No icons on photographs | n.a. | n.a. |
| 1.4h | Tooltips / hover text on icons | **MISSING** | Icon-only controls (menu toggle `header.php:54`) have `aria-label` but no visible tooltip | Add `title` and a CSS tooltip on the language, accessibility, menu and close buttons, e.g. "Translate this page!" | WP2 |
| 1.4i | Accessible names; decorative icons hidden | **MEETS** | `icon()` adds `aria-hidden="true" focusable="false"` (`partials/icons.php:15`); the toggle has `aria-label="Menu"` | Keep | n.a. |

#### 1.5 Buttons

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 1.5a | Consistent CTA size and padding | **PARTIAL** | `.btn` is 44px (`system.css:427`). Other sizes: `.btn--sm` 36px (`sjvn.css:186`), `.btn--xl .btn--wide` in the footer (`footer.php:26`), and nav buttons at 15px font (`system.css:689`). | One CTA size (min-height 44px, padding 0 24px, text P1 16px). Keep `--sm` only for table row actions. Drop `--xl`. | WP1, WP3 |
| 1.5b | Enabled, hover, focus and disabled states | **PARTIAL** | Hover (`system.css:434`) and focus (`:focus-visible`, `system.css:200`) exist. **There is no disabled style anywhere** (no `:disabled` rule), yet `#verifyBtn` starts disabled (`login.php:288,339`). | Add `.btn:disabled, .btn[aria-disabled=true] { background:#C6C6C6; color:#606060; cursor:not-allowed }`. The text on that grey is 3.1:1; WCAG exempts inactive controls, but check the result is readable. | WP1 |
| 1.5c | Fig 19 pattern (tint enabled, darker hover, 2px focus outline) | **CONFLICTS** | `data-buttons="pill"` (`head.php:12`) gives radius 999px (`system.css:441`), a "›" after the label and a tinted grey secondary (`system.css:443`) | Set `data-buttons="solid"` and `data-radius="sharp"` (4px). Primary: `#162F6A` with white text, hover `#214AAB`. Secondary: `#D2DFFF` with `#162F6A` text, hover `#A3BBF3`. Focus: 2px `#162F6A` outline with 2px offset. | WP1 |
| 1.5d | Every clickable item changes on hover | **MEETS** | `.mod`, `.portal-row`, `.lib-row`, `.dept`, `.link`, `.nav__link` all have hover styles | Keep. Re-check after the recolour. | WP1 |
| 1.5e | Action labels of 1-3 words | **PARTIAL** | Mostly short. Longer ones: "Confirm and turn on 2FA", "Verify and sign in", "Open the full calendar". | Recommended: shorten where it is easy ("Verify", "Turn on 2FA", "View calendar"). | WP4b, WP5 |

#### 1.6 Radius, spacing, grid

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 1.6 | Project token set, applied consistently | **SILENT** | One spacing scale and one radius scale already exist (`system.css:57-58,80`). `data-radius="soft"` gives 8/12/20px, rounder than DBIM's "very slightly rounded". | Use `data-radius="sharp"` (4/6/8px) and document it as the project decision. | WP1 |

### B.2 Header

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 2.1a | Header 3 + Lockup 3B (logo + "SJVN LIMITED" + optional tagline) | **CONFLICTS** | `header.php:15`: logo `alt=""` plus the text "SJVN **ERP**" in one 72px row. The organisation name is not shown. | Lockup: `<a class="lockup" href="index.php"><img src="picture/logo.png" alt="SJVN Limited logo" height="56"><span class="lockup__name">SJVN LIMITED</span><span class="lockup__tag">ERP Portal</span></a>`. Name in Bold, uppercase, black. Tagline in Regular. | WP2 |
| 2.1b | Logo under 100 KB, allowed format, not stretched | **MEETS** | `picture/logo.png` is 7.3 KB; `width:auto` (`sjvn.css:8`) | Keep. Provide an SVG if SJVN has one. | n.a. |
| 2.1c | Parent ministry strip (optional for Header 3) | **MISSING** (design choice) | Not present | Recommended (D3): a thin top strip "Ministry of Power, Government of India" in Small Text 1 Regular, with the flag icon only if approved. | WP2 |
| 2.2-2 | Search bar in the header, the same on every page | **MISSING** | Only the manual library search exists (`pdf.php:273-277`) | `<form role="search" action="search.php" method="get"><label for="site-q" class="sr-only">Search</label><input id="site-q" name="q" type="search" placeholder="Search..."><button>Search</button></form>`. Magnifier in a left cell, 2px `#162F6A` bottom border. | WP2 (form), WP6 (results) |
| 2.2-3 | Co-branding / campaign logo space (at most 2) | **MISSING** | Not present | An empty `<div class="cobrand" aria-hidden="true"></div>` slot that `$cobrand` fills. Leave it empty until a central campaign asks for it. | WP2 |
| 2.2-4 | Controls cluster: Skip to main content \| अ/A \| Accessibility | **PARTIAL** | Only a visually hidden "Skip to content" link exists (`header.php:14`, `system.css:1320`). There is no language or accessibility control. | A visible cluster at the right of row 1 (or of the ministry strip): text link "Skip to main content", divider, language button (अ/A icon, `aria-haspopup`), divider, accessibility button (person icon). Icons in `#162F6A`. | WP2 |
| 2.2-5 | Profile: Sign in, or a user menu when signed in | **PARTIAL** | "Sign in" / "Open dashboard" buttons (`header.php:48-52`). Sign out lives only in the dashboard sidebars. | A profile icon button. Logged out, it links to Sign in. Logged in, it opens a menu (name, Dashboard, Sign out as a POST form with a CSRF token). | WP2 (uses the WP4 `csrf_field()`) |
| 2.2-6 | Row 2 nav: "Home" first, active item bold in key colour with a thick underline, key-colour rule under the nav | **CONFLICTS** | One row (`header.php:13-57`) with no Home item. Active item is a 2px `currentColor` bar (`system.css:687`). The bottom border is `--line`. | Second row, full width: Home \| About \| User Manuals ▾ \| Web Portals \| Holiday Calendar \| Contact Us. Active: `font-weight:700; color:#162F6A; border-bottom:4px solid #162F6A`. Row: `border-bottom:2px solid #162F6A`. | WP2 |
| 2.2-7 | Sticky header | **MEETS** | `.nav{position:fixed}` (`system.css:640`) | Keep. Set the new header height in `--nav` (desktop about 160px with the strip; mobile about 112px), from `gov-header.css` so `system.css` stays WP1's. | WP2 |
| 2.2-8 | One unified header on every page | **CONFLICTS** | `credits.html` (no header or footer); `map.php` (a separate design); php -S 404 pages for directories | Convert `credits.html` to PHP with the shared partials, or fold it into Help. Delete `map.php`. Custom error pages (WP4) include the header. | WP5, WP4 |
| 2.2-9 | Org name in Hindi when Hindi is selected | **MISSING** | n.a. | `t('org.name')` returns "एसजेवीएन लिमिटेड" when `lang=hi`. | WP2 + WP7 |
| 2.3a | Skip link first, targets main content | **PARTIAL** | It is the first focusable element (`header.php:14`) but targets `#top`, and every page uses `<main id="top">` | Link text "Skip to main content", `href="#main-content"`. Every page: `<main id="main-content" tabindex="-1">`. | WP2 (link), WP5 + WP4b (ids) |
| 2.3b | Accessibility Controls panel (Fig 44) | **MISSING** | n.a. | `assets/a11y.js` + `assets/a11y.css`: a dialog titled "Accessibility Controls" with close (X), and toggle tiles in a 2-column grid: Dark contrast, Invert, Saturation, Text size A+, A−, Reset, Highlight links, Hide images, Default cursor. Each tile toggles a class on `<html>` and sets `aria-pressed`. Esc closes the panel and returns focus to the trigger. | WP2 |
| 2.3c | Text size up to 200% | **MISSING** | n.a. | A+/A− step `html{font-size}` from 100% to 200% in 12.5% steps. This needs the rem conversion (1.3j). | WP2 (depends on WP1) |
| 2.3d | Contrast toggle | **MISSING** | n.a. | "Dark contrast" swaps tokens: bg `#000`, text `#fff`, links `#FFC107`. | WP2 |
| 2.3e | Panel is keyboard-operable, Esc closes, `aria-pressed`, state persisted with an expiry | **MISSING** | n.a. | `localStorage['sjvn-a11y'] = {prefs, exp: now+365d}`. Read it in a tiny inline script in `<head>` to avoid a flash; the hook goes in `head.php`. | WP2 (+ one line in WP1's `head.php`) |
| 2.4a | Language selector "अ \| A" with each language in its own script | **MISSING** | n.a. | A dropdown with `<a href="?lang=en" lang="en" hreflang="en">English</a>` and `<a href="?lang=hi" lang="hi" hreflang="hi">हिन्दी</a>`, and the tooltip "Translate this page!" | WP2 (UI), WP7 (content) |
| 2.4b | Switching keeps the user on the same page | **MISSING** | n.a. | Preserve the current path and query string, and swap only `lang`. Persist the choice in a `sjvn_lang` cookie (essential, 1 year). | WP2/WP7 |
| 2.5a | Same order of repeated navigation | **MEETS** | One `header.php` everywhere | Keep | n.a. |
| 2.5b | Same function, same label | **PARTIAL** | "Manuals" (header) vs "User manuals" (`user_dashboard.php:106`); "Holidays" vs "Holiday calendar"; "Contact" vs "Contact the ERP team" (`footer.php:15`); "Portal home" vs Home | Fix the labels to: Home, About, User Manuals, Web Portals, Holiday Calendar, Contact Us. Use them in the header, footer, sidebars and breadcrumbs. | WP2, WP3, WP4b, WP5 |
| 2.5c | More than one way to find pages (menu + search + sitemap) | **PARTIAL** | Menu only | Header search (WP2/WP6) and a Sitemap page (WP3) | WP2, WP3, WP6 |
| 2.5d | Inner pages: Home link and parent link (breadcrumb) | **MISSING** | No breadcrumbs. `pdf.php:284` has library-internal crumbs only. | A new `partials/breadcrumb.php`, rendered under the header on every inner page: Home › Section › Page, as `nav aria-label="Breadcrumb"` with `aria-current="page"`. | WP5 |
| 2.5e | Every page stands alone (ownership, navigation, context) | **PARTIAL** | Header and footer are present, but ownership/lineage is not (3.5) | Via WP3's footer | WP3 |
| 2.5f | 3-click rule | **MEETS** | Home → Manuals → Module → Manual | Keep | n.a. |
| 2.5g | At most 3 levels | **MEETS** | Manuals: category → list → document | Keep | n.a. |
| 2.5h | Dropdowns open on hover/focus, dismiss with Esc, fully keyboard-operable | **MEETS** | `system.css:701` (`:focus-within`); `system.js:103` (Escape) | Keep when restructuring the nav. Re-test the mobile sheet. | WP2 |

### B.3 Footer

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 3.1a | Website Policies link | **MISSING** | `footer.php:28-43` | Add it. Target: `website-policies.php` | WP3 |
| 3.1b | Sitemap link | **MISSING** | n.a. | `sitemap.php` | WP3 |
| 3.1c | Related Links | **MISSING** | The "Portals" column (`footer.php:35`) is not Related Links | `related-links.php`: SJVN corporate site, Ministry of Power, india.gov.in, MyGov, and the SJVN portals | WP3 |
| 3.1d | Help | **MISSING** | The footer column heading "Help" (`footer.php:37`) lists Contact, ERP assistant and Sign in. There is no Help page. | `help.php` (see B.4) | WP3 |
| 3.1e | Feedback | **MISSING** | n.a. | `feedback.php` | WP3 |
| 3.1f | Contact Us | **MEETS** | `footer.php:37`; app footer `footer.php:15` | Relabel it "Contact Us" | WP3 |
| 3.1g | Last updated on (current page) | **MISSING** | n.a. | `Last updated on: <?= $pageUpdated ?? date('d.m.Y', filemtime($_SERVER['SCRIPT_FILENAME'])) ?>`. Later, read it from a `page_meta` table. | WP3 (+ `$pageUpdated` per page in WP5) |
| 3.1h | Archives | **MISSING** | n.a. | `archives.php` | WP3 |
| 3.1i | Social media links (optional) | **MISSING** | An empty `<div class="socials"></div>` (`footer.php:41`) | Only official handles (D6). Otherwise remove the div. | WP3 |
| 3.1j | National Portal link on the homepage, opening in a new window | **MISSING** | n.a. | An india.gov.in tile: `<a href="https://www.india.gov.in" target="_blank" rel="noopener">National Portal of India<span class="sr-only"> (opens in a new window)</span></a>`, plus a visible external-link icon. | WP3 |
| 3.1k | "Terms and Conditions" link on the homepage | **MISSING** | n.a. | A footer link labelled "Terms and Conditions" → `website-policies.php#terms` | WP3 |
| 3.1l | Contact and Help on every page, in a fixed location | **PARTIAL** | Contact is in the header and footer. Help is missing. `credits.html` and `map.php` have neither. | Footer Useful Links on all pages, including the app pages (login, dashboards) | WP3 |
| 3.2 | Fig 33 layout: `#162F6A` background, "USEFUL LINKS" (Archives \| Sitemap \| Help \| Contact Us / Website Policies \| Related Links \| Feedback), "SUBSCRIBE FOR UPDATES" (social, MyGov, india.gov.in tiles, last updated), then a bottom line | **CONFLICTS** | Footer is `#111111` (`head.php:41` inverse). A large CTA "closing screen" (`footer.php:21-27`), "Manuals/Portals/Company/Help" columns, and an `app` mode with only a copyright and two links (`footer.php:12-17`). | Rewrite `footer.php` as the Fig 33 structure (markup sketch in WP3). One footer for all modes; `app` may be a compact version with the same links. Drop the closing CTA from the footer; pages may keep their own CTA section in `<main>`. | WP3 |
| 3.3a | Last updated shows the current page's date | **MISSING** | n.a. | As 3.1g | WP3 |
| 3.3b | Day before month | **n.a.** yet | n.a. | Format `DD.MM.YYYY` | WP3 |
| 3.3c | `updated_at` / `reviewed_at` stored per page | **MISSING** | No content tables; content is hard-coded in PHP arrays | New `sql/002_page_meta.sql` (`page_key`, `updated_at`, `reviewed_at`, `reviewed_by`). Footer reads it; `filemtime` is the fallback. | WP3 |
| 3.4 | Visitor counter, "Hosted by NIC", credits line | **SILENT** | `footer.php:42` "Photographs via Wikimedia Commons" | Allowed. Move it under Help → Image credits, to keep the footer to Fig 33. The CC BY-SA licence itself requires attribution, so keep the page. | WP3 |
| 3.5a | Lineage: "This is the official Website of SJVN Limited (SJVN), a Public Sector Undertaking of the Government of India under the Ministry of Power" | **MISSING** | `footer.php:32` says "…a Navratna power company under the Ministry of Power" (full footer only) | Add the exact sentence to the footer bottom line, in every footer mode | WP3 |
| 3.5b | Rights line | **PARTIAL** | `© <?= $year ?> SJVN Limited · ERP Portal` (`footer.php:40`) | "© 2026 All rights are reserved with SJVN Limited" (D-wording) | WP3 |
| 3.5c | Ownership on every page | **PARTIAL** | Missing on `credits.html` and `map.php` | Via the unified footer | WP3, WP5 |
| 3.5d | WIM contact on the site | **MISSING** | n.a. | Name, designation, email and phone of the Web Information Manager on the Contact page and in Help (D10) | WP5 |

### B.4 Mandatory pages

| Page | Status | Evidence | Change | WP |
|---|---|---|---|---|
| About Us | **PARTIAL** | `about.php` has company facts (`:218-248`), the ERP, benefits and processes. There is no vision, mission, objectives or functions as a list, and no review date. | Add "Vision", "Mission", "Objectives" and "Functions" as `<ul>`s (official SJVN text, D10), plus `$pageUpdated`. | WP5 |
| Contact Us | **PARTIAL** | `contact.php:11-12` has phones and emails; `:91` the address; `:97` a Google Maps iframe | Add a functionaries table (name, designation, phone, fax, email); public-dealing hours; WIM, CIO, PIO and Appellate Authority; a link to Feedback. Put the map behind cookie consent (7.2c). | WP5 |
| Feedback | **MISSING** | n.a. | `feedback.php`: name, email, category (select with "(Choose a category)"), message, CAPTCHA. Saves through `feedback_save.php` into a `feedback` table (`sql/003_feedback.sql`). The acknowledgement page gives a reference number and the response process. | WP3 (CAPTCHA component from WP4b) |
| Help | **MISSING** | n.a. | `help.php` sections: Purpose of the site, How to open PDF files (viewer links), Plug-ins, Screen reader access (NVDA, JAWS, VoiceOver, TalkBack, with links), Accessibility help (using the toolbar and keyboard shortcuts such as "/" for library search), FAQs (2FA set-up, lost phone, intranet-only portals), Site certificates (STQC, once issued), Image credits (moved from `credits.html`). | WP3 |
| Sitemap | **MISSING** | n.a. | `sitemap.php`: a hierarchical `<ul>` of at least 2 levels (sections → pages → manual modules) | WP3 |
| Website Policies (+ Copyright, Hyperlinking, Privacy, Terms and Conditions) | **MISSING** | n.a. | `website-policies.php` with anchored sections `#copyright #hyperlinking #privacy #terms`. Placeholder structure only, with text supplied by the WIM. Do not publish an empty page: hold it until the text is approved (GIGW 5.4.8). | WP3 (D10) |
| Archives | **MISSING** | n.a. | `archives.php`: superseded manual versions and past holiday lists (2026 after 31.12.2026), each with an archival date | WP3 (data from WP5) |
| Cookie Settings | **MISSING** | n.a. | `cookie-settings.php` per DBIM Fig 41 (breadcrumb Home / Cookies; ESSENTIAL locked ON; OPTIONAL toggles OFF by default; Save Preferences) | WP3 |
| Related Links | **MISSING** | n.a. | As 3.1c, with an external-link indicator and a leave-site notice | WP3 |
| Search results | **MISSING** | n.a. | `search.php` | WP6 |
| Custom 403/404/500 pages | **CONFLICTS** | `curl /nope.php` and `/documents.php` return **200** with the home page (php -S falls back to `index.php`). `curl /assets/` returns the php -S bare 404. | `errors/404.php`, `403.php`, `500.php` rendered with the shared head, header and footer, plus search and a Home link, with the correct status code. Wire them through `router.php` (dev) and `ErrorDocument` / `error_page` (prod). | WP4 |
| Accessibility Statement | **SILENT** | None | Optional; if added, link it from Help | n.a. |
| Disclaimer | **SILENT** | None | Do not add one; use Terms | n.a. |
| Screen Reader Access page | **SILENT** | None | A section of Help | WP3 |
| No under-construction or work-in-progress pages | **CONFLICTS** | `pdf.php` shows "File missing" rows for 5 manuals (`pdf.php:617-618,638`). The user dashboard shows "Documents for X are not published yet" (`user_dashboard.php:238`) for a feature whose endpoint does not exist. | Hide unpublished items server-side. Remove the department-documents views until `documents.php` exists (D15). | WP5, WP4b |

Home page minimum content (GIGW 5.1.18):

| Item | Status | Evidence | Change | WP |
|---|---|---|---|---|
| (a) Organisation name | **PARTIAL** | "SJVN ERP" (`header.php:15`); `<title>` `index.php:7` | "SJVN LIMITED" lockup + "ERP Portal" tagline | WP2 |
| (b) Logo | **MEETS** | `header.php:15` | Keep | n.a. |
| (c) About | **PARTIAL** | Nav link only (`header.php:43`) | A short "About SJVN" block on the home page (2-3 sentences + link) | WP5 |
| (d) Links to all major sections | **MEETS** | `index.php:96-121` modules and portals | Keep | n.a. |
| (e) Links to all services | **MEETS** | Same | Keep | n.a. |
| (f) Contact us | **MEETS** | Header and footer | Keep | n.a. |
| (g) Feedback | **MISSING** | n.a. | Footer | WP3 |
| (h) National Portal | **MISSING** | n.a. | Footer tile | WP3 |
| (i) Search and/or Sitemap | **MISSING** | n.a. | Header search + footer Sitemap | WP2, WP3 |
| (j) Terms and Conditions | **MISSING** | n.a. | Footer | WP3 |
| Last updated | **MISSING** | n.a. | Footer | WP3 |

ERP page mapping:

| Item | Status | Evidence | Change | WP |
|---|---|---|---|---|
| User Manuals listing pattern (toolbar Search / Sort / Category / per page; TITLE \| DATE \| TYPE/SIZE \| action; pagination; View archive) | **PARTIAL** | `pdf.php` has search plus module cards and rows, built only in JS (`pdf.php:289` `<noscript>`). It has no date, type/size, sort or pagination. | Render the list server-side (progressive enhancement). Rows show "Asset create (PDF, 2.3 MB)" plus version and date. Add Sort and Category selects with an Apply button, and a "View archive" link. | WP5 |
| Web Portals: external indicator + leave-site warning | **PARTIAL** | Arrow icon and `sr-only "(opens in a new tab)"` (`portal.php:131`). There is no warning. The BI link is plain `http://10.10.237.79` (`portal.php:15`). | A leave-site notice for non-government hosts comes from WP3's `external-links.js`. HTTPS hostname for BI (D17). | WP3, WP5 |
| Holiday Calendar: DD-before-MM, real `<table>` with caption, prints on A4 | **CONFLICTS** | The month grids are `<span>`s inside `role="group"` (`calender.php:38-60`). The list is an `<ol>` (`:160-172`). Dates read "26 Jan" (`:167`) with no year. There is no print CSS. | Add `<table><caption>SJVN holidays in 2026</caption><thead><tr><th scope="col">S. No.</th><th scope="col">Holiday</th><th scope="col">Date</th><th scope="col">Day</th></tr>…` with dates as `26.01.2026`. Keep the month grids as a visual aid (`aria-hidden` or a simple table). Print CSS from WP1. | WP5 |

### B.5 Accessibility (GIGW specifics)

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 5a | `<html lang>` per page; `lang` on inline language changes; PDF Lang metadata | **PARTIAL** | `lang="en"` (`head.php:12`, `credits.html:2`). No Hindi. PDF metadata unknown. | `<html lang="<?= $lang ?>">`. Mark Hindi strings `lang="hi"`. Check PDF Lang with PAC 2024. | WP1, WP7, WP5 |
| 5b | Unique titles; home title with full identity and country | **PARTIAL** | Titles are unique. Home: "SJVN ERP: SAP manuals and portals for SJVN employees" (`index.php:7`) | Home: "SJVN ERP Portal \| SJVN Limited, Ministry of Power, Government of India". Inner pages: "User Manuals \| SJVN ERP Portal \| SJVN Limited". | WP1 (suffix in `head.php`), WP5 |
| 5c | Meta description + keywords | **PARTIAL** | Description: yes (`head.php:17`). Keywords: **missing**. `og:image share.jpg` (`head.php:21`) does not exist. | `<meta name="keywords" content="<?= htmlspecialchars($pageKeywords ?? 'SJVN, ERP, SAP, user manuals, ESS, Ministry of Power') ?>">`. Remove or fix `og:image`. | WP1 |
| 5d | Readable with CSS off; no layout tables | **PARTIAL** | No layout tables. With CSS off, the decorative mock-up text (`index.php:58-85`) shows as content. | Keep the mock-up, but mark its text so it is hidden without CSS, or render it as an `<img>` with alt (it already has `role="img"` + `aria-label`). | WP5 |
| 5e | Data tables: caption, `th scope` | **PARTIAL** | `load.php:27-38` has `th scope="col"` but no `<caption>`. The calendar has no table (B.4). | `<caption class="sr-only">SJVN ERP user accounts</caption>` | WP4b |
| 5f | A4 print stylesheet | **MISSING** | No `@media print` in any stylesheet the pages load | `assets/print.css` (`media="print"`): `@page{size:A4;margin:15mm}`. Hide nav, footer links, the toolbar and the cookie banner. Print `a[href]::after{content:" (" attr(href) ")"}` for external links. Black text on white. | WP1 |
| 5g | 200% text resize, zoom never blocked | **PARTIAL** | Zoom allowed; px units | As 1.3j | WP1 |
| 5h | Reflow at 320px; no orientation lock | **UNVERIFIED** (likely MEETS) | Phone breakpoints exist (`system.css:107`); screenshots in `shots/` are 390px only; no orientation lock | Test every page at 320×640 after WP1 and WP2. The new 2-row header must collapse to the hamburger plus a search icon. | WP2, WP5 |
| 5i | Body links: distinct colour **and** underline | **CONFLICTS** | `system.css:175` no underline, inherits colour. `.link` underline in a 1.56:1 grey. `contact.php:27-29` underline is transparent until hover. Footer links have no underline (`system.css:888-889`). | Links in text get `#162F6A` + underline (`text-decoration-thickness:1px; text-underline-offset:3px`). On dark grounds, white + underline. Nav, cards and buttons are exempt as they are clearly controls. | WP1 |
| 5j | Required fields: asterisk + instruction line | **MISSING** | `login.php:246,250`; `admin_dashboard.php:146-180`; `edit.php:42-85` use `required` only | Before each form: `<p class="form__req">All fields marked with an asterisk (<span aria-hidden="true">*</span>) are required.</p>`. Labels: `Email <span class="req" aria-hidden="true">*</span>`, keeping the `required` attribute. | WP4b |
| 5k | CAPTCHA with a text alternative and an audio alternative | **MISSING** | n.a. | WP4b `captcha.php` (image + audio + refresh) | WP4b |
| 5l | Session time limit: warn ≥20 s before expiry, extend with one action, ≥10 times | **MISSING** | There is no timeout logic. PHP's default GC is 1440 s, so sessions expire silently. | Idle timeout 15 min (D11). `assets/session-timeout.js` opens a `role="alertdialog"` 2 min before expiry ("Your session will expire in 2 minutes. [Stay signed in]") and POSTs to `keepalive.php`. Unlimited extensions. | WP4 (server), WP4b (modal on login-only pages) |
| 5m | Pause for auto-moving content over 5 s | **MEETS** | `ui.loop` adds a `.loop-pause` button (`system.css:626-633`; `layout.js:4`); hero steps `index.php:80` | Keep | n.a. |
| 5n | Nothing flashes more than 3 times per second; no auto audio | **MEETS** | None | Keep | n.a. |
| 5o | Visible focus; no positive tabindex | **MEETS** | `system.css:200`. `outline:none` is used only on programmatic focus targets that have a `:focus-visible` replacement (`admin_dashboard.php:66-67`). | Re-colour to `#162F6A` (white on dark) | WP1 |
| 5p | No context change on focus or select | **MEETS** | Library search filters in place; no auto-submitting selects | When Sort/Category are added (WP5), use an Apply button | WP5 |
| 5q | Status messages via `role=status` | **MEETS** | `admin_dashboard.php:107`, `pdf.php:286`, `user_dashboard.php:232` | Keep | n.a. |
| 5r | Name contains the label; widgets expose name, role and state | **MEETS** | `aria-label="Edit {name}"` contains "Edit" (`load.php:60`); the viewer is `role=dialog aria-modal` (`pdf.php:330`) | Keep. The new a11y panel and language menu must follow the same pattern. | WP2 |
| 5s | Link text makes sense alone | **MEETS** | Row links include the document name | Keep | n.a. |
| 5t | Video captions and transcripts | **n.a.** | No video | n.a. | n.a. |
| 5u | Accessible, tagged, OCR'd PDFs | **UNVERIFIED** | 85 files in `pdf/`, up to 16 MB (`pdf/SJVN ESS Leave User Manual` 16.0 MB). Files have **no `.pdf` extension** and are served with **no Content-Type** (`curl pdf/MM` → empty `content_type`). | Rename them to `*.pdf` (update `pdf.php:13-146`). Run PAC 2024 / Acrobat Accessibility Check and fix untagged files. Record results in a spreadsheet. | WP5 |
| 5v | Tools for content creators to make accessible content | **MISSING** | Manuals are hard-coded in `pdf.php` arrays; there is no upload UI | Phase 2: an admin "Add manual" form requiring title, language, version, release date and the accessibility-check flag. Out of scope for this rebuild unless SJVN asks (D-scope). | later |

### B.6 Content and imagery

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 6.1a | British English, no errors, spell-check record | **PARTIAL** | Copy reads as British; no US spellings found in visible copy. There is no spell-check record. | Run a spell check (en-GB) per release and keep the log in `docs/`. | WP5 |
| 6.1b | Abbreviations expanded at first use | **MISSING** | ERP, SAP, ESS, TDS, EMD, BI, SAC, R&R, PMS, FLM and 2FA are unexpanded (`index.php:20-36,49-50`, `login.php:263`). `about.php:224` expands CPSE (good). | First use per page: "Enterprise Resource Planning (ERP)", "Employee Self Service (ESS)", "Two-Factor Authentication (2FA)", etc., or `<abbr title>`. | WP5, WP4b |
| 6.1c | Bilingual English + Hindi; "translation pending" status | **MISSING** | n.a. | WP7 | WP7 |
| 6.1d | Honorifics; officer listings by seniority | **n.a.** yet | No officers listed | Apply on the new Contact functionaries table | WP5 |
| 6.1e | No under-construction pages | **CONFLICTS** | B.4 | B.4 | WP5, WP4b |
| 6.2a | Day before month, one format | **PARTIAL** | Day-first everywhere, but in mixed forms: `j M` (`index.php:55`), `d M` (`calender.php:167`), `l j F` (`calender.php:144`), `D j M` (`user_dashboard.php:200`) | Use `DD.MM.YYYY` for data. Long-form "Monday, 26 January 2026" is allowed in running text. A helper `fmt_date()` lives in `partials/format.php`. | WP5 |
| 6.2b | Date input format stated | **n.a.** | No date inputs | n.a. | n.a. |
| 6.2c | Lakh/crore | **SILENT** | n.a. | n.a. | n.a. |
| 6.3a | Each download shows title, format and size | **CONFLICTS** | `pdf.php:610-625`: name + module only; "Download CSV" with no size | Compute `filesize()` in the `$fileOk` loop (`pdf.php:148-153`) and pass `size` to JS. Show "(PDF, 2.3 MB)" in the row and the viewer bar. | WP5 |
| 6.3b | DB/CMS fields for title, format and size | **MISSING** | Arrays in `pdf.php` | Phase 2 (`manuals` table). For now, a single PHP data file `data/manuals.php` with title, file, module, version and released date. | WP5 |
| 6.3c | Complete title, language, purpose and validity | **PARTIAL** | Titles exist; no version or date | Add version and release date | WP5 |
| 6.3d | Accessible PDF only; no DOC/XLS/CSV | **CONFLICTS** | `pdf.php:144` `'e5' => 'pdf/projsampleCSVfile.csv'` offered as "Download CSV" (`pdf.php:620-621`) | Remove it, or provide it as a PDF annex (D-content) | WP5 |
| 6.3e | Titles at most 250 characters; versioned | **PARTIAL** | Short titles, but duplicates such as "BBP Version 4 (2)/(3)/(4)" | Give real titles and versions | WP5 |
| 6.3f | Size limits (50 MB max) | **MEETS** | Largest is 16 MB | Show the size (6.3a) | n.a. |
| 6.3g | Third-party documents cite their source | **CONFLICTS** | "TCS Tech Proposal_Odisha GRIDCO MBC" is served as SJVN manuals (`pdf.php:21-22,85,113`) | Remove these entries and confirm with the ERP team which documents were meant (D18). | WP5 |
| 6.4a | Image size caps (banner/background under 500 KB) | **CONFLICTS** | `assets/img/luhri-1600.jpg` **956 KB**, `khab-1600.jpg` **583 KB**; `karcham-1600.jpg` 468 KB is OK | Re-encode to WebP, aiming for under 300 KB at 1600w. Keep JPG fallbacks under 500 KB. | WP5 |
| 6.4b | Formats JPEG/PNG/WEBP | **MEETS** | JPG/PNG. `picture/*.jfif` are not referenced by any page. | Delete the unused `picture/*.jfif` and `images (1).jpg` etc. | WP5 |
| 6.4c | Explicit `width`/`height` | **PARTIAL** | `<img>` with `srcset` has no `width`/`height`: `index.php:124`, `about.php:213,265`, `calender.php:155`, `login.php:230`, `header.php:34` | Add the intrinsic `width="1600" height="…"` | WP5, WP2, WP4b |
| 6.4d | Meaningful alt | **MEETS** | Descriptive alts throughout | Keep | n.a. |
| 6.4e | Licensed images; no grabbed images | **MEETS** | CC BY-SA with credits (`credits.html`). They are marked `data-source="stand-in"`. | Replace with SJVN's own photographs (D19) | WP5 |
| 6.4f | Banner text is HTML | **MEETS** | Yes | Keep | n.a. |
| 6.4g | Headshots | **n.a.** | None | n.a. | n.a. |

### B.7 Forms, cookies, search, performance

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 7.1a | Instructions at the start of the form | **PARTIAL** | Login lead text (`login.php:240`). Admin create form has none. | Add an instruction line plus the required-fields note (5j) | WP4b |
| 7.1b | Required marked with "*" | **MISSING** | 5j | 5j | WP4b |
| 7.1c | `<label for>` | **MEETS** | All fields | Keep | n.a. |
| 7.1d | Keyboard operable | **MEETS** | OTP boxes handle typing, paste and Backspace (`login.php:352-398`) | Keep | n.a. |
| 7.1e | `autocomplete` tokens | **MEETS** | `login.php:246,250,273`; `admin_dashboard.php:148,156,160,164` | Login email may also be `username` | n.a. |
| 7.1f | Errors identify the field, in text; no leaking | **CONFLICTS** | Client-side errors are fine (`admin_dashboard.php:302-318`). The server echoes `mysqli_error` (`save_user.php:62`, `update.php:41`, `delete.php:33`, `login.php:135`). | Generic messages plus server-side logging. A duplicate email gives "An account with this email already exists." | WP4b |
| 7.1g | Irreversible actions confirmed or reversible | **PARTIAL** | Delete uses native `confirm("Delete this user?")` (`admin_dashboard.php:269`). Role changes to admin have no confirmation. | An accessible confirm dialog that names the user. Confirm on a role change to Admin. | WP4b |
| 7.1h | Single column; labels above | **PARTIAL** (recommended) | `.form` has 2 columns (`system.css:1238`) | Set `.form{grid-template-columns:1fr}` | WP1 |
| 7.1i | Dropdown meta-options in parentheses, first | **PARTIAL** | "Choose a department" (`admin_dashboard.php:169`) | "(Choose a department)" | WP4b |
| 7.1j | Primary disabled until valid; prevent double submit | **MEETS** | OTP button (`login.php:361`); create form (`admin_dashboard.php:328`) | Keep | n.a. |
| 7.2a | Cookie banner at the bottom (Customise / Essential / All) | **MISSING** | n.a. | `assets/cookie-consent.js` + footer markup per Fig 40 | WP3 |
| 7.2b | Consent in the user's language; no pre-checked boxes | **MISSING** | n.a. | Banner strings through `t()` | WP3, WP7 |
| 7.2c | Non-essential and third-party only after consent | **CONFLICTS** | Google Fonts on every page (`head.php:28-30`); a Google Maps iframe on Contact (`contact.php:97`, which sets Google cookies); cdnjs `qrcode.min.js` on login (`login.php:186`, no SRI) | Self-host fonts (WP1) and qrcode.js (WP4b). Replace the Maps iframe with `<div data-consent="functional" data-embed-src="…">` + an "Open in Google Maps" link, injected only after optional consent. | WP1, WP4b, WP5 (+ WP3 JS) |
| 7.2d | Session cookie: no expiry, deleted at logout | **PARTIAL** | Session cookie (no expiry), but `logout.php:2-3` does not expire the cookie. A session is started on every public page (`head.php:6`). | `logout.php`: clear `$_SESSION`, `setcookie(session_name(), '', time()-3600, …)`, `session_destroy()`, then a server-side redirect. Start sessions only where needed (or keep them; they are essential). | WP4 |
| 7.2e | Cookie Settings page | **MISSING** | B.4 | B.4 | WP3 |
| 7.2f | Data in India | **UNVERIFIED** | Hosting unknown | D8 | owner |
| 7.3a | Search in the header on every page | **MISSING** | 2.2-2 | 2.2-2 | WP2 |
| 7.3b | Search covers HTML and PDF text | **MISSING** | `pdf.php` searches titles client-side only | `search.php` + `tools/build-search-index.php` (pdftotext) | WP6 |
| 7.3c | Tagging/categorisation | **PARTIAL** | Manuals grouped by module in `pdf.php` | Add a `type` tag (Manual, Template, Report, Portal) in `data/manuals.php` | WP5, WP6 |
| 7.3d | Sort/filter; empty-query handling; suggestions | **MISSING** | n.a. | In `search.php` | WP6 |
| 7.4a | Responsive | **MEETS** | Breakpoints and 390/1440 screenshots | Re-test after the header change | WP2 |
| 7.4b | Lightweight pages | **PARTIAL** | Home HTML 28 KB. 7 stylesheets plus a Google CSS block rendering (`head.php:30-36,53`); `backgrounds.js` is synchronous in head (`head.php:55`); 956 KB photo | Concatenate the CSS or keep it under 5 files. Make `backgrounds.js` `defer` (or drop it if the sky ground goes). Images as 6.4a. | WP1, WP5 |
| 7.4c | Track LCP/INP/CLS | **MISSING** | n.a. | Lighthouse CI in `tools/` and a quarterly report (WP8) | WP8 |
| 7.4d | Defer JS; preload; explicit media dimensions; caching | **PARTIAL** | Module scripts are deferred (`footer.php:48-50`). Static files have **no Cache-Control** (`curl -I credits.html`). | Production: `Cache-Control: public, max-age=31536000, immutable` for `/assets/*` with versioned filenames; HTML `no-cache`. | WP4 |
| 7.4e | Self-hosted Noto WOFF2 subsets | **MISSING** | Google Fonts | WP1 | WP1 |
| 7.4f | Analytics only after consent | **MEETS** | No analytics | Keep | n.a. |

### B.8 Security and lifecycle

| # | Item | Status | Evidence | Change | WP |
|---|---|---|---|---|---|
| 8.1a | HTTPS + HSTS | **MISSING** | Dev runs on HTTP; no HSTS | Production TLS. `bootstrap.php` sends `Strict-Transport-Security: max-age=31536000; includeSubDomains` only when `$_SERVER['HTTPS']==='on'`. HTTP→HTTPS redirect in the server config. | WP4 |
| 8.1b | TLS 1.2+, valid certificate | **UNVERIFIED** | Production | `deploy/nginx.conf` or Apache snippet: `ssl_protocols TLSv1.2 TLSv1.3;` | WP4 |
| 8.1c | Hide technology | **CONFLICTS** | `X-Powered-By: PHP/8.5.8` on every PHP response; `expose_php=On` | `.user.ini`/php.ini `expose_php=Off`; `header_remove('X-Powered-By')` in bootstrap; `ServerTokens Prod` / `server_tokens off` | WP4 |
| 8.1d | CSP, nosniff, Referrer-Policy, X-Frame-Options (SILENT by name, ASVS) | **MISSING** | None sent | Bootstrap headers: `X-Content-Type-Options: nosniff`; `Referrer-Policy: strict-origin-when-cross-origin`; `X-Frame-Options: DENY`; `Permissions-Policy: camera=(), microphone=(), geolocation=()`. A CSP that matches today's code: `default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; frame-src 'self' https://www.google.com; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'`. Tighten to nonces after the inline `onclick=` handlers are removed (`admin_dashboard.php:87-93`, `load.php:60-61`, `user_dashboard.php:98-106`). | WP4 (+ WP4b removes inline handlers) |
| 8.2a | Session cookie Secure + HttpOnly (+ SameSite) | **CONFLICTS** | `Set-Cookie: PHPSESSID=…; path=/`; `session.cookie_httponly=Off`, `cookie_secure=Off` | In bootstrap before `session_start()`: `session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$https,'httponly'=>true,'samesite'=>'Lax'])`; `ini_set('session.use_strict_mode','1')`; `ini_set('session.use_only_cookies','1')`; `session_name('SJVNSESS')`. | WP4 |
| 8.2b | CAPTCHA on login (text + audio) | **MISSING** | `login.php:243-256` | Self-hosted `captcha.php` (GD image, 5 characters without ambiguous glyphs, stored in the session, single use), `captcha_audio.php` (spoken characters, pre-recorded WAV clips concatenated), a refresh button, `<label for="captcha">Type the characters shown in the image</label>`. Verify it before the password check. | WP4b |
| 8.2c | MFA | **MEETS** | TOTP (`login.php:64-174`, `totp.php`) | Add replay protection (store the last used time-step per user) and a pending-2FA expiry (5 min). | WP4b |
| 8.2d | Password policy + secure recovery | **CONFLICTS** | No policy check (`save_user.php:23-28`, `update.php:15-16`). The admin chooses the password and **emails it in plaintext** (`save_user.php:41-56`). No recovery path. | Server-side check (≥12 characters, upper, lower, digit and symbol; not containing the name or email). Replace the emailed password with a one-time set-password link (`set_password.php?token=…`, 24 h, hashed token in a `password_tokens` table) (D14). A "Forgot password" flow uses the same token mechanism plus TOTP. | WP4b |
| 8.2e | Salted hashing; no plaintext secrets | **CONFLICTS** | Hashing is correct (`password_hash`). The DB password is in the source (`db.php:6`, root with an empty password). TOTP secrets are stored in plaintext (`setup.sql:14`). | Credentials from environment variables (`getenv('SJVN_DB_USER')`) or `config/config.php` outside the web root. Encrypt TOTP secrets with `sodium_crypto_secretbox` and a key from the environment. | WP4 (db), WP4b (TOTP) |
| 8.2f | No concurrent sessions | **MISSING** | n.a. | `users.session_id` column (`sql/004_sessions.sql`). On login, store `session_id()`. Bootstrap compares it on every request and logs out the stale session. | WP4 + WP4b |
| 8.2g | RBAC enforced server-side | **CONFLICTS** | **`load.php` has no check** (confirmed by an unauthenticated curl). **`update.php` has no check.** `admin_dashboard.php:4` only checks `isset(role)`; non-admins get a reduced view, which is acceptable. `save_user.php`, `delete.php` and `edit.php` check admin correctly. | One helper `require_role('admin')` in `partials/auth.php` (WP4), called at the top of load, update, save_user, delete and edit. It returns 403 plus JSON or text. | WP4 (helper), WP4b (calls) |
| 8.2h | Session timeout (value SILENT; warn rule mandatory) | **MISSING** | 5l | 5l | WP4, WP4b |
| 8.2i | Lockout (SILENT; ASVS) | **MISSING** | Unlimited password and OTP attempts | A `login_attempts` table (`sql/005`). After 5 failures per account or IP within 15 min: a 15-minute lock and a progressive delay. The same applies to OTP. | WP4b |
| 8.2j | Session ID regeneration; CSRF (ASVS) | **MISSING** | `login.php:85,149`; no tokens | `session_regenerate_id(true)` after the password step and after 2FA success. `csrf_token()`/`csrf_field()`/`csrf_check()` in bootstrap. Every POST and every fetch sends an `X-CSRF-Token` header. Delete becomes a POST. | WP4 (helpers), WP4b (use) |
| 8.3a | Custom error pages; `display_errors=Off` | **CONFLICTS** | B.4; `display_errors=STDOUT` | `.user.ini`: `display_errors=Off`, `log_errors=On`, `error_log=/var/log/sjvn/php.log`. `set_exception_handler` renders `errors/500.php`. | WP4 |
| 8.3b | No directory listing; code and asset paths go to the error page | **CONFLICTS** | Directories → bare 404 (OK on php -S). But **`.taste-skill/*.review-bak` and `*.orig` disclose PHP source**, and `setup.sql`, `hash.php`, `docs/`, `shots/`, `partials/`, `db.php`, `totp.php`, `load.php` are all reachable. | Move non-public files out of the web root (create a `public/` docroot) or deny them: `router.php` returns 404 for `/(\.|partials/|docs/|shots/|sql/|config/|tools/|data/)` and `\.(sql\|md\|bak\|orig\|json)$`. `.htaccess`: `Options -Indexes` plus `<FilesMatch>` deny rules. Delete `hash.php`. Move `setup.sql` to `sql/001_init.sql` (denied). Remove the `.taste-skill/` backups from the deployed tree. | WP4 |
| 8.3c | No default admin; admin URL not a default path | **PARTIAL** | Seed admin `admin@sjvn.test` / 123456 (`setup.sql:2,18`) must never reach production; `admin_dashboard.php` is a guessable path | Seed only in dev. Production gets a first-run set-password flow. The admin path rename is a minor item; RBAC is the real control. | WP4 |
| 8.3d | Client- and server-side validation; prepared statements; output encoding | **CONFLICTS** | `update.php` raw SQL; `save_user.php:19-34` uses `real_escape_string` concatenation; no whitelist for role/department; `edit.php:22`, `delete.php:22` use `intval`, which is safe; output is mostly escaped | Prepared statements everywhere. Whitelist role ∈ {user, admin} and department ∈ the list. Validate email, phone (`^[0-9+ -]{8,15}$`) and employee ID server-side. | WP4b |
| 8.3e | Not running as root; protect config | **UNVERIFIED** | Production | Document it in the deploy README | WP8 |
| 8.3f | Secure uploads | **n.a.** | No uploads | n.a. | n.a. |
| 8.3g | Patched libraries; remove obsolete ones | **PARTIAL** | `qrcodejs 1.0.0` (2015, unmaintained) from cdnjs without SRI (`login.php:186`) | Self-host a maintained QR library in `assets/vendor/`, or render the QR server-side (e.g. the chillerlan/php-qrcode SVG output) | WP4b |
| 8.3h | Database: least privilege, no default password, audit trail, backups | **CONFLICTS** | `root` with an empty password (`db.php:6`) | A dedicated `sjvn_app` user with SELECT/INSERT/UPDATE/DELETE on `sjvn.*` only. A strong password from the environment. `mysqli_report(MYSQLI_REPORT_ERROR\|MYSQLI_REPORT_STRICT)` with a try/catch. Backups and an audit trail are ops tasks (WP8). | WP4, WP8 |
| 8.3i | Logging auth events and changes, kept 180 days | **MISSING** | n.a. | `audit_log()` in `partials/audit.php` (WP4) writing to an `audit_log` table (`sql/006`). Called on login success/failure, 2FA failure, lockout, logout, and user create/update/delete. A cron job prunes entries older than 180 days. | WP4, WP4b |
| 8.3j | TLS to external services | **PARTIAL** | `http://10.10.237.79:8080` BI (`index.php:33`, `portal.php:15`); `http://127.0.0.1:5000/` (`footer.php:37`); PHP `mail()` without TLS config | D17. Remove the 127.0.0.1 link. Use SMTP over TLS (PHPMailer) or the NIC relay. | WP3, WP5, WP4b |
| 8.3k | Hosting in India, WAF, VA/PT, audit clearance, CERT-In reporting | **UNVERIFIED** | n.a. | Ops (WP8) | WP8 |
| 8.4a | WIM appointed; contact on the site | **MISSING** | n.a. | D10 | WP8, WP5 |
| 8.4b | WIM-approved policies (10 documents) | **MISSING** | n.a. | WP8 writes them; WP3 publishes the public ones | WP8, WP3 |
| 8.4c | CMS workflow with 2 levels | **MISSING** | Content is hard-coded in PHP | Phase 2. Document the interim process (Git PR + reviewer approval = 2 levels) | WP8 |
| 8.4d | Expiry and auto-archive | **MISSING** | `partials/holidays.php` is 2026 only, with no expiry | Holidays keyed by year. After 31 December the year moves to Archives. The 2027 list is needed (D-content). | WP5, WP3 |
| 8.4e | Content review dates | **MISSING** | n.a. | `page_meta` (3.3c) | WP3 |
| 8.4f | No broken links; periodic link check | **CONFLICTS** | 5 missing manuals (`pdf.php` `finance_manual`, `loan`, `balance`, `lease`, `o16`); `127.0.0.1:5000`; `share.jpg`; `documents.php` | Fix or remove each. `tools/linkcheck.sh` (wget spider or lychee) run in CI weekly. | WP5, WP3, WP4b, WP8 |
| 8.4g | Warn before leaving to non-government sites | **MISSING** | n.a. | `assets/external-links.js`: on click of an `<a>` whose host is not `*.gov.in`, `*.nic.in` or `*.sjvn.co.in`, show a dialog: "You are leaving the SJVN ERP Portal for an external website. [Continue] [Stay]". New-window links get a visible icon and an `sr-only` "(opens in a new window)". | WP3 |
| 8.4h | Version control; dev isolated from prod | **MISSING** | The project folder is not a Git repository (no `.git`) | `git init`, `.gitignore` (config, `shots/`, `.taste-skill/`), and branch protection | WP8 |
| 8.4i | STQC certification; self-audit | **MISSING** / this report | n.a. | WP8 | WP8 |
| 8.5 | CCPS; gov.in/nic.in domain; API integration | **UNVERIFIED** | Dev host localhost. SJVN uses `sjvn.nic.in` for email (`contact.php:12`) and `sjvn.co.in` for portals. | D8, D9 | owner |

### B.9 Findings outside the checklist

| Finding | Evidence | Change | WP |
|---|---|---|---|
| `map.php` is an orphan 242 KB page with a different identity (fonts, palette, title "SJVN Limited — Energy Projects India") that is publicly reachable | `map.php:1-20`; not linked anywhere | Delete it, or rebuild it on the shared partials if it is needed (D16) | WP5 |
| Pages call `session_start()` unconditionally | `login.php:2`, `contact.php:2`, `user_dashboard.php:2` | Once `bootstrap.php` starts the session, these raise "session already active" notices. Use `if (session_status() === PHP_SESSION_NONE)` or remove them. | WP4b (login, user_dashboard), WP5 (contact) |
| Logout is a GET + JS redirect | `logout.php:1-9`; `admin_dashboard.php:297`, `user_dashboard.php` `confirmLogout` | A POST form with CSRF, then `header('Location: index.php')` | WP4, WP4b |
| The 2FA setup secret is shown in the page source | `login.php:314` (needed for manual entry) | Acceptable. Add `Cache-Control: no-store` (already sent by PHP sessions) and never log it. | n.a. |
| The user-dashboard "department documents" feature has no backend | `user_dashboard.php:315` fetches the non-existent `documents.php`; php -S returns the home page with 200 | Hide those views (D15) | WP4b |

---

## Part C. Implementation plan (work packages)

Rules: each WP owns the files listed under "Owns". Other WPs may *read* those files or rely on the contract in C.9, but must not edit them. New files are named so that they never collide.

### C.0 Dependency graph

```
WP4 (platform security) ──┐
WP1 (tokens/fonts/base) ──┼──> WP2 (header + a11y toolbar) ──┐
                          ├──> WP3 (footer + policy pages) ───┼──> WP7 (Hindi) ──> WP8 sign-off
WP4b (auth/admin) <── WP4 helpers                              │
WP5 (public pages) <── WP1 tokens (visual check only) ─────────┘
WP6 (search) <── WP2 form name="q"
```
- **Start in parallel:** WP1, WP3, WP4, WP5, WP6. WP2 and WP4b can start in parallel too, coding against the C.9 contract.
- **Merge order:** WP4 → WP1 → WP4b → WP2 + WP5 together, because of the skip-link and `main` id rename → WP3 → WP6 → WP7.

### C.1 WP1: Design tokens, fonts, base CSS, print

**Owns:**
- Existing: `partials/head.php`, `assets/system.css`, `assets/sjvn.css`.
- New: `assets/fonts/*`, `assets/print.css`, `assets/icons/ui-*.svg` (resized/replaced).

**Changes:**
1. `head.php`
   - **Fonts:** remove the Google Fonts lines (`28-30`) and add `<link rel="preload" as="font" type="font/woff2" href="assets/fonts/NotoSans-Regular.woff2" crossorigin>`.
   - **`<html>`:** `<html lang="<?= htmlspecialchars($lang ?? 'en') ?>" data-type="software" data-radius="sharp" data-buttons="solid">`. Drop `data-ground` (`:12`).
   - **`:root` block:** replace with
     ```css
     :root{
       --p-bg:#FFFFFF; --p-surface:#EBEAEA; --p-ink:#150202; --p-muted:#606060;
       --p-accent:#162F6A; --p-accent-ink:#FFFFFF; --p-action:#162F6A; --p-action-ink:#FFFFFF;
       --p-inv-bg:#162F6A; --p-inv-surface:#214AAB; --p-inv-ink:#FFFFFF; --p-inv-muted:#FFFFFF;
       --p-inv-accent:#FFFFFF; --p-inv-accent-ink:#162F6A; --p-inv-action:#FFFFFF; --p-inv-action-ink:#162F6A;
       --brand-v1:#162F6A; --brand-v2:#214AAB; --brand-v3:#5279D7; --brand-v4:#A3BBF3; --brand-v5:#D2DFFF;
       --ok:#198754; --warn:#FFC107; --err:#DC3545; --info:#0D6EFD;
       --grey-1:#C6C6C6; --grey-2:#8E8E8E; --grey-3:#606060; --linen:#EBEAEA;
       --font-display:"Noto Sans","Noto Sans Devanagari",system-ui,sans-serif; --font-text:var(--font-display); --font-mono:var(--font-display);
       --display-weight:600; --display-tracking:0; --display-tracking-xl:0;
     }
     ```
   - **Meta:** add `<meta name="keywords" …>`. Remove the broken `og:image`. Title suffix: if `$pageTitle` has no "SJVN Limited", append ` | SJVN Limited`.
   - **Hooks for other WPs:** `<link rel="stylesheet" href="assets/a11y.css">` (WP2), `assets/gov-header.css` (WP2), `assets/gov-footer.css` (WP3), `assets/pages.css` (WP5), `<link rel="stylesheet" href="assets/print.css" media="print">`, and the inline a11y-prefs bootstrap script that WP2 supplies as a string in C.9. Create empty placeholder files for the linked CSS so nothing 404s before those WPs merge.
   - **Scripts:** `backgrounds.js` → `defer`, or remove it if no page uses the sky ground any more.
2. `system.css`
   - Tokens in rem; the DBIM type scale (1.3h); line heights (1.3k).
   - Fixed heights → `min-height` (1.3l: lines 223, the hero block, `.btn`).
   - `a` in text: underline and key colour (5i).
   - Input borders `var(--grey-3)` (1.1e).
   - Disabled button state (1.5b); Fig 19 button styles (1.5c).
   - `.form` single column (7.1h); `.tbl th` centred, `td.num` right (1.3e).
   - `--ground-*` remapped to V4/V5.
   - `--error` → `--err`.
   - Focus ring `#162F6A` (white on `.ground-inverse`).
3. `sjvn.css`
   - Replace every off-palette hex (1.1b list).
   - Icon sizes 24/32 (1.4c) and icon colour (1.4e).
   - `.cal-days .sun` → `var(--err)` and keep the "Sun" header.
   - `.auth__error`/`.flash` → `--err`/`--ok` on white with a 2px left border; the meaning is in the text.
4. `print.css` (5f).
5. Icons: re-export the `ui-*.svg` files used by the pages at 24px with a 20px live area (keep the filenames).

**Acceptance:**
- Grep finds no hex outside the token list.
- axe shows 0 contrast failures.
- The text-spacing bookmarklet causes no overlap at 1440, 1024 and 390px.
- 200% zoom and `html{font-size:200%}` both reflow.

### C.2 WP2: Header identity, controls cluster, accessibility toolbar, language menu

**Owns:**
- Existing: `header.php`.
- New: `assets/gov-header.css`, `assets/a11y.css`, `assets/a11y.js`, `assets/icons/ui-accessibility.svg`, `assets/icons/ui-language.svg`, `assets/icons/ui-user-circle.svg`.

**Markup sketch for `header.php`:**
```php
<header class="gov-header">
  <div class="gov-strip"><div class="wrap gov-strip__row">
    <span class="gov-strip__min">Ministry of Power, Government of India</span>          <!-- D3 -->
    <nav class="gov-tools" aria-label="Accessibility and language">
      <a class="skip-link--visible" href="#main-content">Skip to main content</a><span class="sep" aria-hidden="true"></span>
      <div class="lang"><button type="button" aria-haspopup="true" aria-expanded="false" title="Translate this page!"><?= icon('language') ?><span class="sr-only">Language</span> अ | A</button>
        <ul hidden><li><a href="<?= lang_url('en') ?>" lang="en" hreflang="en">English</a></li><li><a href="<?= lang_url('hi') ?>" lang="hi" hreflang="hi">हिन्दी</a></li></ul></div><span class="sep" aria-hidden="true"></span>
      <button type="button" class="a11y-open" aria-haspopup="dialog" aria-controls="a11y-panel" title="Accessibility controls"><?= icon('accessibility') ?><span class="sr-only">Accessibility controls</span></button>
    </nav>
  </div></div>
  <div class="wrap gov-id">
    <a class="lockup" href="index.php"><img src="picture/logo.png" alt="SJVN Limited logo" width="37" height="56"><span><b class="lockup__name"><?= t('org.name','SJVN LIMITED') ?></b><span class="lockup__tag"><?= t('site.tag','ERP Portal') ?></span></span></a>
    <form class="gov-search" role="search" action="search.php" method="get"><label class="sr-only" for="site-q">Search</label><?= icon('search') ?><input id="site-q" name="q" type="search" placeholder="Search..."><button class="btn btn--primary" type="submit">Search</button></form>
    <div class="cobrand"><?= $cobrand ?? '' ?></div>
    <?php /* profile: Sign in link, or <details> menu with Dashboard + <form method=post action=logout.php> csrf_field() Sign out */ ?>
  </div>
  <nav class="gov-nav" aria-label="Main"><div class="wrap"> Home | About | User Manuals ▾ (existing mega menu) | Web Portals | Holiday Calendar | Contact Us </div></nav>
</header>
<div id="a11y-panel" role="dialog" aria-labelledby="a11y-h" hidden> … tiles with aria-pressed … </div>
<script src="assets/a11y.js" defer></script>
```
- `gov-header.css` sets `:root{--nav:160px}` and `@media (max-width:639px){:root{--nav:112px}}`. The file loads after `system.css`, so these override it. On mobile: logo + name + menu + search icon; the strip collapses into the menu sheet.
- `a11y.js`:
  - Tiles: Dark contrast (`html.a11y-dark`), Invert (`.a11y-invert` → `filter:invert(1) hue-rotate(180deg)` with images re-inverted), Saturation (`.a11y-sat` → `filter:saturate(0)`), A+/A−/Reset (`html.style.fontSize` 100-200%), Highlight links (`.a11y-links a{outline:2px solid; background:#FFC107; color:#150202}`), Hide images (`.a11y-noimg img{visibility:hidden}`), Default cursor (`.a11y-cursor *{cursor:default!important}`, or a large cursor).
  - Behaviour: `aria-pressed` on each tile; Esc closes; focus returns to the trigger; prefs persisted as in 2.3e.
  - The language dropdown gets the same disclosure behaviour.
- Guards: `t()` and `lang_url()` are used through `function_exists` with English fallbacks until WP7 lands. `csrf_field()` comes from WP4.

**Acceptance:**
- Keyboard-only run through every control.
- NVDA announces states.
- The header is identical on all pages, including errors.
- 320px reflow.

### C.3 WP3: Footer (Fig 33), cookie consent, mandatory content pages

**Owns:**
- Existing: `footer.php`.
- New:
  - CSS/JS: `assets/gov-footer.css`, `assets/cookie-consent.js`, `assets/external-links.js`.
  - Pages: `help.php`, `sitemap.php`, `feedback.php`, `feedback_save.php`, `website-policies.php`, `archives.php`, `related-links.php`, `cookie-settings.php`.
  - SQL: `sql/002_page_meta.sql`, `sql/003_feedback.sql`.
  - Images: `assets/img/logo-mygov.*`, `assets/img/logo-indiagov.*` (official artwork only, D7).

**`footer.php` sketch (one structure for both modes):**
```php
<footer class="gov-footer" aria-labelledby="ft-h">
  <h2 id="ft-h" class="sr-only">Site footer</h2>
  <div class="wrap gov-footer__grid">
    <section aria-labelledby="ft-links"><h3 id="ft-links">USEFUL LINKS</h3>
      <ul class="chev-list"><li><a href="archives.php">Archives</a></li><li><a href="sitemap.php">Sitemap</a></li><li><a href="help.php">Help</a></li><li><a href="contact.php">Contact Us</a></li>
          <li><a href="website-policies.php">Website Policies</a></li><li><a href="related-links.php">Related Links</a></li><li><a href="feedback.php">Feedback</a></li><li><a href="website-policies.php#terms">Terms and Conditions</a></li></ul></section>
    <section aria-labelledby="ft-sub"><h3 id="ft-sub">SUBSCRIBE FOR UPDATES</h3>
      <!-- social icons only if D6 -->
      <ul class="gov-tiles"><li><a href="https://www.mygov.in" target="_blank" rel="noopener"><img src="assets/img/logo-mygov.png" alt="MyGov (opens in a new window)" width="120" height="40"></a></li>
          <li><a href="https://www.india.gov.in" target="_blank" rel="noopener"><img src="assets/img/logo-indiagov.png" alt="National Portal of India, india.gov.in (opens in a new window)" width="120" height="40"></a></li></ul>
      <p>Last updated on: <time datetime="<?= $iso ?>"><?= $ddmmyyyy ?></time></p></section>
  </div>
  <div class="wrap gov-footer__base"><p>This is the official Website of SJVN Limited (SJVN), a Public Sector Undertaking of the Government of India under the Ministry of Power.</p><p>© <?= date('Y') ?> All rights are reserved with SJVN Limited.</p></div>
</footer>
<div class="cookie-banner" role="region" aria-label="Cookie consent" hidden> …Fig 40 text… <a href="cookie-settings.php">Cookie Settings</a>
  <button data-consent="customise">Customize cookies</button><button data-consent="essential">Accept essential cookies</button><button data-consent="all" class="btn btn--primary">Accept all cookies</button></div>
<script src="assets/cookie-consent.js" defer></script><script src="assets/external-links.js" defer></script>
<script type="module" src="assets/system.js"></script> … (keep existing module scripts)
```
- `gov-footer.css`: background `#162F6A`, all text white, links underlined white, "›" chevrons via `::before`, focus ring white.
- `cookie-consent.js`:
  - Cookie `sjvn_consent={"v":1,"functional":false,"analytics":false}` with `Max-Age=15552000` (180 d), `SameSite=Lax`, `Secure` when on HTTPS.
  - API: `window.sjvnConsent.has('functional')`; dispatches the `sjvn:consent` event.
  - Hydrates `[data-consent-src]` placeholders into iframes when consent is granted.
- **New pages:**
  - Built on the shared head, header and footer, with a breadcrumb and `<main id="main-content">`.
  - The policy text comes from the WIM. Until it is approved, these pages stay **unlinked**, so the site never shows "coming soon".
  - Help includes Image credits, moved from `credits.html`.
- `feedback.php`:
  - Fields have asterisks and an instruction line, plus the CAPTCHA include from WP4b (`partials/captcha_field.php`, contract C.9).
  - Uses the CSRF helper from WP4.
  - The acknowledgement page shows the reference number and the response time.

**Acceptance:**
- Every page shows all Fig 33 links, the lineage statement and a correct per-page date.
- With no consent, no request goes to google.com (check the DevTools network tab).

### C.4 WP4: Platform security, error handling, configuration

**Owns:**
- New:
  - `partials/bootstrap.php`, `partials/auth.php`, `partials/audit.php`, `router.php`, `.user.ini`, `.htaccess`, `deploy/nginx.conf.example`, `deploy/README.md`.
  - `errors/403.php`, `errors/404.php`, `errors/500.php`.
  - `config/config.example.php`.
  - `sql/004_sessions.sql`, `sql/006_audit_log.sql`.
- Existing: `db.php`, `logout.php`, `keepalive.php` (new).
- Deletes: `hash.php`. Moves `setup.sql` → `sql/001_init.sql`.

**Changes:**
1. **`bootstrap.php`** (auto-prepended to every request):
   - `ini_set('display_errors','0')`; `header_remove('X-Powered-By')`.
   - The security headers from 8.1d; HSTS only on HTTPS.
   - Session cookie parameters (8.2a), then `session_start()` if none is active.
   - Idle timeout: `if (isset($_SESSION['user_id']) && time()-($_SESSION['seen']??time()) > 900) { logout_now(); }`, then `$_SESSION['seen']=time()`.
   - Absolute timeout of 8 h.
   - Single-session check (8.2f).
   - Helpers: `csrf_token()`, `csrf_field()`, `csrf_check()` (`hash_equals`, rotated on login), `json_error()`.
   - `set_exception_handler` → `errors/500.php`.
2. **`router.php`** (php -S only):
   - Deny the patterns listed in 8.3b → 404.
   - Serve existing static files, returning `false`.
   - `.php` files that exist are `require`d.
   - Anything else → `http_response_code(404); require 'errors/404.php';`.
   - Run with: `php -d auto_prepend_file=partials/bootstrap.php -S localhost:8000 -t . router.php`. The user's own `.claude/launch.json` needs these runtime args; that is a user-side config change, not part of this WP.
3. **`.htaccess` / nginx example** for production:
   - `auto_prepend_file`, `Options -Indexes`, `ErrorDocument 403/404/500`.
   - `<FilesMatch "\.(sql|md|bak|orig|ini|json|lock)$"> Require all denied`; deny `partials/`, `config/`, `sql/`, `docs/`, `tools/`, `data/`, `shots/`, `.taste-skill/`.
   - Static caching (7.4d).
   - `Header always unset X-Powered-By`, `ServerTokens Prod`.
   - Simplest of all: move the public files under `public/`.
4. **`db.php`**:
   - Credentials from `config/config.php` (outside the web root) or the environment.
   - `mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT)`, `mysqli_set_charset('utf8mb4')`.
   - On failure, log and render `errors/500.php`.
   - Remove the `session_start()` there.
5. **`auth.php`**: `require_login()`, `require_role($r)` (a 403 page or JSON), `logout_now()`.
6. **`logout.php`**: POST plus `csrf_check()`; clear the session data and the cookie; `audit_log('logout')`; `header('Location: index.php')`. Keep the `localStorage` clean-up by emitting a tiny page only if the JS really needs it (otherwise drop it).
7. **`keepalive.php`**: POST plus CSRF; refreshes `$_SESSION['seen']`; returns `{"expiresIn":900}`.
8. **`audit.php`**: `audit_log($event, $targetId=null)` writes the time, user, IP and user agent. Include a prune query for entries older than 180 days.
9. **Error pages**: correct status, shared head/header/footer, a short message, the search form, and a Home link; no technical details.

**Acceptance:**
- `curl -I` shows no `X-Powered-By`, plus `HttpOnly; SameSite=Lax` (and `Secure` on HTTPS), nosniff, XFO and CSP.
- `/nope.php` → 404 with the branded page.
- `/setup.sql`, `/.taste-skill/about.php.review-bak` and `/partials/head.php` → 404.
- A forced exception → branded 500 with no stack trace.

### C.5 WP4b: Sign-in, 2FA and the admin/user application

**Owns:**
- Existing: `login.php`, `totp.php`, `admin_dashboard.php`, `user_dashboard.php`, `load.php`, `edit.php`, `update.php`, `save_user.php`, `delete.php`.
- New: `captcha.php`, `captcha_audio.php`, `assets/audio/captcha/*.wav`, `partials/captcha_field.php`, `set_password.php`, `forgot_password.php`, `assets/session-timeout.js`, `assets/vendor/qrcode.min.js` (or a server-side QR), `assets/app.js` (moves the inline handlers out), `sql/005_login_attempts.sql`, `sql/007_password_tokens.sql`.

**Changes:**
1. **Guards:** `require_role('admin')` at the top of `load.php`, `update.php`, `save_user.php`, `delete.php` and `edit.php`. `require_role('user')` in `user_dashboard.php`. For `admin_dashboard.php`, `require_login()`, then redirect non-admins to `user_dashboard.php`.
2. **SQL:** prepared statements in `update.php` and `save_user.php`; whitelists for role and department; server-side validation (8.3d); generic error text plus `error_log()`.
3. **CSRF:**
   - All `fetch()` calls send `headers:{'X-CSRF-Token':token}`, with the token from `<meta name="csrf-token">`. That meta tag is printed by WP4's bootstrap through a `$headExtra` slot, or by this WP inside each page's own `<style>`/`<script>` area of `head.php`'s output.
   - `delete.php` becomes POST only.
   - Every form gets `csrf_field()`.
4. **Login:**
   - CAPTCHA (8.2b) and lockout (8.2i).
   - `session_regenerate_id(true)` after the password step and after 2FA.
   - Pending 2FA expires after 5 min.
   - TOTP replay guard.
   - Generic errors; remove the `mysqli_error` echo (`login.php:135`).
   - Self-hosted QR.
   - "Forgot password?" link.
   - Required asterisks and the instruction line.
   - `<main id="main-content">`.
   - Guard `session_start()` (`login.php:2`).
5. **User management:**
   - The password policy, enforced server-side.
   - Replace the plaintext password email with a set-password link (D14).
   - Accessible confirm dialogs for delete and for promotion to admin.
   - Table `<caption>`.
   - `(Choose a department)` / `(Choose a role)` placeholder options.
   - Required markers.
   - Labels aligned with the header ("Home", "User Manuals", "Web Portals").
6. **User dashboard:** hide the department-documents views until `documents.php` exists (D15); fix `session_start()` at `:2`.
7. **Session warning:** include `assets/session-timeout.js` on the login-only pages (both dashboards). It opens a `role="alertdialog"` at 13 min with "Stay signed in" (POST `keepalive.php`) and "Sign out".
8. **Visual:** replace the hard-coded colours in the page `<style>` blocks (`admin_dashboard.php:71-72`, `login.php:212`) and the 16px icon sizes with WP1 tokens.

**Acceptance:**
- An anonymous `curl` to `load.php`, `update.php`, `save_user.php`, `delete.php` and `edit.php` gets 403.
- sqlmap against `update.php` finds nothing.
- Five wrong passwords lock the account.
- The CAPTCHA audio plays and is accepted.
- The session warning appears and extends.

### C.6 WP5: Public pages and content

**Owns:**
- Existing: `index.php`, `about.php`, `pdf.php`, `portal.php`, `contact.php`, `calender.php`, `credits.html` (deleted after Help absorbs it, or rebuilt as `credits.php`), `map.php` (delete, D16), `partials/holidays.php`, `assets/img/*`, `pdf/*` (renames only), `picture/*` (remove unused files).
- New: `partials/breadcrumb.php`, `partials/format.php`, `data/manuals.php`, `assets/pages.css`.

**Changes, for every page:**
- `<main id="main-content" tabindex="-1">`.
- `include 'partials/breadcrumb.php'` with the trail, on inner pages.
- `$pageKeywords`, `$pageUpdated`, and the title wording (5b).
- Abbreviations expanded at first use (6.1b).
- Dates through `fmt_date()`.
- Move the page `<style>` blocks into `assets/pages.css`, using only WP1 tokens: no px font sizes and no hex values.
- `width`/`height` on `<img>`.
- Remove the `$close*` variables if WP3 drops the closing CTA.

**Changes per page:**

- **`index.php`:**
  - New title: "SJVN ERP Portal | SJVN Limited, Ministry of Power, Government of India".
  - An "About SJVN" block (home item c).
  - Holiday tiles as DD.MM.YYYY.
  - Mock-up headings changed to divs (1.3m).
  - Portal rows: the BI link per D17.
  - Show the new-window text visibly or with an icon.
- **`about.php`:** Vision, Mission, Objectives and Functions lists (official text); `$pageUpdated`.
- **`pdf.php`:**
  - Move the `$pdfs`/`$mods` arrays into `data/manuals.php` with `title, file, module, version, released, type`.
  - Rename the `pdf/*` files to `*.pdf`.
  - Remove the TCS proposal mappings (`:21-22,85,113`) and the 5 missing entries (`:16,27-29`, `o16`) instead of showing "File missing".
  - Remove or convert the CSV (`:144`).
  - Show the size and format.
  - Render the list server-side with a `<noscript>`-free fallback.
  - Add the Sort and Category selects with an Apply button, and a "View archive" link.
  - Add a link to Help → "How to open PDF files".
- **`portal.php`:** a visible "Office network only" stays. BI per D17. Rely on WP3's leave-site JS for non-government hosts; `sap.com` hosts are external.
- **`contact.php`:**
  - Functionaries table (D10): name, designation, phone, fax, email, with honorifics.
  - Public dealing hours.
  - WIM, CIO, PIO and Appellate Authority.
  - A Feedback link.
  - The Maps iframe becomes `<div class="photo ct-map" data-consent-src="https://www.google.com/maps?q=…&output=embed" data-consent="functional">` with a fallback link.
  - Guard `session_start()` (`:2`).
- **`calender.php`:** the holiday `<table>` (B.4), DD.MM.YYYY dates, and the month grids kept as visual only. Holidays data keyed by year, with 2027 added when it is issued.
- **Images:** re-encode `luhri-1600.jpg` and `khab-1600.jpg` (6.4a) and add WebP sources.

**Acceptance:**
- The link checker passes.
- No page has inline hex values or px font sizes.
- PAC report on all PDFs.
- Every inner page has a breadcrumb.

### C.7 WP6: Site search

**Owns** (all new): `search.php`, `tools/build-search-index.php`, `data/search-index.json` (generated, denied from the web), `assets/search.css`.

**Changes:**
- The index builder crawls the PHP pages for their title, meta description and h1-h3 text.
- It extracts PDF text with `pdftotext` (poppler, D-ops) for each entry in `data/manuals.php`.
- It stores the type tag (Page, Manual, Portal, Policy).
- `search.php?q=`:
  - Tokenised matching with highlights.
  - Filters by type and sort by relevance or date, applied with a button.
  - A result count in `role="status"`.
  - Empty and no-result messages with suggestions (Sitemap, Help, popular manuals).
  - Hindi queries once WP7 lands.

**Acceptance:**
- Searching "TDS" finds the TDS manuals by body text.
- An empty query shows guidance.
- The results page meets the B.5 checks.

### C.8 WP7: Bilingual Hindi (after WP2, WP3, WP4b and WP5 merge)

**Owns:**
- New: `partials/i18n.php` (`t($key, $fallback)`, `lang_url($code)`, sets `$lang` from `?lang=` or cookie), `lang/en.php`, `lang/hi.php`, `docs/glossary-hi.md`.
- Touches every page file. It therefore runs **after** the other WPs, as a single sequential pass.

**Changes:**
- Externalise the strings.
- `lang="hi"` content uses Noto Sans Devanagari.
- Show "Hindi translation pending" for anything not yet translated (GIGW 5.4.6).
- Translation order: header, footer, home, login, Help, policies, then the rest.
- Manual titles in Hindi where the Rajbhasha cell supplies them.
- A "Report a translation error" link that goes to Feedback.

### C.9 Cross-WP contracts (read-only interfaces)

| Contract | Provider | Consumers |
|---|---|---|
| `<link>` hooks for `a11y.css`, `gov-header.css`, `gov-footer.css`, `pages.css`, `print.css` exist in `head.php` (placeholder files created by WP1) | WP1 | WP2, WP3, WP5 |
| Variables honoured by `head.php`: `$lang`, `$pageTitle`, `$pageDesc`, `$pageKeywords`, `$headExtra` (raw HTML slot for page-specific `<meta name="csrf-token">`) | WP1 | all |
| Variable honoured by `footer.php`: `$pageUpdated` (`Y-m-d`); `$footerMode` kept for compatibility | WP3 | WP5, WP4b |
| `<main id="main-content" tabindex="-1">` on every page | WP5, WP4b | WP2 skip link |
| `csrf_token()`, `csrf_field()`, `csrf_check()`, `require_login()`, `require_role()`, `audit_log()` | WP4 | WP2, WP3, WP4b |
| `partials/captcha_field.php` (label, image, audio, refresh) and `captcha_check(string $input): bool` | WP4b | WP3 (feedback) |
| `[data-consent-src][data-consent="functional"]` placeholders hydrated by `cookie-consent.js` | WP3 | WP5 (contact) |
| `t($key, $fallback)`, `lang_url($code)`; consumers guard with `function_exists` | WP7 | WP2, WP3 |
| Header search: `GET search.php?q=` | WP2 | WP6 |
| Token names (`--brand-v1..v5`, `--ok`, `--err`, `--warn`, `--info`, `--grey-1..3`, `--linen`, `--ic-sm`, `--ic-md`) | WP1 | all CSS |

### C.10 WP8: Governance and operations (non-code, owner-led)

- **People and content:**
  - Appoint the WIM and publish their contacts.
  - Approve the 10 policies (8.4b).
  - Set up the Content Review Policy and the `page_meta` review dates.
- **Code process:**
  - `git init` and a 2-reviewer PR rule (the interim 2-level approval).
  - `tools/linkcheck.sh` weekly.
  - Lighthouse and axe in CI.
- **Hosting:**
  - India-hosted, with WAF, TLS 1.2+, a dedicated DB user, encrypted backups and a DR drill.
  - Security audit by a CERT-In/STQC empanelled lab, then STQC GIGW certification.
- **Records:** keep the self-audit against DBIM F.1 and GIGW Annexure II, using this report as the baseline.

---

## Part D. Decisions for the site owner (recommended default in bold)

| # | Decision | Options | Recommended default | Blocks |
|---|---|---|---|---|
| D1 | Is SJVN authorised to show the State Emblem (Emblem Rules 2007)? | Header 2 + Lockup 3A, or Header 3 + Lockup 3B | **No: Header 3 + Lockup 3B (SJVN logo + "SJVN LIMITED")** until written authorisation exists | WP2 |
| D2 | Colour group | Any DBIM group | **Blue, key colour #162F6A** | WP1 |
| D3 | Show "Ministry of Power, Government of India" in a top strip | Yes / No (not required for Header 3) | **Yes, text only.** Add the flag icon only if the design team approves it. | WP2 |
| D4 | Hindi availability and translator | Full at launch / phased / later | **Phased: header, footer, home, login, Help and policies at launch, the rest within 3 months, by the Rajbhasha cell.** Show "translation pending" in the meantime. | WP7 |
| D5 | Lockup tagline | None / "ERP Portal" / official tagline | **"ERP Portal"** | WP2 |
| D6 | Social media icons in the footer | Official SJVN handles / none | **Only official verified handles. Otherwise omit them** (optional item). | WP3 |
| D7 | MyGov and india.gov.in tiles | Logo tiles / text links | **Logo tiles using official artwork.** Text links until the artwork is obtained. | WP3 |
| D8 | Production domain and hosting | gov.in/nic.in subdomain; India-hosted | **erp.sjvn.nic.in (or an sjvn.gov.in subdomain) on NIC or India-hosted infrastructure** | WP4, WP8 |
| D9 | CCPS banner subscription for an intranet portal | Yes / exempt | **Ask the CIO. Default: not implemented, documented as an intranet exemption request.** | none |
| D10 | Names and contacts for the WIM, CIO, PIO, Appellate Authority and functionaries; official Vision/Mission text; policy text | n.a. | **The ERP & IT Division supplies them. The pages stay unlinked until the content is approved.** | WP3, WP5 |
| D11 | Session idle timeout | Any value | **15 min idle with a warning at 13 min; 8 h absolute** | WP4, WP4b |
| D12 | Login lockout | Any value | **5 failures in 15 min → 15 min lock, plus a progressive delay; CAPTCHA always shown** | WP4b |
| D13 | CAPTCHA provider | Self-hosted / third-party | **Self-hosted image + audio** (no third-party data transfer or consent) | WP4b |
| D14 | New-user credential delivery | Emailed password / set-password link | **One-time set-password link (24 h)** | WP4b |
| D15 | Department "technical/functional documents" feature (no backend today) | Build `documents.php` / hide | **Hide until built** (GIGW 5.4.8) | WP4b |
| D16 | `map.php` | Delete / rebuild | **Delete** (orphan, off-brand) | WP5 |
| D17 | Intranet BI link `http://10.10.237.79:8080` and the "ERP assistant" `http://127.0.0.1:5000` | Keep / change | **BI: keep it marked "Office network only" and request an HTTPS hostname. ERP assistant: remove it from the footer until it has a real URL.** | WP3, WP5 |
| D18 | Manuals mapped to "TCS Tech Proposal_Odisha GRIDCO MBC" and the 5 missing files | Replace / remove | **Remove now. The ERP team supplies the correct files.** | WP5 |
| D19 | Photography | Wikimedia stand-ins / SJVN's own | **SJVN's own project photos.** Keep the stand-ins with credits until they arrive. | WP5 |
| D20 | Mobile breakpoint for the DBIM mobile type scale | 640 / 768 | **Below 640px** (matches the existing kit) | WP1 |
| D21 | Date format | DD.MM.YYYY / DD-MM-YYYY | **DD.MM.YYYY** | WP5, WP3 |
| D22 | "Site Map" or "Sitemap" | Either | **"Sitemap"** | WP3 |
| D23 | Google Maps on Contact | Consent-gated embed / link only | **Consent-gated embed plus an always-visible "Open in Google Maps" link** | WP5 |
| D24 | Keep the large closing CTA above the footer | Keep it in `<main>` / drop it | **Drop it from the footer.** Pages may add a CTA section inside `<main>`. | WP3, WP5 |
| D25 | Rights-line wording | "…SJVN Limited" / "…SJVN Limited, Government of India" | **"All rights are reserved with SJVN Limited"** | WP3 |
