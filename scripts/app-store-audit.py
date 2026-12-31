#!/usr/bin/env python3
"""Audit what a built PAM Native app ships, the way an App Store reviewer sees it.

Apple rejects apps under guideline 2.5.19 ("hidden features") when the binary
or Info.plist carries messaging or calling capability that the app does not
offer (board #734: the core Info.plist declared INSendMessageIntent in every
app). `pam mobile audit` checks what an app *declares*; this script checks
what the build *contains*, so capability that leaks from the host template, a
plugin or a vendor SDK fails CI before it reaches a review.

    app-store-audit.py ios <App.app | App.ipa | directory> [options]
        Every Info.plist and *.entitlements file, the entitlements embedded in
        each Mach-O (code signature blob or the simulator __entitlements
        section), the frameworks each Mach-O links, the bytes of every file
        in the bundle, and a privacy manifest in every .app/.appex whose
        executable calls a required-reason API.

    app-store-audit.py android <app.apk | AndroidManifest.xml> [options]
        The (merged) manifest: permissions, foreground service types and the
        intent filters and bind permissions of telephony and SMS components,
        and the SMS schemes the app queries.

Options:
    --allow CAPABILITY            The app offers this capability on purpose:
                                  messaging, calling, bluetooth, location,
                                  contacts, photos, camera, advertising-id.
    --allow-permission NAME       A runtime permission (iOS usage description
                                  key such as NSCameraUsageDescription, or an
                                  Android permission such as
                                  android.permission.CAMERA) the app requests.
    --allow-background-mode MODE  An iOS UIBackgroundModes entry the app needs
                                  (remote-notification for push).
    --declarations-only           iOS: read only Info.plist and entitlements
                                  files (a generated Xcode project, whose
                                  sources may hold code that #if leaves out).
    --report FILE                 Write the JSON report there.

Exit status: 0 clean, 1 findings, 2 usage or unreadable input. Only the
standard library is used, so the same script runs on Linux and macOS runners.
"""

from __future__ import annotations

import argparse
import json
import plistlib
import re
import struct
import sys
import tempfile
import zipfile
from dataclasses import dataclass, field
from pathlib import Path
from typing import Iterable, Iterator
from xml.etree import ElementTree

CAPABILITIES = (
    "messaging",
    "calling",
    "bluetooth",
    "location",
    "contacts",
    "photos",
    "camera",
    "advertising-id",
)

# Byte markers in any file of an iOS bundle. Each one is a class, constant or
# entitlement only code with that capability references; the Objective-C
# runtime keeps the class names as strings, so linking them is enough. An
# app that links a device API it never asks permission for is rejected at
# upload (a missing purpose string) or reads as dormant capability.
IOS_MARKERS: dict[str, tuple[bytes, ...]] = {
    "messaging": (
        b"INSendMessageIntent",
        b"INSearchForMessagesIntent",
        b"INSetMessageAttributeIntent",
        b"UNTextInputNotificationAction",
        b"MFMessageComposeViewController",
        b"com.apple.developer.usernotifications.communication",
    ),
    "calling": (
        b"INStartCallIntent",
        b"INStartAudioCallIntent",
        b"INStartVideoCallIntent",
        b"INSearchCallHistoryIntent",
        b"CXProvider",
        b"CXCallController",
        b"CXCallObserver",
        b"PKPushRegistry",
        b"PKPushTypeVoIP",
        b"com.apple.developer.pushkit.unrestricted-voip",
    ),
    "bluetooth": (b"CBCentralManager", b"CBPeripheralManager"),
    "location": (b"CLLocationManager",),
    # CNContactPickerViewController needs no permission and is not here.
    "contacts": (b"CNContactStore",),
    # PHPickerViewController (PhotosUI) needs no permission and is not here.
    "photos": (b"PHPhotoLibrary",),
    "camera": (b"AVCaptureDevice",),
}

# Linked frameworks (LC_LOAD_DYLIB and variants) by capability.
IOS_FRAMEWORKS: dict[str, tuple[str, ...]] = {
    "messaging": ("MessageUI", "Messages"),
    "calling": ("CallKit", "PushKit"),
    "bluetooth": ("CoreBluetooth",),
    "location": ("CoreLocation",),
    "contacts": ("Contacts",),
    "photos": ("Photos",),
}

