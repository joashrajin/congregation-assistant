#!/usr/bin/env python3
"""Fail-closed policy verification for Congregation Assistant APK and AAB artifacts.

The verifier reads the packaged binary manifest and XML resources with aapt2;
it does not trust the source manifest or Gradle configuration. An Android App
Bundle (the file uploaded to Google Play) is checked through its base module:
the module is repackaged as an APK, converted with aapt2, and put through the
same checks as the APK, so nothing bundletool adds later is needed or trusted.

Signed distributables must also match the release certificate committed in
scripts/release-signing-certificate.sha256, the one place that names it.
Ordinary CI may inspect only an explicitly unsigned release-equivalent
verification artifact.
"""

from __future__ import annotations

import argparse
import base64
import binascii
import hashlib
import os
import re
import shutil
import subprocess
import sys
import tempfile
import zipfile
from dataclasses import dataclass, field
from pathlib import Path
from typing import Iterable, Iterator, Sequence


# The application ID Play knows the app by. Component class names keep the
# original Kotlin namespace, CODE_PACKAGE.
EXPECTED_PACKAGE = "com.congregation_assistant"
CODE_PACKAGE = "za.org.congregationassistant"
EXPECTED_VERSION_CODE = "193"
EXPECTED_VERSION_NAME = "0.102.0"
EXPECTED_MIN_SDK = "29"
EXPECTED_TARGET_SDK = "37"
EXPECTED_PLATFORM_PERMISSIONS = {
    "android.permission.ACCESS_NETWORK_STATE",
    "android.permission.CAMERA",
    "android.permission.HIDE_OVERLAY_WINDOWS",
    "android.permission.INTERNET",
    "android.permission.POST_NOTIFICATIONS",
    "android.permission.RECEIVE_BOOT_COMPLETED",
    "android.permission.WAKE_LOCK",
}
EXPECTED_EXPORTED_COMPONENTS = {
    ("activity", f"{CODE_PACKAGE}.MainActivity"),
    ("receiver", "androidx.profileinstaller.ProfileInstallReceiver"),
    (
        "receiver",
        "org.unifiedpush.android.embedded_fcm_distributor.impl.FirebaseReceiver",
    ),
    ("service", "androidx.work.impl.background.systemjob.SystemJobService"),
}
# MainActivity's whole intent surface, in the form canonical_element() gives:
# the launcher entry, and connect links. Each congregation runs its own site on
# its own domain, so verified App Links (one assetlinks.json per domain, all
# listed in this manifest) cannot cover them. The site's connect page instead
# opens the app through an intent: link that names this package, so Chrome
# hands the one-time code only to Congregation Assistant, never to another app
# that claims the same scheme, and falls back to Google Play when the app is
# missing. The app only shows the website and waits for a tap; it never pairs
# by itself. Adding a scheme, host, path, https data or autoVerify here is a
# deliberate change to that reasoning: update this pin and write down why.
EXPECTED_MAIN_ACTIVITY_INTENT_FILTERS = frozenset(
    {
        '<intent-filter><action name="android.intent.action.MAIN"></action>'
        '<category name="android.intent.category.LAUNCHER"></category></intent-filter>',
        '<intent-filter><action name="android.intent.action.VIEW"></action>'
        '<category name="android.intent.category.BROWSABLE"></category>'
        '<category name="android.intent.category.DEFAULT"></category>'
        '<data host="connect" scheme="congregation-assistant"></data></intent-filter>',
    }
)
EXPECTED_CLOCK_CHANGE_RECEIVER = (
    f"{CODE_PACKAGE}.notifications.ParticipantNotificationClockChangeReceiver"
)
# Instant alerts. UnifiedPush's embedded distributor (plain Kotlin, no Firebase or
# Google SDK despite the class name) hears Google Play services through one
# exported receiver. Only Play services holds the permission that receiver asks
# for, so no other app can hand this app a push or a push address. The app's own
# receiver for the library's broadcasts must stay closed to every other app.
PUSH_LIBRARY_RECEIVER = (
    "org.unifiedpush.android.embedded_fcm_distributor.impl.FirebaseReceiver"
)
PUSH_SENDER_PERMISSION = "com.google.android.c2dm.permission.SEND"
PUSH_EVENT_RECEIVER = f"{CODE_PACKAGE}.notifications.push.PushEventReceiver"
EXPECTED_CLOCK_CHANGE_ACTIONS = {
    "android.intent.action.TIMEZONE_CHANGED",
    "android.intent.action.TIME_SET",
}
EXPECTED_DEX_MARKERS = {
    "congregation_messages_v1",
    "congregation-message-check",
    "participant_assignment_reminders_v1",
    "participant_assignment_reminders_v2",
    "participant-assignment-reminder-clock-rebase-v1",
    "participant-assignment-notification-cleanup-v1",
}
# The app used to block screenshots and let a debug build skip that with an
# adb-created marker file. Screenshots are allowed now. The marker name must
# not come back in a distributable: shipping it again would mean the block,
# or a leftover of it, had returned.
FORBIDDEN_DEX_MARKERS = {
    "debug-allow-screenshots",
}
EXPECTED_BACKUP_DOMAINS = {
    "database",
    "device_database",
    "device_file",
    "device_root",
    "device_sharedpref",
    "external",
    "file",
    "root",
    "sharedpref",
}
EXPECTED_POLICY_RESOURCES = {
    "dataExtractionRules": "data_extraction_rules",
    "fullBackupContent": "full_backup_rules",
    "networkSecurityConfig": "network_security_config",
}
# A shared Linux user ID would put another package inside this app's sandbox.
FORBIDDEN_SHARED_USER_ATTRIBUTES = (
    "sharedUserId",
    "sharedUserLabel",
    "sharedUserMaxSdkVersion",
)
# Package-visibility allow-list: every child of every <queries> element, in the
# form canonical_element() gives. Instant alerts need to see Google Play services
# to ask it for a push address. The other two come with the push library, which
# looks for push distributor apps; this app only ever asks its own receiver.
EXPECTED_QUERIES: frozenset[str] = frozenset(
    {
        '<package name="com.google.android.gms"></package>',
        '<intent><action name="org.unifiedpush.android.distributor.REGISTER">'
        "</action></intent>",
        '<intent><action name="org.unifiedpush.android.distributor.UNREGISTER">'
        "</action></intent>",
    }
)
# The only content provider that may hand out file access: the secretary's
# report PDF, shared from one cache folder through a one-off URI grant.
FILE_PROVIDER_NAME = "androidx.core.content.FileProvider"
FILE_PROVIDER_AUTHORITY = f"{EXPECTED_PACKAGE}.reportfiles"
FILE_PROVIDER_PATHS_META_DATA = "android.support.FILE_PROVIDER_PATHS"
FILE_PROVIDER_PATHS_RESOURCE = "report_file_paths"
EXPECTED_FILE_PROVIDER_PATHS = {
    ("cache-path", "reports", "shared-reports/"),
}
# Native code comes only from AndroidX (graphics-path and CameraX), for the
# four ABIs those libraries ship.
EXPECTED_NATIVE_ABIS = {"arm64-v8a", "armeabi-v7a", "x86", "x86_64"}
EXPECTED_NATIVE_LIBRARIES = {
    "libandroidx.graphics.path.so",
    "libimage_processing_util_jni.so",
    "libsurface_util_jni.so",
}
# The release certificate's SHA-256 lives in this file beside the script and
# nowhere else: Gradle, CI and the local release script all read it from here.
PINNED_CERTIFICATE_FILE = "release-signing-certificate.sha256"
# A bundle sent to Play has the base module only: no feature or asset modules.
BUNDLE_MODULE = "base"
BUNDLE_MAPPING_ENTRY = (
    "BUNDLE-METADATA/com.android.tools.build.obfuscation/proguard.map"
)
# Password of the short-lived trust store that holds only the bundle signer's
# public certificate; it protects nothing.
TRUST_STORE_PASSWORD = "trust-only-no-secret"
FORBIDDEN_COMPONENT_NAMES = {
    "androidx.activity.ComponentActivity",
    "androidx.compose.ui.tooling.PreviewActivity",
}
# Instant alerts use no Firebase or Google SDK (see PUSH_LIBRARY_RECEIVER).
# Play's Data safety answers and the published privacy policy say the app has
# no crash-reporting, analytics, Firebase or Google Play services SDK and no
# crash handler of its own (DATA-SAFETY.md, "Crash and ANR reports"). Adding
# one means updating those first, then this list.
TELEMETRY_SDK_PACKAGES = (
    "com.google.firebase.",
    "com.google.android.gms.",
    "com.crashlytics.",
    "io.fabric.",
    "io.sentry.",
    "com.bugsnag.",
    "org.acra.",
    "com.instabug.",
    "com.microsoft.appcenter.",
    "com.newrelic.",
    "com.datadog.",
    "io.embrace.",
)
# R8 may rename an SDK's classes, but classes the manifest names keep their
# DEX type names, and collector hosts are string constants R8 never renames.
# setDefaultUncaughtExceptionHandler is a platform method, so its name survives
# too. (WorkManager reads getHistoricalProcessExitReasons; that stays allowed.)
FORBIDDEN_TELEMETRY_DEX_MARKERS = {
    *(f"L{package.replace('.', '/')}" for package in TELEMETRY_SDK_PACKAGES),
    "app-measurement.com",
    "crashlyticsreports-pa.googleapis.com",
    "firebase-settings.crashlytics.com",
    "firebaseinstallations.googleapis.com",
    "notify.bugsnag.com",
    "sessions.bugsnag.com",
    "in.appcenter.ms",
    "mobile-collector.newrelic.com",
    "setDefaultUncaughtExceptionHandler",
}
COMPONENT_TAGS = {"activity", "activity-alias", "provider", "receiver", "service"}
ANDROID_NAMESPACE_PREFIX = "http://schemas.android.com/apk/res/android:"


