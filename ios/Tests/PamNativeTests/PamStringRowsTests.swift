import UIKit
import XCTest
@testable import PamNative

/// Lists of strings (`NativeList`, `FlatList::make($strings)`,
/// `SectionList::make($sections)`): one row per item, laid out natively,
/// with labels for one screen only (Android `PackedRowAdapter`).
@MainActor
final class PamStringRowsTests: XCTestCase {
    private var windows: [UIWindow] = []

    override func tearDown() {
        windows.forEach { $0.isHidden = true }
        windows.removeAll()
        super.tearDown()
    }

    private func packed(_ items: [String]) throws -> PackedStringList {
        var data = Data()
        append(UInt32(items.count), to: &data)
        for item in items {
            let bytes = Data(item.utf8)
            append(UInt32(bytes.count), to: &data)
            data.append(bytes)
        }
        return try PackedStringList.decode(data)
    }

    private func packedSections(_ sections: [(String, [String])]) throws -> PackedSectionList {
        var data = Data()
        append(UInt32(sections.count), to: &data)
        for (title, items) in sections {
            append(UInt32(title.utf8.count), to: &data)
            data.append(Data(title.utf8))
            append(UInt32(items.count), to: &data)
            for item in items {
                append(UInt32(item.utf8.count), to: &data)
                data.append(Data(item.utf8))
            }
        }
        return try PackedSectionList.decode(data)
    }

    private func append(_ value: UInt32, to data: inout Data) {
        withUnsafeBytes(of: value.littleEndian) { data.append(contentsOf: $0) }
    }

    private func renderList(
        _ properties: [Int: PropValue]
    ) throws -> (renderer: PamRenderer, list: PamVirtualListView) {
        let window = pamTestWindow(frame: CGRect(x: 0, y: 0, width: 320, height: 480))
        windows.append(window)
        let host = UIView(frame: window.bounds)
        window.addSubview(host)
        window.isHidden = false
        let renderer = PamRenderer(hostView: host, dispatchEvent: { _, _, _ in })
        renderer.commit([[
            .create(NodeSpec(id: 1, parent: 0, index: 0, kind: .screen, properties: [:])),
            .create(NodeSpec(id: 2, parent: 1, index: 0, kind: .list, properties: properties)),
            .layout(id: 1, frame: Frame(x: 0, y: 0, width: 320, height: 480)),
            .layout(id: 2, frame: Frame(x: 0, y: 0, width: 320, height: 480)),
            .setRoot(1),
        ]])
        let list = try XCTUnwrap(host.viewWithTag(2) as? PamVirtualListView)
        list.layoutIfNeeded()
        return (renderer, list)
    }

    private func labels(_ list: PamVirtualListView) -> [PamStringRowLabel] {
        list.subviews.compactMap { $0 as? PamStringRowLabel }
    }

    private func shownRows(_ list: PamVirtualListView) -> [Int: String] {
        let rows = list.pamStringRows?.visibleRows ?? [:]
        return rows.mapValues { $0.text ?? $0.attributedText?.string ?? "" }
    }

    /// The showcase's 10,000-row `NativeList` (board #990): the content is
    /// 10,000 rows long, so the list scrolls, and only the rows around the
    /// viewport have a label.
    func testTenThousandStringRowsScrollWithAScreenOfLabels() throws {
        let items = try packed((1...10_000).map { "Virtualized native row #\($0)" })
        let (renderer, list) = try renderList([
            PamConstants.items: .strings(items),
            PamConstants.listRowHeight: .decimal(48),
            PamConstants.listPrefetch: .integer(12),
        ])
        defer { renderer.close() }

        XCTAssertEqual(list.contentSize, CGSize(width: 320, height: 480_000))
        XCTAssertGreaterThan(list.primaryMaximumOffset, 0)
        let first = shownRows(list)
        XCTAssertEqual(first[0], "Virtualized native row #1")
        XCTAssertEqual(first[9], "Virtualized native row #10")
        let row0 = try XCTUnwrap(list.pamStringRows?.visibleRows[0])
        XCTAssertEqual(row0.frame, CGRect(x: 0, y: 0, width: 320, height: 48))
        XCTAssertFalse(row0.isHidden)
        XCTAssertEqual(row0.accessibilityLabel, "Virtualized native row #1")
        // At rest the list sits below the window's safe area, as a list of
        // cells does: the rows on screen end at `480 - top`, then 12 rows
        // (576 pt) are prefetched past them (above the start there is
        // nothing). Without a safe area that is rows 0 ..< 22.
        let top = list.adjustedContentInset.top
        XCTAssertEqual(list.contentOffset.y, -top, accuracy: 0.5)
        let end = Int(((480 - top + 576) / 48).rounded(.up))
        XCTAssertEqual(Set(first.keys), Set(0 ..< end))

        list.contentOffset.y = 48 * 5_000
        list.layoutIfNeeded()
        let middle = shownRows(list)
        XCTAssertEqual(middle[5_000], "Virtualized native row #5001")
        XCTAssertEqual(Set(middle.keys), Set(4_988 ..< 5_022))
        let row = try XCTUnwrap(list.pamStringRows?.visibleRows[5_000])
        XCTAssertEqual(row.frame.minY, 240_000, accuracy: 0.5)
        // Labels are recycled: a jump of 5,000 rows creates no label per row
        // it passed, only the larger window around the middle.
        XCTAssertEqual(labels(list).count, 34)
        XCTAssertEqual(labels(list).filter { !$0.isHidden }.count, 34)
    }

