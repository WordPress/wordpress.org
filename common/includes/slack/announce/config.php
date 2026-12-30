<?php

namespace Dotorg\Slack\Announce;

// Required function: get_whitelist()
// Optional function: get_avatar()

/**
 * Returns a whitelist of users by channel.
 *
 * As Slack has deprecated the usage of user_names, please use WordPress.org user_logins here. Case Sensitive.
 * See https://api.slack.com/changelog/2017-09-the-one-about-usernames
 *
 * The array keys are the channel name (omit #) and the values are an array of users.
 *
 * NOTES:
 *  - Use the linked WordPress.org username, which is case-sensitive. Ask the user to type in `/here` in slack to find out the correct account.
 *  - Private groups do NOT need to be listed here. All members of a private group can use announcements.
 *  - Sub-channels inherit access, if a user is granted announce in #foo, they can also announce in #foo-bar.
 *  - Committers have access to `#core` and all sub-channels. The list comes from the global `$committers` configuration.
 */
function get_whitelist() {
	$wordcamp_central = array(
		'_DorsVenabili', // @rocio on Slack
		'angelasjin',
		'chanthaboune',
		'courtneypk',
		'harishanker',
		'harmonyromo', // @Harmony Romo on Slack
		'Nao',
		'peiraisotta',
		'ryelle',
	);

	return array(
		// Note: For #x-y-release-leads / #x-y-feature, #core announce is inherited automatically.
		'6-4-release-leads' => array(
			'akshayar', // @akshaya on Slack
			'cbringmann', // @Chloé Bringmann on Slack
			'chanthaboune',
			'francina',
			'metalandcoffee',
		),
		'accessibility' => array(
			// #core (inc committers) already included via get_parent_channel().
			'afercia',
			'alexstine',
			'arush',
			'audrasjb',
			'azhiyadev', // @Hauwa Abashiya on Slack
			'elblakeo31', // @Blake (Equalify)
			'joedolson',
			'joesimpsonjr',
			'krupajnanda',
			'nhrrob',
			'nrqsnchz',
			'muddassirnasim',
			'rcreators', // @Rishi Mehta on Slack
			'rianrietveld',
			'ryokuhi',
			'sarahricker',
			'thisisyeasin',
		),
		'bbpress' => array(
			'johnjamesjacoby', // @jjj on Slack
			'netweb',
		),
		'buddypress' => array(
			'boonebgorges', // @boone on Slack
			'DJPaul',
			'johnjamesjacoby', // @jjj on Slack
		),
		'cli' => array(
			'danielbachhuber',
			'schlessera',
		),
		'campusconnect' => array(
			// Inherits from #community-team.
			// Additional Campus Connect mentors:
			'evarlese',     // @erica on Slack
			'webtechpooja', // @Pooja Derashri on Slack
			'anandau14',    // @Anand on Slack
			'devmuhib',     // @Muhibul Haque on Slack
			'mosescursor',  // @Moses Cursor on Slack
		),
		'community-events' => array(
			// Inherits from #community-team.
		),
		'community-team' => array_merge( $wordcamp_central, array(
			'francina',
			'myselfkhayer',
			'nukaga',
			'st810amaze',
			'leogopal',
		) ),
		'content-creators' => array(
			'annezazu',
		),
		'contributor-day' => array(
			'camikaos',
			'cronkled', // @alx on Slack
			'DrewAPicture', // @drew on Slack
			'Kau-Boy',
			'sippis',
		),
		'contributor-mentorship' => $wordcamp_central,
		'core' => array_merge( get_committers(), array(
			'adrianduffell', // @Adrian Duffell on Slack
			'akshayar', // @akshaya on Slack
			'amykamala', // @amy kamala on Slack
			'angelasjin',
			'annezazu',
			'antpb',
			'audrasjb',
			'Benjamin_Zekavica', //@Benjamin Zekavica on Slack
			'Boniu91', // @Piotrek Boniu on Slack
			'cbringmann', // @Chloé Bringmann on Slack
			'chaion07',
			'chanthaboune',
			'colorful-tones',
			'costdev',
			'danieltj',
			'desrosj',
			'estelaris',
			'fabiankaegy',
			'francina',
			'hellofromTonya', // @hellofromtonya on Slack
			'im3dabasia1', // @Eshaan Dabasiya on Slack
			'ironprogrammer',
			'James Roberts', // @jamesroberts on Slack
			'JeffPaul',
			'JoshuaWold',
			'juanmaguitar',
			'justinahinon',
			'karmatosed',
			'krupajnanda', // @Krupa on Slack
			'laurora', // @laura on Slack
			'lukecarbis',
			'mapk',
			'markparnell',
			'marybaum',
			'meaganhanes',
			'meher',
			'metalandcoffee',
			'mikachan',
			'monikarao',
			'mukesh27',
			'nicolefurlan',
			'nhrrob',
			'oglekler',
			'pbiron',
			'priethor',
			'psykro', // @Jonathan on Slack
			'rajinsharwar', // @Rajin Sharwar on Slack
			'sabernhardt',
			'sajjad67', // @saj1ad on Slack
			'SirLouen',
			'sncoker', // @shawntellecoker on Slack
			'stoyangeorgiev', // @Stoyan Georgiev on Slack
			'thelmachido', // @thelmachido-zw on Slack
			'thewebprincess',
			'webcommsat', // @abhanonstopnewsuk on Slack
			'welcher',
			'whitneyyadrich', // @Whitney on Slack
			'wildworks', // @Aki Hamano on Slack
			'zunaid321', // @Zunaid Amin on Slack
		) ),
		'core-ai' => array_merge( get_committers(), array(
			'berislav.grgicak', // @Bero on Slack
			'bpayton', // @Brandon Payton on Slack
			'dkotter', // @Darin Kotter on Slack
			'gziolo',
			'isotropic', // @James LePage on Slack
			'jason_the_adams', // @Jason Adams on Slack
			'jorgefilipecosta',
			'justlevine',
			'karmatosed',
			'laurisaarni', // @Lauri Saarni on Slack
			'migueluy', // @Miguel Lezama on Slack
			'mikeyarce',
			'neel33', // @Neill McShea on Slack
			'nikskyverge', // @Nik McLaughlin on Slack
			'ovidiu-galatan',
			'psykro', // @Jonathan on Slack
			'superdav42',
		) ),
		'core-upgrade-install' => array_merge( get_committers(), array(
			'afragen',
			'audrasjb',
			'costdev',
			'pbiron',
		) ),
		'core-bootstrap' => array_merge( get_committers(), array(
			'schlessera',
		) ),
		'core-comments' => array_merge( get_committers(), array(
			'rachelbaker',
		) ),
		'core-committers' => get_committers(),
		'core-css' => array_merge( get_committers(), array(
			'danfarrow',
			'dryanpress', // @Dave Ryan on Slack
			'isabel_brison', // @tellthemachines on Slack
			'kburgoine',
			'notlaura', // @laras126 on Slack
			'ryelle',
			'wazeter',
		) ),
		'core-customize' => array_merge( get_committers(), array(
			'celloexpressions',
			'JeffPaul',
			'ocean90',
			'valendesigns',
			'voldemortensen',
			'westonruter',
		) ),
		'core-dev-blog' => array(
			'bph',
			'greenshady',
		),
		'core-docs' => array_merge( get_committers(), array(
			'DrewAPicture', // @drew on Slack
			'Kenshino',
			'omarreiss',
			'johnbillion',
			'atimmer',
			'chrisvanpatten',
		) ),
		'core-editor' => array_merge( get_committers(), array(
			'annezazu',
			'azaozz',
			'fabiankaegy',
			'get_dave', // @getdave on Slack
			'gziolo',
			'ellatrix', // @ella on Slack
			'JeffPaul',
			'karmatosed',
			'Mamaduka',
			'mapk',
			'matveb', // @matias on Slack
			'mcsf',
			'ndiego', //@Nick Diego on Slack
			'paaljoachim',
			'talldanwp', // @danr on Slack
			'youknowriad',
		) ),
		'core-fields' => array_merge( get_committers(), array(
			'sc0ttkclark',
		) ),
		'core-https' => array_merge( get_committers(), array(
			'ericlewis', // @eric on Slack
			'tollmanz',
		) ),
		'core-i18n' => array_merge( get_committers(), array(
			'ocean90',
			'SergeyBiryukov', // @sergey on Slack
			'swissspidy',
		) ),
		'core-js' => array_merge( get_committers(), array(
			'adamsilverstein',
			'aduth',
			'nerrad',
			'psykro', // @Jonathan on Slack
			'rmccue',
		) ),
		'core-media' => array_merge( get_committers(), array(
			'antpb',
			'desrosj',
			'joemcgill',
			'karmatosed',
			'kirasong',
			'ocean90',
		) ),
		'core-multisite' => array_merge( get_committers(), array(
			'flixos90',
			'jeremyfelt',
			'spacedmonkey',
		) ),
		'core-passwords' => array_merge( get_committers(), array(
			'georgestephanis',
			'masteradhoc',
			'valendesigns',
		) ),
		'core-php' => array_merge( get_committers(), array(
			'afragen',
			'flixos90',
			'hellofromTonya', // @hellofromtonya on Slack
			'schlessera',
			'spacedmonkey',
		) ),
		'core-privacy' => array_merge( get_committers(), array(
			'allendav',
			'azaozz',
			'carike',
			'casiepa', // @Pascal on Slack
			'dejliglama',
			'desrosj',
			'garrett-eclipse',
			'idea15', // @Heather Burns on Slack
			'lakenh',
			'paaljoachim',
			'xkon',
		) ),
		'core-restapi' => array_merge( get_committers(), array(
			'danielbachhuber',
			'desrosj',
			'flixos90',
			'joehoyle',
			'kadamwhite',
			'krogsgard',
			'rachelbaker',
			'rmccue',
			'spacedmonkey', // @Jonny Harris on Slack
			'TimothyBlynJacobs', // @timothybjacobs on Slack
		) ),
		'core-site-health' => array_merge( get_committers(), array(
			'afragen',
			'Clorith',
			'miss_jwo',
			'spacedmonkey', // @Jonny Harris on Slack
		) ),
		'core-sitemaps' => array_merge( get_committers(), array(
			'tweetythierry', // @Thierry Muller on Slack
		) ),
		'core-test' => array_merge( get_committers(), array(
			'Ankit K Gupta', // @Ankit K Gupta on Slack
			'Boniu91', // @Piotrek Boniu on Slack
			'francina',
			'hellofromTonya', // @hellofromtonya on Slack
			'huzaifaalmesbah', // @Huzaifa Al Mesbah on Slack
			'ironprogrammer',
			'juanmaguitar', // @JuanMa on Slack
			'justinahinon',
			'krupajnanda',
			'mobarak',
			'monikarao',
			'mosescursor', // @Moses Cursor on Slack
			'nikunj8866',
			'oglekler',
			'ozgursar',
			'psykro', // @Jonathan on Slack
			'r1k0',
			'ryan', // @boren on Slack
			'SirLouen',
			'webtechpooja', // @Pooja Derashri on Slack
		) ),
		'core-themes' => array_merge( get_committers(), array(
			'anlino', // @andersnoren on Slack
			'davidakennedy',
			'iamtakashi',
			'ianbelanger',
			'jffng',
			'karmatosed',
			'kjellr',
			'laurelfulford',
			'luminuu', // @jessica on Slack
			'melchoyce',
			'onemaggie',
			'poena',
		) ),
		'deib-working-group' => array(
			'CoachBirgit',
		),
		'design' => array(
			// #core (inc committers) already included via get_parent_channel().
			'chaion07',
			'critterverse',
			'estelaris',
			'hedgefield',
			'Joen',
			'karmatosed',
			'melchoyce',
			'paaljoachim',
			'sarahricker',
			'shaunandrews',
		),
		'design-dashicons' => array(
			'EmpireOfLight',
		),
		'docs' => array(
			'atachibana',
			'chrisvanpatten',
			'Clorith',
			'DrewAPicture', // @drew on Slack
			'estelaris',
			'hlashbrooke',
			'Kenshino',
			'lizkaraffa',
			'milana_cap', // @zzap on Slack
		),
		// For all #feature-* channels: #core (inc committers) already included via get_parent_channel().
		'feature-notifications' => array(
			'hrmervin',
			'johnbillion',
			'justinahinon',
			'loganfive', // @Garrett Hunter on Slack
			'psykro', // @Jonathan on Slack
			'raaaahman', // @Sylvain Schellenberger on slack
			'schlessera',
			'sephsekla', // @Joe Bailey-Roberts on Slack
			'bacoords',
		),
		'feature-shinyupdates' => array(
			'obenland',
			'adamsilverstein',
			'michaelarestad',
			'swissspidy',
		),
		'forums' => array(
			'Clorith',
			'Ipstenu',
			'jdembowski', // @jan_dembowski on Slack
			'macmanx',
			'mariaojob', // @Mary Job on Slack
			'sterndata',
		),
		'gatherpress' => array(
			'mauteri',
			'patricia70', // @patriciabt on Slack
		),
		'glotpress' => array(
			'Amieiro',
			'ocean90',
		),
		'hosting' => array(
			'andrew.taylor', // @ataylorme on Slack
			'chaion07',
			'Crixu',
			'grafruessel',
			'kirasong',
			'jadonn',
			'JavierCasares',
			'jazzs3quence',
			'jessibelle',
			'amykamala', // @amy kamala on Slack
			'brechtryckaert',
			'brettface',
			'zunaid321', // @Zunaid Amin on Slack
		),
		'marketing' => array(
			'bernard0omnisend', // Bernard Meyer on Slack
			'eidolonnight',
			'lmurillom',
			'nalininonstopnewsuk', // @Nalini on Slack
			'ngreennc', // @Nyasha G on Slack
			'ninianepress', // @jenni on Slack
			'robinwpdeveloper',
			'santanainniss',
			'SeReedMedia',
		),
		'media-corps' => array(
			'eidolonnight',
		),
		'meta' => array(
			'coreymckrill',
			'courane01', // @Courtney on Slack
			'dd32',
			'obenland',
			'SeReedMedia',
			'SergeyBiryukov', // @sergey on Slack
			'tellyworth',
		),
		'meta-devhub' => array(
			'coffee2code',
			'DrewAPicture', // @drew on Slack
		),
		'meta-helphub' => array(
			'atachibana',
			'Kenshino',
			'milana_cap', // @zzap on Slack
		),
		'meta-i18n' => array(
			'ocean90',
		),
		'meta-learn' => array(
			'coreymckrill',
			'courane01', // @Courtney on Slack
			'devmuhib', // @Muhibul Haque on Slack
			'digitalchild', // @Jamie Madden on Slack
			'psykro', // @Jonathan on Slack
			'tellyworth',
		),
		'meta-wordcamp' => $wordcamp_central,
		'openverse' => array(
			'aetherunbound', // @Madison Swain-Bowden on Slack
			'dhruvkb',
			'fcoveram', // @Francisco on Slack
			'krysal',
			'olgabulat', // @Olga Bulat on Slack
			'ronnybadilla', // @ronny on Slack
			'sarayourfriend',
			'stacimc',
			'zackkrida',
		),
		'outreach' => array(
			'annezazu',
			'bph',
			'colorful tones', // @colorful-tones on Slack
			'greenshady',
			'ndiego', // @Nick Diego on Slack
		),
		'core-performance' => array(
			// #core (inc committers) already included via get_parent_channel().
			'b1ink0',
			'clarkeemily', // @Emily Clarke on Slack
			'joegrainger', // @Joe Grainger on Slack
			'mukesh27',
			'mxbclang', // @Bethany Chobanian Lang (they/them) on Slack
			'shyamgadde',
		),
		'photos' => array(
			'topher1kenobe',
			'katiejrichards',
			'marcusskyverge',
		),
		'playground' => array(
			'akirk',
			'bph',
			'berislav.grgicak',
			'bpayton',
			'fellyph',
			'zieladam',
		),
		'polyglots' => array(
			'Amieiro',
			'casiepa', // @Pascal on Slack
			'chaion07',
			'CoachBirgit',
			'deconf',
			'felipeelia',
			'jainnidhi', // @nidhijain on Slack
			'kharisblank', // @kharisulistiyo on Slack
			'luisrull',
			'mayukojpn', // @mayo on Slack
			'ocean90',
			'petya',
			'SergeyBiryukov', // @sergey on Slack
			'spiraltee', // @Tosin on Slack
			'tobifjellner',
			'tokyobiyori',
			'vladytimy', // @vladt on slack
		),
		'polyglots-events' => array(
			'casiepa', // @Pascal on Slack
			'chaion07',
			'CoachBirgit',
			'deconf',
			'felipeelia',
			'jainnidhi', // @nidhijain on Slack
			'kharisblank', // @kharisulistiyo on Slack
			'luisrull',
			'ocean90',
			'petya',
			'SergeyBiryukov', // @sergey on Slack
			'spiraltee', // @Tosin on Slack
			'tobifjellner',
			'tokyobiyori',
		),
		'polyglots-multilingual-community' => array(
			'courane01', // @Courtney on Slack
			'estelaris',
		),
		'sustainability' => array(
			'littlebigthing', // @Csaba on Slack
			'nahuai', // @Nahuai Badiola on Slack
			'noradriana', // @Nora Ferreirós on Slack
			'yellowlime', // @Thijs Buijs on Slack
		),
		'themes' => array(
			'acalfieri',
			'acosmin',
			'aristath',
			'cais',
			'chipbennett',
			'emiluzelac',
			'grapplerulrich',
			'greenshady',
			'jcastaneda',
			'kafleg',
			'karmatosed',
			'kjellr',
			'poena',
			'williampatton',
		),
		'tide' => array(
			// #core (inc committers) already included via get_parent_channel().
			'JeffPaul',
			'lukecarbis',
			'valendesigns',
		),
		'training' => array_merge( $wordcamp_central, array(
			'afshanadiya',
			'aion11',
			'amitpatelmd',
			'annezazu',
			'arasae', // @Sarah (She/Her) on Slack
			'azhiyadev', // @Hauwa Abashiya on Slack
			'chanthaboune',
			'chetan200891',
			'chrisbadgett',
			'ChrisMKindred',
			'colorful tones', // @colorful-tones on Slack
			'courane01', // @Courtney on Slack
			'courtneypk',
			'devmuhib', // @Muhibul Haque on Slack
			'digitalchild',
			'eboxnet',
			'fikekomala',
			'hardeepasrani',
			'jessecowens', // @Jesse Owens on Slack
			'juliekuehl',
			'kaitohm',
			'lada7042',
			'meaganhanes',
			'mrfoxtalbot',
			'ndiego',
			'onealtr', // @oneal on Slack
			'pbrocks',
			'piyopiyofox',
			'psykro', // @Jonathan on Slack
			'richtabor',
			'rjekic',
			'sumitsingh',
			'trynet',
			'webtechpooja', // @Pooja Derashri on Slack
			'west7',
			'wpscholar',
		) ),
		// NOTE: Private Groups need not be listed here. All members of Private Groups have access to /announce & /here
		'wcasia' => array(
			'Nao',
			'SamSuresh',
		),
		'wceu' => array(
			'casiepa', // @Pascal on Slack
		),
		'wcus' => array(
			'cronkled', // @alx on Slack
			'camikaos',
			'vc27', // @randy_hicks on Slack
			'andrealeebishop', // @bishop on Slack
			'DustinMeza',
		),
		'website-redesign' => array(
			'ndiego', // @Nick Diego on Slack
		),
		'wpcredits' => array_merge( $wordcamp_central, array(
			'celigaroe',
		) ),
		'wptv' => array(
			'casiepa', // @Pascal on Slack
			'JerrySarcastic',
			'mgelves', // @maugelves on Slack
			'nilovelez',
			'nishasingh',
			'rahuldsarker',
			'RoseAppleMedia',
			'sbddesign',
		),
		'wp-ahmedabad' => array(
			'chetan200891', // @Chetan Prajapati  on Slack
		),
	);
}

/**
 * Fetch a list of the WordPress core committers.
 *
 * This is defined on WordPress.org in a global variable called `$committers`.
 * It's defined as part of the configuration bootstrap.
 */
function get_committers() {
	global $committers;

	if ( empty( $committers ) ) {
		return array();
	}

	return array_keys( $committers );
}
