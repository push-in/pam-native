import UIKit

/// Rows of a list given as strings instead of child nodes: `NativeList`,
/// `FlatList::make($strings)`, the legacy `VirtualizedList::make($rows)`
/// (`Items`) and `SectionList::make($sections)` (`SectionItems`). Android
/// draws them with `PackedRowAdapter` in a RecyclerView; here each row on
/// screen (plus the prefetch window) is a recycled label placed at
/// `index * rowHeight` in the list's content, so 10,000 rows cost the
/// labels of one screen and a content size, never a view per item.
final class PamStringRows {
    enum Source {
        case items(PackedStringList)
        case sections(PackedSectionList)
    }

    private(set) var source: Source
    /// Longest row extent in points, more than the longest screen side.
    /// Unbounded, `rowHeight(1e308)` made a long list's content length
    /// infinite and trapped converting the window to rows; and each row's
    /// label draws its whole extent, so a taller row only costs memory.
    static let maximumRowExtent: CGFloat = 2_000

    /// `ListRowHeight` as a row extent: at least 1 pt like the PHP builder,
    /// at most `maximumRowExtent`; 48 like Android's default when the value
    /// is not a number.
    static func rowExtent(_ value: Double?) -> CGFloat {
        guard let value, !value.isNaN else { return 48 }
        return min(max(1, CGFloat(value)), maximumRowExtent)
    }

    /// Row extent along the list axis in points (`ListRowHeight`, 48 like
    /// Android's default).
    var rowExtent: CGFloat = 48 {
        didSet { if rowExtent != oldValue { bound.removeAll(keepingCapacity: true) } }
    }
    /// `TextColor` of the list; the platform label color by default.
    var textColor: UIColor = .label {
        didSet { if textColor != oldValue { bound.removeAll(keepingCapacity: true) } }
    }

    private var visible: [Int: PamStringRowLabel] = [:]
    private var pool: [PamStringRowLabel] = []
    /// Rows whose label already shows the current source, extent and color.
    private var bound = Set<Int>()

    init(_ source: Source) {
        self.source = source
    }

    var count: Int {
        switch source {
        case let .items(items): return items.size
        case let .sections(sections): return sections.size
        }
    }

    func replace(_ source: Source) {
        self.source = source
        bound.removeAll(keepingCapacity: true)
    }

    func text(at index: Int) -> String {
        switch source {
        case let .items(items): return items[index]
        case let .sections(sections): return sections[index]
        }
    }

    func isHeader(_ index: Int) -> Bool {
        if case let .sections(sections) = source { return sections.isHeader(index: index) }
        return false
    }

    /// Rows `[first, last)` that intersect `start ..< end` along the axis.
    /// The bounds are clamped to `0 ... count` before they become integers,
    /// so no edge (infinite, NaN after `inf / inf`, beyond `Int`) can trap:
    /// `max` keeps its first argument when the second is NaN.
    static func window(start: CGFloat, end: CGFloat, extent: CGFloat, count: Int) -> Range<Int> {
        guard count > 0, extent > 0, end > start else { return 0 ..< 0 }
        let rows = CGFloat(count)
        let first = min(rows, max(0, (start / extent).rounded(.down)))
        let last = min(rows, max(first, (end / extent).rounded(.up)))
        return Int(first) ..< Int(last)
    }

