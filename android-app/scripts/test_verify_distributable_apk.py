import base64
import hashlib
import io
import os
import tempfile
import unittest
import zipfile
from contextlib import redirect_stderr
from pathlib import Path
from subprocess import CompletedProcess
from unittest.mock import patch

from verify_distributable_apk import (
    BUNDLE_MAPPING_ENTRY,
    CODE_PACKAGE,
    EXPECTED_BACKUP_DOMAINS,
    EXPECTED_CLOCK_CHANGE_ACTIONS,
    EXPECTED_CLOCK_CHANGE_RECEIVER,
    EXPECTED_DEX_MARKERS,
    EXPECTED_MIN_SDK,
    EXPECTED_NATIVE_ABIS,
    EXPECTED_NATIVE_LIBRARIES,
    EXPECTED_PACKAGE,
    EXPECTED_TARGET_SDK,
    EXPECTED_VERSION_CODE,
    EXPECTED_VERSION_NAME,
    FILE_PROVIDER_AUTHORITY,
    FILE_PROVIDER_NAME,
    FILE_PROVIDER_PATHS_META_DATA,
    FORBIDDEN_DEX_MARKERS,
    FORBIDDEN_SHARED_USER_ATTRIBUTES,
    PUSH_EVENT_RECEIVER,
    PUSH_LIBRARY_RECEIVER,
    PUSH_SENDER_PERMISSION,
    FORBIDDEN_TELEMETRY_DEX_MARKERS,
    PINNED_CERTIFICATE_FILE,
    PolicyError,
    TELEMETRY_SDK_PACKAGES,
    XmlTreeNode,
    bundle_signer_certificate,
    find_android_tool,
    find_jdk_tool,
    inspect_packaged_contents,
    locate_compiled_xml_variants,
    normalize_certificate_sha256,
    parse_aapt2_xmltree,
    parse_args,
    read_pinned_certificate_sha256,
    validate_badging,
    validate_backup_rules,
    validate_bundle_layout,
    validate_bundle_mapping,
    validate_dex_markers,
    validate_file_provider_paths,
    validate_manifest,
    validate_native_libraries,
    validate_network_security_config,
    verify_bundle_signature,
    verify_signature,
    write_base_module_apk,
)


def node(tag: str, attrs=None, children=None) -> XmlTreeNode:
    return XmlTreeNode(tag, attrs or {}, children or [])


def secure_manifest() -> XmlTreeNode:
    internal_permission = (
        f"{EXPECTED_PACKAGE}.DYNAMIC_RECEIVER_NOT_EXPORTED_PERMISSION"
    )
    launcher_filter = node(
        "intent-filter",
        children=[
            node("action", {"name": "android.intent.action.MAIN"}),
            node("category", {"name": "android.intent.category.LAUNCHER"}),
        ],
    )
    connect_link_filter = node(
        "intent-filter",
        children=[
            node("action", {"name": "android.intent.action.VIEW"}),
            node("category", {"name": "android.intent.category.DEFAULT"}),
            node("category", {"name": "android.intent.category.BROWSABLE"}),
            node("data", {"scheme": "congregation-assistant", "host": "connect"}),
        ],
    )
    clock_change_filter = node(
        "intent-filter",
        children=[
            node("action", {"name": action})
            for action in sorted(EXPECTED_CLOCK_CHANGE_ACTIONS)
        ],
    )
    application = node(
        "application",
        {
            "allowBackup": "false",
            "allowCrossUidActivitySwitchFromBelow": "false",
            "usesCleartextTraffic": "false",
            "dataExtractionRules": "@0x7f010001",
            "fullBackupContent": "@0x7f010002",
            "networkSecurityConfig": "@0x7f010003",
        },
        [
            node(
                "activity",
                {
                    "name": f"{CODE_PACKAGE}.MainActivity",
                    "allowTaskReparenting": "false",
                    "exported": "true",
                    "taskAffinity": "",
                },
                [launcher_filter, connect_link_filter],
            ),
            node(
                "receiver",
                {
                    "name": "androidx.profileinstaller.ProfileInstallReceiver",
                    "exported": "true",
                    "permission": "android.permission.DUMP",
                },
            ),
            node(
                "receiver",
                {
                    "name": EXPECTED_CLOCK_CHANGE_RECEIVER,
                    "exported": "false",
                },
                [clock_change_filter],
            ),
            node(
                "receiver",
                {
                    "name": PUSH_LIBRARY_RECEIVER,
                    "exported": "true",
                    "permission": PUSH_SENDER_PERMISSION,
                },
            ),
            node(
                "receiver",
                {"name": PUSH_EVENT_RECEIVER, "exported": "false"},
            ),
            node(
                "service",
                {
                    "name": "androidx.work.impl.background.systemjob.SystemJobService",
                    "exported": "true",
                    "permission": "android.permission.BIND_JOB_SERVICE",
                },
            ),
            node(
                "provider",
                {
                    "name": "androidx.startup.InitializationProvider",
                    "exported": "false",
                },
            ),
            node(
                "provider",
                {
                    "name": FILE_PROVIDER_NAME,
                    "authorities": FILE_PROVIDER_AUTHORITY,
                    "exported": "false",
                    "grantUriPermissions": "true",
                },
                [
                    node(
                        "meta-data",
                        {
                            "name": FILE_PROVIDER_PATHS_META_DATA,
                            "resource": "@0x7f010004",
                        },
                    )
                ],
            ),
        ],
    )
    return node(
        "manifest",
        {"package": EXPECTED_PACKAGE},
        [
            node("uses-permission", {"name": "android.permission.INTERNET"}),
            node("uses-permission", {"name": "android.permission.CAMERA"}),
            node(
                "uses-permission",
                {"name": "android.permission.ACCESS_NETWORK_STATE"},
            ),
            node(
                "uses-permission",
                {"name": "android.permission.HIDE_OVERLAY_WINDOWS"},
            ),
            node(
                "uses-permission",
                {"name": "android.permission.POST_NOTIFICATIONS"},
            ),
            node(
                "uses-permission",
                {"name": "android.permission.RECEIVE_BOOT_COMPLETED"},
            ),
            node("uses-permission", {"name": "android.permission.WAKE_LOCK"}),
            node("uses-permission", {"name": internal_permission}),
            node(
                "permission",
                {"name": internal_permission, "protectionLevel": "0x00000002"},
            ),
            node(
                "queries",
                children=[
                    node("package", {"name": "com.google.android.gms"}),
                    *(
                        node("intent", children=[node("action", {"name": action})])
                        for action in (
                            "org.unifiedpush.android.distributor.REGISTER",
                            "org.unifiedpush.android.distributor.UNREGISTER",
                        )
                    ),
                ],
            ),
            application,
        ],
    )


def application_of(manifest: XmlTreeNode) -> XmlTreeNode:
    return next(child for child in manifest.children if child.tag == "application")


def file_provider_of(manifest: XmlTreeNode) -> XmlTreeNode:
    return next(
        child
        for child in application_of(manifest).children
        if child.attrs.get("name") == FILE_PROVIDER_NAME
    )


def native_library_entries() -> list[str]:
    return [
        f"lib/{abi}/{library}"
        for abi in sorted(EXPECTED_NATIVE_ABIS)
        for library in sorted(EXPECTED_NATIVE_LIBRARIES)
    ]


class XmlTreeParserTest(unittest.TestCase):
    def test_parses_binary_manifest_dump_values(self):
        parsed = parse_aapt2_xmltree(
            """
N: android=http://schemas.android.com/apk/res/android (line=2)
  E: manifest (line=2)
    A: package="com.congregation_assistant" (Raw: "com.congregation_assistant")
      E: application (line=10)
        A: http://schemas.android.com/apk/res/android:allowBackup(0x01010280)=false
          E: activity (line=12)
            A: http://schemas.android.com/apk/res/android:name(0x01010003)="za.org.congregationassistant.MainActivity" (Raw: "za.org.congregationassistant.MainActivity")
"""
        )

        self.assertEqual("manifest", parsed.tag)
        self.assertEqual(EXPECTED_PACKAGE, parsed.attrs["package"])
        self.assertEqual("false", parsed.children[0].attrs["allowBackup"])
        self.assertEqual(
            f"{CODE_PACKAGE}.MainActivity",
            parsed.children[0].children[0].attrs["name"],
        )


