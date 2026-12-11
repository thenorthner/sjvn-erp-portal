# SJVN ERP Portal: DBIM v3 + GIGW 3.0 Implementation Checklist

Scope: frontend rebuild of the SJVN Limited ERP portal. SJVN is a CPSE (Public Sector Undertaking) under the Ministry of Power. Pages: Home, About, User Manuals library, Web Portals, Holiday Calendar, Contact, Sign-in with 2FA, Admin dashboard, User dashboard.

Sources:
- **DBIM**: Digital Brand Identity Manual v3, MeitY, January 2025. Refs are given as `DBIM <section>, p.<printed page>`. The PDF page is roughly the printed page + 20.
- **GIGW**: Guidelines for Indian Government Websites and Apps 3.0. Refs are `GIGW <section>, p.<page>`. The printed page equals the PDF page.

Level labels:
- **MANDATORY**: the document says "must", or the item is in the DBIM F.1 generic compliance checklist, the GIGW Annexure II conformity matrix, or WCAG 2.1 AA as adopted by GIGW.
- **RECOMMENDED**: the document says "should", "may" or "preferably", or the rule is mandatory only for Ministries/Departments (DBIM Annexure A / F.2) and SJVN is adapting it.
- **SILENT**: neither document has a rule. Do not present an implementation choice as a compliance requirement.

Scope notes:
- GIGW 2.2 (p.13): "browser-based intranet applications should also follow these guidelines". All government-owned sites/apps **must** comply.
- DBIM 1 (p.1): implement DBIM *together with* GIGW 3.0. DBIM does not replace GIGW.
- DBIM Annexure A and Checklist F.2 are written for Ministry/Department websites. Checklist F.1 (generic) applies to all government organisations, CPSEs included (DBIM F, p.143).

---

## 1. Design tokens

### 1.1 Primary colour group: choose ONE

- [ ] **MANDATORY.** Use exactly one colour group from the DBIM primary palette across all pages. Never mix groups. (DBIM 2.1(i), p.5; F.1 A-1, p.144)
- [ ] **MANDATORY.** All other colours (backgrounds, cards, text, status, greys) must come from the functional palette (§1.2). (DBIM 2.2, p.6; F.1 A-2)
- [ ] **RECOMMENDED.** If the organisation has an existing brand colour, pick the group that complements it. (DBIM 2.1(iii), p.5)
- [ ] **INFORMATIVE.** The group is mandated for digital platforms only, not for print. (DBIM 2.1(v))

DBIM primary palette (Figure 1, p.6), variants 1 (darkest, the "key colour") to 5 (lightest):

| Group | V1 (key) | V2 | V3 | V4 | V5 |
|---|---|---|---|---|---|
| Burgundy | #6C1340 | #A32966 | #DB70A6 | #EBADCC | #FAEBF2 |
| Purple | #29136C | #4729A3 | #8B70DB | #BDADEB | #EEEBFA |
| **Blue (selected for SJVN)** | **#162F6A** | **#214AAB** | **#5279D7** | **#A3BBF3** | **#D2DFFF** |
| Green (teal) | #0F5757 | #2D8686 | #75BDBD | #A6D9D9 | #D9F2F2 |
| Chrome Yellow | #5D3E00 | #916100 | #DDA73A | #F4D390 | #FFEECC |
| Cinnamon Red | #771D1D | #A72626 | #D75151 | #FAAAAA | #FCDADA |

**Decision: Blue group, key colour #162F6A.**
- SJVN's established corporate brand colour is blue. DBIM 2.1(iii) says to choose the group that "complements and strengthens" an existing brand colour.
- DBIM 2.1(ii) says the group should represent the organisation's functions. Blue suits a power/energy utility. That second point is our judgement; DBIM does not assign colours to sectors.
- Do NOT use functional "Deep Blue" #1D0A69 as the brand colour. DBIM reserves it for Gov.In root websites (DBIM 2.2.1 Table 1, p.7).

Text-on-colour rules (DBIM 4.4 Fig 17, p.23, **MANDATORY**). Contrast ratios were computed by us with the WCAG formula.

| Background | Allowed text | Contrast |
|---|---|---|
| #162F6A (V1) | Inclusive White #FFFFFF | 12.74:1 |
| #214AAB (V2) | Inclusive White #FFFFFF | 7.98:1 |
| #5279D7 (V3) | **No text.** DBIM marks this column with an X. | white 4.14:1, fails |
| #A3BBF3 (V4) | Deep Earthy Brown #150202 or key #162F6A | 10.52:1 / 6.65:1 |
| #D2DFFF (V5) | Deep Earthy Brown #150202 or key #162F6A | 15.11:1 / 9.55:1 |

- [ ] **RECOMMENDED.** Gradients are optional. A gradient uses exactly two variants of the selected group. Figure 2 shows them vertical, darker on top. (DBIM 2.1(vi), p.5-6) Example pairs: #162F6A→#A3BBF3, #162F6A→#D2DFFF, #214AAB→#D2DFFF.
- [ ] **MANDATORY.** Every text/background and UI/background pair must meet GIGW contrast: 4.5:1 for normal text, 3:1 for large text and UI components. (DBIM 2.1(iv); GIGW 5.2.14, 5.2.18)

### 1.2 Functional palette

Source: DBIM 2.2.1 Table 1, p.7-8, **MANDATORY**.

| Token | Hex | Use per DBIM |
|---|---|---|
| Linen | #EBEAEA | Background to highlight images, quotes and callouts; outline/border of boxes and components |
| Inclusive | #FFFFFF | Primary page background; headshot background; text and icons on dark; emblem on dark; cookie banner background |
| Deep Earthy Brown | #150202 | Body text on light backgrounds (instead of pure black) |
| Black | #000000 | Only for the State Emblem on a light background |
| Deep Blue | #1D0A69 | Reserved for Gov.In root sites. Not for SJVN. (The PDF prints "#1DOA69" with a letter O; the correct hex is #1D0A69.) |
| Liberty Green | #198754 | Success |
| Mustard Yellow | #FFC107 | Warning. Use dark text (#150202, 12.37:1). White fails at 1.63:1. |
| Coral Red | #DC3545 | Error |
| Blue | #0D6EFD | Information; hyperlinks. The key colour of the selected group may also be used for links. |
| Grey 01 | #C6C6C6 | Functional grey |
| Grey 02 | #8E8E8E | Functional grey |
| Grey 03 | #606060 | Functional grey |

Contrast cautions (our computation against WCAG thresholds; DBIM does not state these):
- #0D6EFD on white is 4.50:1, exactly at the AA floor. #198754 and #DC3545 on white are each 4.53:1. Use #162F6A (12.74:1) for links where there is any doubt, and do not use #0D6EFD on tinted backgrounds. On #162F6A, #0D6EFD gives only 2.83:1.
- Do not use Grey 01 (1.71:1) or Grey 02 (3.28:1) for text on white. Grey 03 #606060 (6.29:1) is fine for secondary text.
- Linen #EBEAEA on white is only 1.2:1. It is acceptable for card or table borders, which are decorative. For **form input borders and other UI component boundaries**, GIGW 5.2.18 / SC 1.4.11 requires 3:1, so use Grey 02 #8E8E8E (3.28:1 on white) or darker.
- **MANDATORY.** Never put white text on Linen. (DBIM 4.4 Fig 16)

### 1.3 Typography

