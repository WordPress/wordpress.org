import type {
	Blueprint,
	StepDefinition,
	SupportedPHPVersion,
} from '@wp-playground/client';
import { __, sprintf } from '@wordpress/i18n';
import type { TryConfig } from './config';
import { previewTabsStep } from './preview-tabs';

/**
 * A site the visitor can land in. Its theme and demo content are served from
 * the theme's assets/demo/<theme>/, each with a SOURCE file saying where it came from.
 * Our page downloads `url` resources itself, so same-origin files need no CORS setup.
 */
export type TryBlueprint = {
	/** Names the site in `?site=`. */
	id: string;
	/** The theme's name, and what kind of site this is: the theme's purpose, or one of its designs. */
	theme: string;
	design: string;
	/** One line for the site switcher. */
	description: string;
	/** What the site is running, to finish the welcome's "This is a WordPress playground running …". */
	running: string;
	/** The switcher's picture of the site, a path in assets/. */
	preview: string;
	/**
	 * The oldest WordPress release its theme supports ("7.1"). Visitors asking for an
	 * older version (`?wp=`) get plain WordPress instead: its default theme and content.
	 */
	requiresWp: string;
	/** Steps that build this site, run between the shared setup and cleanup. `origin` is where assets/'s files are served from. */
	steps: ( origin: string ) => StepDefinition[];
};

/**
 * The Ipsum theme (https://github.com/WordPress/ipsum) with its demo content.
 * The content's media is hosted on ipsum.mystagingwebsite.com, which WordPress
 * fetches during the import (that host allows cross-origin requests).
 */
const ipsum: TryBlueprint = {
	id: 'ipsum',
	theme: 'Ipsum',
	design: __( 'Blog', 'wporg' ),
	description: __(
		'The new default theme: a blank canvas for a blog.',
		'wporg'
	),
	/* translators: Finishes "This is a temporary WordPress site running …". */
	running: __( 'Ipsum, the new default theme', 'wporg' ),
	preview: '/demo/ipsum/preview.jpg',
	// Ipsum's "Requires at least".
	requiresWp: '7.2',
	steps: ( origin ) => [
		{
			step: 'setSiteOptions',
			// The logo is an image in the demo content, set by its ID there, as in Ipsum's own blueprint.
			options: {
				blogname: 'Ipsum',
				blogdescription: 'Until real words arrive',
				site_logo: 78,
			},
		},
		{
			step: 'installTheme',
			themeData: {
				resource: 'url',
				url: `${ origin }/demo/ipsum/ipsum.zip`,
			},
			options: { activate: true },
		},
		{
			step: 'importWxr',
			file: {
				resource: 'url',
				url: `${ origin }/demo/ipsum/content.xml`,
			},
		},
	],
};

/**
 * One of the Mētis theme's own demo sites (https://metis-<starter>.mystagingwebsite.com/):
 * a whole site built with the theme, imported from that site's export (its
 * content.xml). The export carries its pages, posts and menu, and the
 * templates, template parts and styles customized in its Site Editor, so the site
 * here is the one there, except that its Jetpack forms are drawn with core blocks and do
 * nothing (the demo doesn't run Jetpack). Its images stay on that site, which WordPress fetches them from during the
 * import (the host allows cross-origin requests); the import also points the export's
 * links at the new site.
 */
