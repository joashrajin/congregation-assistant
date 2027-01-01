#!/usr/bin/env python3
"""Zero-dependency privacy guardrail checker for local Git hooks and CI.

Checks staged changes, working-tree files, or a Git commit range for:
- Private key headers (matching wordpress-plugin/clm-overseer-suite/bin/inspect-zip.php)
- Forbidden secret, credential, keystore, and database filenames
- Local machine user directory paths (/Users/, /home/, Windows user directories)
- Non-noreply commit author and committer email addresses
"""

from __future__ import annotations

import argparse
from dataclasses import dataclass
import os
from pathlib import Path, PurePosixPath
import re
import subprocess
import sys
from typing import Iterable, Sequence


PRIVATE_KEY_HEADER_RE = re.compile(
    r"(?:-----BEGIN (?:[A-Z0-9][A-Z0-9 -]* )?PRIVATE KEY-----"
    r"|-----BEGIN PGP PRIVATE KEY BLOCK-----"
    r"|---- BEGIN SSH2 ENCRYPTED PRIVATE KEY ----"
    r"|PuTTY-User-Key-File-[23]:)"
)

FORBIDDEN_BASENAME_PATTERNS: tuple[re.Pattern[str], ...] = (
    re.compile(r"^\.env(?:\.[^/]*)*$", re.IGNORECASE),
    re.compile(
        r"^(?:auth\.json|credentials\.json|secrets\.json"
        r"|service[-_]account\.json|wp-config\.php"
        r"|\.git-credentials|\.npmrc|\.netrc|\.htpasswd|htpasswd"
        r"|\.pgpass|\.my\.cnf)(?:\.[^/]*)*$",
        re.IGNORECASE,
    ),
    re.compile(
        r"^id_(?:rsa|dsa|ecdsa|ed25519)(?:[._-][^/]*)*$",
        re.IGNORECASE,
    ),
    re.compile(
        r"\.(?:pem|key|p12|pfx|pkcs12|p8|pk8|jks|keystore|kdbx|ppk"
        r"|db|sqlite|sqlite3)(?:-(?:wal|shm))?(?:\.[^/]*)?$",
        re.IGNORECASE,
    ),
    re.compile(r"^(?:\.dev\.vars|CLAUDE\.local\.md)$", re.IGNORECASE),
)

FORBIDDEN_PATH_PATTERNS: tuple[re.Pattern[str], ...] = (
    re.compile(
        r"(?:^|/)(?:\.aws/credentials|\.docker/config\.json)(?:\.[^/]*)*$",
        re.IGNORECASE,
    ),
    re.compile(r"(?:^|/)\.claude(?:/|$)", re.IGNORECASE),
    re.compile(r"^android-app/PLAY-REVIEW\.md$", re.IGNORECASE),
)

LOCAL_PATH_PATTERNS: tuple[re.Pattern[str], ...] = (
    re.compile(r"(?<![A-Za-z0-9_.:-])/(?:Users|home)/[^\s'\"`<>()\[\]{},;]+"),
    re.compile(
        r"(?<![A-Za-z0-9_])[A-Za-z]:(?:\\\\|\\|/)Users(?:\\\\|\\|/)[^\s'\"`<>()\[\]{},;]+",
        re.IGNORECASE,
    ),
)

POLICY_PLACEHOLDER_PATH_RE = re.compile(
    r"^/(?:Users|home)/(?:…|\.\.\.)/?$"
)

# Emscripten writes this made-up home folder into every library it builds, such as PDF.js.
LIBRARY_PLACEHOLDER_PATHS: frozenset[str] = frozenset({"/home/web_user"})

PRIVATE_KEY_ALLOWLIST_PATHS: frozenset[str] = frozenset(
    {
        "scripts/check_privacy_guardrails.py",
        "scripts/test_check_privacy_guardrails.py",
        "wordpress-plugin/clm-overseer-suite/bin/inspect-zip.php",
        "wordpress-plugin/clm-overseer-suite/bin/build-zip.sh",
    }
)

LOCAL_PATH_ALLOWLIST_FILES: frozenset[str] = frozenset(
    {
        "scripts/check_privacy_guardrails.py",
        "scripts/test_check_privacy_guardrails.py",
    }
)

GITHUB_NOREPLY_EMAIL_RE = re.compile(
    r"^[^\s@]+@users\.noreply\.github\.com$",
    re.IGNORECASE,
)

ALLOWED_NOREPLY_EMAILS: frozenset[str] = frozenset(
    {
        "noreply@anthropic.com",
        "noreply@github.com",
    }
)