    func testRowsFollowAFlingFrameByFrameWithoutGrowingThePool() throws {
        let items = try packed((0..<2_000).map { "Row \($0)" })
        let (renderer, list) = try renderList([PamConstants.items: .strings(items)])
        defer { renderer.close() }
        for step in 1...200 {
            list.contentOffset.y = CGFloat(step) * 37
            list.layoutIfNeeded()
            let rows = shownRows(list)
            let top = Int((CGFloat(step) * 37 / 48).rounded(.down))
            XCTAssertEqual(rows[top], "Row \(top)", "step \(step)")
            XCTAssertEqual(rows[top + 9], "Row \(top + 9)", "step \(step)")
        }
        // A screen (10 rows) plus half a screen on each side, plus the rows
        // cut at both ends of that window.
        XCTAssertLessThanOrEqual(labels(list).count, 22)
    }

    func testSectionHeadersReadAsHeaders() throws {
        let sections = try packedSections([("Fruit", ["Apple", "Pear"]), ("Vegetables", ["Leek"])])
        let (renderer, list) = try renderList([PamConstants.sectionItems: .sections(sections)])
        defer { renderer.close() }
        XCTAssertEqual(list.contentSize.height, 480, "5 rows of 48 pt fit: the content is the viewport")
        XCTAssertEqual(shownRows(list), [0: "Fruit", 1: "Apple", 2: "Pear", 3: "Vegetables", 4: "Leek"])
        let header = try XCTUnwrap(list.pamStringRows?.visibleRows[3])
        XCTAssertTrue(header.accessibilityTraits.contains(.header))
        XCTAssertEqual(header.frame.minY, 144, accuracy: 0.5)
        let item = try XCTUnwrap(list.pamStringRows?.visibleRows[4])
        XCTAssertFalse(item.accessibilityTraits.contains(.header))
        XCTAssertEqual(item.font.pointSize, 16)
    }

    func testRowHeightTextColorAndNewItemsApplyToTheRowsOnScreen() throws {
        let (renderer, list) = try renderList([
            PamConstants.items: .strings(try packed((0..<100).map { "Old \($0)" })),
        ])
        defer { renderer.close() }
        renderer.commit([[
            .update(id: 2, key: PamConstants.items, value: .strings(try packed((0..<100).map { "New \($0)" }))),
            .update(id: 2, key: PamConstants.listRowHeight, value: .decimal(60)),
            .update(id: 2, key: PamConstants.textColor, value: .integer(0xFFFF0000)),
        ]])
        list.layoutIfNeeded()
        XCTAssertEqual(list.contentSize.height, 6_000)
        let row = try XCTUnwrap(list.pamStringRows?.visibleRows[2])
        XCTAssertEqual(row.text, "New 2")
        XCTAssertEqual(row.frame, CGRect(x: 0, y: 120, width: 320, height: 60))
        XCTAssertEqual(row.textColor, UIColor(argb: 0xFFFF0000))
    }

    func testRemovingTheItemsRemovesTheRows() throws {
        let (renderer, list) = try renderList([
            PamConstants.items: .strings(try packed((0..<100).map { "Row \($0)" })),
        ])
        defer { renderer.close() }
        renderer.commit([[.update(id: 2, key: PamConstants.items, value: nil)]])
        list.layoutIfNeeded()
        XCTAssertNil(list.pamStringRows)
        XCTAssertTrue(labels(list).isEmpty)
    }