# Required-reason APIs (Apple, "Describing use of required reason API"): a
# bundle whose executable calls one needs a PrivacyInfo.xcprivacy. C symbols
# are matched as whole names in the symbol string table.
REQUIRED_REASON_APIS: dict[str, tuple[bytes, ...]] = {
    "file timestamp": (
        b"NSFileCreationDate",
        b"NSFileModificationDate",
        b"NSURLContentModificationDateKey",
        b"NSURLCreationDateKey",
        b"\0_stat\0",
        b"\0_fstat\0",
        b"\0_lstat\0",
        b"\0_fstatat\0",
        b"\0_getattrlist\0",
        b"\0_fgetattrlist\0",
        b"\0_getattrlistat\0",
        b"\0_getattrlistbulk\0",
    ),
    "system boot time": (b"systemUptime", b"\0_mach_absolute_time\0"),
    "disk space": (
        b"NSFileSystemFreeSize",
        b"NSFileSystemSize",
        b"NSURLVolumeAvailableCapacity",
        b"NSURLVolumeTotalCapacityKey",
        b"\0_statfs\0",
        b"\0_fstatfs\0",
        b"\0_statvfs\0",
        b"\0_fstatvfs\0",
    ),
    "active keyboards": (b"activeInputModes",),
    "user defaults": (b"NSUserDefaults",),
}
PRIVACY_MANIFEST = "PrivacyInfo.xcprivacy"

# NSUserActivityTypes / INIntentsSupported entries by capability.
IOS_INTENT = {
    "messaging": re.compile(r"^IN(Send|Search|Set)Message|Message.*Intent$"),
    "calling": re.compile(r"^IN(Start|Search).*Call|Call.*Intent$"),
}

ENTITLEMENTS = {
    "com.apple.developer.usernotifications.communication": "messaging",
    "com.apple.developer.pushkit.unrestricted-voip": "calling",
}

# Reported, never a finding: a phone number detector that opens tel: links is
# not calling functionality, but the reviewer of a finding wants to see it.
IOS_NOTES = (b"tel:", b"sms:", b"facetime:", b"facetime-audio:")

ANDROID = "{http://schemas.android.com/apk/res/android}"
ANDROID_PERMISSIONS: dict[str, tuple[str, ...]] = {
    "calling": (
        "ACCEPT_HANDOVER",
        "ADD_VOICEMAIL",
        "ANSWER_PHONE_CALLS",
        "BIND_CALL_REDIRECTION_SERVICE",
        "BIND_INCALL_SERVICE",
        "BIND_SCREENING_SERVICE",
        "BIND_TELECOM_CONNECTION_SERVICE",
        "CALL_PHONE",
        "FOREGROUND_SERVICE_PHONE_CALL",
        "MANAGE_ONGOING_CALLS",
        "MANAGE_OWN_CALLS",
        "PROCESS_OUTGOING_CALLS",
        "READ_CALL_LOG",
        "READ_PHONE_NUMBERS",
        "READ_PHONE_STATE",
        "USE_SIP",
        "WRITE_CALL_LOG",
    ),
    "messaging": (
        "BIND_CARRIER_MESSAGING_SERVICE",
        "READ_SMS",
        "RECEIVE_MMS",
        "RECEIVE_SMS",
        "RECEIVE_WAP_PUSH",
        "SEND_RESPOND_VIA_MESSAGE",
        "SEND_SMS",
    ),
}
# Runtime ("dangerous") permissions outside the two capabilities: each must be
# one the app requests on purpose (--allow-permission).
ANDROID_RUNTIME_PERMISSIONS = (
    "ACCESS_BACKGROUND_LOCATION",
    "ACCESS_COARSE_LOCATION",
    "ACCESS_FINE_LOCATION",
    "ACCESS_MEDIA_LOCATION",
    "ACTIVITY_RECOGNITION",
    "BLUETOOTH_ADVERTISE",
    "BLUETOOTH_CONNECT",
    "BLUETOOTH_SCAN",
    "BODY_SENSORS",
    "BODY_SENSORS_BACKGROUND",
    "CAMERA",
    "GET_ACCOUNTS",
    "NEARBY_WIFI_DEVICES",
    "POST_NOTIFICATIONS",
    "READ_CALENDAR",
    "READ_CONTACTS",
    "READ_EXTERNAL_STORAGE",
    "READ_MEDIA_AUDIO",
    "READ_MEDIA_IMAGES",
    "READ_MEDIA_VIDEO",
    "READ_MEDIA_VISUAL_USER_SELECTED",
    "RECORD_AUDIO",
    "UWB_RANGING",
    "WRITE_CALENDAR",
    "WRITE_CONTACTS",
    "WRITE_EXTERNAL_STORAGE",
)
ANDROID_ACTIONS: dict[str, tuple[str, ...]] = {
    "calling": (
        "android.telecom.CallRedirectionService",
        "android.telecom.CallScreeningService",
        "android.telecom.ConnectionService",
        "android.telecom.InCallService",
        "android.intent.action.CALL",
        "android.intent.action.DIAL",
    ),
    "messaging": (
        "android.intent.action.RESPOND_VIA_MESSAGE",
        "android.provider.Telephony.SMS_DELIVER",
        "android.provider.Telephony.WAP_PUSH_DELIVER",
        "android.service.carrier.CarrierMessagingService",
    ),
}
# Advertising ID: only on an explicit --allow-permission (or --allow advertising-id).
ANDROID_ADVERTISING = ("com.google.android.gms.permission.AD_ID",)
ANDROID_ADVERTISING_PREFIX = "android.permission.ACCESS_ADSERVICES_"
ANDROID_SCHEMES = {"tel": "calling", "sms": "messaging", "smsto": "messaging", "mms": "messaging", "mmsto": "messaging"}
# Schemes an app only queries (<queries>, Android 11+ package visibility) when it
# opens an SMS composer. tel: stays out: the host queries VIEW tel: so Linking
# can open the dialer, which is not calling functionality.
ANDROID_QUERY_SCHEMES = {"sms": "messaging", "smsto": "messaging", "mms": "messaging", "mmsto": "messaging"}
ANDROID_SERVICE_TYPES = {"phoneCall": "calling"}
# android:foregroundServiceType flags (android.R.attr), as aapt2 writes them
# into an APK: an integer, not the "phoneCall|microphone" of the source XML.
ANDROID_SERVICE_TYPE_FLAGS = {
    0x1: "dataSync",
    0x2: "mediaPlayback",
    0x4: "phoneCall",
    0x8: "location",
    0x10: "connectedDevice",
    0x20: "mediaProjection",
    0x40: "camera",
    0x80: "microphone",
    0x100: "health",
    0x200: "remoteMessaging",
    0x400: "systemExempted",
    0x800: "shortService",
    0x1000: "fileManagement",
    0x2000: "mediaProcessing",
    0x40000000: "specialUse",
}


