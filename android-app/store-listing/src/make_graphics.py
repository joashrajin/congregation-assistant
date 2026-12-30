#!/usr/bin/env python3
"""Build the Play Store icon, feature graphic and screenshots.

    python3 store-listing/src/make_graphics.py
    python3 store-listing/src/make_graphics.py crop CAPTURE src/raw/NN-name.png [--top 66] [--bottom 66]

The first form renders icon.svg to icon-512.png, frames each raw screenshot in
src/raw under its caption at 1080 x 1920 (9:16), and draws the 1024 x 500
feature graphic. It renders HTML with headless Chrome (set CHROME to use
another binary), saves RGB PNGs without transparency as Play requires, and
only replaces the published files once every one has rendered.

`crop` turns a full-screen capture into a raw screenshot by cutting off the
status bar and gesture bar. The defaults fit the CLM_API_37 emulator
(1080 x 2280 with 66 px bars, giving 1080 x 2148); pass the bar heights of any
other device.
"""

from __future__ import annotations

import argparse
import html
import os
import pathlib
import shutil
import subprocess
import tempfile

from PIL import Image

HERE = pathlib.Path(__file__).resolve().parent
OUT = HERE.parent
CHROME = os.environ.get("CHROME", "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome")

BLUE = "#0E4C8A"
DEEP = "#0A3A6B"
LIGHT = "#9CCCF8"

# (raw file, caption, administrators only?)
SHOTS = [
    ("01-overview", "Your next part and what is coming up", False),
    ("04-schedule-next", "Every meeting, week by week", False),
    ("09-report-form", "Send your monthly report", False),
    ("06-notice-board", "Read your congregation’s notices", False),
    ("08-reminders", "Reminders you choose", False),
    ("10-admin-overview", "What needs you, at a glance", True),
    ("11-admin-chooser", "Change an assignment from your phone", True),
    ("13-admin-talks", "Plan public talks and speakers", True),
]

FONT = "-apple-system, 'SF Pro Display', 'Helvetica Neue', Arial, sans-serif"


def render(page: pathlib.Path, width: int, height: int, out: pathlib.Path) -> None:
    """Screenshot an HTML file with headless Chrome and save it as an RGB PNG."""
    with tempfile.TemporaryDirectory() as tmp:
        shot = pathlib.Path(tmp) / "shot.png"
        try:
            result = subprocess.run(
                [
                    CHROME,
                    "--headless=new",
                    "--disable-gpu",
                    "--hide-scrollbars",
                    "--force-device-scale-factor=1",
                    "--allow-file-access-from-files",
                    f"--window-size={width},{height}",
                    f"--screenshot={shot}",
                    page.as_uri(),
                ],
                capture_output=True,
                text=True,
            )
        except FileNotFoundError:
            raise SystemExit(f"Chrome not found at {CHROME}; set CHROME to its path.") from None
        if result.returncode != 0 or not shot.is_file():
            raise SystemExit(
                f"{out.name}: Chrome failed (exit {result.returncode}):\n{result.stderr.strip()}"
            )
        with Image.open(shot) as image:
            rgb = image.convert("RGB")
        if rgb.size != (width, height):
            raise SystemExit(f"{out.name}: Chrome rendered {rgb.size}, expected {(width, height)}")
        rgb.save(out, optimize=True)


def render_html(markup: str, width: int, height: int, out: pathlib.Path) -> None:
    with tempfile.TemporaryDirectory() as tmp:
        page = pathlib.Path(tmp) / "page.html"
        page.write_text(markup, encoding="utf-8")
        render(page, width, height, out)


def screenshot_page(raw: pathlib.Path, caption: str, admin: bool) -> str:
    tag = '<div class="tag">For administrators</div>' if admin else ""
    return f"""<!doctype html><meta charset="utf-8"><style>
html,body{{margin:0;width:1080px;height:1920px;overflow:hidden}}
body{{background:linear-gradient(180deg,{BLUE} 0%,{DEEP} 100%);font-family:{FONT};color:#fff}}
.head{{height:330px;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:0 90px;box-sizing:border-box;text-align:center}}
.tag{{font-size:30px;font-weight:600;color:{LIGHT};letter-spacing:.5px;margin-bottom:18px}}
h1{{margin:0;font-size:72px;line-height:1.12;font-weight:700;letter-spacing:-.5px;text-wrap:balance}}
.phone{{position:absolute;left:50%;top:360px;transform:translateX(-50%);padding:14px;border-radius:58px;background:#06294d;box-shadow:0 30px 70px rgba(0,0,0,.35)}}
.phone img{{display:block;height:1478px;border-radius:44px}}
</style><div class="head">{tag}<h1>{html.escape(caption)}</h1></div>
<div class="phone"><img src="{raw.as_uri()}"></div>"""


