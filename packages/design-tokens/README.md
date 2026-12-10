# design-tokens

`tokens.json` is the single source. `node build.mjs` generates `build/tokens.css` (Vue), `build/rafgo_tokens.dart` (Flutter) and `build/contrast-report.txt`, and exits non-zero if any required text/background pair fails WCAG AA.