class PolicyError(RuntimeError):
    """One or more packaged-artifact security invariants failed."""


@dataclass
class XmlTreeNode:
    """Small representation of one element from ``aapt2 dump xmltree``."""

    tag: str
    attrs: dict[str, str] = field(default_factory=dict)
    children: list["XmlTreeNode"] = field(default_factory=list)


@dataclass(frozen=True)
class ManifestSummary:
    """Security-relevant facts extracted from the packaged manifest."""

    package_name: str
    platform_permissions: frozenset[str]
    exported_components: frozenset[tuple[str, str]]
    policy_resource_references: tuple[tuple[str, str], ...]


def _decoded_aapt_value(value: str) -> str:
    raw_match = re.search(r'\s+\(Raw: "(.*)"\)\s*$', value)
    if raw_match:
        return raw_match.group(1).replace(r"\"", '"')
    quoted_match = re.match(r'^"(.*)"(?:\s|$)', value)
    if quoted_match:
        return quoted_match.group(1).replace(r"\"", '"')
    return value.strip()


def _attribute_name(value: str) -> str:
    value = re.sub(r"\(0x[0-9a-fA-F]+\)$", "", value.strip())
    if value.startswith(ANDROID_NAMESPACE_PREFIX):
        return value[len(ANDROID_NAMESPACE_PREFIX) :]
    return value.rsplit(":", 1)[-1]


def parse_aapt2_xmltree(output: str) -> XmlTreeNode:
    """Parse the stable element/attribute subset of ``aapt2 dump xmltree``."""

    roots: list[XmlTreeNode] = []
    stack: list[tuple[int, XmlTreeNode]] = []

    for raw_line in output.splitlines():
        stripped = raw_line.strip()
        indent = len(raw_line) - len(raw_line.lstrip(" "))
        element_match = re.match(r"E:\s+([^\s(]+)", stripped)
        if element_match:
            node = XmlTreeNode(element_match.group(1))
            while stack and stack[-1][0] >= indent:
                stack.pop()
            if stack:
                stack[-1][1].children.append(node)
            else:
                roots.append(node)
            stack.append((indent, node))
            continue

        attribute_match = re.match(r"A:\s+(.+?)=(.*)$", stripped)
        if attribute_match and stack:
            name = _attribute_name(attribute_match.group(1))
            stack[-1][1].attrs[name] = _decoded_aapt_value(
                attribute_match.group(2)
            )

    if len(roots) != 1:
        raise PolicyError(
            f"aapt2 XML tree must contain exactly one root element; found {len(roots)}."
        )
    return roots[0]


def walk(node: XmlTreeNode) -> Iterator[XmlTreeNode]:
    yield node
    for child in node.children:
        yield from walk(child)


def children_named(node: XmlTreeNode, tag: str) -> list[XmlTreeNode]:
    return [child for child in node.children if child.tag == tag]


def descendants_named(node: XmlTreeNode, tags: Iterable[str]) -> list[XmlTreeNode]:
    accepted = set(tags)
    return [candidate for candidate in walk(node) if candidate.tag in accepted]


def _require(condition: bool, message: str, errors: list[str]) -> None:
    if not condition:
        errors.append(message)


def canonical_element(node: XmlTreeNode) -> str:
    """Render an element with sorted attributes and children, for allow-lists."""

    attributes = "".join(
        f' {name}="{value}"' for name, value in sorted(node.attrs.items())
    )
    children = "".join(sorted(canonical_element(child) for child in node.children))
    return f"<{node.tag}{attributes}>{children}</{node.tag}>"