EMAIL_FIX_COMMAND = (
    'git config user.email "<id>+<username>@users.noreply.github.com"'
)

HUNK_HEADER_RE = re.compile(r"^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@")


@dataclass(frozen=True)
class Violation:
    rule: str
    location: str
    message: str
    fix: str


class GitCommandError(RuntimeError):
    """Raised when a required Git subprocess fails."""


def _normalize_repo_path(path: str) -> str:
    normalized = path.replace("\\", "/")
    while normalized.startswith("./"):
        normalized = normalized[2:]
    return normalized.lstrip("/")


def is_forbidden_filename(path: str) -> bool:
    normalized = _normalize_repo_path(path)
    if not normalized:
        return False
    basename = PurePosixPath(normalized).name
    if any(pattern.search(basename) for pattern in FORBIDDEN_BASENAME_PATTERNS):
        return True
    if any(pattern.search(normalized) for pattern in FORBIDDEN_PATH_PATTERNS):
        return True
    return False


def is_allowed_email(email: str) -> bool:
    cleaned = email.strip()
    if not cleaned:
        return False
    if GITHUB_NOREPLY_EMAIL_RE.match(cleaned):
        return True
    return cleaned.lower() in ALLOWED_NOREPLY_EMAILS


def _is_allowlisted_local_path(rel_path: str, matched_text: str) -> bool:
    if matched_text in LIBRARY_PLACEHOLDER_PATHS:
        return True
    normalized = _normalize_repo_path(rel_path)
    if normalized in LOCAL_PATH_ALLOWLIST_FILES:
        return True
    if normalized == "AGENTS.md" and POLICY_PLACEHOLDER_PATH_RE.match(matched_text):
        return True
    return False


def _is_allowlisted_private_key(rel_path: str) -> bool:
    return _normalize_repo_path(rel_path) in PRIVATE_KEY_ALLOWLIST_PATHS


def scan_line(rel_path: str, line_number: int, line: str) -> list[Violation]:
    violations: list[Violation] = []
    normalized = _normalize_repo_path(rel_path)
    location = f"{normalized}:{line_number}"

    if not _is_allowlisted_private_key(normalized):
        key_match = PRIVATE_KEY_HEADER_RE.search(line)
        if key_match is not None:
            violations.append(
                Violation(
                    rule="private-key-header",
                    location=location,
                    message="Detected a private key header in file content.",
                    fix="Remove the private key material and rotate any exposed key before committing.",
                )
            )

    for pattern in LOCAL_PATH_PATTERNS:
        for match in pattern.finditer(line):
            matched_text = match.group(0)
            if _is_allowlisted_local_path(normalized, matched_text):
                continue
            violations.append(
                Violation(
                    rule="local-machine-path",
                    location=location,
                    message=f"Detected local filesystem path '{matched_text}'.",
                    fix="Replace local machine paths with repository-relative paths or generic placeholders.",
                )
            )

    return violations


def scan_filenames(paths: Iterable[str]) -> list[Violation]:
    violations: list[Violation] = []
    seen: set[str] = set()
    for raw_path in paths:
        normalized = _normalize_repo_path(raw_path)
        if not normalized or normalized in seen:
            continue
        seen.add(normalized)
        if is_forbidden_filename(normalized):
            violations.append(
                Violation(
                    rule="forbidden-filename",
                    location=normalized,
                    message=f"Forbidden secret, credential, keystore, or database filename '{normalized}'.",
                    fix="Unstage and remove this file from Git tracking (keep secrets out of the repository).",
                )
            )
    return violations


def parse_unified_diff_added_lines(diff_text: str) -> list[tuple[str, int, str]]:
    """Extract (relative_path, new_line_number, line_content) for added lines."""
    added: list[tuple[str, int, str]] = []
    current_path: str | None = None
    current_line = 0

    for raw_line in diff_text.splitlines():
        if raw_line.startswith("diff --git "):
            current_path = None
            current_line = 0
            continue
        if raw_line.startswith("+++ "):
            target = raw_line[4:]
            if target == "/dev/null":
                current_path = None
            elif target.startswith("b/"):
                current_path = _normalize_repo_path(target[2:])
            else:
                current_path = _normalize_repo_path(target)
            continue
        if raw_line.startswith("@@ "):
            match = HUNK_HEADER_RE.match(raw_line)
            if match is not None:
                current_line = int(match.group(1))
            continue
        if current_path is None:
            continue
        if raw_line.startswith("+") and not raw_line.startswith("+++"):
            added.append((current_path, current_line, raw_line[1:]))
            current_line += 1
        elif raw_line.startswith(" "):
            current_line += 1

    return added