function metisSite(
	starter: string,
	site: {
		name: string;
		tagline: string;
		description: string;
		/** The ID, in the export, of the image that's the site's logo and icon. Exports leave settings out. */
		logo: number;
	}
): TryBlueprint {
	return {
		...metisCard( starter, site.description ),
		steps: ( origin ) => [
			{
				step: 'setSiteOptions',
				options: {
					blogname: site.name,
					blogdescription: site.tagline,
					site_logo: site.logo,
					site_icon: site.logo,
				},
			},
			{
				step: 'installTheme',
				themeData: {
					resource: 'url',
					url: `${ origin }/demo/metis/metis.zip`,
				},
				options: { activate: true },
			},
			{
				step: 'importWxr',
				file: {
					resource: 'url',
					url: `${ origin }/demo/metis/${ starter }/content.xml`,
				},
				// The site's writers come along as users, so their posts keep their bylines.
				authorsMode: 'create',
				importUsers: true,
			},
			{
				step: 'runPHP',
				// The import creates them from their logins alone ("iris-calder", a subscriber).
				// The site's own account ("metis-writer") writes under the site's name.
				code: `<?php
require '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
$admin = get_user_by('login', 'admin')->ID;
foreach (get_users(['login__not_in' => ['admin']]) as $user) {
  // An account with no posts to its name isn't a writer; its pages and templates go to the visitor's.
  if (!count_user_posts($user->ID)) {
    wp_delete_user($user->ID, $admin);
    continue;
  }
  $name = $user->user_login === ${ phpString( `metis-${ starter }` ) } ? get_bloginfo('name') : ucwords(str_replace('-', ' ', $user->user_login));
  wp_update_user(['ID' => $user->ID, 'display_name' => $name, 'nickname' => $name, 'role' => 'author']);
}`,
			},
		],
	};
}

/** The Mētis theme's starter sites, by the name the theme's files use. */
const metisDesigns: Record< string, string > = {
	business: __( 'Business', 'wporg' ),
	news: __( 'News', 'wporg' ),
	magazine: __( 'Magazine', 'wporg' ),
	portfolio: __( 'Portfolio', 'wporg' ),
	writer: __( 'Writer', 'wporg' ),
	personal: __( 'Personal', 'wporg' ),
};

/**
 * What the site switcher and the welcome say about a Mētis site.
 */
function metisCard( starter: string, description: string ) {
	const design = metisDesigns[ starter ];
	return {
		id: `metis-${ starter }`,
		theme: 'Mētis',
		design,
		description,
		running: sprintf(
			/* translators: %s: A starter site, like "Business". Finishes "This is a temporary WordPress site running …". */
			__( 'the %s starter site of the Mētis theme', 'wporg' ),
			design
		),
		preview: `/demo/metis/preview-${ starter }.jpg`,
		// Mētis's "Requires at least".
		requiresWp: '7.1',
	};
}

/**
 * A page of a Mētis site, in the order its menu lists them. One of:
 * a page built by stacking the theme's section patterns ("about-a" is `metis/about-a`;
 * its form patterns need Jetpack, which these sites don't have),
 * the page that lists the site's posts, or a link to one of the demo posts' categories.
 */
type MetisPage =
	| { title: string; patterns: string[] }
	| { title: string; posts: true }
	| { title: string; category: string };

/**
 * A starter site of the Mētis theme (https://github.com/WordPress/metis) that has no
 * demo site of its own to import (see \`metisSite\`), so it's put together here from
 * the theme's page templates, which each design a whole site. These share the theme and its
 * demo posts, whose images WordPress fetches from metisdemo.mystagingwebsite.com
 * during the import; `starter` names the template that becomes the front page.
 * Each site has its own `pages`, and a menu of them, so it reads as one site
 * rather than a tour of the theme's designs. The theme's other templates (pages,
 * posts, archives) all share one header, footer and color, whatever the starter,
 * so each site also gives them its starter's.
 */
