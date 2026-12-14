#!/usr/bin/env bash
#
# Packages a blueprint's theme and demo content into assets/demo/<blueprint>/,
# where its Try WordPress blueprint (src/try-wordpress/app/blueprint.ts) loads them from.
# Serving them from our own origin keeps boot fast and avoids third-party proxies.
# The content's images go into assets/demo/media/ (bin/localize-demo-media.py).
#
# Usage: bin/build-demo-content.sh [blueprint] [git-ref]   (defaults: ipsum, trunk)
#
# To add a blueprint, give it a case below: the theme's git repo, its slug (the
# theme's folder name), and the path of its WXR demo content inside the repo, or the
# script that builds the content when the repo has none. A theme that comes with
# WordPress sets BUNDLED, and gets no zip.
#
# Also saves preview.jpg, the picture the site switcher shows: the theme's screenshot
# by default, or PREVIEWS, a list of "name=url" pictures saved as preview-<name>.jpg.

set -euo pipefail

BLUEPRINT="${1:-ipsum}"
REF="${2:-trunk}"

case "$BLUEPRINT" in
	ipsum)
		REPO="https://github.com/WordPress/ipsum.git"
		SLUG="ipsum"
		CONTENT=".github/ipsum-demo-content.xml"
		# WordPress has shipped Ipsum since 7.2.
		BUNDLED=1
		;;
	metis)
		REPO="https://github.com/WordPress/metis.git"
		SLUG="metis"
		# Mētis has no demo content file yet, so it's rebuilt from the public demo site.
		CONTENT_SCRIPT="build-metis-content.py"
		# A picture of each starter site, from the demo site's media library.
		UPLOADS="https://metisdemo.mystagingwebsite.com/wp-content/uploads/2026/11"
		PREVIEWS="business=$UPLOADS/metis-artifact%E2%80%94template-business.jpg
news=$UPLOADS/metis-artifact-template-news.jpg
magazine=$UPLOADS/metis-artifact-template-magazine.jpg
portfolio=$UPLOADS/metis-artifact-template-portfolio.jpg
writer=$UPLOADS/metis-artifact-template-writer.jpg
personal=$UPLOADS/metis-artifact-template-personal.jpg"
		# Those pictures show the 8px frame the theme draws around the page. Trim it off.
		PREVIEW_INSET=10
		;;
	*)
		echo "Unknown blueprint: $BLUEPRINT" >&2
		exit 1
		;;
esac

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/assets/demo/$BLUEPRINT"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

git clone --quiet --depth 1 --branch "$REF" "$REPO" "$TMP/$SLUG"
SHA="$(git -C "$TMP/$SLUG" rev-parse --short HEAD)"
SOURCE="${REPO#https://github.com/}"
SOURCE="${SOURCE%.git}"

mkdir -p "$OUT"
if [ -n "${CONTENT_SCRIPT:-}" ]; then
	python3 "$ROOT/bin/$CONTENT_SCRIPT"
else
	cp "$TMP/$SLUG/$CONTENT" "$OUT/content.xml"
fi
# The content is public and goes into every visitor's site: no one's email or IP address comes along.
python3 - "$OUT/content.xml" <<'PY'
import re, sys
path = sys.argv[1]
with open(path, encoding="utf-8") as file:
    content = file.read()
content, blanked = re.subn(
    r"<wp:(author_email|comment_author_email|comment_author_IP)>(?:<!\[CDATA\[)?[^<\]]+(?:\]\]>)?</wp:\1>",
    r"<wp:\1><![CDATA[]]></wp:\1>",
    content,
)
with open(path, "w", encoding="utf-8") as file:
    file.write(content)
print(f"Blanked {blanked} email and IP addresses in {path}")
PY

# Switcher pictures: the top of each, 640 by 400, small enough to load with the page.
rm -f "$OUT"/preview*.jpg
if [ -n "${PREVIEWS:-}" ]; then
	while IFS='=' read -r name url; do
		curl -fsSL "$url" -o "$OUT/preview-$name.jpg"
	done <<< "$PREVIEWS"
else
	cp "$TMP/$SLUG/screenshot.jpg" "$OUT/preview.jpg"
fi
for preview in "$OUT"/preview*.jpg; do
	if [ -n "${PREVIEW_INSET:-}" ]; then
		width="$(sips -g pixelWidth "$preview" | awk '/pixelWidth/ {print $2}')"
		height="$(sips -g pixelHeight "$preview" | awk '/pixelHeight/ {print $2}')"
		# Off the top and both sides; the bottom is cropped away below anyway.
		sips --cropOffset "$PREVIEW_INSET" "$PREVIEW_INSET" \
			-c "$((height - PREVIEW_INSET))" "$((width - 2 * PREVIEW_INSET))" "$preview" > /dev/null
	fi
	# sips ignores a crop offset of 0 (it centers the crop instead), so the crop starts one
	# pixel in. Two pixels wider than needed, so that pixel doesn't run off the far edge.
	sips --resampleWidth 642 "$preview" > /dev/null
	sips --cropOffset 1 1 -c 400 640 -s formatOptions 75 "$preview" > /dev/null
done

rm -f "$OUT/$SLUG.zip"
if [ -z "${BUNDLED:-}" ]; then
	# Theme files only: drop repo tooling, docs, and dev config.
	(
		cd "$TMP"
		zip -qr "$OUT/$SLUG.zip" "$SLUG" \
			-x "$SLUG/.*" "$SLUG/.*/*" "$SLUG/bin/*" "$SLUG/tools/*" "$SLUG/node_modules/*" "$SLUG/vendor/*" \
			"$SLUG/composer.*" "$SLUG/package*.json" "$SLUG/lint-staged.config.mjs" "$SLUG/phpcs.xml.dist" \
			"$SLUG/AGENTS.md" "$SLUG/CONTRIBUTING.md" "$SLUG/README.md"
	)
fi

# Before the next step, which marks the demo's files with a version: this is one of them.
echo "$SOURCE@$SHA" > "$OUT/SOURCE"

python3 "$ROOT/bin/localize-demo-media.py"

echo "Packaged $SOURCE@$SHA into assets/demo/$BLUEPRINT/"
