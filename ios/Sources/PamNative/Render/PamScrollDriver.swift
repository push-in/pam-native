import Foundation
import UIKit

/// `scrollDriven` (extension property 1043): worklet tracks whose input is the
/// scroll offset (pt) of the `Scroll` or list whose `nativeRef` is `source`.
/// Wire value: `<source>|<x or y>`, then one `<target>|<base64 PNW1>` line per
/// track (at most one per target).
struct PamScrollDriverSpec {
    let source: String
    let vertical: Bool
    let tracks: [(target: PamWorkletTarget, program: PamWorkletProgram)]

    private static let maxText = 16 * 1024
    private static let refCharacters = Set("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.:-")

    static func parse(_ text: String) -> PamScrollDriverSpec? {
        guard text.utf8.count <= maxText else { return nil }
        let lines = text.split(separator: "\n", omittingEmptySubsequences: false)
        guard lines.count >= 2, lines.count <= 6 else { return nil }
        let head = lines[0].split(separator: "|", omittingEmptySubsequences: false)
        guard head.count == 2,
              (1...64).contains(head[0].count),
              head[0].allSatisfy(refCharacters.contains) else { return nil }
        let vertical: Bool
        switch head[1] {
        case "y": vertical = true
        case "x": vertical = false
        default: return nil
        }
        var tracks: [(target: PamWorkletTarget, program: PamWorkletProgram)] = []
        for line in lines.dropFirst() {
            let parts = line.split(separator: "|", omittingEmptySubsequences: false)
            guard parts.count == 2,
                  let raw = Int(parts[0]),
                  let target = PamWorkletTarget(rawValue: raw),
                  !tracks.contains(where: { $0.target == target }),
                  let bytes = Data(base64Encoded: String(parts[1])),
                  let program = PamWorkletProgram.decode(bytes) else { return nil }
            tracks.append((target, program))
        }
        return PamScrollDriverSpec(source: String(head[0]), vertical: vertical, tracks: tracks)
    }
}

/// A view driven by a scroll source; restores its alpha and transform on `close()`.
final class PamScrollDriverBinding {
    weak var view: UIView?
    let spec: PamScrollDriverSpec
    /// The scroll view the tracks follow, or nil while no view has the source ref.
    weak var source: PamContentScrollView?
    private let baseAlpha: CGFloat
    private let baseTransform: CGAffineTransform
    private let drivesTransform: Bool

    init(view: UIView, spec: PamScrollDriverSpec) {
        self.view = view
        self.spec = spec
        baseAlpha = view.alpha
        baseTransform = view.transform
        drivesTransform = spec.tracks.contains { $0.target != .opacity }
    }

    /// Evaluates every track at the source offset (pt) and writes the results.
    /// Translation, scale and rotation compose into one transform over the
    /// view's own.
    func apply(_ offset: CGPoint) {
        guard let view else { return }
        let input = Double(spec.vertical ? offset.y : offset.x)
        var translationX: CGFloat = 0
        var translationY: CGFloat = 0
        var scale: CGFloat = 1
        var radians: CGFloat = 0
        for track in spec.tracks {
            guard let value = track.program.evaluate(input) else { continue }
            switch track.target {
            case .opacity:
                view.alpha = CGFloat(min(max(value, 0), 1))
            case .translationX:
                translationX = CGFloat(min(max(value, -1_000_000), 1_000_000))
            case .translationY:
                translationY = CGFloat(min(max(value, -1_000_000), 1_000_000))
            case .scale:
                scale = CGFloat(min(max(value, -100), 100))
            case .rotationDegrees:
                radians = CGFloat(min(max(value, -36_000), 36_000)) * .pi / 180
            }
        }
        if drivesTransform {
            view.transform = baseTransform
                .translatedBy(x: translationX, y: translationY)
                .scaledBy(x: scale, y: scale)
                .rotated(by: radians)
        }
    }

    func close() {
        source = nil
        guard let view else { return }
        view.alpha = baseAlpha
        if drivesTransform { view.transform = baseTransform }
    }
}

/// Every `scrollDriven` view of a renderer. A source publishes its offset on
/// each scroll step; only the bindings that resolved to that source run, on
/// the main thread, with no event to PHP.
final class PamScrollDrivers {
    private var bindings: [Int64: PamScrollDriverBinding] = [:]

    func bind(_ id: Int64, _ binding: PamScrollDriverBinding, sources: () -> [PamContentScrollView]) {
        bindings.removeValue(forKey: id)?.close()
        bindings[id] = binding
        resolve(binding, sources())
    }

    func unbind(_ id: Int64) {
        bindings.removeValue(forKey: id)?.close()
    }

    /// A source appeared, moved or changed its ref: every binding picks its nearest source again.
    func sourcesChanged(_ sources: () -> [PamContentScrollView]) {
        guard !bindings.isEmpty else { return }
        let candidates = sources()
        for binding in bindings.values { resolve(binding, candidates) }
    }

    /// `source` scrolled. A binding still without a source and naming this
    /// source's ref resolves first.
    func publish(_ source: PamContentScrollView, sources: () -> [PamContentScrollView]) {
        guard !bindings.isEmpty else { return }
        let offset = source.pamLogicalContentOffset
        for binding in bindings.values {
            if binding.source == nil, binding.spec.source == source.pamNativeRef { resolve(binding, sources()) }
            if binding.source === source { binding.apply(offset) }
        }
    }

    func clear() {
        bindings.values.forEach { $0.close() }
        bindings.removeAll()
    }

    private func resolve(_ binding: PamScrollDriverBinding, _ sources: [PamContentScrollView]) {
        guard let view = binding.view else { return }
        let source = Self.nearest(view, sources.filter { $0.pamNativeRef == binding.spec.source })
        binding.source = source
        binding.apply(source?.pamLogicalContentOffset ?? .zero)
    }

    /// The candidate closest to `view` in the view tree (fewest steps up to a
    /// common ancestor): with the same screen pushed twice, each header
    /// follows the list of its own screen. A candidate in another tree (a
    /// header in a modal window) is used when none shares one.
    static func nearest<Candidate: UIView>(_ view: UIView, _ candidates: [Candidate]) -> Candidate? {
        var best: Candidate?
        var bestDepth = Int.max
        var unrelated: Candidate?
        for candidate in candidates {
            if let depth = stepsToCommonAncestor(view, candidate) {
                if depth < bestDepth {
                    best = candidate
                    bestDepth = depth
                }
            } else if unrelated == nil || (unrelated?.window == nil && candidate.window != nil) {
                unrelated = candidate
            }
        }
        return best ?? unrelated
    }

    private static func stepsToCommonAncestor(_ view: UIView, _ other: UIView) -> Int? {
        var ancestors = Set<ObjectIdentifier>()
        var node: UIView? = other
        while let current = node {
            ancestors.insert(ObjectIdentifier(current))
            node = current.superview
        }
        var steps = 0
        node = view
        while let current = node {
            if ancestors.contains(ObjectIdentifier(current)) { return steps }
            steps += 1
            node = current.superview
        }
        return nil
    }
}
