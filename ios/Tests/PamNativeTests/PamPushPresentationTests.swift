import Foundation
import UIKit
import UserNotifications
import XCTest
@testable import PamNative

/// Source-ready iOS contract tests. Execute with xcodebuild on macOS.
///
/// The host's `willPresent` asks the registered `PushEventHandler` how to show
/// a push while the app is in the foreground. The notifications plugin answers
/// `[]` when a rule suppresses the push (`suppressInForeground()`,
/// `suppressWhenRoute()`); handlers written before the hook keep the default.
final class PamPushPresentationTests: XCTestCase {
    private var previous: PushEventHandler?

    override func setUp() {
        super.setUp()
        previous = PamPushNotifications.handler
    }

    override func tearDown() {
        PamPushNotifications.handler = previous
        super.tearDown()
    }

    func testDefaultShowsTheBannerOutsideTvOS() {
        #if os(tvOS)
        XCTAssertEqual(PamPushNotifications.defaultPresentationOptions, [.badge])
        #else
        XCTAssertEqual(PamPushNotifications.defaultPresentationOptions, [.banner, .list, .sound, .badge])
        #endif
    }

    func testNoHandlerKeepsTheDefault() throws {
        PamPushNotifications.handler = nil
        XCTAssertEqual(
            PamPushNotifications.presentationOptions(for: try makeNotification()),
            PamPushNotifications.defaultPresentationOptions
        )
    }

    /// A handler written before the hook still conforms and keeps the default.
    func testHandlerWithoutTheHookKeepsTheDefault() throws {
        PamPushNotifications.handler = HandlerWithoutPresentation()
        XCTAssertEqual(
            PamPushNotifications.presentationOptions(for: try makeNotification()),
            PamPushNotifications.defaultPresentationOptions
        )
    }

    /// The hook is a protocol requirement: the handler's own answer replaces
    /// the default, not the `nil` of the protocol extension.
    func testSuppressingHandlerHidesThePush() throws {
        let handler = PresentationRecorder(answer: [])
        PamPushNotifications.handler = handler
        let notification = try makeNotification()
        XCTAssertEqual(PamPushNotifications.presentationOptions(for: notification), [])
        XCTAssertEqual(handler.asked.count, 1)
        XCTAssertTrue(handler.asked.first === notification)
    }

    func testHandlerOptionsReplaceTheDefault() throws {
        PamPushNotifications.handler = PresentationRecorder(answer: [.sound])
        XCTAssertEqual(PamPushNotifications.presentationOptions(for: try makeNotification()), [.sound])
    }

    func testHandlerReturningNilKeepsTheDefault() throws {
        let handler = PresentationRecorder(answer: nil)
        PamPushNotifications.handler = handler
        XCTAssertEqual(
            PamPushNotifications.presentationOptions(for: try makeNotification()),
            PamPushNotifications.defaultPresentationOptions
        )
        XCTAssertEqual(handler.asked.count, 1)
    }

    /// `UNNotification` has no public initializer, so it is decoded from a
    /// keyed archive that carries the `request` and `date` it stores; a local
    /// request (no trigger) is all the hook needs here.
    private func makeNotification() throws -> UNNotification {
        let request = UNNotificationRequest(
            identifier: "pam-push-presentation-test",
            content: UNMutableNotificationContent(),
            trigger: nil
        )
        let archiver = NSKeyedArchiver(requiringSecureCoding: false)
        archiver.encode(request, forKey: "request")
        archiver.encode(Date(), forKey: "date")
        archiver.finishEncoding()
        let unarchiver = try NSKeyedUnarchiver(forReadingFrom: archiver.encodedData)
        unarchiver.requiresSecureCoding = false
        defer { unarchiver.finishDecoding() }
        return try XCTUnwrap(UNNotification(coder: unarchiver))
    }
}

private final class PresentationRecorder: PushEventHandler {
    let answer: UNNotificationPresentationOptions?
    var asked: [UNNotification] = []

    init(answer: UNNotificationPresentationOptions?) {
        self.answer = answer
    }

    func didRegister(deviceToken: Data) {}
    func didRefresh(token: String, provider: Int64) {}
    func didFailToRegister(error: Error) {}
    func didReceive(notification: UNNotification) {}
    #if !os(tvOS)
    func didReceive(response: UNNotificationResponse, completionHandler: @escaping () -> Void) { completionHandler() }
    #endif
    func didReceiveRemote(userInfo: [AnyHashable: Any], completion: @escaping (UIBackgroundFetchResult) -> Void) {
        completion(.noData)
    }
    func presentationOptions(for notification: UNNotification) -> UNNotificationPresentationOptions? {
        asked.append(notification)
        return answer
    }
}

/// A handler written before the presentation hook: it still conforms.
private final class HandlerWithoutPresentation: PushEventHandler {
    func didRegister(deviceToken: Data) {}
    func didRefresh(token: String, provider: Int64) {}
    func didFailToRegister(error: Error) {}
    func didReceive(notification: UNNotification) {}
    #if !os(tvOS)
    func didReceive(response: UNNotificationResponse, completionHandler: @escaping () -> Void) { completionHandler() }
    #endif
    func didReceiveRemote(userInfo: [AnyHashable: Any], completion: @escaping (UIBackgroundFetchResult) -> Void) {
        completion(.noData)
    }
}