def service_types(value: str) -> list[str]:
    """Foreground service type names of a source ("a|b") or binary (flags) value."""
    if value.isdigit():
        flags = int(value)
        return [name for bit, name in ANDROID_SERVICE_TYPE_FLAGS.items() if flags & bit]
    return [part for part in value.split("|") if part]


class AuditError(Exception):
    """Input the audit cannot read (exit status 2)."""


@dataclass
class Report:
    platform: str
    target: str
    allowed: list[str]
    allowed_permissions: list[str]
    allowed_background_modes: list[str] = field(default_factory=list)
    findings: list[dict[str, str]] = field(default_factory=list)
    # What a finding would have been without --allow: still evidence.
    allowed_findings: list[dict[str, str]] = field(default_factory=list)
    notes: list[dict[str, str]] = field(default_factory=list)
    inspected: dict[str, int] = field(default_factory=dict)

    def find(self, capability: str, rule: str, resource: str, detail: str, *, allowed: bool = False) -> None:
        """Record a finding; `allowed` is an --allow-permission or --allow-background-mode match."""
        entry = {"capability": capability, "rule": rule, "resource": resource, "detail": detail}
        target = self.allowed_findings if allowed or capability in self.allowed else self.findings
        if entry not in target:
            target.append(entry)

    def note(self, rule: str, resource: str, detail: str) -> None:
        entry = {"rule": rule, "resource": resource, "detail": detail}
        if entry not in self.notes:
            self.notes.append(entry)

    def count(self, kind: str) -> None:
        self.inspected[kind] = self.inspected.get(kind, 0) + 1

    def as_json(self) -> dict[str, object]:
        return {
            "schemaVersion": 1,
            "platform": self.platform,
            "target": self.target,
            "allowedCapabilities": self.allowed,
            "allowedPermissions": self.allowed_permissions,
            "allowedBackgroundModes": self.allowed_background_modes,
            "inspected": dict(sorted(self.inspected.items())),
            "result": "fail" if self.findings else "pass",
            "findings": self.findings,
            "allowedFindings": self.allowed_findings,
            "notes": self.notes,
        }


# --- Mach-O -----------------------------------------------------------------