function metis(
	starter: string,
	site: {
		name: string;
		tagline: string;
		description: string;
		/** The palette color at the top of the starter's front page ("theme-11"), for the other pages to share. */
		color: string;
		pages: MetisPage[];
	}
): TryBlueprint {
	return {
		...metisCard( starter, site.description ),
		steps: ( origin ) => [
			{
				step: 'setSiteOptions',
				options: { blogname: site.name, blogdescription: site.tagline },
			},
			{
				step: 'installTheme',
				themeData: {
					resource: 'url',
					url: `${ origin }/demo/metis/metis.zip`,
				},
				options: { activate: true },
			},
			{
				step: 'importWxr',
				file: {
					resource: 'url',
					url: `${ origin }/demo/metis/content.xml`,
				},
			},
			{
				step: 'runPHP',
				code: `<?php
require '/wordpress/wp-load.php';
$starter = ${ phpString( starter ) };
$color = ${ phpString( site.color ) };
$pages = json_decode(${ phpString( JSON.stringify( site.pages ) ) }, true);

// The theme's own front page introduces Mētis itself. Replace it with the starter
// site, the way a visitor would in the Site Editor: as a customized Front Page template.
$template = wp_insert_post([
  'post_type' => 'wp_template',
  'post_status' => 'publish',
  'post_name' => 'front-page',
  'post_title' => 'Front Page',
  'post_content' => '<!-- wp:pattern {"slug":"metis/' . $starter . '"} /-->',
]);
wp_set_object_terms($template, 'metis', 'wp_theme');

// A static front page, so the site can have a page for its posts too.
$home = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Home']);
update_option('show_on_front', 'page');
update_option('page_on_front', $home);

// The site's pages, and a menu linking to each. The theme's headers show the first menu there is.
$links = [];
foreach ($pages as $page) {
  if (isset($page['category'])) {
    $term = get_category_by_slug($page['category']);
    if (!$term) continue;
    $link = ['label' => $page['title'], 'type' => 'category', 'id' => $term->term_id, 'url' => get_category_link($term), 'kind' => 'taxonomy'];
  } else {
    $content = '';
    foreach ($page['patterns'] ?? [] as $pattern) {
      $content .= '<!-- wp:pattern {"slug":"metis/' . $pattern . '"} /-->' . "\\n\\n";
    }
    $id = wp_insert_post([
      'post_type' => 'page',
      'post_status' => 'publish',
      'post_title' => $page['title'],
      'post_content' => $content,
      // The patterns bring their own headings.
      'meta_input' => $content ? ['_wp_page_template' => 'page-no-title'] : [],
    ]);
    if (!empty($page['posts'])) update_option('page_for_posts', $id);
    $link = ['label' => $page['title'], 'type' => 'page', 'id' => $id, 'url' => get_permalink($id), 'kind' => 'post-type'];
  }
  $links[] = '<!-- wp:navigation-link ' . wp_json_encode($link, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' /-->';
}
$menu = wp_insert_post([
  'post_type' => 'wp_navigation',
  'post_status' => 'publish',
  'post_title' => 'Navigation',
  'post_content' => wp_slash(implode("\\n\\n", $links)),
]);

// Some of the theme's headers and footers, and the menu its Menu button opens, list
// placeholder links instead (About, Patterns, Templates, Variations). Show the site's
// menu there too, by customizing those template parts. A part whose markup no longer
// matches is left as the theme has it.
$patterns = WP_Block_Patterns_Registry::get_instance();
foreach (['header-c', 'navigation-overlay', 'footer-a', 'footer-b', 'footer-c', 'footer-d', 'footer-e'] as $slug) {
  $part = get_block_template('metis//' . $slug, 'wp_template_part');
  if (!$part || !$patterns->is_registered('metis/' . $slug)) continue;
  $theirs = $patterns->get_registered('metis/' . $slug)['content'];
  $ours = preg_replace_callback(
    '/<!-- wp:navigation (\\{.*?\\}) -->(.*?)<!-- \\/wp:navigation -->/s',
    function ($navigation) use ($menu) {
      $attributes = json_decode($navigation[1], true);
      if (!is_array($attributes) || strpos($navigation[2], 'Patterns') === false) return $navigation[0];
      return '<!-- wp:navigation ' . serialize_block_attributes($attributes + ['ref' => $menu]) . ' /-->';
    },
    $theirs
  );
  if ($slug === 'navigation-overlay') {
    // It also introduces the theme's own studio, with a button that leads nowhere.
    $ours = str_replace('Landmark is a studio that holds many things at once.', esc_html(get_bloginfo('description')), $ours);
    $ours = preg_replace('/<!-- wp:buttons .*?<!-- \\/wp:buttons -->/s', '', $ours);
  }
  if (!$ours || $ours === $theirs) continue;
  $id = wp_insert_post([
    'post_type' => 'wp_template_part',
    'post_status' => 'publish',
    'post_name' => $slug,
    'post_title' => $part->title,
    'post_content' => wp_slash($ours),
  ]);
  wp_set_object_terms($id, 'metis', 'wp_theme');
  wp_set_object_terms($id, $part->area, 'wp_template_part_area');
}

// The theme's other templates all use one header and footer. Give them the starter's,
// so the site's pages, posts and archives match its front page.
$design = $patterns->get_registered('metis/' . $starter)['content'];
$header = preg_match('/"slug":"(header-[a-z])"/', $design, $found) ? $found[1] : 'header-a';
$footer = preg_match('/"slug":"(footer-[a-z])"/', $design, $found) ? $found[1] : 'footer-c';
foreach (['page', 'page-no-title', 'single', 'single-no-image', 'single-with-sidebar', 'index', 'archive', 'search', '404'] as $slug) {
  $theirs = get_block_template('metis//' . $slug);
  if (!$theirs || !$patterns->is_registered('metis/' . $slug)) continue;
  $content = str_replace(
    ['"slug":"header-a"', '"slug":"footer-c"'],
    ['"slug":"' . $header . '"', '"slug":"' . $footer . '"'],
    $patterns->get_registered('metis/' . $slug)['content']
  );
  $id = wp_insert_post([
    'post_type' => 'wp_template',
    'post_status' => 'publish',
    'post_name' => $slug,
    'post_title' => $theirs->title,
    'post_content' => wp_slash($content),
  ]);
  wp_set_object_terms($id, 'metis', 'wp_theme');
}

// Those templates fade from yellow at the top. Fade from the starter's color instead,
// with the site's Additional CSS (Styles, in the Site Editor).
wp_set_current_user(get_user_by('login', 'admin')->ID);
wp_update_post([
  'ID' => WP_Theme_JSON_Resolver::get_user_global_styles_post_id(),
  'post_content' => wp_slash(wp_json_encode([
    'version' => WP_Theme_JSON::LATEST_SCHEMA,
    'isGlobalStylesUserThemeJSON' => true,
    'styles' => ['css' => 'body .wp-block-group.is-style-gradient-flow { --metis-gradient-top: var(--wp--preset--color--' . $color . '); }'],
  ])),
]);
wp_set_current_user(0);`,
			},
		],
	};
}