- [ ] **MANDATORY.** Typeface: **Noto Sans**. (DBIM 4.1, p.19; F.1 C-11)
- [ ] **MANDATORY.** Weights: only Regular 400, Medium 500, Semi-Bold 600, Bold 700. (DBIM 4.1.1(iii), Fig 15) The numeric values are the standard CSS mapping; DBIM gives only the names.
- [ ] **MANDATORY.** Use the Noto family for regional scripts: **Noto Sans Devanagari** for Hindi. Also Noto Sans Bengali, Gujarati, Gurmukhi, Kannada, Malayalam, Oriya, Tamil and Telugu if those languages are added. (DBIM 4.2 Table 2, p.20)
- [ ] **MANDATORY.** Text encoding is Unicode/UTF-8. Legacy non-Unicode Hindi fonts are not allowed. (GIGW 5.1.13, p.39; 5.4.10, p.96)
- [ ] **MANDATORY.** Body text is left-aligned (no justify, no centre). In tables, text cells are left, numeric cells right, and column headers centre. (DBIM 4.1.1(i); F.1 C-12)
- [ ] **MANDATORY.** No all-caps for long sentences or paragraphs. (DBIM 4.1.1(ii); F.1 C-13) Short uppercase labels such as button text and section kickers do appear in DBIM figures.
- [ ] **MANDATORY.** Use real text, not images of text. (DBIM 4.3; GIGW 5.2.16)

Type scale (DBIM 4.3.1 Table 3, desktop; 4.3.2 Table 4, mobile; **MANDATORY** per F.1 C-14):

| Style | Desktop px | Mobile px | Allowed weights |
|---|---|---|---|
| H1 | 36 | 24 | Bold / Semi-Bold / Medium |
| H2 | 24 | 20 | Bold / Semi-Bold / Medium |
| H3 / Subtitle | 20 | 16 | Bold / Semi-Bold / Medium |
| Paragraph 1 (body) | 16 | 14 | Bold / Regular |
| Paragraph 2 | 14 | 12 | Bold / Semi-Bold / Regular |
| Small Text 1 | 12 | 10 | Semi-Bold / Regular |

- DBIM does not define the breakpoint between "desktop" and "mobile" (SILENT). Pick one, e.g. 768px, and document it as a project decision.
- Sizes are given in px. Implement them in rem (16px = 1rem) so text can be resized to 200%. (GIGW 5.2.15, MANDATORY)
- [ ] **RECOMMENDED.** Line height 1.2-1.5× font size. (DBIM 4.5(iii), p.24)
- [ ] **MANDATORY.** The layout must survive user overrides of line-height 1.5×, paragraph spacing 2×, letter-spacing 0.12× and word-spacing 0.16×, with no fixed-height text boxes. (GIGW 5.2.19 / SC 1.4.12) Suggested values that satisfy both: body 1.5, headings 1.2-1.3.
- [ ] **MANDATORY.** Headings H1-H6 in proper hierarchy with no skipped levels, following the DBIM scale. (GIGW 5.2.32; DBIM 7.1.3(v), RECOMMENDED)
- [ ] **RECOMMENDED.** Use a moderate line length and generous whitespace. DBIM gives no numeric value (DBIM 7.1.3(iv)); a max-width of 60-80ch is our suggestion.

Type colours (DBIM 4.4, p.23, **MANDATORY**):
- Body text on white or Linen: Deep Earthy Brown #150202.
- Headings and accent text on white: key colour #162F6A is allowed (Fig 17 Burgundy example).
- On V1/V2: white text. On V4/V5: #150202 or #162F6A. On V3: no text.

### 1.4 Icons

