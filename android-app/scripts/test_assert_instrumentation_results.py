import re
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory
from typing import Callable

from assert_instrumentation_results import (
    API31_EXECUTED_TESTS,
    EXPECTED_API31_PASSED_TESTS,
    EXPECTED_TOTAL_TESTS,
    REQUIRED_SUITE,
    REQUIRED_TESTS,
    _clear_stale_result_files,
    _describe_failures,
    _verify_result_files,
    _wait_for_result_files,
    verify_results,
)


class FakeClock:
    def __init__(self, on_sleep: Callable[[float], None] | None = None) -> None:
        self.current = 0.0
        self.sleep_calls: list[float] = []
        self.on_sleep = on_sleep

    def monotonic(self) -> float:
        return self.current

    def sleep(self, delay: float) -> None:
        self.sleep_calls.append(delay)
        self.current += delay
        if self.on_sleep:
            self.on_sleep(self.current)


class InstrumentationResultVerificationTest(unittest.TestCase):
    @staticmethod
    def discover_android_test_methods() -> set[tuple[str, str]]:
        source_root = (
            Path(__file__).resolve().parents[1]
            / "app"
            / "src"
            / "androidTest"
            / "java"
        )
        discovered: set[tuple[str, str]] = set()
        for source_path in sorted(source_root.rglob("*.kt")):
            source = source_path.read_text(encoding="utf-8")
            if "@Test" not in source:
                continue
            package_match = re.search(
                r"(?m)^package\s+([A-Za-z_][A-Za-z0-9_.]*)\s*$",
                source,
            )
            class_matches = re.findall(
                r"(?m)^(?:public\s+|internal\s+)?class\s+"
                r"([A-Za-z_][A-Za-z0-9_]*)\b",
                source,
            )
            if package_match is None or len(class_matches) != 1:
                raise AssertionError(
                    f"{source_path} must declare one package and one test class."
                )
            test_matches = re.findall(
                r"(?m)^\s*@Test(?:\([^\n]*\))?\s*\n"
                r"(?:\s*@[A-Za-z_][^\n]*\n)*"
                r"\s*fun\s+(?:([A-Za-z_][A-Za-z0-9_]*)|`([^`]+)`)\s*\(",
                source,
            )
            annotation_count = len(
                re.findall(
                    r"(?m)^\s*@Test(?:\([^\n]*\))?\s*(?://[^\n]*)?$",
                    source,
                )
            )
            if annotation_count != len(test_matches):
                raise AssertionError(
                    f"Could not identify every @Test method in {source_path}."
                )
            suite_name = f"{package_match.group(1)}.{class_matches[0]}"
            for identifier_name, backtick_name in test_matches:
                test_name = identifier_name or backtick_name
                key = (suite_name, test_name)
                if key in discovered:
                    raise AssertionError(f"Duplicate Android test method: {key}.")
                discovered.add(key)
        return discovered

    def test_emulator_workflow_keeps_verifier_commands_on_single_lines(self) -> None:
        workflow = (
            Path(__file__).resolve().parents[2]
            / ".github"
            / "workflows"
            / "android-app.yml"
        ).read_text(encoding="utf-8")
        verifier_lines = [
            line.strip()
            for line in workflow.splitlines()
            if "scripts/assert_instrumentation_results.py" in line
        ]
        results_path = "app/build/outputs/androidTest-results/connected/debug"

        self.assertEqual(
            [
                f"python3 scripts/assert_instrumentation_results.py --clear-stale-results {results_path}",
                f"python3 scripts/assert_instrumentation_results.py --mode api31 {results_path}",
                f"run: python3 scripts/assert_instrumentation_results.py --list-failures {results_path}",
                f"python3 scripts/assert_instrumentation_results.py --clear-stale-results {results_path}",
                f"python3 scripts/assert_instrumentation_results.py --mode api35 {results_path}",
                f"run: python3 scripts/assert_instrumentation_results.py --list-failures {results_path}",
                f"python3 scripts/assert_instrumentation_results.py --clear-stale-results {results_path}",
                f"python3 scripts/assert_instrumentation_results.py --mode api37 {results_path}",
                f"run: python3 scripts/assert_instrumentation_results.py --list-failures {results_path}",
            ],
            verifier_lines,
            "The pinned emulator runner executes each physical script line separately.",
        )

    def test_every_emulator_job_names_its_failed_tests(self) -> None:
        workflow = (
            Path(__file__).resolve().parents[2] / ".github/workflows/android-app.yml"
        ).read_text(encoding="utf-8")
        runs = workflow.count("./gradlew --no-daemon --stacktrace connectedDebugAndroidTest")
        named = workflow.count(
            "        if: failure()\n"
            "        run: python3 scripts/assert_instrumentation_results.py --list-failures "
            "app/build/outputs/androidTest-results/connected/debug\n"
        )
        self.assertEqual(3, runs)
        self.assertEqual(runs, named)

    def test_failed_tests_are_named_with_the_start_of_their_error(self) -> None:
        with TemporaryDirectory() as directory:
            results = Path(directory)
            self.assertIn("is empty", _describe_failures(results))
            (results / "TEST-emulator.xml").write_text(
                '<testsuite name="ExampleSuite" tests="3" failures="1" errors="1">'
                '<testcase name="works" classname="example.ExampleTest"/>'
                '<testcase name="breaks" classname="example.ExampleTest">'
                "<failure>java.lang.AssertionError: too narrow\nat example.ExampleTest.breaks(ExampleTest.kt:7)</failure>"
                "</testcase>"
                '<testcase name="stops"><error message="process crashed"/></testcase>'
                "</testsuite>",
                encoding="utf-8",
            )
            described = _describe_failures(results)
        self.assertTrue(described.startswith("2 failed test(s):"))
        self.assertIn(
            "FAILED example.ExampleTest.breaks\n"
            "  java.lang.AssertionError: too narrow\n"
            "  at example.ExampleTest.breaks(ExampleTest.kt:7)",
            described,
        )
        self.assertIn("FAILED ExampleSuite.stops\n  process crashed", described)
        self.assertNotIn("works", described)

    def test_android17_uses_compatible_espresso_pair(self) -> None:
        build_script = (
            Path(__file__).resolve().parents[1] / "app" / "build.gradle.kts"
        ).read_text(encoding="utf-8")

        self.assertIn(
            'androidTestImplementation("androidx.test.espresso:espresso-core:3.7.0")',
            build_script,
        )

    def test_release_signing_uses_the_supported_build_features_api(self) -> None:
        build_script = (
            Path(__file__).resolve().parents[1] / "app" / "build.gradle.kts"
        ).read_text(encoding="utf-8")

        self.assertIn("BuildFeaturesAccess", build_script)
        self.assertIn("configurationCache.active.get()", build_script)
        self.assertNotIn("isConfigurationCacheRequested", build_script)
        guard = build_script.index("if (releaseSigningRequired && configurationCacheActive)")
        first_secret = build_script.index('environmentValue("CA_ANDROID_KEYSTORE_PASSWORD")')
        self.assertLess(guard, first_secret)
        self.assertIn(
            'if (configurationCacheActive) null else environmentValue('
            '"CA_ANDROID_KEYSTORE_PASSWORD")',
            build_script,
        )
        self.assertIn(
            'androidTestImplementation('
            '"androidx.test.espresso:espresso-idling-resource:3.7.0")',
            build_script,
        )

    def test_target_os_launch_smoke_is_bounded_and_gates_release(self) -> None:
        workflow = (
            Path(__file__).resolve().parents[2]
            / ".github"
            / "workflows"
            / "android-app.yml"
        ).read_text(encoding="utf-8")

        target_os_match = re.search(
            r"(?ms)^  target-os-launch:\n(?P<body>.*?)"
            r"(?=^  [a-z][a-z0-9-]*:\n|\Z)",
            workflow,
        )
        self.assertIsNotNone(target_os_match)
        target_os_job = target_os_match.group("body")
        smoke_script = (
            Path(__file__).resolve().parent / "run_target_os_launch_smoke.sh"
        ).read_text(encoding="utf-8")

        self.assertIn("api-level: '37.0'", target_os_job)
        self.assertIn("target: google_apis", target_os_job)
        self.assertIn("bash scripts/run_target_os_launch_smoke.sh", target_os_job)
        self.assertIn(
            "./gradlew --no-daemon --stacktrace connectedDebugAndroidTest",
            target_os_job,
        )
        self.assertIn(
            "scripts/assert_instrumentation_results.py --mode api37",
            target_os_job,
        )
        self.assertNotIn("adb shell am instrument", target_os_job)
        # APKs are built before the emulator boots; the emulator script only
        # installs and runs them through connectedDebugAndroidTest.
        self.assertIn(
            "./gradlew --no-daemon --stacktrace assembleDebug assembleDebugAndroidTest",
            target_os_job,
        )
        self.assertIn("adb install -r app/build/outputs/apk/debug/app-debug.apk", smoke_script)
        self.assertIn("adb shell am start -W -n", smoke_script)
        self.assertIn("'Status: ok'", smoke_script)
        self.assertIn("topResumedActivity=", smoke_script)
        self.assertIn("uiautomator dump", smoke_script)
        self.assertIn('package=\\"${package_name}\\"', smoke_script)
        self.assertIn('text=\"Congregation Assistant\"', smoke_script)
        self.assertIn('text=\"Scan pairing QR code\"', smoke_script)
        self.assertIn("FATAL EXCEPTION", smoke_script)
        self.assertNotIn("androidTest", smoke_script)
        self.assertNotIn("am instrument", smoke_script)

        distributable_match = re.search(
            r"(?ms)^  distributable:\n(?P<body>.*?)"
            r"(?=^  [a-z][a-z0-9-]*:\n|\Z)",
            workflow,
        )
        self.assertIsNotNone(distributable_match)
        self.assertIn(
            "needs: [quality, accessibility, credential-boundary, "
            "target-os-launch]",
            distributable_match.group("body"),
        )

    def test_expected_matrix_counts_are_pinned(self) -> None:
        noncredential = sum(len(names) for names in API31_EXECUTED_TESTS.values())
        self.assertEqual(EXPECTED_API31_PASSED_TESTS, noncredential)
        self.assertEqual(EXPECTED_TOTAL_TESTS, noncredential + len(REQUIRED_TESTS))

    def test_expected_matrix_matches_android_test_sources(self) -> None:
        configured_api31 = {
            (suite_name, test_name)
            for suite_name, test_names in API31_EXECUTED_TESTS.items()
            for test_name in test_names
        }
        configured_credentials = {
            (REQUIRED_SUITE, test_name) for test_name in REQUIRED_TESTS
        }
        discovered = self.discover_android_test_methods()

        self.assertNotIn(REQUIRED_SUITE, API31_EXECUTED_TESTS)
        self.assertEqual(
            configured_credentials,
            {key for key in discovered if key[0] == REQUIRED_SUITE},
        )
        self.assertEqual(
            configured_api31,
            {key for key in discovered if key[0] != REQUIRED_SUITE},
        )
        self.assertEqual(discovered, configured_api31 | configured_credentials)

    def test_stale_xml_is_cleared_before_accepting_current_run(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            self.write_matrix_result(directory, mode="api31")
            stale_result = directory / "TEST-device.xml"
            device_directory = directory / "test-device"
            device_directory.mkdir()
            protobuf = device_directory / "test-result.pb"
            protobuf.write_bytes(b"current-run-protobuf-will-be-overwritten")

            self.assertEqual([stale_result], _clear_stale_result_files(directory))
            self.assertFalse(stale_result.exists())
            self.assertTrue(protobuf.exists())

            self.write_matrix_result(directory, mode="api35")
            clock = FakeClock()
            published_results = _wait_for_result_files(
                directory,
                timeout_seconds=1,
                poll_seconds=0.25,
                settle_seconds=0.5,
                monotonic=clock.monotonic,
                sleep=clock.sleep,
            )

            _verify_result_files(published_results, "api35")
            self.assertEqual([stale_result], [path for path, _ in published_results])

    def test_waits_through_multiple_empty_polls_before_publication(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)

            def publish_after_two_polls(_now: float) -> None:
                if len(clock.sleep_calls) == 2:
                    self.write_matrix_result(directory, mode="api35")

            clock = FakeClock(publish_after_two_polls)
            published_results = _wait_for_result_files(
                directory,
                timeout_seconds=2,
                poll_seconds=0.25,
                settle_seconds=0.5,
                monotonic=clock.monotonic,
                sleep=clock.sleep,
            )

            _verify_result_files(published_results, "api35")
            self.assertEqual([0.25, 0.25, 0.25, 0.25], clock.sleep_calls)

    def test_partial_xml_retries_until_complete_and_uses_stable_bytes(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            result_file = directory / "TEST-device.xml"
            result_file.write_text("<testsuites", encoding="utf-8")

            def complete_after_first_poll(_now: float) -> None:
                if len(clock.sleep_calls) == 1:
                    self.write_matrix_result(directory, mode="api35")

            clock = FakeClock(complete_after_first_poll)
            published_results = _wait_for_result_files(
                directory,
                timeout_seconds=1,
                poll_seconds=0.25,
                settle_seconds=0.5,
                monotonic=clock.monotonic,
                sleep=clock.sleep,
            )

            # Verification consumes the immutable bytes that were observed as
            # stable, not a mutable path that AGP could still replace.
            result_file.write_text("<broken", encoding="utf-8")
            _verify_result_files(published_results, "api35")
            self.assertEqual([0.25, 0.25, 0.25], clock.sleep_calls)

    def test_late_duplicate_xml_joins_stable_snapshot_and_is_rejected(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            self.write_matrix_result(directory, mode="api35")
            first_result = directory / "TEST-device.xml"
            late_result = directory / "TEST-late-device.xml"

            def publish_late_duplicate(_now: float) -> None:
                if len(clock.sleep_calls) == 1:
                    late_result.write_bytes(first_result.read_bytes())

            clock = FakeClock(publish_late_duplicate)
            published_results = _wait_for_result_files(
                directory,
                timeout_seconds=2,
                poll_seconds=0.25,
                settle_seconds=0.5,
                monotonic=clock.monotonic,
                sleep=clock.sleep,
            )

            self.assertEqual(
                [first_result, late_result],
                [path for path, _ in published_results],
            )
            with self.assertRaisesRegex(ValueError, "duplicate"):
                _verify_result_files(published_results, "api35")

    def test_publication_wait_obeys_strict_deadline_and_reports_artifacts(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            device_directory = directory / "test-device"
            device_directory.mkdir()
            (device_directory / "test-result.pb").write_bytes(b"protobuf")
            clock = FakeClock()

            with self.assertRaisesRegex(
                ValueError,
                r"within 0\.625 seconds.*test-device/test-result\.pb",
            ):
                _wait_for_result_files(
                    directory,
                    timeout_seconds=0.625,
                    poll_seconds=0.25,
                    settle_seconds=0.5,
                    monotonic=clock.monotonic,
                    sleep=clock.sleep,
                )

            self.assertEqual([0.25, 0.25, 0.125], clock.sleep_calls)
            self.assertEqual(0.625, clock.current)

    def write_result(
        self,
        directory: Path,
        *,
        test_names: tuple[str, ...] = tuple(sorted(REQUIRED_TESTS)),
        skipped: int = 0,
        suite_name: str = REQUIRED_SUITE,
    ) -> None:
        testcases = "".join(
            f'<testcase classname="{suite_name}" name="{name}" />'
            for name in test_names
        )
        (directory / "TEST-device.xml").write_text(
            (
                f'<testsuites tests="{len(test_names)}" failures="0" errors="0" '
                f'skipped="{skipped}">'
                f'<testsuite name="{suite_name}" tests="{len(test_names)}" '
                f'failures="0" errors="0" skipped="{skipped}">'
                f"{testcases}</testsuite>"
                "</testsuites>"
            ),
            encoding="utf-8",
        )

    def write_matrix_result(
        self,
        directory: Path,
        *,
        mode: str,
        outcome_mutations: dict[tuple[str, str], str] | None = None,
        replacement: tuple[tuple[str, str], tuple[str, str]] | None = None,
        omitted: tuple[str, str] | None = None,
        duplicate: tuple[str, str] | None = None,
    ) -> None:
        outcomes = {
            (REQUIRED_SUITE, name): (
                "passed" if mode in {"api35", "api37"} else "skipped"
            )
            for name in REQUIRED_TESTS
        }
        outcomes.update(
            {
                (suite_name, name): "passed"
                for suite_name, names in API31_EXECUTED_TESTS.items()
                for name in names
            }
        )
        if outcome_mutations:
            outcomes.update(outcome_mutations)
        if replacement:
            old, new = replacement
            outcomes[new] = outcomes.pop(old)
        if omitted:
            outcomes.pop(omitted)

        suites: list[str] = []
        for suite_name in sorted({suite for suite, _name in outcomes}):
            tests = [
                (name, outcome)
                for (suite, name), outcome in outcomes.items()
                if suite == suite_name
            ]
            testcases = "".join(
                (
                    f'<testcase classname="{suite_name}" name="{name}">'
                    f"{'<skipped />' if outcome == 'skipped' else ''}"
                    "</testcase>"
                )
                for name, outcome in sorted(tests)
            )
            if duplicate and duplicate[0] == suite_name:
                testcases += (
                    f'<testcase classname="{suite_name}" '
                    f'name="{duplicate[1]}" />'
                )
            skipped = sum(outcome == "skipped" for _name, outcome in tests)
            suites.append(
                f'<testsuite name="{suite_name}" tests="{len(tests)}" '
                f'failures="0" errors="0" skipped="{skipped}">'
                f"{testcases}</testsuite>"
            )
        total = len(outcomes) + (1 if duplicate else 0)
        skipped = sum(outcome == "skipped" for outcome in outcomes.values())
        (directory / "TEST-device.xml").write_text(
            (
                f'<testsuites tests="{total}" failures="0" errors="0" '
                f'skipped="{skipped}">{"".join(suites)}</testsuites>'
            ),
            encoding="utf-8",
        )

    def test_api35_accepts_the_exact_complete_matrix(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            self.write_matrix_result(directory, mode="api35")
            verify_results(directory)

    def test_api37_accepts_the_exact_complete_matrix(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            self.write_matrix_result(directory, mode="api37")
            verify_results(directory, "api37")

    def test_rejects_a_skipped_credential_suite(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            credential = (REQUIRED_SUITE, sorted(REQUIRED_TESTS)[0])
            self.write_matrix_result(
                directory,
                mode="api35",
                outcome_mutations={credential: "skipped"},
            )
            with self.assertRaisesRegex(ValueError, "skipped=1"):
                verify_results(directory)

    def test_rejects_results_without_the_credential_suite(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            self.write_result(directory, suite_name="AccessibilityLayoutTest")
            with self.assertRaisesRegex(ValueError, "exact test matrix"):
                verify_results(directory)

    def test_rejects_a_replaced_or_duplicate_credential_test(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            old = (REQUIRED_SUITE, sorted(REQUIRED_TESTS)[0])
            new = (REQUIRED_SUITE, "trivialReplacement")
            self.write_matrix_result(
                directory,
                mode="api35",
                replacement=(old, new),
            )
            with self.assertRaisesRegex(ValueError, "exact test matrix"):
                verify_results(directory)

    def test_api35_rejects_a_missing_noncredential_case(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            suite = (
                "za.org.congregationassistant.notifications."
                "ParticipantNotificationPreferencesTest"
            )
            omitted = (suite, sorted(API31_EXECUTED_TESTS[suite])[0])
            self.write_matrix_result(
                directory,
                mode="api35",
                omitted=omitted,
            )
            with self.assertRaisesRegex(ValueError, "missing"):
                verify_results(directory)

    def test_api35_rejects_a_replaced_noncredential_case(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            suite = "za.org.congregationassistant.ui.screens.AccessibilityLayoutTest"
            old = (suite, sorted(API31_EXECUTED_TESTS[suite])[0])
            new = (suite, "trivialReplacement")
            self.write_matrix_result(
                directory,
                mode="api35",
                replacement=(old, new),
            )
            with self.assertRaisesRegex(ValueError, "unexpected"):
                verify_results(directory)

    def test_api31_accepts_exact_minimum_sdk_outcomes(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            self.write_matrix_result(directory, mode="api31")
            verify_results(directory, "api31")

    def test_api31_rejects_an_accessibility_skip(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            accessibility_suite = (
                "za.org.congregationassistant.ui.screens.AccessibilityLayoutTest"
            )
            test_name = sorted(API31_EXECUTED_TESTS[accessibility_suite])[0]
            self.write_matrix_result(
                directory,
                mode="api31",
                outcome_mutations={(accessibility_suite, test_name): "skipped"},
            )
            with self.assertRaisesRegex(ValueError, "wrong_outcomes"):
                verify_results(directory, "api31")

    def test_api31_rejects_an_android15_only_test_that_no_longer_skips(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            test_name = sorted(REQUIRED_TESTS)[0]
            self.write_matrix_result(
                directory,
                mode="api31",
                outcome_mutations={(REQUIRED_SUITE, test_name): "passed"},
            )
            with self.assertRaisesRegex(ValueError, "wrong_outcomes"):
                verify_results(directory, "api31")

    def test_api31_rejects_a_replaced_notification_test(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            notification_suite = (
                "za.org.congregationassistant.notifications."
                "ParticipantNotificationPreferencesTest"
            )
            old = (notification_suite, sorted(API31_EXECUTED_TESTS[notification_suite])[0])
            new = (notification_suite, "trivialReplacement")
            self.write_matrix_result(
                directory,
                mode="api31",
                replacement=(old, new),
            )
            with self.assertRaisesRegex(ValueError, "unexpected"):
                verify_results(directory, "api31")

    def test_api31_rejects_a_duplicate_testcase(self) -> None:
        with TemporaryDirectory() as temporary:
            directory = Path(temporary)
            notification_suite = (
                "za.org.congregationassistant.notifications."
                "ParticipantNotificationPublisherPolicyTest"
            )
            duplicate = (
                notification_suite,
                next(iter(API31_EXECUTED_TESTS[notification_suite])),
            )
            self.write_matrix_result(
                directory,
                mode="api31",
                duplicate=duplicate,
            )
            with self.assertRaisesRegex(ValueError, "duplicate"):
                verify_results(directory, "api31")


if __name__ == "__main__":
    unittest.main()