    /// Content size, then the labels for the rows in the viewport plus
    /// `overscan` points on each side. `crossExtent` is the list's content
    /// width (vertical) or height (horizontal); `minimumLength` the content
    /// length along the axis when the rows are shorter (the viewport, as
    /// for a list of cells).
    func layout(
        in list: PamVirtualListView,
        horizontal: Bool,
        crossExtent: CGFloat,
        minimumLength: CGFloat,
        overscan: CGFloat
    ) {
        let length = max(CGFloat(count) * rowExtent, minimumLength)
        let contentSize = horizontal
            ? CGSize(width: length, height: crossExtent)
            : CGSize(width: crossExtent, height: length)
        if list.contentSize != contentSize {
            list.contentSize = contentSize
            // Same as a list of cells: a list resting at its end keeps it.
            list.maintainEndAnchor()
            // Fewer rows than the offset reached (a filter applied halfway
            // down): the list lands on its new end, as a RecyclerView does,
            // instead of showing the empty space past it until touched.
            let maximum = list.primaryMaximumOffset
            if !list.isTracking, !list.isDecelerating {
                if horizontal, list.contentOffset.x > maximum {
                    list.contentOffset.x = maximum
                } else if !horizontal, list.contentOffset.y > maximum {
                    list.contentOffset.y = maximum
                }
            }
        }
        let offset = horizontal ? list.contentOffset.x : list.contentOffset.y
        let viewport = horizontal ? list.bounds.width : list.bounds.height
        let rows = Self.window(
            start: offset - overscan,
            end: offset + viewport + overscan,
            extent: rowExtent,
            count: count
        )
        for (index, label) in visible where !rows.contains(index) {
            label.isHidden = true
            pool.append(label)
            visible[index] = nil
            bound.remove(index)
        }
        let flip = list.pamInvertedTransform
        for index in rows {
            let label: PamStringRowLabel
            if let shown = visible[index] {
                label = shown
            } else if let reused = pool.popLast() {
                label = reused
                label.isHidden = false
                visible[index] = label
            } else {
                label = PamStringRowLabel(frame: .zero)
                list.addSubview(label)
                visible[index] = label
            }
            let frame = horizontal
                ? CGRect(x: CGFloat(index) * rowExtent, y: 0, width: rowExtent, height: crossExtent)
                : CGRect(x: 0, y: CGFloat(index) * rowExtent, width: crossExtent, height: rowExtent)
            if label.transform != flip {
                label.transform = .identity
                label.frame = frame
                label.transform = flip
            } else if label.transform == .identity {
                if label.frame != frame { label.frame = frame }
            } else if label.center != CGPoint(x: frame.midX, y: frame.midY) || label.bounds.size != frame.size {
                label.bounds = CGRect(origin: .zero, size: frame.size)
                label.center = CGPoint(x: frame.midX, y: frame.midY)
            }
            if bound.insert(index).inserted {
                label.show(text(at: index), header: isHeader(index), color: textColor)
            }
        }
    }

    /// Labels on screen by row, for tests.
    var visibleRows: [Int: UILabel] { visible }

    func removeAll() {
        for label in visible.values { label.removeFromSuperview() }
        for label in pool { label.removeFromSuperview() }
        visible.removeAll()
        pool.removeAll()
        bound.removeAll()
    }
}

/// One string row: 16 pt text with 20 pt side padding, vertically centered
/// (Android `PackedRowAdapter`). A section header is 13 pt bold in the
/// accent green on a light tint of it, and reads as a header.
final class PamStringRowLabel: UILabel {
    static let horizontalPadding: CGFloat = 20
    private static let headerForeground = UIColor(red: 0, green: 0x6C / 255, blue: 0x49 / 255, alpha: 1)
    private static let headerBackground = UIColor(red: 0, green: 0x87 / 255, blue: 0x5A / 255, alpha: 24 / 255)

    override init(frame: CGRect) {
        super.init(frame: frame)
        numberOfLines = 1
        lineBreakMode = .byTruncatingTail
        isAccessibilityElement = true
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) {
        nil
    }

    func show(_ value: String, header: Bool, color: UIColor) {
        if header {
            attributedText = NSAttributedString(string: value, attributes: [
                .font: UIFont.boldSystemFont(ofSize: 13),
                .foregroundColor: Self.headerForeground,
                .kern: 0.035 * 13,
            ])
            backgroundColor = Self.headerBackground
            accessibilityTraits = .header
        } else {
            attributedText = nil
            text = value
            font = .systemFont(ofSize: 16)
            textColor = color
            backgroundColor = .clear
            accessibilityTraits = .staticText
        }
        accessibilityLabel = value
    }

    override func drawText(in rect: CGRect) {
        super.drawText(in: rect.inset(by: UIEdgeInsets(
            top: 0, left: Self.horizontalPadding, bottom: 0, right: Self.horizontalPadding
        )))
    }
}
