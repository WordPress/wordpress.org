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
    npm test

The optional browser test runs against a local English demo with access to WordPress Playground.
It blocks the first content download, checks the recovery controls on a short screen,
and retries the import. Set `TRY_URL` if the local site uses a different URL.

    npx playwright install chromium
    npm run test:browser

`build/` is committed. To run the site locally, see "Try WordPress" in `environments/README.md`.

## Ipsum demo

The demo opens on the Ipsum homepage. The admin bar includes a Get WordPress
link that opens the download page in a new tab. Versions older than WordPress
7.2 use their own default theme and content.

To refresh the [Ipsum](https://github.com/WordPress/ipsum) export and its media, run

    bin/build-demo-content.sh ipsum
    npm run build

The optional second argument selects an Ipsum branch or tag. The script records
the source commit in `assets/demo/ipsum/SOURCE`, removes email and IP addresses from
the export, and packages the attachments in `assets/demo/media/`. Rebuilding
includes the updated media manifest and cache version in the browser script.