def feature_page(icon: pathlib.Path, left: pathlib.Path, right: pathlib.Path) -> str:
    return f"""<!doctype html><meta charset="utf-8"><style>
html,body{{margin:0;width:1024px;height:500px;overflow:hidden}}
body{{background:linear-gradient(135deg,{BLUE} 0%,{DEEP} 100%);font-family:{FONT};color:#fff;position:relative}}
.text{{position:absolute;left:64px;top:0;bottom:0;width:470px;display:flex;flex-direction:column;justify-content:center}}
.icon{{width:96px;height:96px;border-radius:24px;box-shadow:0 8px 24px rgba(0,0,0,.25);margin-bottom:28px}}
h1{{margin:0;font-size:50px;line-height:1.05;font-weight:700;letter-spacing:-.5px}}
p{{margin:18px 0 0;font-size:25px;line-height:1.35;color:#dbeafe}}
.phone{{position:absolute;padding:8px;border-radius:30px;background:#06294d;box-shadow:0 18px 40px rgba(0,0,0,.35)}}
.phone img{{display:block;width:230px;border-radius:23px}}
.a{{left:560px;top:58px}}
.b{{left:768px;top:118px}}
</style>
<div class="text"><img class="icon" src="{icon.as_uri()}"><h1>Congregation Assistant</h1>
<p>Meeting schedules, assignments and reports for your congregation.</p></div>
<div class="phone a"><img src="{left.as_uri()}"></div>
<div class="phone b"><img src="{right.as_uri()}"></div>"""


def build() -> None:
    raw = HERE / "raw"
    missing = [name for name, _, _ in SHOTS if not (raw / f"{name}.png").is_file()]
    if missing:
        raise SystemExit("Missing raw screenshots in src/raw: " + ", ".join(missing))
    with tempfile.TemporaryDirectory() as tmp:
        staged = pathlib.Path(tmp)
        icon = staged / "icon-512.png"
        render(HERE / "icon.html", 512, 512, icon)
        print("rendered icon-512.png")
        shots = []
        for number, (name, caption, admin) in enumerate(SHOTS, start=1):
            out = staged / f"phone-{number}-{name.split('-', 1)[1]}.png"
            render_html(screenshot_page(raw / f"{name}.png", caption, admin), 1080, 1920, out)
            shots.append(out)
            print("rendered", out.name)
        feature = staged / "feature-graphic.png"
        render_html(
            feature_page(icon, raw / "01-overview.png", raw / "04-schedule-next.png"), 1024, 500, feature
        )
        print("rendered feature-graphic.png")

        # Everything rendered, so replace the published files.
        screenshots = OUT / "screenshots"
        screenshots.mkdir(exist_ok=True)
        for old in screenshots.glob("phone-*.png"):
            old.unlink()
        for shot in shots:
            shutil.move(shot, screenshots / shot.name)
        shutil.move(icon, OUT / "icon-512.png")
        shutil.move(feature, OUT / "feature-graphic.png")
    print("Wrote icon-512.png, feature-graphic.png and", len(shots), "screenshots. Run check_assets.py next.")


def crop(capture: pathlib.Path, out: pathlib.Path, top: int, bottom: int) -> None:
    with Image.open(capture) as image:
        width, height = image.size
        if top + bottom >= height:
            raise SystemExit(f"{capture.name} is only {height} px tall")
        image.convert("RGB").crop((0, top, width, height - bottom)).save(out, optimize=True)
    print(f"wrote {out} ({width} x {height - top - bottom})")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest="command")
    cropper = commands.add_parser("crop", help="cut the system bars off a full-screen capture")
    cropper.add_argument("capture", type=pathlib.Path)
    cropper.add_argument("out", type=pathlib.Path)
    cropper.add_argument("--top", type=int, default=66, help="status bar height in px (default 66)")
    cropper.add_argument("--bottom", type=int, default=66, help="gesture bar height in px (default 66)")
    args = parser.parse_args()
    if args.command == "crop":
        crop(args.capture, args.out, args.top, args.bottom)
    else:
        build()


if __name__ == "__main__":
    main()