FAT_MAGIC = 0xCAFEBABE
FAT_MAGIC_64 = 0xCAFEBABF
MH_MAGIC_64 = 0xFEEDFACF
MH_MAGIC = 0xFEEDFACE
LC_SEGMENT = 0x1
LC_SEGMENT_64 = 0x19
LC_CODE_SIGNATURE = 0x1D
LC_LOAD_DYLIB_COMMANDS = {0xC, 0x20, 0x80000018, 0x8000001F, 0x80000023}
CSMAGIC_EMBEDDED_SIGNATURE = 0xFADE0CC0
CSMAGIC_EMBEDDED_ENTITLEMENTS = 0xFADE7171
# Not a store capability, so no --allow lets it through: a binary built with
# code coverage is not what a store build ships.
BUILD_CAPABILITY = "coverage-instrumentation"
# What clang -fprofile-instr-generate and swiftc -profile-generate (Xcode's
# code coverage) leave in an image: profile counters and coverage mapping, in
# __DATA (__llvm_prf_cnts, __llvm_prf_data, __llvm_prf_names...) and in the
# __LLVM_COV segment (__llvm_covfun, __llvm_covmap).
LLVM_PROFILE_SECTION_PREFIXES = (b"__llvm_prf_", b"__llvm_cov")


@dataclass
class MachO:
    dylibs: list[str]
    entitlements: list[bytes]
    # Profile and coverage sections (LLVM_PROFILE_SECTION_PREFIXES), as "segment,section".
    profile_sections: list[str] = field(default_factory=list)


def macho_slices(data: bytes) -> list[bytes] | None:
    """The thin Mach-O images in `data`, or None when it is not Mach-O."""
    if len(data) < 8:
        return None
    (big,) = struct.unpack_from(">I", data, 0)
    if big in (FAT_MAGIC, FAT_MAGIC_64):
        (count,) = struct.unpack_from(">I", data, 4)
        # Java class files share 0xCAFEBABE; their "count" is a version >= 45.
        if count == 0 or count > 30:
            return None
        slices = []
        stride = 32 if big == FAT_MAGIC_64 else 20
        for index in range(count):
            base = 8 + index * stride
            if big == FAT_MAGIC_64:
                _, _, offset, size = struct.unpack_from(">iiQQ", data, base)
            else:
                _, _, offset, size = struct.unpack_from(">iiII", data, base)
            if offset + size > len(data):
                raise AuditError(f"fat slice {index} runs past the end of the file")
            image = data[offset : offset + size]
            # Fat static libraries hold ar archives, not images: bytes only.
            if len(image) >= 4 and struct.unpack_from("<I", image, 0)[0] in (MH_MAGIC, MH_MAGIC_64):
                slices.append(image)
        return slices
    (little,) = struct.unpack_from("<I", data, 0)
    if little in (MH_MAGIC, MH_MAGIC_64):
        return [data]
    return None


def parse_macho(image: bytes) -> MachO:
    (magic,) = struct.unpack_from("<I", image, 0)
    wide = magic == MH_MAGIC_64
    header = 32 if wide else 28
    _, _, _, _, ncmds, sizeofcmds, _ = struct.unpack_from("<7I", image, 0)
    if header + sizeofcmds > len(image):
        raise AuditError("load commands run past the end of the Mach-O image")
    dylibs: list[str] = []
    entitlements: list[bytes] = []
    profile_sections: list[str] = []
    offset = header
    for _ in range(ncmds):
        cmd, cmdsize = struct.unpack_from("<II", image, offset)
        if cmdsize < 8 or offset + cmdsize > header + sizeofcmds:
            raise AuditError(f"malformed load command 0x{cmd:x}")
        if cmd in LC_LOAD_DYLIB_COMMANDS:
            (name_offset,) = struct.unpack_from("<I", image, offset + 8)
            raw = image[offset + name_offset : offset + cmdsize]
            dylibs.append(raw.split(b"\0", 1)[0].decode("utf-8", "replace"))
        elif cmd in (LC_SEGMENT, LC_SEGMENT_64):
            for name, segment, size, file_offset in _sections(image, offset, wide=cmd == LC_SEGMENT_64):
                # Simulator builds embed the entitlements as a plist in __TEXT,__entitlements.
                if name == b"__entitlements":
                    entitlements.append(image[file_offset : file_offset + size])
                elif name.startswith(LLVM_PROFILE_SECTION_PREFIXES):
                    profile_sections.append(f"{segment.decode()},{name.decode()}")
        elif cmd == LC_CODE_SIGNATURE:
            dataoff, datasize = struct.unpack_from("<II", image, offset + 8)
            entitlements.extend(_signature_entitlements(image[dataoff : dataoff + datasize]))
        offset += cmdsize
    return MachO(dylibs, entitlements, profile_sections)


