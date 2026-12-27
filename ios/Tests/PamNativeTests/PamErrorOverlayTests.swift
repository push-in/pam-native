import UIKit
import XCTest
@testable import PamNative

/// LogBox-style error overlay (mirrors Android `ErrorOverlayInstrumentedTest`).
/// Uncompiled on Linux — needs Mac validation.
@MainActor
final class PamErrorOverlayTests: XCTestCase {
    private func payload(fatal: Bool, message: String = "Boom", fingerprint: String = "fp-1") -> String {
        let json: [String: Any] = [
            "version": 2,
            "type": "App\\Errors\\ChatException",
            "message": message,
            "file": "/var/mobile/Containers/Data/Application/X/Documents/pam/ota-releases/abc123/src/Chat.php",
            "line": 42,
            "phase": fatal ? "render" : "event",
            "fatal": fatal,
            "frames": [
                ["file": "/x/pam/ota-releases/abc123/vendor/pushinbr/pam-native/src/Runtime.php", "line": 10, "call": "Runtime::run()", "kind": "framework"],
                ["file": "/x/pam/ota-releases/abc123/src/Chat.php", "line": 42, "call": "Chat->send()", "kind": "app"],
            ],
            "appFrame": 1,
            "snippet": ["file": "src/Chat.php", "line": 42, "start": 41, "lines": ["a();", "throw new X();", "b();"]],
            "fingerprint": fingerprint,
        ]
        let data = try! JSONSerialization.data(withJSONObject: json)
        return "PAMERR1\n" + String(decoding: data, as: UTF8.self)
    }

    func testVersionTwoPayloadIsParsedWithAppRelativePaths() {
        let report = PamRuntimeErrorReport.parse(payload(fatal: true))
        XCTAssertEqual(report.shortType, "ChatException")
        XCTAssertEqual(report.file, "src/Chat.php")
        XCTAssertEqual(report.phase, "render")
        XCTAssertTrue(report.fatal)
        XCTAssertEqual(report.appFrame, 1)
        XCTAssertEqual(report.frames[0].file, "vendor/pushinbr/pam-native/src/Runtime.php")
        XCTAssertTrue(report.copyText().contains(">   42 | throw new X();"))
    }

    /// The bridge reports PHP fatal errors and exit() (zend_bailout) itself
    /// instead of letting PHP end the process: the payload must be fatal so
    /// release builds recover and debug builds open the inspector.
    func testBridgeBailoutReportsAreFatal() {
        let exitReport = PamRuntimeErrorReport.parse(
            "PAMERR1\n{\"type\":\"PHP exit\",\"message\":\"exit(7) ended the PHP request. (while running a Pam Native event)\","
                + "\"file\":\"Native runtime\",\"line\":0,\"phase\":\"terminated\",\"fatal\":true,\"frames\":[]}"
        )
        XCTAssertEqual(exitReport.type, "PHP exit")
        XCTAssertEqual(exitReport.phase, "terminated")
        XCTAssertTrue(exitReport.fatal)
        XCTAssertTrue(exitReport.message.contains("exit(7)"))

        let fatal = PamRuntimeErrorReport.parse(
            "PAMERR1\n{\"type\":\"PHP Fatal error\",\"message\":\"Allowed memory size of 16777216 bytes exhausted\\n\\u001b\","
                + "\"file\":\"/x/pam/ota-releases/abc123/src/Feed.php\",\"line\":12,\"phase\":\"terminated\",\"fatal\":true,\"frames\":[]}"
        )
        XCTAssertTrue(fatal.fatal)
        XCTAssertEqual(fatal.file, "src/Feed.php")
        XCTAssertEqual(fatal.line, 12)
        XCTAssertTrue(fatal.message.hasPrefix("Allowed memory size"))
    }

    func testPlainTextAndLegacyTracesStillRender() {
        let native = PamRuntimeErrorReport.parse("Pam Native failed to start")
        XCTAssertEqual(native.type, "NativeRuntimeError")
        XCTAssertTrue(native.fatal)
        let frames = PamRuntimeErrorReport.framesFromTrace("#0 /app/src/A.php(12): A->b()\n#1 {main}")
        XCTAssertEqual(frames.count, 2)
        XCTAssertEqual(frames[0].line, 12)
        XCTAssertEqual(frames[1].call, "{main}")
    }

