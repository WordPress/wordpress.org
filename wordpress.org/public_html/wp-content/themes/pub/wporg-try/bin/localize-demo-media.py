#!/usr/bin/env python3
"""
Moves the demo content's images into the theme.

Each assets/demo/**/content.xml is a WordPress export whose attachments point at the
site it was exported from. This downloads those files into assets/demo/media/ (one
copy of each, however many exports use it), points the exports at a made-up address
the demo site answers itself (see demo-media.ts), and lists each export's files in
src/try-wordpress/app/demo-media.json. It also writes demo-version.json, a mark that
changes whenever any file in assets/demo/ does, which goes on their addresses so
browsers don't keep an old copy. Photos wider than a page shows them are scaled
down on the way (with sips, so this needs macOS), and files no export uses any more
are removed.

Run it after anything that writes an export (bin/build-demo-content.sh does). It's
safe to run again: exports it has already been through are left as they are.

    bin/localize-demo-media.py
"""
import hashlib
import json
import re
import shutil
import subprocess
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
# The widest a photo is kept. WordPress makes its smaller sizes from this during the import.
MAX_WIDTH = 1600
# These are halftone patterns, which JPEG is poor at: a lower setting than usual, and they still look the same.
QUALITY = 60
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


def shrink(file):
    """Scales a JPEG down to MAX_WIDTH. Other formats are small already, and sips can't write WebP."""
    if file.suffix.lower() not in (".jpg", ".jpeg"):
        return
    size = subprocess.run(["sips", "-g", "pixelWidth", str(file)], capture_output=True, text=True, check=True)
    width = int(re.search(r"pixelWidth: (\d+)", size.stdout).group(1))
    if width > MAX_WIDTH:
        subprocess.run(
            ["sips", "--resampleWidth", str(MAX_WIDTH), "-s", "formatOptions", str(QUALITY), str(file)],
            capture_output=True,
            check=True,
        )


def digest(file):
    return hashlib.sha256(file.read_bytes()).hexdigest()


def main():
    MEDIA.mkdir(exist_ok=True)
    for file in MEDIA.iterdir():
        shrink(file)
    names = {file.name: digest(file) for file in MEDIA.iterdir()}
    manifest = {}

    with tempfile.TemporaryDirectory() as downloads:
        for export in sorted(DEMO.rglob("content.xml")):
            xml = export.read_text(encoding="utf-8")
            # Longest first, so one address that begins another is replaced before it.
            urls = sorted(
                set(re.findall(r"<wp:attachment_url>(?:<!\[CDATA\[)?(https?://[^<\]]+)", xml)),
                key=len,
                reverse=True,
            )
            files = []
            for url in urls:
                if url.startswith(PLACEHOLDER):
                    name = url[len(PLACEHOLDER):]
                    if name not in names:
                        raise SystemExit(f"{export.relative_to(DEMO)} uses {name}, which isn't in {MEDIA.relative_to(ROOT)}")
                    files.append(name)
                    continue
                source = download(url, Path(downloads))
                shrink(source)
                name = source.name
                # Two sites can each have a different "logo.png".
                if names.get(name, digest(source)) != digest(source):
                    name = f"{export.parent.name}-{name}"
                    if names.get(name, digest(source)) != digest(source):
                        # A site that changed a file it was already given this name for.
                        stem, dot, extension = name.rpartition(".")
                        name = f"{stem}-{digest(source)[:8]}{dot}{extension}"
                names[name] = digest(source)
                shutil.copyfile(source, MEDIA / name)
                # Resized copies in the content share the file's name up to its extension.
                xml = xml.replace(url[: url.rindex(".")], PLACEHOLDER + name[: name.rindex(".")])
                files.append(name)
            export.write_text(xml, encoding="utf-8")
            manifest[str(export.relative_to(DEMO))] = sorted(files)

            left = sorted(u for u in set(MEDIA_ADDRESS.findall(xml)) if not u.startswith(PLACEHOLDER))
            print(f"{export.relative_to(DEMO)}: {len(files)} files, {len(left)} other media addresses")
            for address in left:
                print("   ", address)

    used = {name for files in manifest.values() for name in files}
    for file in MEDIA.iterdir():
        if file.name not in used:
            file.unlink()
            print(f"Removed {file.name}, which no export uses")

    MANIFEST.write_text(json.dumps(manifest, indent="\t", ensure_ascii=False) + "\n", encoding="utf-8")
    # Every file a visitor's browser fetches: the exports, the themes, the images and the switcher's pictures.
    mark = hashlib.sha256()
    for file in sorted(path for path in DEMO.rglob("*") if path.is_file() and path.name != ".DS_Store"):
        mark.update(str(file.relative_to(DEMO)).encode())
        mark.update(file.read_bytes())
    VERSION.write_text(json.dumps({"version": mark.hexdigest()[:10]}, indent="\t") + "\n", encoding="utf-8")
    size = sum(file.stat().st_size for file in MEDIA.iterdir())
    print(f"{len(used)} files in {MEDIA.relative_to(ROOT)} ({size / 1e6:.1f} MB)")


if __name__ == "__main__":
    main()