def _sections(image: bytes, offset: int, *, wide: bool) -> Iterator[tuple[bytes, bytes, int, int]]:
    """(section name, segment name, size, file offset) of each section of the segment command at `offset`."""
    if wide:
        nsects = struct.unpack_from("<I", image, offset + 64)[0]
        base, stride = offset + 72, 80
    else:
        nsects = struct.unpack_from("<I", image, offset + 48)[0]
        base, stride = offset + 56, 68
    for index in range(nsects):
        section = base + index * stride
        name = image[section : section + 16].split(b"\0", 1)[0]
        segment = image[section + 16 : section + 32].split(b"\0", 1)[0]
        if wide:
            size = struct.unpack_from("<Q", image, section + 40)[0]
            file_offset = struct.unpack_from("<I", image, section + 48)[0]
        else:
            size, file_offset = struct.unpack_from("<II", image, section + 36)
        yield name, segment, size, file_offset


def _signature_entitlements(blob: bytes) -> Iterator[bytes]:
    if len(blob) < 12 or struct.unpack_from(">I", blob, 0)[0] != CSMAGIC_EMBEDDED_SIGNATURE:
        return
    (count,) = struct.unpack_from(">I", blob, 8)
    for index in range(count):
        _, offset = struct.unpack_from(">II", blob, 12 + index * 8)
        magic, length = struct.unpack_from(">II", blob, offset)
        if magic == CSMAGIC_EMBEDDED_ENTITLEMENTS:
            yield blob[offset + 8 : offset + length]


# --- iOS --------------------------------------------------------------------


def ios_files(target: Path, scratch: Path) -> tuple[Path, list[Path]]:
    if target.is_file() and zipfile.is_zipfile(target):
        with zipfile.ZipFile(target) as archive:
            for member in archive.infolist():
                name = Path(member.filename)
                if name.is_absolute() or ".." in name.parts:
                    raise AuditError(f"unsafe path in {target.name}: {member.filename}")
            archive.extractall(scratch)
        target = scratch
    if not target.is_dir():
        raise AuditError(f"{target} is neither a directory nor an .ipa/zip archive")
    files = sorted(path for path in target.rglob("*") if path.is_file() and not path.is_symlink())
    if not files:
        raise AuditError(f"{target} is empty")
    return target, files


def audit_ios(target: Path, report: Report, *, declarations_only: bool = False) -> None:
    with tempfile.TemporaryDirectory(prefix="app-store-audit-") as temporary:
        root, files = ios_files(target, Path(temporary))
        for path in files:
            resource = path.relative_to(root).as_posix()
            if path.name == "Info.plist":
                report.count("files")
                _ios_info_plist(path.read_bytes(), resource, report)
                if not declarations_only and path.parent.suffix in (".app", ".appex"):
                    _ios_privacy_manifest(path.parent, root, report)
                continue
            if path.suffix in (".entitlements", ".xcent"):
                report.count("files")
                report.count("entitlements")
                _ios_entitlements(_plist(path.read_bytes(), resource), resource, report)
                continue
            if declarations_only:
                continue
            data = path.read_bytes()
            report.count("files")
            slices = macho_slices(data)
            if slices:
                report.count("machO")
                for image in slices:
                    _ios_macho(parse_macho(image), resource, report)
            for capability, markers in IOS_MARKERS.items():
                for marker in markers:
                    if marker in data:
                        report.find(capability, "symbol", resource, marker.decode())
            for marker in IOS_NOTES:
                if marker in data:
                    report.note("url-scheme", resource, marker.decode())


def _plist(data: bytes, resource: str) -> dict[str, object]:
    try:
        value = plistlib.loads(data)
    except Exception as error:  # plistlib raises several unrelated types
        raise AuditError(f"{resource}: unreadable property list ({error})") from error
    if not isinstance(value, dict):
        raise AuditError(f"{resource}: the property list is not a dictionary")
    return value


