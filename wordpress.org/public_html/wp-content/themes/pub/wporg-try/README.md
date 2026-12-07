# Try WordPress

The theme for [wordpress.org/try/](https://wordpress.org/try/): a live WordPress site in the
visitor's browser, run by [WordPress Playground](https://wordpress.org/playground/). Nothing is
installed and nothing is saved; the site lives in the tab.

It's a child of `wporg-parent-2021` with one block, `wporg/try-wordpress`
(`src/try-wordpress/`), and two templates: `front-page.html` runs the demo, and
`page-preview.html` shows its previews.

## Setting up the site

- The site needs one page, with the slug `preview`. Tabs that WordPress opens from the demo
  (the editor's Preview, "View site") land there, since a visitor's site can only be shown
  inside a page of this one. `environments/try/bin/after-start.sh` creates it locally.
- Text is in the `wporg` text domain. All of the app's strings end up in
  `build/try-wordpress/view.js`. That file's neighbours are large, so `wp i18n make-pot`
  needs more memory than PHP's default when it reads this folder.

## Development

    npm install
    npm run build      # or `npm run start` to rebuild on changes
    npm run lint:js
    npm run lint:css

`build/` is committed. To run the site locally, see "Try WordPress" in `environments/README.md`.

## The demo's sites

A visitor lands in one of the sites in `src/try-wordpress/app/blueprint.ts`: the Ipsum theme,
which comes with WordPress, or one of six starter sites of the
[Mētis](https://github.com/WordPress/metis) theme. Their files are in `assets/demo/`:

- `<theme>/content.xml`, a WordPress export, and the pictures the site switcher shows.
  `metis/<site>/content.xml` is the export of one of Mētis's own demo sites.
- `metis/metis.zip`, the theme, until it's in the Theme Directory.
- `media/`, the images the exports use, one copy of each.
- `<theme>/SOURCE`, the commit the files came from.

To refresh them (the scripts need macOS, for `sips`):

    bin/build-demo-content.sh ipsum    # or metis; takes a git ref too
    python3 bin/build-metis-site.py <news|magazine|writer|personal> <export.xml>

The second takes an export of `https://metis-<site>.mystagingwebsite.com/` (Tools → Export →
All content). Both finish by running `bin/localize-demo-media.py`, which downloads the exports'
images into `assets/demo/media/` and points the exports at them, so that nothing is fetched
from another site when a visitor's site is built. Then `npm run build`, since the list of
images is part of the script.

## When WordPress 7.2 is released

Set `DEFAULT_VERSIONS.wp` in `blueprint.ts` back to `latest`. It's `beta` until then, because
Ipsum arrives with 7.2.
