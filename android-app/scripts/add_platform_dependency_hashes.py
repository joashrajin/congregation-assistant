#!/usr/bin/env python3
"""Add the other build platforms' tool digests to gradle/verification-metadata.xml.

Gradle records the SHA-256 of every file it downloads. A few Android build
tools are published once per operating system, for example
aapt2-<version>-linux.jar, -osx.jar and -windows.jar, and Gradle downloads
only the one for the machine it runs on. A list written on a Mac would
therefore fail on the Linux CI runners, and the other way round.

For each such file already in the list, this script downloads its siblings
for the other platforms from Google Maven over HTTPS and records their
SHA-256 beside it. scripts/update-dependency-verification.sh runs it as its
last step. With --check it downloads and changes nothing, and only reports
whether the list is complete for every platform.
"""

from __future__ import annotations

import argparse
import hashlib
import re
import sys
import urllib.error
import urllib.request
from pathlib import Path
from typing import Callable, Sequence

PLATFORMS = ("linux", "osx", "windows")
GOOGLE_MAVEN = "https://dl.google.com/dl/android/maven2"
# The groups settings.gradle.kts allows only from Google Maven. A per-platform
# file in any other group has no known home, and stops this script.
GOOGLE_GROUP_PREFIXES = ("androidx", "com.android")
# All platforms get the same origin text, so the file is the same whichever
# operating system it was regenerated on.
ORIGIN = "One per build platform; see scripts/add_platform_dependency_hashes.py"
HEADER = """<!--
  The SHA-256 of every plugin, library and metadata file the build may download.
  Gradle refuses a file that is missing from this list or differs from it.
  Do not edit by hand: run scripts/update-dependency-verification.sh and review
  the diff. See DISTRIBUTION.md, "Pinned build dependencies".
-->
"""
DEFAULT_METADATA = (
    Path(__file__).resolve().parent.parent / "gradle" / "verification-metadata.xml"
)

COMPONENT_PATTERN = re.compile(
    r'(?P<indent>[ \t]*)<component group="(?P<group>[^"]+)" name="(?P<name>[^"]+)" '
    r'version="(?P<version>[^"]+)">\n'
    r"(?P<body>.*?)"
    r"(?P=indent)</component>\n",
    re.DOTALL,
)
ARTIFACT_PATTERN = re.compile(
    r'(?P<indent>[ \t]*)<artifact name="(?P<name>[^"]+)">\n'
    r"(?P<checksums>.*?)"
    r"(?P=indent)</artifact>\n",
    re.DOTALL,
)
# A file name that names an operating system anywhere, as a whole word.
OS_SPECIFIC_NAME = re.compile(
    r"(?<![A-Za-z])(linux|osx|macos|darwin|windows|win32|win64)(?![A-Za-z])",
    re.IGNORECASE,
)


class MetadataError(RuntimeError):
    """The verification metadata cannot be completed or is incomplete."""