def validate_manifest(root: XmlTreeNode) -> ManifestSummary:
    """Validate the packaged component, permission, backup, and debug boundary."""

    errors: list[str] = []
    _require(root.tag == "manifest", "Packaged XML root is not <manifest>.", errors)
    package_name = root.attrs.get("package", "")
    _require(
        package_name == EXPECTED_PACKAGE,
        f"Unexpected application ID {package_name!r}; expected {EXPECTED_PACKAGE!r}.",
        errors,
    )
    for attribute in FORBIDDEN_SHARED_USER_ATTRIBUTES:
        _require(
            attribute not in root.attrs,
            f"android:{attribute} is set; the app must not share a Linux user ID "
            "with any other package.",
            errors,
        )
    query_entries = [
        canonical_element(entry)
        for queries in descendants_named(root, {"queries"})
        for entry in queries.children
    ]
    _require(
        len(query_entries) == len(set(query_entries))
        and set(query_entries) == EXPECTED_QUERIES,
        "Package-visibility <queries> allowlist mismatch: "
        f"found {sorted(query_entries)}, expected {sorted(EXPECTED_QUERIES)}.",
        errors,
    )
    _require(
        not descendants_named(root, {"profileable"}),
        "<profileable> is packaged; the distributable must not open itself to "
        "shell or platform profiling.",
        errors,
    )

    applications = children_named(root, "application")
    _require(
        len(applications) == 1,
        f"Expected exactly one <application>; found {len(applications)}.",
        errors,
    )
    application = applications[0] if applications else XmlTreeNode("application")

    _require(
        application.attrs.get("debuggable", "false") == "false",
        "Distributable application is debuggable.",
        errors,
    )
    _require(
        application.attrs.get("testOnly", "false") == "false",
        "Distributable application is marked testOnly.",
        errors,
    )
    _require(
        application.attrs.get("allowBackup") == "false",
        "android:allowBackup must be explicitly false.",
        errors,
    )
    _require(
        application.attrs.get("usesCleartextTraffic") == "false",
        "android:usesCleartextTraffic must be explicitly false.",
        errors,
    )
    _require(
        application.attrs.get("allowCrossUidActivitySwitchFromBelow") == "false",
        "android:allowCrossUidActivitySwitchFromBelow must be explicitly false.",
        errors,
    )
    policy_resource_references: list[tuple[str, str]] = []
    for attribute, resource_name in EXPECTED_POLICY_RESOURCES.items():
        reference = application.attrs.get(attribute, "")
        _require(
            re.fullmatch(r"@0x[0-9a-fA-F]{8}", reference) is not None,
            f"android:{attribute} must contain one compiled XML resource reference.",
            errors,
        )
        if re.fullmatch(r"@0x[0-9a-fA-F]{8}", reference):
            policy_resource_references.append(
                (resource_name, reference.removeprefix("@").lower())
            )

    requested_permissions = {
        node.attrs.get("name", "")
        for node in descendants_named(
            root, {"uses-permission", "uses-permission-sdk-23"}
        )
        if node.attrs.get("name")
    }
    platform_permissions = {
        permission
        for permission in requested_permissions
        if permission.startswith("android.permission.")
    }
    _require(
        platform_permissions == EXPECTED_PLATFORM_PERMISSIONS,
        "Platform permission allowlist mismatch: "
        f"found {sorted(platform_permissions)}, "
        f"expected {sorted(EXPECTED_PLATFORM_PERMISSIONS)}.",
        errors,
    )

    internal_receiver_permission = (
        f"{EXPECTED_PACKAGE}.DYNAMIC_RECEIVER_NOT_EXPORTED_PERMISSION"
    )
    allowed_requested_permissions = EXPECTED_PLATFORM_PERMISSIONS | {
        internal_receiver_permission
    }
    _require(
        requested_permissions <= allowed_requested_permissions,
        "Unexpected requested permissions: "
        f"{sorted(requested_permissions - allowed_requested_permissions)}.",
        errors,
    )

    declared_permissions = children_named(root, "permission")
    declared_names = {
        declaration.attrs.get("name", "")
        for declaration in declared_permissions
        if declaration.attrs.get("name")
    }
    _require(
        declared_names <= {internal_receiver_permission},
        f"Unexpected declared permissions: {sorted(declared_names - {internal_receiver_permission})}.",
        errors,
    )
    if internal_receiver_permission in requested_permissions:
        matching_declaration = next(
            (
                declaration
                for declaration in declared_permissions
                if declaration.attrs.get("name") == internal_receiver_permission
            ),
            None,
        )
        _require(
            matching_declaration is not None,
            "The internal non-exported-receiver permission is requested but not declared.",
            errors,
        )
        if matching_declaration is not None:
            _require(
                matching_declaration.attrs.get("protectionLevel")
                in {"0x00000002", "signature"},
                "The internal receiver permission must use signature protection.",
                errors,
            )

    components = descendants_named(application, COMPONENT_TAGS)
    exported_components: set[tuple[str, str]] = set()
    for component in components:
        name = component.attrs.get("name", "")
        _require(bool(name), f"<{component.tag}> has no android:name.", errors)
        if (
            name in FORBIDDEN_COMPONENT_NAMES
            or name.endswith(".PreviewActivity")
            or name.endswith(".TestActivity")
        ):
            errors.append(
                f"Debug/test component {name!r} is packaged in the distributable."
            )
        exported = component.attrs.get("exported")
        if exported == "true":
            exported_components.add((component.tag, name))
        elif children_named(component, "intent-filter") and exported != "false":
            errors.append(
                f"Intent-filter component {component.tag}:{name} has no explicit exported policy."
            )
        if (
            component.tag == "receiver"
            and name == "androidx.profileinstaller.ProfileInstallReceiver"
        ):
            _require(
                exported == "true"
                and component.attrs.get("permission") == "android.permission.DUMP",
                "The allowlisted ProfileInstallReceiver must be exported only behind "
                "the signature-level android.permission.DUMP permission.",
                errors,
            )
        if (
            component.tag == "service"
            and name == "androidx.work.impl.background.systemjob.SystemJobService"
        ):
            _require(
                exported == "true"
                and component.attrs.get("permission")
                == "android.permission.BIND_JOB_SERVICE",
                "The allowlisted WorkManager SystemJobService must be exported only "
                "behind android.permission.BIND_JOB_SERVICE.",
                errors,
            )
        if (
            component.tag == "provider"
            and name == "androidx.startup.InitializationProvider"
        ):
            _require(
                exported == "false",
                "The AndroidX InitializationProvider must remain non-exported.",
                errors,
            )
        if component.tag == "provider":
            _require(
                exported == "false",
                f"Provider {name} must be explicitly non-exported.",
                errors,
            )
            if name != FILE_PROVIDER_NAME:
                _require(
                    component.attrs.get("grantUriPermissions", "false") == "false"
                    and not children_named(component, "grant-uri-permission"),
                    f"Provider {name} can grant URI permissions; only the "
                    "pinned report FileProvider may.",
                    errors,
                )

    # FileProvider serves whatever its paths resource lists, so the provider,
    # its authority and the one resource it reads are all pinned. The paths
    # themselves are checked from the packaged resource.
    file_providers = [
        component
        for component in components
        if component.tag == "provider"
        and component.attrs.get("name") == FILE_PROVIDER_NAME
    ]
    _require(
        len(file_providers) == 1,
        f"The report FileProvider must be packaged exactly once; found "
        f"{len(file_providers)}.",
        errors,
    )
    path_metadata = [
        (owner, declaration)
        for owner in walk(root)
        for declaration in children_named(owner, "meta-data")
        if declaration.attrs.get("name") == FILE_PROVIDER_PATHS_META_DATA
    ]
    _require(
        len(path_metadata) == 1
        and len(file_providers) == 1
        and path_metadata[0][0] is file_providers[0],
        "FileProvider path metadata must appear exactly once, on the pinned "
        "report FileProvider.",
        errors,
    )
    if len(file_providers) == 1:
        _require(
            file_providers[0].attrs.get("authorities") == FILE_PROVIDER_AUTHORITY,
            f"The report FileProvider authority must be {FILE_PROVIDER_AUTHORITY!r}; "
            f"found {file_providers[0].attrs.get('authorities')!r}.",
            errors,
        )
    for _owner, declaration in path_metadata:
        reference = declaration.attrs.get("resource", "")
        if re.fullmatch(r"@0x[0-9a-fA-F]{8}", reference):
            policy_resource_references.append(
                (FILE_PROVIDER_PATHS_RESOURCE, reference.removeprefix("@").lower())
            )
        else:
            errors.append(
                "FileProvider path metadata must contain one compiled XML "
                "resource reference."
            )

    push_library_receivers = [
        component
        for component in components
        if component.attrs.get("name") == PUSH_LIBRARY_RECEIVER
    ]
    _require(
        len(push_library_receivers) == 1
        and push_library_receivers[0].attrs.get("permission") == PUSH_SENDER_PERMISSION,
        "The push library's exported receiver must exist exactly once, behind "
        f"{PUSH_SENDER_PERMISSION}.",
        errors,
    )
    push_event_receivers = [
        component
        for component in components
        if component.attrs.get("name") == PUSH_EVENT_RECEIVER
    ]
    _require(
        len(push_event_receivers) == 1
        and push_event_receivers[0].attrs.get("exported") == "false",
        "The app's push receiver must exist exactly once and be explicitly non-exported.",
        errors,
    )

    clock_change_receivers = [
        component
        for component in components
        if component.tag == "receiver"
        and component.attrs.get("name") == EXPECTED_CLOCK_CHANGE_RECEIVER
    ]
    _require(
        len(clock_change_receivers) == 1,
        "The packaged clock-change receiver must exist exactly once.",
        errors,
    )
    if clock_change_receivers:
        clock_change_receiver = clock_change_receivers[0]
        _require(
            clock_change_receiver.attrs.get("exported") == "false",
            "The packaged clock-change receiver must be explicitly non-exported.",
            errors,
        )
        intent_filters = children_named(clock_change_receiver, "intent-filter")
        _require(
            len(intent_filters) == 1,
            "The packaged clock-change receiver must have exactly one intent filter.",
            errors,
        )
        actions = [
            action.attrs.get("name", "")
            for intent_filter in intent_filters
            for action in children_named(intent_filter, "action")
        ]
        _require(
            len(actions) == len(set(actions))
            and set(actions) == EXPECTED_CLOCK_CHANGE_ACTIONS,
            "Clock-change receiver action allowlist mismatch: "
            f"found {sorted(actions)}, "
            f"expected {sorted(EXPECTED_CLOCK_CHANGE_ACTIONS)}.",
            errors,
        )

    _require(
        exported_components == EXPECTED_EXPORTED_COMPONENTS,
        "Exported component allowlist mismatch: "
        f"found {sorted(exported_components)}, "
        f"expected {sorted(EXPECTED_EXPORTED_COMPONENTS)}.",
        errors,
    )
    _require(
        not descendants_named(root, {"instrumentation"}),
        "Instrumentation is packaged in the distributable APK.",
        errors,
    )

    main_activity = next(
        (
            component
            for component in components
            if component.tag == "activity"
            and component.attrs.get("name") == f"{CODE_PACKAGE}.MainActivity"
        ),
        None,
    )
    _require(main_activity is not None, "MainActivity is missing.", errors)
    if main_activity is not None:
        _require(
            main_activity.attrs.get("allowTaskReparenting") == "false",
            "MainActivity must explicitly disable task reparenting.",
            errors,
        )
        _require(
            main_activity.attrs.get("taskAffinity") == "",
            "MainActivity must have an explicitly empty task affinity.",
            errors,
        )
        launcher_filters = children_named(main_activity, "intent-filter")
        actions = {
            child.attrs.get("name")
            for intent_filter in launcher_filters
            for child in children_named(intent_filter, "action")
        }
        categories = {
            child.attrs.get("name")
            for intent_filter in launcher_filters
            for child in children_named(intent_filter, "category")
        }
        _require(
            "android.intent.action.MAIN" in actions
            and "android.intent.category.LAUNCHER" in categories,
            "MainActivity is not the explicit MAIN/LAUNCHER entry point.",
            errors,
        )
        main_filters = [canonical_element(f) for f in launcher_filters]
        _require(
            len(main_filters) == len(set(main_filters))
            and frozenset(main_filters) == EXPECTED_MAIN_ACTIVITY_INTENT_FILTERS,
            "MainActivity intent-filter allowlist mismatch: "
            f"found {sorted(main_filters)}, "
            f"expected {sorted(EXPECTED_MAIN_ACTIVITY_INTENT_FILTERS)}. "
            "Only the launcher and the congregation-assistant://connect link may open it.",
            errors,
        )

    # No other component may be reached from a web page.
    for component in components:
        if component is main_activity:
            continue
        for intent_filter in children_named(component, "intent-filter"):
            if any(
                category.attrs.get("name") == "android.intent.category.BROWSABLE"
                for category in children_named(intent_filter, "category")
            ):
                errors.append(
                    f"{component.tag}:{component.attrs.get('name', '')} can be opened "
                    "from a web page (BROWSABLE). Only MainActivity's connect link may."
                )

    for declaration in descendants_named(root, COMPONENT_TAGS | {"meta-data"}):
        name = declaration.attrs.get("name", "")
        if name.startswith(TELEMETRY_SDK_PACKAGES):
            errors.append(
                f"<{declaration.tag}> {name!r} comes from a crash-reporting, "
                "analytics or Google Play services SDK. The Play Data safety "
                "answers and privacy policy say the app has none; update them "
                "first (DATA-SAFETY.md, \"Crash and ANR reports\")."
            )

    if errors:
        raise PolicyError("\n".join(f"- {error}" for error in errors))
    return ManifestSummary(
        package_name=package_name,
        platform_permissions=frozenset(platform_permissions),
        exported_components=frozenset(exported_components),
        policy_resource_references=tuple(policy_resource_references),
    )


