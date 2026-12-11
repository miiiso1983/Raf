# RafGo — Brand Guidelines (implementation summary)

Version 0.1 · Source: `docs/source/RafGo_Brand_Identity_v1.0.pdf` (authoritative for the logo) and MDP §2. This file restates the brand for engineers; it does not redesign anything. **The approved logo must not be redrawn or altered without owner approval (MDP §2).**

## 1. Identity

| | |
|---|---|
| Name | RafGo · رف كو ("Raf" = shelf) |
| Slogan EN | Connect. Work. Grow. |
| Slogan AR | فرص أقرب، إنجاز أكبر. |
| Positioning | Independent on-demand retail workforce marketplace for FMCG companies, retailers and field workers in Iraq |

## 2. Logo

- Mark: white shelf emblem with turquoise products, turquoise forward arrow (chevron) and turquoise swoosh; wordmark "Raf" white + "Go" turquoise; Arabic wordmark "رف كو" (owner decision 2026-12-12; the brand board image still shows the old "رَف غو"); divider line turquoise.
- Reference files in repo: `assets/brand/rafgo-logo-reference-dark.png` (1536×1024, dark background), `assets/brand/rafgo-brand-board-reference.png` (concept board).
- **These are raster references only.** Vector master (SVG/PDF), transparent PNG, light-background version, monochrome version, app-store icon exports (iOS 1024, Android adaptive foreground/background), favicon set and splash assets are **not yet produced** (Brand PDF p.2, p.5). Tracked as OD-01.
- Usage rules (Brand PDF p.2): do not stretch, recolor arbitrarily, rotate or replace. Clear space ≥ ¼ of emblem width. Emblem alone for compact app icons; omit slogans at small sizes.
- Until masters exist, UIs use the raster logo on navy surfaces only and never on white backgrounds (the white emblem disappears on light surfaces).

## 3. Colour

| Token | Hex | Role (Brand PDF p.3) |
|---|---|---|
| brand.navy (primary) | `#0B1726` | Navigation, dark surfaces, brand background |
| brand.turquoise (accent) | `#00D9CC` | Accent, selected states, dark-mode highlights |
| brand.teal (support) | `#009688` | Supporting accent |
| surface.light | `#E2E8F0` | Borders, secondary surfaces |
| white | `#FFFFFF` | Light cards, text on dark |
| brand gradient | turquoise → navy | Shown on the board as "التدرج الرئيسي" (main gradient); use only for splash/hero, never behind body text |

Note: the brand board labels `#0B1726` "الأساسي" (primary) and `#00D9CC` "التانوي/الثانوي" (secondary), while the MDP calls turquoise "Primary Turquoise". Both agree on usage; tokens name them by role (navy = primary, turquoise = accent).

### Measured contrast (WCAG 2.x)

| Foreground on background | Ratio | Use |
|---|---|---|
| Navy on Turquoise | **10.13 : 1** | ✅ Primary button label (brand rule: navy text on turquoise, not white) |
| White on Turquoise | 1.78 : 1 | ❌ Never |
| Turquoise on Navy | 10.13 : 1 | ✅ Accent text/icons in dark mode |
| Turquoise on White | 1.78 : 1 | ❌ Never as text or sole indicator on light surfaces |
| White on Teal #009688 | 3.67 : 1 | ⚠️ Large text (≥ 18.66 px bold / 24 px) and icons only |
| Navy on Teal | 4.91 : 1 | ✅ |
| Teal-700 `#00796B` (derived) on White | 5.32 : 1 | ✅ Links/accent text on light surfaces **[PROPOSED derived shade]** |
| Navy on White | 18.03 : 1 | ✅ Body text light mode |
| Navy on `#E2E8F0` | 14.62 : 1 | ✅ |
| `#E2E8F0` on White | 1.23 : 1 | Borders only (non-text, decorative) |

## 4. Typography

- All languages: **Almarai** (ADR-054, bundled locally, SIL OFL 1.1). Kurdish (Sorani): Almarai lacks ڕ ڵ ێ ۆ, so a fallback face is required before Kurdish ships (OD-21).
- Weights: 400 body; 500–600 labels; 600–700 headings.
- Sizes: captions 12–14, body 14–16, section headings 20–24, page titles 28–32.
- Tabular numerals for money and KPIs (`font-variant-numeric: tabular-nums`; Almarai digits).
- Both fonts are under the SIL Open Font License per their Google Fonts distribution; licensing review still listed as open in the Brand PDF (OD-01). Fonts are bundled in apps (no runtime Google Fonts calls, for privacy and offline).

## 5. Voice

Clear, respectful, practical. Arabic is the primary language (Modern Standard Arabic with Iraqi-friendly vocabulary, e.g. "مروج"). Money always shows amount + currency + due date. Never overpromise ("certified" certificates are not externally accredited — MDP §28).

## 6. Open brand production items (from Brand PDF p.5)

Official trademark and store-name reservation unverified; final vector logo, transparent master, light-background logo, app-store icon exports and font licensing review not included. **Do not claim these assets are complete.**
