/** Bootstrap WordPress before running a packaged setup script in Playground. */
export function runInWordPress( script: string ) {
	return `<?php require '/wordpress/wp-load.php'; ?>${ script }`;
}