class PackagedNotificationPolicyTest(unittest.TestCase):
    def test_accepts_exact_channel_migration_and_durable_work_markers(self):
        validate_dex_markers(
            ["\x00".join(sorted(EXPECTED_DEX_MARKERS)).encode("ascii")]
        )

    def test_rejects_missing_durable_cleanup_marker(self):
        payload = "\x00".join(
            sorted(
                EXPECTED_DEX_MARKERS
                - {"participant-assignment-notification-cleanup-v1"}
            )
        ).encode("ascii")

        with self.assertRaisesRegex(PolicyError, "durability/channel markers"):
            validate_dex_markers([payload])

    def test_rejects_replaced_secret_visibility_channel_marker(self):
        payload = "\x00".join(sorted(EXPECTED_DEX_MARKERS)).replace(
            "participant_assignment_reminders_v2",
            "participant_assignment_reminders_v3",
        ).encode("ascii")

        with self.assertRaisesRegex(
            PolicyError,
            "participant_assignment_reminders_v2",
        ):
            validate_dex_markers([payload])

    def test_rejects_debug_screenshot_bypass_in_any_dex(self):
        required = "\x00".join(sorted(EXPECTED_DEX_MARKERS)).encode("ascii")
        for marker in sorted(FORBIDDEN_DEX_MARKERS):
            with self.subTest(marker=marker):
                with self.assertRaisesRegex(PolicyError, "screenshot bypass"):
                    validate_dex_markers(
                        [required, b"\x00" + marker.encode("ascii") + b"\x00"]
                    )

    def test_rejects_telemetry_sdk_or_crash_handler_in_any_dex(self):
        required = "\x00".join(sorted(EXPECTED_DEX_MARKERS)).encode("ascii")
        for marker in sorted(FORBIDDEN_TELEMETRY_DEX_MARKERS):
            with self.subTest(marker=marker):
                with self.assertRaisesRegex(PolicyError, "Data safety") as raised:
                    validate_dex_markers(
                        [required, b"\x00" + marker.encode("ascii") + b"\x00"]
                    )
                self.assertIn(marker, str(raised.exception))

    def test_telemetry_markers_cover_every_sdk_package_as_a_dex_type(self):
        for package in TELEMETRY_SDK_PACKAGES:
            with self.subTest(package=package):
                self.assertIn(
                    "L" + package.replace(".", "/"),
                    FORBIDDEN_TELEMETRY_DEX_MARKERS,
                )

    def test_allows_platform_exit_and_handler_reads_used_by_libraries(self):
        # WorkManager reads exit reasons and coroutines read the current
        # handler; neither installs a crash handler or sends anything.
        validate_dex_markers(
            [
                "\x00".join(
                    sorted(EXPECTED_DEX_MARKERS)
                    + [
                        "getHistoricalProcessExitReasons",
                        "getDefaultUncaughtExceptionHandler",
                        "getUncaughtExceptionHandler",
                        "Ljava/lang/Thread$UncaughtExceptionHandler;",
                    ]
                ).encode("ascii")
            ]
        )

    def test_screenshot_bypass_is_not_in_the_app_source(self):
        root = (
            Path(__file__).resolve().parents[1]
            / "app/src/main/java/za/org/congregationassistant"
        )
        self.assertFalse(
            (root / "ScreenCaptureProtection.kt").exists(),
            "The debug screenshot bypass was removed when screenshots were allowed.",
        )
        for path in root.rglob("*.kt"):
            text = path.read_text(encoding="utf-8")
            for marker in FORBIDDEN_DEX_MARKERS:
                self.assertNotIn(marker, text, str(path))
            self.assertNotIn("FLAG_SECURE", text, str(path))
            self.assertNotIn("DEBUG_SCREENSHOT_MODE_AVAILABLE", text, str(path))


