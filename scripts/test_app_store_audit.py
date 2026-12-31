from __future__ import annotations

import contextlib
import importlib.util
import io
import json
import plistlib
import struct
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("pam_app_store_audit", ROOT / "scripts" / "app-store-audit.py")
assert SPEC is not None and SPEC.loader is not None
AUDIT = importlib.util.module_from_spec(SPEC)
# Dataclasses resolve string annotations through sys.modules.
sys.modules[SPEC.name] = AUDIT
SPEC.loader.exec_module(AUDIT)

ANDROID_NS = "http://schemas.android.com/apk/res/android"


def plist(value: dict[str, object], fmt: plistlib.PlistFormat = plistlib.FMT_XML) -> bytes:
    return plistlib.dumps(value, fmt=fmt)


def macho(
    dylibs: list[str] = (),
    section_entitlements: bytes | None = None,
    signature_entitlements: bytes | None = None,
    body: bytes = b"",
    sections: list[tuple[bytes, bytes]] = (),
) -> bytes:
    """A little-endian 64-bit Mach-O with the given load commands."""
    commands: list[bytes] = []
    payload = bytearray(body)
    # Payload offsets are patched once the header size is known.
    pending: list[tuple[int, int, bytes]] = []
    for name in dylibs:
        raw = name.encode() + b"\0"
        size = (24 + len(raw) + 7) // 8 * 8
        commands.append(struct.pack("<IIIIII", 0xC, size, 24, 0, 0x10000, 0x10000) + raw.ljust(size - 24, b"\0"))
    if section_entitlements is not None:
        segment = struct.pack("<II16sQQQQiiII", 0x19, 72 + 80, b"__TEXT", 0, 0, 0, 0, 5, 5, 1, 0)
        section = struct.pack("<16s16sQQIIIIIIII", b"__entitlements", b"__TEXT", 0, len(section_entitlements), 0, 0, 0, 0, 0, 0, 0, 0)
        pending.append((len(commands), 72 + 48, section_entitlements))
        commands.append(segment + section)
    for segment_name in dict.fromkeys(segment for segment, _ in sections):
        # Empty (segment, section) headers: the audit reads names, not contents.
        names = [name for segment, name in sections if segment == segment_name]
        segment = struct.pack("<II16sQQQQiiII", 0x19, 72 + 80 * len(names), segment_name, 0, 0, 0, 0, 3, 3, len(names), 0)
        for name in names:
            segment += struct.pack("<16s16sQQIIIIIIII", name, segment_name, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)
        commands.append(segment)
    if signature_entitlements is not None:
        blob = struct.pack(">II", 0xFADE7171, 8 + len(signature_entitlements)) + signature_entitlements
        directory = struct.pack(">II", 0xFADE0C02, 8)  # an unrelated blob first
        superblob = struct.pack(">III", 0xFADE0CC0, 12 + 16 + len(directory) + len(blob), 2)
        superblob += struct.pack(">II", 0, 12 + 16) + struct.pack(">II", 5, 12 + 16 + len(directory))
        superblob += directory + blob
        pending.append((len(commands), 8, superblob))
        commands.append(struct.pack("<IIII", 0x1D, 16, 0, len(superblob)))
    sizeofcmds = sum(len(command) for command in commands)
    header = 32
    image = bytearray(struct.pack("<8I", 0xFEEDFACF, 0x100000C, 0, 2, len(commands), sizeofcmds, 0, 0))
    for command in commands:
        image += command
    image += payload
    for index, field, data in pending:
        at = header + sum(len(command) for command in commands[:index]) + field
        struct.pack_into("<I", image, at, len(image))
        image += data
    return bytes(image)


def fat(*slices: bytes) -> bytes:
    header = struct.pack(">II", 0xCAFEBABE, len(slices))
    offset = 8 + 20 * len(slices)
    entries, body = b"", b""
    for data in slices:
        entries += struct.pack(">iiIII", 0x100000C, 0, offset + len(body), len(data), 0)
        body += data
    return header + entries + body


