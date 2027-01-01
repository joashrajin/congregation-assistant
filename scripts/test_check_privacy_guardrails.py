"""Unit and integration tests for scripts/check_privacy_guardrails.py."""

from __future__ import annotations

import os
from pathlib import Path
import shutil
import subprocess
import sys
from tempfile import TemporaryDirectory
import unittest

import check_privacy_guardrails as guardrails


REPO_ROOT = Path(__file__).resolve().parents[1]
PRE_COMMIT_HOOK = REPO_ROOT / ".githooks" / "pre-commit"
CHECKER_SCRIPT = REPO_ROOT / "scripts" / "check_privacy_guardrails.py"


class PrivacyGuardrailsUnitTest(unittest.TestCase):
    def test_detects_all_private_key_headers(self) -> None:
        key_headers = (
            "-----BEGIN PRIVATE KEY-----",
            "-----BEGIN ENCRYPTED PRIVATE KEY-----",
            "-----BEGIN RSA PRIVATE KEY-----",
            "-----BEGIN EC PRIVATE KEY-----",
            "-----BEGIN OPENSSH PRIVATE KEY-----",
            "-----BEGIN PGP PRIVATE KEY BLOCK-----",
            "---- BEGIN SSH2 ENCRYPTED PRIVATE KEY ----",
            "PuTTY-User-Key-File-2: ssh-rsa",
            "PuTTY-User-Key-File-3: ssh-ed25519",
        )
        for header in key_headers:
            with self.subTest(header=header):
                violations = guardrails.scan_line("docs/example.txt", 12, header)
                self.assertEqual([v.rule for v in violations], ["private-key-header"])
                self.assertEqual(violations[0].location, "docs/example.txt:12")

    def test_detects_forbidden_secret_filenames(self) -> None:
        forbidden_paths = (
            ".env",
            ".env.local",
            "subdir/.env.production",
            "server.pem",
            "certs/private.key",
            "android-app/release.p12",
            "android-app/release.pfx",
            "android-app/release.jks",
            "android-app/upload.keystore",
            "secrets/app.db",
            "secrets/app.db-wal",
            "secrets/app.db-shm",
            "data/local.sqlite3",
            "credentials.json",
            "config/service_account.json",
            "config/service-account.json",
            "wordpress-plugin/wp-config.php",
            ".ssh/id_rsa",
            ".ssh/id_ed25519",
            ".aws/credentials",
            ".docker/config.json",
            ".dev.vars",
            "CLAUDE.local.md",
            ".claude/settings.json",
            "android-app/PLAY-REVIEW.md",
        )
        for path in forbidden_paths:
            with self.subTest(path=path):
                self.assertTrue(guardrails.is_forbidden_filename(path))

    def test_allows_clean_repository_filenames(self) -> None:
        clean_paths = (
            "README.md",
            "AGENTS.md",
            "contracts/fixtures/schedule.json",
            "scripts/check_privacy_guardrails.py",
            "android-app/app/build.gradle.kts",
            "wordpress-plugin/clm-overseer-suite/clm-overseer-suite.php",
            ".github/workflows/privacy-guardrails.yml",
        )
        for path in clean_paths:
            with self.subTest(path=path):
                self.assertFalse(guardrails.is_forbidden_filename(path))

    def test_detects_local_machine_paths_across_platforms(self) -> None:
        samples = (
            "path = '/Users/alice/project'",
            "home_dir = /home/bob/work/repo",
            r"win_path = C:\Users\carol\Documents\repo",
            "win_fwd = D:/Users/dave/src/app",
            r'json_path = "C:\\Users\\eve\\workspace"',
        )
        for sample in samples:
            with self.subTest(sample=sample):
                violations = guardrails.scan_line("docs/notes.md", 4, sample)
                self.assertEqual([v.rule for v in violations], ["local-machine-path"])
                self.assertEqual(violations[0].location, "docs/notes.md:4")

    def test_allowlists_policy_placeholders_in_agents_md_only(self) -> None:
        policy_line = "- a folder of somebody's computer (`/Users/…`, `/home/…`)."
        self.assertEqual(guardrails.scan_line("AGENTS.md", 16, policy_line), [])

        real_leak_in_agents = "See /Users/alice/project for notes."
        violations = guardrails.scan_line("AGENTS.md", 20, real_leak_in_agents)
        self.assertEqual([v.rule for v in violations], ["local-machine-path"])

    def test_allowlists_scanner_and_zip_inspector_fixtures(self) -> None:
        self.assertEqual(
            guardrails.scan_line(
                "wordpress-plugin/clm-overseer-suite/bin/build-zip.sh",
                366,
                "rsa-pem|-----BEGIN RSA PRIVATE KEY-----",
            ),
            [],
        )
        self.assertEqual(
            guardrails.scan_line(
                "scripts/test_check_privacy_guardrails.py",
                10,
                "path = '/Users/alice/project'",
            ),
            [],
        )

    def test_scan_diff_checks_only_added_lines_and_tracks_line_numbers(self) -> None:
        diff_text = "\n".join(
            [
                "diff --git a/docs/guide.md b/docs/guide.md",
                "index 1111111..2222222 100644",
                "--- a/docs/guide.md",
                "+++ b/docs/guide.md",
                "@@ -10,2 +10,2 @@",
                "-old = /Users/removed/path",
                "+clean = /app/project",
                "+leaked = /Users/alice/project",
            ]
        )
        violations = guardrails.scan_diff_text(diff_text)
        self.assertEqual(len(violations), 1)
        self.assertEqual(violations[0].rule, "local-machine-path")
        self.assertEqual(violations[0].location, "docs/guide.md:11")

    def test_email_validation_accepts_approved_noreply_addresses(self) -> None:
        valid_emails = (
            "16253818+joashrajin@users.noreply.github.com",
            "315546542+google-labs-stitch[bot]@users.noreply.github.com",
            "octocat@users.noreply.github.com",
            "OCTOCAT@USERS.NOREPLY.GITHUB.COM",
            "noreply@anthropic.com",
            "noreply@github.com",
        )
        for email in valid_emails:
            with self.subTest(email=email):
                self.assertTrue(guardrails.is_allowed_email(email))

    def test_email_validation_rejects_personal_and_empty_addresses(self) -> None:
        invalid_emails = (
            "",
            "   ",
            "alice@example.com",
            "bob@gmail.com",
            "@users.noreply.github.com",
            "alice@users.noreply.github.com.evil.test",
            "fake-noreply@anthropic.com",
        )
        for email in invalid_emails:
            with self.subTest(email=email):
                self.assertFalse(guardrails.is_allowed_email(email))

    def test_validate_commit_emails_checks_both_author_and_committer(self) -> None:
        violations = guardrails.validate_commit_emails(
            [
                (
                    "abcdef1234567890",
                    "alice@example.com",
                    "12345+alice@users.noreply.github.com",
                ),
                (
                    "1234567890abcdef",
                    "noreply@anthropic.com",
                    "bob@example.org",
                ),
            ]
        )
        self.assertEqual(len(violations), 2)
        self.assertEqual(violations[0].location, "commit abcdef123456 (author)")
        self.assertIn(guardrails.EMAIL_FIX_COMMAND, violations[0].fix)
        self.assertEqual(violations[1].location, "commit 1234567890ab (committer)")
        # The CI log is public, so the address is not repeated there.
        printed = guardrails.format_violations(violations)
        self.assertNotIn("alice@example.com", printed)
        self.assertNotIn("bob@example.org", printed)

    def test_made_up_home_folder_of_a_library_is_no_local_path(self) -> None:
        self.assertEqual(guardrails.scan_line("assets/lib.mjs", 1, 'HOME:"/home/web_user",PATH:"/"'), [])
        self.assertEqual(len(guardrails.scan_line("assets/lib.mjs", 1, 'HOME:"/home/web_user/alice"')), 1)