class ManifestPolicyTest(unittest.TestCase):
    def test_accepts_minimal_locked_down_manifest(self):
        summary = validate_manifest(secure_manifest())

        self.assertEqual(EXPECTED_PACKAGE, summary.package_name)
        self.assertEqual(
            {
                "android.permission.ACCESS_NETWORK_STATE",
                "android.permission.CAMERA",
                "android.permission.HIDE_OVERLAY_WINDOWS",
                "android.permission.INTERNET",
                "android.permission.POST_NOTIFICATIONS",
                "android.permission.RECEIVE_BOOT_COMPLETED",
                "android.permission.WAKE_LOCK",
            },
            set(summary.platform_permissions),
        )
        self.assertEqual(
            {
                ("activity", f"{CODE_PACKAGE}.MainActivity"),
                (
                    "receiver",
                    "androidx.profileinstaller.ProfileInstallReceiver",
                ),
                ("receiver", PUSH_LIBRARY_RECEIVER),
                (
                    "service",
                    "androidx.work.impl.background.systemjob.SystemJobService",
                ),
            },
            set(summary.exported_components),
        )
        self.assertEqual(
            {
                ("data_extraction_rules", "0x7f010001"),
                ("full_backup_rules", "0x7f010002"),
                ("network_security_config", "0x7f010003"),
                ("report_file_paths", "0x7f010004"),
            },
            set(summary.policy_resource_references),
        )

    def test_rejects_shared_linux_user_id(self):
        for attribute in FORBIDDEN_SHARED_USER_ATTRIBUTES:
            with self.subTest(attribute=attribute):
                manifest = secure_manifest()
                manifest.attrs[attribute] = "example.shared"

                with self.assertRaisesRegex(
                    PolicyError, f"android:{attribute} is set"
                ):
                    validate_manifest(manifest)

    def test_rejects_any_other_package_visibility_query(self):
        additions = {
            "package": node("package", {"name": "com.android.vending"}),
            "intent": node(
                "intent",
                children=[node("action", {"name": "android.intent.action.SEND"})],
            ),
            "provider": node("provider", {"authorities": "example.authority"}),
        }
        for kind, entry in additions.items():
            with self.subTest(kind=kind):
                manifest = secure_manifest()
                manifest.children.append(node("queries", children=[entry]))

                with self.assertRaisesRegex(
                    PolicyError, "<queries> allowlist mismatch"
                ):
                    validate_manifest(manifest)

    def test_rejects_push_receivers_open_to_other_apps(self):
        for name, attribute, value, message in (
            (PUSH_LIBRARY_RECEIVER, "permission", "", "exported receiver must exist"),
            (PUSH_LIBRARY_RECEIVER, "permission", "example.SEND", "exported receiver must exist"),
            (PUSH_EVENT_RECEIVER, "exported", "true", "push receiver must exist"),
        ):
            with self.subTest(name=name, value=value):
                manifest = secure_manifest()
                receiver = next(
                    child
                    for child in application_of(manifest).children
                    if child.attrs.get("name") == name
                )
                receiver.attrs[attribute] = value

                with self.assertRaisesRegex(PolicyError, message):
                    validate_manifest(manifest)

    def test_accepts_an_empty_queries_element(self):
        manifest = secure_manifest()
        manifest.children.append(node("queries"))

        validate_manifest(manifest)

    def test_rejects_profileable_application(self):
        manifest = secure_manifest()
        application = application_of(manifest)
        application.children.append(node("profileable", {"shell": "true"}))

        with self.assertRaisesRegex(PolicyError, "<profileable> is packaged"):
            validate_manifest(manifest)

    def test_rejects_provider_without_explicit_non_exported_policy(self):
        for exported in (None, "true"):
            with self.subTest(exported=exported):
                manifest = secure_manifest()
                attrs = {"name": "example.LeakyProvider"}
                if exported is not None:
                    attrs["exported"] = exported
                application_of(manifest).children.append(node("provider", attrs))

                with self.assertRaisesRegex(
                    PolicyError,
                    "Provider example.LeakyProvider must be explicitly non-exported",
                ):
                    validate_manifest(manifest)

    def test_rejects_second_provider_that_can_grant_uri_permissions(self):
        mutations = {
            "attribute": node(
                "provider",
                {
                    "name": "example.SecondProvider",
                    "exported": "false",
                    "grantUriPermissions": "true",
                },
            ),
            "child": node(
                "provider",
                {"name": "example.SecondProvider", "exported": "false"},
                [node("grant-uri-permission", {"pathPrefix": "/"})],
            ),
        }
        for mutation, provider in mutations.items():
            with self.subTest(mutation=mutation):
                manifest = secure_manifest()
                application_of(manifest).children.append(provider)

                with self.assertRaisesRegex(
                    PolicyError,
                    "Provider example.SecondProvider can grant URI permissions",
                ):
                    validate_manifest(manifest)

    def test_rejects_missing_or_duplicated_report_file_provider(self):
        missing = secure_manifest()
        application = application_of(missing)
        application.children = [
            child
            for child in application.children
            if child.attrs.get("name") != FILE_PROVIDER_NAME
        ]
        with self.assertRaisesRegex(PolicyError, "exactly once; found 0"):
            validate_manifest(missing)

        duplicated = secure_manifest()
        application = application_of(duplicated)
        application.children.append(file_provider_of(secure_manifest()))
        with self.assertRaisesRegex(PolicyError, "exactly once; found 2"):
            validate_manifest(duplicated)

    def test_rejects_changed_file_provider_authority(self):
        manifest = secure_manifest()
        file_provider_of(manifest).attrs["authorities"] = (
            f"{EXPECTED_PACKAGE}.reportfiles;{EXPECTED_PACKAGE}.everything"
        )

        with self.assertRaisesRegex(
            PolicyError, "report FileProvider authority must be"
        ):
            validate_manifest(manifest)

    def test_rejects_exported_report_file_provider(self):
        manifest = secure_manifest()
        file_provider_of(manifest).attrs["exported"] = "true"

        with self.assertRaisesRegex(
            PolicyError, f"Provider {FILE_PROVIDER_NAME} must be explicitly"
        ):
            validate_manifest(manifest)

    def test_rejects_file_provider_path_metadata_anywhere_else(self):
        manifest = secure_manifest()
        application = application_of(manifest)
        startup_provider = next(
            child
            for child in application.children
            if child.attrs.get("name") == "androidx.startup.InitializationProvider"
        )
        startup_provider.children.append(
            node(
                "meta-data",
                {"name": FILE_PROVIDER_PATHS_META_DATA, "resource": "@0x7f010009"},
            )
        )

        with self.assertRaisesRegex(
            PolicyError, "path metadata must appear exactly once"
        ):
            validate_manifest(manifest)

    def test_rejects_file_provider_path_metadata_without_resource_reference(self):
        for attrs in (
            {"name": FILE_PROVIDER_PATHS_META_DATA},
            {"name": FILE_PROVIDER_PATHS_META_DATA, "resource": "@xml/paths"},
            {"name": FILE_PROVIDER_PATHS_META_DATA, "value": "@0x7f010004"},
        ):
            with self.subTest(attrs=attrs):
                manifest = secure_manifest()
                file_provider_of(manifest).children = [node("meta-data", attrs)]

                with self.assertRaisesRegex(
                    PolicyError, "one compiled XML resource reference"
                ):
                    validate_manifest(manifest)

    def test_rejects_missing_clock_change_receiver(self):
        manifest = secure_manifest()
        application = next(
            child for child in manifest.children if child.tag == "application"
        )
        application.children = [
            child
            for child in application.children
            if child.attrs.get("name") != EXPECTED_CLOCK_CHANGE_RECEIVER
        ]

        with self.assertRaisesRegex(
            PolicyError,
            "clock-change receiver must exist exactly once",
        ):
            validate_manifest(manifest)

    def test_rejects_exported_clock_change_receiver(self):
        manifest = secure_manifest()
        application = next(
            child for child in manifest.children if child.tag == "application"
        )
        receiver = next(
            child
            for child in application.children
            if child.attrs.get("name") == EXPECTED_CLOCK_CHANGE_RECEIVER
        )
        receiver.attrs["exported"] = "true"

        with self.assertRaises(PolicyError) as raised:
            validate_manifest(manifest)

        self.assertIn(
            "clock-change receiver must be explicitly non-exported",
            str(raised.exception),
        )

    def test_rejects_clock_change_action_allowlist_mutations(self):
        mutations = {
            "missing": ["android.intent.action.TIMEZONE_CHANGED"],
            "unexpected": [
                *sorted(EXPECTED_CLOCK_CHANGE_ACTIONS),
                "example.untrusted.CLOCK_CHANGE",
            ],
            "duplicate": [
                *sorted(EXPECTED_CLOCK_CHANGE_ACTIONS),
                "android.intent.action.TIME_SET",
            ],
        }
        for mutation, actions in mutations.items():
            with self.subTest(mutation=mutation):
                manifest = secure_manifest()
                application = next(
                    child
                    for child in manifest.children
                    if child.tag == "application"
                )
                receiver = next(
                    child
                    for child in application.children
                    if child.attrs.get("name") == EXPECTED_CLOCK_CHANGE_RECEIVER
                )
                intent_filter = next(
                    child
                    for child in receiver.children
                    if child.tag == "intent-filter"
                )
                intent_filter.children = [
                    node("action", {"name": action})
                    for action in actions
                ]

                with self.assertRaisesRegex(
                    PolicyError,
                    "action allowlist mismatch",
                ):
                    validate_manifest(manifest)

    def test_rejects_debug_test_and_unexpected_exported_components_together(self):
        manifest = secure_manifest()
        application = next(
            child for child in manifest.children if child.tag == "application"
        )
        application.attrs["debuggable"] = "true"
        application.children.extend(
            [
                node(
                    "activity",
                    {
                        "name": "androidx.compose.ui.tooling.PreviewActivity",
                        "exported": "true",
                    },
                ),
                node(
                    "receiver",
                    {
                        "name": "example.UnexpectedReceiver",
                        "exported": "true",
                    },
                ),
            ]
        )

        with self.assertRaises(PolicyError) as raised:
            validate_manifest(manifest)

        message = str(raised.exception)
        self.assertIn("debuggable", message)
        self.assertIn("PreviewActivity", message)
        self.assertIn("Exported component allowlist mismatch", message)

    def test_rejects_unexported_telemetry_sdk_components_and_metadata(self):
        manifest = secure_manifest()
        application = next(
            child for child in manifest.children if child.tag == "application"
        )
        initialization_provider = next(
            child
            for child in application.children
            if child.attrs.get("name") == "androidx.startup.InitializationProvider"
        )
        initialization_provider.children.append(
            node(
                "meta-data",
                {
                    "name": "androidx.work.WorkManagerInitializer",
                    "value": "androidx.startup",
                },
            )
        )
        application.children.extend(
            [
                node(
                    "provider",
                    {
                        "name": "com.google.firebase.provider.FirebaseInitProvider",
                        "exported": "false",
                    },
                ),
                node(
                    "provider",
                    {
                        "name": "io.sentry.android.core.SentryInitProvider",
                        "exported": "false",
                    },
                ),
                node(
                    "meta-data",
                    {"name": "com.google.android.gms.version", "value": "@0x7f0b0001"},
                ),
                node(
                    "meta-data",
                    {"name": "com.bugsnag.android.API_KEY", "value": "0" * 32},
                ),
            ]
        )

        with self.assertRaises(PolicyError) as raised:
            validate_manifest(manifest)

        message = str(raised.exception)
        for name in (
            "com.google.firebase.provider.FirebaseInitProvider",
            "io.sentry.android.core.SentryInitProvider",
            "com.google.android.gms.version",
            "com.bugsnag.android.API_KEY",
        ):
            self.assertIn(name, message)
        self.assertNotIn("WorkManagerInitializer", message)
        self.assertEqual(4, message.count("Data safety"))

    def test_rejects_permission_and_backup_expansion(self):
        manifest = secure_manifest()
        manifest.children.insert(
            0,
            node(
                "uses-permission",
                {"name": "android.permission.READ_CONTACTS"},
            ),
        )
        application = next(
            child for child in manifest.children if child.tag == "application"
        )
        application.attrs["allowBackup"] = "true"

        with self.assertRaises(PolicyError) as raised:
            validate_manifest(manifest)

        message = str(raised.exception)
        self.assertIn("allowBackup", message)
        self.assertIn("READ_CONTACTS", message)

    def test_rejects_unprotected_profile_installer_receiver(self):
        manifest = secure_manifest()
        application = next(
            child for child in manifest.children if child.tag == "application"
        )
        receiver = next(
            child
            for child in application.children
            if child.attrs.get("name")
            == "androidx.profileinstaller.ProfileInstallReceiver"
        )
        receiver.attrs.pop("permission")

        with self.assertRaisesRegex(PolicyError, "android.permission.DUMP"):
            validate_manifest(manifest)

    def test_rejects_unprotected_workmanager_job_service(self):
        manifest = secure_manifest()
        application = next(
            child for child in manifest.children if child.tag == "application"
        )
        service = next(
            child
            for child in application.children
            if child.attrs.get("name")
            == "androidx.work.impl.background.systemjob.SystemJobService"
        )
        service.attrs.pop("permission")

        with self.assertRaisesRegex(PolicyError, "BIND_JOB_SERVICE"):
            validate_manifest(manifest)

    def test_main_activity_accepts_only_the_launcher_and_the_connect_link(self):
        validate_manifest(secure_manifest())
        widened = {
            "https data": node("data", {"scheme": "https", "host": "example.org"}),
            "another host": node("data", {"scheme": "congregation-assistant", "host": "my-assignments"}),
            "a path prefix": node(
                "data",
                {"scheme": "congregation-assistant", "host": "connect", "pathPrefix": "/"},
            ),
            "any scheme": node("data", {"host": "connect"}),
        }
        for mutation, data in widened.items():
            with self.subTest(mutation=mutation):
                manifest = secure_manifest()
                main_activity = self._main_activity(manifest)
                main_activity.children[1].children[3] = data
                with self.assertRaisesRegex(PolicyError, "MainActivity intent-filter allowlist mismatch"):
                    validate_manifest(manifest)

        for mutation in ("auto-verified", "extra SEND filter", "missing connect filter", "duplicate filter"):
            with self.subTest(mutation=mutation):
                manifest = secure_manifest()
                main_activity = self._main_activity(manifest)
                if mutation == "auto-verified":
                    main_activity.children[1].attrs["autoVerify"] = "true"
                elif mutation == "extra SEND filter":
                    main_activity.children.append(
                        node(
                            "intent-filter",
                            children=[
                                node("action", {"name": "android.intent.action.SEND"}),
                                node("category", {"name": "android.intent.category.DEFAULT"}),
                                node("data", {"mimeType": "text/plain"}),
                            ],
                        )
                    )
                elif mutation == "missing connect filter":
                    del main_activity.children[1]
                else:
                    main_activity.children.append(main_activity.children[1])
                with self.assertRaisesRegex(PolicyError, "MainActivity intent-filter allowlist mismatch"):
                    validate_manifest(manifest)

    def test_rejects_a_browsable_filter_on_any_other_component(self):
        manifest = secure_manifest()
        application = next(child for child in manifest.children if child.tag == "application")
        receiver = next(
            child
            for child in application.children
            if child.attrs.get("name") == EXPECTED_CLOCK_CHANGE_RECEIVER
        )
        receiver.children[0].children.append(
            node("category", {"name": "android.intent.category.BROWSABLE"})
        )
        with self.assertRaisesRegex(PolicyError, "can be opened from a web page"):
            validate_manifest(manifest)

    @staticmethod
    def _main_activity(manifest: XmlTreeNode) -> XmlTreeNode:
        application = next(child for child in manifest.children if child.tag == "application")
        return next(
            child
            for child in application.children
            if child.attrs.get("name") == f"{CODE_PACKAGE}.MainActivity"
        )

    def test_rejects_task_hijacking_policy_regression(self):
        manifest = secure_manifest()
        application = next(
            child for child in manifest.children if child.tag == "application"
        )
        application.attrs["allowCrossUidActivitySwitchFromBelow"] = "true"
        main_activity = next(
            child
            for child in application.children
            if child.attrs.get("name") == f"{CODE_PACKAGE}.MainActivity"
        )
        main_activity.attrs["allowTaskReparenting"] = "true"
        main_activity.attrs["taskAffinity"] = EXPECTED_PACKAGE

        with self.assertRaises(PolicyError) as raised:
            validate_manifest(manifest)

        message = str(raised.exception)
        self.assertIn("allowCrossUidActivitySwitchFromBelow", message)
        self.assertIn("task reparenting", message)
        self.assertIn("task affinity", message)

    def test_requires_modern_platform_boundary(self):
        validate_badging(
            "\n".join(
                (
                    "package: name='com.congregation_assistant' "
                    "versionCode='194' versionName='0.102.0'",
                    "minSdkVersion:'29'",
                    "targetSdkVersion:'37'",
                    "application-label:'Congregation Assistant'",
                )
            )
        )

        with self.assertRaises(PolicyError) as raised:
            validate_badging(
                "\n".join(
                    (
                        "package: name='com.congregation_assistant' "
                        "versionCode='194' versionName='0.102.0'",
                        "sdkVersion:'30'",
                        "targetSdkVersion:'36'",
                        "application-debuggable",
                    )
                )
            )

        message = str(raised.exception)
        self.assertIn("minimum SDK", message)
        self.assertIn("target SDK", message)
        self.assertIn("application-debuggable", message)

    def test_rejects_stale_or_rolled_back_package_version(self):
        valid = "\n".join(
            (
                f"package: name='{EXPECTED_PACKAGE}' "
                f"versionCode='{EXPECTED_VERSION_CODE}' "
                f"versionName='{EXPECTED_VERSION_NAME}'",
                f"minSdkVersion:'{EXPECTED_MIN_SDK}'",
                f"targetSdkVersion:'{EXPECTED_TARGET_SDK}'",
            )
        )
        validate_badging(valid)

        mutations = (
            ("versionCode='194'", "versionCode='193'", "versionCode"),
            ("versionName='0.102.0'", "versionName='0.101.3'", "versionName"),
            (
                f"name='{EXPECTED_PACKAGE}'",
                f"name='{EXPECTED_PACKAGE}.stale'",
                "application ID",
            ),
            # The application ID before the Play listing; Play would reject it.
            (
                f"name='{EXPECTED_PACKAGE}'",
                f"name='{CODE_PACKAGE}'",
                "application ID",
            ),
        )
        for expected, replacement, diagnostic in mutations:
            with self.subTest(replacement=replacement):
                with self.assertRaisesRegex(PolicyError, diagnostic):
                    validate_badging(valid.replace(expected, replacement))