def validate_badging(output: str) -> None:
    """Validate identity, version, platform, and debug policy from the APK."""

    errors: list[str] = []
    package_lines = re.findall(r"^package:\s+(.+)$", output, re.MULTILINE)
    _require(
        len(package_lines) == 1,
        "aapt2 badging must report exactly one package line.",
        errors,
    )
    package_attributes: dict[str, str] = {}
    if len(package_lines) == 1:
        attribute_pairs = re.findall(
            r"([A-Za-z][A-Za-z0-9_]*)='([^']*)'",
            package_lines[0],
        )
        attribute_names = [name for name, _value in attribute_pairs]
        _require(
            len(attribute_names) == len(set(attribute_names)),
            "aapt2 package badging contains duplicate attributes.",
            errors,
        )
        package_attributes = dict(attribute_pairs)
    _require(
        package_attributes.get("name") == EXPECTED_PACKAGE,
        f"Packaged application ID must be {EXPECTED_PACKAGE}.",
        errors,
    )
    _require(
        package_attributes.get("versionCode") == EXPECTED_VERSION_CODE,
        f"Packaged versionCode must be {EXPECTED_VERSION_CODE}.",
        errors,
    )
    _require(
        package_attributes.get("versionName") == EXPECTED_VERSION_NAME,
        f"Packaged versionName must be {EXPECTED_VERSION_NAME}.",
        errors,
    )
    # aapt2 names this field minSdkVersion; legacy aapt calls the same
    # packaged value sdkVersion.
    min_sdk = re.search(
        r"^(?:minSdkVersion|sdkVersion):'([^']+)'$", output, re.MULTILINE
    )
    target_sdk = re.search(
        r"^targetSdkVersion:'([^']+)'$", output, re.MULTILINE
    )
    _require(
        min_sdk is not None and min_sdk.group(1) == EXPECTED_MIN_SDK,
        f"Packaged minimum SDK must be {EXPECTED_MIN_SDK}.",
        errors,
    )
    _require(
        target_sdk is not None and target_sdk.group(1) == EXPECTED_TARGET_SDK,
        f"Packaged target SDK must be {EXPECTED_TARGET_SDK}.",
        errors,
    )
    _require(
        "application-debuggable" not in output.splitlines(),
        "aapt2 reports application-debuggable in the APK.",
        errors,
    )
    if errors:
        raise PolicyError("\n".join(f"- {error}" for error in errors))


def validate_network_security_config(root: XmlTreeNode) -> None:
    errors: list[str] = []
    _require(
        root.tag == "network-security-config",
        "Network policy root is not <network-security-config>.",
        errors,
    )
    base_configs = descendants_named(root, {"base-config"})
    _require(
        len(base_configs) == 1,
        f"Expected exactly one network <base-config>; found {len(base_configs)}.",
        errors,
    )
    if base_configs:
        _require(
            base_configs[0].attrs.get("cleartextTrafficPermitted") == "false",
            "Network base-config must explicitly deny cleartext traffic.",
            errors,
        )
    for node in walk(root):
        if node.attrs.get("cleartextTrafficPermitted") == "true":
            errors.append(
                f"<{node.tag}> re-enables cleartext traffic in the packaged network policy."
            )
    _require(
        not descendants_named(root, {"debug-overrides"}),
        "Packaged network policy must not contain <debug-overrides>.",
        errors,
    )
    for certificates in descendants_named(root, {"certificates"}):
        _require(
            certificates.attrs.get("src") == "system",
            "Every explicit network trust anchor must use only system certificates.",
            errors,
        )
        _require(
            certificates.attrs.get("overridePins", "false") == "false",
            "Network trust anchors must not override certificate pins.",
            errors,
        )
    if errors:
        raise PolicyError("\n".join(f"- {error}" for error in errors))