def _ios_info_plist(data: bytes, resource: str, report: Report) -> None:
    report.count("infoPlists")
    info = _plist(data, resource)
    for key in ("NSUserActivityTypes", "INIntentsSupported", "INIntentsRestrictedWhileLocked"):
        for entry in _strings(info.get(key)):
            for capability, pattern in IOS_INTENT.items():
                if pattern.search(entry):
                    report.find(capability, "intent", resource, f"{key} = {entry}")
    for entry in _strings(info.get("UIBackgroundModes")):
        if entry == "voip":
            report.find("calling", "background-mode", resource, "UIBackgroundModes = voip")
        else:
            report.find(
                "background",
                "background-mode",
                resource,
                f"UIBackgroundModes = {entry}",
                allowed=entry in report.allowed_background_modes,
            )
    extension = info.get("NSExtension")
    if isinstance(extension, dict):
        point = extension.get("NSExtensionPointIdentifier")
        attributes = extension.get("NSExtensionAttributes")
        if point == "com.apple.intents-service" and isinstance(attributes, dict):
            for entry in _strings(attributes.get("IntentsSupported")):
                for capability, pattern in IOS_INTENT.items():
                    if pattern.search(entry):
                        report.find(capability, "intent", resource, f"IntentsSupported = {entry}")
        if point in ("com.apple.callkit.call-directory", "com.apple.message-payload-provider"):
            capability = "calling" if "callkit" in str(point) else "messaging"
            report.find(capability, "extension", resource, f"NSExtensionPointIdentifier = {point}")
    for key in sorted(info):
        if key.endswith("UsageDescription"):
            report.find(
                "permissions", "usage-description", resource, key, allowed=key in report.allowed_permissions
            )


def _ios_privacy_manifest(bundle: Path, root: Path, report: Report) -> None:
    """A required-reason API in a bundle's executable needs its own privacy manifest."""
    info = _plist((bundle / "Info.plist").read_bytes(), (bundle / "Info.plist").relative_to(root).as_posix())
    name = info.get("CFBundleExecutable")
    executable = bundle / name if isinstance(name, str) else None
    if executable is None or not executable.is_file():
        return
    report.count("bundles")
    data = executable.read_bytes()
    reasons = sorted(
        category for category, markers in REQUIRED_REASON_APIS.items() if any(marker in data for marker in markers)
    )
    if reasons and not (bundle / PRIVACY_MANIFEST).is_file():
        report.find(
            "privacy-manifest",
            "required-reason-api",
            bundle.relative_to(root).as_posix(),
            f"no {PRIVACY_MANIFEST} for {', '.join(reasons)}",
        )


def _ios_entitlements(entitlements: dict[str, object], resource: str, report: Report) -> None:
    for key, capability in ENTITLEMENTS.items():
        if entitlements.get(key):
            report.find(capability, "entitlement", resource, key)


def _ios_macho(image: MachO, resource: str, report: Report) -> None:
    for dylib in image.dylibs:
        framework = re.search(r"/([^/]+)\.framework/", dylib)
        if framework is None:
            continue
        for capability, names in IOS_FRAMEWORKS.items():
            if framework.group(1) in names:
                report.find(capability, "framework", resource, dylib)
    if image.profile_sections:
        report.find(
            BUILD_CAPABILITY,
            "llvm-profile",
            resource,
            "built with code coverage (swiftc -profile-generate or clang -fprofile-instr-generate): "
            + ", ".join(image.profile_sections)
            + "; every instrumented function bumps a counter and the binary carries the build machine's source paths",
        )
    for blob in image.entitlements:
        report.count("entitlements")
        _ios_entitlements(_plist(blob, f"{resource} (embedded entitlements)"), resource, report)


def _strings(value: object) -> list[str]:
    if isinstance(value, str):
        return [value]
    if isinstance(value, list):
        return [entry for entry in value if isinstance(entry, str)]
    return []


# --- Android ----------------------------------------------------------------


def audit_android(target: Path, report: Report) -> None:
    if not target.is_file():
        raise AuditError(f"{target} is not a file")
    data = target.read_bytes()
    if zipfile.is_zipfile(target):
        with zipfile.ZipFile(target) as archive:
            try:
                data = archive.read("AndroidManifest.xml")
            except KeyError as error:
                raise AuditError(f"{target.name} has no AndroidManifest.xml") from error
    if data[:2] == b"\x03\x00":
        manifest = decode_axml(data)
    else:
        try:
            manifest = ElementTree.fromstring(data)
        except ElementTree.ParseError as error:
            raise AuditError(f"{target.name}: unreadable manifest ({error})") from error
    report.count("manifests")
    _android_manifest(manifest, report)


def _short(permission: str) -> str:
    return permission.removeprefix("android.permission.")


