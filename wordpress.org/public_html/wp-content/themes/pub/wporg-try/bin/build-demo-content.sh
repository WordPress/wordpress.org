#!/usr/bin/env bash
# Usage: bin/build-demo-content.sh ipsum [git-ref]
set -euo pipefail

if [[ "${1:-ipsum}" != ipsum ]]; then
	echo "Usage: $0 ipsum [git-ref]" >&2
	exit 1
fi
REF="${2:-trunk}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/assets/demo/ipsum"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

git clone --quiet --depth 1 --branch "$REF" https://github.com/WordPress/ipsum.git "$TMP/ipsum"
SHA="$(git -C "$TMP/ipsum" rev-parse --short HEAD)"
mkdir -p "$OUT"
cp "$TMP/ipsum/.github/ipsum-demo-content.xml" "$OUT/content.xml"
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

echo "WordPress/ipsum@$SHA" > "$OUT/SOURCE"
python3 "$ROOT/bin/localize-demo-media.py"
