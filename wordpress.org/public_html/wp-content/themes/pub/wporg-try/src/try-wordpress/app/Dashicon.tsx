/**
 * A WordPress Dashicon (https://developer.wordpress.org/resource/dashicons/), the icon
 * font wp-admin uses. The page has to load WordPress's `dashicons` stylesheet for these
 * to show, which wordpress.org only does for signed-in visitors.
 */
export function Dashicon( { name, size }: { name: string; size?: number } ) {
	return (
		<span
			className={ `dashicons dashicons-${ name }` }
			style={
				size ? { width: size, height: size, fontSize: size } : undefined
			}
			aria-hidden="true"
		/>
	);
}