class PackagedPolicyResourceTest(unittest.TestCase):
    @staticmethod
    def exclusions():
        return [
            node("exclude", {"domain": domain, "path": "."})
            for domain in sorted(EXPECTED_BACKUP_DOMAINS)
        ]

    def test_rejects_cleartext_override(self):
        policy = node(
            "network-security-config",
            children=[
                node("base-config", {"cleartextTrafficPermitted": "false"}),
                node("domain-config", {"cleartextTrafficPermitted": "true"}),
            ],
        )

        with self.assertRaisesRegex(PolicyError, "re-enables cleartext"):
            validate_network_security_config(policy)

    def test_rejects_backup_include(self):
        policy = node(
            "full-backup-content",
            children=[
                node("exclude", {"domain": "root", "path": "."}),
                node("include", {"domain": "file", "path": "allowed"}),
            ],
        )

        with self.assertRaisesRegex(PolicyError, "must not contain"):
            validate_backup_rules(policy, "full-backup-content")

    def test_accepts_exact_backup_exclusions_in_every_required_section(self):
        full_backup = node(
            "full-backup-content",
            children=self.exclusions(),
        )
        extraction = node(
            "data-extraction-rules",
            children=[
                node("cloud-backup", children=self.exclusions()),
                node("device-transfer", children=self.exclusions()),
            ],
        )

        validate_backup_rules(full_backup, "full-backup-content")
        validate_backup_rules(extraction, "data-extraction-rules")

    def test_rejects_backup_policy_missing_one_storage_domain(self):
        policy = node(
            "full-backup-content",
            children=[
                exclusion
                for exclusion in self.exclusions()
                if exclusion.attrs["domain"] != "sharedpref"
            ],
        )

        with self.assertRaisesRegex(PolicyError, "exactly every protected"):
            validate_backup_rules(policy, "full-backup-content")

    def test_rejects_user_or_debug_network_trust(self):
        user_trust = node(
            "network-security-config",
            children=[
                node(
                    "base-config",
                    {"cleartextTrafficPermitted": "false"},
                    [
                        node(
                            "trust-anchors",
                            children=[node("certificates", {"src": "user"})],
                        )
                    ],
                ),
                node("debug-overrides"),
            ],
        )

        with self.assertRaises(PolicyError) as raised:
            validate_network_security_config(user_trust)

        self.assertIn("system certificates", str(raised.exception))
        self.assertIn("debug-overrides", str(raised.exception))

    def test_locates_obfuscated_compiled_xml_path(self):
        resources = """
  type xml id=0f entryCount=2
    resource 0x7f0f0000 xml/full_backup_rules
      () (file) res/a1.xml type=XML
    resource 0x7f0f0001 xml/network_security_config
      () (file) res/Z9.xml type=XML
"""
        self.assertEqual(
            ["res/Z9.xml"],
            locate_compiled_xml_variants(
                resources,
                "network_security_config",
                "0x7f0f0001",
            ),
        )
        self.assertEqual(
            ["res/a1.xml"],
            locate_compiled_xml_variants(resources, "full_backup_rules"),
        )

    def test_rejects_manifest_reference_to_different_policy_resource(self):
        resources = """
    resource 0x7f0f0001 xml/network_security_config
      () (file) res/Z9.xml type=XML
"""
        with self.assertRaisesRegex(PolicyError, "Manifest reference"):
            locate_compiled_xml_variants(
                resources,
                "network_security_config",
                "0x7f0f0002",
            )

    def test_returns_every_configuration_variant_of_a_policy_resource(self):
        resources = """
Package name=com.congregation_assistant id=7f
  type xml id=0f entryCount=2
    resource 0x7f0f0000 xml/full_backup_rules
      () (file) res/a1.xml type=XML
    resource 0x7f0f0001 xml/network_security_config
      () (file) res/Z9.xml type=XML
      (v31) (file) res/Q4.xml type=XML
      (fr-rFR-night) (file) res/xml-fr/network.xml type=XML
  type string id=10 entryCount=1
    resource 0x7f100000 string/app_name
      () "Congregation Assistant"
"""
        self.assertEqual(
            ["res/Z9.xml", "res/Q4.xml", "res/xml-fr/network.xml"],
            locate_compiled_xml_variants(
                resources, "network_security_config", "0x7f0f0001"
            ),
        )

    def test_rejects_policy_resource_value_that_is_not_a_compiled_file(self):
        for value in (
            "() @xml/other_policy",
            '() "res/Z9.xml"',
            "(v31) (file) res/Q4.png type=PNG",
        ):
            with self.subTest(value=value):
                resources = f"""
    resource 0x7f0f0001 xml/network_security_config
      () (file) res/Z9.xml type=XML
      {value}
"""
                with self.assertRaisesRegex(
                    PolicyError, "not a compiled XML file"
                ):
                    locate_compiled_xml_variants(
                        resources, "network_security_config"
                    )

    def test_rejects_missing_duplicated_or_empty_policy_resource(self):
        cases = {
            "could not be located": """
    resource 0x7f0f0001 xml/network_security_config_old
      () (file) res/Z9.xml type=XML
""",
            "is defined 2 times": """
    resource 0x7f0f0001 xml/network_security_config
      () (file) res/Z9.xml type=XML
    resource 0x7f0f0002 xml/network_security_config
      () (file) res/Q4.xml type=XML
""",
            "has no compiled XML file": """
    resource 0x7f0f0001 xml/network_security_config
    resource 0x7f0f0002 xml/full_backup_rules
      () (file) res/Q4.xml type=XML
""",
        }
        for diagnostic, resources in cases.items():
            with self.subTest(diagnostic=diagnostic):
                with self.assertRaisesRegex(PolicyError, diagnostic):
                    locate_compiled_xml_variants(
                        resources, "network_security_config"
                    )

    def test_accepts_only_the_pinned_report_file_provider_paths(self):
        validate_file_provider_paths(
            node(
                "paths",
                children=[
                    node("cache-path", {"name": "reports", "path": "shared-reports/"})
                ],
            )
        )

    def test_rejects_file_provider_path_expansion(self):
        pinned = ("cache-path", {"name": "reports", "path": "shared-reports/"})
        mutations = {
            "wider path": [("cache-path", {"name": "reports", "path": "."})],
            "other storage": [
                pinned,
                ("external-path", {"name": "downloads", "path": "Download/"}),
            ],
            "whole device": [pinned, ("root-path", {"name": "root", "path": ""})],
            "app files": [("files-path", {"name": "reports", "path": "shared-reports/"})],
            "duplicate": [pinned, pinned],
            "nothing": [],
        }
        for mutation, entries in mutations.items():
            with self.subTest(mutation=mutation):
                paths = node(
                    "paths",
                    children=[node(tag, dict(attrs)) for tag, attrs in entries],
                )
                with self.assertRaisesRegex(
                    PolicyError, "FileProvider path allowlist mismatch"
                ):
                    validate_file_provider_paths(paths)

    def test_rejects_unexpected_file_provider_path_structure(self):
        wrong_root = node(
            "resources",
            children=[
                node("cache-path", {"name": "reports", "path": "shared-reports/"})
            ],
        )
        with self.assertRaisesRegex(PolicyError, "expected <paths>"):
            validate_file_provider_paths(wrong_root)

        extra_attribute = node(
            "paths",
            children=[
                node(
                    "cache-path",
                    {"name": "reports", "path": "shared-reports/", "extra": "1"},
                )
            ],
        )
        with self.assertRaisesRegex(PolicyError, "unexpected attributes"):
            validate_file_provider_paths(extra_attribute)