def validate_backup_rules(root: XmlTreeNode, expected_root: str) -> None:
    errors: list[str] = []
    _require(
        root.tag == expected_root,
        f"Backup policy root is <{root.tag}>; expected <{expected_root}>.",
        errors,
    )
    _require(
        not descendants_named(root, {"include"}),
        f"{expected_root} must not contain any backup <include> rules.",
        errors,
    )
    def validate_exact_exclusions(section: XmlTreeNode, section_name: str) -> None:
        exclusions = children_named(section, "exclude")
        domains = [exclusion.attrs.get("domain", "") for exclusion in exclusions]
        _require(
            len(exclusions) == len(EXPECTED_BACKUP_DOMAINS)
            and set(domains) == EXPECTED_BACKUP_DOMAINS,
            f"{section_name} must exclude exactly every protected storage domain; "
            f"found {sorted(domains)}.",
            errors,
        )
        for exclusion in exclusions:
            _require(
                exclusion.attrs.get("path") == ".",
                f"{section_name} exclusion for {exclusion.attrs.get('domain')!r} "
                "must cover path '.'.",
                errors,
            )

    if expected_root == "data-extraction-rules":
        cloud_sections = children_named(root, "cloud-backup")
        transfer_sections = children_named(root, "device-transfer")
        _require(
            len(cloud_sections) == 1,
            f"Data extraction policy must have exactly one cloud-backup section; "
            f"found {len(cloud_sections)}.",
            errors,
        )
        _require(
            len(transfer_sections) == 1,
            f"Data extraction policy must have exactly one device-transfer section; "
            f"found {len(transfer_sections)}.",
            errors,
        )
        if len(cloud_sections) == 1:
            validate_exact_exclusions(cloud_sections[0], "cloud-backup")
        if len(transfer_sections) == 1:
            validate_exact_exclusions(transfer_sections[0], "device-transfer")
        _require(
            not children_named(root, "exclude"),
            "Data extraction exclusions must be inside the required sections.",
            errors,
        )
    elif expected_root == "full-backup-content":
        validate_exact_exclusions(root, "full-backup-content")
    if errors:
        raise PolicyError("\n".join(f"- {error}" for error in errors))


def validate_file_provider_paths(root: XmlTreeNode) -> None:
    """Pin the folders the report FileProvider can serve."""

    errors: list[str] = []
    _require(
        root.tag == "paths",
        f"FileProvider paths root is <{root.tag}>; expected <paths>.",
        errors,
    )
    entries = [
        (child.tag, child.attrs.get("name", ""), child.attrs.get("path", ""))
        for child in root.children
    ]
    _require(
        len(entries) == len(set(entries))
        and set(entries) == EXPECTED_FILE_PROVIDER_PATHS,
        "FileProvider path allowlist mismatch: "
        f"found {sorted(entries)}, expected {sorted(EXPECTED_FILE_PROVIDER_PATHS)}.",
        errors,
    )
    for child in root.children:
        _require(
            set(child.attrs) <= {"name", "path"} and not child.children,
            f"FileProvider <{child.tag}> has unexpected attributes or children.",
            errors,
        )
    if errors:
        raise PolicyError("\n".join(f"- {error}" for error in errors))


def validate_native_libraries(entry_names: Iterable[str]) -> None:
    """Pin the packaged native code to the known AndroidX libraries."""

    native = {
        name
        for name in entry_names
        if name.startswith("lib/") or name.endswith(".so")
    }
    expected = {
        f"lib/{abi}/{library}"
        for abi in EXPECTED_NATIVE_ABIS
        for library in EXPECTED_NATIVE_LIBRARIES
    }
    if native != expected:
        raise PolicyError(
            "Native library allowlist mismatch: "
            f"unexpected {sorted(native - expected)}, "
            f"missing {sorted(expected - native)}."
        )


def locate_compiled_xml_variants(
    resources_output: str,
    resource_name: str,
    expected_reference: str | None = None,
) -> list[str]:
    """Return the compiled file of every configuration of one XML resource.

    Android picks a variant by device configuration (and Play can move one
    into a configuration split), so a hardened default with a weaker
    ``xml-v31`` or ``xml-fr`` sibling is not hardened. Every variant must be
    inspected, and a value that is not a compiled XML file is refused.
    """

    lines = resources_output.splitlines()
    marker = f"xml/{resource_name}"
    definitions = [
        (index, resource_match.group(1).lower())
        for index, line in enumerate(lines)
        if (
            resource_match := re.search(
                rf"\bresource\s+(0x[0-9a-fA-F]+)\s+{re.escape(marker)}\s*$",
                line,
            )
        )
    ]
    if not definitions:
        raise PolicyError(f"Packaged resource {marker!r} could not be located.")
    if len(definitions) != 1:
        raise PolicyError(
            f"Packaged resource {marker!r} is defined {len(definitions)} times."
        )
    index, actual_reference = definitions[0]
    if (
        expected_reference is not None
        and actual_reference != expected_reference.lower()
    ):
        raise PolicyError(
            f"Manifest reference for {marker!r} is {expected_reference}, "
            f"but the hardened packaged resource is {actual_reference}."
        )
    paths: list[str] = []
    for candidate in lines[index + 1 :]:
        value = candidate.strip()
        if not value:
            continue
        if re.match(r"(?:resource|type|Package)\s", value):
            break
        file_match = re.fullmatch(
            r"\([^()]*\)\s+\(file\)\s+(\S+)\s+type=XML", value
        )
        if file_match is None:
            raise PolicyError(
                f"Packaged resource {marker!r} has a value that is not a "
                f"compiled XML file: {value!r}."
            )
        paths.append(file_match.group(1))
    if not paths:
        raise PolicyError(f"Packaged resource {marker!r} has no compiled XML file.")
    return paths


def validate_mapping(mapping_path: Path) -> None:
    if not mapping_path.is_file():
        raise PolicyError(f"R8 mapping file is missing: {mapping_path}")
    if mapping_path.stat().st_size < 256:
        raise PolicyError("R8 mapping file is unexpectedly small.")
    content = mapping_path.read_text(encoding="utf-8", errors="replace")
    if " -> " not in content:
        raise PolicyError("R8 mapping file does not contain class mappings.")


def validate_dex_markers(dex_payloads: Sequence[bytes]) -> None:
    if not dex_payloads:
        raise PolicyError("APK contains no classes*.dex payload.")
    missing = sorted(
        marker
        for marker in EXPECTED_DEX_MARKERS
        if not any(marker.encode("ascii") in payload for payload in dex_payloads)
    )
    if missing:
        raise PolicyError(
            "Packaged notification durability/channel markers are missing: "
            f"{missing}."
        )
    present = sorted(
        marker
        for marker in FORBIDDEN_DEX_MARKERS
        if any(marker.encode("ascii") in payload for payload in dex_payloads)
    )
    if present:
        raise PolicyError(
            "Distributable contains the removed debug screenshot bypass "
            f"(screenshots are allowed; this marker must not return): {present}."
        )
    telemetry = sorted(
        marker
        for marker in FORBIDDEN_TELEMETRY_DEX_MARKERS
        if any(marker.encode("ascii") in payload for payload in dex_payloads)
    )
    if telemetry:
        raise PolicyError(
            "Distributable contains crash-reporting, analytics or Google Play "
            "services code, or a crash handler. The Play Data safety answers "
            "and privacy policy say it has none; update them first "
            f"(DATA-SAFETY.md, \"Crash and ANR reports\"): {telemetry}."
        )


def validate_apk_dex_markers(apk_path: Path) -> None:
    try:
        with zipfile.ZipFile(apk_path) as apk:
            dex_names = sorted(
                name
                for name in apk.namelist()
                if re.fullmatch(r"classes\d*\.dex", Path(name).name)
            )
            validate_dex_markers([apk.read(name) for name in dex_names])
    except (OSError, zipfile.BadZipFile, KeyError) as error:
        raise PolicyError(f"Could not inspect packaged DEX payloads: {error}") from error