- [ ] **MANDATORY.** Use icons from the DBIM Toolkit Visual Components Library (https://dbimtoolkit.digifootprint.gov.in). If an icon is missing, make a custom one in the same style or request it via the Toolkit. (DBIM 3.5; F.1 B-6)
- [ ] **MANDATORY.** Pick ONE style for the whole platform: Line (outline) **or** Filled. Never mix them. (DBIM 3.3; F.1 B-5) Recommendation for SJVN: Line. DBIM figures show about 2px strokes with rounded joins at 24px, but DBIM does **not** mandate a stroke width (SILENT).
- [ ] **MANDATORY.** Sizes are 24, 32, 48 and 64 px only, each including 2px padding. The live areas are 20, 28, 44 and 60 px. (DBIM 3.4 Fig 8-9; F.1 B-8)
- [ ] **MANDATORY.** Formats: PNG, WEBP or SVG only. (DBIM 3.7(ii); F.1 B-7) Icon fonts are not a listed format.
- [ ] **MANDATORY.** Icon colour is the key colour #162F6A or Inclusive White #FFFFFF only. (DBIM 3.7(iii); F.1 A-3)
- [ ] **MANDATORY.** Never stretch or squash an icon. (DBIM 3.7(iv); F.1 B-9)
- [ ] **MANDATORY.** Icons on images or banners need sufficient contrast. Recommended method: a black overlay at 80% transparency with a white icon on top. (DBIM 3.7(v), Fig 11; F.1 B-10)
- [ ] **RECOMMENDED.** Give icons a tooltip or hover text, e.g. "Translate this page!" on the language icon. Significant actions get icon plus text label (Add, Download, Save). Use icons sparingly and pick unambiguous ones. (DBIM 3.8(i)-(iv))
- [ ] **MANDATORY.** Icon-only controls need an accessible name, and decorative icons need `alt=""` or `aria-hidden`. (GIGW 5.2.1(a),(f))

### 1.5 Buttons

- [ ] **MANDATORY.** All CTA buttons have a consistent size and the same padding. (DBIM 4.5(i); F.1 C-16)
- [ ] **MANDATORY.** Buttons have distinct enabled, hover, focus and disabled states. (DBIM 4.5(i) Fig 19; F.1 C-17) Fig 19 pattern mapped to the Blue group:
  - Enabled: V5 #D2DFFF background, #162F6A text and icon.
  - Hover: darker tint V4 #A3BBF3.
  - Focus: tint background plus a 2px #162F6A outline.
  - Disabled: grey background with grey text.
  - Primary filled variant: #162F6A background with white text.
- [ ] **MANDATORY.** Every clickable item changes noticeably on hover. (DBIM 4.5(iv); F.1 C-18)
- [ ] **RECOMMENDED.** Labels are action-oriented, 1 to 3 words, and easy to translate ("Download", "View", "Visit Website"). An optional leading icon is allowed. (DBIM 4.5(i), Fig 18)

### 1.6 Radius, spacing, grid

- **SILENT.** Neither document specifies a spacing scale, grid columns, breakpoints or corner radius.
- DBIM figures show: buttons with "very slightly rounded" corners; accessibility-panel tiles at about 8px radius; rounded sub-nav bars on inner pages; cards with thin borders. These are observations, not rules. Define a project token set and keep it consistent, because consistency itself is mandatory (DBIM A.4; GIGW 5.1.23).
- Fixed numbers that DO exist: icon padding 2px (DBIM 3.4). CCPS banner/post sizes are in §7.6.

---

## 2. Header

### 2.1 Which header and lockup a CPSE uses

What the documents say:
- **DBIM 5.2 Table 5 (p.27).** PSUs use **Logo Lockup 3A** (State Emblem + organisation logo + name) **or 3B** (organisation logo + name, no Emblem). Which one depends on whether the organisation is permitted to use the Emblem under the *State Emblem of India (Regulation of Use) Rules, 2007* and later MHA guidelines (DBIM 5.2, p.28). **MANDATORY.**
- **DBIM 5.4.2 / 5.4.3 (p.32-33).** Organisations allowed the Emblem use **Header 2** with Lockup 3A. Organisations **not** allowed the Emblem use **Header 3** with Lockup 3B. **MANDATORY.**
- **GIGW 5.1.1 (p.32).** The State Emblem must be shown on homepages of Central Government Ministries/Departments. "Public Sector organisations and autonomous bodies should display their official logo." Emblem use must comply with the State Emblem of India (Prohibition of Improper Use) Act, 2005. **MANDATORY.**
- **DBIM A.4.1.2(i).** Header 1 (Lockup 2, Emblem + "Government of India" + Ministry name) is for Ministries/Departments only. **Do not use it for SJVN.**

**Default for SJVN: Header 3 + Lockup 3B** (SJVN logo + "SJVN LIMITED" + optional tagline). Switch to Header 2 + Lockup 3A only if SJVN confirms it is authorised to use the State Emblem. That is a legal/admin question the documents leave to the Emblem Rules.

**Showing the parent ministry (Ministry of Power):**
- DBIM's **Header 2** figure (Fig 30) has a thin top strip with a tricolour flag icon and the **parent ministry/department name**, with the callout "Parent ministry/department name".
- **Header 3** (Fig 31) and its text do **not** include this strip. DBIM therefore requires no parent-ministry strip for a Header 3 organisation (SILENT). Adding it is a design choice.
- Where DBIM **does** require the parent ministry is the **footer lineage statement** (§3.5). MANDATORY.
- GIGW 5.2.28 asks for the full organisation identity in the home page `<title>` (§5.3).

### 2.2 Header structure (Header 3, DBIM Fig 31, p.33), top to bottom, left to right

Optional row 0, only if you adopt the Header 2-style strip. It is not required for Header 3:
- [ ] RECOMMENDED / design choice: a thin strip on the left with a flag icon and "Ministry of Power, Government of India" in small regular text. In Header 2 the user controls sit at the right of this strip.

Row 1, main identity row, white background:
1. [ ] **MANDATORY.** Lockup 3B on the left: SJVN logo, then "SJVN LIMITED" in bold uppercase, then an optional tagline in regular weight below. (DBIM 5.2.4, 5.4(ii))
   - Lockup text is black on white, or white on dark. (DBIM 5.3; F.1 D-22)
   - Lockup sizing, weight and spacing are consistent on all platforms. (DBIM 5.2)
   - Logo `alt` is e.g. "SJVN Limited logo". (GIGW 5.1.1)
   - Logo file is under 100 KB, in JPG/PNG/SVG/WEBP, never stretched (CSS `height` + `width:auto`). (DBIM 5.5; F.1 E-26..29)
2. [ ] **MANDATORY.** Search bar, centre-right. It is "highlighted": a bordered box, magnifier icon in a left cell, placeholder "Search...", and a 2px bottom border in the key colour. It stays in the same position on every page. (DBIM 5.4 figure callout "Search bar retained for familiarity across sites"; DBIM 9(v); GIGW 5.2.31: labelled "Search", consistent position, upper third of the page.)
3. [ ] **MANDATORY (space only).** Co-branding / marquee logo space for centrally published campaign logos: at most 2 logos in the header, with extras in a separate logo section. (DBIM 5.4(ii)) If there is no content, leave it empty rather than inventing logos.
4. [ ] **MANDATORY.** User controls cluster, far right. Order: **Skip to main content** | **Language selection (अ/A icon)** | **Accessibility controls (person icon)**, separated by thin vertical dividers, icons in the key colour. (DBIM 5.4(i), Fig 29-31, Fig 43; F.1 D-24)
5. [ ] **MANDATORY.** Profile icon for Login/Register, for organisations with a post-login workflow. The ERP has one, so show Sign in when logged out and a user menu when logged in. (DBIM 5.4(ii), 5.4.3)

Row 2, global navigation:
6. [ ] **MANDATORY.** A full-width row below the identity row. "Home" first, then top-level sections with dropdown chevrons. Active item is bold, key colour, with a thick underline. A thin key-colour rule runs under the whole nav. (DBIM 5.4(i), Fig 29-31)
7. [ ] **RECOMMENDED.** Header/nav is sticky on scroll. (DBIM A.4.1.2(i))

- [ ] **MANDATORY.** One unified header on every page and across all of the organisation's platforms. (DBIM 5.4; GIGW 5.1.23)
- [ ] **MANDATORY.** The organisation name in the header switches to Hindi when Hindi is selected (e.g. "एसजेवीएन लिमिटेड"). (DBIM 5.4(ii))

### 2.3 Accessibility controls (toolbar/panel)

- [ ] **MANDATORY.** The header must have Skip to main content, Language selection and Accessibility controls. (DBIM 5.4(i); F.1 D-24)
- [ ] **MANDATORY.** The skip link is the first focusable element and targets `#main-content`. (GIGW 5.2.27 / SC 2.4.1)
- [ ] **RECOMMENDED (figure-defined).** The Accessibility Controls panel (DBIM 8, Fig 44, p.67) opens from the accessibility icon:
  - Header: icon, title "Accessibility Controls", close (X).
  - 2-column grid of outlined tiles (icon above an uppercase label), in this order: **DARK CONTRAST, INVERT / SATURATION, TEXT SIZE INCREASE (A+) / TEXT SIZE DECREASE (A−), HIGHLIGHT LINKS / HIDE IMAGES, DEFAULT CURSOR**.
- [ ] **RECOMMENDED.** Text-size controls increase all page text up to 200%. (GIGW 5.2.15) DBIM's panel has A+ and A−. A reset ("A") is not in Fig 44 but is a sensible addition.
- [ ] **RECOMMENDED.** A high-contrast mode or contrast toggle. (GIGW 5.2.14 evaluator note) DBIM's "Dark Contrast" tile covers this.
- A separate "Dark mode" theme is **SILENT** in both documents.
- [ ] Panel behaviour, **MANDATORY**:
  - Keyboard operable, no focus trap, Esc closes it. (GIGW 5.2.21, 5.2.22, 5.2.20)
  - Toggles expose state (`aria-pressed`). (GIGW 5.2.49)
  - Settings persist in a persistent cookie or localStorage with an expiry. (DBIM 7.6.3.1)
- **Screen Reader Access:** GIGW 3.0 has **no** separate "Screen Reader Access" page requirement (SILENT). DBIM 5.6 lists "screen reader access" as a resource inside **Help**. Put that content in Help (§4) and optionally link it from the panel.
- **Sitemap:** linked from the footer (§3). DBIM does not put it in the header toolbar (SILENT on header placement). GIGW 5.2.31 requires a sitemap or equivalent.

### 2.4 Language switch

- [ ] **MANDATORY.** Language selector in the header, same place on every page, icon/label "अ | A". Its dropdown lists each language in its own script: "English", "Hindi (हिन्दी)". (DBIM 7.5.1(i), Fig 43; GIGW 5.4.10 "prominent language selection link")
- [ ] **RECOMMENDED.** Tooltip "Translate this page!". "Powered by Bhashini" footer in the dropdown, if Bhashini is used. (DBIM 3.8(i), Fig 12/43)
- [ ] **MANDATORY.** Mark the language option labels with `lang="hi"` / `lang="en"`. (GIGW 5.2.39)
- [ ] **RECOMMENDED.** Switching keeps the user on the equivalent page, using a `/en/` `/hi/` prefix or `?lang=`. (DBIM 7.5.2(iv)c,f)

### 2.5 Navigation rules

- [ ] **MANDATORY.** Repeated navigation keeps the same relative order on every page. (GIGW 5.2.42)
- [ ] **MANDATORY.** Same function, same label on every page. (GIGW 5.2.43)
- [ ] **MANDATORY.** Provide more than one way to find pages: menu, search and sitemap. (GIGW 5.2.31)
- [ ] **MANDATORY.** Every inner page has a self-explanatory title, a Home link, and a link to its parent section. A breadcrumb satisfies the last two. (GIGW 5.1.18)
- [ ] **MANDATORY.** Every page stands alone for ownership, navigation and context. (GIGW 5.1.2)
- [ ] **MANDATORY (Annex A).** "3-click approach": any content is reachable within 3 clicks from home. (DBIM Annex A intro, p.81) Annex A targets Ministry sites but this is cheap to meet.
- [ ] **RECOMMENDED.** Use 3 levels at most (category → subcategory → page). Labels are short and translatable. (DBIM 7.1.2, 4.5(ii))
- [ ] **RECOMMENDED.** DBIM A.1's L1 set (Ministry / Offerings / Documents / Media / Connect) is mandatory only for Ministries. Suggested SJVN adaptation: Home | About | User Manuals | Web Portals | Holiday Calendar | Contact.
- [ ] **MANDATORY.** Dropdown menus open on hover/focus and are dismissible (Esc), hoverable and persistent. (GIGW 5.2.20) They must be fully keyboard operable. (GIGW 5.2.21)

---

## 3. Footer

### 3.1 Required elements

Source: DBIM 5.6 (p.34) and F.1 D-25 (**MANDATORY**); GIGW 5.1.18.

- [ ] **Website Policies**: terms of use, privacy policy, hyperlink policy, copyright policy, etc.
- [ ] **Sitemap**: hierarchical, at least 2 levels.
- [ ] **Related Links**: other related websites/applications, e.g. SJVN main site, Ministry of Power.
- [ ] **Help**: FAQs, screen reader access, accessibility help, site certificates, etc.
- [ ] **Feedback**
- [ ] **Contact Us**
- [ ] **Last Updated On**: the latest content update date of *the current page*, not a site-wide date.

Optional (DBIM 5.6, "may"; RECOMMENDED):
- [ ] **Archives**. Note that GIGW 5.1.8 makes an Archives section **MANDATORY**, so include it.
- [ ] **Social Media Links**: X, YouTube, Facebook, Instagram in Fig 33. Include only if SJVN has official handles. For an internal ERP portal, DBIM's social requirements are written for public sites.

Also required by GIGW:
- [ ] **MANDATORY.** Link to the National Portal of India, https://www.india.gov.in, on the homepage. It opens in a new window/tab (`target="_blank" rel="noopener"`), and the link tells the user it opens in a new window. (GIGW 5.1.12; Annex II Q-12)
- [ ] **MANDATORY.** "Terms and Conditions" link on the homepage. (GIGW 5.1.18(j)) This can be the Website Policies page with a Terms section, but the label must be findable.
- [ ] **MANDATORY.** "Contact us" on every page. (GIGW 5.1.18) "Help" on every page in a fixed location. (GIGW 5.1.14)

### 3.2 Exact labels and order (DBIM Fig 33, p.34, **MANDATORY layout**)

- Background: key colour **#162F6A**. All text and links white. (DBIM 5.6; F.1 A-4)
- Left block, heading **"USEFUL LINKS"** (bold caps). Links prefixed with a "›" chevron in a grid:
  - Row 1: **Archives | Site Map | Help | Contact Us**
  - Row 2: **Website Policies | Related Links | Feedback**
- Right block, heading **"SUBSCRIBE FOR UPDATES"**:
  - Social icons X, YouTube, Facebook, Instagram (white outline).
  - Hyperlinked white-tile logos: **MyGov** and **india.gov.in**. The india.gov.in tile also satisfies the National Portal link.
  - **"Last updated on: DD-MM-YYYY"**.
- Bottom line: rights statement plus lineage (§3.5).

Spelling: Fig 33 uses "Site Map" and Tables 8/12 use "Sitemap". Pick one and use it consistently (GIGW 5.2.43).

### 3.3 Last updated / reviewed

- [ ] **MANDATORY.** "Last Updated On" reflects the current page's last content update. (DBIM 5.6) GIGW 5.1.5 allows the date posted or the date last reviewed/modified. It is required on the homepage and important entry pages, usually in the footer.
- [ ] **MANDATORY.** Day before month. (DBIM A.5.6(viii)) Use e.g. 10-12-2026 or 10.12.2026.
- [ ] **MANDATORY.** The CMS/DB stores `updated_at` and `reviewed_at` per page so the value is real. (GIGW 5.1.5)

### 3.4 Visitor counter, hosting line, NIC line

- **Visitor counter: SILENT.** Neither document requires or mentions one. Do not add one as a compliance item.
- **"Hosted by NIC" / "Designed and developed by" lines: SILENT.** Not required by DBIM 5.6 or GIGW. Hosting rules are about *where* the site is hosted (India; §8), not a footer line.
- **"Content owned by ..." wording: SILENT.** That phrase is not in either document. DBIM prescribes the lineage statement below instead.

### 3.5 Ownership / lineage statement

- [ ] **MANDATORY.** PSU lineage pattern (DBIM 5.6, p.35, verbatim example for GAIL), applied to SJVN:
  > "This is the official Website of SJVN Limited (SJVN), a Public Sector Undertaking of the Government of India under the Ministry of Power"
- [ ] **MANDATORY (figure).** Rights line in Fig 33: "All rights are reserved with <organisation>, Government of India". For SJVN: "All rights are reserved with SJVN Limited". Whether to append "Government of India" is a wording choice; the figure example is a Ministry.
- [ ] **MANDATORY.** Ownership appears on every page in the header or footer. (GIGW 5.1.2, 5.1.18(d))
- [ ] **MANDATORY.** Show the WIM's (Web Information Manager's) contact details on the site, on Contact Us or in the footer. (GIGW 5.4.1)