/**
 * A PHP nowdoc string literal, so the value needs no escaping.
 */
function phpString( value: string ) {
	return `<<<'TRYWP'\n${ value }\nTRYWP`;
}

/** Every site the visitor can land in. The first is the default. */
export const tryBlueprints: TryBlueprint[] = [
	ipsum,
	metis( 'business', {
		name: 'Landmark',
		tagline: 'A studio for brands in motion',
		description: __(
			"A studio's site: services, clients, team and pricing.",
			'wporg'
		),
		color: 'theme-11',
		pages: [
			{ title: 'Work', patterns: [ 'work-a' ] },
			{ title: 'About', patterns: [ 'infos-a', 'team-a', 'clients-a' ] },
			{ title: 'Journal', posts: true },
			{ title: 'Contact', patterns: [ 'contact-a' ] },
		],
	} ),
	metisSite( 'news', {
		name: 'Parallel',
		tagline: 'A demo site built with Mētis theme.',
		description: __(
			"A newspaper's front page, led by a featured story.",
			'wporg'
		),
		logo: 222,
	} ),
	metisSite( 'magazine', {
		name: 'The Alm',
		tagline: 'A demo site built with Mētis theme.',
		description: __(
			'A magazine: the current issue, its makers and the archive.',
			'wporg'
		),
		logo: 155,
	} ),
	metis( 'portfolio', {
		name: 'Cora Vale',
		tagline: 'Selected work',
		description: __(
			"A designer's portfolio, with awards and a playlist.",
			'wporg'
		),
		color: 'theme-10',
		pages: [
			{ title: 'Work', patterns: [ 'work-a' ] },
			{ title: 'About', patterns: [ 'about-b', 'career-a' ] },
			{ title: 'Notes', posts: true },
			{ title: 'Contact', patterns: [ 'contact-b' ] },
		],
	} ),
	metisSite( 'writer', {
		name: 'Iris Calder',
		tagline: 'A demo site built with Mētis.',
		description: __(
			"An author's home: a new book, its reviews and writings.",
			'wporg'
		),
		logo: 173,
	} ),
	metisSite( 'personal', {
		name: 'Ada Fenn',
		tagline: 'A demo site built with Mētis theme.',
		description: __(
			'A personal site with selected builds and the latest posts.',
			'wporg'
		),
		logo: 237,
	} ),
];