class NativeLibraryPolicyTest(unittest.TestCase):
    def test_accepts_exactly_the_pinned_native_libraries(self):
        validate_native_libraries(
            [
                "AndroidManifest.xml",
                "classes.dex",
                "res/a1.xml",
                *native_library_entries(),
            ]
        )

    def test_rejects_unexpected_native_library(self):
        with self.assertRaises(PolicyError) as raised:
            validate_native_libraries(
                [*native_library_entries(), "lib/arm64-v8a/libcrashlytics.so"]
            )

        self.assertIn("Native library allowlist mismatch", str(raised.exception))
        self.assertIn("lib/arm64-v8a/libcrashlytics.so", str(raised.exception))

    def test_rejects_native_code_outside_the_library_folder(self):
        for name in ("assets/payload.so", "lib/extra.bin", "lib/mips/libold.so"):
            with self.subTest(name=name):
                with self.assertRaisesRegex(PolicyError, "unexpected"):
                    validate_native_libraries([*native_library_entries(), name])

    def test_rejects_missing_abi_or_library(self):
        entries = [
            entry
            for entry in native_library_entries()
            if not entry.startswith("lib/x86_64/")
        ]

        with self.assertRaises(PolicyError) as raised:
            validate_native_libraries(entries)

        self.assertIn("missing", str(raised.exception))
        self.assertIn("lib/x86_64/libsurface_util_jni.so", str(raised.exception))