    /// Release builds log only the class, phase and fingerprint: the message
    /// may carry a token or a URL with its query string (board #111).
    func testReleaseLogLineLeavesTheMessageOut() {
        let report = PamRuntimeErrorReport.parse(payload(fatal: false, message: "HTTP 401 from GET https://api.example.test/me?access_token=SECRET."))
        let line = report.logText(debugBuild: false)
        XCTAssertEqual(line, "App\\Errors\\ChatException (Event handler error) fingerprint=fp-1")
        XCTAssertFalse(line.contains("SECRET"))
        let native = PamRuntimeErrorReport.parse("Pam Native rejected a frame: access_token=SECRET")
        XCTAssertTrue(native.logText(debugBuild: false).hasPrefix("NativeRuntimeError (Native runtime error, fatal) fingerprint=native:"))
        XCTAssertFalse(native.logText(debugBuild: false).contains("SECRET"))
        XCTAssertEqual(report.logText(debugBuild: true), report.copyText())
        XCTAssertEqual(PamRuntimeErrorReport.parse(String(repeating: "x", count: 9_000)).logText(debugBuild: true).count, 4_000)
    }

    /// The bridge reports PHP fatal errors without a fingerprint: the fallback
    /// is a hash of the text, never the text.
    func testReleaseLogLineOfAReportWithoutAFingerprintLeavesTheMessageOut() {
        func line(_ fingerprint: String) -> String {
            PamRuntimeErrorReport.parse(
                "PAMERR1\n{\"type\":\"PHP Fatal error\",\"message\":\"Uncaught RuntimeException: access_token=SECRET\","
                    + "\"file\":\"src/Login.php\",\"line\":12,\"phase\":\"terminated\",\"fatal\":true,\"frames\":[]\(fingerprint)}"
            ).logText(debugBuild: false)
        }
        for text in [line(""), line(",\"fingerprint\":\"\"")] {
            // The same value as Android's String.hashCode().
            XCTAssertEqual(text, "PHP Fatal error (Uncaught error, fatal) fingerprint=-21727882")
        }
        XCTAssertEqual(
            PamRuntimeErrorReport.parse("abc").logText(debugBuild: false),
            "NativeRuntimeError (Native runtime error, fatal) fingerprint=native:96354"
        )
    }

    func testNonFatalErrorsShowAToastAndRepeatsCount() {
        let overlay = PamErrorOverlay(developerMode: true)
        let report = PamRuntimeErrorReport.parse(payload(fatal: false))
        overlay.report(report)
        XCTAssertTrue(overlay.isToastVisible)
        XCTAssertFalse(overlay.isInspectorVisible)
        overlay.report(report)
        XCTAssertEqual(overlay.entries.count, 1)
        XCTAssertEqual(overlay.entries[0].count, 2)
        // The overlay never swallows touches outside its toast.
        overlay.frame = CGRect(x: 0, y: 0, width: 390, height: 844)
        overlay.layoutIfNeeded()
        XCTAssertFalse(overlay.point(inside: CGPoint(x: 195, y: 100), with: nil))
    }

    func testFatalErrorsOpenTheInspectorAndDismissedErrorsStayDismissed() {
        let overlay = PamErrorOverlay(developerMode: true)
        let fatal = PamRuntimeErrorReport.parse(payload(fatal: true, fingerprint: "fatal"))
        overlay.report(PamRuntimeErrorReport.parse(payload(fatal: false, message: "Other", fingerprint: "other")))
        overlay.report(fatal)
        XCTAssertTrue(overlay.isInspectorVisible)
        XCTAssertEqual(overlay.index, 1)
        overlay.dismissCurrent()
        XCTAssertEqual(overlay.entries.count, 1)
        overlay.dismissCurrent()
        XCTAssertTrue(overlay.isHidden)
        overlay.report(fatal)
        XCTAssertTrue(overlay.isHidden, "a dismissed error is not re-shown until reload")
        overlay.onRuntimeReload()
        overlay.report(fatal)
        XCTAssertTrue(overlay.isInspectorVisible)
    }

    func testReleaseFallbackHidesOnTheNextFrame() {
        let overlay = PamErrorOverlay(developerMode: false)
        var reloads = 0
        overlay.onReload = { reloads += 1 }
        overlay.showFallback()
        XCTAssertTrue(overlay.isFallbackVisible)
        overlay.onFrameCommitted()
        XCTAssertFalse(overlay.isFallbackVisible)
        XCTAssertTrue(overlay.isHidden)
        XCTAssertEqual(reloads, 0)
    }

    func testDevErrorOverlayModeFollowsInfoPlist() {
        XCTAssertTrue(PamErrorOverlay.developerMode(debugBuild: true, bundle: Bundle(for: Self.self)))
        XCTAssertFalse(PamErrorOverlay.developerMode(debugBuild: false, bundle: Bundle(for: Self.self)))
    }
}
