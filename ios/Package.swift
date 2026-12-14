// swift-tools-version: 5.9

import PackageDescription

// Device permissions compiled into PamNative, one Swift condition each. The
// code that references a protected API (Camera, Microphone, Photos, Contacts,
// Location, Bluetooth) only builds under its condition: App Store review
// rejects a binary that references one without the Info.plist usage
// description (ITMS-90683). Every condition is on here; `pam mobile
// ios:prepare` rewrites this list for each app from its Info.plist (board #738).
let pamPermissionConditions: [String] = ["PAM_PERMISSION_BLUETOOTH", "PAM_PERMISSION_CAMERA", "PAM_PERMISSION_CONTACTS", "PAM_PERMISSION_LOCATION", "PAM_PERMISSION_MICROPHONE", "PAM_PERMISSION_PHOTOS"]

let package = Package(
    name: "PamNative",
    platforms: [
        .iOS(.v15),
        .tvOS(.v15),
    ],
    products: [
        .library(name: "PamNative", targets: ["PamNative"]),
    ],
    targets: [
        .target(
            name: "PamNative",
            path: "Sources/PamNative",
            exclude: ["Bridge"],
            swiftSettings: pamPermissionConditions.map { .define($0) },
            linkerSettings: [.linkedLibrary("sqlite3")]
        ),
        .target(
            name: "PamNativeTestRuntimeShims",
            path: "Sources/PamNativeTestRuntimeShims",
            publicHeadersPath: "include"
        ),
        .testTarget(
            name: "PamNativeTests",
            dependencies: ["PamNative", "PamNativeTestRuntimeShims"],
            path: "Tests/PamNativeTests"
        ),
    ],
    swiftLanguageVersions: [.v5]
)
