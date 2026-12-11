#!/usr/bin/env python3
"""Build a WordPress-installable catalogue-photos.zip from the release sources."""

import argparse
from pathlib import Path
import re
from zipfile import ZIP_STORED, ZipFile, ZipInfo


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    parser.add_argument("tag", nargs="?", help="Expected release tag, e.g. v1.1.0")
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[1]
    plugin = root / "catalogue-photos.php"
    match = re.search(r"^ \* Version: (\d+\.\d+\.\d+)$", plugin.read_text(), re.M)
    if not match or (args.tag and f"v{match[1]}" != args.tag):
        parser.error("The release tag must match the plugin's Version header")
    files = [plugin, root / "README.md"]
    for directory in ("src", "resources"):
        files.extend(p for p in (root / directory).rglob("*") if p.is_file()
                     and not any(part.startswith(".") for part in p.relative_to(root).parts))
    args.output.parent.mkdir(exist_ok=True, parents=True)
    with ZipFile(args.output, "w") as archive:
        for path in sorted(files):
            if path.is_symlink() or not path.resolve().is_relative_to(root):
                parser.error(f"Cannot package a link: {path.name}")
            entry = ZipInfo("catalogue-photos/" + path.relative_to(root).as_posix(), (1980, 1, 1, 0, 0, 0))
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            # Stored entries keep the digest stable across Python and zlib builds.
            archive.writestr(entry, path.read_bytes(), compress_type=ZIP_STORED)
    print(f"Built {args.output} for version {match[1]} ({len(files)} files)")


if __name__ == "__main__":
    main()