export const DEFAULT_BLUEPRINT_ID = tryBlueprints[ 0 ].id;

/**
 * The site asked for with `?site=` ("metis-news"), or the default.
 */
export function getRequestedBlueprintId( search: string ): string {
	const id = new URLSearchParams( search )
		.get( 'site' )
		?.trim()
		.toLowerCase();
	return (
		tryBlueprints.find( ( b ) => b.id === id )?.id ?? DEFAULT_BLUEPRINT_ID
	);
}

/**
 * Remove WordPress's default content (Hello world, Sample Page, the draft Privacy
 * Policy). Runs before the blueprint's steps, so content they import under the same
 * slugs is kept.
 */
const removeDefaultContentStep: StepDefinition = {
	step: 'runPHP',
	code: `<?php
require '/wordpress/wp-load.php';
foreach ([['hello-world', 'post'], ['sample-page', 'page'], ['privacy-policy', 'page']] as [$slug, $type]) {
  $post = get_page_by_path($slug, OBJECT, $type);
  if ($post) wp_delete_post($post->ID, true);
}
update_option('wp_page_for_privacy_policy', 0);`,
};

/**
 * Show the visitor's account as "Administrator" ("Howdy, Administrator", post bylines).
 * Its login stays `admin`, which Playground's auto-login signs in with.
 */
const nameAccountStep: StepDefinition = {
	step: 'runPHP',
	code: `<?php
require '/wordpress/wp-load.php';
$user = get_user_by('login', 'admin');
if ($user) wp_update_user(['ID' => $user->ID, 'display_name' => 'Administrator', 'nickname' => 'Administrator']);`,
};

/**
 * Gives that account a Wapuu, WordPress's mascot, as its picture: in the admin bar, on
 * its profile, and beside its posts and comments. WordPress would otherwise ask Gravatar,
 * which has nothing for Playground's made-up address. The picture is assets/avatar/wapuu.png,
 * the original Wapuu by Kazuko Kaneuchi (GPL-2.0-or-later, github.com/jawordpressorg/wapuu).
 * It's copied into WordPress, which then serves it itself: a site can't always load a
 * picture from this page's address (a browser won't let it reach a local dev server).
 */
function wapuuAvatarSteps( origin: string ): StepDefinition[] {
	return [
		{
			step: 'writeFile',
			path: '/wordpress/wp-content/mu-plugins/trywp-wapuu-avatar.png',
			data: { resource: 'url', url: `${ origin }/avatar/wapuu.png` },
		},
		{
			step: 'writeFile',
			path: '/wordpress/wp-content/mu-plugins/trywp-wapuu-avatar.php',
			data: `<?php
// Added by Try WordPress: a Wapuu as the Administrator account's picture.
add_filter('pre_get_avatar_data', function ($args, $id_or_email) {
  $user = false;
  if (is_numeric($id_or_email)) $user = get_user_by('id', (int) $id_or_email);
  elseif ($id_or_email instanceof WP_User) $user = $id_or_email;
  elseif ($id_or_email instanceof WP_Post) $user = get_user_by('id', (int) $id_or_email->post_author);
  elseif ($id_or_email instanceof WP_Comment) $user = $id_or_email->user_id ? get_user_by('id', (int) $id_or_email->user_id) : get_user_by('email', $id_or_email->comment_author_email);
  elseif (is_string($id_or_email)) $user = get_user_by('email', $id_or_email);
  if ($user && $user->user_login === 'admin') {
    $args['url'] = WPMU_PLUGIN_URL . '/trywp-wapuu-avatar.png';
    $args['found_avatar'] = true;
  }
  return $args;
}, 10, 2);
`,
		},
	];
}

