#!/usr/bin/env python3
"""
Turns a WordPress export of one of the Mētis demo sites into the content its
blueprint imports: assets/demo/metis/<site>/content.xml.

The demo sites (https://metis-<site>.mystagingwebsite.com/) are whole sites built with
the theme: pages, posts, menus, and the templates, template parts and styles customized
in the Site Editor. Export one from its Tools > Export screen ("All content") and
pass the file here. The export is kept as it is, apart from:

- trashed posts and pages, which are dropped;
- the authors' and commenters' email addresses, and commenters' IP addresses, which are blanked;
- Jetpack's blocks, since the demo doesn't run Jetpack and they'd show in the editor as
  missing blocks: its sharing buttons are dropped, and each of its forms is redrawn with
  core blocks, so it looks the same and does nothing;
- pictures whose address has another address's start stuck on the front, which are
  broken on the demo sites: each is pointed at the theme's own copy of it;
- the fixes in FIXES below, for layout slips in a demo site itself.

Its images then go into assets/demo/media/ (bin/localize-demo-media.py, which this runs).

Usage: python3 bin/build-metis-site.py <site> <export.xml>
       (site: personal, writer, news or magazine)
"""
import os
import re
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

FORM = re.compile(r"<!-- wp:jetpack/contact-form \{.*?\} -->.*?<!-- /wp:jetpack/contact-form -->", re.S)
FIELD = re.compile(r'<!-- wp:jetpack/field-([a-z]+) .*?<!-- wp:jetpack/label \{"label":"(.*?)"\} /-->', re.S)
SUBMIT = re.compile(
    r'<!-- wp:button \{"tagName":"button","type":"submit","lock":\{"move":false,"remove":true\},(.*?)\} -->\n'
    r'<div class="(.*?)"><button type="submit" class="(.*?)"(.*?)>(.*?)</button></div>\n'
    r"<!-- /wp:button -->"
)

# A picture's address with the start of another's stuck on the front. The theme ships each
# of these pictures as assets/images/metis-artifact--<name>.
MANGLED = re.compile(
    r"wp-content/uploads/\d{4}/\d{2}/metis-artifact-writer-illustration\.webp"
    r"wp-content/uploads/\d{4}/\d{2}/metis-artifact-([a-z0-9-]+\.webp)"
)

# A field of a stand-in form: a box in the colors the theme gives Jetpack's fields, holding
# the field's label where Jetpack's "animated" style shows it. {bottom} makes a message box tall.
FIELD_BOX = (
    '<!-- wp:group {{"metadata":{{"name":"Field"}},"style":{{"spacing":{{"padding":{{"top":"var:preset|spacing|30",'
    '"bottom":"{bottom_attr}","left":"var:preset|spacing|30","right":"var:preset|spacing|30"}}}},'
    '"border":{{"radius":{{"topLeft":"5px","topRight":"5px","bottomLeft":"5px","bottomRight":"5px"}},"width":"1px"}}}},'
    '"backgroundColor":"theme-4","borderColor":"theme-4","layout":{{"type":"default"}}}} -->\n'
    '<div class="wp-block-group has-border-color has-theme-4-border-color has-theme-4-background-color has-background" '
    'style="border-width:1px;border-top-left-radius:5px;border-top-right-radius:5px;border-bottom-left-radius:5px;'
    "border-bottom-right-radius:5px;padding-top:var(--wp--preset--spacing--30);"
    "padding-right:var(--wp--preset--spacing--30);padding-bottom:{bottom_css};"
    'padding-left:var(--wp--preset--spacing--30)">'
    '<!-- wp:paragraph {{"textColor":"theme-3","fontSize":"small","fontFamily":"openrunde"}} -->\n'
    '<p class="has-theme-3-color has-text-color has-openrunde-font-family has-small-font-size">{label}</p>\n'
    "<!-- /wp:paragraph --></div>\n"
    "<!-- /wp:group -->"
)


