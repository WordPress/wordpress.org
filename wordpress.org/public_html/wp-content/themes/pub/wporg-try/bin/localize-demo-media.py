#!/usr/bin/env python3
"""
Moves the demo content's images into the theme.

Each assets/demo/**/content.xml is a WordPress export whose attachments point at the
site it was exported from. This copies those files into assets/demo/media/ (one copy
of each, however many exports use it), points the exports at a made-up address the
demo site answers itself (see demo-media.ts), and lists each export's files in
src/try-wordpress/app/demo-media.json.

    bin/localize-demo-media.py <folder of downloaded files, as <host>/<file name>>
"""
import hashlib
import json
import re
import shutil
import sys
from pathlib import Path
from urllib.parse import urlparse

THEME = Path(__file__).resolve().parent.parent
DEMO = THEME / "assets/demo"
MEDIA = DEMO / "media"
PLACEHOLDER = "https://media.try-wordpress.invalid/"
downloads = Path(sys.argv[1])

MEDIA.mkdir(exist_ok=True)
names = {}  # file name in media/ -> hash
manifest = {}

for export in sorted(DEMO.rglob("content.xml")):
    xml = export.read_text()
    urls = sorted(
        set(re.findall(r"<wp:attachment_url>(?:<!\[CDATA\[)?(https?://[^<\]]+)", xml)),
        key=len,
        reverse=True,
    )
    files = []
    for url in urls:
        if url.startswith(PLACEHOLDER):
            files.append(url[len(PLACEHOLDER):])
            continue
        parsed = urlparse(url)
        source = downloads / parsed.netloc / Path(parsed.path).name
        digest = hashlib.sha256(source.read_bytes()).hexdigest()
        name = source.name
        if names.get(name, digest) != digest:
            name = f"{export.parent.name}-{name}"
            assert names.get(name, digest) == digest, name
        names[name] = digest
        shutil.copyfile(source, MEDIA / name)
        # Resized copies in the content share the file's name up to its extension.
        stem = url[: url.rindex(".")]
        xml = xml.replace(stem, PLACEHOLDER + name[: name.rindex(".")])
        files.append(name)
    export.write_text(xml)
    manifest[str(export.relative_to(DEMO))] = sorted(files)
    left = sorted(set(re.findall(r"https?://[^\"'<\]\s)]+\.(?:jpe?g|png|webp|gif|svg|avif|mp4|mp3)", xml)) - {PLACEHOLDER + f for f in files})
    left = [u for u in left if not u.startswith(PLACEHOLDER)]
    print(f"{export.relative_to(DEMO)}: {len(files)} files, {len(left)} other media addresses")
    for u in left:
        print("   ", u)

out = THEME / "src/try-wordpress/app/demo-media.json"
out.write_text(json.dumps(manifest, indent="\t", ensure_ascii=False) + "\n")
print(f"{len(names)} files in {MEDIA.relative_to(THEME)}")