def normalize_certificate_sha256(value: str) -> str:
    normalized = value.replace(":", "").strip().lower()
    if not re.fullmatch(r"[0-9a-f]{64}", normalized):
        raise PolicyError(
            "Expected signing certificate SHA-256 must contain 64 hexadecimal characters."
        )
    return normalized


def _run(command: Sequence[str], *, allow_failure: bool = False) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(
        list(command),
        check=False,
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
    )
    if result.returncode != 0 and not allow_failure:
        rendered = " ".join(command)
        raise PolicyError(
            f"Command failed ({result.returncode}): {rendered}\n{result.stdout.strip()}"
        )
    return result


def _version_key(path: Path) -> tuple[tuple[int, ...], bool, str]:
    version = path.parent.name
    numbers = tuple(int(value) for value in re.findall(r"\d+", version)[:3])
    # At the same version a final release outranks its -rc preview.
    return numbers, re.search(r"[A-Za-z]", version) is None, version


def _sdk_roots(project_root: Path) -> list[Path]:
    """Android SDK locations, in the order the Android Gradle plugin uses."""

    roots: list[Path] = []
    local_properties = project_root / "local.properties"
    if local_properties.is_file():
        for line in local_properties.read_text(
            encoding="utf-8", errors="replace"
        ).splitlines():
            if line.startswith("sdk.dir="):
                roots.append(Path(line.removeprefix("sdk.dir=")).expanduser())
    for variable in ("ANDROID_HOME", "ANDROID_SDK_ROOT"):
        value = os.environ.get(variable)
        if value:
            roots.append(Path(value).expanduser())
    deduplicated: list[Path] = []
    for root in roots:
        resolved = root.resolve()
        if resolved not in deduplicated:
            deduplicated.append(resolved)
    return deduplicated


def find_android_tool(
    name: str, explicit: str | None, project_root: Path
) -> Path:
    """Find aapt2/apksigner in the Android SDK the build itself used.

    PATH is only a fallback: a copy that happens to be first on PATH is not
    the tool the SDK manager installed, and it decides whether a release
    passes.
    """

    if explicit:
        candidate = Path(explicit).expanduser().resolve()
        if not candidate.is_file():
            raise PolicyError(f"{name} was not found at {candidate}.")
        return candidate
    for sdk_root in _sdk_roots(project_root):
        candidates = [
            path
            for path in (sdk_root / "build-tools").glob(f"*/{name}")
            if path.is_file()
        ]
        if candidates:
            return sorted(candidates, key=_version_key)[-1]
    on_path = shutil.which(name)
    if on_path:
        resolved = Path(on_path).resolve()
        print(
            f"warning: {name} was not found in an Android SDK's build-tools; "
            f"using {resolved} from PATH.",
            file=sys.stderr,
        )
        return resolved
    raise PolicyError(
        f"{name} was not found. Set ANDROID_HOME/ANDROID_SDK_ROOT, or sdk.dir in "
        f"local.properties, or pass --{name}."
    )


def find_jdk_tool(name: str, java_home: str | None) -> Path:
    """Find keytool/jarsigner: --java-home, then JAVA_HOME, then PATH."""

    if java_home:
        candidate = Path(java_home).expanduser().resolve() / "bin" / name
        if not candidate.is_file():
            raise PolicyError(f"{name} was not found at {candidate}.")
        return candidate
    environment_home = os.environ.get("JAVA_HOME")
    if environment_home:
        candidate = Path(environment_home).expanduser().resolve() / "bin" / name
        if candidate.is_file():
            return candidate
    on_path = shutil.which(name)
    if on_path:
        return Path(on_path).resolve()
    raise PolicyError(f"{name} was not found. Set JAVA_HOME or pass --java-home.")


def read_pinned_certificate_sha256(pin_path: Path) -> str:
    """Read the committed release-certificate digest, refusing anything loose."""

    try:
        # Bytes, not text mode: a CRLF line ending must not pass here and then
        # fail the identical check in app/build.gradle.kts.
        content = pin_path.read_bytes().decode("ascii")
    except (OSError, UnicodeDecodeError) as error:
        raise PolicyError(
            f"The pinned release certificate could not be read from {pin_path}: "
            f"{error}"
        ) from error
    if re.fullmatch(r"[0-9a-f]{64}\n", content) is None:
        raise PolicyError(
            f"{pin_path} must hold exactly one line: the release certificate's "
            "SHA-256 as 64 lowercase hexadecimal characters."
        )
    return content.strip()


def verify_signature(
    apksigner: Path,
    apk_path: Path,
    *,
    expect_unsigned: bool,
    expected_certificate_sha256: str | None,
) -> str | None:
    result = _run(
        [str(apksigner), "verify", "--verbose", "--print-certs", str(apk_path)],
        allow_failure=True,
    )
    if expect_unsigned:
        if result.returncode == 0:
            raise PolicyError(
                "The CI verification artifact is signed; it must remain unsigned "
                "so production signing material cannot enter ordinary CI."
            )
        unsigned_diagnostic = [
            line.strip() for line in result.stdout.splitlines() if line.strip()
        ]
        if unsigned_diagnostic != [
            "DOES NOT VERIFY",
            "ERROR: Missing META-INF/MANIFEST.MF",
        ]:
            raise PolicyError(
                "apksigner did not report the exact expected unsigned-APK state; "
                "the artifact may be malformed or have an invalid signature:\n"
                f"{result.stdout.strip()}"
            )
        return None

    if result.returncode != 0:
        raise PolicyError(f"Distributable APK signature does not verify:\n{result.stdout}")
    # The app supports Android 10+ (minSdk 29), and current AGP omits legacy
    # v1/v2 blocks when every supported device can verify the stronger v3
    # scheme (Android 9 and later).
    if "Verified using v3 scheme (APK Signature Scheme v3): true" not in result.stdout:
        raise PolicyError("Distributable APK is not verified with APK Signature Scheme v3.")
    signer_count = re.search(r"Number of signers:\s*(\d+)", result.stdout)
    if signer_count is None or signer_count.group(1) != "1":
        raise PolicyError("Distributable APK must have exactly one signer.")
    signer_dn = re.search(r"Signer #1 certificate DN:\s*(.+)", result.stdout)
    if signer_dn and "Android Debug" in signer_dn.group(1):
        raise PolicyError("Android debug certificate is forbidden for distributables.")
    digest_match = re.search(
        r"Signer #1 certificate SHA-256 digest:\s*([0-9a-fA-F:]+)",
        result.stdout,
    )
    if digest_match is None:
        raise PolicyError("apksigner did not report a signer certificate SHA-256.")
    actual_digest = normalize_certificate_sha256(digest_match.group(1))
    expected_digest = normalize_certificate_sha256(
        expected_certificate_sha256 or ""
    )
    if actual_digest != expected_digest:
        raise PolicyError(
            "Signing certificate mismatch: "
            f"found {actual_digest}, expected {expected_digest}."
        )
    return actual_digest