---

## 4. Mandatory pages

| Page | Level | Source | Must contain |
|---|---|---|---|
| **About Us** | MANDATORY | GIGW 5.1.9, 5.1.18(c); Annex II Q-9 | Organisation information and main activities/functions, with a mechanism to keep it current. DBIM A.5.1.1 (recommended for SJVN) adds vision, mission, objectives and functions **as a list**. |
| **Contact Us** | MANDATORY | GIGW 5.1.10; DBIM A.5.5; GIGW 5.4.1 | Complete contacts of important functionaries: telephone, fax, postal address, email, public-dealing timings. WIM contact details. DBIM A.5.5 / F.2 E-22 (recommended for SJVN): accurate CIO, WIM, Appellate Authority and PIO details, plus correct map geotagging. Linked from home and every page. |
| **Feedback** | MANDATORY | GIGW 5.1.11; DBIM 5.6, D.1.5 | Online structured feedback form, acknowledgement on submit explaining how it will be processed, and a timely-response process. |
| **Help** | MANDATORY | GIGW 5.1.14; DBIM 5.6 | Online help; how to open file formats (PDF viewer); how to access audio/video; required plug-ins; purpose of the site; visitor policies; FAQs; screen reader access info; accessibility help; site certificates (e.g. STQC). Linked from every page in a fixed location. |
| **Sitemap** | MANDATORY | DBIM 5.6; GIGW 5.2.31, 5.1.18(i) | Hierarchical list of all pages, at least 2 levels. |
| **Website Policies** (one page, or a hub with sub-pages) | MANDATORY | DBIM 5.6; GIGW 4.1.1 Q3-Q5, 5.3.3, 5.4.3; Annex II Lifecycle S/N 3 | Public policies: **Copyright Policy**, **Hyperlinking Policy**, **Privacy Policy**, **Terms & Conditions** (Terms of Use). Content must match the WIM-approved policies in the Website Quality Manual. |
| ↳ Copyright Policy | MANDATORY | GIGW Q3, 5.1.4, 5.4.3(a) | Terms for reuse of site content. |
| ↳ Hyperlinking Policy | MANDATORY | GIGW Q4, 5.4.4 | Policy on links to and from the site; authenticity and relevance of linked information. |
| ↳ Privacy Policy | MANDATORY | GIGW 5.3.3; DBIM 7.6.4(v) | Easy-to-read: data collected, storage, use and user rights (DPDP Act 2023). |
| ↳ Terms & Conditions | MANDATORY | GIGW Q5, 5.1.18(j), 5.4.3(f) | Terms of use. Do **not** "outright disclaim" content of other government sites (GIGW Q5). |
| **Archives** | MANDATORY | GIGW 5.1.8; DBIM A.5.6(xi) | Expired or outdated items (circulars, notices, superseded manual versions) with archival date. |
| **Cookie Settings** | MANDATORY | DBIM 7.6.4(iii), Fig 41 | Breadcrumb "Home / Cookies"; H1 "Cookie Settings"; intro; "ESSENTIAL COOKIES" (Session, Persistent: shown ON, locked); "OPTIONAL COOKIES" (Preference/functionality, default OFF) with Off/On toggles; "Save Preferences" button. |
| **Related Links** | MANDATORY | DBIM 5.6 | Links to related sites/apps. External links get an external-link indicator and a leave-site warning (GIGW 5.4.4). |
| **Search results** | MANDATORY | DBIM 9; F.1 H-41/42; GIGW 5.2.31 | Results across HTML, PDFs and image metadata (§7.3). |
| **Custom error pages** (403/404/500) | MANDATORY | GIGW 5.3.1 A(c), A(g) | No source code or stack trace. Directory/asset URL access redirects here. Include header, footer, search and a Home link. |
| **Accessibility Statement** | **SILENT** | none | Neither document names this page. DBIM 5.6 puts "accessibility help" under **Help**. Optional; if added, link it from Help. |
| **Disclaimer** | **SILENT** | GIGW 4.1.1 Q5 only | Not required. GIGW warns against disclaiming other government sites. Use Terms & Conditions. |
| **Screen Reader Access** | **SILENT as a separate page** | DBIM 5.6 (inside Help) | Put it as a Help section listing compatible screen readers. |
| **Under construction pages** | **PROHIBITED** | GIGW 5.4.8 | Never publish or link to "under construction" or "work in progress" pages. |

