import XCTest
import UIKit
@testable import PamNative

/// `scrollDriven` (#1067): the wire value PHP encodes, and a header that
/// follows a scroll view's offset on every step with no PHP involved.
final class PamScrollDriverTests: XCTestCase {
    /// `Worklet::input()->interpolate(0, 120, 1, 0)->clamp(0, 1)` on opacity (PHP encoding).
    private static let fade = "1|UE5XMQMAAQAIBAAAAAAAAAAAAAAAAAAAXkAAAAAAAADwPwAAAAAAAAAABwIAAAAAAAAAAAAAAAAAAPA/"
    /// `ScrollDriver::of('feed')` with the fade and `interpolate(0, 120, 0, -40)->clamp(-40, 0)` on translateY.
    private static let php = "feed|y\n\(fade)\n"
        + "3|UE5XMQMAAQAIBAAAAAAAAAAAAAAAAAAAXkAAAAAAAAAAAAAAAAAAAETABwIAAAAAAABEwAAAAAAAAAAA"

    func testDecodesThePHPWireValue() throws {
        let spec = try XCTUnwrap(PamScrollDriverSpec.parse(Self.php))
        XCTAssertEqual(spec.source, "feed")
        XCTAssertTrue(spec.vertical)
        XCTAssertEqual(spec.tracks.map(\.target), [.opacity, .translationY])
        XCTAssertEqual(try XCTUnwrap(spec.tracks[0].program.evaluate(60)), 0.5, accuracy: 1e-9)
        XCTAssertEqual(try XCTUnwrap(spec.tracks[1].program.evaluate(500)), -40, accuracy: 1e-9)
        XCTAssertEqual(try XCTUnwrap(spec.tracks[1].program.evaluate(-30)), 0, accuracy: 1e-9)
        XCTAssertFalse(try XCTUnwrap(PamScrollDriverSpec.parse("pager.1:a-b_c|x\n\(Self.fade)")).vertical)
    }

    func testRefusesMalformedValues() {
        let program = String(Self.fade.dropFirst(2))
        let malformed = [
            "",
            "feed|y",
            "feed|z\n\(Self.fade)",
            "|y\n\(Self.fade)",
            "fe ed|y\n\(Self.fade)",
            String(repeating: "r", count: 65) + "|y\n\(Self.fade)",
            "feed|y\n\(Self.fade)\n\(Self.fade)",
            "feed|y\n9|\(program)",
            "feed|y\n1|not base64!",
            "feed|y\n1|\(Data("PNW1".utf8).base64EncodedString())",
            "feed|y\n1|\(program)|extra",
            "feed|y\n" + (1...6).map { "\($0)|\(program)" }.joined(separator: "\n"),
        ]
        for value in malformed {
            XCTAssertNil(PamScrollDriverSpec.parse(value), value)
        }
    }

    @MainActor
    func testTheHeaderFollowsEveryScrollStepAndRestoresWhenUnbound() throws {
        let screen = UIView(frame: CGRect(x: 0, y: 0, width: 360, height: 720))
        let header = UIView(frame: CGRect(x: 0, y: 0, width: 360, height: 56))
        let scroll = PamAnchoredScrollView()
        scroll.frame = CGRect(x: 0, y: 56, width: 360, height: 300)
        scroll.contentSize = CGSize(width: 360, height: 3000)
        scroll.pamNativeRef = "feed"
        screen.addSubview(header)
        screen.addSubview(scroll)
        let drivers = PamScrollDrivers()
        let sources: () -> [PamContentScrollView] = { [scroll] }
        scroll.pamOnOffsetChanged = { source in drivers.publish(source, sources: sources) }
        drivers.bind(1, PamScrollDriverBinding(view: header, spec: try XCTUnwrap(PamScrollDriverSpec.parse(Self.php))),
                     sources: sources)
        XCTAssertEqual(header.alpha, 1, accuracy: 0.001)

        for step in 1...120 {
            scroll.contentOffset = CGPoint(x: 0, y: CGFloat(step))
            XCTAssertEqual(header.alpha, 1 - CGFloat(step) / 120, accuracy: 0.002, "opacity at \(step) pt")
            XCTAssertEqual(header.transform.ty, -CGFloat(step) / 3, accuracy: 0.02, "lift at \(step) pt")
        }
        scroll.contentOffset = CGPoint(x: 0, y: 500)
        XCTAssertEqual(header.alpha, 0, accuracy: 0.001)
        XCTAssertEqual(header.transform.ty, -40, accuracy: 0.01)
        // A bounce past the top gives a negative offset: the clamps hold the resting values.
        scroll.contentOffset = CGPoint(x: 0, y: -40)
        XCTAssertEqual(header.alpha, 1, accuracy: 0.001)
        XCTAssertEqual(header.transform.ty, 0, accuracy: 0.001)

        scroll.contentOffset = CGPoint(x: 0, y: 90)
        drivers.unbind(1)
        XCTAssertEqual(header.alpha, 1, accuracy: 0.001)
        XCTAssertEqual(header.transform, .identity)
        scroll.contentOffset = CGPoint(x: 0, y: 120)
        XCTAssertEqual(header.alpha, 1, accuracy: 0.001, "an unbound header no longer follows")
    }

    @MainActor
    func testEachHeaderFollowsTheScrollOfItsOwnScreen() throws {
        let root = UIView(frame: CGRect(x: 0, y: 0, width: 360, height: 720))
        var headers: [UIView] = []
        var scrolls: [PamAnchoredScrollView] = []
        for index in 0..<2 {
            let screen = UIView(frame: CGRect(x: 0, y: CGFloat(index) * 360, width: 360, height: 360))
            let header = UIView(frame: CGRect(x: 0, y: 0, width: 360, height: 56))
            let scroll = PamAnchoredScrollView()
            scroll.frame = CGRect(x: 0, y: 56, width: 360, height: 300)
            scroll.contentSize = CGSize(width: 360, height: 3000)
            scroll.pamNativeRef = "feed"
            screen.addSubview(header)
            screen.addSubview(scroll)
            root.addSubview(screen)
            headers.append(header)
            scrolls.append(scroll)
        }
        let drivers = PamScrollDrivers()
        let sources: () -> [PamContentScrollView] = { scrolls }
        for scroll in scrolls { scroll.pamOnOffsetChanged = { drivers.publish($0, sources: sources) } }
        for (index, header) in headers.enumerated() {
            drivers.bind(Int64(index), PamScrollDriverBinding(view: header, spec: try XCTUnwrap(PamScrollDriverSpec.parse(Self.php))),
                         sources: sources)
        }

        scrolls[1].contentOffset = CGPoint(x: 0, y: 60)
        XCTAssertEqual(headers[0].alpha, 1, accuracy: 0.001, "the other screen's header stays")
        XCTAssertEqual(headers[1].alpha, 0.5, accuracy: 0.002)
    }
}