def _android_manifest(manifest: ElementTree.Element, report: Report) -> None:
    allowed = {_short(name) for name in report.allowed_permissions}
    for element in manifest:
        if element.tag not in ("uses-permission", "uses-permission-sdk-23"):
            continue
        name = element.get(ANDROID + "name", "")
        report.count("permissions")
        if name in ANDROID_ADVERTISING or name.startswith(ANDROID_ADVERTISING_PREFIX):
            report.find(
                "advertising-id", "permission", element.tag, name, allowed=name in report.allowed_permissions
            )
        if not name.startswith("android.permission."):
            continue
        short = _short(name)
        for capability, names in ANDROID_PERMISSIONS.items():
            if short in names:
                report.find(capability, "permission", element.tag, name)
        if short in ANDROID_RUNTIME_PERMISSIONS:
            report.find("permissions", "permission", element.tag, name, allowed=short in allowed)
    for queries in manifest.iter("queries"):
        for data in queries.iter("data"):
            scheme = data.get(ANDROID + "scheme", "")
            if scheme in ANDROID_QUERY_SCHEMES:
                report.find(ANDROID_QUERY_SCHEMES[scheme], "query", "queries", f"scheme {scheme}:")
    application = manifest.find("application")
    if application is None:
        return
    for component in application:
        if component.tag not in ("activity", "activity-alias", "service", "receiver", "provider"):
            continue
        name = component.get(ANDROID + "name") or component.get(ANDROID + "targetActivity") or "?"
        resource = f"{component.tag} {name}"
        report.count("components")
        bind = _short(component.get(ANDROID + "permission", ""))
        for capability, names in ANDROID_PERMISSIONS.items():
            if bind in names:
                report.find(capability, "component-permission", resource, component.get(ANDROID + "permission", ""))
        for service_type in service_types(component.get(ANDROID + "foregroundServiceType") or ""):
            if service_type in ANDROID_SERVICE_TYPES:
                report.find(ANDROID_SERVICE_TYPES[service_type], "foreground-service", resource, service_type)
        for intent in component.iter("intent-filter"):
            for action in intent.iter("action"):
                value = action.get(ANDROID + "name", "")
                for capability, actions in ANDROID_ACTIONS.items():
                    if value in actions:
                        report.find(capability, "intent-filter", resource, value)
            for data in intent.iter("data"):
                scheme = data.get(ANDROID + "scheme", "")
                if scheme.startswith("@"):
                    # A resource reference (APK): its value lives in
                    # resources.arsc, which this audit does not read.
                    report.note("unresolved-scheme", resource, f"scheme {scheme}")
                if scheme in ANDROID_SCHEMES:
                    report.find(ANDROID_SCHEMES[scheme], "intent-filter", resource, f"scheme {scheme}:")


# Binary XML (AXML) as aapt2 writes AndroidManifest.xml into an APK: a string
# pool, then start/end element chunks whose attributes point into the pool.
RES_STRING_POOL = 0x0001
RES_XML_START_ELEMENT = 0x0102
RES_XML_END_ELEMENT = 0x0103
UTF8_FLAG = 1 << 8
TYPE_REFERENCE = 0x01
TYPE_STRING = 0x03


def decode_axml(data: bytes) -> ElementTree.Element:
    kind, header_size, total = struct.unpack_from("<HHI", data, 0)
    if kind != 0x0003 or total > len(data):
        raise AuditError("not a binary XML document")
    strings: list[str] = []
    root: ElementTree.Element | None = None
    stack: list[ElementTree.Element] = []
    offset = header_size
    while offset + 8 <= total:
        chunk, chunk_header, size = struct.unpack_from("<HHI", data, offset)
        if size < 8 or offset + size > total:
            raise AuditError("malformed binary XML chunk")
        if chunk == RES_STRING_POOL:
            strings = _string_pool(data[offset : offset + size])
        elif chunk == RES_XML_START_ELEMENT:
            namespace, name, attribute_start, attribute_size, attribute_count = struct.unpack_from(
                "<iiHHH", data, offset + 16
            )
            element = ElementTree.Element(_pool(strings, name))
            base = offset + 16 + attribute_start
            for index in range(attribute_count):
                at = base + index * attribute_size
                attr_ns, attr_name, raw, _, _, data_type, value = struct.unpack_from("<iiiHBBI", data, at)
                key = _pool(strings, attr_name)
                if attr_ns >= 0:
                    key = "{" + _pool(strings, attr_ns) + "}" + key
                if raw >= 0:
                    element.set(key, _pool(strings, raw))
                elif data_type == TYPE_STRING:
                    element.set(key, _pool(strings, value))
                elif data_type == TYPE_REFERENCE:
                    element.set(key, f"@0x{value:08x}")
                else:
                    # Integers, booleans and flags (foregroundServiceType).
                    element.set(key, str(value))
            del namespace
            if stack:
                stack[-1].append(element)
            elif root is None:
                root = element
            stack.append(element)
        elif chunk == RES_XML_END_ELEMENT and stack:
            stack.pop()
        offset += size
    if root is None:
        raise AuditError("binary XML without a root element")
    return root