Home page minimum content (GIGW 5.1.18, **MANDATORY**):
- (a) organisation or service name
- (b) logo
- (c) About the organisation
- (d) links to all major sections/modules (all manual categories and portals)
- (e) links to all services offered
- (f) Contact us
- (g) Feedback
- (h) National Portal
- (i) Search and/or Site Map
- (j) Terms and conditions

Plus: last updated date (GIGW 5.1.5).

Mapping to the ERP portal:
- **User Manuals:** use the DBIM document listing pattern (A.5 Figs 74-79, RECOMMENDED): banner with breadcrumb and H1; toolbar with Search, Sort by, Category, "10 per page"; light-tint header row (TITLE | DATE | TYPE/SIZE | action); row cards with a "VIEW" button; pagination; "VIEW ARCHIVE".
- **Web Portals:** list with an external-link indicator and a leave-site warning for non-government destinations (GIGW 5.4.4).
- **Holiday Calendar:** dates day-before-month, a real `<table>` with caption and `th scope` (GIGW 5.1.19). Prints on A4 (GIGW 5.1.20).

---

## 5. Accessibility (GIGW 3.0 specifics beyond a generic WCAG 2.1 AA pass)

Baseline, **MANDATORY**: WCAG 2.1 Level AA, all 50 success criteria in GIGW 5.2.1-5.2.50 / Annex II. Items GIGW adds or makes concrete:

- [ ] **MANDATORY.** `<html lang="en">` or `lang="hi"` per page (GIGW 5.1.17, 5.2.38). `lang` on in-page language changes such as Hindi phrases and switcher labels (5.2.39). Set the Lang entry in PDF metadata (5.2.38).
- [ ] **MANDATORY.** Unique descriptive `<title>` per page. Home title includes full identity with country (GIGW 5.2.28), e.g. "SJVN Limited, Ministry of Power, Government of India". Inner pages: "User Manuals | SJVN ERP Portal".
- [ ] **MANDATORY.** `<meta name="description">` and `<meta name="keywords">` in every `<head>`. (GIGW 5.1.17; Annex II Q-17)
- [ ] **MANDATORY.** Site remains readable in logical order with CSS off. (GIGW 5.1.16) CSS does all layout. (GIGW 5.1.15) No layout tables. (GIGW 5.1.19)
- [ ] **MANDATORY.** Data tables use `<caption>`, `<th scope>` and `headers/id` for complex tables. (GIGW 5.1.19)
- [ ] **MANDATORY.** A4 print stylesheet (`@media print`, `@page { size: A4 }`). (GIGW 5.1.20)
- [ ] **MANDATORY.** Text resizes to 200% with relative units, and browser zoom is never blocked. (GIGW 5.2.15) **RECOMMENDED:** on-page text-size controls. (5.2.15)
- [ ] **MANDATORY.** Reflow at 320 CSS px width with no horizontal scroll (data tables exempt). (GIGW 5.2.17) No orientation lock. (5.2.10)
- [ ] **MANDATORY.** Links in body text get a distinct colour **and** an underline. (GIGW 5.2.12)
- [ ] **MANDATORY.** Required form fields are not shown by red alone: asterisk plus an instruction line, e.g. "All required fields are marked with an asterisk (*)". (GIGW 5.2.7)
- [ ] **MANDATORY.** CAPTCHA (required on login, §8) has a text alternative identifying its purpose **and** an alternative in another sensory mode, e.g. an audio CAPTCHA alongside the image. (GIGW 5.2.1(e))
- [ ] **MANDATORY.** Time limits such as ERP session timeout: let the user turn off, **or** adjust to at least 10× the default, **or** warn before expiry with at least 20 s to extend by a simple action, extendable at least 10 times. (GIGW 5.2.24 / SC 2.2.1) Implement a modal: "Your session will expire in 2 minutes. [Stay signed in]", with `role="alertdialog"`.
- [ ] **MANDATORY.** Carousels, tickers and announcements that auto-move for more than 5 s get Pause/Stop. (GIGW 5.2.25) DBIM's Announcements ticker (A.4.1.2(iii)) has a pause control.
- [ ] **MANDATORY.** Nothing flashes more than 3 times per second. (GIGW 5.2.26) Auto-playing audio stops within 3 s or has a control. (5.2.13)
- [ ] **MANDATORY.** Visible focus indicator on everything focusable, never `outline:none` without a replacement. (GIGW 5.2.33) Focus order follows the DOM, no positive tabindex. (5.2.29)
- [ ] **MANDATORY.** No context change on focus or on select change. Filters (Category, Sort, per page) need an Apply/Go button or prior notice. (GIGW 5.2.40, 5.2.41)
- [ ] **MANDATORY.** Status messages ("Saved", "12 results", "OTP sent") use `role="status"` / `aria-live` without moving focus. (GIGW 5.2.50)
- [ ] **MANDATORY.** Accessible name contains the visible label. (GIGW 5.2.36) Custom widgets (tabs, accordions, modals, toggles) expose name, role and state. (5.2.49) Valid markup with unique IDs. (5.2.48)
- [ ] **MANDATORY.** Link text makes sense alone (no bare "click here" or "read more"). (GIGW 5.2.30)
- [ ] **MANDATORY.** Videos (training videos for manuals): captions (5.2.3), audio description or full text alternative (5.2.4, 5.2.6), transcript for audio-only (5.2.2). DBIM A.5.4.2: captions for all videos.
- [ ] **MANDATORY.** Documents: tagged, accessible, OCR'd PDFs (not image-only scans) with correct reading order. (GIGW 5.2.16, 5.2.29, 5.4.9; DBIM 7.1.3(i), A.5.6(vii))
- [ ] **MANDATORY.** Give content creators tools to create accessible content, e.g. an upload form that requires alt text and document title. (GIGW 3.2)
- [ ] **RECOMMENDED.** Test with screen readers and accessibility tools every release, in every language. (GIGW 5.2 evaluator actions; DBIM 7.5.2(iv)i)
- Link to an "accessibility statement": **SILENT** (see §4).