class _HttpsOnlyRedirects(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not newurl.startswith("https://"):
            raise MetadataError(f"Refusing a redirect away from HTTPS: {newurl}")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def fetch_over_https(url: str) -> bytes:
    """Download one file from Google Maven."""
    if not url.startswith(GOOGLE_MAVEN + "/"):
        raise MetadataError(f"Refusing to download from outside Google Maven: {url}")
    opener = urllib.request.build_opener(_HttpsOnlyRedirects)
    try:
        with opener.open(url, timeout=120) as response:
            if response.status != 200:
                raise MetadataError(f"{url} answered HTTP {response.status}.")
            return response.read()
    except (urllib.error.URLError, OSError) as error:
        raise MetadataError(f"Could not download {url}: {error}") from error


def _is_google_group(group: str) -> bool:
    return any(
        group == prefix or group.startswith(prefix + ".")
        for prefix in GOOGLE_GROUP_PREFIXES
    )


def _platform_families(
    name: str, version: str, artifact_names: Sequence[str]
) -> dict[str, set[str]]:
    """Map each per-platform file suffix (such as ".jar") to the platforms listed."""
    pattern = re.compile(
        re.escape(f"{name}-{version}-")
        + r"(?P<platform>"
        + "|".join(PLATFORMS)
        + r")(?P<suffix>\.[A-Za-z0-9.]+)"
    )
    families: dict[str, set[str]] = {}
    for artifact_name in artifact_names:
        match = pattern.fullmatch(artifact_name)
        if match:
            families.setdefault(match["suffix"], set()).add(match["platform"])
    return families


def _unrecognised_os_specific(
    name: str, version: str, artifact_names: Sequence[str], families: dict[str, set[str]]
) -> list[str]:
    recognised = {
        f"{name}-{version}-{platform}{suffix}"
        for suffix in families
        for platform in PLATFORMS
    }
    return [
        artifact_name
        for artifact_name in artifact_names
        if artifact_name not in recognised and OS_SPECIFIC_NAME.search(artifact_name)
    ]


def missing_platform_artifacts(text: str) -> list[str]:
    """Describe everything that would make the list fail on another platform."""
    problems: list[str] = []
    for component in COMPONENT_PATTERN.finditer(text):
        group, name, version = component["group"], component["name"], component["version"]
        artifact_names = [
            artifact["name"] for artifact in ARTIFACT_PATTERN.finditer(component["body"])
        ]
        families = _platform_families(name, version, artifact_names)
        for suffix, present in sorted(families.items()):
            for platform in PLATFORMS:
                if platform not in present:
                    problems.append(
                        f"{group}:{name}:{version} has no entry for "
                        f"{name}-{version}-{platform}{suffix}."
                    )
        for artifact_name in _unrecognised_os_specific(
            name, version, artifact_names, families
        ):
            problems.append(
                f"{group}:{name}:{version} lists {artifact_name}, which looks specific "
                "to one operating system, and this script does not know its siblings "
                "for the others. Teach scripts/add_platform_dependency_hashes.py about "
                "it before committing the list."
            )
    return problems


def complete_platform_artifacts(
    text: str, fetch: Callable[[str], bytes] = fetch_over_https
) -> tuple[str, list[str]]:
    """Return the metadata with every platform's digest, and what was added."""
    added: list[str] = []

    def complete(component: re.Match[str]) -> str:
        group, name, version = component["group"], component["name"], component["version"]
        artifacts = {
            artifact["name"]: artifact.group(0)
            for artifact in ARTIFACT_PATTERN.finditer(component["body"])
        }
        families = _platform_families(name, version, list(artifacts))
        unrecognised = _unrecognised_os_specific(name, version, list(artifacts), families)
        if unrecognised:
            raise MetadataError(
                f"{group}:{name}:{version} lists {', '.join(unrecognised)}, which looks "
                "specific to one operating system, and this script does not know its "
                "siblings for the others. Teach scripts/add_platform_dependency_hashes.py "
                "about it; a list without them fails on the other platforms."
            )
        if not families:
            return component.group(0)
        if not _is_google_group(group):
            raise MetadataError(
                f"{group}:{name}:{version} has per-platform files, but {group} is not a "
                "Google Maven group, so this script does not know where its siblings are."
            )
        if "".join(artifacts.values()) != component["body"]:
            raise MetadataError(
                f"{group}:{name}:{version} is not in the layout Gradle writes; "
                "regenerate the list instead of editing it."
            )
        artifact_indent = ARTIFACT_PATTERN.search(component["body"])["indent"]
        checksum_indent = artifact_indent + "   "
        for suffix in families:
            for platform in PLATFORMS:
                artifact_name = f"{name}-{version}-{platform}{suffix}"
                if artifact_name in artifacts:
                    artifacts[artifact_name] = re.sub(
                        r'origin="[^"]*"', f'origin="{ORIGIN}"', artifacts[artifact_name]
                    )
                    continue
                url = (
                    f"{GOOGLE_MAVEN}/{group.replace('.', '/')}/{name}/{version}/"
                    f"{artifact_name}"
                )
                digest = hashlib.sha256(fetch(url)).hexdigest()
                artifacts[artifact_name] = (
                    f'{artifact_indent}<artifact name="{artifact_name}">\n'
                    f'{checksum_indent}<sha256 value="{digest}" origin="{ORIGIN}"/>\n'
                    f"{artifact_indent}</artifact>\n"
                )
                added.append(f"{group}:{name}:{version} {artifact_name} {digest}")
        indent = component["indent"]
        return (
            f'{indent}<component group="{group}" name="{name}" version="{version}">\n'
            + "".join(artifacts[artifact_name] for artifact_name in sorted(artifacts))
            + f"{indent}</component>\n"
        )

    return COMPONENT_PATTERN.sub(complete, text), added


def with_header(text: str) -> str:
    """Put the explanatory comment after the XML declaration, once."""
    if HEADER in text:
        return text
    declaration, newline, rest = text.partition("\n")
    if not declaration.startswith("<?xml") or not newline:
        raise MetadataError("The verification metadata does not start with an XML declaration.")
    return declaration + newline + HEADER + rest


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--metadata",
        default=str(DEFAULT_METADATA),
        help="Path of verification-metadata.xml (default: the project's own).",
    )
    parser.add_argument(
        "--check",
        action="store_true",
        help="Change nothing; fail if any platform's entry is missing.",
    )
    args = parser.parse_args(argv if argv is not None else sys.argv[1:])
    metadata_path = Path(args.metadata)
    try:
        text = metadata_path.read_text(encoding="utf-8")
        if not COMPONENT_PATTERN.search(text):
            raise MetadataError(f"{metadata_path} lists no components.")
        if args.check:
            problems = missing_platform_artifacts(text)
            if problems:
                raise MetadataError("\n".join(problems))
            print(f"{metadata_path}: every per-platform build tool is listed for "
                  f"{', '.join(PLATFORMS)}.")
            return 0
        completed, added = complete_platform_artifacts(text)
        completed = with_header(completed)
        problems = missing_platform_artifacts(completed)
        if problems:
            raise MetadataError("\n".join(problems))
    except (MetadataError, OSError) as error:
        print(f"Dependency verification metadata is incomplete:\n{error}", file=sys.stderr)
        return 1
    metadata_path.write_text(completed, encoding="utf-8")
    for line in added:
        print(f"added {line}")
    if not added:
        print("No per-platform entries were missing.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
