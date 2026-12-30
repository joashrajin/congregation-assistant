#!/usr/bin/env python3
"""Check the store listing against Google Play's limits.

    python3 store-listing/src/check_assets.py

Text: app name <= 30, short description <= 80, full description <= 4000 and
release notes <= 500 characters, read from the ```text blocks in listing.md.
Graphics, as Play Console states them: a 512 x 512 icon up to 1 MB, a
1024 x 500 feature graphic up to 15 MB, and 2-8 phone screenshots up to 8 MB
each, exactly 16:9 or 9:16, with each side 320-3840 px. All must be PNGs
without transparency (no alpha channel and no transparent colour).
"""

from __future__ import annotations

import pathlib
import re
import sys

from PIL import Image

ROOT = pathlib.Path(__file__).resolve().parent.parent
MB = 1024 * 1024
problems: list[str] = []


def text_blocks() -> dict[str, str]:
    listing = (ROOT / "listing.md").read_text(encoding="utf-8")
    blocks = {}
    for heading, body in re.findall(r"^## (.+?)\n+```text\n(.*?)\n```", listing, re.S | re.M):
        blocks[heading.split(" (")[0]] = body
    return blocks


def check_text() -> None:
    limits = {"App name": 30, "Short description": 80, "Full description": 4000}
    blocks = text_blocks()
    for name, limit in limits.items():
        if name not in blocks:
            problems.append(f"listing.md has no {name} block")
            continue
        size = len(blocks[name])
        print(f"{name}: {size}/{limit} characters")
        if size > limit:
            problems.append(f"{name} is {size} characters, over {limit}")
    notes = [body for heading, body in blocks.items() if heading.startswith("Release notes")]
    if not notes:
        problems.append("listing.md has no Release notes block")
    for body in notes:
        print(f"Release notes: {len(body)}/500 characters")
        if len(body) > 500:
            problems.append("release notes are over 500 characters")


def check_image(path: pathlib.Path, max_bytes: int, size: tuple[int, int] | None = None) -> tuple[int, int] | None:
    """Check one PNG and return its size, or None when it is missing."""
    if not path.is_file():
        problems.append(f"{path.name} is missing")
        return None
    with Image.open(path) as image:
        if image.format != "PNG":
            problems.append(f"{path.name} is {image.format}, not PNG")
        if image.mode not in ("RGB", "L"):
            problems.append(f"{path.name} has mode {image.mode}; Play wants no transparency")
        if "transparency" in image.info:
            problems.append(f"{path.name} has a transparent colour (tRNS); Play wants no transparency")
        if size and image.size != size:
            problems.append(f"{path.name} is {image.size}, expected {size}")
        bytes_ = path.stat().st_size
        if bytes_ > max_bytes:
            problems.append(f"{path.name} is {bytes_} bytes, over Play's {max_bytes // MB} MB")
        print(f"{path.relative_to(ROOT)}: {image.size[0]} x {image.size[1]} {image.mode}, {bytes_} bytes")
        return image.size


def check_graphics() -> None:
    check_image(ROOT / "icon-512.png", 1 * MB, (512, 512))
    check_image(ROOT / "feature-graphic.png", 15 * MB, (1024, 500))
    shots = sorted((ROOT / "screenshots").glob("phone-*.png"))
    if not 2 <= len(shots) <= 8:
        problems.append(f"{len(shots)} phone screenshots; Play takes 2 to 8")
    for path in shots:
        size = check_image(path, 8 * MB)
        if size is None:
            continue
        short, long = sorted(size)
        if short < 320 or long > 3840 or long * 9 != short * 16:
            problems.append(f"{path.name} is {size}; Play wants exactly 16:9 or 9:16, sides 320-3840 px")


check_text()
check_graphics()
if problems:
    print("\nProblems:\n- " + "\n- ".join(problems))
    sys.exit(1)
print("\nAll within Play's limits.")
