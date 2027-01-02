# PressHub Minimalista (Kadence child theme)

Gives the free Kadence theme the look of the Minimalista Base blog theme. Kadence Pro is not needed.

| Minimalista Base | How this theme does it |
|---|---|
| Grey top bar with today's date, search on the right | Kadence header top row: HTML element with `[presshub_today]`, search icon |
| Large centred site title (Work Sans 70px) | Header main row, logo centred, brand typography |
| Centred uppercase menu between two thin rules | Header bottom row, navigation centred, rules in `assets/minimalista.css` |
| Featured posts grid (2 small, 1 large, 2 small) and the Trending strip on the home page | `inc/home-sections.php`, switched on and off in Customize → PressHub home page |
| Social Media Strips (Popular published posts & Trending in Cyprus) with horizontal/vertical scroll and aligned arrows | `inc/social-strips.php`, `assets/social-strips.js`, CSS in `assets/minimalista.css`; configured in **PressHub → Settings → Social publishing → Social media strips** |
| Post list: image beside centred byline, title, categories and excerpt; sidebar on the right | Kadence blog archive options plus the loop order in `functions.php` |
| Article: image, then centred byline, title, categories; "You may also like" | Kadence single post options |
| Sidebar widgets in one bordered box, Roboto Slab titles | CSS |
| Dark footer widget row, white copyright row | Kadence footer middle and bottom rows |
| Accent `#d14a2b` (pagination, buttons, hovers) | Kadence palette colour 1 |

## How it is set up

`inc/defaults.php` changes Kadence's **defaults** through `kadence_theme_options_defaults`; it never writes settings. Everything stays editable in Appearance → Customize, and a saved Customizer value wins over these defaults.

- Kadence stores Customizer settings per active theme, so switching a site that already customised Kadence to this child theme starts from these defaults.
- The colour palette is one site-wide option (`kadence_global_palette`). If the site already saved its own Kadence palette, that palette stays. To use Minimalista's colours there, set them in Customize → Colors (1 `#d14a2b`, 2 `#b23b20`, 3 `#333333`, 4 `#616161`, 5 `#7a7a7a`, 6 `#999999`, 7 `#dddddd`, 8 `#f3f3f3`, 9 `#ffffff`).

Fonts: Work Sans (text, title) and Roboto Slab (headings) from Google Fonts, as Minimalista loads them. Work Sans has no Greek letters, so Greek text falls back to Verdana, as it does in Minimalista. Kadence can serve the fonts from the site itself (Customize → General → Performance → Load Google Fonts Locally).

## Dev environment

The folder is linked into the local WordPress like the plugin:

```powershell
New-Item -ItemType Junction -Path dev-env\wordpress\wp-content\themes\presshub-minimalista -Target presshub-minimalista
php dev-env/bin/wp-cli.phar --path=dev-env/wordpress theme install kadence
php dev-env/bin/wp-cli.phar --path=dev-env/wordpress theme activate presshub-minimalista
```

## Installing on a site

Kadence must be installed. Zip the `presshub-minimalista` folder, upload it in Appearance → Themes → Add New → Upload, and activate it.

## Updates

From 1.0.2 the theme checks the repository's GitHub releases, like the PressHub plugins, and offers updates in Dashboard → Updates.

- Every release (`v*` tag, `.github/workflows/release.yml`) also builds `presshub-minimalista.zip`.
- The release tag is the suite's version, so the theme reads the version from `presshub-minimalista/style.css` at that tag. An update shows only when that version is higher than the installed one. **Bump `Version:` in `style.css` (and `PRESSHUB_MINIMALISTA_VERSION`) for every theme change you want to ship.**
- The checker is the library bundled with the PressHub AI Editor plugin and uses its GitHub token (`presshub_ai_github_token`). Without that plugin the theme does not check for updates.
- Releases without the theme zip are skipped, never the repository archive.

## Empty sidebar

When the sidebar has no widgets, the theme shows Archives, Calendar and Categories. Add any widget in Appearance → Widgets to replace them.

## Social Media Strips

Two independent strips can be displayed using `PressHub_Social_Strips` data:
- **Popular strip** — our own published posts from the Social Queue (`PressHub_Social_Queue`).
- **Trending strip** — collected high-engagement posts from **Trending in Cyprus** (`PressHub_AI_Social_Trending`).

Placement slots (`after_header`, `after_featured`, `after_trending`, `before_footer`, `sidebar`), orientation (`horizontal` or `vertical` with aligned navigation arrows), included platforms, titles, and post counts (1–30) are configured in **PressHub → Settings → Social publishing → Social media strips**. The `[presshub_social_strip type="popular|trending" orientation="" count=""]` shortcode is also available.