def validate_bundle_layout(names: Sequence[str], *, expect_unsigned: bool) -> None:
    """Check that a bundle holds one base module and nothing unaccounted for.

    Everything Play builds from a bundle comes from its modules, so a second
    module (a feature or asset pack) or a stray entry would ship unchecked.
    """

    errors: list[str] = []
    _require(
        len(names) == len(set(names)),
        "The bundle contains duplicate entry names.",
        errors,
    )
    dex_entries = 0
    signature_files: list[str] = []
    signature_blocks: list[str] = []
    for name in sorted(set(names)):
        parts = name.split("/")
        if (
            name.startswith("/")
            or "\\" in name
            or any(part in {"", ".", ".."} for part in parts)
        ):
            errors.append(f"Unsafe bundle entry name {name!r}.")
            continue
        if name == "BundleConfig.pb" or parts[0] == "BUNDLE-METADATA":
            continue
        if parts[0] == "META-INF":
            # Top-level META-INF holds only the bundle's own JAR signature.
            if len(parts) == 2 and parts[1] == "MANIFEST.MF":
                continue
            if len(parts) == 2 and parts[1].endswith(".SF"):
                signature_files.append(name)
                continue
            if len(parts) == 2 and parts[1].endswith((".RSA", ".DSA", ".EC")):
                signature_blocks.append(name)
                continue
            errors.append(f"Unexpected bundle signature entry {name!r}.")
            continue
        if parts[0] != BUNDLE_MODULE or len(parts) < 2:
            errors.append(
                f"Unexpected bundle entry {name!r}: only the {BUNDLE_MODULE!r} "
                "module may be packaged."
            )
            continue
        relative = "/".join(parts[1:])
        if relative in {
            "manifest/AndroidManifest.xml",
            "resources.pb",
            "native.pb",
            "assets.pb",
        }:
            continue
        if parts[1] == "dex" and len(parts) == 3:
            if re.fullmatch(r"classes\d*\.dex", parts[2]):
                dex_entries += 1
                continue
        elif parts[1] in {"res", "lib", "assets"} and len(parts) >= 3:
            continue
        elif parts[1] == "root" and len(parts) >= 3:
            # root/ files land at the top of every APK; none may stand in for
            # a file the checks read from its proper place.
            if (
                parts[2] in {"res", "lib", "assets"}
                or relative
                in {"root/AndroidManifest.xml", "root/resources.arsc", "root/resources.pb"}
                or re.fullmatch(r"root/classes\d*\.dex", relative)
            ):
                errors.append(
                    f"Bundle entry {name!r} would shadow a reserved APK path."
                )
            continue
        errors.append(f"Unexpected entry {name!r} in the {BUNDLE_MODULE!r} module.")

    for required in (
        "BundleConfig.pb",
        f"{BUNDLE_MODULE}/manifest/AndroidManifest.xml",
        f"{BUNDLE_MODULE}/resources.pb",
        BUNDLE_MAPPING_ENTRY,
    ):
        _require(required in names, f"The bundle has no {required!r} entry.", errors)
    _require(
        dex_entries > 0,
        f"The bundle has no {BUNDLE_MODULE}/dex/classes*.dex payload.",
        errors,
    )
    signed = any(name.startswith("META-INF/") for name in names)
    if expect_unsigned:
        _require(
            not signed,
            "The CI verification bundle is signed; it must remain unsigned so "
            "production signing material cannot enter ordinary CI.",
            errors,
        )
    else:
        _require(
            "META-INF/MANIFEST.MF" in names
            and len(signature_files) == 1
            and len(signature_blocks) == 1,
            "A distributable bundle must carry exactly one JAR signature "
            "(META-INF/MANIFEST.MF, one .SF file and one signature block).",
            errors,
        )
    if errors:
        raise PolicyError("\n".join(f"- {error}" for error in errors))


def _sha256_of_stream(stream) -> str:
    digest = hashlib.sha256()
    for chunk in iter(lambda: stream.read(1024 * 1024), b""):
        digest.update(chunk)
    return digest.hexdigest()


def validate_bundle_mapping(bundle: zipfile.ZipFile, mapping_path: Path) -> None:
    """The map Play uses to deobfuscate crashes must be this build's map."""

    with bundle.open(BUNDLE_MAPPING_ENTRY) as embedded:
        embedded_digest = _sha256_of_stream(embedded)
    with mapping_path.open("rb") as mapping:
        mapping_digest = _sha256_of_stream(mapping)
    if embedded_digest != mapping_digest:
        raise PolicyError(
            "The R8 mapping inside the bundle is not the mapping file produced "
            f"for this variant ({mapping_path})."
        )


def write_base_module_apk(bundle: zipfile.ZipFile, proto_apk_path: Path) -> None:
    """Repackage the bundle's base module as the proto-format APK aapt2 reads.

    This is the layout bundletool gives a module before it adds its own
    manifest entries, so the checks see the developer's content and nothing
    generated later.
    """

    prefix = f"{BUNDLE_MODULE}/"
    with zipfile.ZipFile(proto_apk_path, "w", zipfile.ZIP_DEFLATED) as apk:
        for info in bundle.infolist():
            name = info.filename
            if info.is_dir() or not name.startswith(prefix):
                continue
            relative = name[len(prefix) :]
            if relative in {"native.pb", "assets.pb"}:
                continue  # bundle-only targeting tables
            if relative == "manifest/AndroidManifest.xml":
                target = "AndroidManifest.xml"
            elif relative.startswith(("dex/", "root/")):
                target = relative.split("/", 1)[1]
            else:
                target = relative
            apk.writestr(target, bundle.read(name))


def bundle_signer_certificate(keytool_output: str) -> tuple[str, str]:
    """Return (SHA-256, PEM) of the single signer's own certificate.

    ``keytool_output`` is ``keytool -printcert -rfc -jarfile``: one
    ``Signer #n:`` heading per signer, then that signer's chain, own
    certificate first.
    """

    signers = re.findall(r"^\s*Signer #(\d+):\s*$", keytool_output, re.MULTILINE)
    if signers != ["1"]:
        raise PolicyError(
            f"Distributable bundle must have exactly one signer; found {len(signers)}."
        )
    owner = re.search(r"^\s*Certificate owner:\s*(.+)$", keytool_output, re.MULTILINE)
    if owner and "Android Debug" in owner.group(1):
        raise PolicyError("Android debug certificate is forbidden for distributables.")
    certificates = re.findall(
        r"-----BEGIN CERTIFICATE-----\s+(.*?)\s+-----END CERTIFICATE-----",
        keytool_output,
        re.DOTALL,
    )
    if not certificates:
        raise PolicyError("keytool did not report the bundle signer's certificate.")
    body = "".join(certificates[0].split())
    try:
        der = base64.b64decode(body, validate=True)
    except (binascii.Error, ValueError) as error:
        raise PolicyError(
            f"keytool reported an unreadable bundle signer certificate: {error}"
        ) from error
    lines = [body[start : start + 64] for start in range(0, len(body), 64)]
    pem = "\n".join(
        ["-----BEGIN CERTIFICATE-----", *lines, "-----END CERTIFICATE-----", ""]
    )
    return hashlib.sha256(der).hexdigest(), pem


def verify_bundle_signature(
    bundle_path: Path,
    *,
    keytool: Path,
    jarsigner: Path,
    expected_certificate_sha256: str,
    work_dir: Path,
) -> str:
    """Require one signer, the pinned certificate, and a fully signed bundle."""

    english = "-J-Duser.language=en"
    printed = _run(
        [str(keytool), english, "-printcert", "-rfc", "-jarfile", str(bundle_path)]
    ).stdout
    actual_digest, pem = bundle_signer_certificate(printed)
    expected_digest = normalize_certificate_sha256(expected_certificate_sha256)
    if actual_digest != expected_digest:
        raise PolicyError(
            "Bundle signing certificate mismatch: "
            f"found {actual_digest}, expected {expected_digest}."
        )
    # Trust exactly the certificate that just matched the pin, so -strict does
    # not fail on a self-signed chain but still fails on unsigned or altered
    # entries, an expired certificate, or any other signer.
    certificate_file = work_dir / "bundle-signer.pem"
    trust_store = work_dir / "bundle-signer-trust.p12"
    certificate_file.write_text(pem, encoding="ascii")
    _run(
        [
            str(keytool),
            english,
            "-importcert",
            "-noprompt",
            "-alias",
            "bundle-signer",
            "-file",
            str(certificate_file),
            "-keystore",
            str(trust_store),
            "-storetype",
            "PKCS12",
            "-storepass",
            TRUST_STORE_PASSWORD,
        ]
    )
    verified = _run(
        [
            str(jarsigner),
            english,
            "-verify",
            "-strict",
            "-keystore",
            str(trust_store),
            "-storepass",
            TRUST_STORE_PASSWORD,
            str(bundle_path),
        ],
        allow_failure=True,
    )
    if verified.returncode != 0 or "jar verified." not in [
        line.strip() for line in verified.stdout.splitlines()
    ]:
        raise PolicyError(
            "jarsigner -verify -strict rejected the distributable bundle:\n"
            f"{verified.stdout.strip()}"
        )
    return actual_digest