---

## 6. Content and imagery

### 6.1 Language and copy

- [ ] **MANDATORY.** British English throughout (organisation, colour, centre). No Hinglish. No spelling or grammar errors; run a spell/grammar check before publishing and keep records. (DBIM 7.1.3.3(i)-(ii), A.5.6(iv); GIGW 5.1.25)
- [ ] **MANDATORY.** Expand abbreviations at first use on each page, e.g. "Enterprise Resource Planning (ERP)", "Two-Factor Authentication (2FA)", or use `<abbr title>`. (DBIM 7.1.3.3(iii))
- [ ] **RECOMMENDED.** Concise and impartial tone, simple words ("use", not "utilise"), short sentences, bullets, no jargon or an explanation for it. (DBIM 7.1.3.1-7.1.3.2; GIGW Q6)
- [ ] **MANDATORY.** Bilingual English + Hindi. (DBIM 7.5, D.1.4; GIGW 5.4.10, A7) Translate and update all language versions together, and show "translation pending" status for untranslated content. (GIGW 5.4.6) If full translation is hard, translate the most-accessed content first. (GIGW 5.4.10)
- [ ] **RECOMMENDED.** Keep an organisation glossary for consistent Hindi terms and transliteration of module names. (DBIM 7.5.2(i),(iii)) Provide a way to report translation errors. (DBIM 7.5.3(i)) The target of all 22 official languages is aspirational. (DBIM 7.5)
- [ ] **MANDATORY.** Honorifics used uniformly (Dr., Shri, Smt., Mr., Ms.). Officer listings by seniority. (DBIM A.5.6(v)-(vi))
- [ ] **MANDATORY.** No "under construction" pages. Event content is dated. (GIGW 5.4.8)
- [ ] **MANDATORY.** No offensive or discriminatory content. (GIGW 5.4.5)

### 6.2 Dates and numbers

- [ ] **MANDATORY.** Day before month. (DBIM A.5.6(viii)) DBIM figures use "14.07.2018" (DD.MM.YYYY); DBIM F.2 F-27 shows DD-MM-YYYY style. Pick one separator and use it everywhere. Holiday Calendar example: 26.01.2027.
- [ ] **MANDATORY.** Where a date input format is expected, state it, e.g. "DD/MM/YYYY". (GIGW 5.2.45)
- **Indian numbering (lakh/crore grouping): SILENT.** Neither document mentions it. Using `en-IN` formatting is a local choice.

### 6.3 Downloadable documents (User Manuals library)

- [ ] **MANDATORY.** Each download shows a self-explanatory title, **file format and size**, e.g. "Payroll User Manual (PDF, 2.3 MB)", plus download/use instructions (can link to Help). (GIGW 5.1.6; Annex II Q-6)
- [ ] **MANDATORY.** CMS/DB fields for title, instructions, format and size (size auto-computed). (GIGW 5.1.6)
- [ ] **MANDATORY.** For each circular, notification, form or document: complete title, language (if not English), purpose/procedure, and validity where applicable. (GIGW 5.1.7)
- [ ] **MANDATORY.** Accessible PDF only. No editable DOC/DOCX/PPT/XLS downloads. (DBIM 7.1.3(i), A.5.6(vii), A.5.4.4)
- [ ] **MANDATORY.** Document titles at most 250 characters (DBIM A.5.3). Periodic documents are versioned with date of release (A.5.3). For manuals: version + release date.
- [ ] **RECOMMENDED.** Document size limits: 50 MB max (DBIM A.5.3); presentations 5 MB (A.5.4.4); brochures 20 MB (A.5.4.3). Keep downloads small (GIGW 5.1.6). Virus-scan uploads (GIGW 5.1.6).
- [ ] **RECOMMENDED.** Metadata: title, author, description; information-type and persona tags. (DBIM A.5.3, A.3.1-A.3.2: tagging is MANDATORY in Annex A)
- [ ] **MANDATORY.** For third-party documents, cite the source: complete title, owner organisation, year of publication. (GIGW 5.1.3)

### 6.4 Imagery

- [ ] **MANDATORY.** File size caps: background images under 500 KB; banner/header images under 500 KB; thumbnails under 100 KB; high-resolution photos under 5 MB; logos under 100 KB; L2 card images under 100 KB. (DBIM 6.1.1 Table 6; F.1 F-29..32; A.5.2.1)
- [ ] **MANDATORY.** Image formats: JPEG/JPG, PNG, WEBP (F.1 F-33). Table 7 (RECOMMENDED): WEBP for photos, PNG for transparency, JPEG for photos without transparency.
- [ ] **MANDATORY.** Resize images to actual pixel dimensions before publishing. (DBIM 6.1.1) Generate a thumbnail for each high-resolution image, with a view/download-original option. (6.1.1; F.1 F-34)
- [ ] **MANDATORY.** Meaningful alt text on all informative images. (DBIM 6.1.2(i); GIGW 5.2.1) **RECOMMENDED:** no "image", "image of" or "picture of"; at most 140 characters except informative images. (DBIM 6.1.2(ii)-(iv)) Decorative images use `alt=""`.
- [ ] **MANDATORY.** No third-party watermarks. Only images with usage rights/licence, with permission from prominently featured people. No search-engine-grabbed images. (DBIM 6.1.3; F.1 F-35)
- **Image credits / photo bylines: SILENT.** The rules cover licence and permission, not a visible credit line.
- **"No stock imagery with foreign context":** no such explicit rule. Closest is DBIM 6.2 (RECOMMENDED): photos should "capture emotion/story" and avoid anything that does not represent India appropriately, including background signage. Prefer SJVN's own project photos (hydro, solar, wind, transmission).
- [ ] **MANDATORY.** Headshots (officers, CMD, directors): white background, 1:1 square, face about 50% of the frame, looking into the camera. Photo on the left of the page means the person faces right or centre. (DBIM 6.1.4; F.1 F-36)
- [ ] **MANDATORY.** Banner text is HTML overlaid on the image, never baked into the image. (DBIM 8.1; GIGW 5.2.16)
- [ ] **RECOMMENDED.** Use images only where they add value. (GIGW 5.2.16) Use WebP/AVIF with `srcset`/`sizes`. (DBIM 10.3.2) Lazy-load below the fold. (DBIM 10.1.2) Set explicit `width`/`height` (DBIM 10.3.1, MANDATORY).

---

## 7. Forms, cookies, search, performance

### 7.1 Forms (Sign-in, 2FA, Feedback, Admin CRUD)

Source: DBIM Annex B (p.109-111). G-31..G-34 are mandatory, the rest recommended. GIGW 5.2.x is mandatory.