class PrivacyGuardrailsGitIntegrationTest(unittest.TestCase):
    def _init_temp_repo(
        self,
        temp_dir: Path,
        *,
        user_email: str = "12345+contributor@users.noreply.github.com",
    ) -> Path:
        repo = temp_dir / "repo"
        repo.mkdir()
        self._git(repo, "init")
        self._git(repo, "config", "user.name", "Test Contributor")
        self._git(repo, "config", "user.email", user_email)

        scripts_dir = repo / "scripts"
        scripts_dir.mkdir()
        shutil.copy2(CHECKER_SCRIPT, scripts_dir / "check_privacy_guardrails.py")

        hooks_dir = repo / ".githooks"
        hooks_dir.mkdir()
        hook_dst = hooks_dir / "pre-commit"
        shutil.copy2(PRE_COMMIT_HOOK, hook_dst)
        hook_dst.chmod(0o755)
        self._git(repo, "config", "core.hooksPath", ".githooks")

        (repo / "README.md").write_text("# Sample\n", encoding="utf-8")
        self._git(repo, "add", "README.md", "scripts/check_privacy_guardrails.py", ".githooks/pre-commit")
        self._git(repo, "commit", "-m", "Initial commit")
        return repo

    @staticmethod
    def _git(
        repo: Path,
        *args: str,
        env_overrides: dict[str, str] | None = None,
        check: bool = True,
    ) -> subprocess.CompletedProcess[str]:
        env = os.environ.copy()
        for key in ("GIT_AUTHOR_EMAIL", "GIT_COMMITTER_EMAIL", "GIT_AUTHOR_NAME", "GIT_COMMITTER_NAME"):
            env.pop(key, None)
        if env_overrides:
            env.update(env_overrides)
        return subprocess.run(
            ["git", *args],
            cwd=repo,
            env=env,
            capture_output=True,
            text=True,
            check=check,
        )

    def test_hooks_also_run_the_ones_already_in_the_git_folder(self) -> None:
        with TemporaryDirectory() as tmp:
            repo = self._init_temp_repo(Path(tmp))
            pre_push = repo / ".githooks" / "pre-push"
            shutil.copy2(PRE_COMMIT_HOOK.with_name("pre-push"), pre_push)
            own_hooks = repo / ".git" / "hooks"
            own_hooks.mkdir(exist_ok=True)
            for name in ("pre-commit", "pre-push"):
                hook = own_hooks / name
                hook.write_text(f"#!/bin/sh\necho 'own {name} says no' >&2\nexit 1\n", encoding="utf-8")
                hook.chmod(0o755)

            (repo / "note.txt").write_text("Nothing private.\n", encoding="utf-8")
            self._git(repo, "add", "note.txt")
            commit = self._git(repo, "commit", "-m", "Add a note", check=False)
            self.assertNotEqual(commit.returncode, 0)
            self.assertIn("own pre-commit says no", commit.stderr)

            target = Path(tmp) / "target.git"
            self._git(repo, "init", "--bare", str(target))
            push = self._git(repo, "push", str(target), "HEAD:refs/heads/main", check=False)
            self.assertNotEqual(push.returncode, 0)
            self.assertIn("own pre-push says no", push.stderr)

            (own_hooks / "pre-push").unlink()
            self._git(repo, "push", str(target), "HEAD:refs/heads/main")

    def test_pre_commit_hook_blocks_private_key_header(self) -> None:
        with TemporaryDirectory() as tmp:
            repo = self._init_temp_repo(Path(tmp))
            (repo / "leak.txt").write_text(
                "-----BEGIN RSA PRIVATE KEY-----\nplaceholder\n",
                encoding="utf-8",
            )
            self._git(repo, "add", "leak.txt")
            result = self._git(repo, "commit", "-m", "Add leak", check=False)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("private-key-header", result.stderr)
            self.assertIn("leak.txt:1", result.stderr)

    def test_pre_commit_hook_blocks_forbidden_pem_filename(self) -> None:
        with TemporaryDirectory() as tmp:
            repo = self._init_temp_repo(Path(tmp))
            (repo / "cert.pem").write_text("not even a key\n", encoding="utf-8")
            self._git(repo, "add", "cert.pem")
            result = self._git(repo, "commit", "-m", "Add pem", check=False)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("forbidden-filename", result.stderr)
            self.assertIn("cert.pem", result.stderr)

    def test_pre_commit_hook_blocks_local_machine_path(self) -> None:
        with TemporaryDirectory() as tmp:
            repo = self._init_temp_repo(Path(tmp))
            (repo / "notes.md").write_text(
                "Build at /Users/alice/project\n",
                encoding="utf-8",
            )
            self._git(repo, "add", "notes.md")
            result = self._git(repo, "commit", "-m", "Add local path", check=False)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("local-machine-path", result.stderr)
            self.assertIn("notes.md:1", result.stderr)

    def test_pre_commit_hook_blocks_personal_email_and_prints_fix_command(self) -> None:
        with TemporaryDirectory() as tmp:
            repo = self._init_temp_repo(Path(tmp))
            self._git(repo, "config", "user.email", "alice@example.com")
            (repo / "clean.txt").write_text("hello world\n", encoding="utf-8")
            self._git(repo, "add", "clean.txt")
            result = self._git(repo, "commit", "-m", "Clean change", check=False)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("commit-email", result.stderr)
            self.assertIn(guardrails.EMAIL_FIX_COMMAND, result.stderr)

    def test_pre_commit_hook_passes_on_clean_staged_change(self) -> None:
        with TemporaryDirectory() as tmp:
            repo = self._init_temp_repo(Path(tmp))
            (repo / "clean.txt").write_text("hello world\n", encoding="utf-8")
            self._git(repo, "add", "clean.txt")
            result = self._git(repo, "commit", "-m", "Clean change", check=False)
            self.assertEqual(result.returncode, 0, msg=result.stderr)

    def test_commit_range_catches_diff_and_email_violations(self) -> None:
        with TemporaryDirectory() as tmp:
            repo = self._init_temp_repo(Path(tmp))
            base_sha = self._git(repo, "rev-parse", "HEAD").stdout.strip()

            (repo / "bad.txt").write_text("path=/Users/alice/project\n", encoding="utf-8")
            self._git(repo, "add", "bad.txt")
            self._git(
                repo,
                "commit",
                "--no-verify",
                "-m",
                "Bypassed hook",
                env_overrides={
                    "GIT_AUTHOR_EMAIL": "alice@example.com",
                    "GIT_COMMITTER_EMAIL": "12345+contributor@users.noreply.github.com",
                },
            )
            head_sha = self._git(repo, "rev-parse", "HEAD").stdout.strip()

            result = subprocess.run(
                [
                    sys.executable,
                    str(CHECKER_SCRIPT),
                    "--repo-root",
                    str(repo),
                    "--commit-range",
                    f"{base_sha}..{head_sha}",
                ],
                capture_output=True,
                text=True,
                check=False,
            )
            self.assertEqual(result.returncode, 1)
            self.assertIn("local-machine-path", result.stderr)
            self.assertIn("commit-email", result.stderr)

    def test_repository_working_tree_has_no_false_positives(self) -> None:
        violations = guardrails.check_working_tree(REPO_ROOT)
        self.assertEqual(
            violations,
            [],
            msg=guardrails.format_violations(violations) if violations else "",
        )

    def test_pre_commit_hook_is_executable(self) -> None:
        self.assertTrue(PRE_COMMIT_HOOK.is_file())
        self.assertTrue(os.access(PRE_COMMIT_HOOK, os.X_OK))


if __name__ == "__main__":
    unittest.main()