/** Empty the trash after the blueprint's steps, since demo content can import trashed posts. */
const emptyTrashStep: StepDefinition = {
	step: 'runPHP',
	code: `<?php
require '/wordpress/wp-load.php';
$trashed = get_posts(['post_type' => get_post_types(), 'post_status' => 'trash', 'numberposts' => -1, 'fields' => 'ids']);
foreach ($trashed as $id) wp_delete_post($id, true);`,
};

/** The WordPress and PHP versions a site runs. */
export type TryVersions = { wp: string; php: SupportedPHPVersion };

/**
 * WordPress is the 7.2 beta for now, since Ipsum needs 7.2 and won't install on 7.1.
 * Once 7.2 is released, set this back to "latest".
 */
export const DEFAULT_VERSIONS: TryVersions = { wp: 'beta', php: '8.3' };

/** Playground's PHP versions (checked against its SupportedPHPVersion type). */
const PHP_VERSIONS: readonly SupportedPHPVersion[] = [
	'8.5',
	'8.4',
	'8.3',
	'8.2',
	'8.1',
	'8.0',
	'7.4',
];

/**
 * The versions to run, from the page's query, as on playground.wordpress.net:
 * `?wp=` takes a release ("6.8"), "beta", or "nightly"; `?php=` a PHP version ("8.2").
 * Anything else falls back to the defaults.
 */
export function getRequestedVersions( search: string ): TryVersions {
	const params = new URLSearchParams( search );
	const wp = params.get( 'wp' )?.trim().toLowerCase();
	const php = PHP_VERSIONS.find( ( v ) => v === params.get( 'php' )?.trim() );
	return {
		wp:
			wp && /^(latest|beta|trunk|nightly|\d+\.\d+)$/.test( wp )
				? wp
				: DEFAULT_VERSIONS.wp,
		php: php ?? DEFAULT_VERSIONS.php,
	};
}

/**
 * Whether a requested WordPress version is a release older than `min`; latest, beta, and nightly never are.
 */
function isOlderThan( wp: string, min: string ) {
	if ( ! /^\d+\.\d+$/.test( wp ) ) {
		return false;
	}
	const [ major, minor ] = wp.split( '.' ).map( Number );
	const [ minMajor, minMinor ] = min.split( '.' ).map( Number );
	return major < minMajor || ( major === minMajor && minor < minMinor );
}

/**
 * The blueprint with this id.
 */
export function getBlueprint( id: string ): TryBlueprint {
	const blueprint = tryBlueprints.find( ( b ) => b.id === id );
	if ( ! blueprint ) {
		throw new Error( `Unknown blueprint "${ id }"` );
	}
	return blueprint;
}

/**
 * Whether the visitor gets plain WordPress: they asked for a release older than the blueprint's theme supports.
 */
export function isPlainWordPress( id: string, versions: TryVersions ): boolean {
	return isOlderThan( versions.wp, getBlueprint( id ).requiresWp );
}

/**
 * The full Playground blueprint for one of `tryBlueprints`: shared setup (removing
 * default content, naming the account), the blueprint's own steps, then emptying the
 * trash, giving the account its picture, and installing the plugin that keeps new tabs on
 * this site (see preview-tabs.ts).
 * For a WordPress version older than the blueprint supports, it's plain WordPress with
 * just the account's name and picture and the new-tab plugin.
 *
 * Reference: https://wordpress.github.io/wordpress-playground/blueprints
 */
export function getTryBlueprint(
	id: string,
	config: TryConfig,
	versions = DEFAULT_VERSIONS
): Blueprint {
	const origin = config.assetsUrl;
	const blueprint = getBlueprint( id );
	const plain = isPlainWordPress( id, versions );
	return {
		landingPage: '/',
		preferredVersions: versions,
		features: { networking: true },
		login: true,
		steps: plain
			? [
					nameAccountStep,
					...wapuuAvatarSteps( origin ),
					previewTabsStep( config.previewUrl ),
				]
			: [
					removeDefaultContentStep,
					nameAccountStep,
					...blueprint.steps( origin ),
					emptyTrashStep,
					...wapuuAvatarSteps( origin ),
					previewTabsStep( config.previewUrl ),
				],
	};
}

export const PLAYGROUND_REMOTE_URL =
	'https://playground.wordpress.net/remote.html';