def axml(root: tuple[str, dict[str, object], list]) -> bytes:
    """Binary XML the way aapt2 writes it, with a UTF-16 string pool.

    A value is a string, or (data type, data) for a typed value without a raw
    string: aapt2 writes flags such as foregroundServiceType (0x11) and
    resource references (0x01) that way.
    """
    strings: list[str] = []

    def index(value: str) -> int:
        if value not in strings:
            strings.append(value)
        return strings.index(value)

    chunks: list[bytes] = []

    def element(node: tuple[str, dict[str, str], list]) -> None:
        name, attributes, children = node
        attrs = b""
        for key, value in attributes.items():
            namespace = -1
            if key.startswith("android:"):
                namespace, key = index(ANDROID_NS), key.split(":", 1)[1]
            if isinstance(value, tuple):
                data_type, data = value
                attrs += struct.pack("<iiiHBBI", namespace, index(key), -1, 8, 0, data_type, data)
            else:
                attrs += struct.pack("<iiiHBBI", namespace, index(key), index(value), 8, 0, 0x03, index(value))
        body = struct.pack("<iiHHHHHH", -1, index(name), 20, 20, len(attributes), 0, 0, 0) + attrs
        chunks.append(struct.pack("<HHIII", 0x0102, 16, 16 + len(body), 1, 0xFFFFFFFF) + body)
        for child in children:
            element(child)
        end = struct.pack("<ii", -1, index(name))
        chunks.append(struct.pack("<HHIII", 0x0103, 16, 16 + len(end), 1, 0xFFFFFFFF) + end)

    element(root)
    encoded = b"".join(struct.pack("<H", len(value)) + value.encode("utf-16-le") + b"\0\0" for value in strings)
    offsets, at = b"", 0
    for value in strings:
        offsets += struct.pack("<I", at)
        at += 2 + len(value) * 2 + 2
    encoded = encoded.ljust((len(encoded) + 3) // 4 * 4, b"\0")
    start = 28 + len(offsets)
    pool = struct.pack("<HHIIIIII", 0x0001, 28, start + len(encoded), len(strings), 0, 0, start, 0) + offsets + encoded
    body = pool + b"".join(chunks)
    return struct.pack("<HHI", 0x0003, 8, 8 + len(body)) + body


class Fixture(unittest.TestCase):
    def setUp(self) -> None:
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)

    def write(self, relative: str, data: bytes) -> Path:
        path = self.root / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)
        return path

    def app(self, info: dict[str, object] | None = None, executable: bytes | None = None) -> Path:
        base = {"CFBundleExecutable": "App", "CFBundleIdentifier": "dev.pam.payments"}
        self.write("App.app/Info.plist", plist({**base, **(info or {})}, plistlib.FMT_BINARY))
        self.write("App.app/App", executable if executable is not None else macho(["/usr/lib/libSystem.B.dylib"]))
        return self.root / "App.app"

    def rules(self, report) -> set[tuple[str, str, str]]:
        return {(finding["capability"], finding["rule"], finding["detail"]) for finding in report.findings}

    def allowed_rules(self, report) -> set[tuple[str, str, str]]:
        return {(finding["capability"], finding["rule"], finding["detail"]) for finding in report.allowed_findings}