- [ ] **MANDATORY.** Form instructions at the start of the form. (DBIM B(i); F.2 G-31)
- [ ] **MANDATORY.** Required fields marked with "*" or "Required" next to the label, plus an instruction line. (DBIM B(iv); GIGW 5.2.7)
- [ ] **MANDATORY.** Labels are clickable: `<label for>`. (DBIM B(ix)) Every input has a label or instructions. (GIGW 5.2.45, A9)
- [ ] **MANDATORY.** Fully keyboard operable. (DBIM B(vi); GIGW 5.2.21)
- [ ] **MANDATORY.** `autocomplete` tokens on personal-data fields: `username`, `current-password`, `one-time-code`, `name`, `email`, `tel`. (GIGW 5.2.11)
- [ ] **MANDATORY.** Errors identify the field and describe the problem in text, with a correction suggestion where known. Never reveal which credential was wrong where that would weaken security. (GIGW 5.2.44, 5.2.46)
- [ ] **MANDATORY.** Delete, edit or other irreversible admin actions are reversible, checked, or confirmed with a review/confirm step, e.g. a confirm dialog before deleting a user or manual. (GIGW 5.2.47)
- [ ] **RECOMMENDED.** Single column, one field per line (B(v)). Labels above fields in sentence case, no placeholder-as-label (B(viii)). Field width matches the expected input (B(x)). Group fields under titled sections (B(ii)). Use one date picker, not Day/Month/Year fields (B(iii)). Split long forms into steps (B(vii)).
- [ ] **RECOMMENDED.** Radio buttons for 6 options or fewer, stacked vertically, with a default selected (B(xi)). Dropdown meta-options like "(All)" or "(None)" go first, in parentheses, with no blank items (B(xii)).
- [ ] **RECOMMENDED.** The primary action is prominent; secondary actions (Reset/Cancel) have less weight and a warning or undo. Primary stays disabled until required data is entered. Show submission feedback and prevent double submit. (B(xiii)-(xiv))
- [ ] **RECOMMENDED.** Help text only for unfamiliar fields, always visible, next to the field. (B(xv))

### 7.2 Cookies and privacy

- [ ] **MANDATORY.** Cookie consent banner fixed at the **bottom** of the page with Accept / Reject / Customise. (DBIM 7.6.1(ii), Fig 40; F.1 G-40) Fig 40 content:
  - Line 1 (bold): "This website uses cookies to provide a better user experience."
  - Line 2: "By clicking accept, you agree to the policies outlined in the Cookie Settings", with "Cookie Settings" as a link.
  - Buttons: "CUSTOMIZE COOKIES" | "ACCEPT ESSENTIAL COOKIES" | "ACCEPT ALL COOKIES".
  - Banner background: Inclusive white (DBIM Table 1).
- [ ] **MANDATORY.** Consent is in the user's preferred language. (DBIM 7.6.1(i); F.1 G-39) No pre-checked boxes. Purpose stated in simple language. Data minimisation. (DBIM 7.6.4(i)-(ii), DPDP Act 2023)
- [ ] **MANDATORY.** Essential cookies need no consent. Session cookies have no Expires/Max-Age and are deleted at logout. Persistent cookies have explicit expiry and may store language, accessibility settings, cookie preferences and login. Non-essential cookies (functionality, analytics, social) are set only after consent. (DBIM 7.6.2-7.6.3.2)
- [ ] **MANDATORY.** Cookie Settings page (see §4).
- [ ] **MANDATORY.** User data stored within India and deleted when no longer needed. (DBIM 7.6.4(vii); GIGW 5.3.2 A(a))

### 7.3 Search

- [ ] **MANDATORY.** Search on every page in the header, labelled "Search", same position. (GIGW 5.2.31; DBIM 9(v))
- [ ] **MANDATORY.** Search covers all content: HTML pages, **PDF text** and image metadata. (DBIM 9(vi); F.1 H-42; Annex A intro) For manuals, index the PDF text.
- [ ] **MANDATORY (Annex A).** CMS tagging and categorisation (information-type tag such as "Guideline", "Form", "Policy"), used to narrow results. (DBIM A.3, A.3.1)
- [ ] **RECOMMENDED.**
  - Sort and filter by category and date. (DBIM 9(iv))
  - Handle empty queries gracefully, and suggest alternatives when there are no results. (9(vii))
  - Autocomplete, spelling correction and synonyms. (9(viii))
  - Multilingual queries. (9(iii), 7.5.3(ii))
  - Context-driven results. (9(i))
  - Text/image/voice search. (9 intro)

### 7.4 Performance

- [ ] **MANDATORY.** Responsive across screen sizes. (DBIM 10.2.2; F.1 I-43; GIGW 5.1.15) Test on multiple devices and browsers, including Hindi pages. (GIGW 5.1.13, 5.1.15)
- [ ] **MANDATORY.** Usable on slow connections: lightweight pages. (GIGW Q9)
- [ ] **MANDATORY.** Track loading, interactivity and visual stability (LCP / INP / CLS). (DBIM 10 intro) DBIM gives **no numeric thresholds** (SILENT); use Google's Core Web Vitals "good" thresholds as a project target.
- [ ] **MANDATORY.** Responsive interactions: defer non-critical JS, use preload hints. (DBIM 10.2.1) Limit and async-load third-party scripts. (10.4.1) Explicit media dimensions. (10.3.1) Configure caching. (GIGW 5.3.1 A(o))
- [ ] **RECOMMENDED.**
  - Lazy-load, reduce server response time, optimise the critical path, async/defer scripts, skeleton screens. (DBIM 10.1.1-10.1.3)
  - Cache-Control headers on static assets. (10.1.4)
  - CDN. (10.4.2) Must still respect India hosting.
  - Lighthouse audits and monitoring. (10.4.3-10.4.4)
  - Self-host Noto Sans / Noto Sans Devanagari WOFF2 subsets with `font-display: swap`. This is our suggestion; DBIM does not specify font delivery.
- [ ] **RECOMMENDED.** Analytics only after consent. (DBIM 10.5, 7.6.3.2)

---

## 8. Security headers and lifecycle (PHP site)

### 8.1 Transport and headers

- [ ] **MANDATORY.** HTTPS only. Redirect HTTP to HTTPS. Send **HSTS** (`Strict-Transport-Security`). (GIGW 5.3.2 Dev(g); 4.3.1 S7)
- [ ] **MANDATORY.** TLS 1.2 or higher only. Disable SSLv2, SSLv3, TLS 1.0, TLS 1.1, 3DES and RC4. (GIGW 5.3.2 Dev(q))
- [ ] **MANDATORY.** Valid certificate, at least 2048-bit with SHA-256. Track expiry and renew in time. (GIGW 5.3.2 Dev(h)-(i))
- [ ] **MANDATORY.** Hide technology details: `expose_php = Off` (no `X-Powered-By`), Apache `ServerTokens Prod` + `ServerSignature Off`, or nginx `server_tokens off`. (GIGW 5.3.1 A(d); 5.3.2 Dev(j))
- **CSP, X-Frame-Options / frame-ancestors, X-Content-Type-Options, Referrer-Policy: SILENT in GIGW by name.** GIGW requires OWASP Top 10 / ASVS conformance and an audit clearance (5.3.1), and ASVS expects these headers. Recommended values:
  - `Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; object-src 'none'; base-uri 'self'`
  - `X-Content-Type-Options: nosniff`
  - `Referrer-Policy: strict-origin-when-cross-origin`
  - `X-Frame-Options: DENY`

### 8.2 Sessions, auth, login

