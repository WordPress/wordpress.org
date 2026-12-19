/**
 * wordpress.org's Get WordPress page: the one in the visitor's language when this
 * page is on a site like de.wordpress.org.
 */
export const WP_GET_URL = window.location.hostname.endsWith( '.wordpress.org' )
	? `https://${ window.location.hostname }/download/`
	: 'https://wordpress.org/download/';
