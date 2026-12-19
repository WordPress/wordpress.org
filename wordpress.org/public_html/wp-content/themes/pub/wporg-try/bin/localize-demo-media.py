#!/usr/bin/env python3
"""Package the Ipsum export and its attachments for offline import in Playground."""
import hashlib
import json
import re
import shutil
import tempfile
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DEMO = ROOT / "assets/demo"
MANIFEST = ROOT / "src/try-wordpress/app/demo-media.json"
VERSION = ROOT / "src/try-wordpress/app/demo-version.json"

MEDIA = DEMO / "media"
PLACEHOLDER = "https://media.try-wordpress.invalid/"
MEDIA_ADDRESS = re.compile(r"https?://[^\"'<\]\s)]+\.(?:jpe?g|png|webp|gif|svg|avif|mp4|mp3)")


def download(url, folder):
    parsed = urllib.parse.urlsplit(url)
    file = folder / parsed.netloc / Path(urllib.parse.unquote(parsed.path)).name
    file.parent.mkdir(parents=True, exist_ok=True)
    # The address as the export has it, with anything but ASCII percent-encoded.
    address = urllib.parse.urlunsplit(parsed._replace(path=urllib.parse.quote(parsed.path, safe="/%")))
    request = urllib.request.Request(address, headers={"User-Agent": "demo-content-builder"})
    with urllib.request.urlopen(request, timeout=120) as response:
        file.write_bytes(response.read())
    return file


def main():
    export = DEMO / "ipsum/content.xml"
    xml = export.read_text(encoding="utf-8")
    MEDIA.mkdir(exist_ok=True)
    files = set()
    with tempfile.TemporaryDirectory() as downloads:
        # Longest first, so one address that begins another is replaced before it.
        urls = sorted(
            set(re.findall(r"<wp:attachment_url>(?:<!\[CDATA\[)?(https?://[^<\]]+)", xml)),
            key=len,
            reverse=True,
        )
        for url in urls:
            if url.startswith(PLACEHOLDER):
                name = url[len(PLACEHOLDER):]
                if not (MEDIA / name).is_file():
                    raise SystemExit(f"Missing attachment: {name}")
            else:
                source = download(url, Path(downloads))
                name = source.name
                if name in files:
                    raise SystemExit(f"Two attachments would both be {name}")
                shutil.copyfile(source, MEDIA / name)
                xml = xml.replace(url.rsplit(".", 1)[0], PLACEHOLDER + source.stem)
            files.add(name)

    xml = re.sub(r"[ \t]+$", "", xml, flags=re.MULTILINE).rstrip() + "\n"
    export.write_text(xml, encoding="utf-8")
    for address in sorted(set(MEDIA_ADDRESS.findall(xml))):
        if not address.startswith(PLACEHOLDER):
            print(f"External media address: {address}")

    for file in MEDIA.iterdir():
        if file.is_file() and file.name not in files:
            file.unlink()

    manifest = {str(export.relative_to(DEMO)): sorted(files)}
    MANIFEST.write_text(json.dumps(manifest, indent="\t", ensure_ascii=False) + "\n", encoding="utf-8")
    mark = hashlib.sha256()
    for file in sorted(path for path in DEMO.rglob("*") if path.is_file() and path.name != ".DS_Store"):
        mark.update(str(file.relative_to(DEMO)).encode())
        mark.update(file.read_bytes())
    VERSION.write_text(json.dumps({"version": mark.hexdigest()[:10]}, indent="\t") + "\n", encoding="utf-8")
    size = sum(file.stat().st_size for file in MEDIA.iterdir())
    print(f"{len(files)} files in {MEDIA.relative_to(ROOT)} ({size / 1e6:.1f} MB)")


if __name__ == "__main__":
    main()