- [ ] **MANDATORY.** All cookies, including PHP's session cookie, set `Secure` and `HttpOnly` (GIGW 5.3.1 A(e)): `session.cookie_secure=1`, `session.cookie_httponly=1`. `SameSite` is SILENT in GIGW; use `Lax` or `Strict` per ASVS.
- [ ] **MANDATORY.** **CAPTCHA on login pages** (GIGW 5.3.1 A(f)), with a text and audio alternative (GIGW 5.2.1(e)).
- [ ] **MANDATORY.** Multi-factor authentication for login. The existing TOTP 2FA satisfies this. Strong password policy and a secure password recovery mechanism. (GIGW 5.3.1 A(k))
- [ ] **RECOMMENDED.** Password policy: at least 12 characters, mixed case, numbers and symbols, no personal info, change every 3 months or sooner, no reuse. (GIGW 5.3.2 Dev(d) note)
- [ ] **MANDATORY.** Passwords stored with salted strong hashing (`password_hash` with bcrypt or argon2). No plaintext secrets in config, source or DB. (GIGW 5.3.1 A(b), B(b))
- [ ] **MANDATORY.** No concurrent active sessions. (GIGW 5.3.2 Dev(t)) The wording is ambiguous; the usual reading is one active session per user, where a new login invalidates the old one.
- [ ] **MANDATORY.** RBAC with least privilege on every record and action. Admin vs user dashboards enforced server-side. (GIGW 5.3.1 A(l); 4.3.1 S2/S5/S11)
- **Session timeout duration: SILENT.** GIGW gives no number. Whatever value you choose must meet the warn-and-extend rule in §5 (GIGW 5.2.24).
- **Login attempt limit / lockout: SILENT.** No number in GIGW. Rate limiting or lockout is implied by S9 ("strong authentication and account protection") and OWASP ASVS. Choose a value, e.g. a progressive delay after 5 failures, and document it as a project decision.
- Session ID regeneration on login and CSRF tokens: not named in GIGW (SILENT). They are required by OWASP ASVS, which GIGW 5.3.1 mandates.

### 8.3 Application hardening

- [ ] **MANDATORY.** Custom error pages for all errors, never leaking code or stack traces (`display_errors=Off` in production). (GIGW 5.3.1 A(c))
- [ ] **MANDATORY.** Directory listing and traversal disabled. Direct requests to code/asset paths go to the custom error page. (GIGW 5.3.1 A(g))
- [ ] **MANDATORY.** Default admin usernames and default server pages renamed. Admin panel URL is not a default path. (GIGW 5.3.1 A(h))
- [ ] **MANDATORY.** Client-side **and** server-side input validation, syntactic and semantic. (GIGW 5.3.1 A(p)) Parameterised queries / PDO prepared statements. (4.3.1 S8) Output encoding against XSS. (S13)
- [ ] **MANDATORY.** Web server/PHP-FPM not running as root or Administrator. (A(i), A(r)) Absolute paths for any exec. (A(s)) Protect `.htaccess` and other config files. (5.3.2 Dev(k))
- [ ] **MANDATORY.** Secure file uploads (validate type and size, store outside the web root, no execution) and virus scanning. (GIGW 4.3.1 S6; 5.1.6) Specific upload rules are otherwise SILENT; follow ASVS.
- [ ] **MANDATORY.** Keep PHP, libraries, CMS and plugins patched. Remove obsolete JS/CSS/PHP libraries. (GIGW 5.3.1 A(a); 5.3.2 Dev(n)-(o), (u); S14)
- [ ] **MANDATORY.** Database:
  - Least-privilege app user, no public DB IP, TLS to the DB. (B(f), B(g), B(i))
  - Encryption at rest and in transit. (B(a))
  - Default DB passwords changed. (B(c))
  - Audit trail enabled. (B(m))
  - Backups: more than one copy, off-server, automated and tested. (B(p))
- [ ] **MANDATORY.** Application logging of authentication events, user access and changes, and privilege elevation. Periodic review. Logs retained for a **rolling 180 days**. (GIGW 5.3.1 A(n); 5.3.2 A(h), Dev(r))
- [ ] **MANDATORY.** All TLS to external APIs. (A(j)) Secure coding practices document based on OWASP, covering the 12 areas. (A(m))
- [ ] **MANDATORY.** Hosting in India; HSP provides DC/DR/BCP in HA mode; WAF; VA/PT; SFTP only; DR drill at least yearly. (GIGW 5.3.2 A(a)-(j))
- [ ] **MANDATORY.** Security audit clearance before production from NIC, STQC, or a CERT-In/STQC empanelled lab. Re-audit at least yearly or on any source change, whichever is earlier. (GIGW 5.3.1, B(r); DBIM D.2.1) Report incidents to NIC-CERT (incident@nic-cert.nic.in) and CERT-In (incident@cert-in.org.in, +91-1800-11-4949). (B(s))
- [ ] **MANDATORY.** Approved Security Policy, Privacy Policy and Contingency Management Plan. (GIGW 5.3.3)

### 8.4 Lifecycle and content management

- [ ] **MANDATORY.** Appoint a Web Information Manager (WIM), senior official not below Joint Secretary rank or the CPSE equivalent. Contact details shown on the site. (GIGW 5.4.1)
- [ ] **MANDATORY.** WIM-approved policies: Copyright; Content Contribution, Moderation & Approval (CMAP); Content Archival (CAP); Content Review (CRP); Hyperlinking; Privacy; Terms & Conditions; Website Monitoring Plan; Contingency Management Plan; Security Policy. (GIGW 5.4.3; Annex II Lifecycle S/N 3)
- [ ] **MANDATORY.** CMS workflow create → moderate → approve → publish, with at least 2 levels. (GIGW 5.4.5; DBIM A.5.6(iii))
- [ ] **MANDATORY.** Expiry date on time-sensitive items (notices, circulars, announcements). Automatic move to Archives on expiry. `archive_date` recorded. (GIGW 5.1.7-5.1.8; DBIM 7.3, A.5.6(xi))
- [ ] **MANDATORY.** Regular content review per the Content Review Policy, with a review date stored per page and manual feeding "Last updated/reviewed". (GIGW 5.1.5)
- [ ] **MANDATORY.** No broken links. Periodic automated link check with a report and immediate fix. (GIGW 5.4.7; Annex IV) All links HTTPS, clearly identifiable, periodically validated. (DBIM 7.1.3(ii), A.5.6(x))
- [ ] **MANDATORY.** Warn before leaving to external non-government sites. (GIGW 5.4.4)
- [ ] **MANDATORY.** Version control and change log for code. Development isolated from production. (GIGW 5.3.2 Dev(v)-(w))
- [ ] **MANDATORY.** GIGW 3.0 conformance certified by STQC. (DBIM E(b); GIGW 2.1 CQW: RECOMMENDED there, MANDATORY via DBIM E(b))
- [ ] **MANDATORY.** Self-audit against DBIM Checklist F.1 (Table 17) and GIGW Annexure II before release. (DBIM F; GIGW 3.6)
- [ ] **RECOMMENDED.** Technical team monitors performance, security, availability and traffic. (GIGW Annex IV)

### 8.5 Not applicable or low relevance for an internal ERP portal (documented, not implemented)

- CCPS banner/posts integration (DBIM 7.4; F.1 G-38 lists it as MANDATORY for all organisations). Sizes: full-width 1800×338/500/600, short 320×245 and 640×245, posts area 960×245 in 4 layouts. Confirm with the CIO whether an intranet portal must subscribe.
- PM Quote, Minister headshots, Personas, social feeds band (DBIM A.4.1.2): Ministry-only (F.2).
- gov.in / nic.in domain (GIGW 5.1.21): MANDATORY for public sites. Confirm hosting/domain for the portal.
- API integration with India Portal, DigiLocker, MyGov and similar (GIGW 5.1.22): SSO with SJVN systems is the relevant part. Social media integration (GIGW 5.1.24) mainly concerns public sites.