class IosTest(Fixture):
    def test_a_plain_app_passes_and_reports_what_it_inspected(self) -> None:
        report = AUDIT.run("ios", self.app(), [], [])
        self.assertEqual([], report.findings)
        self.assertEqual({"bundles": 1, "files": 2, "infoPlists": 1, "machO": 1}, report.inspected)

    def test_background_modes_fail_unless_the_app_needs_them(self) -> None:
        # Board #738 (A3): the core host declared remote-notification in every app.
        target = self.app({"UIBackgroundModes": ["remote-notification"]})
        self.assertEqual(
            {("background", "background-mode", "UIBackgroundModes = remote-notification")},
            self.rules(AUDIT.run("ios", target, [], [])),
        )
        allowed = AUDIT.run("ios", target, [], [], ["remote-notification"])
        self.assertEqual([], allowed.findings)
        # An allowed mode stays in the report as evidence, like --allow.
        self.assertEqual(
            {("background", "background-mode", "UIBackgroundModes = remote-notification")},
            self.allowed_rules(allowed),
        )
        self.assertIn("allowed background/background-mode: UIBackgroundModes = remote-notification", AUDIT.render(allowed))

    def test_the_message_intent_the_core_host_declared_fails(self) -> None:
        # Board #734: ios-host/App/Info.plist shipped this in every app.
        report = AUDIT.run("ios", self.app({"NSUserActivityTypes": ["INSendMessageIntent"]}), [], [])
        self.assertIn(("messaging", "intent", "NSUserActivityTypes = INSendMessageIntent"), self.rules(report))
        self.assertTrue(all(finding["resource"] == "Info.plist" for finding in report.findings))

    def test_call_intents_and_voip_fail_as_calling(self) -> None:
        report = AUDIT.run(
            "ios",
            self.app({"INIntentsSupported": ["INStartCallIntent"], "UIBackgroundModes": ["voip", "audio"]}),
            [],
            [],
        )
        rules = self.rules(report)
        self.assertIn(("calling", "intent", "INIntentsSupported = INStartCallIntent"), rules)
        self.assertIn(("calling", "background-mode", "UIBackgroundModes = voip"), rules)
        self.assertIn(("background", "background-mode", "UIBackgroundModes = audio"), rules)
        # voip is calling even when every other mode is allowed.
        allowed = AUDIT.run("ios", self.root / "App.app", [], [], ["voip", "audio"])
        self.assertIn(("calling", "background-mode", "UIBackgroundModes = voip"), self.rules(allowed))

    def test_linked_frameworks_fail_by_capability(self) -> None:
        binary = macho([
            "/usr/lib/libSystem.B.dylib",
            "/System/Library/Frameworks/CallKit.framework/CallKit",
            "/System/Library/Frameworks/MessageUI.framework/MessageUI",
            "/System/Library/Frameworks/UserNotifications.framework/UserNotifications",
        ])
        rules = self.rules(AUDIT.run("ios", self.app(executable=binary), [], []))
        self.assertEqual(
            {
                ("calling", "framework", "/System/Library/Frameworks/CallKit.framework/CallKit"),
                ("messaging", "framework", "/System/Library/Frameworks/MessageUI.framework/MessageUI"),
            },
            rules,
        )

    def test_objective_c_class_references_in_the_binary_fail(self) -> None:
        body = b"\0_OBJC_CLASS_$_UNTextInputNotificationAction\0_OBJC_CLASS_$_PKPushRegistry\0"
        rules = self.rules(AUDIT.run("ios", self.app(executable=macho(body=body)), [], []))
        self.assertEqual(
            {("messaging", "symbol", "UNTextInputNotificationAction"), ("calling", "symbol", "PKPushRegistry")},
            rules,
        )

    def test_entitlements_embedded_in_the_simulator_section_and_the_signature(self) -> None:
        communication = plist({"com.apple.developer.usernotifications.communication": True})
        voip = plist({"com.apple.developer.pushkit.unrestricted-voip": True, "aps-environment": "production"})
        for binary in (macho(section_entitlements=communication), macho(signature_entitlements=voip)):
            with self.subTest(binary=len(binary)):
                report = AUDIT.run("ios", self.app(executable=binary), [], [])
                details = {finding["detail"] for finding in report.findings if finding["rule"] == "entitlement"}
                self.assertEqual(1, len(details))
                self.assertEqual(1, report.inspected["entitlements"])

    def test_a_binary_built_with_code_coverage_fails_and_no_allow_lets_it_through(self) -> None:
        # Without a shared scheme, xcodebuild builds the app with
        # the coverage of the scheme it creates (swiftc -profile-generate).
        instrumented = macho(
            ["/usr/lib/libSystem.B.dylib"],
            sections=[
                (b"__TEXT", b"__text"),
                (b"__DATA", b"__data"),
                (b"__DATA", b"__llvm_prf_cnts"),
                (b"__DATA", b"__llvm_prf_data"),
                (b"__DATA", b"__llvm_prf_names"),
                (b"__LLVM_COV", b"__llvm_covfun"),
                (b"__LLVM_COV", b"__llvm_covmap"),
            ],
        )
        report = AUDIT.run("ios", self.app(executable=instrumented), list(AUDIT.CAPABILITIES), [])
        self.assertEqual(
            [{
                "capability": "coverage-instrumentation",
                "rule": "llvm-profile",
                "resource": "App",
                "detail": "built with code coverage (swiftc -profile-generate or clang -fprofile-instr-generate): "
                "__DATA,__llvm_prf_cnts, __DATA,__llvm_prf_data, __DATA,__llvm_prf_names, __LLVM_COV,__llvm_covfun, "
                "__LLVM_COV,__llvm_covmap; every instrumented function bumps a counter and the binary carries the build "
                "machine's source paths",
            }],
            report.findings,
        )
        rendered = AUDIT.render(report)
        self.assertIn("ENABLE_CODE_COVERAGE=NO CLANG_COVERAGE_MAPPING=NO", rendered)
        self.assertNotIn("guideline 2.5.19", rendered)
        # One instrumented slice of a fat binary is enough.
        fat_report = AUDIT.run("ios", self.app(executable=fat(macho(), instrumented)), [], [])
        self.assertEqual({"coverage-instrumentation"}, {finding["capability"] for finding in fat_report.findings})

    def test_sections_that_are_not_profile_data_pass(self) -> None:
        binary = macho(sections=[(b"__TEXT", b"__text"), (b"__DATA", b"__llvm_addrsig"), (b"__DATA", b"__llvm_prf")])
        self.assertEqual([], AUDIT.run("ios", self.app(executable=binary), [], []).findings)

    def test_a_false_entitlement_is_not_a_capability(self) -> None:
        self.write("App.entitlements", plist({"com.apple.developer.usernotifications.communication": False}))
        report = AUDIT.run("ios", self.root, [], [])
        self.assertEqual([], [finding for finding in report.findings if finding["rule"] == "entitlement"])

    def test_fat_binaries_are_read_slice_by_slice_and_static_archives_by_bytes(self) -> None:
        archive = b"!<arch>\nCXCallController\n"
        binary = fat(macho(["/System/Library/Frameworks/PushKit.framework/PushKit"]), archive)
        rules = self.rules(AUDIT.run("ios", self.app(executable=binary), [], []))
        self.assertIn(("calling", "framework", "/System/Library/Frameworks/PushKit.framework/PushKit"), rules)
        self.assertIn(("calling", "symbol", "CXCallController"), rules)

    def test_a_java_class_file_is_not_a_fat_binary(self) -> None:
        self.assertIsNone(AUDIT.macho_slices(struct.pack(">IHH", 0xCAFEBABE, 0, 65)))

    def test_allowed_capabilities_and_permissions_pass(self) -> None:
        target = self.app({
            "NSUserActivityTypes": ["INSendMessageIntent", "INStartCallIntent"],
            "NSCameraUsageDescription": "Scan the receipt",
        })
        self.assertEqual(
            {("permissions", "usage-description", "NSCameraUsageDescription")},
            self.rules(AUDIT.run("ios", target, ["messaging", "calling"], [])),
        )
        allowed = AUDIT.run("ios", target, ["messaging", "calling"], ["NSCameraUsageDescription"])
        self.assertEqual([], allowed.findings)
        self.assertIn(("permissions", "usage-description", "NSCameraUsageDescription"), self.allowed_rules(allowed))

    def test_a_call_directory_extension_fails(self) -> None:
        self.app()
        self.write(
            "App.app/PlugIns/Calls.appex/Info.plist",
            plist({"NSExtension": {"NSExtensionPointIdentifier": "com.apple.callkit.call-directory"}}),
        )
        self.assertIn(
            ("calling", "extension", "NSExtensionPointIdentifier = com.apple.callkit.call-directory"),
            self.rules(AUDIT.run("ios", self.root / "App.app", [], [])),
        )

    def test_device_apis_the_app_never_asks_for_fail_by_capability(self) -> None:
        # Board #738 (A2): what the minimal app must not link.
        binary = macho(
            [
                "/System/Library/Frameworks/CoreLocation.framework/CoreLocation",
                "/System/Library/Frameworks/CoreBluetooth.framework/CoreBluetooth",
                "/System/Library/Frameworks/Contacts.framework/Contacts",
                "/System/Library/Frameworks/Photos.framework/Photos",
                "/System/Library/Frameworks/ContactsUI.framework/ContactsUI",
                "/System/Library/Frameworks/PhotosUI.framework/PhotosUI",
            ],
            body=b"\0_OBJC_CLASS_$_AVCaptureDevice\0_OBJC_CLASS_$_CNContactPickerViewController\0"
            b"_OBJC_CLASS_$_MFMessageComposeViewController\0",
        )
        report = AUDIT.run("ios", self.app(executable=binary), [], [])
        self.assertEqual(
            {"bluetooth", "location", "contacts", "photos", "camera", "messaging"},
            {finding["capability"] for finding in report.findings},
        )
        # The pickers that need no permission are not findings.
        details = " ".join(finding["detail"] for finding in report.findings)
        self.assertNotIn("ContactsUI", details)
        self.assertNotIn("PhotosUI", details)
        self.assertNotIn("CNContactPickerViewController", details)
        allowed = AUDIT.run(
            "ios", self.root / "App.app", ["bluetooth", "location", "contacts", "photos", "camera", "messaging"], []
        )
        self.assertEqual([], allowed.findings)
        # Allowed capability stays in the report as evidence.
        self.assertEqual(
            {"bluetooth", "location", "contacts", "photos", "camera", "messaging"},
            {finding["capability"] for finding in allowed.allowed_findings},
        )
        pickers = macho(body=b"\0_OBJC_CLASS_$_CNContactPickerViewController\0_OBJC_CLASS_$_PHPickerViewController\0")
        self.assertEqual([], AUDIT.run("ios", self.app(executable=pickers), [], []).findings)

    def test_a_bundle_calling_a_required_reason_api_needs_a_privacy_manifest(self) -> None:
        # Board #740 (A5): every .appex too, not only the app.
        self.app()
        self.write(
            "App.app/PlugIns/Share.appex/Info.plist",
            plist({"CFBundleExecutable": "Share", "NSExtension": {"NSExtensionPointIdentifier": "com.apple.share-services"}}),
        )
        self.write("App.app/PlugIns/Share.appex/Share", macho(body=b"\0_OBJC_CLASS_$_NSUserDefaults\0_stat\0"))
        report = AUDIT.run("ios", self.root / "App.app", [], [])
        self.assertEqual(
            [{
                "capability": "privacy-manifest",
                "rule": "required-reason-api",
                "resource": "PlugIns/Share.appex",
                "detail": "no PrivacyInfo.xcprivacy for file timestamp, user defaults",
            }],
            report.findings,
        )
        self.write("App.app/PlugIns/Share.appex/PrivacyInfo.xcprivacy", plist({"NSPrivacyAccessedAPITypes": []}))
        self.assertEqual([], AUDIT.run("ios", self.root / "App.app", [], []).findings)

    def test_c_symbols_match_whole_names_only(self) -> None:
        binary = macho(body=b"\0_status_bar\0_statistics\0_mach_absolute_time_ns\0")
        self.assertEqual([], AUDIT.run("ios", self.app(executable=binary), [], []).findings)

    def test_declarations_only_reads_plists_and_entitlements_not_sources(self) -> None:
        # QA repro (#734): a generated Xcode project keeps the conversation
        # sources the plugin's #if leaves out of the binary.
        project = self.root / "App"
        self.write("App/App/Info.plist", plist({"UIBackgroundModes": ["remote-notification"]}))
        self.write("App/App/PamNativeApp.entitlements", plist({"aps-environment": "production"}))
        self.write("App/PamNativePlugins/Sources/PamConversationNotifications.swift", b"UNTextInputNotificationAction")
        self.assertIn(
            ("messaging", "symbol", "UNTextInputNotificationAction"),
            self.rules(AUDIT.run("ios", project, [], [], ["remote-notification"])),
        )
        report = AUDIT.run("ios", project, [], [], ["remote-notification"], declarations_only=True)
        self.assertEqual([], report.findings)
        self.assertEqual({"entitlements": 1, "files": 2, "infoPlists": 1}, report.inspected)
        report = AUDIT.run("ios", project, [], [], declarations_only=True)
        self.assertEqual({("background", "background-mode", "UIBackgroundModes = remote-notification")}, self.rules(report))

    def test_tel_links_are_notes_not_findings(self) -> None:
        source = b'return URL(string: "tel:\\(digits)")'
        report = AUDIT.run("ios", self.app(executable=macho(body=source)), [], [])
        self.assertEqual([], report.findings)
        self.assertEqual("tel:", report.notes[0]["detail"])

    def test_an_ipa_is_audited_from_its_payload(self) -> None:
        self.app({"NSUserActivityTypes": ["INSendMessageIntent"]})
        ipa = self.root / "App.ipa"
        with zipfile.ZipFile(ipa, "w") as archive:
            for path in (self.root / "App.app").iterdir():
                archive.write(path, f"Payload/App.app/{path.name}")
        report = AUDIT.run("ios", ipa, [], [])
        self.assertEqual("App.ipa", report.target)
        self.assertIn("Payload/App.app/Info.plist", {finding["resource"] for finding in report.findings})

    def test_unsafe_archive_paths_are_refused(self) -> None:
        ipa = self.root / "evil.ipa"
        with zipfile.ZipFile(ipa, "w") as archive:
            archive.writestr("../outside", b"x")
        with self.assertRaisesRegex(AUDIT.AuditError, "unsafe path"):
            AUDIT.run("ios", ipa, [], [])

    def test_unreadable_input_is_an_error_not_a_pass(self) -> None:
        self.write("App.app/Info.plist", b"not a plist")
        with self.assertRaisesRegex(AUDIT.AuditError, "unreadable property list"):
            AUDIT.run("ios", self.root / "App.app", [], [])
        truncated = macho(["/usr/lib/libSystem.B.dylib"])[:40]
        self.write("App.app/Info.plist", plist({}))
        self.write("App.app/App", truncated)
        with self.assertRaisesRegex(AUDIT.AuditError, "past the end"):
            AUDIT.run("ios", self.root / "App.app", [], [])
        with self.assertRaisesRegex(AUDIT.AuditError, "is empty"):
            (self.root / "empty").mkdir()
            AUDIT.run("ios", self.root / "empty", [], [])