def stand_in_form(site, form):
    """
    What takes a Jetpack form's place: the same fields and button, drawn with core blocks.
    It looks like the form and does nothing, which is all a demo with no inbox needs.
    """
    form = form.group(0)
    submit = SUBMIT.search(form)
    fields = FIELD.findall(form)
    if not submit or not fields:
        sys.exit(f"A form on {site} isn't one this script can redraw: {form[:200]}…")
    attrs, wrapper, classes, style, label = submit.groups()
    boxes = [
        FIELD_BOX.format(
            label=name,
            bottom_attr="8rem" if kind == "textarea" else "var:preset|spacing|30",
            bottom_css="8rem" if kind == "textarea" else "var(--wp--preset--spacing--30)",
        )
        for kind, name in fields
    ]
    return (
        '<!-- wp:group {"metadata":{"name":"Form"},"style":{"spacing":{"blockGap":"var:preset|spacing|30"}},'
        '"layout":{"type":"flex","orientation":"vertical","justifyContent":"stretch"}} -->\n'
        '<div class="wp-block-group">' + "\n\n".join(boxes) + "\n\n"
        "<!-- wp:buttons -->\n"
        f'<div class="wp-block-buttons"><!-- wp:button {{{attrs}}} -->\n'
        f'<div class="{wrapper}"><a class="{classes}"{style}>{label}</a></div>\n'
        "<!-- /wp:button --></div>\n"
        "<!-- /wp:buttons --></div>\n"
        "<!-- /wp:group -->"
    )


# Per site, (what the export has, what to import instead). Each must match the export,
# so a fix the demo site no longer needs fails loudly rather than lingering.
FIXES = {
    "news": [
        # The front page's masthead cuts 4rem off its bottom edge, to crop the giant
        # "News". On narrower screens the statement beside it is the taller column and
        # was cropped too; this keeps it clear of the cut.
        (
            '"padding":{"top":"var:preset|spacing|40","bottom":"var:preset|spacing|40"}}}} -->\n'
            '<div class="wp-block-columns" style="padding-top:var(--wp--preset--spacing--40);'
            'padding-bottom:var(--wp--preset--spacing--40)"><!-- wp:column -->\n'
            '<div class="wp-block-column"></div>',
            '"padding":{"top":"var:preset|spacing|40","bottom":"calc(4rem + var(--wp--preset--spacing--40))"}}}} -->\n'
            '<div class="wp-block-columns" style="padding-top:var(--wp--preset--spacing--40);'
            'padding-bottom:calc(4rem + var(--wp--preset--spacing--40))"><!-- wp:column -->\n'
            '<div class="wp-block-column"></div>',
        ),
    ],
}


def main():
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    site, source = sys.argv[1], sys.argv[2]
    with open(source, encoding="utf-8") as file:
        export = file.read()

    host = f"https://metis-{site}.mystagingwebsite.com"
    if f"<wp:base_site_url>{host}</wp:base_site_url>" not in export:
        sys.exit(f"{source} isn't an export of {host}")

    items = re.findall(r"\t*<item>.*?</item>\n?", export, re.S)
    trashed = [item for item in items if "<wp:status><![CDATA[trash]]></wp:status>" in item]
    for item in trashed:
        export = export.replace(item, "")
    export, sharing = re.subn(
        r"<!-- wp:jetpack/sharing-buttons\b.*?<!-- /wp:jetpack/sharing-buttons -->\s*", "", export, flags=re.S
    )
    export, forms = FORM.subn(lambda form: stand_in_form(site, form), export)
    if "wp:jetpack/" in export:
        sys.exit(f"{source} has a Jetpack block this script doesn't handle")
    export, emails = re.subn(
        r"<wp:(author_email|comment_author_email|comment_author_IP)><!\[CDATA\[.*?\]\]></wp:\1>",
        r"<wp:\1><![CDATA[]]></wp:\1>",
        export,
    )
    export, mended = MANGLED.subn(r"wp-content/themes/metis/assets/images/metis-artifact--\1", export)
    if "webpwp-content" in export:
        sys.exit(f"{source} has a mangled picture address this script doesn't handle")
    for old, new in FIXES.get(site, []):
        if old not in export:
            sys.exit(f"A fix for {site} no longer matches its export: {old[:80]}…")
        export = export.replace(old, new)

    out = os.path.join(ROOT, "assets", "demo", "metis", site, "content.xml")
    os.makedirs(os.path.dirname(out), exist_ok=True)
    with open(out, "w", encoding="utf-8") as file:
        file.write(export)
    print(f"Wrote {len(items) - len(trashed)} items to {os.path.relpath(out, ROOT)} "
          f"({len(trashed)} trashed dropped, {emails} emails blanked, {sharing} sharing blocks dropped, "
          f"{forms} forms replaced, {mended} picture addresses mended)")
    subprocess.run([sys.executable, os.path.join(ROOT, "bin", "localize-demo-media.py")], check=True)


if __name__ == "__main__":
    main()