def inspect_packaged_contents(aapt2: Path, apk_path: Path) -> ManifestSummary:
    """Run every content check on one binary-format APK."""

    validate_apk_dex_markers(apk_path)
    try:
        with zipfile.ZipFile(apk_path) as apk:
            validate_native_libraries(apk.namelist())
    except (OSError, zipfile.BadZipFile) as error:
        raise PolicyError(f"Could not list packaged files: {error}") from error

    manifest_output = _run(
        [str(aapt2), "dump", "xmltree", str(apk_path), "--file", "AndroidManifest.xml"]
    ).stdout
    manifest_summary = validate_manifest(parse_aapt2_xmltree(manifest_output))

    badging_output = _run([str(aapt2), "dump", "badging", str(apk_path)]).stdout
    validate_badging(badging_output)

    resources_output = _run(
        [str(aapt2), "dump", "resources", str(apk_path)]
    ).stdout
    resource_policies = (
        ("network_security_config", validate_network_security_config),
        (
            "data_extraction_rules",
            lambda root: validate_backup_rules(root, "data-extraction-rules"),
        ),
        (
            "full_backup_rules",
            lambda root: validate_backup_rules(root, "full-backup-content"),
        ),
        (FILE_PROVIDER_PATHS_RESOURCE, validate_file_provider_paths),
    )
    manifest_policy_references = dict(
        manifest_summary.policy_resource_references
    )
    for resource_name, validator in resource_policies:
        reference = manifest_policy_references.get(resource_name)
        if reference is None:
            raise PolicyError(
                f"The manifest does not reference the xml/{resource_name} resource."
            )
        for compiled_path in locate_compiled_xml_variants(
            resources_output, resource_name, reference
        ):
            compiled_output = _run(
                [
                    str(aapt2),
                    "dump",
                    "xmltree",
                    str(apk_path),
                    "--file",
                    compiled_path,
                ]
            ).stdout
            validator(parse_aapt2_xmltree(compiled_output))
    return manifest_summary


def verify_artifact(args: argparse.Namespace) -> None:
    script_path = Path(__file__).resolve()
    project_root = script_path.parent.parent
    is_bundle = args.bundle is not None
    artifact_kind = "Bundle" if is_bundle else "APK"
    artifact_path = Path(args.bundle if is_bundle else args.apk).expanduser().resolve()
    mapping_path = Path(args.mapping).expanduser().resolve()
    if not artifact_path.is_file():
        raise PolicyError(f"{artifact_kind} is missing: {artifact_path}")

    expect_unsigned = args.allow_unsigned_verification_artifact
    expected_certificate = (
        None
        if expect_unsigned
        else read_pinned_certificate_sha256(
            script_path.parent / PINNED_CERTIFICATE_FILE
        )
    )
    aapt2 = find_android_tool("aapt2", args.aapt2, project_root)
    tools = {"aapt2": aapt2}
    validate_mapping(mapping_path)

    if is_bundle:
        with tempfile.TemporaryDirectory(prefix="ca-bundle-check-") as work:
            work_dir = Path(work)
            try:
                with zipfile.ZipFile(artifact_path) as bundle:
                    validate_bundle_layout(
                        [
                            info.filename
                            for info in bundle.infolist()
                            if not info.is_dir()
                        ],
                        expect_unsigned=expect_unsigned,
                    )
                    validate_bundle_mapping(bundle, mapping_path)
                    write_base_module_apk(bundle, work_dir / "base-proto.apk")
            except (OSError, zipfile.BadZipFile, KeyError) as error:
                raise PolicyError(f"Could not read the bundle: {error}") from error
            module_apk = work_dir / "base.apk"
            _run(
                [
                    str(aapt2),
                    "convert",
                    "--output-format",
                    "binary",
                    "-o",
                    str(module_apk),
                    str(work_dir / "base-proto.apk"),
                ]
            )
            manifest_summary = inspect_packaged_contents(aapt2, module_apk)
            certificate = None
            if expected_certificate is not None:
                tools["keytool"] = find_jdk_tool("keytool", args.java_home)
                tools["jarsigner"] = find_jdk_tool("jarsigner", args.java_home)
                certificate = verify_bundle_signature(
                    artifact_path,
                    keytool=tools["keytool"],
                    jarsigner=tools["jarsigner"],
                    expected_certificate_sha256=expected_certificate,
                    work_dir=work_dir,
                )
    else:
        tools["apksigner"] = find_android_tool(
            "apksigner", args.apksigner, project_root
        )
        manifest_summary = inspect_packaged_contents(aapt2, artifact_path)
        certificate = verify_signature(
            tools["apksigner"],
            artifact_path,
            expect_unsigned=expect_unsigned,
            expected_certificate_sha256=expected_certificate,
        )

    signature_status = (
        "unsigned CI verification artifact"
        if certificate is None
        else f"pinned certificate SHA-256 {certificate}"
    )
    print(
        f"{artifact_kind} policy verification passed:\n"
        f"  {artifact_kind}: {artifact_path}\n"
        f"  package: {manifest_summary.package_name}\n"
        f"  permissions: {', '.join(sorted(manifest_summary.platform_permissions))}\n"
        "  exported: "
        + ", ".join(
            f"{kind}:{name}"
            for kind, name in sorted(manifest_summary.exported_components)
        )
        + "\n"
        f"  signing: {signature_status}\n"
        f"  R8 mapping: {mapping_path}\n"
        "  tools: " + ", ".join(str(path) for path in tools.values())
    )


def parse_args(argv: Sequence[str]) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__)
    artifact = parser.add_mutually_exclusive_group(required=True)
    artifact.add_argument("--apk", help="APK to inspect.")
    artifact.add_argument(
        "--bundle",
        help="Android App Bundle (.aab) to inspect through its base module.",
    )
    parser.add_argument(
        "--mapping",
        required=True,
        help="R8 mapping.txt produced for the exact variant.",
    )
    signing = parser.add_mutually_exclusive_group(required=True)
    signing.add_argument(
        "--allow-unsigned-verification-artifact",
        action="store_true",
        help="Permit only the intentionally unsigned, non-distributable CI artifact.",
    )
    signing.add_argument(
        "--pinned-release-certificate",
        action="store_true",
        help="Require a distributable signed by the certificate committed in "
        f"scripts/{PINNED_CERTIFICATE_FILE}.",
    )
    parser.add_argument("--aapt2", help="Explicit aapt2 path.")
    parser.add_argument("--apksigner", help="Explicit apksigner path.")
    parser.add_argument(
        "--java-home",
        help="JDK whose keytool and jarsigner check a signed bundle "
        "(default: JAVA_HOME, then PATH).",
    )
    return parser.parse_args(argv)


def main(argv: Sequence[str] | None = None) -> int:
    args = parse_args(argv if argv is not None else sys.argv[1:])
    try:
        verify_artifact(args)
    except PolicyError as error:
        artifact_kind = "Bundle" if args.bundle is not None else "APK"
        print(f"{artifact_kind} policy verification failed:\n{error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