class EveryVariantInspectionTest(unittest.TestCase):
    """The packaged checks must read every variant, not the first one."""

    RESOURCES = """
Package name=com.congregation_assistant id=7f
  type xml id=01 entryCount=4
    resource 0x7f010001 xml/data_extraction_rules
      () (file) res/extraction.xml type=XML
    resource 0x7f010002 xml/full_backup_rules
      () (file) res/backup.xml type=XML
    resource 0x7f010003 xml/network_security_config
      () (file) res/network.xml type=XML
    resource 0x7f010004 xml/report_file_paths
      () (file) res/paths.xml type=XML
"""

    @staticmethod
    def exclusions():
        return [
            node("exclude", {"domain": domain, "path": "."})
            for domain in sorted(EXPECTED_BACKUP_DOMAINS)
        ]

    def trees(self):
        return {
            "AndroidManifest.xml": secure_manifest(),
            "res/extraction.xml": node(
                "data-extraction-rules",
                children=[
                    node("cloud-backup", children=self.exclusions()),
                    node("device-transfer", children=self.exclusions()),
                ],
            ),
            "res/backup.xml": node(
                "full-backup-content", children=self.exclusions()
            ),
            "res/network.xml": node(
                "network-security-config",
                children=[
                    node("base-config", {"cleartextTrafficPermitted": "false"})
                ],
            ),
            "res/paths.xml": node(
                "paths",
                children=[
                    node("cache-path", {"name": "reports", "path": "shared-reports/"})
                ],
            ),
        }

    def inspect(self, resources, trees, entries=None):
        """Run the packaged checks with aapt2 replaced by the given dumps."""

        dumped: list[str] = []

        def run(command, **_kwargs):
            if "xmltree" in command:
                dumped.append(command[-1])
                return CompletedProcess(command, 0, stdout=command[-1])
            if "resources" in command:
                return CompletedProcess(command, 0, stdout=resources)
            return CompletedProcess(command, 0, stdout="")

        with tempfile.TemporaryDirectory() as directory:
            apk = Path(directory) / "app.apk"
            with zipfile.ZipFile(apk, "w") as archive:
                for name in entries or native_library_entries():
                    archive.writestr(name, b"")
            with (
                patch("verify_distributable_apk._run", side_effect=run),
                patch(
                    "verify_distributable_apk.parse_aapt2_xmltree",
                    side_effect=lambda output: trees[output],
                ),
                patch("verify_distributable_apk.validate_apk_dex_markers"),
                patch("verify_distributable_apk.validate_badging"),
            ):
                inspect_packaged_contents(Path("/tools/aapt2"), apk)
        return dumped

    def test_accepts_hardened_single_variant_resources(self):
        self.assertEqual(
            [
                "AndroidManifest.xml",
                "res/network.xml",
                "res/extraction.xml",
                "res/backup.xml",
                "res/paths.xml",
            ],
            self.inspect(self.RESOURCES, self.trees()),
        )

    def test_rejects_weaker_second_variant_of_each_policy_resource(self):
        weaker = {
            "network.xml": (
                node(
                    "network-security-config",
                    children=[
                        node("base-config", {"cleartextTrafficPermitted": "true"})
                    ],
                ),
                "cleartext",
            ),
            "extraction.xml": (
                node("data-extraction-rules"),
                "exactly one cloud-backup section",
            ),
            "backup.xml": (node("full-backup-content"), "exactly every protected"),
            "paths.xml": (
                node("paths", children=[node("root-path", {"name": "r", "path": ""})]),
                "FileProvider path allowlist mismatch",
            ),
        }
        for file_name, (tree, diagnostic) in weaker.items():
            with self.subTest(resource=file_name):
                resources = self.RESOURCES.replace(
                    f"      () (file) res/{file_name} type=XML\n",
                    f"      () (file) res/{file_name} type=XML\n"
                    f"      (v31) (file) res/v31-{file_name} type=XML\n",
                )
                trees = self.trees()
                trees[f"res/v31-{file_name}"] = tree

                with self.assertRaisesRegex(PolicyError, diagnostic):
                    self.inspect(resources, trees)

    def test_rejects_unpinned_native_library_in_the_package(self):
        with self.assertRaisesRegex(PolicyError, "Native library allowlist"):
            self.inspect(
                self.RESOURCES,
                self.trees(),
                [*native_library_entries(), "lib/arm64-v8a/libextra.so"],
            )

    def test_rejects_manifest_that_points_at_another_paths_resource(self):
        trees = self.trees()
        file_provider_of(trees["AndroidManifest.xml"]).children[0].attrs[
            "resource"
        ] = "@0x7f010003"

        with self.assertRaisesRegex(PolicyError, "Manifest reference"):
            self.inspect(self.RESOURCES, trees)


class CertificatePolicyTest(unittest.TestCase):
    def test_normalizes_colon_separated_certificate_digest(self):
        value = ":".join(["AB"] * 32)
        self.assertEqual("ab" * 32, normalize_certificate_sha256(value))

    def test_rejects_truncated_certificate_digest(self):
        with self.assertRaises(PolicyError):
            normalize_certificate_sha256("ab" * 31)

    @patch("verify_distributable_apk._run")
    def test_accepts_only_exact_unsigned_apksigner_diagnostic(self, run):
        run.return_value = CompletedProcess(
            args=[],
            returncode=1,
            stdout="DOES NOT VERIFY\nERROR: Missing META-INF/MANIFEST.MF\n",
        )

        self.assertIsNone(
            verify_signature(
                Path("/tools/apksigner"),
                Path("/tmp/app.apk"),
                expect_unsigned=True,
                expected_certificate_sha256=None,
            )
        )

    @patch("verify_distributable_apk._run")
    def test_rejects_malformed_artifact_as_not_proven_unsigned(self, run):
        run.return_value = CompletedProcess(
            args=[],
            returncode=1,
            stdout="DOES NOT VERIFY\nERROR: Failed to parse APK\n",
        )

        with self.assertRaisesRegex(PolicyError, "may be malformed"):
            verify_signature(
                Path("/tools/apksigner"),
                Path("/tmp/app.apk"),
                expect_unsigned=True,
                expected_certificate_sha256=None,
            )

    @patch("verify_distributable_apk._run")
    def test_accepts_v3_only_release_signature_for_android_10_minimum(self, run):
        digest = "ab" * 32
        run.return_value = CompletedProcess(
            args=[],
            returncode=0,
            stdout="\n".join(
                (
                    "Verifies",
                    "Verified using v1 scheme (JAR signing): false",
                    "Verified using v2 scheme (APK Signature Scheme v2): false",
                    "Verified using v3 scheme (APK Signature Scheme v3): true",
                    "Number of signers: 1",
                    "Signer #1 certificate DN: CN=Release",
                    f"Signer #1 certificate SHA-256 digest: {digest}",
                )
            ),
        )

        self.assertEqual(
            digest,
            verify_signature(
                Path("/tools/apksigner"),
                Path("/tmp/app.apk"),
                expect_unsigned=False,
                expected_certificate_sha256=digest,
            ),
        )

    @patch("verify_distributable_apk._run")
    def test_rejects_release_without_v3_signature(self, run):
        digest = "ab" * 32
        run.return_value = CompletedProcess(
            args=[],
            returncode=0,
            stdout="\n".join(
                (
                    "Verifies",
                    "Verified using v2 scheme (APK Signature Scheme v2): true",
                    "Verified using v3 scheme (APK Signature Scheme v3): false",
                    "Number of signers: 1",
                    f"Signer #1 certificate SHA-256 digest: {digest}",
                )
            ),
        )

        with self.assertRaisesRegex(PolicyError, "Signature Scheme v3"):
            verify_signature(
                Path("/tools/apksigner"),
                Path("/tmp/app.apk"),
                expect_unsigned=False,
                expected_certificate_sha256=digest,
            )

    @patch("verify_distributable_apk._run")
    def test_rejects_release_signed_by_another_certificate(self, run):
        run.return_value = CompletedProcess(
            args=[],
            returncode=0,
            stdout="\n".join(
                (
                    "Verifies",
                    "Verified using v3 scheme (APK Signature Scheme v3): true",
                    "Number of signers: 1",
                    "Signer #1 certificate DN: CN=Somebody Else",
                    f"Signer #1 certificate SHA-256 digest: {'cd' * 32}",
                )
            ),
        )

        with self.assertRaisesRegex(PolicyError, "Signing certificate mismatch"):
            verify_signature(
                Path("/tools/apksigner"),
                Path("/tmp/app.apk"),
                expect_unsigned=False,
                expected_certificate_sha256="ab" * 32,
            )


class PinnedCertificateTest(unittest.TestCase):
    def write_pin(self, directory: str, content: bytes) -> Path:
        pin = Path(directory) / PINNED_CERTIFICATE_FILE
        pin.write_bytes(content)
        return pin

    def test_reads_one_lowercase_digest_line(self):
        with tempfile.TemporaryDirectory() as directory:
            pin = self.write_pin(directory, b"ab" * 32 + b"\n")

            self.assertEqual("ab" * 32, read_pinned_certificate_sha256(pin))

    def test_rejects_anything_but_one_exact_digest_line(self):
        digest = b"ab" * 32
        for label, content in {
            "empty": b"",
            "no newline": digest,
            "uppercase": digest.upper() + b"\n",
            "colons": b":".join([b"ab"] * 32) + b"\n",
            "truncated": digest[:-2] + b"\n",
            "two digests": digest + b"\n" + digest + b"\n",
            "comment": b"# release key\n" + digest + b"\n",
            "padding": b" " + digest + b"\n",
            "not text": b"\xff" * 64 + b"\n",
        }.items():
            with self.subTest(label=label):
                with tempfile.TemporaryDirectory() as directory:
                    pin = self.write_pin(directory, content)

                    with self.assertRaises(PolicyError):
                        read_pinned_certificate_sha256(pin)

    def test_rejects_missing_pin_file(self):
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaisesRegex(PolicyError, "could not be read"):
                read_pinned_certificate_sha256(
                    Path(directory) / PINNED_CERTIFICATE_FILE
                )

    def test_committed_pin_is_one_well_formed_digest(self):
        pin = Path(__file__).resolve().parent / PINNED_CERTIFICATE_FILE

        self.assertRegex(read_pinned_certificate_sha256(pin), r"\A[0-9a-f]{64}\Z")

    def test_no_argument_can_supply_another_certificate(self):
        base = ["--apk", "app.apk", "--mapping", "mapping.txt"]

        self.assertTrue(
            parse_args([*base, "--pinned-release-certificate"]).pinned_release_certificate
        )
        with redirect_stderr(io.StringIO()):
            for arguments in (
                base,
                [*base, "--expected-cert-sha256", "ab" * 32],
                [*base, "--pinned-release-certificate", "ab" * 32],
                [
                    *base,
                    "--pinned-release-certificate",
                    "--allow-unsigned-verification-artifact",
                ],
                [*base, "--bundle", "app.aab", "--pinned-release-certificate"],
            ):
                with self.subTest(arguments=arguments):
                    with self.assertRaises(SystemExit):
                        parse_args(arguments)


