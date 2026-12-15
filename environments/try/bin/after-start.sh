#!/bin/bash
#
# Runs after wp-env start. Activates the theme, sets up permalinks, and creates
# the page the demo's previews open on.
#

set -euo pipefail

CONFIG="--config try/.wp-env.json"
WP="npx wp-env $CONFIG run cli --"

echo "Activating theme..."
$WP wp theme activate wporg-try

$WP wp option update blogname "Try WordPress"

# Reapplied on every start because wp-env resets the structure whenever it
# reconfigures WordPress.
echo "Setting up permalinks..."
$WP wp rewrite structure '/%postname%/' --hard

# The theme's page-preview.html template is used by the page with this slug.
if [ -z "$($WP wp post list --post_type=page --name=preview --field=ID)" ]; then
	echo "Creating the preview page..."
	$WP wp post create --post_type=page --post_status=publish --post_title="Preview" --post_name=preview
fi

echo "Try WordPress environment ready!"