class AndroidTest(Fixture):
    MANIFEST = f"""<?xml version="1.0" encoding="utf-8"?>
<manifest xmlns:android="{ANDROID_NS}" package="dev.pam.payments">
    <uses-permission android:name="android.permission.INTERNET" />
    <uses-permission android:name="android.permission.POST_NOTIFICATIONS" />
    <uses-permission android:name="android.permission.READ_PHONE_STATE" />
    <uses-permission-sdk-23 android:name="android.permission.RECEIVE_SMS" />
    <uses-permission android:name="com.google.android.c2dm.permission.RECEIVE" />
    <application>
        <service android:name=".Calls" android:permission="android.permission.BIND_TELECOM_CONNECTION_SERVICE"
            android:foregroundServiceType="microphone|phoneCall">
            <intent-filter><action android:name="android.telecom.ConnectionService" /></intent-filter>
        </service>
        <activity android:name=".Compose">
            <intent-filter>
                <action android:name="android.intent.action.SENDTO" />
                <data android:scheme="smsto" />
            </intent-filter>
        </activity>
        <service android:name=".Push">
            <intent-filter><action android:name="com.google.firebase.MESSAGING_EVENT" /></intent-filter>
        </service>
    </application>
</manifest>
"""

    def test_a_merged_manifest_reports_calling_messaging_and_unrequested_permissions(self) -> None:
        report = AUDIT.run("android", self.write("AndroidManifest.xml", self.MANIFEST.encode()), [], [])
        self.assertEqual(
            {
                ("permissions", "permission", "android.permission.POST_NOTIFICATIONS"),
                ("calling", "permission", "android.permission.READ_PHONE_STATE"),
                ("messaging", "permission", "android.permission.RECEIVE_SMS"),
                ("calling", "component-permission", "android.permission.BIND_TELECOM_CONNECTION_SERVICE"),
                ("calling", "foreground-service", "phoneCall"),
                ("calling", "intent-filter", "android.telecom.ConnectionService"),
                ("messaging", "intent-filter", "scheme smsto:"),
            },
            self.rules(report),
        )
        self.assertEqual({"components": 3, "manifests": 1, "permissions": 5}, report.inspected)

    def test_allowed_capabilities_and_permissions_pass(self) -> None:
        manifest = self.write("AndroidManifest.xml", self.MANIFEST.encode())
        report = AUDIT.run("android", manifest, ["calling", "messaging"], ["android.permission.POST_NOTIFICATIONS"])
        self.assertEqual([], report.findings)
        self.assertIn(("permissions", "permission", "android.permission.POST_NOTIFICATIONS"), self.allowed_rules(report))
        # The short name works too.
        short = AUDIT.run("android", manifest, ["calling", "messaging"], ["POST_NOTIFICATIONS"])
        self.assertEqual([], short.findings)
        self.assertIn(("permissions", "permission", "android.permission.POST_NOTIFICATIONS"), self.allowed_rules(short))

    def test_an_apk_manifest_in_binary_xml_is_decoded(self) -> None:
        tree = (
            "manifest",
            {"package": "dev.pam.payments"},
            [
                ("uses-permission", {"android:name": "android.permission.INTERNET"}, []),
                ("uses-permission", {"android:name": "android.permission.CALL_PHONE"}, []),
                ("application", {}, [
                    ("receiver", {"android:name": ".Sms"}, [
                        ("intent-filter", {}, [("action", {"android:name": "android.provider.Telephony.SMS_DELIVER"}, [])]),
                    ]),
                ]),
            ],
        )
        apk = self.root / "app.apk"
        with zipfile.ZipFile(apk, "w") as archive:
            archive.writestr("AndroidManifest.xml", axml(tree))
            archive.writestr("classes.dex", b"dex\n035\0")
        self.assertEqual(
            {
                ("calling", "permission", "android.permission.CALL_PHONE"),
                ("messaging", "intent-filter", "android.provider.Telephony.SMS_DELIVER"),
            },
            self.rules(AUDIT.run("android", apk, [], [])),
        )

    def test_typed_values_of_an_apk_manifest_are_decoded(self) -> None:
        # QA repro (#734): aapt2 writes foregroundServiceType="phoneCall|microphone"
        # as the flags 0x84, and a @string scheme as a reference.
        tree = (
            "manifest",
            {},
            [
                ("application", {}, [
                    ("service", {"android:name": ".Call", "android:foregroundServiceType": (0x11, 0x84)}, []),
                    ("service", {"android:name": ".Video", "android:foregroundServiceType": (0x11, 0xC0)}, []),
                    ("activity", {"android:name": ".Link"}, [
                        ("intent-filter", {}, [("data", {"android:scheme": (0x01, 0x7F010000)}, [])]),
                    ]),
                ]),
            ],
        )
        apk = self.root / "app.apk"
        with zipfile.ZipFile(apk, "w") as archive:
            archive.writestr("AndroidManifest.xml", axml(tree))
        report = AUDIT.run("android", apk, [], [])
        self.assertEqual({("calling", "foreground-service", "phoneCall")}, self.rules(report))
        self.assertEqual("service .Call", report.findings[0]["resource"])
        self.assertEqual(
            [{"rule": "unresolved-scheme", "resource": "activity .Link", "detail": "scheme @0x7f010000"}],
            report.notes,
        )

    def test_service_types_read_names_and_flags(self) -> None:
        self.assertEqual(["phoneCall", "microphone"], AUDIT.service_types("phoneCall|microphone"))
        self.assertEqual(["phoneCall", "microphone"], AUDIT.service_types("132"))
        self.assertEqual(["specialUse"], AUDIT.service_types(str(0x40000000)))
        self.assertEqual([], AUDIT.service_types(""))

    def test_querying_an_sms_composer_is_messaging_but_link_schemes_are_not(self) -> None:
        # Board #737 (A1): pam-native-contacts merged a SENDTO smsto: query into every app.
        manifest = f"""<manifest xmlns:android="{ANDROID_NS}">
            <queries>
                <intent><action android:name="android.intent.action.VIEW" /><data android:scheme="tel" /></intent>
                <intent><action android:name="android.intent.action.VIEW" /><data android:scheme="mailto" /></intent>
                <intent><action android:name="android.intent.action.SENDTO" /><data android:scheme="smsto" /></intent>
                <intent><action android:name="android.intent.action.SENDTO" /><data android:scheme="mms" /></intent>
                <package android:name="com.example.other" />
            </queries>
        </manifest>"""
        path = self.write("AndroidManifest.xml", manifest.encode())
        report = AUDIT.run("android", path, [], [])
        self.assertEqual(
            {("messaging", "query", "scheme smsto:"), ("messaging", "query", "scheme mms:")},
            self.rules(report),
        )
        self.assertTrue(all(finding["resource"] == "queries" for finding in report.findings))
        allowed = AUDIT.run("android", path, ["messaging"], [])
        self.assertEqual([], allowed.findings)
        self.assertIn(("messaging", "query", "scheme smsto:"), self.allowed_rules(allowed))

    def test_the_advertising_id_needs_an_explicit_permission(self) -> None:
        # Board #739 (A4): AD_ID and AdServices come in through AARs.
        manifest = f"""<manifest xmlns:android="{ANDROID_NS}">
            <uses-permission android:name="com.google.android.gms.permission.AD_ID" />
            <uses-permission android:name="android.permission.ACCESS_ADSERVICES_ATTRIBUTION" />
            <uses-permission android:name="android.permission.INTERNET" />
        </manifest>"""
        path = self.write("AndroidManifest.xml", manifest.encode())
        self.assertEqual(
            {
                ("advertising-id", "permission", "com.google.android.gms.permission.AD_ID"),
                ("advertising-id", "permission", "android.permission.ACCESS_ADSERVICES_ATTRIBUTION"),
            },
            self.rules(AUDIT.run("android", path, [], [])),
        )
        allowed = AUDIT.run("android", path, [], ["com.google.android.gms.permission.AD_ID"])
        self.assertEqual(
            {("advertising-id", "permission", "android.permission.ACCESS_ADSERVICES_ATTRIBUTION")},
            self.rules(allowed),
        )
        self.assertEqual(
            {("advertising-id", "permission", "com.google.android.gms.permission.AD_ID")},
            self.allowed_rules(allowed),
        )
        self.assertEqual([], AUDIT.run("android", path, ["advertising-id"], []).findings)

    def test_an_apk_without_a_manifest_is_an_error(self) -> None:
        apk = self.root / "app.apk"
        with zipfile.ZipFile(apk, "w") as archive:
            archive.writestr("classes.dex", b"dex\n035\0")
        with self.assertRaisesRegex(AUDIT.AuditError, "no AndroidManifest.xml"):
            AUDIT.run("android", apk, [], [])