def scan_diff_text(diff_text: str) -> list[Violation]:
    violations: list[Violation] = []
    for rel_path, line_number, line in parse_unified_diff_added_lines(diff_text):
        violations.extend(scan_line(rel_path, line_number, line))
    return violations


def validate_commit_emails(
    commits: Sequence[tuple[str, str, str]],
) -> list[Violation]:
    # The address itself stays out of the message: the CI log is public.
    violations: list[Violation] = []
    for commit_sha, author_email, committer_email in commits:
        short_sha = commit_sha[:12]
        if not is_allowed_email(author_email):
            violations.append(
                Violation(
                    rule="commit-email",
                    location=f"commit {short_sha} (author)",
                    message="Commit author email is not an approved GitHub no-reply address.",
                    fix=f"Set your Git email with: {EMAIL_FIX_COMMAND}",
                )
            )
        if not is_allowed_email(committer_email):
            violations.append(
                Violation(
                    rule="commit-email",
                    location=f"commit {short_sha} (committer)",
                    message="Commit committer email is not an approved GitHub no-reply address.",
                    fix=f"Set your Git email with: {EMAIL_FIX_COMMAND}",
                )
            )
    return violations


def _run_git(
    args: Sequence[str],
    repo_root: Path,
    *,
    allow_nonzero: bool = False,
) -> subprocess.CompletedProcess[bytes]:
    command = ["git", "-c", "core.quotepath=false", *args]
    result = subprocess.run(
        command,
        cwd=repo_root,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0 and not allow_nonzero:
        stderr = result.stderr.decode("utf-8", errors="replace").strip()
        raise GitCommandError(
            f"Git command failed ({' '.join(command)}): {stderr or f'exit {result.returncode}'}"
        )
    return result


def resolve_repo_root(start_dir: Path | None = None) -> Path:
    cwd = start_dir or Path.cwd()
    result = subprocess.run(
        ["git", "rev-parse", "--show-toplevel"],
        cwd=cwd,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        stderr = result.stderr.decode("utf-8", errors="replace").strip()
        raise GitCommandError(
            f"Not inside a Git repository: {stderr or f'exit {result.returncode}'}"
        )
    return Path(result.stdout.decode("utf-8", errors="replace").strip())


def _parse_nul_paths(payload: bytes) -> list[str]:
    if not payload:
        return []
    return [
        entry.decode("utf-8", errors="replace")
        for entry in payload.split(b"\x00")
        if entry
    ]


def check_local_user_email(
    repo_root: Path,
    env: dict[str, str] | None = None,
) -> list[Violation]:
    effective_env = os.environ if env is None else env
    configured_result = _run_git(
        ["config", "--get", "user.email"],
        repo_root,
        allow_nonzero=True,
    )
    configured_email = (
        configured_result.stdout.decode("utf-8", errors="replace").strip()
        if configured_result.returncode == 0
        else ""
    )

    identities: list[tuple[str, str]] = []
    author_env = effective_env.get("GIT_AUTHOR_EMAIL")
    committer_env = effective_env.get("GIT_COMMITTER_EMAIL")
    if author_env is not None:
        identities.append(("GIT_AUTHOR_EMAIL", author_env.strip()))
    if committer_env is not None:
        identities.append(("GIT_COMMITTER_EMAIL", committer_env.strip()))
    if author_env is None or committer_env is None:
        identities.append(("git config user.email", configured_email))

    violations: list[Violation] = []
    for source, email in identities:
        if not is_allowed_email(email):
            display = email if email else "<unset>"
            violations.append(
                Violation(
                    rule="commit-email",
                    location=source,
                    message=f"Configured commit email '{display}' is not an approved GitHub no-reply address.",
                    fix=f"Set your Git email with: {EMAIL_FIX_COMMAND}",
                )
            )
    return violations


def check_staged(
    repo_root: Path,
    *,
    check_email: bool = True,
) -> list[Violation]:
    violations: list[Violation] = []

    names_result = _run_git(
        ["diff", "--cached", "--name-only", "-z", "--diff-filter=ACMR"],
        repo_root,
    )
    violations.extend(scan_filenames(_parse_nul_paths(names_result.stdout)))

    diff_result = _run_git(
        [
            "diff",
            "--cached",
            "--no-color",
            "--unified=0",
            "--diff-filter=ACMR",
        ],
        repo_root,
    )
    diff_text = diff_result.stdout.decode("utf-8", errors="replace")
    violations.extend(scan_diff_text(diff_text))

    if check_email:
        violations.extend(check_local_user_email(repo_root))

    return violations


def check_working_tree(repo_root: Path) -> list[Violation]:
    violations: list[Violation] = []
    files_result = _run_git(["ls-files", "-z"], repo_root)
    rel_paths = _parse_nul_paths(files_result.stdout)

    violations.extend(scan_filenames(rel_paths))

    for rel_path in rel_paths:
        full_path = repo_root / rel_path
        if full_path.is_symlink() or not full_path.is_file():
            continue
        raw_bytes = full_path.read_bytes()
        if b"\x00" in raw_bytes:
            continue
        text = raw_bytes.decode("utf-8", errors="replace")
        for line_number, line in enumerate(text.splitlines(), start=1):
            violations.extend(scan_line(rel_path, line_number, line))

    return violations


def _read_commit_identities(
    repo_root: Path,
    rev_spec: Sequence[str],
) -> list[tuple[str, str, str]]:
    log_result = _run_git(
        ["log", "--format=%H%x1f%ae%x1f%ce", *rev_spec],
        repo_root,
    )
    commits: list[tuple[str, str, str]] = []
    for raw_line in log_result.stdout.decode("utf-8", errors="replace").splitlines():
        if not raw_line:
            continue
        parts = raw_line.split("\x1f")
        if len(parts) != 3:
            raise GitCommandError(f"Unexpected git log format output: {raw_line!r}")
        commits.append((parts[0], parts[1], parts[2]))
    return commits


def check_commit_range(
    repo_root: Path,
    commit_range: str,
    *,
    check_email: bool = True,
) -> list[Violation]:
    violations: list[Violation] = []

    names_result = _run_git(
        ["diff", "--name-only", "-z", "--diff-filter=ACMR", commit_range],
        repo_root,
    )
    violations.extend(scan_filenames(_parse_nul_paths(names_result.stdout)))

    diff_result = _run_git(
        ["diff", "--no-color", "--unified=0", "--diff-filter=ACMR", commit_range],
        repo_root,
    )
    diff_text = diff_result.stdout.decode("utf-8", errors="replace")
    violations.extend(scan_diff_text(diff_text))

    if check_email:
        log_range = commit_range.replace("...", "..")
        commits = _read_commit_identities(repo_root, [log_range])
        violations.extend(validate_commit_emails(commits))

    return violations


def check_single_commit_email(repo_root: Path, rev: str) -> list[Violation]:
    commits = _read_commit_identities(repo_root, ["-n", "1", rev])
    return validate_commit_emails(commits)


def format_violations(violations: Sequence[Violation]) -> str:
    lines = [
        f"Privacy guardrail check failed with {len(violations)} violation(s):",
    ]
    for violation in violations:
        lines.append(
            f"- [{violation.rule}] {violation.location}: {violation.message}"
        )
        lines.append(f"  Fix: {violation.fix}")
    return "\n".join(lines)


def build_argument_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        description=(
            "Scan staged diffs, tracked working-tree files, or a Git commit range "
            "for private keys, forbidden filenames, local machine paths, and "
            "non-noreply commit email addresses."
        )
    )
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument(
        "--staged",
        action="store_true",
        help="Scan staged Git changes and verify local Git commit email configuration.",
    )
    mode.add_argument(
        "--working-tree",
        action="store_true",
        help="Scan all tracked files in the working tree.",
    )
    mode.add_argument(
        "--commit-range",
        metavar="RANGE",
        help="Scan diff and commit emails for a Git commit range (for example base..head).",
    )
    parser.add_argument(
        "--check-commit",
        metavar="REV",
        help="Also verify the author and committer email of a single commit (for example HEAD).",
    )
    parser.add_argument(
        "--repo-root",
        type=Path,
        default=None,
        help="Optional path to the Git repository root (defaults to current repository).",
    )
    return parser


def main(argv: Sequence[str] | None = None) -> int:
    parser = build_argument_parser()
    args = parser.parse_args(argv)

    try:
        repo_root = (
            args.repo_root.resolve()
            if args.repo_root is not None
            else resolve_repo_root()
        )
        violations: list[Violation] = []
        if args.staged:
            violations.extend(check_staged(repo_root, check_email=True))
        elif args.working_tree:
            violations.extend(check_working_tree(repo_root))
        elif args.commit_range:
            violations.extend(
                check_commit_range(repo_root, args.commit_range, check_email=True)
            )

        if args.check_commit:
            violations.extend(check_single_commit_email(repo_root, args.check_commit))
    except GitCommandError as error:
        print(f"Privacy guardrail error: {error}", file=sys.stderr)
        return 2

    if violations:
        print(format_violations(violations), file=sys.stderr)
        return 1

    print("Privacy guardrail check passed.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