    func testInvertedListMirrorsTheRowsBack() throws {
        let (renderer, list) = try renderList([
            PamConstants.items: .strings(try packed((0..<100).map { "Row \($0)" })),
            PamConstants.listInverted: .flag(true),
        ])
        defer { renderer.close() }
        let row = try XCTUnwrap(list.pamStringRows?.visibleRows[1])
        XCTAssertEqual(row.transform, list.pamInvertedTransform)
        XCTAssertEqual(row.center.y, 72, accuracy: 0.5)
        XCTAssertEqual(row.bounds.size, CGSize(width: 320, height: 48))
    }

    func testInitialScrollIndexLandsOnTheRow() throws {
        let (renderer, list) = try renderList([
            PamConstants.items: .strings(try packed((0..<1_000).map { "Row \($0)" })),
            PamConstants.listInitialScrollIndex: .integer(500),
        ])
        defer { renderer.close() }
        XCTAssertEqual(list.contentOffset.y, 24_000, accuracy: 0.5)
        XCTAssertEqual(shownRows(list)[500], "Row 500")
    }

    /// Filtering a list scrolled halfway down (10,000 rows to 5) lands it on
    /// its new end, so the 5 rows show without touching it (QA r157 on #990).
    func testFilteringAScrolledListShowsTheRowsThatRemain() throws {
        let (renderer, list) = try renderList([
            PamConstants.items: .strings(try packed((0..<10_000).map { "Row \($0)" })),
        ])
        defer { renderer.close() }
        list.contentOffset.y = 48 * 5_000
        list.layoutIfNeeded()
        XCTAssertEqual(shownRows(list)[5_000], "Row 5000")

        renderer.commit([[
            .update(id: 2, key: PamConstants.items, value: .strings(try packed((0..<5).map { "Match \($0)" }))),
        ]])
        list.layoutIfNeeded()
        XCTAssertEqual(list.contentSize.height, 480)
        XCTAssertEqual(list.contentOffset.y, list.primaryMaximumOffset, accuracy: 0.5)
        XCTAssertEqual(shownRows(list), [0: "Match 0", 1: "Match 1", 2: "Match 2", 3: "Match 3", 4: "Match 4"])
        XCTAssertEqual(labels(list).filter { !$0.isHidden }.count, 5)
    }

    /// `rowHeight()` only has a floor in PHP: a huge, infinite or NaN height
    /// keeps the list drawable instead of trapping (QA r157 on #990).
    func testOutOfRangeRowHeightsKeepTheListDrawable() throws {
        for (height, extent) in [(1e308, 2_000.0), (Double.infinity, 2_000.0), (Double.nan, 48.0), (0.25, 1.0)] {
            let (renderer, list) = try renderList([
                PamConstants.items: .strings(try packed((0..<100).map { "Row \($0)" })),
                PamConstants.listRowHeight: .decimal(height),
                PamConstants.listPrefetch: .integer(1),
            ])
            defer { renderer.close() }
            let rows = try XCTUnwrap(list.pamStringRows)
            XCTAssertEqual(rows.rowExtent, CGFloat(extent), "rowHeight \(height)")
            XCTAssertEqual(list.contentSize.height, max(480, CGFloat(100 * extent)), "rowHeight \(height)")
            XCTAssertEqual(shownRows(list)[0], "Row 0", "rowHeight \(height)")
        }
    }

    func testWindowOfUnboundedEdgesStaysInsideTheRows() {
        XCTAssertEqual(PamStringRows.window(start: -.infinity, end: .infinity, extent: 48, count: 100), 0 ..< 100)
        XCTAssertEqual(PamStringRows.window(start: -.infinity, end: .infinity, extent: .infinity, count: 100), 0 ..< 0)
        XCTAssertEqual(PamStringRows.window(start: .nan, end: 480, extent: 48, count: 100), 0 ..< 0)
        XCTAssertEqual(PamStringRows.window(start: 0, end: 1e300, extent: 1e-300, count: 1_000_000), 0 ..< 1_000_000)
        XCTAssertEqual(PamStringRows.window(start: 0, end: 480, extent: .nan, count: 100), 0 ..< 0)
    }

    func testWindowCoversThePartialRowsAtBothEdges() {
        XCTAssertEqual(PamStringRows.window(start: 0, end: 480, extent: 48, count: 10_000), 0 ..< 10)
        XCTAssertEqual(PamStringRows.window(start: 10, end: 490, extent: 48, count: 10_000), 0 ..< 11)
        XCTAssertEqual(PamStringRows.window(start: -240, end: 240, extent: 48, count: 3), 0 ..< 3)
        XCTAssertEqual(PamStringRows.window(start: 479_000, end: 481_000, extent: 48, count: 10_000), 9_979 ..< 10_000)
        XCTAssertEqual(PamStringRows.window(start: 0, end: 480, extent: 48, count: 0), 0 ..< 0)
    }
}