class CliTest(Fixture):
    def main(self, *arguments: str) -> tuple[int, str, str]:
        out, err = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            code = AUDIT.main(list(arguments))
        return code, out.getvalue(), err.getvalue()

    def test_exit_status_and_json_report(self) -> None:
        target = self.app({"NSUserActivityTypes": ["INSendMessageIntent"]})
        report = self.root / "report.json"
        code, out, _ = self.main("ios", str(target), "--report", str(report))
        self.assertEqual(1, code)
        self.assertIn("FAIL messaging/intent: NSUserActivityTypes = INSendMessageIntent (Info.plist)", out)
        written = json.loads(report.read_text())
        self.assertEqual("fail", written["result"])
        self.assertEqual(1, written["schemaVersion"])
        code, out, _ = self.main("ios", str(target), "--allow", "messaging")
        self.assertEqual((0, True), (code, out.startswith("app-store-audit ios App.app: pass")))
        self.assertIn("allowed messaging/intent: NSUserActivityTypes = INSendMessageIntent (Info.plist)", out)

    def test_coverage_instrumentation_is_not_an_allowable_capability(self) -> None:
        err = io.StringIO()
        with contextlib.redirect_stderr(err), self.assertRaises(SystemExit) as exit:
            AUDIT.main(["ios", str(self.app()), "--allow", "coverage-instrumentation"])
        self.assertEqual(2, exit.exception.code)
        self.assertIn("invalid choice: 'coverage-instrumentation'", err.getvalue())

    def test_unreadable_input_exits_2(self) -> None:
        code, _, err = self.main("android", str(self.root / "missing.apk"))
        self.assertEqual(2, code)
        self.assertIn("is not a file", err)


if __name__ == "__main__":
    unittest.main()