def _pool(strings: list[str], index: int) -> str:
    if index < 0 or index >= len(strings):
        raise AuditError(f"binary XML string index {index} out of range")
    return strings[index]


def _string_pool(chunk: bytes) -> list[str]:
    _, header_size, _, count, _, flags, strings_start, _ = struct.unpack_from("<HHIIIIII", chunk, 0)
    utf8 = bool(flags & UTF8_FLAG)
    offsets = struct.unpack_from(f"<{count}I", chunk, header_size)
    result = []
    for start in offsets:
        at = strings_start + start
        if utf8:
            at += 2 if chunk[at] & 0x80 else 1  # UTF-16 length, unused
            length = chunk[at]
            if length & 0x80:
                length = ((length & 0x7F) << 8) | chunk[at + 1]
                at += 2
            else:
                at += 1
            result.append(chunk[at : at + length].decode("utf-8", "replace"))
        else:
            (length,) = struct.unpack_from("<H", chunk, at)
            if length & 0x8000:
                (low,) = struct.unpack_from("<H", chunk, at + 2)
                length = ((length & 0x7FFF) << 16) | low
                at += 4
            else:
                at += 2
            result.append(chunk[at : at + length * 2].decode("utf-16-le", "replace"))
    return result


# --- CLI --------------------------------------------------------------------


def run(
    platform: str,
    target: Path,
    allowed: Iterable[str],
    permissions: Iterable[str],
    background_modes: Iterable[str] = (),
    *,
    declarations_only: bool = False,
) -> Report:
    report = Report(
        platform, target.name, sorted(set(allowed)), sorted(set(permissions)), sorted(set(background_modes))
    )
    if platform == "ios":
        audit_ios(target, report, declarations_only=declarations_only)
    else:
        audit_android(target, report)
    return report


def render(report: Report) -> str:
    lines = [f"app-store-audit {report.platform} {report.target}: {'FAIL' if report.findings else 'pass'}"]
    lines.append("  inspected: " + ", ".join(f"{key}={value}" for key, value in sorted(report.inspected.items())))
    for finding in report.findings:
        lines.append(
            f"  FAIL {finding['capability']}/{finding['rule']}: {finding['detail']} ({finding['resource']})"
        )
    for finding in report.allowed_findings:
        lines.append(
            f"  allowed {finding['capability']}/{finding['rule']}: {finding['detail']} ({finding['resource']})"
        )
    for note in report.notes:
        lines.append(f"  note {note['rule']}: {note['detail']} ({note['resource']})")
    if any(finding["capability"] == BUILD_CAPABILITY for finding in report.findings):
        lines.append(
            "  The app was not built the way the store receives it: turn code coverage off (xcodebuild"
            " ENABLE_CODE_COVERAGE=NO CLANG_COVERAGE_MAPPING=NO, or archive it). --allow does not apply."
        )
    if any(finding["capability"] != BUILD_CAPABILITY for finding in report.findings):
        lines.append(
            "  A store reviewer reads these as messaging, calling or permission use the app does not offer"
            " (App Store guideline 2.5.19, Google Play's SMS and Call Log policy). Remove the code or the"
            " declaration, or pass --allow / --allow-permission / --allow-background-mode when the app offers it"
            " on purpose."
        )
    return "\n".join(lines)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n", 1)[0])
    parser.add_argument("platform", choices=("ios", "android"))
    parser.add_argument("target", type=Path)
    parser.add_argument("--allow", action="append", default=[], choices=CAPABILITIES)
    parser.add_argument("--allow-permission", action="append", default=[], metavar="NAME")
    parser.add_argument("--allow-background-mode", action="append", default=[], metavar="MODE")
    parser.add_argument("--declarations-only", action="store_true")
    parser.add_argument("--report", type=Path)
    options = parser.parse_args(argv)
    try:
        report = run(
            options.platform,
            options.target,
            options.allow,
            options.allow_permission,
            options.allow_background_mode,
            declarations_only=options.declarations_only,
        )
    except (AuditError, OSError, struct.error, zipfile.BadZipFile) as error:
        print(f"app-store-audit: {options.target}: {error}", file=sys.stderr)
        return 2
    print(render(report))
    if options.report:
        options.report.write_text(json.dumps(report.as_json(), indent=2) + "\n", encoding="utf-8")
    return 1 if report.findings else 0


if __name__ == "__main__":
    sys.exit(main())