class ToolResolutionTest(unittest.TestCase):
    def make_tool(self, path: Path) -> Path:
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("#!/bin/sh\n", encoding="ascii")
        path.chmod(0o755)
        return path.resolve()

    def test_prefers_newest_sdk_build_tools_over_path(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            sdk = root / "sdk"
            self.make_tool(sdk / "build-tools/34.0.0/aapt2")
            self.make_tool(sdk / "build-tools/9.0.0/aapt2")
            self.make_tool(sdk / "build-tools/36.0.0-rc1/aapt2")
            newest = self.make_tool(sdk / "build-tools/36.0.0/aapt2")
            self.make_tool(root / "path/aapt2")
            environment = {"ANDROID_HOME": str(sdk), "PATH": str(root / "path")}

            with patch.dict(os.environ, environment, clear=True):
                self.assertEqual(
                    newest, find_android_tool("aapt2", None, root / "project")
                )

    def test_local_properties_sdk_comes_before_the_environment(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            project = root / "project"
            project.mkdir()
            local_sdk_tool = self.make_tool(
                root / "local-sdk/build-tools/35.0.0/apksigner"
            )
            self.make_tool(root / "env-sdk/build-tools/36.0.0/apksigner")
            (project / "local.properties").write_text(
                f"sdk.dir={root / 'local-sdk'}\n", encoding="utf-8"
            )
            environment = {
                "ANDROID_HOME": str(root / "env-sdk"),
                "ANDROID_SDK_ROOT": str(root / "env-sdk"),
                "PATH": "",
            }

            with patch.dict(os.environ, environment, clear=True):
                self.assertEqual(
                    local_sdk_tool, find_android_tool("apksigner", None, project)
                )

    def test_path_is_only_a_reported_fallback(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            on_path = self.make_tool(root / "path/aapt2")
            (root / "empty-sdk/build-tools").mkdir(parents=True)
            environment = {
                "ANDROID_SDK_ROOT": str(root / "empty-sdk"),
                "PATH": str(root / "path"),
            }
            warning = io.StringIO()

            with patch.dict(os.environ, environment, clear=True):
                with redirect_stderr(warning):
                    found = find_android_tool("aapt2", None, root / "project")

            self.assertEqual(on_path, found)
            self.assertIn("from PATH", warning.getvalue())

    def test_explicit_tool_wins_and_must_exist(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            explicit = self.make_tool(root / "chosen/aapt2")
            self.make_tool(root / "sdk/build-tools/36.0.0/aapt2")

            with patch.dict(os.environ, {"ANDROID_HOME": str(root / "sdk")}, clear=True):
                self.assertEqual(
                    explicit,
                    find_android_tool("aapt2", str(explicit), root / "project"),
                )
                with self.assertRaisesRegex(PolicyError, "was not found at"):
                    find_android_tool(
                        "aapt2", str(root / "missing/aapt2"), root / "project"
                    )

    def test_fails_when_the_tool_is_nowhere(self):
        with tempfile.TemporaryDirectory() as directory:
            with patch.dict(os.environ, {"PATH": ""}, clear=True):
                with self.assertRaisesRegex(PolicyError, "aapt2 was not found"):
                    find_android_tool("aapt2", None, Path(directory))

    def test_jdk_tool_order_is_argument_then_java_home_then_path(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            chosen = self.make_tool(root / "chosen-jdk/bin/keytool")
            home = self.make_tool(root / "home-jdk/bin/keytool")
            on_path = self.make_tool(root / "path/keytool")
            environment = {
                "JAVA_HOME": str(root / "home-jdk"),
                "PATH": str(root / "path"),
            }

            with patch.dict(os.environ, environment, clear=True):
                self.assertEqual(
                    chosen, find_jdk_tool("keytool", str(root / "chosen-jdk"))
                )
                self.assertEqual(home, find_jdk_tool("keytool", None))
                with self.assertRaisesRegex(PolicyError, "was not found at"):
                    find_jdk_tool("keytool", str(root / "missing-jdk"))
            with patch.dict(os.environ, {"PATH": str(root / "path")}, clear=True):
                self.assertEqual(on_path, find_jdk_tool("keytool", None))


def bundle_entries(*, signed: bool) -> list[str]:
    entries = [
        "BundleConfig.pb",
        BUNDLE_MAPPING_ENTRY,
        "BUNDLE-METADATA/com.android.tools.build.profiles/baseline.prof",
        "base/manifest/AndroidManifest.xml",
        "base/resources.pb",
        "base/native.pb",
        "base/dex/classes.dex",
        "base/res/xml/network_security_config.xml",
        "base/root/META-INF/androidx.core_core.version",
        "base/root/kotlin/kotlin.kotlin_builtins",
        *(f"base/{entry}" for entry in native_library_entries()),
    ]
    if signed:
        entries += [
            "META-INF/MANIFEST.MF",
            "META-INF/RELEASE.SF",
            "META-INF/RELEASE.RSA",
        ]
    return entries


class BundleLayoutTest(unittest.TestCase):
    def test_accepts_unsigned_and_signed_base_only_bundles(self):
        validate_bundle_layout(bundle_entries(signed=False), expect_unsigned=True)
        validate_bundle_layout(bundle_entries(signed=True), expect_unsigned=False)

    def test_rejects_signed_bundle_where_ci_expects_unsigned(self):
        with self.assertRaisesRegex(PolicyError, "verification bundle is signed"):
            validate_bundle_layout(bundle_entries(signed=True), expect_unsigned=True)

    def test_rejects_unsigned_or_oddly_signed_distributable_bundle(self):
        unsigned = bundle_entries(signed=False)
        cases = {
            "unsigned": unsigned,
            "two signers": [
                *bundle_entries(signed=True),
                "META-INF/OTHER.SF",
                "META-INF/OTHER.RSA",
            ],
            "no signature block": [
                *unsigned,
                "META-INF/MANIFEST.MF",
                "META-INF/RELEASE.SF",
            ],
        }
        for label, entries in cases.items():
            with self.subTest(label=label):
                with self.assertRaisesRegex(
                    PolicyError, "exactly one JAR signature"
                ):
                    validate_bundle_layout(entries, expect_unsigned=False)

    def test_rejects_any_entry_outside_the_base_module(self):
        for entry in (
            "feature/dex/classes.dex",
            "assetpack/assets/data.bin",
            "classes.dex",
            "base",
            "META-INF/services/example",
            "META-INF/nested/RELEASE.SF",
        ):
            with self.subTest(entry=entry):
                with self.assertRaisesRegex(PolicyError, "Unexpected bundle"):
                    validate_bundle_layout(
                        [*bundle_entries(signed=False), entry],
                        expect_unsigned=True,
                    )

    def test_rejects_unknown_or_shadowing_entries_inside_the_base_module(self):
        cases = {
            "base/dex/payload.jar": "Unexpected entry",
            "base/dex/nested/classes.dex": "Unexpected entry",
            "base/runtime_enabled_sdk_config.pb": "Unexpected entry",
            "base/apex/image.img": "Unexpected entry",
            "base/root/classes2.dex": "shadow a reserved APK path",
            "base/root/AndroidManifest.xml": "shadow a reserved APK path",
            "base/root/resources.arsc": "shadow a reserved APK path",
            "base/root/lib/arm64-v8a/libextra.so": "shadow a reserved APK path",
            "base/root/res/xml/network_security_config.xml": (
                "shadow a reserved APK path"
            ),
            "base/../escape": "Unsafe bundle entry name",
            "/absolute": "Unsafe bundle entry name",
            "base\\dex\\classes.dex": "Unsafe bundle entry name",
        }
        for entry, diagnostic in cases.items():
            with self.subTest(entry=entry):
                with self.assertRaisesRegex(PolicyError, diagnostic):
                    validate_bundle_layout(
                        [*bundle_entries(signed=False), entry],
                        expect_unsigned=True,
                    )

    def test_rejects_bundle_missing_a_required_part(self):
        for missing in (
            "BundleConfig.pb",
            "base/manifest/AndroidManifest.xml",
            "base/resources.pb",
            "base/dex/classes.dex",
            BUNDLE_MAPPING_ENTRY,
        ):
            with self.subTest(missing=missing):
                entries = [
                    entry
                    for entry in bundle_entries(signed=False)
                    if entry != missing
                ]
                with self.assertRaisesRegex(PolicyError, "The bundle has no"):
                    validate_bundle_layout(entries, expect_unsigned=True)

    def test_rejects_duplicate_entry_names(self):
        with self.assertRaisesRegex(PolicyError, "duplicate entry names"):
            validate_bundle_layout(
                [*bundle_entries(signed=False), "base/dex/classes.dex"],
                expect_unsigned=True,
            )


class BundleContentTest(unittest.TestCase):
    def write_bundle(self, path: Path, mapping: bytes) -> None:
        with zipfile.ZipFile(path, "w") as bundle:
            bundle.writestr("BundleConfig.pb", b"config")
            bundle.writestr(BUNDLE_MAPPING_ENTRY, mapping)
            bundle.writestr("base/manifest/AndroidManifest.xml", b"manifest")
            bundle.writestr("base/resources.pb", b"resources")
            bundle.writestr("base/native.pb", b"native")
            bundle.writestr("base/assets.pb", b"assets")
            bundle.writestr("base/dex/classes.dex", b"dex")
            bundle.writestr("base/res/xml/policy.xml", b"policy")
            bundle.writestr("base/lib/arm64-v8a/libone.so", b"library")
            bundle.writestr("base/root/META-INF/library.version", b"1.0")
            bundle.writestr("other/dex/classes.dex", b"not base")

    def test_repackages_only_the_base_module_at_apk_paths(self):
        with tempfile.TemporaryDirectory() as directory:
            bundle_path = Path(directory) / "app.aab"
            apk_path = Path(directory) / "base.apk"
            self.write_bundle(bundle_path, b"mapping")

            with zipfile.ZipFile(bundle_path) as bundle:
                write_base_module_apk(bundle, apk_path)

            with zipfile.ZipFile(apk_path) as apk:
                self.assertEqual(
                    {
                        "AndroidManifest.xml": b"manifest",
                        "resources.pb": b"resources",
                        "classes.dex": b"dex",
                        "res/xml/policy.xml": b"policy",
                        "lib/arm64-v8a/libone.so": b"library",
                        "META-INF/library.version": b"1.0",
                    },
                    {name: apk.read(name) for name in apk.namelist()},
                )

    def test_bundle_mapping_must_be_the_variant_mapping(self):
        with tempfile.TemporaryDirectory() as directory:
            bundle_path = Path(directory) / "app.aab"
            mapping_path = Path(directory) / "mapping.txt"
            self.write_bundle(bundle_path, b"# compiler: R8\na -> b:\n")

            with zipfile.ZipFile(bundle_path) as bundle:
                mapping_path.write_bytes(b"# compiler: R8\na -> b:\n")
                validate_bundle_mapping(bundle, mapping_path)

                mapping_path.write_bytes(b"# compiler: R8\na -> c:\n")
                with self.assertRaisesRegex(
                    PolicyError, "not the mapping file produced"
                ):
                    validate_bundle_mapping(bundle, mapping_path)


def keytool_listing(*signers: tuple[str, list[bytes]]) -> str:
    """Render what ``keytool -printcert -rfc -jarfile`` prints."""

    lines: list[str] = []
    for number, (owner, chain) in enumerate(signers, start=1):
        lines += [f"Signer #{number}:", ""]
        for position, der in enumerate(chain, start=1):
            encoded = base64.encodebytes(der).decode("ascii").strip()
            lines += [
                f"Certificate #{position}:",
                f"Certificate owner: {owner}",
                "",
                "-----BEGIN CERTIFICATE-----",
                encoded,
                "-----END CERTIFICATE-----",
                "",
            ]
    return "\n".join(lines)


class BundleSignerTest(unittest.TestCase):
    LEAF = b"release-leaf-certificate" * 20
    ISSUER = b"issuing-certificate" * 20

    def test_digests_the_single_signers_own_certificate(self):
        digest, pem = bundle_signer_certificate(
            keytool_listing(("CN=Release", [self.LEAF, self.ISSUER]))
        )

        self.assertEqual(hashlib.sha256(self.LEAF).hexdigest(), digest)
        self.assertTrue(pem.startswith("-----BEGIN CERTIFICATE-----\n"))
        self.assertTrue(pem.endswith("-----END CERTIFICATE-----\n"))
        self.assertEqual(
            self.LEAF, base64.b64decode("".join(pem.splitlines()[1:-1]))
        )

    def test_rejects_unsigned_or_multiply_signed_bundle(self):
        for label, output in {
            "unsigned": "Not a signed jar file\n",
            "two signers": keytool_listing(
                ("CN=Release", [self.LEAF]), ("CN=Other", [self.ISSUER])
            ),
        }.items():
            with self.subTest(label=label):
                with self.assertRaisesRegex(PolicyError, "exactly one signer"):
                    bundle_signer_certificate(output)

    def test_rejects_debug_certificate(self):
        with self.assertRaisesRegex(PolicyError, "debug certificate"):
            bundle_signer_certificate(
                keytool_listing(("C=US, O=Android, CN=Android Debug", [self.LEAF]))
            )

    def test_rejects_listing_without_a_readable_certificate(self):
        with self.assertRaisesRegex(PolicyError, "did not report"):
            bundle_signer_certificate("Signer #1:\n\nCertificate #1:\n")
        with self.assertRaisesRegex(PolicyError, "unreadable"):
            bundle_signer_certificate(
                "Signer #1:\n\n-----BEGIN CERTIFICATE-----\n"
                "not*base64\n-----END CERTIFICATE-----\n"
            )

    def verify(self, *, pinned: bytes, jarsigner_output: str, jarsigner_code: int):
        commands: list[list[str]] = []

        def run(command, **_kwargs):
            commands.append(list(command))
            if "-printcert" in command:
                return CompletedProcess(
                    command, 0, stdout=keytool_listing(("CN=Release", [self.LEAF]))
                )
            if "-verify" in command:
                return CompletedProcess(
                    command, jarsigner_code, stdout=jarsigner_output
                )
            return CompletedProcess(command, 0, stdout="")

        with tempfile.TemporaryDirectory() as directory:
            with patch("verify_distributable_apk._run", side_effect=run):
                digest = verify_bundle_signature(
                    Path("/tmp/app.aab"),
                    keytool=Path("/jdk/bin/keytool"),
                    jarsigner=Path("/jdk/bin/jarsigner"),
                    expected_certificate_sha256=hashlib.sha256(pinned).hexdigest(),
                    work_dir=Path(directory),
                )
        return digest, commands

    def test_accepts_bundle_signed_only_by_the_pinned_certificate(self):
        digest, commands = self.verify(
            pinned=self.LEAF,
            jarsigner_output="\njar verified.\n\nWarning: \nno timestamp\n",
            jarsigner_code=0,
        )

        self.assertEqual(hashlib.sha256(self.LEAF).hexdigest(), digest)
        self.assertIn("-strict", commands[-1])
        self.assertEqual("/tmp/app.aab", commands[-1][-1])

    def test_stops_before_jarsigner_when_the_certificate_is_not_the_pin(self):
        with self.assertRaisesRegex(
            PolicyError, "Bundle signing certificate mismatch"
        ):
            self.verify(
                pinned=self.ISSUER, jarsigner_output="jar verified.", jarsigner_code=0
            )

    def test_rejects_bundle_that_jarsigner_does_not_fully_verify(self):
        for label, (output, code) in {
            "strict failure": ("jar verified, with signer errors.", 4),
            "unsigned entries": (
                "jar verified.\nWarning: This jar contains unsigned entries", 16
            ),
            "wrong wording": ("jar is unsigned.", 0),
        }.items():
            with self.subTest(label=label):
                with self.assertRaisesRegex(PolicyError, "jarsigner"):
                    self.verify(
                        pinned=self.LEAF,
                        jarsigner_output=output,
                        jarsigner_code=code,
                    )


if __name__ == "__main__":
    unittest.main()
