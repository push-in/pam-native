import Foundation
import ImageIO
import UIKit

private enum PamKeyboardKind: Int64 {
    case text = 1, email, number, phone, decimal, url
}

private enum PamInputModeKind: Int64 {
    case text = 1, none, decimal, numeric, tel, search, email, url
}

private enum PamInputCapitalization: Int64 {
    case none = 1, sentences, words, characters
}

private enum PamReturnKey: Int64 {
    case standard = 1, done, go, next, search, send, none, previous
}

public final class PamRenderer: @unchecked Sendable {
    static let hiddenCellMountBudget: CFTimeInterval = 0.005
    private var deferredVirtualListSyncs = Set<Int64>()
    /// Lists whose mounted cells carry the inverted mirror transform.
    private var invertedListsWithMirroredCells = Set<Int64>()

    var onNativeChildVisibility: ((Int64, Int64, Bool) -> Void)?
    /// Keyboard overlap (points from the PAM root view's bottom) over the
    /// presented Modal of a node, with the keyboard's duration and curve. The
    /// runtime lays that modal's resize/padding KeyboardAvoidingViews out
    /// above it.
    var onSurfaceKeyboardInset: ((Int64, CGFloat, TimeInterval, UInt) -> Void)?
    private let fontLoader = PamFontLoader()
    private let host: UIView
    /// The runtime sink; every bridge goes through `dispatchEvent` (`routeEvent`).
    private let sinkEvent: (Int64, Int, Data) -> Void
    private lazy var dispatchEvent: (Int64, Int, Data) -> Void = { [weak self] id, kind, payload in
        self?.routeEvent(id, kind, payload)
    }
    private let nativeViews: NativeViewRegistry
    private let imageSession: URLSession
    private let imageSessionDelegate: ImageLoadSessionDelegate
    private let imageDecodeQueue: OperationQueue = {
        let queue = OperationQueue()
        queue.name = "dev.pam.native.image-decode"
        queue.maxConcurrentOperationCount = 2
        queue.qualityOfService = .userInitiated
        return queue
    }()
    private var imageLoadContexts: [Int: ImageLoadContext] = [:]
    /// Remote images waiting to load again: a transient failure parked until
    /// the view is near the screen, or a reported failure that loads again
    /// once the view left the screen and came back (no failure sticks).
    private struct ImageRecovery {
        let source: String
        let generation: Int
        var attempt: Int
        var parked: Bool
        var away = false
    }
    private var imageRecoveries: [Int64: ImageRecovery] = [:]

    private var views: [Int64: UIView] = [:]
    internal func mountedView(_ id: Int64) -> UIView? { views[id] }
    private var nodes: [Int64: NodeState] = [:]
    /// Keyboard follow state (see `followKeyboard`).
    fileprivate var keyboardFollowOffsets: [Int64: CGFloat] = [:]
    fileprivate var keyboardFollowAwaitingEngine = Set<Int64>()
    fileprivate var keyboardFollowOverlap: CGFloat = 0
    fileprivate var keyboardFollowGeneration: UInt64 = 0
    private var frames: [Int64: Frame] = [:]
    private var children: [Int64: [Int64]] = [:]
    private var dirtyStackingParents = Set<Int64>()
    private var stackingParents = Set<Int64>()
    /// Mounted list / section-list / virtual-list nodes (no per-commit scan).
    private var virtualListIds = Set<Int64>()
    /// Cells of inactive keyed sections (`listSection`) kept materialized
    /// out of the list: switching back reattaches the same views.
    private var parkedCells = Set<Int64>()
    /// Active keyed section each list last showed.
    private var appliedListSections: [Int64: String] = [:]
    /// Last ListWindow request per windowed list ("firstId,lastId", time).
    private var listWindowRequests: [Int64: (request: String, at: CFTimeInterval)] = [:]
    /// Row at the top of each windowed list and its content offset, as of the
    /// last sync: a placeholder run splitting into rows (or rows going back
    /// to placeholders) above it must not move what is on screen.
    private var listRowAnchors: [Int64: (cell: Int64, row: Int, top: CGFloat)] = [:]
    /// Per list, after each sync: the rows on screen (id, start along the
    /// axis, fully visible), the first rows of the list and whether it rested
    /// at its end. The next sync keeps an anchor row at its pixel offset.
    private var listKeyAnchors: [Int64: PamListKeyAnchor] = [:]
    /// Debug: per list, the previous frame's on-screen row tops (`PamListTrace`).
    private var listTraces: [Int64: PamListTrace] = [:]
    /// Scroll offset of each switched-away section, per list.
    private var listSectionOffsets: [Int64: [String: CGFloat]] = [:]
    private var eventBridges: [Int64: [Int: EventBridge]] = [:]
    /// Only dirty input bridges, never the complete rendered/event node set.
    private var pendingNativeInputs: [ObjectIdentifier: EventBridge] = [:]
    private var interactionBridges: [Int64: PamInteractionBridge] = [:]
    private var animationDelegates: [Int64: PamAnimationDelegate] = [:]
    private var workletAnimators: [Int64: PamWorkletAnimator] = [:]
    private var localModalActions: [Int64: UIAction.Identifier] = [:]
    private lazy var motion = PamMotionCoordinator(
        dispatch: { [weak self] id, kind, payload in self?.dispatchEvent(id, kind, payload) },
        isMounted: { [weak self] id in self?.views[id] != nil },
        wants: { [weak self] id, key in self?.nodes[id]?.properties[key] != nil },
        firstChild: { [weak self] id in
            guard let self, let child = self.children[id]?.first else { return nil }
            return self.views[child]
        },
        childAt: { [weak self] id, index in
            guard let self, let children = self.children[id], children.indices.contains(index) else { return nil }
            return self.views[children[index]]
        }
    )
    /// Adjacent native detectors share their first managed content View.
    /// An intermediate View or Drag keeps the previous independent target.
    func nativeTransformTarget(_ nodeId: Int64) -> UIView? {
        guard let childId = children[nodeId]?.first, let child = views[childId] else { return nil }
        if nodes[nodeId]?.properties[PamConstants.gestureNativeTransform]?.boolOrNil() == true,
           motion.existing(nodeId)?.drag?.config == nil,
           let childState = nodes[childId], childState.kind == .pressable,
           childState.properties[PamConstants.gestureNativeTransform]?.boolOrNil() == true,
           motion.existing(childId)?.drag?.config == nil {
            return nativeTransformTarget(childId) ?? child
        }
        return child
    }

    private var keyboardInsetObservers: [Int64: PamKeyboardInsetObserver] = [:]
    private var viewPool: [String: [UIView]] = [:]
    private var viewPoolCount = 0
    private lazy var layoutEvents = PamLayoutEvents(
        resolve: { [weak self] id in self?.relativeLayoutFrame(id) },
        dispatch: { [weak self] id, payload in
            self?.dispatchEvent(id, EventKind.layout.rawValue, payload)
        }
    )

    /// True once the engine lays out SafeAreaView insets from the window safe
    /// area (`pam_native_runtime_set_safe_area_insets`); native insets are then
    /// never applied a second time.
    var engineManagedSafeArea = false {
        didSet {
            guard engineManagedSafeArea != oldValue else { return }
            let relayout = { [weak self] in
                guard let self else { return }
                for (id, state) in self.nodes where state.kind == .safeAreaView {
                    self.applyLayout(id)
                    self.children[id]?.forEach { self.applyLayout($0) }
                }
            }
            if Thread.isMainThread { relayout() } else { DispatchQueue.main.async(execute: relayout) }
        }
    }

    /// True while `id` belongs to the committed tree (events for removed nodes are stale).
    func hasNode(_ id: Int64) -> Bool {
        id == 0 || nodes[id] != nil
    }
    private var rootId: Int64 = 0
    private var nextMountOrder: Int64 = 1
    private let maxEventBytes = 1024 * 1024
    /// Mounted `StatusBar` nodes; PamStatusBarCoordinator resolves them.
    private var statusBarIds = Set<Int64>()
    private var statusBarDirty = false
    /// Navigation revisions received inside a commit run after its moves and
    /// layouts, like Android's pre-draw transition: a route moved to the top
    /// in the same batch as the revision is the incoming one.
    private var committing = false
    /// Image sources waiting for their view's first layout (requestImageLoad).
    private var pendingImageLoads: [Int64: String] = [:]
    private var pendingImageFlushScheduled = false
    private var deferredNavigations: [(host: PamNavigationHost, revision: Int64)] = []
    private var statusBarResolveScheduled = false
    private var statusBarObserver: NSObjectProtocol?
    /// The band behind the status bar, mounted on the host while the
    /// resolved `StatusBar` config paints one (`backgroundColor`, opaque) and
    /// the app opted in (`PamStatusBarBand.paintsBackground`).
    private(set) var statusBarBand: PamStatusBarBand?
    private var routeCoverageObserver: NSObjectProtocol?
    private var imageResidencyObserver: NSObjectProtocol?
    private var voiceOverObserver: NSObjectProtocol?
    /// Modals mounted on the root host instead of their logical parent.
    private var liftedModals = Set<ObjectIdentifier>()
    /// Remote images that can drop their pixels away from the screen and
    /// restore them near it (`PamImageResidency`).
    private var residentImages: [Int64: ResidentImage] = [:]
    /// Nodes with `on:routeCovered`/`on:routeFocused` and their last coverage.
    private var routeListeners: [Int64: PamRouteFocusTracker] = [:]
    /// Nodes bound to a player position (`mediaClock`, `mediaProgress`).
    private var mediaBoundIds: Set<Int64> = []
    /// `scrollDriven` views and the scroll sources they follow (see `PamScrollDrivers`).
    private let scrollDrivers = PamScrollDrivers()
    /// A driver or a source changed in this commit: bindings resolve their source after layout.
    private var scrollDriversDirty = false
    /// Mounted `accessibilityLiveRegion` polite/assertive nodes and what
    /// VoiceOver last announced for each (`announceLiveRegions`).
    private var liveRegions: [Int64: PamLiveRegion] = [:]
    /// Posts a live region announcement; tests capture it.
    var liveRegionAnnouncer: (NSAttributedString) -> Void = { announcement in
        UIAccessibility.post(notification: .announcement, argument: announcement)
    }
    /// Live regions are only read while VoiceOver runs; tests force it on.
    var liveRegionAnnouncementsEnabled: () -> Bool = { UIAccessibility.isVoiceOverRunning }

    public init(
        hostView: UIView,
        nativeViews: [String: NativeViewFactory] = [:],
        dispatchEvent: @escaping (Int64, Int, Data) -> Void
    ) {
        self.host = hostView
        self.sinkEvent = dispatchEvent
        self.nativeViews = NativeViewRegistry(additionalFactories: nativeViews)
        let sessionDelegate = ImageLoadSessionDelegate()
        self.imageSessionDelegate = sessionDelegate
        self.imageSession = URLSession(
            configuration: .default,
            delegate: sessionDelegate,
            delegateQueue: OperationQueue.main,
        )
        sessionDelegate.renderer = self
        // A modal shown or hidden, or a finished route transition, changes
        // which StatusBar nodes are active without a commit.
        statusBarObserver = NotificationCenter.default.addObserver(
            forName: PamStatusBarCoordinator.invalidated,
            object: nil,
            queue: .main
        ) { [weak self] _ in
            self?.scheduleStatusBarResolve()
        }
        #if DEBUG
        PamLayoutSnapshot.install(self)
        #endif
        routeCoverageObserver = NotificationCenter.default.addObserver(
            forName: PamRouteCoverage.didChange,
            object: nil,
            queue: .main
        ) { [weak self] _ in
            self?.syncRouteListeners()
            self?.syncLiftedModals()
            PamImageResidency.requestSweep()
        }
        imageResidencyObserver = NotificationCenter.default.addObserver(
            forName: PamImageResidency.sweepRequested,
            object: nil,
            queue: .main
        ) { [weak self] _ in
            self?.sweepImageResidency()
        }
        voiceOverObserver = NotificationCenter.default.addObserver(
            forName: UIAccessibility.voiceOverStatusDidChangeNotification,
            object: nil,
            queue: .main
        ) { [weak self] _ in
            self?.liveRegionAnnouncementsDidChange()
        }
    }

    deinit {
        if let statusBarObserver {
            NotificationCenter.default.removeObserver(statusBarObserver)
        }
        if let routeCoverageObserver {
            NotificationCenter.default.removeObserver(routeCoverageObserver)
        }
        if let imageResidencyObserver {
            NotificationCenter.default.removeObserver(imageResidencyObserver)
        }
        if let voiceOverObserver {
            NotificationCenter.default.removeObserver(voiceOverObserver)
        }
    }

    /// `on:routeCovered` / `on:routeFocused`: evaluated when a route or tab
    /// scene changed visibility (and when a listener mounts), dispatched only
    /// when a listener's coverage really changed.
    func syncRouteListeners() {
        guard !routeListeners.isEmpty else { return }
        for (id, var tracker) in routeListeners {
            guard let view = views[id], let state = nodes[id] else { continue }
            guard let covered = tracker.update(PamRouteCoverage.isCovered(view)) else { continue }
            routeListeners[id] = tracker
            let property = covered ? PamConstants.onRouteCovered : PamConstants.onRouteFocused
            let event = covered ? EventKind.routeCovered : EventKind.routeFocused
            if state.properties[property] != nil {
                dispatchEvent(id, event.rawValue, Data())
            }
        }
    }

    /// The view the runtime renders into.
    var hostView: UIView? { host }

    private func nativeColor(named name: String?) -> UIColor? {
        guard let name, !name.isEmpty else { return nil }
        return UIColor(named: name, in: .main, compatibleWith: host.traitCollection)
    }

    private func decodeNativeStateStyles(_ source: String?) -> [Int: [Int: Any]] {
        guard let source, let data = source.data(using: .utf8),
              let object = try? JSONSerialization.jsonObject(with: data) as? [String: Any]
        else { return [:] }
        var output: [Int: [Int: Any]] = [:]
        for (state, rawDeclarations) in object {
            guard let stateId = Int(state),
                  let declarations = rawDeclarations as? [String: Any]
            else { continue }
            var typed: [Int: Any] = [:]
            for (property, value) in declarations {
                if let propertyId = Int(property) { typed[propertyId] = value }
            }
            output[stateId] = typed
        }
        return output
    }

    public func commit(_ batches: [[Mutation]]) {
        if !Thread.isMainThread {
            DispatchQueue.main.async { [weak self] in
                self?.commit(batches)
            }
            return
        }

        guard !batches.isEmpty else {
            return
        }

        let followedBefore = keyboardFollowPositions()
        var dirtyLayouts = Set<Int64>()
        // Lists whose subtree, frames or own configuration changed; clean
        // lists are not re-windowed and modal triggers are only re-bound when
        // the structure or a marker changed (no full-tree passes per commit).
        var dirtyLists = Set<Int64>()
        var needsModalSync = false
        let outerCommit = committing
        committing = true
        if !liftedModals.isEmpty { prepareModalRemovals(batches) }
        func markList(of id: Int64) {
            if let list = virtualListAncestor(of: id) { dirtyLists.insert(list) }
        }

        for rawBatch in batches {
            for mutation in Self.transitionSpecsFirst(rawBatch) {
                switch mutation {
                case let .create(node):
                    create(node)
                    markList(of: node.id)
                    needsModalSync = true
                case let .remove(id):
                    markList(of: id)
                    remove(id)
                    needsModalSync = true
                case let .update(id, key, value):
                    update(id: id, key: key, value: value)
                    // A StatusBar changed, or a modal or an ancestor was
                    // shown or hidden over one.
                    if statusBarIds.contains(id)
                        || (key == PamConstants.visible && !statusBarIds.isEmpty) {
                        statusBarDirty = true
                    }
                    if virtualListIds.contains(id) { dirtyLists.insert(id) }
                    if key == PamConstants.listSection { markList(of: id) }
                    if key == PamConstants.value { needsModalSync = true }
                case let .move(id, parent, index):
                    if !statusBarIds.isEmpty { statusBarDirty = true }
                    markList(of: id)
                    move(id: id, parent: parent, index: index)
                    markList(of: id)
                    needsModalSync = true
                case let .layout(id, frame):
                    frames[id] = frame
                    dirtyLayouts.insert(id)
                    markList(of: id)
                case let .setRoot(id):
                    rootId = id
                    statusBarDirty = true
                    dirtyLists.formUnion(virtualListIds)
                    needsModalSync = true
                }
            }
        }

        dirtyLayouts.forEach { id in
            applyLayout(id)
        }
        dirtyLists.forEach { syncVirtualList($0) }
        if !pendingScrollAnchors.isEmpty { restorePendingScrollAnchors(layoutsChanged: !dirtyLayouts.isEmpty) }
        if scrollDriversDirty, !outerCommit {
            scrollDriversDirty = false
            scrollDrivers.sourcesChanged(scrollDriverSources)
        }
        flushPendingImageLoads()
        if !residentImages.isEmpty {
            PamImageResidency.requestSweep()
        }
        committing = outerCommit
        if !outerCommit {
            // A sync-mode change must observe the final authored value of
            // this commit, irrespective of the order of its prop mutations.
            for bridge in Array(pendingNativeInputs.values) {
                bridge.flushImmediateNativeChange()
            }
        }
        if !outerCommit, !deferredNavigations.isEmpty {
            let navigations = deferredNavigations
            deferredNavigations.removeAll()
            navigations.forEach { $0.host.navigate($0.revision) }
        }
        flushStackingOrder()
        if !followedBefore.isEmpty { reconcileKeyboardFollow(followedBefore) }
        if needsModalSync {
            syncLocalModalTriggers()
        }
        if statusBarDirty {
            statusBarDirty = false
            resolveStatusBar()
            // A modal made visible in this commit presents on the next turn.
            scheduleStatusBarResolve()
        }
        PamSafeAreaInspector.scheduleScan(of: host)
        if !outerCommit, !liveRegions.isEmpty {
            announceLiveRegions()
        }
    }

    private func scheduleStatusBarResolve() {
        guard !statusBarResolveScheduled else { return }
        statusBarResolveScheduled = true
        DispatchQueue.main.async { [weak self] in
            guard let self else { return }
            self.statusBarResolveScheduled = false
            self.resolveStatusBar()
        }
    }

    /// RN `StatusBar` stack: the active nodes, merged in mount order.
    private func resolveStatusBar() {
        guard !statusBarIds.isEmpty || PamStatusBarCoordinator.shared.config != .initial else { return }
        let declarations = statusBarIds
            .compactMap { nodes[$0] }
            .filter { state in views[state.id].map(Self.isStatusBarActive) ?? false }
            .sorted { $0.mountOrder < $1.mountOrder }
            .map { state in
                PamStatusBarDeclaration(
                    appearance: state.properties[PamConstants.statusBarStyle]?
                        .integerOrNil().map { Int($0) },
                    hidden: state.properties[PamConstants.statusBarHidden]?.boolOrNil(),
                    animated: state.properties[PamConstants.statusBarAnimated]?.boolOrNil(),
                    backgroundColor: state.properties[PamConstants.statusBarColor]?.integerOrNil(),
                    translucent: state.properties[PamConstants.statusBarTranslucent]?.boolOrNil()
                )
            }
        let config = PamStatusBarCoordinator.merge(declarations)
        PamStatusBarCoordinator.shared.apply(config)
        syncStatusBarBand(config)
    }

    /// Mounts, recolours or removes the band behind the status bar for
    /// `config`. The band stays the host's topmost subview: like Android's
    /// window status bar (and a modal's own window there), it covers the
    /// screen and any in-tree modal alike, with the colour the stack resolved.
    private func syncStatusBarBand(_ config: PamStatusBarConfig) {
        guard PamStatusBarBand.paintsBackground, let color = config.bandColor else {
            statusBarBand?.removeFromSuperview()
            statusBarBand = nil
            return
        }
        let band: PamStatusBarBand
        if let mounted = statusBarBand {
            band = mounted
            if band.superview !== host { band.mount(on: host) }
        } else {
            band = PamStatusBarBand()
            band.mount(on: host)
            statusBarBand = band
        }
        if host.subviews.last !== band { host.bringSubviewToFront(band) }
        band.setColor(color, animated: config.animated)
    }

    /// In a window, in no hidden ancestor (an inactive route) and in no
    /// modal that is closed or closing.
    static func isStatusBarActive(_ view: UIView) -> Bool {
        guard view.window != nil else { return false }
        var current: UIView? = view
        while let candidate = current {
            if let modal = candidate as? PamModalHost {
                if !modal.showsContent { return false }
            } else if candidate.isHidden {
                return false
            }
            current = candidate.superview
        }
        return true
    }

    public func trimMemory(_ critical: Bool) {
        guard Thread.isMainThread else {
            DispatchQueue.main.async { [weak self] in
                self?.trimMemory(critical)
            }
            return
        }
        viewPool.removeAll()
        viewPoolCount = 0
        PamDecodedImageCache.shared.removeAll()
        guard critical else {
            // Android UI_HIDDEN parity: halve the media memory layer only.
            PamMediaDiskCache.shared.trimMemory(critical: false)
            return
        }
        for cellId in parkedCells {
            dematerializeSubtree(cellId)
        }
        parkedCells.removeAll()
        for node in nodes.values {
            cancelImageLoad(for: node)
        }
        PamMediaDiskCache.shared.trimMemory(critical: true)
        syncVirtualLists(forceMinimal: true)
    }

    public func setApplicationActive(_ active: Bool) {
        guard Thread.isMainThread else {
            DispatchQueue.main.async { [weak self] in self?.setApplicationActive(active) }
            return
        }
        if active { PamMediaView.appInBackground = false }
        for view in views.values {
            if let media = view as? PamMediaView {
                if active {
                    media.onHostResume()
                } else {
                    media.onHostPause()
                }
            }
        }
    }

    /// The app entered the background: players release their decoders.
    public func setApplicationBackground() {
        guard Thread.isMainThread else {
            DispatchQueue.main.async { [weak self] in self?.setApplicationBackground() }
            return
        }
        PamMediaView.appInBackground = true
        for view in views.values {
            (view as? PamMediaView)?.onHostBackground()
        }
    }

    // MARK: Scroll anchors across re-measures and remounts

    /// Anchors waiting for the commit that re-measures or rebuilds their
    /// rows: a Dynamic Type change (`refreshTextScale`, re-applied on each
    /// commit with layouts until the deadline) or a remount on this new
    /// renderer (`adoptScrollAnchors`, applied once by its first commit).
    private var pendingScrollAnchors: [Int64: PamScrollRemountAnchor] = [:]
    private var pendingScrollAnchorsDeadline: CFTimeInterval = 0
    private var pendingScrollAnchorsOnce = false
    private static let textScaleAnchorWindow: CFTimeInterval = 1
    private static let remountAnchorWindow: CFTimeInterval = 5

    /// Where every mounted ScrollView and virtual list rests, by anchor row
    /// (main thread). Android `PamRenderer.captureRemountViewState`.
    func captureScrollAnchors() -> [Int64: PamScrollRemountAnchor] {
        dispatchPrecondition(condition: .onQueue(.main))
        var anchors: [Int64: PamScrollRemountAnchor] = [:]
        for (id, view) in views {
            if let list = view as? PamVirtualListView {
                anchors[id] = captureListAnchor(id, list: list)
            } else if let scroll = view as? PamAnchoredScrollView {
                anchors[id] = captureScrollViewAnchor(id, scroll: scroll)
            }
        }
        return anchors
    }

    /// The remount this new renderer receives next puts every ScrollView and
    /// list back on these rows (empty: nothing to restore, a cold start).
    func adoptScrollAnchors(_ anchors: [Int64: PamScrollRemountAnchor]) {
        dispatchPrecondition(condition: .onQueue(.main))
        pendingScrollAnchors = anchors
        pendingScrollAnchorsOnce = !anchors.isEmpty
        pendingScrollAnchorsDeadline = CACurrentMediaTime() + Self.remountAnchorWindow
    }

    /// Cells along the list axis in content coordinates (id, start, extent).
    private func listAnchorRows(_ id: Int64, list: PamVirtualListView) -> [(id: Int64, start: CGFloat, extent: CGFloat)] {
        guard let listFrame = frames[id] else { return [] }
        let horizontal = list.horizontal
        let padding = list.pamContentPadding
        return (children[id] ?? []).compactMap { cellId -> (id: Int64, start: CGFloat, extent: CGFloat)? in
            guard !parkedCells.contains(cellId), let frame = frames[cellId] else { return nil }
            if horizontal {
                return (id: cellId, start: CGFloat(frame.x - listFrame.x) - padding.left, extent: CGFloat(frame.width))
            }
            return (id: cellId, start: CGFloat(frame.y - listFrame.y) - padding.top, extent: CGFloat(frame.height))
        }
    }

    /// Children of `parent` along a ScrollView's axis in its content coordinates.
    private func scrollAnchorRows(_ parent: Int64, scroll: PamAnchoredScrollView, scrollFrame: Frame) -> [(id: Int64, start: CGFloat, extent: CGFloat)] {
        let horizontal = scroll.horizontal
        let padding = scroll.pamContentPadding
        return (children[parent] ?? []).compactMap { child -> (id: Int64, start: CGFloat, extent: CGFloat)? in
            guard let frame = frames[child], views[child]?.isHidden != true else { return nil }
            if horizontal {
                return (id: child, start: CGFloat(frame.x - scrollFrame.x) - padding.left, extent: CGFloat(frame.width))
            }
            return (id: child, start: CGFloat(frame.y - scrollFrame.y) - padding.top, extent: CGFloat(frame.height))
        }
    }

    private func captureListAnchor(_ id: Int64, list: PamVirtualListView) -> PamScrollRemountAnchor? {
        guard list.bounds.width > 0, list.bounds.height > 0 else { return nil }
        let horizontal = list.horizontal
        let offset = horizontal ? list.contentOffset.x : list.contentOffset.y
        let minimum = horizontal ? -list.adjustedContentInset.left : -list.adjustedContentInset.top
        if let end = PamScrollRemountAnchor.end(
            offset: offset, minimum: minimum, maximum: list.primaryMaximumOffset,
            horizontal: horizontal, reversed: list.pamInverted
        ) {
            return end
        }
        let viewport = horizontal ? list.bounds.width : list.bounds.height
        let edge = PamScrollRemountAnchor.edge(offset: offset, viewport: viewport, reversed: list.pamInverted)
        guard let row = PamScrollRemountAnchor.hit(listAnchorRows(id, list: list), edge: edge, reversed: list.pamInverted) else {
            return nil
        }
        return PamScrollRemountAnchor(
            rowId: row.id,
            fraction: PamScrollRemountAnchor.fraction(of: row, edge: edge, reversed: list.pamInverted),
            atStart: false,
            atEnd: false,
            horizontal: horizontal,
            reversed: list.pamInverted
        )
    }

    /// The node under the leading edge, descending through wrappers at least
    /// a viewport long (a content column) to the row the reader sees; a
    /// pager's page is the anchor.
    private func captureScrollViewAnchor(_ id: Int64, scroll: PamAnchoredScrollView) -> PamScrollRemountAnchor? {
        guard scroll.bounds.width > 0, scroll.bounds.height > 0, let scrollFrame = frames[id] else { return nil }
        let horizontal = scroll.horizontal
        let offset = horizontal ? scroll.contentOffset.x : scroll.contentOffset.y
        let minimum = horizontal ? -scroll.adjustedContentInset.left : -scroll.adjustedContentInset.top
        if let end = PamScrollRemountAnchor.end(
            offset: offset, minimum: minimum, maximum: scroll.primaryMaxOffset,
            horizontal: horizontal, reversed: false
        ) {
            return end
        }
        let viewport = horizontal ? scroll.bounds.width : scroll.bounds.height
        var parent = id
        var anchor: (id: Int64, start: CGFloat, extent: CGFloat)?
        for _ in 0..<Self.scrollAnchorDepth {
            guard let hit = PamScrollRemountAnchor.hit(
                scrollAnchorRows(parent, scroll: scroll, scrollFrame: scrollFrame), edge: offset, reversed: false
            ) else { break }
            anchor = hit
            // A pager's page (one viewport long) is the anchor; the content
            // row holding the pages is descended like a content column.
            if hit.extent < viewport || (scroll.pamPagingEnabled && hit.extent <= viewport + 0.5) { break }
            parent = hit.id
        }
        guard let anchor else { return nil }
        return PamScrollRemountAnchor(
            rowId: anchor.id,
            fraction: PamScrollRemountAnchor.fraction(of: anchor, edge: offset, reversed: false),
            atStart: false,
            atEnd: false,
            horizontal: horizontal,
            reversed: false
        )
    }

    private static let scrollAnchorDepth = 16

    private func restorePendingScrollAnchors(layoutsChanged: Bool) {
        guard CACurrentMediaTime() <= pendingScrollAnchorsDeadline else {
            pendingScrollAnchors.removeAll()
            pendingScrollAnchorsOnce = false
            return
        }
        guard layoutsChanged else { return }
        let remount = pendingScrollAnchorsOnce
        for (id, anchor) in pendingScrollAnchors {
            if let list = views[id] as? PamVirtualListView {
                // The reader took over (a drag): their position wins.
                if list.isTracking || list.isDragging {
                    pendingScrollAnchors[id] = nil
                    continue
                }
                restoreListAnchor(id, list: list, anchor: anchor)
            } else if let scroll = views[id] as? PamAnchoredScrollView {
                if scroll.isTracking || scroll.isDragging {
                    pendingScrollAnchors[id] = nil
                    continue
                }
                restoreScrollViewAnchor(id, scroll: scroll, anchor: anchor, remount: remount)
            }
        }
        if remount {
            pendingScrollAnchors.removeAll()
            pendingScrollAnchorsOnce = false
        }
    }

    private func restoreListAnchor(_ id: Int64, list: PamVirtualListView, anchor: PamScrollRemountAnchor) {
        guard list.horizontal == anchor.horizontal, list.pamInverted == anchor.reversed,
              list.bounds.width > 0, list.bounds.height > 0 else { return }
        let horizontal = anchor.horizontal
        let row = anchor.rowId == 0 ? nil : listAnchorRows(id, list: list)
            .first { $0.id == anchor.rowId }
            .map { (start: $0.start, extent: $0.extent) }
        guard let offset = anchor.restoredOffset(
            row: row,
            viewport: horizontal ? list.bounds.width : list.bounds.height,
            minimum: horizontal ? -list.adjustedContentInset.left : -list.adjustedContentInset.top,
            maximum: list.primaryMaximumOffset
        ) else { return }
        // A retained `initialScrollIndex` no longer applies: the reader had left it.
        list.pamInitialScrollIndexApplied = true
        let current = horizontal ? list.contentOffset.x : list.contentOffset.y
        guard abs(current - offset) >= 0.5 else { return }
        list.pamStopDeceleration()
        if horizontal {
            list.contentOffset.x = offset
        } else {
            list.contentOffset.y = offset
        }
        // Mount the rows now on screen and anchor the next sync on them.
        listKeyAnchors[id] = nil
        syncVirtualList(id)
    }

    private func restoreScrollViewAnchor(_ id: Int64, scroll: PamAnchoredScrollView, anchor: PamScrollRemountAnchor, remount: Bool) {
        guard scroll.horizontal == anchor.horizontal, let scrollFrame = frames[id],
              scroll.bounds.width > 0, scroll.bounds.height > 0 else { return }
        let horizontal = anchor.horizontal
        var row: (start: CGFloat, extent: CGFloat)?
        if anchor.rowId != 0 {
            guard let frame = frames[anchor.rowId] else { return }
            if horizontal {
                row = (start: CGFloat(frame.x - scrollFrame.x) - scroll.pamContentPadding.left, extent: CGFloat(frame.width))
            } else {
                row = (start: CGFloat(frame.y - scrollFrame.y) - scroll.pamContentPadding.top, extent: CGFloat(frame.height))
            }
        }
        guard let offset = anchor.restoredOffset(
            row: row,
            viewport: horizontal ? scroll.bounds.width : scroll.bounds.height,
            minimum: horizontal ? -scroll.adjustedContentInset.left : -scroll.adjustedContentInset.top,
            maximum: scroll.primaryMaxOffset,
            paging: scroll.pamPagingEnabled
        ) else { return }
        scroll.pamRestoreAnchoredOffset(offset, remount: remount)
    }

    public func close() {
        guard Thread.isMainThread else {
            DispatchQueue.main.async { [weak self] in
                self?.close()
            }
            return
        }

        for (_, bridgeByKind) in eventBridges {
            for (_, bridge) in bridgeByKind {
                bridge.detach()
            }
        }
        eventBridges.removeAll()
        pendingNativeInputs.removeAll()
        interactionBridges.values.forEach { $0.detach() }
        interactionBridges.removeAll()
        animationDelegates.removeAll()
        workletAnimators.values.forEach { $0.stop() }
        workletAnimators.removeAll()
        scrollDrivers.clear()
        for view in views.values { (view as? PamContentScrollView)?.pamOnOffsetChanged = nil }
        localModalActions.removeAll()
        keyboardInsetObservers.removeAll()
        viewPool.removeAll()
        viewPoolCount = 0

        for node in nodes.values {
            cancelImageLoad(for: node)
        }
        imageSession.invalidateAndCancel()
        imageLoadContexts.removeAll()

        onNativeChildVisibility = nil
        for (nodeId, view) in views {
            PamViewEffects.reset(view)
            (view as? NativeChildVisibilityHost)?.onChildVisibilityChanged = nil
            nativeViews.release(view: view)
            view.removeFromSuperview()
            nodes[nodeId]?.childrenNeedRethrow = nil
        }

        nodes.removeAll()
        virtualListIds.removeAll()
        views.removeAll()
        frames.removeAll()
        children.removeAll()
        dirtyStackingParents.removeAll()
        stackingParents.removeAll()
        statusBarBand = nil
        host.subviews.forEach { $0.removeFromSuperview() }
        host.layoutIfNeeded()
        nativeViews.close()

        rootId = 0
        nextMountOrder = 1
        statusBarIds.removeAll()
        resolveStatusBar()
    }

    private func create(_ spec: NodeSpec) {
        guard nodes[spec.id] == nil else {
            return
        }

        let state = NodeState(
            id: spec.id,
            parent: spec.parent,
            index: spec.index,
            kind: spec.kind,
            properties: spec.properties,
            mountOrder: nextMountOrder,
            imageTask: nil,
            imageGeneration: 0,
            imageLoading: false,
            imageProgressLoaded: 0,
            imageProgressTotal: 0,
            imageProgressScheduled: false,
        )
        nextMountOrder += 1
        nodes[spec.id] = state
        if spec.kind == .statusBar {
            statusBarIds.insert(spec.id)
            statusBarDirty = true
        }
        if spec.kind == .list || spec.kind == .sectionList || spec.kind == .virtualList {
            virtualListIds.insert(spec.id)
        }
        addChild(to: state.parent, child: state.id)

        if virtualListAncestor(of: state.parent) == nil {
            materialize(state)
        }
    }

    private func syncLocalModalTriggers() {
        let modalPrefix = "pam:local-modal:"
        let triggerPrefix = "pam:local-modal-trigger:"
        var modals: [String: PamModalHost] = [:]

        for (nodeId, state) in nodes where state.kind == .modal {
            guard
                let marker = state.properties[PamConstants.value]?.textOrNil(),
                marker.hasPrefix(modalPrefix),
                let modal = views[nodeId] as? PamModalHost
            else {
                continue
            }
            modals[String(marker.dropFirst(modalPrefix.count))] = modal
        }

        for (nodeId, view) in views {
            guard let button = view as? UIButton else { continue }
            let marker = nodes[nodeId]?.properties[PamConstants.value]?.textOrNil()
            if localModalActions[nodeId] == nil && marker?.hasPrefix(triggerPrefix) != true {
                continue
            }
            if let identifier = localModalActions.removeValue(forKey: nodeId) {
                button.removeAction(identifiedBy: identifier, for: .touchUpInside)
            }
            guard
                let marker = nodes[nodeId]?
                    .properties[PamConstants.value]?.textOrNil(),
                marker.hasPrefix(triggerPrefix),
                let modal = modals[String(marker.dropFirst(triggerPrefix.count))]
            else {
                continue
            }
            let identifier = UIAction.Identifier(
                "dev.pam.local-modal.\(nodeId)"
            )
            button.addAction(
                UIAction(identifier: identifier) { [weak modal] _ in
                    modal?.setVisible(true)
                },
                for: .touchUpInside
            )
            localModalActions[nodeId] = identifier
        }
    }

    /// A presented Modal unmounted by this commit (itself or an ancestor)
    /// starts its shared elements home, or records its content for the exit
    /// it plays once unmounted, while its views are still laid out, before
    /// the removals take them away (Android parity).
    private func prepareModalRemovals(_ batches: [[Mutation]]) {
        var removed = Set<Int64>()
        for batch in batches {
            for mutation in batch {
                if case let .remove(id) = mutation { removed.insert(id) }
            }
        }
        guard !removed.isEmpty else { return }
        for case let modal as PamModalHost in host.subviews where modal.isPresentedOnScreen {
            var current = Int64(modal.tag)
            var depth = 0
            while current != 0, depth < 512 {
                if removed.contains(current) {
                    modal.prepareRemoval()
                    break
                }
                current = nodes[current]?.parent ?? 0
                depth += 1
            }
        }
    }

    private func remove(_ id: Int64) {
        guard let state = nodes[id] else {
            return
        }
        let childIds = children[id] ?? []
        for childId in childIds {
            remove(childId)
        }
        if statusBarIds.remove(id) != nil {
            statusBarDirty = true
        }

        eventBridges[id]?.forEach { _, bridge in
            bridge.detach()
        }
        eventBridges[id] = nil
        routeListeners[id] = nil
        if mediaBoundIds.remove(id) != nil, let view = views[id] {
            view.pamMediaClockRef = nil
            view.pamMediaProgressRef = nil
        }
        if let view = views[id] { PamTimeBinding.clear(view) }
        interactionBridges.removeValue(forKey: id)?.detach()
        animationDelegates[id] = nil
        workletAnimators.removeValue(forKey: id)?.stop()
        scrollDrivers.unbind(id)
        if let source = views[id] as? PamContentScrollView, source.pamNativeRef != nil {
            source.pamOnOffsetChanged = nil
            scrollDriversDirty = true
        }
        motion.remove(id)
        localModalActions[id] = nil
        liveRegions[id] = nil
        keyboardInsetObservers.removeValue(forKey: id)?.reset()
        layoutEvents.forget(id)

        cancelImageLoad(for: state)

        if let view = views[id] {
            PamViewEffects.reset(view)
            (view as? NativeChildVisibilityHost)?.onChildVisibilityChanged = nil
            nativeViews.release(view: view)
            if let navigation = views[state.parent] as? PamNavigationHost {
                navigation.removeRoute(view)
            } else {
                view.removeFromSuperview()
            }
        }

        removeChild(from: state.parent, child: id)
        views[id] = nil
        nodes[id] = nil
        residentImages[id] = nil
        virtualListIds.remove(id)
        parkedCells.remove(id)
        appliedListSections[id] = nil
        listSectionOffsets[id] = nil
        listWindowRequests[id] = nil
        listRowAnchors[id] = nil
        listKeyAnchors[id] = nil
        listTraces[id] = nil
        frames[id] = nil
        children[id] = nil
        imageLoadContexts = imageLoadContexts.filter { _, context in
            context.nodeId != id
        }

        if id == rootId {
            rootId = 0
        }
    }

    private func update(id: Int64, key: Int, value: PropValue?) {
        guard let state = nodes[id] else {
            return
        }

        if let value {
            state.properties[key] = value
        } else {
            state.properties.removeValue(forKey: key)
        }
        guard let view = views[id] else { return }

        if let value {
            applyProperty(view: view, nodeId: id, key: key, value: value)
            if key == PamConstants.value || key == PamConstants.text || key == PamConstants.secure {
                applyInputSelection(view: view, nodeId: id)
            }
        } else {
            resetProperty(view: view, nodeId: id, key: key, state: state)
            if key == PamConstants.source,
               let imageView = imageView(for: view) {
                cancelImageLoad(for: state)
                imageView.image = nil
                (view as? PamDrawingCanvas)?.imageDidChange()
            }
        }

        applyMotionProperty(view: view, nodeId: id, key: key, value: value)

        if isEventProperty(key) ||
            key == PamConstants.scrollHorizontal ||
            key == PamConstants.listHorizontal ||
            key == PamConstants.endReachedThreshold ||
            PamRenderer.motionEventKeys.contains(key) {
            installEvents(for: id)
        }
        if let label = view as? UILabel, !(label is PamTextView),
           state.properties[PamConstants.onTextLayout] != nil {
            motion.scheduleTextLayout(nodeId: id, label: label)
        }

        if state.kind == .customView && key == PamConstants.hostProperties {
            nativeViews.update(
                view: view,
                properties: value?.propertiesOrNil() ?? [:],
            )
        }

        if key == PamConstants.source, let source = value?.textOrNil() {
            if let imageView = imageView(for: view) {
                requestImageLoad(source, into: imageView, nodeId: id)
            }
        }
    }

    private func move(id: Int64, parent: Int64, index: Int) {
        guard let state = nodes[id] else {
            return
        }

        // Only the logical index changed (a sibling before it was removed or
        // inserted): keep the view where it is. Removing it from its superview
        // resigns a focused input inside it (an autoFocus field of a sheet
        // loses its keyboard) and restarts a presented Modal/BottomSheet.
        let keepsPlace = views[id]?.superview != nil &&
            state.parent == parent &&
            virtualListAncestor(of: parent) == nil
        let previousPosition = keepsPlace ? children[parent]?.firstIndex(of: id) : nil
        let previousParent = state.parent
        removeChild(from: state.parent, child: id)
        state.parent = parent
        state.index = index
        addChild(to: parent, child: id)
        if let previousPosition, children[parent]?.firstIndex(of: id) == previousPosition {
            return
        }
        if let modal = views[id] as? PamModalHost, modal.superview === host, parent != 0 {
            // Lifted to the root host: a new logical place never re-presents it.
            syncLiftedModal(modal, parentId: parent)
            return
        }
        if let view = views[id], previousParent == parent,
           let navigation = views[parent] as? PamNavigationHost {
            // A route changing places in its stack (prewarmed or kept alive)
            // is reordered without leaving the window.
            navigation.reorderRoute(view, index: children[parent]?.firstIndex(of: id) ?? index)
            return
        }
        if let view = views[id], let parentView = views[parent],
           view.superview === parentView,
           !(parentView is PamNavigationHost), !(parentView is PamTabHost),
           !(parentView is PamModalHost), virtualListAncestor(of: parent) == nil {
            // UIKit can reorder existing siblings without detaching their
            // descendants or resigning the editor's first responder.
            parentView.pamInsertManagedSubview(view, at: children[parent]?.firstIndex(of: id) ?? index)
            return
        }
        views[id]?.removeFromSuperview()
        if let view = views[id] {
            attach(view, parentId: parent, index: index)
        } else if virtualListAncestor(of: parent) == nil {
            materializeSubtree(id)
        }
    }

    private func virtualListAncestor(of id: Int64) -> Int64? {
        var current = id
        var visited = Set<Int64>()
        while current != 0, visited.insert(current).inserted {
            guard let state = nodes[current] else { return nil }
            if state.kind == .list || state.kind == .sectionList || state.kind == .virtualList {
                return current
            }
            current = state.parent
        }
        return nil
    }

    private func materialize(_ state: NodeState) {
        guard views[state.id] == nil else { return }
        let spec = NodeSpec(
            id: state.id,
            parent: state.parent,
            index: state.index,
            kind: state.kind,
            properties: state.properties
        )
        let view = dequeueRecycledView(for: state) ?? createView(for: spec)
        #if os(tvOS)
        PamTVCanvas.sharpen(view)
        #endif
        views[state.id] = view
        view.tag = Int(clamping: state.id)
        attach(view, parentId: state.parent, index: state.index)
        for (key, value) in state.properties {
            applyProperty(view: view, nodeId: state.id, key: key, value: value)
        }
        refreshTVFocus(view: view, nodeId: state.id)
        for key in PamRenderer.motionPropertyOrder {
            if let value = state.properties[key] {
                applyMotionProperty(view: view, nodeId: state.id, key: key, value: value)
            }
        }
        applyInputSelection(view: view, nodeId: state.id)
        installEvents(for: state.id)
        applyLayout(state.id)
    }

    private func materializeSubtree(_ id: Int64) {
        guard let state = nodes[id] else { return }
        materialize(state)
        if state.kind == .list || state.kind == .sectionList || state.kind == .virtualList {
            syncVirtualList(id)
            return
        }
        for childId in children[id] ?? [] {
            materializeSubtree(childId)
        }
    }

    private func dematerializeSubtree(_ id: Int64) {
        for childId in children[id] ?? [] {
            dematerializeSubtree(childId)
        }
        guard let state = nodes[id], let view = views[id] else { return }
        eventBridges[id]?.forEach { _, bridge in bridge.detach() }
        eventBridges[id] = nil
        interactionBridges.removeValue(forKey: id)?.detach()
        animationDelegates[id] = nil
        workletAnimators.removeValue(forKey: id)?.stop()
        motion.dematerialize(id)
        localModalActions[id] = nil
        keyboardInsetObservers.removeValue(forKey: id)?.reset()
        layoutEvents.forget(id)
        cancelImageLoad(for: state)
        state.childrenNeedRethrow = nil
        nativeViews.release(view: view)
        view.removeFromSuperview()
        recycle(view, state: state)
        views[id] = nil
        imageLoadContexts = imageLoadContexts.filter { _, context in
            context.nodeId != id
        }
    }

    private func syncVirtualLists(forceMinimal: Bool = false) {
        virtualListIds.forEach { syncVirtualList($0, forceMinimal: forceMinimal) }
    }

    private func requestVirtualListScroll(_ list: PamVirtualListView, nodeId: Int64) {
        // An explicit scroll request supersedes a pending `initialScrollIndex`.
        list.pamInitialScrollIndexApplied = true
        DispatchQueue.main.async { [weak self, weak list] in
            guard let self, let list, let state = self.nodes[nodeId] else { return }
            // The user's drag or fling wins over requests they did not ask for.
            guard list.pamAcceptsProgrammaticScroll(userActionAt: self.lastUserActionAt) else { return }
            let targetTestId = state.properties[PamConstants.scrollTargetTestId]?.textOrNil() ?? ""
            let targetAlignment = Int(
                state.properties[PamConstants.scrollTargetAlignment]?.integerOrNil() ?? 1
            )
            let targetOffset: CGFloat
            if !targetTestId.isEmpty {
                guard let targetId = self.descendantWithTestId(nodeId, testId: targetTestId),
                      let targetFrame = self.frames[targetId],
                      let listFrame = self.frames[nodeId] else { return }
                let targetStart = list.horizontal
                    ? CGFloat(targetFrame.x - listFrame.x)
                    : CGFloat(targetFrame.y - listFrame.y)
                let targetExtent = list.horizontal
                    ? CGFloat(targetFrame.width)
                    : CGFloat(targetFrame.height)
                // The real native viewport (host insets may shrink the list).
                let viewportExtent = list.horizontal
                    ? list.bounds.width - list.adjustedContentInset.left - list.adjustedContentInset.right
                    : list.bounds.height - list.adjustedContentInset.top - list.adjustedContentInset.bottom
                let available = max(0, viewportExtent - targetExtent)
                let adjustment: CGFloat
                switch targetAlignment {
                case 2: adjustment = available / 2
                case 3: adjustment = available
                default: adjustment = 0
                }
                targetOffset = max(0, targetStart - adjustment)
            } else {
                targetOffset = CGFloat(
                    state.properties[PamConstants.scrollTargetOffset]?.decimalOrNil() ?? -1
                )
            }
            if targetOffset >= 0 {
                list.scrollToLogicalOffset(
                    targetOffset,
                    animated: state.properties[PamConstants.scrollAnimated]?.boolOrNil() ?? false
                )
            }
        }
    }

    private func descendantWithTestId(_ rootId: Int64, testId: String) -> Int64? {
        var pending = children[rootId] ?? []
        while !pending.isEmpty {
            let id = pending.removeFirst()
            guard let state = nodes[id] else { continue }
            if state.properties[PamConstants.testId]?.textOrNil() == testId {
                return id
            }
            pending.append(contentsOf: children[id] ?? [])
        }
        return nil
    }

    /// Points the list's string rows at the node's current `Items` or
    /// `SectionItems`, row extent and text color (nil without either), then
    /// lays them out.
    private func applyStringRows(_ list: PamVirtualListView, nodeId: Int64) {
        let properties = nodes[nodeId]?.properties ?? [:]
        let source: PamStringRows.Source?
        if case let .strings(items)? = properties[PamConstants.items] {
            source = .items(items)
        } else if case let .sections(sections)? = properties[PamConstants.sectionItems] {
            source = .sections(sections)
        } else {
            source = nil
        }
        guard let source else {
            if let rows = list.pamStringRows {
                rows.removeAll()
                list.pamStringRows = nil
                syncStringRowsOutsideCommit(nodeId)
            }
            return
        }
        let rows: PamStringRows
        if let current = list.pamStringRows {
            current.replace(source)
            rows = current
        } else {
            rows = PamStringRows(source)
            list.pamStringRows = rows
        }
        rows.rowExtent = PamStringRows.rowExtent(properties[PamConstants.listRowHeight]?.decimalOrNil())
        rows.textColor = properties[PamConstants.textColor]?.integerOrNil().map { UIColor(argb: $0) } ?? .label
        syncStringRowsOutsideCommit(nodeId)
    }

    /// A commit syncs its changed lists once, after all their properties.
    private func syncStringRowsOutsideCommit(_ nodeId: Int64) {
        if !committing { syncVirtualList(nodeId) }
    }

    /// String rows: the content is `count * rowExtent` long, and the rows in
    /// the viewport plus the prefetch window (at least half a viewport on
    /// each side, like Android's ahead space) have a label.
    private func syncStringRows(_ list: PamVirtualListView, rows: PamStringRows, horizontal: Bool, forceMinimal: Bool) {
        let padding = list.pamContentPadding
        let cross = horizontal
            ? max(0, list.bounds.height - padding.top - padding.bottom)
            : max(0, list.bounds.width - padding.left - padding.right)
        let minimum = horizontal
            ? max(0, list.bounds.width - padding.left - padding.right)
            : max(0, list.bounds.height - padding.top - padding.bottom)
        let viewport = horizontal ? list.bounds.width : list.bounds.height
        let overscan = forceMinimal ? 0 : max(CGFloat(list.pamPrefetchItems) * rows.rowExtent, viewport / 2)
        let layout = { rows.layout(in: list, horizontal: horizontal, crossExtent: cross, minimumLength: minimum, overscan: overscan) }
        layout()
        // `initialScrollIndex` lands once, on the first sync with rows.
        if !list.pamInitialScrollIndexApplied, rows.count > 0 {
            list.pamInitialScrollIndexApplied = true
            if list.pamInitialScrollIndex > 0 {
                list.scrollToLogicalOffset(CGFloat(min(list.pamInitialScrollIndex, rows.count - 1)) * rows.rowExtent)
                layout()
            }
        }
    }

    private func syncVirtualList(_ id: Int64, forceMinimal: Bool = false) {
        guard let list = views[id] as? PamVirtualListView,
              let listFrame = frames[id],
              list.bounds.width > 0,
              list.bounds.height > 0 else { return }
        let horizontal = listIsHorizontal(nodes[id])
        if list.horizontal != horizontal {
            configureScrollView(list, horizontal: horizontal)
        }
        list.pamPrefetchItems = Int(nodes[id]?.properties[PamConstants.listPrefetch]?.integerOrNil() ?? 0)
        list.pamRemoveClippedSubviews =
            nodes[id]?.properties[PamConstants.listRemoveClippedSubviews]?.boolOrNil() ?? true
        let allCellIds = children[id] ?? []
        // Keyed sections: only shared rows and the active section's rows are
        // listed; the others keep their views parked out of the list.
        let activeSection = nodes[id]?.properties[PamConstants.listActiveSection]?.textOrNil() ?? ""
        list.setContentPadding(Self.leafContentInsets(nodes[id]?.properties ?? [:]))
        if let rows = list.pamStringRows, allCellIds.isEmpty {
            syncStringRows(list, rows: rows, horizontal: horizontal, forceMinimal: forceMinimal)
            return
        }
        let sectionOf: (Int64) -> String? = { [nodes = self.nodes] cellId in
            nodes[cellId]?.properties[PamConstants.listSection]?.textOrNil().flatMap { $0.isEmpty ? nil : $0 }
        }
        let cellIds = PamListSections.visibleCells(allCellIds, active: activeSection, sectionOf: sectionOf)
        if cellIds.count != allCellIds.count {
            let shown = Set(cellIds)
            for cellId in allCellIds where !shown.contains(cellId) {
                guard let view = views[cellId], view.superview != nil else { continue }
                view.removeFromSuperview()
                parkedCells.insert(cellId)
            }
        }
        let previousSection = appliedListSections[id]
        appliedListSections[id] = activeSection
        // Cell slots are the roots' margin boxes (React Native cells): the
        // engine insets each root frame by its margins, and the content size,
        // item starts and visible window follow the slots.
        let localFrames = cellIds.compactMap { cellId -> (Int64, CGRect)? in
            guard let frame = frames[cellId] else { return nil }
            return (
                cellId,
                PamCellMargins(properties: nodes[cellId]?.properties).slot(
                    CGRect(
                        x: CGFloat(frame.x - listFrame.x) - list.pamContentPadding.left,
                        y: CGFloat(frame.y - listFrame.y) - list.pamContentPadding.top,
                        width: CGFloat(max(0, frame.width)),
                        height: CGFloat(max(0, frame.height))
                    )
                )
            )
        }
        // Engine origins include leading padding. Normalize cell frames to
        // the content origin and let UIKit own both scrollable inset edges.
        let padding = list.pamContentPadding
        let contentWidth = localFrames.reduce(max(0, list.bounds.width - padding.left - padding.right)) {
            max($0, $1.1.maxX)
        }
        // `stackFromEnd`: rows that all fit rest against the viewport end
        // through an extra top inset (Android `restRowsAtEnd`); a list that
        // rested anchored and now overflows lands on its end.
        let rowsExtent = localFrames.reduce(CGFloat(0)) { max($0, $1.1.maxY) }
        var anchorGap: CGFloat = 0
        if list.pamStackFromEnd, !horizontal, !list.pamInverted, !localFrames.isEmpty {
            let insets = list.adjustedContentInset
            let available = list.bounds.height - (insets.top - list.pamEndAnchorGap) - insets.bottom
            anchorGap = max(0, (available - rowsExtent).rounded(.down))
        }
        let wasAnchored = list.pamEndAnchorGap > 0
        list.setEndAnchorGap(anchorGap)
        let contentHeight = anchorGap > 0 ? rowsExtent : localFrames.reduce(max(0, list.bounds.height - padding.top - padding.bottom)) {
            max($0, $1.1.maxY)
        }
        let contentSize = CGSize(width: contentWidth, height: contentHeight)
        let contentSizeChanged = list.contentSize != contentSize
        if contentSizeChanged {
            list.contentSize = contentSize
        }
        // Rows that rested against the end and no longer fit land on the
        // end, also when only the viewport shrank (a keyboard opening over a
        // short chat): the content size is the same rows then, and the list
        // stayed at the top of the gap it just lost.
        if wasAnchored, anchorGap == 0, !list.isTracking, !list.isDecelerating {
            list.contentOffset.y = list.primaryMaximumOffset
        }
        if contentSizeChanged {
            list.maintainEndAnchor()
        }
        list.pamItemStarts = localFrames.map { horizontal ? $0.1.minX : $0.1.minY }.sorted()
        let windowed = nodes[id]?.properties[PamConstants.listWindowed]?.pamFlag == true
            && !horizontal && !list.pamInverted
        // Rows inserted, removed or re-measured above the viewport keep the
        // anchor row (a row that was on screen) at its pixel offset, also
        // mid-fling (Android RecyclerView + head-insert/rebind anchors).
        var keyAnchored = false
        // A list opened at its start that the reader never scrolled keeps
        // offset 0, like a React Native FlatList: anchoring a kept row there
        // opened it scrolled past the rows that landed above (#290).
        if !list.pamInverted, list.pamInitialScrollIndexApplied, let anchor = listKeyAnchors[id],
           !(anchor.atEnd && list.pamFollowEndOnResize), !list.pamRestingAtUntouchedStart {
            var positions: [Int64: CGRect] = [:]
            positions.reserveCapacity(localFrames.count)
            for entry in localFrames { positions[entry.0] = entry.1 }
            if let (cell, start) = anchor.anchor(next: cellIds, positions: positions, horizontal: horizontal),
               let frame = positions[cell] {
                keyAnchored = true
                let delta = (horizontal ? frame.minX : frame.minY) - start
                if abs(delta) >= 0.5 {
                    // Does not stop a running fling: it continues from here.
                    if horizontal {
                        let maximum = max(-list.adjustedContentInset.left, list.contentSize.width - list.bounds.width + list.adjustedContentInset.right)
                        list.contentOffset.x = min(maximum, max(-list.adjustedContentInset.left, list.contentOffset.x + delta))
                    } else {
                        let maximum = max(-list.adjustedContentInset.top, list.contentSize.height - list.bounds.height + list.adjustedContentInset.bottom)
                        list.contentOffset.y = min(maximum, max(-list.adjustedContentInset.top, list.contentOffset.y + delta))
                    }
                }
            }
        }
        // Placeholder runs that split into rows keep their row index. A
        // single row is kept by its key above; if it left, its old index
        // names another row now (rows joined above it), so it is not used.
        if windowed, !keyAnchored, let anchor = listRowAnchors[id], anchor.cell == 0,
           let top = rowTop(anchor.row, frames: localFrames) {
            // Android `restoreRowAnchor`: keep the top row where it was.
            let delta = top - anchor.top
            if abs(delta) >= 0.5 {
                let maximum = max(-list.adjustedContentInset.top, list.contentSize.height - list.bounds.height + list.adjustedContentInset.bottom)
                list.contentOffset.y = min(maximum, max(-list.adjustedContentInset.top, list.contentOffset.y + delta))
            }
        }
        // `initialScrollIndex`: the first sync that knows the item starts
        // lands on the index (Android `applyInitialPosition`); a scroll
        // request applied earlier in the same commit already marked it.
        // Windowed lists count rows (a placeholder run holds several).
        if !list.pamInitialScrollIndexApplied, !list.pamItemStarts.isEmpty {
            list.pamInitialScrollIndexApplied = true
            if list.pamInitialScrollIndex > 0 {
                if windowed, let top = rowTop(list.pamInitialScrollIndex, frames: localFrames) {
                    list.scrollToLogicalOffset(top)
                } else {
                    let index = min(list.pamInitialScrollIndex, list.pamItemStarts.count - 1)
                    list.scrollToLogicalOffset(list.pamItemStarts[index])
                }
            }
        }
        if windowed {
            let edge = list.contentOffset.y + list.adjustedContentInset.top
            // A list at its top stays at its top (nothing to anchor).
            if edge > 0.5, let entry = localFrames.first(where: { $0.1.minY <= edge && $0.1.maxY > edge }) {
                let row = rowAt(entry, edge: edge)
                let cell = rowSpan(entry.0).rows == 1 ? entry.0 : 0
                listRowAnchors[id] = rowTop(row, frames: [entry]).map { (cell: cell, row: row, top: $0) }
            } else {
                listRowAnchors[id] = nil
            }
        } else {
            listRowAnchors[id] = nil
        }
        if let previousSection, previousSection != activeSection {
            switchListSection(
                list,
                listId: id,
                from: previousSection,
                to: activeSection,
                rail: PamListSections.railId(allCellIds, sectionOf: sectionOf).flatMap { railId in
                    localFrames.first { $0.0 == railId }?.1
                }
            )
        }
        var visible = PamVirtualWindow.visibleIds(
            frames: localFrames,
            viewport: CGRect(origin: list.contentOffset, size: list.bounds.size),
            horizontal: horizontal,
            overscan: forceMinimal ? 0 : list.adaptiveOverscan,
            velocity: list.scrollVelocity
        )
        // A pinned sticky header stays mounted while the rows under it scroll.
        if !horizontal {
            let top = list.contentOffset.y + list.adjustedContentInset.top
            if let pinned = localFrames.last(where: { entry in
                entry.1.minY <= top && nodes[entry.0]?.properties[PamConstants.stickyHeader]?.pamFlag == true
            }) {
                visible.insert(pinned.0)
            }
        }
        if nodes[id]?.properties[PamConstants.listWindowed]?.pamFlag == true {
            requestListWindow(id, list: list, frames: localFrames, window: visible, horizontal: horizontal)
        }
        listKeyAnchors[id] = list.pamInverted ? nil : PamListKeyAnchor.capture(
            cellIds: cellIds,
            frames: localFrames,
            viewport: CGRect(origin: list.contentOffset, size: list.bounds.size),
            horizontal: horizontal,
            // A list opened at its end (`initialScrollIndex`) follows it even
            // while its rows still fit (maintainEndAnchor): the end wins.
            atEnd: (horizontal ? list.contentOffset.x : list.contentOffset.y) >= list.primaryMaximumOffset - 1
                && (list.primaryMaximumOffset > 0 || list.pamInitialScrollIndex > 0),
            previous: listKeyAnchors[id]
        )
        #if DEBUG
        if PamListTrace.enabled {
            let trace = listTraces[id] ?? PamListTrace()
            listTraces[id] = trace
            trace.record(listId: id, list: list, frames: localFrames, horizontal: horizontal, rowCount: listRowCount(cellIds))
        }
        #endif
        // A list nobody sees yet (a screen mounted ahead, hidden under the
        // visible one) creates its cells a few per frame within a budget.
        let deferMounts = !list.pamIsShown
        let budgetStart = CACurrentMediaTime()
        var deferred = false
        for cellId in cellIds {
            if visible.contains(cellId) {
                if deferMounts, views[cellId] == nil,
                   CACurrentMediaTime() - budgetStart > PamRenderer.hiddenCellMountBudget {
                    deferred = true
                    continue
                }
                if parkedCells.remove(cellId) != nil, let view = views[cellId] {
                    attach(view, parentId: id, index: nodes[cellId]?.index ?? 0)
                }
                materializeSubtree(cellId)
            } else if views[cellId] != nil {
                parkedCells.remove(cellId)
                dematerializeSubtree(cellId)
            }
        }
        if deferred, deferredVirtualListSyncs.insert(id).inserted {
            DispatchQueue.main.asyncAfter(deadline: .now() + 1.0 / 60.0) { [weak self] in
                guard let self else { return }
                self.deferredVirtualListSyncs.remove(id)
                self.syncVirtualList(id)
            }
        }
        // Mounted cells of an inverted list are mirrored back; a list that
        // stopped being inverted restores them once.
        if list.pamInverted || invertedListsWithMirroredCells.contains(id) {
            syncInvertedCells(list, cellIds: cellIds)
            if list.pamInverted {
                invertedListsWithMirroredCells.insert(id)
            } else {
                invertedListsWithMirroredCells.remove(id)
            }
        }
    }

    /// First row and row count of a windowed list's cell (a placeholder run
    /// stands for `ListPlaceholderRows` rows of equal height).
    private func rowSpan(_ cellId: Int64) -> (start: Int, rows: Int) {
        let start = nodes[cellId]?.index ?? 0
        let rows = max(1, Int(nodes[cellId]?.properties[PamConstants.listPlaceholderRows]?.pamInteger ?? 1))
        return (start, rows)
    }

    /// Row index at vertical content offset `edge` inside `entry`.
    private func rowAt(_ entry: (Int64, CGRect), edge: CGFloat) -> Int {
        let (start, rows) = rowSpan(entry.0)
        guard rows > 1, entry.1.height > 0 else { return start }
        let into = edge - entry.1.minY
        return start + min(rows - 1, max(0, Int(into / (entry.1.height / CGFloat(rows)))))
    }

    /// Content offset of the top of row `row`, if a cell holds it.
    private func rowTop(_ row: Int, frames localFrames: [(Int64, CGRect)]) -> CGFloat? {
        for entry in localFrames {
            let (start, rows) = rowSpan(entry.0)
            guard row >= start, row < start + rows else { continue }
            return entry.1.minY + CGFloat(row - start) * entry.1.height / CGFloat(rows)
        }
        return nil
    }

    /// Logical rows of a windowed list (a placeholder run counts its rows).
    private func listRowCount(_ cellIds: [Int64]) -> Int {
        cellIds.reduce(0) { $0 + rowSpan($1).rows }
    }

    /// Rows a released fling sweeps up to the screen it lands on (the
    /// leading edge of that screen), as `(first, last)` with the rows on
    /// screen; nil when no fling runs (Android `flingPathRows`).
    private func flingPathRows(
        _ list: PamVirtualListView,
        frames localFrames: [(Int64, CGRect)],
        horizontal: Bool,
        firstRow: Int,
        lastRow: Int
    ) -> (first: Int, last: Int)? {
        guard !horizontal, !list.pamInverted, list.isDecelerating, let target = list.pamFlingTarget else { return nil }
        let forward = target.y > list.contentOffset.y
        let edge = forward ? target.y + list.bounds.height - 1 : target.y
        guard let entry = localFrames.first(where: { $0.1.minY <= edge && $0.1.maxY > edge }) else { return nil }
        let landing = rowAt(entry, edge: edge)
        return forward ? (firstRow, max(lastRow, landing)) : (min(firstRow, landing), lastRow)
    }

    /// A windowed list (long VirtualizedList) ships rows outside PHP's window
    /// as placeholders. When one enters the overscanned window, report the
    /// rows on screen so PHP materializes ahead of the scroll (Android:
    /// `PamRenderer.requestListWindow`). One request per range, re-sent after
    /// 250 ms when no commit answered it.
    private func requestListWindow(
        _ listId: Int64,
        list: PamVirtualListView,
        frames localFrames: [(Int64, CGRect)],
        window: Set<Int64>,
        horizontal: Bool
    ) {
        let viewport = CGRect(origin: list.contentOffset, size: list.bounds.size)
        let isPlaceholder: (Int64) -> Bool = { [nodes = self.nodes] in
            nodes[$0]?.properties[PamConstants.listPlaceholder] != nil
        }
        var placeholderNear = window.contains(where: isPlaceholder)
        if !placeholderNear, let target = list.pamFlingTarget, list.isDecelerating {
            // Rows a released fling sweeps toward its landing screen.
            let landing = CGRect(origin: target, size: list.bounds.size)
            let span = viewport.union(landing)
            placeholderNear = localFrames.contains { $0.1.intersects(span) && isPlaceholder($0.0) }
        }
        guard placeholderNear else { return }
        let onScreen = localFrames
            .filter { $0.1.intersects(viewport) }
            .sorted { horizontal ? $0.1.minX < $1.1.minX : $0.1.minY < $1.1.minY }
        guard let first = onScreen.first, let last = onScreen.last else { return }
        // Row indexes ("@first,last"): a placeholder run (ListPlaceholderRows)
        // stands for several rows of equal height and has no node per row.
        func row(_ entry: (Int64, CGRect), at edge: CGFloat) -> Int {
            let start = nodes[entry.0]?.index ?? 0
            let rows = max(1, Int(nodes[entry.0]?.properties[PamConstants.listPlaceholderRows]?.pamInteger ?? 1))
            let extent = horizontal ? entry.1.width : entry.1.height
            guard rows > 1, extent > 0 else { return start }
            let into = edge - (horizontal ? entry.1.minX : entry.1.minY)
            return start + min(rows - 1, max(0, Int(into / (extent / CGFloat(rows)))))
        }
        let firstRow = row(first, at: horizontal ? viewport.minX : viewport.minY)
        let lastRow = row(last, at: (horizontal ? viewport.maxX : viewport.maxY) - 1)
        // With the row count it saw: a report made before rows joined (an
        // older page) is recognized by PHP and ignored instead of moving the
        // window onto other rows. A released fling also names the rows it
        // sweeps and the screen it lands on (UIScrollView's projected target),
        // built in one frame instead of one per screen crossed.
        let rows = listRowCount(localFrames.map(\.0))
        var request = "@\(firstRow),\(lastRow),\(rows)"
        if let path = flingPathRows(list, frames: localFrames, horizontal: horizontal, firstRow: firstRow, lastRow: lastRow) {
            request += ",\(path.first),\(path.last)"
        }
        let now = CACurrentMediaTime()
        if let previous = listWindowRequests[listId], previous.request == request, now - previous.at < 0.25 {
            return
        }
        listWindowRequests[listId] = (request, now)
        #if DEBUG
        if PamListTrace.enabled {
            NSLog("PamListWindow list=%lld request=%@ offset=%.1f", listId, request, list.contentOffset.y)
        }
        #endif
        dispatchEvent(listId, EventKind.listWindow.rawValue, Data(request.utf8))
    }

    /// Saves the switched-away section's offset and restores the switched-in
    /// one's while the tab rail is pinned (React Native tabs over one list).
    private func switchListSection(
        _ list: PamVirtualListView,
        listId: Int64,
        from: String,
        to: String,
        rail: CGRect?
    ) {
        let horizontal = list.horizontal
        let inset = horizontal ? list.adjustedContentInset.left : list.adjustedContentInset.top
        let current = horizontal ? list.contentOffset.x : list.contentOffset.y
        var offsets = listSectionOffsets[listId] ?? [:]
        let change = PamListSections.switchOffsets(
            current: current,
            rail: rail.map { (horizontal ? $0.minX : $0.minY) - inset },
            saved: offsets[to],
            minimum: -inset,
            maximum: list.primaryMaximumOffset
        )
        offsets[from] = change.saved
        listSectionOffsets[listId] = offsets
        guard let target = change.target, abs(target - current) > 0.5 else { return }
        list.setContentOffset(
            horizontal
                ? CGPoint(x: target, y: list.contentOffset.y)
                : CGPoint(x: list.contentOffset.x, y: target),
            animated: false
        )
    }

    private func applyLayout(_ id: Int64, forceDescendants: Bool = false) {
        guard let frame = frames[id], let state = nodes[id], let view = views[id] else {
            return
        }

        let effectiveParent = (state.parent == 0 ? rootId : state.parent)
        let parentFrame = frames[effectiveParent] ?? Frame(
            x: 0,
            y: 0,
            width: Float(host.bounds.width),
            height: Float(host.bounds.height),
        )

        // React Native mounts Yoga's pixel-grid rounding of every frame.
        let gridScale = Double(PamTextEnvironment.displayScale)
        let textRounding = PamPixelGrid.roundsAsText(state.kind)
        let horizontalSpan = PamPixelGrid.span(
            start: Double(frame.x), extent: Double(frame.width),
            parentStart: Double(parentFrame.x), scale: gridScale, text: textRounding
        )
        let verticalSpan = PamPixelGrid.span(
            start: Double(frame.y), extent: Double(frame.height),
            parentStart: Double(parentFrame.y), scale: gridScale, text: textRounding
        )
        var left = horizontalSpan.offset
        var top = verticalSpan.offset
        if let parentScroll = views[effectiveParent] as? PamContentScrollView {
            left -= parentScroll.pamContentPadding.left
            top -= parentScroll.pamContentPadding.top
        }
        var width = horizontalSpan.extent
        var height = verticalSpan.extent

        if !engineManagedSafeArea,
           let parentState = nodes[effectiveParent],
           parentState.kind == .safeAreaView,
           Int(parentState.properties[PamConstants.safeAreaMode]?.integer() ?? 1) == 1,
           let parentView = views[effectiveParent] {
            let insets = parentView.safeAreaInsets

            if parentState.properties[PamConstants.safeAreaLeft]?.flag() ?? true {
                left += insets.left
                width -= insets.left
            }
            if parentState.properties[PamConstants.safeAreaRight]?.flag() ?? true {
                width -= insets.right
            }
            if parentState.properties[PamConstants.safeAreaTop]?.flag() ?? true {
                top += insets.top
                height -= insets.top
            }
            if parentState.properties[PamConstants.safeAreaBottom]?.flag() ?? true {
                height -= insets.bottom
            }
        }

        if let parentState = nodes[effectiveParent],
           let parentView = views[effectiveParent] {
            let horizontal = parentState.kind == .row
            let vertical = parentState.kind == .column
                || parentState.kind == .safeAreaView
                || parentState.kind == .keyboardAvoidingView
            if horizontal || vertical {
                // The parent's own extent on the pixel grid (what it mounted
                // with when nothing reduced it).
                let engineExtent = pixelGridExtent(effectiveParent, horizontal: horizontal)
                    ?? (horizontal ? CGFloat(parentFrame.width) : CGFloat(parentFrame.height))
                let renderedExtent = horizontal
                    ? parentView.bounds.width
                    : parentView.bounds.height
                let viewportReduction = engineExtent - renderedExtent
                let siblings = (children[parentState.id] ?? [])
                    .compactMap { nodes[$0] }
                    .sorted { $0.index < $1.index }
                let totalGrow = siblings.reduce(CGFloat.zero) { result, sibling in
                    result + max(
                        0,
                        CGFloat(
                            sibling.properties[PamConstants.flexGrow]?.decimal() ?? 0
                        ),
                    )
                }
                if renderedExtent > 0, viewportReduction > 0, totalGrow > 0 {
                    var growBefore = CGFloat.zero
                    for sibling in siblings {
                        if sibling.id == state.id {
                            break
                        }
                        growBefore += max(
                            0,
                            CGFloat(
                                sibling.properties[PamConstants.flexGrow]?.decimal() ?? 0
                            ),
                        )
                    }
                    let ownGrow = max(
                        0,
                        CGFloat(state.properties[PamConstants.flexGrow]?.decimal() ?? 0),
                    )
                    let reductionBefore = (
                        viewportReduction * growBefore / totalGrow
                    ).rounded()
                    let reductionThrough = (
                        viewportReduction * (growBefore + ownGrow) / totalGrow
                    ).rounded()
                    let ownReduction = max(0, reductionThrough - reductionBefore)
                    if horizontal {
                        left -= reductionBefore
                        width -= ownReduction
                    } else {
                        top -= reductionBefore
                        height -= ownReduction
                    }
                }
            }
        }

        if !engineManagedSafeArea,
           state.kind == .safeAreaView,
           Int(state.properties[PamConstants.safeAreaMode]?.integer() ?? 1) == 2 {
            let insets = view.safeAreaInsets

            if state.properties[PamConstants.safeAreaLeft]?.flag() ?? true {
                left += insets.left
                width -= insets.left
            }
            if state.properties[PamConstants.safeAreaRight]?.flag() ?? true {
                width -= insets.right
            }
            if state.properties[PamConstants.safeAreaTop]?.flag() ?? true {
                top += insets.top
                height -= insets.top
            }
            if state.properties[PamConstants.safeAreaBottom]?.flag() ?? true {
                height -= insets.bottom
            }
        }

        if view is PamModalHost, state.parent != 0, view.superview === host {
            // Lifted modal: absolute engine frame in the root host.
            let origin = frames[rootId]
            left = CGFloat(frame.x - (origin?.x ?? 0))
            top = CGFloat(frame.y - (origin?.y ?? 0))
        }
        if let sheet = views[effectiveParent] as? PamModalHost, sheet.usesDynamicSheetSizing {
            // Dynamic sizing: the engine fitted the content (bottom safe-area
            // inset included); the sheet's detent follows that height.
            sheet.setDynamicSheetContentHeight(CGFloat(max(0, frame.height)))
        }
        let sheetViewport = (views[effectiveParent] as? PamModalHost)?.sheetContentBounds
        let nextFrame = sheetViewport ?? CGRect(
            x: left,
            y: top,
            width: max(0, width),
            height: max(0, height),
        )
        // `frame` is undefined while a transform (drag, animation program,
        // transition, a pager's 3D cube face) is applied; position through
        // bounds/center instead. The layer's 3D transform counts: a cube face
        // laid out through `frame` mid-turn kept a shifted position once it
        // faced the viewer again.
        #if DEBUG
        if PamFrameTrace.enabled {
            PamFrameTrace.log(
                id: id, kind: state.kind, parent: effectiveParent,
                engine: (frame.x, frame.y, frame.width, frame.height),
                mounted: nextFrame, scale: CGFloat(gridScale)
            )
        }
        #endif
        let previousWidth = view.bounds.width
        let layoutChanged: Bool
        if CATransform3DIsIdentity(view.layer.transform) {
            layoutChanged = view.frame != nextFrame
            view.frame = nextFrame
        } else {
            let center = CGPoint(x: nextFrame.midX, y: nextFrame.midY)
            layoutChanged = view.bounds.size != nextFrame.size || view.center != center
            view.bounds.size = nextFrame.size
            view.center = center
        }
        if view.bounds.width != previousWidth { view.pamTimeBinding?.widthDidChange() }
        if layoutChanged,
           let source = state.properties[PamConstants.source]?.textOrNil(),
           PamPhotoAssetURI.identifier(source) != nil,
           let imageView = imageView(for: view) {
            let scale = UIScreen.main.scale
            let requiredWidth = min(4_096, nextFrame.width * scale)
            let requiredHeight = min(4_096, nextFrame.height * scale)
            if requiredWidth > state.photoTargetPixels.width * 1.5
                || requiredHeight > state.photoTargetPixels.height * 1.5 {
                loadPhotoAsset(source, into: imageView, nodeId: id)
            }
        }
        if layoutChanged || forceDescendants {
            children[state.id]?.forEach { applyLayout($0, forceDescendants: forceDescendants) }
        }
        applyBorder(view: view, nodeId: id)
        applyBoxShadow(view: view, nodeId: id)
        applyTextAlignment(view: view, nodeId: id)
        if layoutChanged, let label = view as? UILabel, !(label is PamTextView),
           state.properties[PamConstants.onTextLayout] != nil {
            motion.scheduleTextLayout(nodeId: id, label: label)
        }
        if layoutChanged, hasSizeDependentTransform(state) {
            applyTransform(view: view, nodeId: id)
        }
        PamViewEffects.of(view, create: false)?.syncSiblingShadow()
        applyStickyHeader(view: view, state: state, frame: nextFrame)
        if let parentState = nodes[effectiveParent], parentState.kind == .scroll {
            updateScrollContentSize(effectiveParent)
        }
        if state.properties[PamConstants.onLayout] != nil {
            layoutEvents.queue(id)
        }
    }

    /// A node's extent as `applyLayout` mounts it on the pixel grid (before
    /// safe-area or viewport reductions); nil without an engine frame.
    private func pixelGridExtent(_ id: Int64, horizontal: Bool) -> CGFloat? {
        guard let frame = frames[id], let state = nodes[id] else { return nil }
        let parentId = state.parent == 0 ? rootId : state.parent
        let parentFrame = parentId == id ? nil : frames[parentId]
        let span = PamPixelGrid.span(
            start: Double(horizontal ? frame.x : frame.y),
            extent: Double(horizontal ? frame.width : frame.height),
            parentStart: Double(horizontal ? (parentFrame?.x ?? 0) : (parentFrame?.y ?? 0)),
            scale: Double(PamTextEnvironment.displayScale),
            text: PamPixelGrid.roundsAsText(state.kind)
        )
        return span.extent
    }

    /// React Native onLayout frame: relative to the parent, in points.
    private func relativeLayoutFrame(_ id: Int64) -> CGRect? {
        guard let frame = frames[id], let state = nodes[id] else { return nil }
        let parent = state.parent == 0 ? nil : frames[state.parent]
        return CGRect(
            x: CGFloat(frame.x - (parent?.x ?? 0)),
            y: CGFloat(frame.y - (parent?.y ?? 0)),
            width: CGFloat(frame.width),
            height: CGFloat(frame.height)
        )
    }

    /// ScrollView content extent: the union of its children's frames.
    private func updateScrollContentSize(_ scrollId: Int64) {
        guard let scroll = views[scrollId] as? UIScrollView,
              !(scroll is PamVirtualListView),
              let scrollFrame = frames[scrollId] else { return }
        let padding = Self.leafContentInsets(nodes[scrollId]?.properties ?? [:])
        (scroll as? PamContentScrollView)?.setContentPadding(padding)
        var width: CGFloat = 0
        var height: CGFloat = 0
        for childId in children[scrollId] ?? [] {
            guard let frame = frames[childId] else { continue }
            width = max(width, CGFloat(frame.x - scrollFrame.x + frame.width))
            height = max(height, CGFloat(frame.y - scrollFrame.y + frame.height))
        }
        let size = CGSize(width: max(0, width - padding.left), height: max(0, height - padding.top))
        if scroll.contentSize != size {
            scroll.contentSize = size
        }
    }

    private func applyStickyHeader(view: UIView, state: NodeState, frame: CGRect) {
        let parentView = views[state.parent]
        let registry = (parentView as? PamAnchoredScrollView)?.pamSticky
            ?? (parentView as? PamVirtualListView)?.pamSticky
        guard let registry, let scroll = parentView as? UIScrollView else { return }
        let sticky = state.properties[PamConstants.stickyHeader]?.pamFlag ?? false
        guard sticky || registry.contains(view) else { return }
        registry.set(
            view,
            frame: sticky ? frame : nil,
            margins: PamCellMargins(properties: state.properties)
        )
        registry.update(offset: scroll.contentOffset.y + scroll.adjustedContentInset.top, host: scroll)
    }

    // MARK: View recycling (virtual list cells)

    private static let recyclableKinds: Set<NodeKind> = [.view, .column, .row, .text, .image, .pressable, .spacer]

    private func recycleKey(_ state: NodeState) -> String? {
        guard Self.recyclableKinds.contains(state.kind) else { return nil }
        let keys = state.properties.keys.sorted().map(String.init).joined(separator: ",")
        return "\(state.kind.rawValue)|\(keys)"
    }

    /// Keeps a scrolled-out cell view for a later cell of the same shape
    /// (node kind + authored property set, so every property is re-applied).
    private func recycle(_ view: UIView, state: NodeState) {
        guard virtualListAncestor(of: state.parent) != nil,
              viewPoolCount < 256,
              let key = recycleKey(state),
              (viewPool[key]?.count ?? 0) < 32 else { return }
        PamViewEffects.reset(view)
        view.layer.removeAllAnimations()
        view.transform = .identity
        view.alpha = 1
        view.isHidden = false
        (view as? PamPointerEventsHost)?.pamPointerEvents = PamPointerEvents.auto
        if let image = view as? PamImageView {
            image.pamFilter = PamImageFilter()
            image.pamTintColor = nil
            image.image = nil
        }
        if let text = view as? PamTextView {
            text.pamContent = nil
            text.onSpanPress = nil
            text.onTextLayout = nil
            text.text = nil
        }
        if let button = view as? PamPressButton {
            button.isHighlighted = false
            button.pamPressRetention = PamPressButton.defaultPressRetention
            button.removeTarget(nil, action: nil, for: .allEvents)
            // Local modal triggers are UIActions keyed by the old node.
            button.enumerateEventHandlers { action, _, event, _ in
                if let action { button.removeAction(action, for: event) }
            }
        }
        viewPool[key, default: []].append(view)
        viewPoolCount += 1
    }

    private func dequeueRecycledView(for state: NodeState) -> UIView? {
        guard virtualListAncestor(of: state.parent) != nil,
              let key = recycleKey(state),
              let view = viewPool[key]?.popLast() else { return nil }
        viewPoolCount -= 1
        return view
    }

    private func hasSizeDependentTransform(_ state: NodeState) -> Bool {
        state.properties[PamConstants.translationXPercent] != nil
            || state.properties[PamConstants.translationYPercent] != nil
            || state.properties[PamConstants.transformOriginX] != nil
            || state.properties[PamConstants.transformOriginY] != nil
    }

    /// translate (points and % of the own box), scale and rotation around
    /// `transform-origin`.
    private func applyTransform(view: UIView, nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        if (view as? PamPressButton)?.isHighlighted == true { return }
        let properties = state.properties
        var spec = PamTransformSpec()
        spec.translateX = CGFloat(properties[PamConstants.translationX]?.pamNumber ?? 0)
        spec.translateY = CGFloat(properties[PamConstants.translationY]?.pamNumber ?? 0)
        spec.translateXPercent = CGFloat(properties[PamConstants.translationXPercent]?.pamNumber ?? 0)
        spec.translateYPercent = CGFloat(properties[PamConstants.translationYPercent]?.pamNumber ?? 0)
        spec.scaleX = CGFloat(properties[PamConstants.scaleX]?.pamNumber ?? 1)
        spec.scaleY = CGFloat(properties[PamConstants.scaleY]?.pamNumber ?? 1)
        spec.rotationDegrees = CGFloat(properties[PamConstants.rotation]?.pamNumber ?? 0)
        spec.originXPercent = CGFloat(properties[PamConstants.transformOriginX]?.pamNumber ?? 50)
        spec.originYPercent = CGFloat(properties[PamConstants.transformOriginY]?.pamNumber ?? 50)
        var next = spec.affine(size: view.bounds.size)
            .concatenating(invertedCellTransform(parent: state.parent))
        if let list = view as? PamVirtualListView, list.pamInverted {
            next = next.concatenating(list.pamInvertedTransform)
        }
        if view.transform != next {
            view.transform = next
        }
        PamViewEffects.of(view, create: false)?.syncSiblingShadow()
    }

    /// Ordered insertion (binary search, in place). Re-sorting and copying
    /// the sibling array on every insert made long lists and prepends
    /// quadratic.
    private func addChild(to parent: Int64, child: Int64) {
        dirtyStackingParents.insert(parent)
        // Callers (create, move after removeChild) never pass a child that
        // is already listed under this parent.
        let index = nodes[child]?.index ?? Int.max
        var low = 0
        var high = children[parent]?.count ?? 0
        if let last = children[parent]?.last, (nodes[last]?.index ?? Int.max) <= index {
            low = high
        }
        while low < high {
            let middle = (low + high) / 2
            let sibling = children[parent]![middle]
            if (nodes[sibling]?.index ?? Int.max) <= index {
                low = middle + 1
            } else {
                high = middle
            }
        }
        children[parent, default: []].insert(child, at: low)
    }

    private func removeChild(from parent: Int64, child: Int64) {
        dirtyStackingParents.insert(parent)
        guard var siblings = children[parent] else {
            return
        }
        siblings.removeAll { $0 == child }
        if siblings.isEmpty {
            children.removeValue(forKey: parent)
        } else {
            children[parent] = siblings
        }
    }

    /// UIKit hit testing follows subview order, while Core Animation follows
    /// zPosition. Keep both orders consistent without detaching focused views.
    /// Only structurally/property-dirty parents are visited, once per commit.
    private func flushStackingOrder() {
        let parents = dirtyStackingParents
        dirtyStackingParents.removeAll(keepingCapacity: true)
        for parentId in parents {
            let logical = (children[parentId] ?? []).compactMap { views[$0] }
            let hasStacking = logical.contains { $0.layer.zPosition != 0 }
            guard hasStacking || stackingParents.contains(parentId) else { continue }
            if hasStacking { stackingParents.insert(parentId) }
            else { stackingParents.remove(parentId) }
            let groups = Dictionary(grouping: logical.filter { $0.superview != nil }) {
                ObjectIdentifier($0.superview!)
            }
            for siblings in groups.values {
                guard siblings.count > 1, let container = siblings.first?.superview else { continue }
                let ordered = siblings.enumerated().sorted {
                    let left = $0.element.layer.zPosition
                    let right = $1.element.layer.zPosition
                    return left == right ? $0.offset < $1.offset : left < right
                }.map(\.element)
                let ids = Set(siblings.map(ObjectIdentifier.init))
                let slots = container.subviews.indices.filter {
                    ids.contains(ObjectIdentifier(container.subviews[$0]))
                }
                for (slot, wanted) in zip(slots, ordered) {
                    guard container.subviews[slot] !== wanted,
                          let current = container.subviews.firstIndex(where: { $0 === wanted }) else { continue }
                    container.exchangeSubview(at: slot, withSubviewAt: current)
                }
            }
        }
    }

    /// A lifted modal shows only while its logical parent is on screen: a
    /// covered route or an inactive tab hides its sheet, as when the modal
    /// was mounted inside it.
    private func syncLiftedModal(_ modal: PamModalHost, parentId: Int64) {
        guard let parentView = views[parentId] else { return }
        let covered = parentView.window != nil && PamRouteCoverage.isCovered(parentView)
        modal.alpha = covered ? 0 : 1
        modal.isUserInteractionEnabled = !covered
    }

    private func syncLiftedModals() {
        guard !liftedModals.isEmpty else { return }
        for (id, view) in views {
            guard let modal = view as? PamModalHost, modal.superview === host,
                  let parent = nodes[id]?.parent, parent != 0 else { continue }
            syncLiftedModal(modal, parentId: parent)
        }
    }

    private func attach(_ view: UIView, parentId: Int64, index: Int) {
        if parentId == 0 {
            let list = children[0] ?? []
            let target = min(max(index, 0), list.count)
            if target >= host.subviews.count {
                host.addSubview(view)
            } else {
                host.insertSubview(view, at: target)
            }
            if let band = statusBarBand, host.subviews.last !== band {
                host.bringSubviewToFront(band)
            }
            return
        }

        guard let parent = views[parentId] else {
            host.addSubview(view)
            return
        }

        if let plugin = parent as? NativeChildHost {
            plugin.insert(view, index: index)
            return
        }
        if let navigation = parent as? PamNavigationHost {
            navigation.insert(view, index: index)
            return
        }
        if let tabs = parent as? PamTabHost {
            tabs.insertScene(view, index: index)
            return
        }
        if let modal = parent as? PamModalHost {
            modal.insert(view, index: index)
            return
        }
        if let modal = view as? PamModalHost {
            // A Modal / BottomSheet covers the whole window like Android's
            // dialog window: mounted inside a tab scene or route, siblings
            // drawn later (a tab bar, a floating header) painted over the
            // sheet and hid its bottom. It lives on the root host instead,
            // positioned by its absolute engine frame, and mirrors the
            // coverage of its logical parent (`syncLiftedModals`).
            host.addSubview(view)
            if let band = statusBarBand, host.subviews.last !== band {
                host.bringSubviewToFront(band)
            }
            liftedModals.insert(ObjectIdentifier(modal))
            syncLiftedModal(modal, parentId: parentId)
            return
        }
        // RefreshControl hosts its scrollable child in its content view and
        // binds the UIRefreshControl to it. Inserted as a plain sibling, the
        // child sat under the empty content view: rows got no touches, the
        // list did not scroll and pull-to-refresh never attached.
        if let refresh = parent as? PamRefreshContainer {
            refresh.insert(view, index: index)
            return
        }

        parent.pamInsertManagedSubview(view, at: index)
    }

    private func hostName(for state: NodeState) -> String {
        if let hostName = state.properties[PamConstants.hostName]?.textOrNil() {
            return hostName
        }
        return "com.pam.native.custom"
    }

    /// A modal's keyboard overlap (from its own bottom edge) re-expressed
    /// from the bottom of the host view the engine lays out against.
    static func hostKeyboardInset(modalInset: CGFloat, modal: UIView, host: UIView) -> CGFloat {
        guard modalInset > 0 else { return 0 }
        guard modal.window != nil, modal.window === host.window else { return modalInset }
        let modalBottom = modal.convert(CGPoint(x: 0, y: modal.bounds.maxY), to: host).y
        return max(0, modalInset + host.bounds.maxY - modalBottom)
    }

    private func createView(for spec: NodeSpec) -> UIView {
        if spec.kind == .customView {
            let nativeView = nativeViews.create(name: hostName(for: NodeState(
                id: spec.id,
                parent: spec.parent,
                index: spec.index,
                kind: spec.kind,
                properties: spec.properties,
                mountOrder: 0,
                imageTask: nil,
                imageGeneration: 0,
                imageLoading: false,
                imageProgressLoaded: 0,
                imageProgressTotal: 0,
                imageProgressScheduled: false,
            ))) { [weak self] kind, payload in
                self?.dispatchNativeViewEvent(nodeId: spec.id, kind: kind, payload: payload)
            }
            (nativeView as? NativeChildVisibilityHost)?.onChildVisibilityChanged = { [weak self, weak nativeView] child, visible in
                DispatchQueue.main.async { [weak self, weak nativeView, weak child] in
                    guard let self, let nativeView, let child,
                          self.views[spec.id] === nativeView,
                          let childId = self.children[spec.id]?.first(where: { self.views[$0] === child }),
                          self.nodes[childId]?.parent == spec.id else { return }
                    self.onNativeChildVisibility?(spec.id, childId, visible)
                }
            }
            return nativeView
        }

        switch spec.kind {
        case .safeAreaView:
            let view = PamSafeAreaView()
            view.onSafeAreaInsetsDidChange = { [weak self] in
                guard let self else { return }
                self.applyLayout(spec.id)
                self.children[spec.id]?.forEach { self.applyLayout($0) }
            }
            return view
        case .screen, .keyboardAvoidingView, .inputAccessoryView:
            return PamContainerView()
        case .column, .row, .view:
            let container = PamContainerView()
            container.pamTouchTransparentWhenIdle = true
            return container
        case .pressable, .button:
            #if os(tvOS)
            return PamPressButton(type: .custom)
            #else
            return PamPressButton(type: .system)
            #endif
        case .text:
            return PamTextView()
        case .input:
            // The host class is fixed at creation: `multiline` picks the
            // UITextView-based field (Android reconfigures one EditText).
            if spec.properties[PamConstants.multiline]?.boolOrNil() == true {
                return PamMultilineInputField()
            }
            let field = PamInputField()
            field.borderStyle = .none
            return field
        case .image:
            // Android's ImageView draws inside its bounds; UIKit's aspect
            // fill (resizeMode cover) paints past them over the neighbours.
            let image = PamImageView()
            image.clipsToBounds = true
            return image
        case .imageBackground:
            return PamImageView()
        case .scroll:
            return PamAnchoredScrollView()
        case .list, .sectionList, .virtualList:
            let list = PamVirtualListView()
            list.onViewportChange = { [weak self] in
                self?.syncVirtualList(spec.id)
            }
            return list
        case .spacer:
            let spacer = PamContainerView()
            spacer.pamTouchTransparentWhenIdle = true
            return spacer
        case .activityIndicator:
            return PamVuetifySpinner()
        case .toggle:
            return PamVuetifySwitch()
        case .modal:
            let modal = PamModalHost()
            let id = spec.id
            modal.onSheetViewportChange = { [weak self] in
                guard let self else { return }
                self.children[id]?.forEach { self.applyLayout($0, forceDescendants: true) }
            }
            modal.onSurfaceKeyboardInset = { [weak self, weak modal] inset, duration, curve in
                guard let self, let modal else { return }
                self.onSurfaceKeyboardInset?(
                    id,
                    Self.hostKeyboardInset(modalInset: inset, modal: modal, host: self.host),
                    duration,
                    curve
                )
            }
            return modal
        case .drawerLayout:
            return nativeViews.create(name: "drawer") { [weak self] kind, payload in
                self?.dispatchEvent(spec.id, kind, payload)
            }
        case .statusBar:
            return PamStatusBarNodeView()
        case .navigationHost:
            return PamNavigationHost()
        case .webView:
            return nativeViews.create(name: "webview") { [weak self] kind, payload in
                self?.dispatchEvent(spec.id, kind, payload)
            }
        case .media:
            let media = PamMediaView()
            // Local poster sources (asset://, pam-file://, data:) decode like images.
            media.localImageResolver = { [weak self] source, size in
                self?.localImage(source, targetSize: size)
            }
            media.boundViews = { [weak self] in
                guard let self, !self.mediaBoundIds.isEmpty else { return [] }
                return self.mediaBoundIds.compactMap { self.views[$0] }
            }
            return media
        case .drawingCanvas:
            return PamDrawingCanvas()
        case .tabHost:
            return PamTabHost()
        case .canvas:
            return PamVectorCanvas()
        case .refreshControl:
            return PamRefreshContainer()
        case .customView:
            return UIView()
        }
    }

    /// When the user last pressed, long pressed or submitted (CACurrentMediaTime).
    private var lastUserActionAt: CFTimeInterval = 0

    /// Android `flushFocusedNativeInputs()`: a native-synced input keeps its
    /// keystrokes on the device until blur or submit, but a press (a "Done"
    /// button next to the field, which never takes the keyboard focus) must
    /// observe exactly the text the editor shows, so its pending value is
    /// sent before the press.
    func routeEvent(_ id: Int64, _ kind: Int, _ payload: Data) {
        // A press, submit or blur first delivers any change still coalescing
        // (native or debounced sync), so the handler sees the visible text.
        if kind == EventKind.press.rawValue || kind == EventKind.submit.rawValue || kind == EventKind.blur.rawValue {
            flushPendingNativeInputs()
        }
        if kind == EventKind.press.rawValue || kind == EventKind.longPress.rawValue
            || kind == EventKind.submit.rawValue || kind == EventKind.gestureBegin.rawValue {
            lastUserActionAt = CACurrentMediaTime()
        }
        sinkEvent(id, kind, payload)
    }

    private func flushPendingNativeInputs() {
        // A callback may detach a field or edit another one. A snapshot keeps
        // iteration stable; each bridge clears its entry before dispatching.
        let pending = Array(pendingNativeInputs.values)
        for bridge in pending {
            guard pendingNativeInputs[ObjectIdentifier(bridge)] === bridge else { continue }
            bridge.flushPendingNativeChange()
        }
    }

    private func installEvents(for nodeId: Int64) {
        guard let state = nodes[nodeId], let view = views[nodeId] else {
            return
        }

        let previous = eventBridges[nodeId] ?? [:]
        let pendingInputValue = previous[EventKind.change.rawValue]?.pendingInputValue
        for (_, bridge) in previous {
            bridge.detach()
        }
        eventBridges[nodeId] = [:]

        let eventProperties = Set(state.properties.keys)

        if eventProperties.contains(PamConstants.onRouteCovered) ||
            eventProperties.contains(PamConstants.onRouteFocused) {
            if routeListeners[nodeId] == nil {
                routeListeners[nodeId] = PamRouteFocusTracker()
                // After this commit attaches the view: a route mounted covered reports it.
                DispatchQueue.main.async { [weak self] in self?.syncRouteListeners() }
            }
        } else {
            routeListeners[nodeId] = nil
        }

        if state.kind == .customView {
            return
        }

        if eventProperties.contains(PamConstants.onClickOutside) ||
            eventProperties.contains(PamConstants.onIntersect) ||
            eventProperties.contains(PamConstants.onMutate) ||
            eventProperties.contains(PamConstants.onResize) ||
            eventProperties.contains(PamConstants.onTouchStart) ||
            eventProperties.contains(PamConstants.onTouchMove) ||
            eventProperties.contains(PamConstants.onTouchEnd) {
            let bridge = EventBridge(
                nodeId: nodeId,
                kind: EventKind.clickOutside.rawValue,
                dispatchEvent: dispatchEvent
            )
            bridge.attachDirectives(
                to: view,
                host: host,
                clickOutside: eventProperties.contains(PamConstants.onClickOutside),
                intersect: eventProperties.contains(PamConstants.onIntersect),
                mutate: eventProperties.contains(PamConstants.onMutate),
                resize: eventProperties.contains(PamConstants.onResize),
                touchStart: eventProperties.contains(PamConstants.onTouchStart),
                touchMove: eventProperties.contains(PamConstants.onTouchMove),
                touchEnd: eventProperties.contains(PamConstants.onTouchEnd)
            )
            eventBridges[nodeId]?[EventKind.clickOutside.rawValue] = bridge
        }
        if let rippleValue = state.properties[PamConstants.rippleColor] {
            let bridge = EventBridge(
                nodeId: nodeId,
                kind: EventKind.press.rawValue,
                dispatchEvent: dispatchEvent
            )
            bridge.attachRipple(
                to: view,
                color: rippleValue.integerOrNil() ?? 0,
                alpha: state.properties[PamConstants.rippleAlpha]?.decimalOrNil() ?? 0.12,
                radius: state.properties[PamConstants.rippleRadius]?.decimalOrNil()
            )
            eventBridges[nodeId]?[PamConstants.rippleColor] = bridge
        }
        if let type = state.properties[PamConstants.gestureType]?.integerOrNil(),
           (1...6).contains(type),
           state.properties[PamConstants.gestureEnabled]?.boolOrNil() ?? true {
            let bridge = EventBridge(
                nodeId: nodeId,
                kind: EventKind.gestureUpdate.rawValue,
                dispatchEvent: dispatchEvent
            )
            bridge.attachSemanticGesture(
                to: view,
                type: Int(type),
                minimumPointers: Int(
                    state.properties[PamConstants.gestureMinPointers]?.integerOrNil() ?? 1
                ),
                maximumPointers: Int(
                    state.properties[PamConstants.gestureMaxPointers]?.integerOrNil() ?? 1
                ),
                direction: Int(
                    state.properties[PamConstants.gestureDirection]?.integerOrNil() ?? 1
                ),
                composition: Int(
                    state.properties[PamConstants.gestureComposition]?.integerOrNil() ?? 1
                ),
                minimumDistance:
                    state.properties[PamConstants.gestureMinDistance]?.decimalOrNil() ?? 12,
                minimumDuration: Double(
                    state.properties[PamConstants.gestureMinDurationMs]?.integerOrNil() ?? 0
                ) / 1_000,
                emitsBegin: eventProperties.contains(PamConstants.onGestureBegin),
                emitsUpdate: eventProperties.contains(PamConstants.onGestureUpdate),
                emitsEnd: eventProperties.contains(PamConstants.onGestureEnd),
                emitsCancel: eventProperties.contains(PamConstants.onGestureCancel),
                nativeTransform:
                    state.properties[PamConstants.gestureNativeTransform]?.boolOrNil() ?? false,
                nativeMinimumScale:
                    state.properties[PamConstants.gestureNativeMinScale]?.decimalOrNil() ?? 1,
                nativeMaximumScale:
                    state.properties[PamConstants.gestureNativeMaxScale]?.decimalOrNil() ?? 4,
                nativeTranslationLimitX:
                    state.properties[PamConstants.gestureNativeTranslationLimitX]?.decimalOrNil() ?? 0,
                nativeResetOnEnd:
                    state.properties[PamConstants.gestureNativeResetOnEnd]?.boolOrNil() ?? false,
                nativeFocalZoom:
                    state.properties[PamConstants.gestureNativeFocalZoom]?.boolOrNil() ?? false,
                nativeBounds:
                    state.properties[PamConstants.gestureNativeBounds]?.boolOrNil() ?? false,
                nativeContentAspect:
                    state.properties[PamConstants.gestureNativeContentAspect]?.decimalOrNil() ?? 0
            )
            bridge.drag = motion.existing(nodeId)?.drag
            bridge.nativeTransformTarget = { [weak self] in self?.nativeTransformTarget(nodeId) }
            bridge.takeOverNativeTransform = { [weak self] child in
                self?.motion.takeOverTransform(nodeId: Int64(child.tag), view: child)
            }
            eventBridges[nodeId]?[EventKind.gestureUpdate.rawValue] = bridge
        }

        let inputField = view as? (any PamTextInputHost)
        let hasDoubleTap = eventProperties.contains(PamConstants.onDoubleTap)
        let doubleTapDelayMs = state.properties[PamConstants.pressDoubleTapDelayMs]?.integerOrNil() ?? 250
        let pressInDelayMs = state.properties[PamMotionKeys.pressDelayInMs]?.integerOrNil() ?? 0
        let pressOutDelayMs = state.properties[PamMotionKeys.pressDelayOutMs]?.integerOrNil() ?? 0
        let longPressMs = pressInDelayMs +
            (state.properties[PamMotionKeys.pressDelayLongMs]?.integerOrNil() ?? 500)
        let tapEffect: (CGPoint, PamTapEffect.Trigger) -> Void = { [weak self, weak view] point, gesture in
            guard let self, let view else { return }
            self.motion.playTapEffect(
                nodeId: nodeId,
                pressable: view,
                source: self.nodes[nodeId]?.properties[PamConstants.pressTapEffect]?.textOrNil(),
                point: point,
                gesture: gesture,
                selected: self.nodes[nodeId]?.properties[PamConstants.accessibilitySelected]?.boolOrNil() ?? false
            )
        }
        let hasTapEffect = state.properties[PamConstants.pressTapEffect] != nil

        if let button = view as? UIButton {
            (button as? PamPressButton)?.pamTakesDoubleTap = hasDoubleTap
            if eventProperties.contains(PamConstants.onPress) || hasDoubleTap {
                let bridge = EventBridge(nodeId: nodeId, kind: EventKind.press.rawValue, dispatchEvent: dispatchEvent)
                bridge.attachButtonPress(button)
                bridge.configureTaps(
                    doubleTap: hasDoubleTap,
                    emitsPress: eventProperties.contains(PamConstants.onPress),
                    delayMs: doubleTapDelayMs
                )
                bridge.onTapEffect = hasTapEffect ? tapEffect : nil
                eventBridges[nodeId]?[EventKind.press.rawValue] = bridge
            }

            if eventProperties.contains(PamConstants.onLongPress) {
                let bridge = EventBridge(nodeId: nodeId, kind: EventKind.longPress.rawValue, dispatchEvent: dispatchEvent)
                bridge.attachLongPress(to: button, minimumDurationMs: longPressMs)
                eventBridges[nodeId]?[EventKind.longPress.rawValue] = bridge
            }

            if eventProperties.contains(PamConstants.onPressIn) ||
                eventProperties.contains(PamConstants.onPressOut) ||
                eventProperties.contains(PamConstants.onPressMove) {
                let bridge = EventBridge(nodeId: nodeId, kind: EventKind.pressMove.rawValue, dispatchEvent: dispatchEvent)
                bridge.attachPressPointer(
                    to: button,
                    pressIn: eventProperties.contains(PamConstants.onPressIn) ? EventKind.pressIn.rawValue : nil,
                    pressOut: eventProperties.contains(PamConstants.onPressOut) ? EventKind.pressOut.rawValue : nil,
                    pressMove: eventProperties.contains(PamConstants.onPressMove) ? EventKind.pressMove.rawValue : nil,
                    pressInDelayMs: pressInDelayMs,
                    pressOutDelayMs: pressOutDelayMs,
                )
                eventBridges[nodeId]?[EventKind.pressMove.rawValue] = bridge
            }

            if eventProperties.contains(PamConstants.onSubmit) {
                let bridge = EventBridge(nodeId: nodeId, kind: EventKind.submit.rawValue, dispatchEvent: dispatchEvent)
                bridge.attachSubmit(button)
                eventBridges[nodeId]?[EventKind.submit.rawValue] = bridge
            }
            return
        }

        if (eventProperties.contains(PamConstants.onPress) && !state.kind.isContainer) || hasDoubleTap {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.press.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachPress(to: view)
            bridge.configureTaps(
                doubleTap: hasDoubleTap,
                emitsPress: eventProperties.contains(PamConstants.onPress),
                delayMs: doubleTapDelayMs
            )
            bridge.onTapEffect = hasTapEffect ? tapEffect : nil
            eventBridges[nodeId]?[EventKind.press.rawValue] = bridge
        }

        if eventProperties.contains(PamConstants.onLongPress) {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.longPress.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachLongPress(to: view, minimumDurationMs: longPressMs)
            eventBridges[nodeId]?[EventKind.longPress.rawValue] = bridge
        }

        if eventProperties.contains(PamConstants.onPressIn) ||
            eventProperties.contains(PamConstants.onPressOut) ||
            eventProperties.contains(PamConstants.onPressMove) {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.pressMove.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachPressPointer(
                to: view,
                pressIn: eventProperties.contains(PamConstants.onPressIn) ? EventKind.pressIn.rawValue : nil,
                pressOut: eventProperties.contains(PamConstants.onPressOut) ? EventKind.pressOut.rawValue : nil,
                pressMove: eventProperties.contains(PamConstants.onPressMove) ? EventKind.pressMove.rawValue : nil,
                pressInDelayMs: pressInDelayMs,
                pressOutDelayMs: pressOutDelayMs,
            )
            eventBridges[nodeId]?[EventKind.pressMove.rawValue] = bridge
        }

        if eventProperties.contains(PamConstants.onToggle), let switchView = view as? PamVuetifySwitch {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.toggle.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachControlValueChanged(switchView)
            eventBridges[nodeId]?[EventKind.toggle.rawValue] = bridge
        }

        if eventProperties.contains(PamConstants.onChange), let field = inputField {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.change.rawValue, dispatchEvent: dispatchEvent)
            bridge.onPendingInputChanged = { [weak self, weak bridge] pending in
                guard let self, let bridge else { return }
                let identity = ObjectIdentifier(bridge)
                if pending { self.pendingNativeInputs[identity] = bridge }
                else { self.pendingNativeInputs.removeValue(forKey: identity) }
            }
            bridge.attachTextChange(field)
            bridge.configureInputSync(
                mode: state.properties[PamConstants.inputSyncMode]?.integerOrNil() ?? 2,
                debounceMs: state.properties[PamConstants.inputDebounceMs]?.integerOrNil() ?? 48,
                flushImmediately: !committing
            )
            eventBridges[nodeId]?[EventKind.change.rawValue] = bridge
            if let pendingInputValue { bridge.restorePendingInput(pendingInputValue, deferImmediate: committing) }
        }

        if eventProperties.contains(PamConstants.onSubmit), let field = inputField {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.submit.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachInputSubmit(field)
            eventBridges[nodeId]?[EventKind.submit.rawValue] = bridge
        }

        if eventProperties.contains(PamConstants.onFocus), let field = inputField {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.focus.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachFocus(field)
            eventBridges[nodeId]?[EventKind.focus.rawValue] = bridge
        }

        if eventProperties.contains(PamConstants.onBlur), let field = inputField {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.blur.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachBlur(field)
            eventBridges[nodeId]?[EventKind.blur.rawValue] = bridge
        }

        let hasSelection = eventProperties.contains(PamConstants.onInputSelectionChange)
        let hasContentSize = eventProperties.contains(PamConstants.onInputContentSizeChange)
        let hasKey = eventProperties.contains(PamConstants.onInputKeyPress)
        let hasInputEndEditing = eventProperties.contains(PamConstants.onInputEndEditing)
        if (hasSelection || hasContentSize || hasKey || hasInputEndEditing), let field = inputField {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.inputEndEditing.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachInputCallbacks(
                field: field,
                hasSelection: hasSelection,
                hasContentSize: hasContentSize,
                hasKey: hasKey,
                hasEndEditing: hasInputEndEditing,
            )
            if hasSelection {
                eventBridges[nodeId]?[EventKind.inputSelectionChange.rawValue] = bridge
            }
            if hasContentSize {
                eventBridges[nodeId]?[EventKind.inputContentSizeChange.rawValue] = bridge
            }
            if hasKey {
                eventBridges[nodeId]?[EventKind.inputKeyPress.rawValue] = bridge
            }
            if hasInputEndEditing {
                eventBridges[nodeId]?[EventKind.inputEndEditing.rawValue] = bridge
            }
        }

        let hasScroll = eventProperties.contains(PamConstants.onScroll)
        let hasEndReached = eventProperties.contains(PamConstants.onEndReached)
        let hasNativePaging =
            state.properties[PamConstants.scrollPagingEnabled]?.boolOrNil() == true ||
            (state.properties[PamConstants.scrollSnapInterval]?.decimalOrNil() ?? 0) > 0
        let hasBeginDrag = eventProperties.contains(PamConstants.onScrollBeginDrag)
        let hasEndDrag = eventProperties.contains(PamConstants.onScrollEndDrag)
        let hasMomentumEnd = eventProperties.contains(PamConstants.onMomentumScrollEnd)
        let hasPageChange = eventProperties.contains(PamConstants.onPageChange)
        if (hasScroll || hasEndReached || hasNativePaging || hasBeginDrag || hasEndDrag || hasMomentumEnd || hasPageChange),
           let scroll = view as? UIScrollView {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.scroll.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachScrollEvents(
                scroll,
                isHorizontal: listIsHorizontal(state),
                emitScroll: hasScroll,
                emitEndReached: hasEndReached,
                endReachedThreshold: max(
                    0,
                    state.properties[PamConstants.endReachedThreshold]?.decimalOrNil() ?? 0.5
                ),
                emitBeginDrag: hasBeginDrag,
                emitEndDrag: hasEndDrag,
                emitMomentumEnd: hasMomentumEnd,
                emitPageChange: hasPageChange,
            )
            if hasBeginDrag || hasEndDrag || hasMomentumEnd {
                eventBridges[nodeId]?[EventKind.momentumScrollEnd.rawValue] = bridge
            }
            if hasPageChange {
                eventBridges[nodeId]?[EventKind.pageChange.rawValue] = bridge
            }
            if hasScroll {
                eventBridges[nodeId]?[EventKind.scroll.rawValue] = bridge
            }
            if hasEndReached {
                eventBridges[nodeId]?[EventKind.endReached.rawValue] = bridge
            }
            if hasNativePaging {
                eventBridges[nodeId]?[PamConstants.scrollPagingEnabled] = bridge
            }
        }

        if eventProperties.contains(PamConstants.onRefresh), let refresh = view as? PamRefreshContainer {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.refresh.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachRefresh(refresh)
            eventBridges[nodeId]?[EventKind.refresh.rawValue] = bridge
        }

        if let modal = view as? PamModalHost {
            let bridge = EventBridge(nodeId: nodeId, kind: EventKind.modalRequestClose.rawValue, dispatchEvent: dispatchEvent)
            bridge.attachModalCallbacks(
                modal,
                state: state,
                handleRequestClose:
                    eventProperties.contains(PamConstants.onModalRequestClose) ||
                    state.properties[PamConstants.onNativeEvent] != nil,
                handleShow: eventProperties.contains(PamConstants.onModalShow),
                handleDismiss: eventProperties.contains(PamConstants.onModalDismiss),
                handleOrientationChange: eventProperties.contains(PamConstants.onModalOrientationChange),
                handleBottomSheetChange: eventProperties.contains(PamConstants.onBottomSheetChange),
                handleBottomSheetDismiss: eventProperties.contains(PamConstants.onBottomSheetDismiss),
            )
            eventBridges[nodeId]?[EventKind.modalRequestClose.rawValue] = bridge
        }
        if let drawing = view as? PamDrawingCanvas {
            drawing.onDrawingChange = eventProperties.contains(PamConstants.onChange) ? {
                [weak self] value in
                self?.dispatchEvent(nodeId, EventKind.change.rawValue, Data(value.utf8))
            } : nil
        }
        if let media = view as? PamMediaView {
            media.onReady = eventProperties.contains(PamConstants.onMediaReady) ? {
                [weak self] width, height, duration in
                // MediaReadyEvent: natural size and duration (older handlers ignore the payload).
                let payload = (try? WireMap.encode([
                    "naturalWidth": .integer(Int64(width)),
                    "naturalHeight": .integer(Int64(height)),
                    "duration": .decimal(duration),
                ])) ?? Data()
                self?.dispatchEvent(nodeId, EventKind.mediaReady.rawValue, payload)
            } : nil
            media.onTracks = eventProperties.contains(PamConstants.onMediaTracks) ? {
                [weak self] tracks in
                let list = tracks.map { track in [
                    "id": track.id, "type": track.type, "language": track.language,
                    "label": track.label, "selected": track.selected,
                ] as [String: Any] }
                let json = (try? JSONSerialization.data(withJSONObject: list)).flatMap { String(data: $0, encoding: .utf8) } ?? "[]"
                let payload = (try? WireMap.encode(["tracks": .text(json)])) ?? Data()
                self?.dispatchEvent(nodeId, EventKind.mediaTracks.rawValue, payload)
            } : nil
            media.onLoadStart = eventProperties.contains(PamConstants.onMediaLoadStart) ? {
                [weak self] in self?.dispatchEvent(nodeId, EventKind.mediaLoadStart.rawValue, Data())
            } : nil
            media.onBuffering = eventProperties.contains(PamConstants.onMediaBuffering) ? {
                [weak self] buffering in
                let payload = (try? WireMap.encode(["buffering": .flag(buffering)])) ?? Data()
                self?.dispatchEvent(nodeId, EventKind.mediaBuffering.rawValue, payload)
            } : nil
            media.onProgress = eventProperties.contains(PamConstants.onMediaProgress) ? {
                [weak self] current, duration in
                let payload = (try? WireMap.encode([
                    "currentTime": .decimal(current),
                    "duration": .decimal(duration),
                ])) ?? Data()
                self?.dispatchEvent(nodeId, EventKind.mediaProgress.rawValue, payload)
            } : nil
            media.onEnd = eventProperties.contains(PamConstants.onMediaEnd) ? {
                [weak self] in self?.dispatchEvent(nodeId, EventKind.mediaEnd.rawValue, Data())
            } : nil
            media.onError = eventProperties.contains(PamConstants.onMediaError) ? {
                [weak self] message in
                #if DEBUG
                NSLog("[PamNative] media error node=%lld: %@", nodeId, message)
                #endif
                let payload = (try? WireMap.encode(["message": .text(message)])) ?? Data()
                self?.dispatchEvent(nodeId, EventKind.mediaError.rawValue, payload)
            } : nil
            media.onCacheHit = eventProperties.contains(PamConstants.onMediaCacheHit) ? {
                [weak self] key in self?.dispatchMediaCacheEvent(
                    nodeId: nodeId,
                    kind: .mediaCacheHit,
                    key: key,
                    disk: true
                )
            } : nil
            media.onCacheMiss = eventProperties.contains(PamConstants.onMediaCacheMiss) ? {
                [weak self] key in self?.dispatchMediaCacheEvent(
                    nodeId: nodeId,
                    kind: .mediaCacheMiss,
                    key: key
                )
            } : nil
            media.onCacheReady = eventProperties.contains(PamConstants.onMediaCacheReady) ? {
                [weak self] key, bytes in self?.dispatchMediaCacheEvent(
                    nodeId: nodeId,
                    kind: .mediaCacheReady,
                    key: key,
                    loaded: bytes,
                    total: bytes,
                    disk: true
                )
            } : nil
        }
        configureNativeInteraction(nodeId: nodeId, view: view)
        configureGestureNavigation(nodeId: nodeId, view: view)
    }

    private func dispatchNativeViewEvent(nodeId: Int64, kind: Int, payload: Data) {
        guard let state = nodes[nodeId] else { return }
        if kind == EventKind.native.rawValue {
            closeLocalModalAncestor(startingAt: state.parent)
        }
        guard let eventProperty = nativeEventProperty(kind), state.properties[eventProperty] != nil else {
            return
        }
        dispatchEvent(nodeId, kind, payload)
    }

    private func closeLocalModalAncestor(startingAt startId: Int64) {
        let modalPrefix = "pam:local-modal:"
        var currentId = startId
        var depth = 0
        while currentId != 0, depth < 64 {
            guard let state = nodes[currentId] else { return }
            if state.kind == .modal {
                if state.properties[PamConstants.value]?
                    .textOrNil()?.hasPrefix(modalPrefix) == true {
                    (views[currentId] as? PamModalHost)?.setVisible(false)
                }
                return
            }
            currentId = state.parent
            depth += 1
        }
    }

    private func isEventProperty(_ key: Int) -> Bool {
        eventKeys.contains(key)
    }

    private var eventKeys: Set<Int> {
        [
            PamConstants.onRouteCovered,
            PamConstants.onRouteFocused,
            PamConstants.onPress,
            PamConstants.onChange,
            PamConstants.onLongPress,
            PamConstants.onFocus,
            PamConstants.onBlur,
            PamConstants.onSubmit,
            PamConstants.onScroll,
            PamConstants.onRefresh,
            PamConstants.onToggle,
            PamConstants.onEndReached,
            PamConstants.onNativeEvent,
            PamConstants.onImageLoadStart,
            PamConstants.onImageProgress,
            PamConstants.onImageLoad,
            PamConstants.onImageError,
            PamConstants.onImageLoadEnd,
            PamConstants.onInputEndEditing,
            PamConstants.onInputSelectionChange,
            PamConstants.onInputContentSizeChange,
            PamConstants.onInputKeyPress,
            PamConstants.onPressIn,
            PamConstants.onPressOut,
            PamConstants.onPressMove,
            PamConstants.onModalRequestClose,
            PamConstants.onModalShow,
            PamConstants.onModalDismiss,
            PamConstants.onModalOrientationChange,
            PamConstants.onDrawerOpen,
            PamConstants.onDrawerClose,
            PamConstants.onClickOutside,
            PamConstants.onIntersect,
            PamConstants.onMutate,
            PamConstants.onResize,
            PamConstants.onTouchStart,
            PamConstants.onTouchMove,
            PamConstants.onTouchEnd,
            PamConstants.onGestureBegin,
            PamConstants.onGestureUpdate,
            PamConstants.onGestureEnd,
            PamConstants.onGestureCancel,
            PamConstants.onBottomSheetChange,
            PamConstants.onBottomSheetDismiss,
            PamConstants.onWebViewLoad,
            PamConstants.onWebViewError,
            PamConstants.onWebViewMessage,
            PamConstants.onMediaReady,
            PamConstants.onMediaProgress,
            PamConstants.onMediaEnd,
            PamConstants.onMediaError,
            PamConstants.onMediaCacheHit,
            PamConstants.onMediaCacheMiss,
            PamConstants.onMediaCacheProgress,
            PamConstants.onMediaCacheReady,
            PamConstants.onDragStart,
            PamConstants.onDragEnd,
            PamConstants.onDrop,
            PamConstants.onMenuAction,
            PamConstants.onNavigationGesturePop,
            PamConstants.onAnimationComplete,
            PamConstants.onAccessibilityAction,
            PamConstants.onSpanPress,
            PamConstants.onLayout,
            PamConstants.onTextLayout,
            PamConstants.onMediaBuffering,
            PamConstants.onMediaLoadStart,
            PamConstants.onMediaTracks,
        ].reduce(into: Set<Int>()) { $0.insert($1) }
    }

    private func nativeEventProperty(_ eventKind: Int) -> Int? {
        switch eventKind {
        case EventKind.press.rawValue:
            return PamConstants.onPress
        case EventKind.change.rawValue:
            return PamConstants.onChange
        case EventKind.longPress.rawValue:
            return PamConstants.onLongPress
        case EventKind.focus.rawValue:
            return PamConstants.onFocus
        case EventKind.blur.rawValue:
            return PamConstants.onBlur
        case EventKind.submit.rawValue:
            return PamConstants.onSubmit
        case EventKind.scroll.rawValue:
            return PamConstants.onScroll
        case EventKind.refresh.rawValue:
            return PamConstants.onRefresh
        case EventKind.toggle.rawValue:
            return PamConstants.onToggle
        case EventKind.endReached.rawValue:
            return PamConstants.onEndReached
        case EventKind.drawerOpen.rawValue:
            return PamConstants.onDrawerOpen
        case EventKind.drawerClose.rawValue:
            return PamConstants.onDrawerClose
        case EventKind.native.rawValue:
            return PamConstants.onNativeEvent
        case EventKind.imageLoadStart.rawValue:
            return PamConstants.onImageLoadStart
        case EventKind.imageProgress.rawValue:
            return PamConstants.onImageProgress
        case EventKind.imageLoad.rawValue:
            return PamConstants.onImageLoad
        case EventKind.imageError.rawValue:
            return PamConstants.onImageError
        case EventKind.imageLoadEnd.rawValue:
            return PamConstants.onImageLoadEnd
        case EventKind.inputEndEditing.rawValue:
            return PamConstants.onInputEndEditing
        case EventKind.inputSelectionChange.rawValue:
            return PamConstants.onInputSelectionChange
        case EventKind.inputContentSizeChange.rawValue:
            return PamConstants.onInputContentSizeChange
        case EventKind.inputKeyPress.rawValue:
            return PamConstants.onInputKeyPress
        case EventKind.pressIn.rawValue:
            return PamConstants.onPressIn
        case EventKind.pressOut.rawValue:
            return PamConstants.onPressOut
        case EventKind.pressMove.rawValue:
            return PamConstants.onPressMove
        case EventKind.modalRequestClose.rawValue:
            return PamConstants.onModalRequestClose
        case EventKind.modalShow.rawValue:
            return PamConstants.onModalShow
        case EventKind.modalDismiss.rawValue:
            return PamConstants.onModalDismiss
        case EventKind.modalOrientationChange.rawValue:
            return PamConstants.onModalOrientationChange
        case EventKind.bottomSheetChange.rawValue:
            return PamConstants.onBottomSheetChange
        case EventKind.bottomSheetDismiss.rawValue:
            return PamConstants.onBottomSheetDismiss
        case EventKind.webViewLoad.rawValue:
            return PamConstants.onWebViewLoad
        case EventKind.webViewError.rawValue:
            return PamConstants.onWebViewError
        case EventKind.webViewMessage.rawValue:
            return PamConstants.onWebViewMessage
        case EventKind.mediaReady.rawValue:
            return PamConstants.onMediaReady
        case EventKind.mediaProgress.rawValue:
            return PamConstants.onMediaProgress
        case EventKind.mediaEnd.rawValue:
            return PamConstants.onMediaEnd
        case EventKind.mediaError.rawValue:
            return PamConstants.onMediaError
        case EventKind.mediaCacheHit.rawValue:
            return PamConstants.onMediaCacheHit
        case EventKind.mediaCacheMiss.rawValue:
            return PamConstants.onMediaCacheMiss
        case EventKind.mediaCacheProgress.rawValue:
            return PamConstants.onMediaCacheProgress
        case EventKind.mediaCacheReady.rawValue:
            return PamConstants.onMediaCacheReady
        case EventKind.dragStart.rawValue:
            return PamConstants.onDragStart
        case EventKind.dragEnd.rawValue:
            return PamConstants.onDragEnd
        case EventKind.drop.rawValue:
            return PamConstants.onDrop
        case EventKind.menuAction.rawValue:
            return PamConstants.onMenuAction
        case EventKind.navigationGesturePop.rawValue:
            return PamConstants.onNavigationGesturePop
        case EventKind.animationComplete.rawValue:
            return PamConstants.onAnimationComplete
        case EventKind.accessibilityAction.rawValue:
            return PamConstants.onAccessibilityAction
        case EventKind.clickOutside.rawValue:
            return PamConstants.onClickOutside
        case EventKind.intersect.rawValue:
            return PamConstants.onIntersect
        case EventKind.mutate.rawValue:
            return PamConstants.onMutate
        case EventKind.resize.rawValue:
            return PamConstants.onResize
        case EventKind.touchStart.rawValue:
            return PamConstants.onTouchStart
        case EventKind.touchMove.rawValue:
            return PamConstants.onTouchMove
        case EventKind.touchEnd.rawValue:
            return PamConstants.onTouchEnd
        case EventKind.gestureBegin.rawValue:
            return PamConstants.onGestureBegin
        case EventKind.gestureUpdate.rawValue:
            return PamConstants.onGestureUpdate
        case EventKind.gestureEnd.rawValue:
            return PamConstants.onGestureEnd
        case EventKind.gestureCancel.rawValue:
            return PamConstants.onGestureCancel
        default:
            return nil
        }
    }

    private func configureHitSlop(_ button: PamPressButton?, state: NodeState?) {
        guard let button, let state else { return }
        let all = max(0, CGFloat(state.properties[PamConstants.hitSlop]?.decimalOrNil() ?? 0))
        button.pamHitSlop = UIEdgeInsets(
            top: max(0, CGFloat(state.properties[PamConstants.hitSlopTop]?.decimalOrNil() ?? Double(all))),
            left: max(0, CGFloat(state.properties[PamConstants.hitSlopLeft]?.decimalOrNil() ?? Double(all))),
            bottom: max(0, CGFloat(state.properties[PamConstants.hitSlopBottom]?.decimalOrNil() ?? Double(all))),
            right: max(0, CGFloat(state.properties[PamConstants.hitSlopRight]?.decimalOrNil() ?? Double(all)))
        )
    }

    /// RN `pressRetentionOffset` (properties 237-240; defaults 20/20/20/30).
    private func configurePressRetention(_ button: PamPressButton?, state: NodeState?) {
        guard let button, let state else { return }
        let defaults = PamPressButton.defaultPressRetention
        func edge(_ key: Int, _ fallback: CGFloat) -> CGFloat {
            max(0, CGFloat(state.properties[key]?.decimalOrNil() ?? Double(fallback)))
        }
        button.pamPressRetention = UIEdgeInsets(
            top: edge(PamMotionKeys.pressRetentionTop, defaults.top),
            left: edge(PamMotionKeys.pressRetentionLeft, defaults.left),
            bottom: edge(PamMotionKeys.pressRetentionBottom, defaults.bottom),
            right: edge(PamMotionKeys.pressRetentionRight, defaults.right)
        )
    }

    /// RN `pointerEvents` (property 133) on the hit-testing PAM views.
    private func applyPointerEvents(_ view: UIView, mode: Int) {
        (view as? PamPointerEventsHost)?.pamPointerEvents = PamPointerEvents.clamp(mode)
    }

    private func applyInputSelection(view: UIView, nodeId: Int64) {
        guard let field = view as? (any PamTextInputHost), let state = nodes[nodeId],
              let requested = state.properties[PamConstants.inputSelectionStart]?.integerOrNil() else { return }
        let length = field.inputText.utf16.count
        let start = min(length, max(0, Int(clamping: requested)))
        let end = min(length, max(start, Int(clamping:
            state.properties[PamConstants.inputSelectionEnd]?.integerOrNil() ?? Int64(start))))
        guard let from = field.position(from: field.beginningOfDocument, offset: start),
              let to = field.position(from: field.beginningOfDocument, offset: end) else { return }
        field.selectedTextRange = field.textRange(from: from, to: to)
    }

    private func applyInputCompletion(view: UIView, nodeId: Int64) {
        guard let field = view as? (any PamTextInputHost), let state = nodes[nodeId] else { return }
        let hint = state.properties[PamConstants.autoComplete]?.textOrNil()?.lowercased()
        let content: UITextContentType?
        switch hint {
        case "email": content = .emailAddress
        case "tel": content = .telephoneNumber
        case "password", "current-password": content = .password
        case "new-password", "password-new": content = .newPassword
        case "username", "username-new": content = .username
        case "one-time-code", "sms-otp": content = .oneTimeCode
        case "name": content = .name
        case "given-name": content = .givenName
        case "family-name": content = .familyName
        case "postal-code": content = .postalCode
        case "street-address", "postal-address": content = .fullStreetAddress
        case "cc-number": content = .creditCardNumber
        default: content = nil
        }
        let key = (state.properties[PamConstants.returnKeyType]?.integerOrNil())
            .flatMap(PamReturnKey.init(rawValue:)) ?? .standard
        let action: UIReturnKeyType
        switch key {
        case .done: action = .done
        case .go: action = .go
        case .next: action = .next
        case .search: action = .search
        case .send: action = .send
        // UIKit has no previous/none return-key glyph equivalents.
        case .standard, .none, .previous: action = .default
        }
        let currentContent = (field as? UITextField)?.textContentType ?? (field as? UITextView)?.textContentType
        let changed = currentContent != content || field.returnKeyType != action
        (field as? UITextField)?.textContentType = content
        (field as? UITextView)?.textContentType = content
        field.returnKeyType = action
        if changed && field.isFirstResponder { field.reloadInputViews() }
    }

    private func applyInputTextTraits(view: UIView, nodeId: Int64) {
        guard let field = view as? (any PamTextInputHost), let state = nodes[nodeId] else { return }
        let autoCorrect = state.properties[PamConstants.inputAutoCorrect]?.boolOrNil()
        // A mask or currency format rewrites the text on every keystroke;
        // autocorrection over it can replace a formatted value (Android
        // disables IME suggestions for the same inputs).
        let formatted = (state.properties[PamConstants.inputFormat]?.integerOrNil() ?? 1) != 1
        let correction: UITextAutocorrectionType = formatted
            ? .no
            : autoCorrect.map { $0 ? .yes : .no } ?? .default
        field.spellCheckingType = formatted ? .no : .default
        let mode = (state.properties[PamConstants.inputAutoCapitalize]?.integerOrNil())
            .flatMap(PamInputCapitalization.init(rawValue:)) ?? .sentences
        let capitalization: UITextAutocapitalizationType
        switch mode {
        case .none: capitalization = .none
        case .sentences: capitalization = .sentences
        case .words: capitalization = .words
        case .characters: capitalization = .allCharacters
        }
        let changed = field.autocorrectionType != correction || field.autocapitalizationType != capitalization
        field.autocorrectionType = correction
        field.autocapitalizationType = capitalization
        if changed && field.isFirstResponder { field.reloadInputViews() }
    }

    private func applyInputSecurity(view: UIView, nodeId: Int64) {
        guard let field = view as? (any PamTextInputHost) else { return }
        // Android: a multiline box never masks (`secure && !multiline`).
        let secure = (nodes[nodeId]?.properties[PamConstants.secure]?.boolOrNil() ?? false)
            && !(field is PamMultilineInputField)
        guard field.isSecureTextEntry != secure else { return }
        let selection = field.selectedTextRange.map {
            (field.offset(from: field.beginningOfDocument, to: $0.start),
             field.offset(from: field.beginningOfDocument, to: $0.end))
        }
        field.isSecureTextEntry = secure
        if let (start, end) = selection,
           let from = field.position(from: field.beginningOfDocument, offset: start),
           let to = field.position(from: field.beginningOfDocument, offset: end) {
            field.selectedTextRange = field.textRange(from: from, to: to)
        }
    }

    private func applyInputKeyboard(view: UIView, nodeId: Int64) {
        guard let field = view as? (any PamTextInputHost), let state = nodes[nodeId] else { return }
        let mode = (state.properties[PamConstants.inputMode]?.integerOrNil()).flatMap(PamInputModeKind.init(rawValue:))
        let keyboard = (state.properties[PamConstants.keyboardType]?.integerOrNil()).flatMap(PamKeyboardKind.init(rawValue:)) ?? .text
        let type: UIKeyboardType
        if let mode {
            switch mode {
            case .text, .none: type = .default
            case .decimal: type = .numbersAndPunctuation
            case .numeric: type = .numberPad
            case .tel: type = .phonePad
            case .search: type = .webSearch
            case .email: type = .emailAddress
            case .url: type = .URL
            }
        } else {
            switch keyboard {
            case .text: type = .default
            case .email: type = .emailAddress
            case .number: type = .numberPad
            case .phone: type = .phonePad
            // Unlike decimalPad, this system keyboard exposes the minus sign.
            case .decimal: type = .numbersAndPunctuation
            case .url: type = .URL
            }
        }
        let editable = state.properties[PamConstants.inputEditable]?.boolOrNil() ?? true
        field.isInputEditable = editable
        let hideKeyboard = mode == PamInputModeKind.none || !editable
            || state.properties[PamConstants.inputShowSoftInputOnFocus]?.boolOrNil() == false
        let changed = field.keyboardType != type || (field.inputView != nil) != hideKeyboard
        field.keyboardType = type
        if hideKeyboard {
            if field.inputView == nil { field.inputView = UIView(frame: .zero) }
        } else {
            field.inputView = nil
        }
        if changed && field.isFirstResponder { field.reloadInputViews() }
    }

    /// `cursorColor` (Android `setCursorColor`) with `selectionColor` as the
    /// fallback: both map to UIKit's tint (caret + selection handles).
    private func applyInputTint(view: UIView, nodeId: Int64) {
        guard let field = view as? (any PamTextInputHost), let state = nodes[nodeId] else { return }
        let color = state.properties[PamConstants.inputCursorColor]?.integerOrNil()
            ?? state.properties[PamConstants.selectionColor]?.integerOrNil()
        field.tintColor = color.map { UIColor(argb: $0) }
    }

    /// `minLines`, `textAlignVertical`, `scrollEnabled` and content growth
    /// (Android `applyInputConfiguration`).
    private func applyInputLayoutTraits(view: UIView, nodeId: Int64) {
        guard let field = view as? (any PamTextInputHost), let state = nodes[nodeId] else { return }
        field.verticalAlignment = (state.properties[PamConstants.inputTextAlignVertical]?.integerOrNil())
            .flatMap(PamInputVerticalAlignment.init(rawValue:)) ?? .auto
        guard let multiline = field as? PamMultilineInputField else { return }
        multiline.minimumLines = Int(clamping: max(1, state.properties[PamConstants.inputMinLines]?.integerOrNil() ?? 1))
        multiline.isScrollEnabled = state.properties[PamConstants.inputScrollEnabled]?.boolOrNil() ?? true
        multiline.growsWithContent = state.properties[PamConstants.height] == nil
    }

    private func applyInputSync(nodeId: Int64) {
        guard let state = nodes[nodeId],
              let bridge = eventBridges[nodeId]?[EventKind.change.rawValue] else { return }
        bridge.configureInputSync(
            mode: state.properties[PamConstants.inputSyncMode]?.integerOrNil() ?? 2,
            debounceMs: state.properties[PamConstants.inputDebounceMs]?.integerOrNil() ?? 48,
            flushImmediately: !committing
        )
    }

    /// Mirrors the node's key and focus props into its [PamFocusInfo]
    /// (`view.pamFocus`); only the tvOS focus engine reads them.
    private func refreshTVFocus(view: UIView, nodeId: Int64) {
        #if os(tvOS)
        guard let properties = nodes[nodeId]?.properties else { return }
        let keyDown = properties[PamConstants.onKeyDown] != nil
        let captureKeys = Set(
            (properties[PamConstants.captureKeys]?.textOrNil() ?? "")
                .split(separator: ",")
                .map { $0.trimmingCharacters(in: .whitespaces) }
                .filter { !$0.isEmpty }
        )
        let focusable = properties[PamConstants.focusable]?.boolOrNil() == true
        let group = properties[PamConstants.focusGroup]?.boolOrNil() == true
        let ring = Int(properties[PamConstants.focusRing]?.integerOrNil() ?? 1)
        let focusEvents = !(view is any PamTextInputHost)
            && (properties[PamConstants.onFocus] != nil || properties[PamConstants.onBlur] != nil)
        guard keyDown || !captureKeys.isEmpty || focusable || group || ring != 1 || focusEvents else {
            view.pamFocus = nil
            return
        }
        let info = view.pamFocus.flatMap { $0.nodeId == nodeId ? $0 : nil } ?? PamFocusInfo(nodeId: nodeId)
        info.keyDown = keyDown
        info.captureKeys = captureKeys
        info.focusable = focusable
        info.group = group
        info.ring = ring
        info.focusEvents = focusEvents
        info.send = { [weak self] id, kind, payload in
            guard let self, self.nodes[id] != nil else { return }
            self.dispatchEvent(id, kind, payload)
        }
        view.pamFocus = info
        #endif
    }

    private func applyProperty(view: UIView, nodeId: Int64, key: Int, value: PropValue) {
        if let plugin = view as? NativePropertyView {
            plugin.onProtocolEvent = { [weak self] kind, payload in self?.dispatchEvent(nodeId, kind, payload) }
            plugin.applyProtocolProperty(key: key, value: value.protocolScalar)
        }
        switch key {
        case PamConstants.text:
            if let textValue = value.textOrNil() {
                if let textView = view as? PamTextView {
                    textView.text = textValue
                    applyTextContent(view: textView, nodeId: nodeId)
                } else if let label = view as? UILabel {
                    label.text = textValue
                } else if let button = view as? UIButton {
                    button.setTitle(textValue, for: .normal)
                } else if let field = view as? (any PamTextInputHost) {
                    field.setFormattedTextFromRenderer(textValue)
                    eventBridges[nodeId]?[EventKind.change.rawValue]?.discardSupersededNativeChange()
                } else if let field = view as? UITextField {
                    field.text = textValue
                }
            }
        case PamConstants.keyboardType, PamConstants.inputMode, PamConstants.inputEditable,
             PamConstants.inputShowSoftInputOnFocus:
            applyInputKeyboard(view: view, nodeId: nodeId)
        case PamConstants.autoFocus:
            if let field = view as? (any PamTextInputHost) {
                field.autoFocusRequested = value.boolOrNil() ?? false
            } else if value.boolOrNil() == true {
                PamTVFocus.request(view)
            }
        case PamConstants.onKeyDown, PamConstants.captureKeys, PamConstants.focusable,
             PamConstants.focusGroup, PamConstants.focusRing, PamConstants.onFocus, PamConstants.onBlur:
            refreshTVFocus(view: view, nodeId: nodeId)
        case PamConstants.blocksNavigationGesture:
            view.pamBlocksNavigationGesture = value.boolOrNil() ?? false
        case PamConstants.secure:
            applyInputSecurity(view: view, nodeId: nodeId)
        case PamConstants.maxLength:
            (view as? (any PamTextInputHost))?.maximumLength = value.integerOrNil().map { max(0, Int(clamping: $0)) }
        case PamConstants.inputSubmitBehavior:
            (view as? (any PamTextInputHost))?.submitBehavior = value.integerOrNil()
                .flatMap(PamInputSubmitBehavior.init(rawValue:)) ?? defaultSubmitBehavior(view)
        case PamConstants.placeholderColor:
            (view as? (any PamTextInputHost))?.placeholderColor = value.integerOrNil().map { UIColor(argb: $0) }
        case PamConstants.inputCursorColor, PamConstants.selectionColor:
            applyInputTint(view: view, nodeId: nodeId)
            if let text = view as? PamTextView, key == PamConstants.selectionColor {
                text.tintColor = value.integerOrNil().map { UIColor(argb: $0) }
            }
        case PamConstants.inputCaretHidden:
            (view as? (any PamTextInputHost))?.caretHidden = value.boolOrNil() ?? false
        case PamConstants.inputContextMenuHidden:
            (view as? (any PamTextInputHost))?.contextMenuHidden = value.boolOrNil() ?? false
        case PamConstants.inputSelectTextOnFocus:
            (view as? (any PamTextInputHost))?.selectTextOnFocus = value.boolOrNil() ?? false
        case PamConstants.multiline, PamConstants.inputMinLines, PamConstants.inputTextAlignVertical,
             PamConstants.inputScrollEnabled:
            applyInputLayoutTraits(view: view, nodeId: nodeId)
        case PamConstants.inputDebounceMs, PamConstants.inputSyncMode:
            applyInputSync(nodeId: nodeId)
        case PamConstants.textSelectable:
            (view as? PamTextView)?.isSelectable = value.boolOrNil() ?? false
        case PamConstants.textDataDetectorType:
            (view as? PamTextView)?.dataDetectorType = Int(clamping: value.integerOrNil() ?? 1)
        case PamConstants.inputAutoCorrect, PamConstants.inputAutoCapitalize:
            applyInputTextTraits(view: view, nodeId: nodeId)
        case PamConstants.autoComplete, PamConstants.returnKeyType:
            applyInputCompletion(view: view, nodeId: nodeId)
        case PamConstants.inputSelectionStart, PamConstants.inputSelectionEnd:
            applyInputSelection(view: view, nodeId: nodeId)
        case PamConstants.value:
            if let textValue = value.textOrNil(), let drawing = view as? PamDrawingCanvas {
                drawing.setDrawing(textValue)
            } else if let textValue = value.textOrNil(), let field = view as? (any PamTextInputHost) {
                field.setFormattedTextFromRenderer(textValue)
                eventBridges[nodeId]?[EventKind.change.rawValue]?.discardSupersededNativeChange()
            } else if let textValue = value.textOrNil(), let field = view as? UITextField {
                field.text = textValue
            } else if let boolValue = value.boolOrNil(), let switchView = view as? PamVuetifySwitch {
                switchView.isOn = boolValue
            } else if let textValue = value.textOrNil(),
                      textValue.hasPrefix("pam:") {
                view.accessibilityIdentifier = textValue
            }
        case PamConstants.placeholder:
            if let field = view as? (any PamTextInputHost) {
                field.placeholderText = value.textOrNil()
            } else if let textValue = value.textOrNil(), let field = view as? UITextField {
                field.placeholder = textValue
            }
        case PamConstants.inputFormat,
             PamConstants.inputFormatPattern,
             PamConstants.inputFormatPlaceholder,
             PamConstants.inputFormatPrefix,
             PamConstants.inputFormatSuffix,
             PamConstants.inputFormatDecimalDigits,
             PamConstants.inputFormatLocale:
            applyInputTextTraits(view: view, nodeId: nodeId)
            if let field = view as? (any PamTextInputHost), let state = nodes[nodeId] {
                field.configureInputFormat(
                    format: Int(state.properties[PamConstants.inputFormat]?.integerOrNil() ?? 1),
                    pattern: state.properties[PamConstants.inputFormatPattern]?.textOrNil() ?? "",
                    placeholder: state.properties[PamConstants.inputFormatPlaceholder]?.textOrNil() ?? "#",
                    prefix: state.properties[PamConstants.inputFormatPrefix]?.textOrNil() ?? "",
                    suffix: state.properties[PamConstants.inputFormatSuffix]?.textOrNil() ?? "",
                    decimalDigits: Int(state.properties[PamConstants.inputFormatDecimalDigits]?.integerOrNil() ?? 2),
                    locale: state.properties[PamConstants.inputFormatLocale]?.textOrNil() ?? ""
                )
            }
        case PamConstants.source:
            if let imageView = imageView(for: view), let source = value.textOrNil() {
                requestImageLoad(source, into: imageView, nodeId: nodeId)
            }
        case PamConstants.tintColor:
            if let refresh = view as? PamRefreshContainer {
                refresh.setTint(value.integerOrNil().map { Int($0) })
            } else if let color = value.integerOrNil() {
                (imageView(for: view) as? PamImageView)?.pamTintColor = UIColor(argb: color)
            }
        case PamConstants.imageFit:
            let mode = Int(value.integerOrNil() ?? 1)
            if let imageView = imageView(for: view) {
                imageView.contentMode = switch mode {
                case 2: .scaleAspectFit
                case 3: .scaleToFill
                case 4, 5: .center
                default: .scaleAspectFill
                }
            }
            (view as? PamMediaView)?.setResizeMode(mode)
        case PamConstants.width:
            if let width = value.decimalOrNil() {
                if CATransform3DIsIdentity(view.layer.transform) {
                    var frame = view.frame
                    frame.size.width = CGFloat(width)
                    view.frame = frame
                } else {
                    // Transformed (`frame` is undefined): size through bounds.
                    view.bounds.size.width = CGFloat(width)
                }
            }
        case PamConstants.height:
            if let height = value.decimalOrNil() {
                if CATransform3DIsIdentity(view.layer.transform) {
                    var frame = view.frame
                    frame.size.height = CGFloat(height)
                    view.frame = frame
                } else {
                    view.bounds.size.height = CGFloat(height)
                }
            }
            (view as? PamMultilineInputField)?.growsWithContent = false
        case PamConstants.zIndex:
            view.layer.zPosition = CGFloat(value.decimalOrZero())
            if let parent = nodes[nodeId]?.parent { dirtyStackingParents.insert(parent) }
        case PamConstants.opacity:
            if !motion.animateTransition(nodeId: nodeId, view: view, property: .opacity, target: value.decimalOrZero()) {
                view.alpha = CGFloat(value.decimalOrZero())
            }
        case PamConstants.translationX
            where motion.animateTransition(nodeId: nodeId, view: view, property: .translateX, target: value.decimalOrZero()):
            break
        case PamConstants.translationY
            where motion.animateTransition(nodeId: nodeId, view: view, property: .translateY, target: value.decimalOrZero()):
            break
        case PamConstants.scaleX
            where motion.animateTransition(nodeId: nodeId, view: view, property: .scaleX, target: value.decimalOrZero()):
            break
        case PamConstants.scaleY
            where motion.animateTransition(nodeId: nodeId, view: view, property: .scaleY, target: value.decimalOrZero()):
            break
        case PamConstants.rotation
            where motion.animateTransition(nodeId: nodeId, view: view, property: .rotate, target: value.decimalOrZero()):
            break
        case PamConstants.translationX,
             PamConstants.translationY,
             PamConstants.translationXPercent,
             PamConstants.translationYPercent,
             PamConstants.scaleX,
             PamConstants.scaleY,
             PamConstants.rotation,
             PamConstants.transformOriginX,
             PamConstants.transformOriginY:
            applyTransform(view: view, nodeId: nodeId)
        case PamConstants.animationKind:
            applyMotion(
                view: view,
                state: nodes[nodeId],
                kind: Int(value.integerOrNil() ?? 1)
            )
        case PamConstants.backgroundColor:
            if let color = value.integerOrNil() {
                let resolved = UIColor(argb: color)
                if PamViewEffects.of(view, create: false)?.setBackgroundColor(resolved) != true {
                    view.backgroundColor = resolved
                }
            }
        case PamConstants.nativeBackgroundColorResource:
            if let color = nativeColor(named: value.textOrNil()) {
                view.backgroundColor = color
            }
        case PamConstants.borderColor,
             PamConstants.nativeBorderColorResource,
             PamConstants.borderWidth,
             PamConstants.borderStyle,
             PamConstants.borderLeftWidth,
             PamConstants.borderTopWidth,
             PamConstants.borderRightWidth,
             PamConstants.borderBottomWidth,
             PamConstants.borderLeftColor,
             PamConstants.borderTopColor,
             PamConstants.borderRightColor,
             PamConstants.borderBottomColor,
             PamConstants.backgroundGradient,
             PamConstants.borderGradient,
             PamConstants.overflow:
            applyBorder(view: view, nodeId: nodeId)
            applyLeafPadding(view: view, nodeId: nodeId)
        case PamConstants.padding,
             PamConstants.paddingHorizontal,
             PamConstants.paddingVertical,
             PamConstants.paddingLeft,
             PamConstants.paddingTop,
             PamConstants.paddingRight,
             PamConstants.paddingBottom:
            applyLeafPadding(view: view, nodeId: nodeId)
        case PamConstants.borderRadius,
             PamConstants.borderTopLeftRadius,
             PamConstants.borderTopRightRadius,
             PamConstants.borderBottomRightRadius,
             PamConstants.borderBottomLeftRadius:
            applyBorder(view: view, nodeId: nodeId)
            applyBoxShadow(view: view, nodeId: nodeId)
        case PamConstants.elevation:
            applyBoxShadow(view: view, nodeId: nodeId)
        case PamConstants.shadowOffsetX,
             PamConstants.shadowOffsetY,
             PamConstants.shadowBlurRadius,
             PamConstants.shadowSpreadRadius,
             PamConstants.shadowColor,
             PamConstants.boxShadows:
            applyBoxShadow(view: view, nodeId: nodeId)
            applyBorder(view: view, nodeId: nodeId)
        case PamConstants.enabled:
            if let refresh = view as? PamRefreshContainer {
                // RN `RefreshControl.enabled`: blocks pulls, not scrolling.
                refresh.isEnabled = value.boolOrNil() ?? true
            } else if let enabled = value.boolOrNil() {
                view.isUserInteractionEnabled = enabled
                if let control = view as? UIControl {
                    control.isEnabled = enabled
                }
            }
        case PamConstants.accessibilityLabel:
            view.accessibilityLabel = value.textOrNil()
            applyAccessibility(view: view, state: nodes[nodeId])
        case PamConstants.accessibilityHint:
            view.accessibilityHint = value.textOrNil()
        case PamConstants.accessibilityRole,
             PamConstants.accessible,
             PamConstants.accessibilityLiveRegion,
             PamConstants.accessibilityImportance,
             PamConstants.accessibilityExpanded,
             PamConstants.accessibilityBusy,
             PamConstants.accessibilitySelected,
             PamConstants.accessibilityCheckedState,
             PamConstants.accessibilityValueMin,
             PamConstants.accessibilityValueMax,
             PamConstants.accessibilityValueNow,
             PamConstants.accessibilityValueText,
             PamConstants.accessibilityActions,
             PamConstants.onAccessibilityAction,
             PamConstants.selected,
             PamConstants.checked,
             PamConstants.loading:
            // `<Switch checked>` (Toggle) drives the switch itself, like the
            // Android Switch; it only fed the accessibility state before.
            if key == PamConstants.checked, let switchView = view as? PamVuetifySwitch {
                switchView.isOn = value.boolOrNil() ?? false
            }
            applyAccessibility(view: view, state: nodes[nodeId])
        case PamConstants.testId:
            view.accessibilityIdentifier = value.textOrNil()
        case PamConstants.sharedTransitionTag:
            view.layer.setValue(value.textOrNil(), forKey: "pamSharedTransitionTag")
        case PamConstants.sharedTransitionConfig:
            view.layer.setValue(value.textOrNil(), forKey: "pamSharedTransitionConfig")
        case PamConstants.textColor:
            if let list = view as? PamVirtualListView {
                applyStringRows(list, nodeId: nodeId)
            } else if let color = value.integerOrNil() {
                PamTextColorPolicy.apply(argb: color, to: view)
            }
        case PamConstants.items, PamConstants.sectionItems, PamConstants.listRowHeight:
            if let list = view as? PamVirtualListView {
                applyStringRows(list, nodeId: nodeId)
            }
        case PamConstants.nativeTextColorResource:
            if let color = nativeColor(named: value.textOrNil()) {
                PamTextColorPolicy.apply(color: color, to: view)
            }
        case PamConstants.nativeStateStyles:
            (view as? PamPressButton)?.pamStateStyles = decodeNativeStateStyles(value.textOrNil())
        case PamConstants.textAlign:
            applyTextAlignment(view: view, nodeId: nodeId)
        case PamConstants.fontSize,
             PamConstants.fontWeight,
             PamConstants.fontStyle,
             PamConstants.fontFamily,
             PamConstants.textAllowFontScaling,
             PamConstants.textMaxFontSizeMultiplier,
             PamConstants.textAdjustsFontSizeToFit,
             PamConstants.textMinimumFontScale:
            applyTextSizing(view: view, state: nodes[nodeId])
            applyTextContent(view: view, nodeId: nodeId)
        case PamConstants.textSpans,
             PamConstants.onSpanPress,
             PamConstants.onTextLayout,
             PamConstants.lineHeight,
             PamConstants.letterSpacing,
             PamConstants.textTransform,
             PamConstants.textDecoration,
             PamConstants.numberOfLines,
             PamConstants.textEllipsizeMode,
             PamConstants.fontFeatureSettings,
             PamConstants.textShadowOffsetX,
             PamConstants.textShadowOffsetY,
             PamConstants.textShadowRadius,
             PamConstants.textShadowColor:
            applyTextContent(view: view, nodeId: nodeId)
        case PamConstants.includeFontPadding, PamConstants.listFullSpan,
             PamConstants.listSection, PamConstants.listActiveSection:
            // Android-only metric / laid out by the engine / list sections
            // (applied by syncVirtualList).
            break
        case PamConstants.stickyHeader:
            applyLayout(nodeId)
        case PamConstants.onLayout:
            layoutEvents.queue(nodeId)
        case PamConstants.scrollKeyboardInset, PamConstants.keyboardVerticalOffset:
            configureKeyboardInset(view: view, nodeId: nodeId)
        case PamConstants.blurRadius, PamConstants.filterColorMatrix:
            applyFilter(view: view, nodeId: nodeId)
        case PamConstants.backdropBlurRadius, PamConstants.backdropColorMatrix:
            applyBackdrop(view: view, nodeId: nodeId)
        case PamConstants.shimmerEnabled,
             PamConstants.shimmerGradientColor,
             PamConstants.shimmerDurationMs:
            applyShimmer(view: view, nodeId: nodeId)
        case PamConstants.modalAnimationType:
            (view as? PamModalHost)?.setAnimationType(Int(value.integerOrNil() ?? 1))
        case PamConstants.modalBackdropColor:
            if let color = value.integerOrNil() {
                (view as? PamModalHost)?.setBackdropColor(Int(truncatingIfNeeded: color))
            }
        case PamConstants.modalTransparent:
            (view as? PamModalHost)?.setTransparent(value.boolOrNil() ?? false)
        case PamConstants.modalAllowSwipeDismissal:
            (view as? PamModalHost)?.setAllowSwipeDismissal(value.boolOrNil() ?? false)
        case PamConstants.visible:
            if let modal = view as? PamModalHost {
                modal.setVisible(value.boolOrNil() ?? true)
            } else if let indicator = view as? PamVuetifySpinner {
                indicator.setRequestedVisible(value.boolOrNil() ?? true)
            } else {
                let hidden = !(value.boolOrNil() ?? true)
                // A retained ordinary subtree has the same editor lifecycle
                // as a hidden route. Never end editing on the entire window:
                // another visible subtree may already own its first responder.
                if hidden { view.endEditing(true) }
                view.isHidden = hidden
            }
        case PamConstants.navigationOperation:
            (view as? PamNavigationHost)?.operation = Int(value.integerOrNil() ?? 1)
        case PamConstants.navigationTransition:
            (view as? PamNavigationHost)?.transition = Int(value.integerOrNil() ?? 1)
        case PamConstants.navigationDurationMs:
            (view as? PamNavigationHost)?.duration =
                TimeInterval(value.integerOrNil() ?? 240) / 1_000
        case PamConstants.navigationOrientation:
            (view as? PamNavigationHost)?.navigationOrientation = Int(value.integerOrNil() ?? 1)
        case PamConstants.navigationAutoHideHomeIndicator:
            (view as? PamNavigationHost)?.autoHideHomeIndicator = value.boolOrNil() ?? false
        case PamConstants.navigationTitle:
            (view as? PamNavigationHost)?.screenTitle = value.textOrNil() ?? ""
        case PamConstants.navigationHeaderShown:
            (view as? PamNavigationHost)?.headerShown = value.boolOrNil() ?? false
        case PamConstants.navigationHeaderTransparent:
            (view as? PamNavigationHost)?.headerTransparent = value.boolOrNil() ?? false
        case PamConstants.navigationHeaderBackgroundColor:
            (view as? PamNavigationHost)?.headerBackgroundColor = value.integerOrNil().map(UIColor.init(argb:))
        case PamConstants.navigationHeaderTintColor:
            (view as? PamNavigationHost)?.headerTintColor = value.integerOrNil().map(UIColor.init(argb:))
        case PamConstants.navigationHeaderShadowVisible:
            (view as? PamNavigationHost)?.headerShadowVisible = value.boolOrNil() ?? true
        case PamConstants.navigationHeaderLargeTitleEnabled:
            (view as? PamNavigationHost)?.headerLargeTitleEnabled = value.boolOrNil() ?? false
        case PamConstants.navigationHeaderSearchEnabled,
             PamConstants.navigationHeaderSearchPlaceholder:
            configureNavigationChrome(nodeId: nodeId, view: view)
        case PamConstants.navigationPresentation,
             PamConstants.navigationSheetDetents,
             PamConstants.navigationSheetInitialDetentIndex,
             PamConstants.navigationSheetGrabberVisible,
             PamConstants.navigationSheetCornerRadius,
             PamConstants.navigationSheetExpandsWhenScrolledToEdge:
            configureNavigationPresentation(nodeId: nodeId, view: view)
        case PamConstants.navigationRevision:
            if let host = view as? PamNavigationHost {
                let revision = value.integerOrNil() ?? 0
                if committing {
                    deferredNavigations.removeAll { $0.host === host }
                    deferredNavigations.append((host, revision))
                } else {
                    host.navigate(revision)
                }
            }
        case PamConstants.tabItems,
             PamConstants.tabSelectedIndex,
             PamConstants.tabPosition,
             PamConstants.tabActiveColor,
             PamConstants.tabInactiveColor,
             PamConstants.tabBackgroundColor,
             PamConstants.tabIndicatorColor,
             PamConstants.tabSwipeEnabled,
             PamConstants.tabScrollEnabled:
            configureTabHost(nodeId: nodeId, view: view)
        case PamConstants.canvasCommands:
            (view as? PamVectorCanvas)?.setCommands(value.textOrNil() ?? "[]")
        // Every gesture option re-applies them all: a push that changes only
        // the direction or the full-screen flag must not keep the previous
        // route's gesture.
        case PamConstants.navigationGestureEnabled,
             PamConstants.navigationGestureEdgeWidth,
             PamConstants.navigationGestureThreshold,
             PamConstants.navigationGestureDirection,
             PamConstants.navigationFullScreenGestureEnabled:
            configureGestureNavigation(nodeId: nodeId, view: view)
        case PamConstants.switchTrackColorFalse:
            if let switchView = view as? PamVuetifySwitch {
                switchView.trackOffColor = value.integerOrNil().map { UIColor(argb: $0) }
            }
        case PamConstants.switchTrackColorTrue:
            if let switchView = view as? PamVuetifySwitch {
                switchView.trackOnColor = value.integerOrNil().map { UIColor(argb: $0) }
            }
        case PamConstants.switchThumbColor:
            if let switchView = view as? PamVuetifySwitch {
                switchView.thumbColor = value.integerOrNil().map { UIColor(argb: $0) }
            }
        case PamConstants.modalPresentation:
            (view as? PamModalHost)?.setPresentation(Int(value.integerOrNil() ?? 2))
        case PamConstants.bottomSheetSnapPoints:
            (view as? PamModalHost)?.setBottomSheetSnapPoints(
                decodeBottomSheetSnapPoints(value)
            )
        case PamConstants.bottomSheetIndex:
            (view as? PamModalHost)?.setBottomSheetIndex(Int(value.integerOrNil() ?? 0))
        case PamConstants.bottomSheetDismissible:
            (view as? PamModalHost)?.setBottomSheetDismissible(value.boolOrNil() ?? true)
        case PamConstants.bottomSheetBackdropDismiss:
            (view as? PamModalHost)?.setBottomSheetBackdropDismiss(value.boolOrNil() ?? true)
        case PamConstants.bottomSheetHandleVisible:
            (view as? PamModalHost)?.setBottomSheetHandleVisible(value.boolOrNil() ?? true)
        case PamConstants.bottomSheetDragEnabled:
            (view as? PamModalHost)?.setBottomSheetDragEnabled(value.boolOrNil() ?? true)
        case PamConstants.bottomSheetKeyboardBehavior:
            (view as? PamModalHost)?.setBottomSheetKeyboardBehavior(
                Int(value.integerOrNil() ?? 1)
            )
        case PamConstants.bottomSheetCornerRadius:
            (view as? PamModalHost)?.setBottomSheetCornerRadius(
                CGFloat(value.decimalOrZero())
            )
        case PamConstants.webViewSource: break
        case PamConstants.webViewJavaScriptEnabled: break
        case PamConstants.webViewDomStorageEnabled: break
        case PamConstants.webViewUserAgent: break
        case PamConstants.webViewInjectedJavaScript: break
        case PamConstants.webViewAllowsInlineMedia: break
        case PamConstants.webViewAllowedHosts: break
        case PamConstants.mediaSource:
            if let media = view as? PamMediaView, let state = nodes[nodeId] {
                configureMediaCache(media, state: state)
                // An idle view never starts preparing its source (key order applies the source first).
                media.setIdleSurface(state.properties[PamConstants.mediaIdleSurface]?.boolOrNil() ?? false)
                // Visible autoplay holds the source back until the policy grants it.
                media.setAutoPlayGroup(state.properties[PamConstants.mediaAutoPlayGroup]?.textOrNil() ?? "")
                media.setAutoPlayVisible(CGFloat(state.properties[PamConstants.mediaAutoPlayVisible]?.decimalOrNil() ?? 0))
            }
            (view as? PamMediaView)?.setSource(value.textOrNil() ?? "")
        case PamConstants.mediaType:
            break
        case PamConstants.mediaAutoPlay:
            (view as? PamMediaView)?.setAutoPlay(value.boolOrNil() ?? false)
        case PamConstants.mediaAutoPlayVisible:
            (view as? PamMediaView)?.setAutoPlayVisible(CGFloat(value.decimalOrNil() ?? 0))
        case PamConstants.mediaAutoPlayGroup:
            (view as? PamMediaView)?.setAutoPlayGroup(value.textOrNil() ?? "")
        case PamConstants.mediaControls:
            (view as? PamMediaView)?.setControls(value.boolOrNil() ?? true)
        case PamConstants.mediaLoop:
            (view as? PamMediaView)?.setLoop(value.boolOrNil() ?? false)
        case PamConstants.mediaMuted:
            (view as? PamMediaView)?.setMuted(value.boolOrNil() ?? false)
        case PamConstants.mediaVolume:
            (view as? PamMediaView)?.setVolume(Float(value.decimalOrZero()))
        case PamConstants.mediaCurrentTime:
            (view as? PamMediaView)?.seek(value.decimalOrZero())
        case PamConstants.mediaPlaybackRate:
            (view as? PamMediaView)?.setPlaybackRate(Float(value.decimalOrZero()))
        case PamConstants.mediaKeepAliveWhenCovered:
            (view as? PamMediaView)?.setKeepAliveWhenCovered(value.boolOrNil() ?? false)
        case PamConstants.mediaIdleSurface:
            (view as? PamMediaView)?.setIdleSurface(value.boolOrNil() ?? false)
        case PamConstants.mediaAudioTrack:
            (view as? PamMediaView)?.setAudioTrack(value.textOrNil() ?? "")
        case PamConstants.mediaTextTrack:
            (view as? PamMediaView)?.setTextTrack(value.textOrNil() ?? "")
        case PamConstants.mediaClock:
            view.pamMediaClockRef = value.textOrNil()
            mediaBoundIds.insert(nodeId)
        case PamConstants.mediaClockFormat:
            view.pamMediaClockFormat = Int(value.integerOrNil() ?? Int64(PamMediaClock.elapsed))
        case PamConstants.mediaProgress:
            view.pamMediaProgressRef = value.textOrNil()
            mediaBoundIds.insert(nodeId)
        case PamConstants.clockStartedAt,
             PamConstants.clockEndsAt,
             PamConstants.clockDurationMs,
             PamConstants.clockOffsetMs,
             PamConstants.clockRunning,
             PamConstants.clockFormat,
             PamConstants.progressStartedAt,
             PamConstants.progressDurationMs,
             PamConstants.progressOffsetMs,
             PamConstants.progressRunning,
             PamConstants.revealCharMs,
             PamConstants.revealDurationMs,
             PamConstants.revealKey:
            syncTimeBinding(view: view, nodeId: nodeId)
        case PamConstants.scrollAnimated:
            (view as? PamAnchoredScrollView)?.scrollAnimated = value.boolOrNil() ?? false
        case PamConstants.scrollKeyboardPersistTaps:
            applyKeyboardPersistTaps(view, Int(value.integerOrNil() ?? 0))
        case PamConstants.mediaCachePolicy,
             PamConstants.mediaCacheKey,
             PamConstants.mediaCacheMaxAgeMs,
             PamConstants.mediaCachePinOffline,
             PamConstants.mediaCacheStreaming,
             PamConstants.mediaCacheDownloadWhilePlaying,
             PamConstants.mediaCacheMaxBytes,
             PamConstants.mediaCacheChecksum,
             PamConstants.mediaStartBufferMs,
             PamConstants.mediaThumbnailSource:
            if let media = view as? PamMediaView, let state = nodes[nodeId] {
                configureMediaCache(media, state: state)
                configureMediaThumbnail(media, state: state)
            }
        case PamConstants.mediaCacheTags,
             PamConstants.mediaCachePreloadSeconds,
             PamConstants.mediaResizeWidth,
             PamConstants.mediaResizeHeight,
             PamConstants.mediaPriority:
            break
        case PamConstants.draggable,
             PamConstants.dragData,
             PamConstants.dropEnabled,
             PamConstants.contextMenuItems:
            configureNativeInteraction(nodeId: nodeId, view: view)
        case PamConstants.animationKeyframes,
             PamConstants.animationIterations,
             PamConstants.animationDelayMs,
             PamConstants.animationFillMode,
             PamConstants.animationPlayState,
             PamConstants.animationAutoReverse:
            configureKeyframeAnimation(nodeId: nodeId, view: view)
        case PamConstants.workletProgram,
             PamConstants.workletTarget,
             PamConstants.workletDurationMs,
             PamConstants.workletIterations:
            configureWorkletAnimation(nodeId: nodeId, view: view)
        case PamConstants.refreshing:
            (view as? PamRefreshContainer)?.setRefreshing(value.boolOrNil() ?? false)
        case PamConstants.refreshColors:
            (view as? PamRefreshContainer)?.setColors(value.textOrNil())
        case PamConstants.refreshProgressBackgroundColor:
            if let color = value.integerOrNil() {
                (view as? PamRefreshContainer)?.setProgressBackgroundColor(Int(color))
            }
        case PamConstants.refreshProgressViewOffset:
            (view as? PamRefreshContainer)?.setProgressViewOffset(Float(value.decimalOrZero()))
        case PamConstants.refreshIndicatorSize:
            (view as? PamRefreshContainer)?.setIndicatorSize(Int(value.integerOrNil() ?? 1))
        case PamConstants.scrollIndicatorStyle:
            (view as? UIScrollView)?.indicatorStyle =
                (PamScrollIndicatorStyle(rawValue: Int(value.integerOrNil() ?? 1)) ?? .auto).native
        case PamConstants.scrollHorizontal:
            if let scroll = view as? UIScrollView {
                configureScrollView(scroll, horizontal: value.boolOrNil() ?? false)
            }
        case PamConstants.listHorizontal:
            if let list = view as? PamVirtualListView {
                configureScrollView(list, horizontal: value.boolOrNil() ?? false)
            }
        case PamConstants.listInverted:
            (view as? PamVirtualListView)?.pamInverted = value.boolOrNil() ?? false
        case PamConstants.listFollowEndOnResize:
            (view as? PamVirtualListView)?.pamFollowEndOnResize = value.boolOrNil() ?? true
        case PamConstants.listStackFromEnd:
            if let list = view as? PamVirtualListView {
                list.pamStackFromEnd = value.boolOrNil() ?? false
                syncVirtualList(nodeId)
            }
        case PamConstants.listInitialScrollIndex:
            if let list = view as? PamVirtualListView {
                let index = max(0, Int(value.integerOrNil() ?? 0))
                if list.pamInitialScrollIndex != index || !list.pamInitialScrollIndexApplied {
                    list.pamInitialScrollIndex = index
                    list.pamInitialScrollIndexApplied = false
                    list.pamScrollMoved = false
                }
            }
        case PamConstants.listPrefetch:
            (view as? PamVirtualListView)?.pamPrefetchItems = max(0, Int(value.integerOrNil() ?? 0))
        case PamConstants.listRemoveClippedSubviews:
            (view as? PamVirtualListView)?.pamRemoveClippedSubviews = value.boolOrNil() ?? true
        case PamConstants.scrollEnabled:
            if let scroll = view as? UIScrollView {
                let enabled = value.boolOrNil() ?? true
                scroll.isScrollEnabled = enabled
                if !enabled { scroll.pamStopDeceleration() }
            }
        case PamConstants.showsScrollIndicator:
            if let scroll = view as? UIScrollView {
                let shows = value.boolOrNil() ?? true
                (scroll as? PamAnchoredScrollView)?.pamShowsScrollIndicator = shows
                (scroll as? PamVirtualListView)?.pamShowsScrollIndicator = shows
                let horizontal = (scroll as? PamAnchoredScrollView)?.horizontal
                    ?? (scroll as? PamVirtualListView)?.horizontal
                    ?? false
                applyScrollIndicators(scroll, horizontal: horizontal)
            }
        case PamConstants.scrollContentOffsetX:
            (view as? PamAnchoredScrollView)?.pamRequestedContentOffsetX =
                max(0, CGFloat(value.decimalOrZero()))
        case PamConstants.scrollContentOffsetY:
            (view as? PamAnchoredScrollView)?.pamRequestedContentOffsetY =
                max(0, CGFloat(value.decimalOrZero()))
        case PamConstants.scrollKeyboardDismissMode:
            (view as? UIScrollView)?.keyboardDismissMode =
                keyboardDismissMode(Int(value.integerOrNil() ?? 1))
        case PamConstants.scrollPageTransform:
            if let scroll = view as? PamAnchoredScrollView {
                scroll.pamPageTransformer.setKind(Int(value.integerOrNil() ?? 0), on: scroll)
                scroll.setNeedsLayout()
            }
        case PamConstants.scrollOffsetAnimationMs:
            (view as? PamAnchoredScrollView)?.pamOffsetAnimationMs = Int(min(max(value.integerOrNil() ?? 0, 0), 2_000))
        case PamConstants.scrollPagingEnabled:
            (view as? PamAnchoredScrollView)?.pamPagingEnabled = value.boolOrNil() ?? false
            (view as? PamVirtualListView)?.pamPagingEnabled = value.boolOrNil() ?? false
        case PamConstants.scrollSnapInterval:
            (view as? PamAnchoredScrollView)?.pamSnapInterval =
                max(0, CGFloat(value.decimalOrZero()))
        case PamConstants.scrollDecelerationRate:
            if let scroll = view as? UIScrollView {
                let rate = min(max(value.decimalOrZero(), 0.8), 0.999)
                scroll.decelerationRate = UIScrollView.DecelerationRate(rawValue: CGFloat(rate))
            }
        case PamConstants.scrollAnchorToEnd:
            (view as? PamAnchoredScrollView)?.anchorToEnd = value.boolOrNil() ?? false
        case PamConstants.scrollMaintainVisibleContentPosition:
            (view as? PamAnchoredScrollView)?.maintainVisibleContentPosition =
                value.boolOrNil() ?? false
        case PamConstants.scrollAutoScrollToEndThreshold:
            (view as? PamAnchoredScrollView)?.autoScrollToEndThreshold =
                max(0, CGFloat(value.decimalOrZero()))
        case PamConstants.scrollTargetTestId:
            (view as? PamAnchoredScrollView)?.scrollTargetTestId =
                value.textOrNil() ?? ""
        case PamConstants.scrollTargetOffset:
            (view as? PamAnchoredScrollView)?.scrollTargetOffset =
                CGFloat(value.decimalOrZero())
        case PamConstants.scrollTargetAlignment:
            (view as? PamAnchoredScrollView)?.scrollTargetAlignment =
                min(3, max(1, Int(value.integerOrNil() ?? 1)))
        case PamConstants.pressOpacity:
            (view as? PamPressButton)?.pamPressedOpacity =
                min(1, max(0, CGFloat(value.decimalOrZero())))
        case PamConstants.pressScale:
            (view as? PamPressButton)?.pamPressedScale =
                min(4, max(0.01, CGFloat(value.decimalOrZero())))
        case PamConstants.hitSlop,
             PamConstants.hitSlopLeft,
             PamConstants.hitSlopTop,
             PamConstants.hitSlopRight,
             PamConstants.hitSlopBottom:
            configureHitSlop(view as? PamPressButton, state: nodes[nodeId])
        case PamConstants.drawingColor:
            (view as? PamDrawingCanvas)?.setBrushColor(value.integerOrNil() ?? Int64(UInt32.max))
        case PamConstants.drawingWidth:
            (view as? PamDrawingCanvas)?.setBrushWidth(CGFloat(value.decimalOrZero()))
        case PamConstants.drawingMode:
            (view as? PamDrawingCanvas)?.setDrawingMode(Int(value.integerOrNil() ?? 1))
        case PamConstants.drawingClearRequest:
            (view as? PamDrawingCanvas)?.setClearRequest(Int(value.integerOrNil() ?? 0))
        case PamConstants.drawingUndoRequest:
            (view as? PamDrawingCanvas)?.setUndoRequest(Int(value.integerOrNil() ?? 0))
        case PamConstants.scrollRequest:
            if let scroll = view as? PamAnchoredScrollView {
                scroll.requestScroll()
            } else if let list = view as? PamVirtualListView {
                requestVirtualListScroll(list, nodeId: nodeId)
            }
        // Reserved properties are forwarded through NativePropertyView above.
        case PamConstants.drawerOpen,
             PamConstants.drawerType,
             PamConstants.drawerPosition,
             PamConstants.drawerWidth,
             PamConstants.drawerOverlayColor,
             PamConstants.drawerSwipeEnabled,
             PamConstants.drawerSwipeEdgeWidth,
             PamConstants.drawerSwipeMinDistance,
             PamConstants.drawerKeyboardDismissMode,
             PamConstants.drawerHideStatusBarOnOpen,
             PamConstants.drawerStatusBarAnimation,
             PamConstants.drawerPermanentBreakpoint:
            break
        case PamConstants.layoutDirection:
            view.semanticContentAttribute = value.integerOrNil() == 2
                ? .forceRightToLeft
                : .forceLeftToRight
        case PamConstants.gestureType,
             PamConstants.gestureEnabled,
             PamConstants.gestureMinPointers,
             PamConstants.gestureMaxPointers,
             PamConstants.gestureDirection,
             PamConstants.gestureComposition,
             PamConstants.gestureMinDistance,
             PamConstants.gestureMinDurationMs,
             PamConstants.gestureNativeTransform,
             PamConstants.gestureNativeMinScale,
             PamConstants.gestureNativeMaxScale,
             PamConstants.gestureNativeTranslationLimitX,
             PamConstants.gestureNativeResetOnEnd,
             PamConstants.gestureNativeFocalZoom,
             PamConstants.gestureNativeBounds,
             PamConstants.gestureNativeContentAspect:
            installEvents(for: nodeId)
        case PamConstants.gestureNativeResetKey:
            if let child = nativeTransformTarget(nodeId) {
                motion.takeOverTransform(nodeId: Int64(child.tag), view: child)
                PamMotionTarget.setTransform(PamMotionTransform(), on: child)
            }
            installEvents(for: nodeId)
        case PamConstants.hostProperties:
            nativeViews.update(view: view, properties: value.propertiesOrNil() ?? [:])
        case PamConstants.pointerEvents:
            applyPointerEvents(view, mode: Int(value.integerOrNil() ?? Int64(PamPointerEvents.auto)))
        case PamConstants.activityAnimating:
            (view as? PamVuetifySpinner)?.setAnimating(value.boolOrNil() ?? true)
        case PamConstants.activityHidesWhenStopped:
            (view as? PamVuetifySpinner)?.setHidesWhenStopped(value.boolOrNil() ?? true)
        case PamConstants.activitySize:
            (view as? PamVuetifySpinner)?.setSize(
                CGFloat(value.decimalOrNil() ?? value.integerOrNil().map { Double($0) } ?? Double(PamVuetifySpinner.defaultSize))
            )
        case PamConstants.progressColor:
            if let color = value.integerOrNil() {
                (view as? PamVuetifySpinner)?.setColor(UIColor(argb: color))
            }
        case PamMotionKeys.pressRetentionLeft,
             PamMotionKeys.pressRetentionTop,
             PamMotionKeys.pressRetentionRight,
             PamMotionKeys.pressRetentionBottom:
            configurePressRetention(view as? PamPressButton, state: nodes[nodeId])
        default:
            break
        }
    }

    /// RN `keyboardShouldPersistTaps` on a scroll view or list (property 538).
    private func applyKeyboardPersistTaps(_ view: UIView, _ value: Int) {
        if let scroll = view as? PamAnchoredScrollView {
            scroll.pamKeyboardTaps = PamKeyboardTapController.install(
                value, on: scroll, current: scroll.pamKeyboardTaps
            )
        } else if let list = view as? PamVirtualListView {
            list.pamKeyboardTaps = PamKeyboardTapController.install(
                value, on: list, current: list.pamKeyboardTaps
            )
        }
    }

    private func resetProperty(view: UIView, nodeId: Int64, key: Int, state: NodeState) {
        (view as? NativePropertyView)?.applyProtocolProperty(key: key, value: nil)
        switch key {
        // A removed value (a class toggled off) goes back to its default
        // through the declared transition, like any other change; re-adding
        // it before a frame continues from where the view still is.
        case PamConstants.zIndex:
            view.layer.zPosition = 0
            dirtyStackingParents.insert(state.parent)
        case PamConstants.opacity:
            if !motion.animateTransition(nodeId: nodeId, view: view, property: .opacity, target: 1) {
                view.alpha = 1
            }
        case PamConstants.translationX
            where motion.animateTransition(nodeId: nodeId, view: view, property: .translateX, target: 0):
            break
        case PamConstants.translationY
            where motion.animateTransition(nodeId: nodeId, view: view, property: .translateY, target: 0):
            break
        case PamConstants.scaleX
            where motion.animateTransition(nodeId: nodeId, view: view, property: .scaleX, target: 1):
            break
        case PamConstants.scaleY
            where motion.animateTransition(nodeId: nodeId, view: view, property: .scaleY, target: 1):
            break
        case PamConstants.rotation
            where motion.animateTransition(nodeId: nodeId, view: view, property: .rotate, target: 0):
            break
        case PamConstants.translationX,
             PamConstants.translationY,
             PamConstants.translationXPercent,
             PamConstants.translationYPercent,
             PamConstants.scaleX,
             PamConstants.scaleY,
             PamConstants.rotation,
             PamConstants.transformOriginX,
             PamConstants.transformOriginY:
            applyTransform(view: view, nodeId: nodeId)
        case PamConstants.borderLeftColor,
             PamConstants.borderTopColor,
             PamConstants.borderRightColor,
             PamConstants.borderBottomColor,
             PamConstants.backgroundGradient,
             PamConstants.borderGradient,
             PamConstants.borderTopLeftRadius,
             PamConstants.borderTopRightRadius,
             PamConstants.borderBottomRightRadius,
             PamConstants.borderBottomLeftRadius:
            applyBorder(view: view, nodeId: nodeId)
            applyBoxShadow(view: view, nodeId: nodeId)
        case PamConstants.boxShadows:
            applyBoxShadow(view: view, nodeId: nodeId)
            applyBorder(view: view, nodeId: nodeId)
        case PamConstants.text,
             PamConstants.textSpans,
             PamConstants.onSpanPress,
             PamConstants.onTextLayout,
             PamConstants.lineHeight,
             PamConstants.letterSpacing,
             PamConstants.textTransform,
             PamConstants.textDecoration,
             PamConstants.numberOfLines,
             PamConstants.textEllipsizeMode,
             PamConstants.fontFeatureSettings,
             PamConstants.textShadowOffsetX,
             PamConstants.textShadowOffsetY,
             PamConstants.textShadowRadius,
             PamConstants.textShadowColor:
            if key == PamConstants.text { (view as? UILabel)?.text = nil }
            applyTextContent(view: view, nodeId: nodeId)
        case PamConstants.stickyHeader:
            applyLayout(nodeId)
        case PamConstants.onLayout:
            layoutEvents.forget(nodeId)
        case PamConstants.scrollKeyboardInset, PamConstants.keyboardVerticalOffset:
            configureKeyboardInset(view: view, nodeId: nodeId)
        case PamConstants.blurRadius, PamConstants.filterColorMatrix:
            applyFilter(view: view, nodeId: nodeId)
        case PamConstants.backdropBlurRadius, PamConstants.backdropColorMatrix:
            applyBackdrop(view: view, nodeId: nodeId)
        case PamConstants.shimmerEnabled,
             PamConstants.shimmerGradientColor,
             PamConstants.shimmerDurationMs:
            applyShimmer(view: view, nodeId: nodeId)
        case PamConstants.modalAnimationType:
            (view as? PamModalHost)?.setAnimationType(1)
        case PamConstants.modalBackdropColor:
            (view as? PamModalHost)?.setBackdropColor(0x5200_0000)
        case PamConstants.modalTransparent:
            (view as? PamModalHost)?.setTransparent(false)
        case PamConstants.modalAllowSwipeDismissal:
            (view as? PamModalHost)?.setAllowSwipeDismissal(false)
        case PamConstants.backgroundColor:
            if PamViewEffects.of(view, create: false)?.setBackgroundColor(nil) != true {
                view.backgroundColor = .clear
            }
        case PamConstants.nativeBackgroundColorResource:
            view.backgroundColor = .clear
        case PamConstants.keyboardType, PamConstants.inputMode, PamConstants.inputEditable,
             PamConstants.inputShowSoftInputOnFocus:
            applyInputKeyboard(view: view, nodeId: nodeId)
        case PamConstants.autoFocus:
            (view as? (any PamTextInputHost))?.autoFocusRequested = false
        case PamConstants.onKeyDown, PamConstants.captureKeys, PamConstants.focusable,
             PamConstants.focusGroup, PamConstants.focusRing, PamConstants.onFocus, PamConstants.onBlur:
            refreshTVFocus(view: view, nodeId: nodeId)
        case PamConstants.blocksNavigationGesture:
            view.pamBlocksNavigationGesture = false
        case PamConstants.height:
            (view as? PamMultilineInputField)?.growsWithContent = true
        case PamConstants.secure:
            applyInputSecurity(view: view, nodeId: nodeId)
        case PamConstants.maxLength:
            (view as? (any PamTextInputHost))?.maximumLength = nil
        case PamConstants.inputSubmitBehavior:
            (view as? (any PamTextInputHost))?.submitBehavior = defaultSubmitBehavior(view)
        case PamConstants.placeholder:
            (view as? (any PamTextInputHost))?.placeholderText = nil
        case PamConstants.placeholderColor:
            (view as? (any PamTextInputHost))?.placeholderColor = nil
        case PamConstants.inputCursorColor, PamConstants.selectionColor:
            applyInputTint(view: view, nodeId: nodeId)
            (view as? PamTextView)?.tintColor = nil
        case PamConstants.inputCaretHidden:
            (view as? (any PamTextInputHost))?.caretHidden = false
        case PamConstants.inputContextMenuHidden:
            (view as? (any PamTextInputHost))?.contextMenuHidden = false
        case PamConstants.inputSelectTextOnFocus:
            (view as? (any PamTextInputHost))?.selectTextOnFocus = false
        case PamConstants.multiline, PamConstants.inputMinLines, PamConstants.inputTextAlignVertical,
             PamConstants.inputScrollEnabled:
            applyInputLayoutTraits(view: view, nodeId: nodeId)
        case PamConstants.inputDebounceMs, PamConstants.inputSyncMode:
            applyInputSync(nodeId: nodeId)
        case PamConstants.textSelectable:
            (view as? PamTextView)?.isSelectable = false
        case PamConstants.textDataDetectorType:
            (view as? PamTextView)?.dataDetectorType = 1
        case PamConstants.inputAutoCorrect, PamConstants.inputAutoCapitalize:
            applyInputTextTraits(view: view, nodeId: nodeId)
        case PamConstants.autoComplete, PamConstants.returnKeyType:
            applyInputCompletion(view: view, nodeId: nodeId)
        case PamConstants.inputSelectionStart, PamConstants.inputSelectionEnd:
            applyInputSelection(view: view, nodeId: nodeId)
        case PamConstants.nativeStateStyles:
            (view as? PamPressButton)?.pamStateStyles = [:]
        case PamConstants.tintColor:
            (view as? PamRefreshContainer)?.setTint(nil)
            (imageView(for: view) as? PamImageView)?.pamTintColor = nil
        case PamConstants.imageFit:
            imageView(for: view)?.contentMode = .scaleAspectFill
            (view as? PamMediaView)?.setResizeMode(1)
        case PamConstants.borderColor,
             PamConstants.nativeBorderColorResource,
             PamConstants.borderWidth,
             PamConstants.borderStyle,
             PamConstants.borderLeftWidth,
             PamConstants.borderTopWidth,
             PamConstants.borderRightWidth,
             PamConstants.borderBottomWidth:
            applyBorder(view: view, nodeId: nodeId)
            applyLeafPadding(view: view, nodeId: nodeId)
        case PamConstants.padding,
             PamConstants.paddingHorizontal,
             PamConstants.paddingVertical,
             PamConstants.paddingLeft,
             PamConstants.paddingTop,
             PamConstants.paddingRight,
             PamConstants.paddingBottom:
            applyLeafPadding(view: view, nodeId: nodeId)
        case PamConstants.borderRadius:
            applyBorder(view: view, nodeId: nodeId)
            applyBoxShadow(view: view, nodeId: nodeId)
        case PamConstants.elevation:
            applyBoxShadow(view: view, nodeId: nodeId)
        case PamConstants.textAlign:
            applyTextAlignment(view: view, nodeId: nodeId)
        case PamConstants.shadowOffsetX,
             PamConstants.shadowOffsetY,
             PamConstants.shadowBlurRadius,
             PamConstants.shadowSpreadRadius,
             PamConstants.shadowColor:
            applyBoxShadow(view: view, nodeId: nodeId)
        case PamConstants.overflow:
            applyBorder(view: view, nodeId: nodeId)
        case PamConstants.fontSize,
             PamConstants.fontWeight,
             PamConstants.fontStyle,
             PamConstants.fontFamily,
             PamConstants.textAllowFontScaling,
             PamConstants.textMaxFontSizeMultiplier,
             PamConstants.textAdjustsFontSizeToFit,
             PamConstants.textMinimumFontScale:
            applyTextSizing(view: view, state: state)
            applyTextContent(view: view, nodeId: nodeId)
        case PamConstants.accessibilityLabel:
            view.accessibilityLabel = nil
            applyAccessibility(view: view, state: state)
        case PamConstants.accessibilityHint:
            view.accessibilityHint = nil
        case PamConstants.accessibilityRole,
             PamConstants.accessible,
             PamConstants.accessibilityLiveRegion,
             PamConstants.accessibilityImportance,
             PamConstants.accessibilityExpanded,
             PamConstants.accessibilityBusy,
             PamConstants.accessibilitySelected,
             PamConstants.accessibilityCheckedState,
             PamConstants.accessibilityValueMin,
             PamConstants.accessibilityValueMax,
             PamConstants.accessibilityValueNow,
             PamConstants.accessibilityValueText,
             PamConstants.accessibilityActions,
             PamConstants.onAccessibilityAction,
             PamConstants.selected,
             PamConstants.checked,
             PamConstants.loading:
            if key == PamConstants.checked, let switchView = view as? PamVuetifySwitch {
                switchView.isOn = false
            }
            applyAccessibility(view: view, state: state)
        case PamConstants.layoutDirection:
            view.semanticContentAttribute = .unspecified
        case PamConstants.visible:
            if let modal = view as? PamModalHost {
                modal.setVisible(true)
            } else if let indicator = view as? PamVuetifySpinner {
                indicator.setRequestedVisible(true)
            } else {
                view.isHidden = false
            }
        case PamConstants.sharedTransitionTag:
            view.layer.setValue(nil, forKey: "pamSharedTransitionTag")
        case PamConstants.sharedTransitionConfig:
            view.layer.setValue(nil, forKey: "pamSharedTransitionConfig")
        case PamConstants.navigationOperation:
            (view as? PamNavigationHost)?.operation = 1
        case PamConstants.navigationTransition:
            (view as? PamNavigationHost)?.transition = 1
        case PamConstants.navigationDurationMs:
            (view as? PamNavigationHost)?.duration = 0.24
        case PamConstants.navigationOrientation:
            (view as? PamNavigationHost)?.navigationOrientation = 1
        case PamConstants.navigationAutoHideHomeIndicator:
            (view as? PamNavigationHost)?.autoHideHomeIndicator = false
        case PamConstants.navigationRevision:
            break
        // Every gesture option re-applies them all: a push that changes only
        // the direction or the full-screen flag must not keep the previous
        // route's gesture.
        case PamConstants.navigationGestureEnabled,
             PamConstants.navigationGestureEdgeWidth,
             PamConstants.navigationGestureThreshold,
             PamConstants.navigationGestureDirection,
             PamConstants.navigationFullScreenGestureEnabled:
            configureGestureNavigation(nodeId: nodeId, view: view)
        case PamConstants.modalPresentation:
            (view as? PamModalHost)?.setPresentation(2)
        case PamConstants.bottomSheetSnapPoints:
            (view as? PamModalHost)?.setBottomSheetSnapPoints([0.5, 0.9])
        case PamConstants.bottomSheetIndex:
            (view as? PamModalHost)?.setBottomSheetIndex(0)
        case PamConstants.bottomSheetDismissible:
            (view as? PamModalHost)?.setBottomSheetDismissible(true)
        case PamConstants.bottomSheetBackdropDismiss:
            (view as? PamModalHost)?.setBottomSheetBackdropDismiss(true)
        case PamConstants.bottomSheetHandleVisible:
            (view as? PamModalHost)?.setBottomSheetHandleVisible(true)
        case PamConstants.bottomSheetDragEnabled:
            (view as? PamModalHost)?.setBottomSheetDragEnabled(true)
        case PamConstants.bottomSheetKeyboardBehavior:
            (view as? PamModalHost)?.setBottomSheetKeyboardBehavior(1)
        case PamConstants.bottomSheetCornerRadius:
            (view as? PamModalHost)?.setBottomSheetCornerRadius(20)
        case PamConstants.webViewSource: break
        case PamConstants.webViewJavaScriptEnabled: break
        case PamConstants.webViewDomStorageEnabled: break
        case PamConstants.webViewUserAgent: break
        case PamConstants.webViewInjectedJavaScript: break
        case PamConstants.webViewAllowsInlineMedia: break
        case PamConstants.webViewAllowedHosts: break
        case PamConstants.mediaSource:
            (view as? PamMediaView)?.setSource("")
        case PamConstants.mediaType:
            break
        case PamConstants.mediaAutoPlay:
            (view as? PamMediaView)?.setAutoPlay(false)
        case PamConstants.mediaAutoPlayVisible:
            (view as? PamMediaView)?.setAutoPlayVisible(0)
        case PamConstants.mediaAutoPlayGroup:
            (view as? PamMediaView)?.setAutoPlayGroup("")
        case PamConstants.mediaControls:
            (view as? PamMediaView)?.setControls(true)
        case PamConstants.mediaLoop:
            (view as? PamMediaView)?.setLoop(false)
        case PamConstants.mediaMuted:
            (view as? PamMediaView)?.setMuted(false)
        case PamConstants.mediaVolume:
            (view as? PamMediaView)?.setVolume(1)
        case PamConstants.mediaCurrentTime:
            (view as? PamMediaView)?.seek(0)
        case PamConstants.mediaPlaybackRate:
            (view as? PamMediaView)?.setPlaybackRate(1)
        case PamConstants.mediaKeepAliveWhenCovered:
            (view as? PamMediaView)?.setKeepAliveWhenCovered(false)
        case PamConstants.mediaIdleSurface:
            (view as? PamMediaView)?.setIdleSurface(false)
        case PamConstants.mediaAudioTrack:
            (view as? PamMediaView)?.setAudioTrack("")
        case PamConstants.mediaTextTrack:
            (view as? PamMediaView)?.setTextTrack("")
        case PamConstants.mediaClock:
            view.pamMediaClockRef = nil
            if state.properties[PamConstants.mediaProgress] == nil { mediaBoundIds.remove(nodeId) }
        case PamConstants.mediaClockFormat:
            view.pamMediaClockFormat = PamMediaClock.elapsed
        case PamConstants.mediaProgress:
            view.pamMediaProgressRef = nil
            view.transform = .identity
            if state.properties[PamConstants.mediaClock] == nil { mediaBoundIds.remove(nodeId) }
        case PamConstants.clockStartedAt,
             PamConstants.clockEndsAt,
             PamConstants.clockDurationMs,
             PamConstants.clockOffsetMs,
             PamConstants.clockRunning,
             PamConstants.clockFormat,
             PamConstants.progressStartedAt,
             PamConstants.progressDurationMs,
             PamConstants.progressOffsetMs,
             PamConstants.progressRunning,
             PamConstants.revealCharMs,
             PamConstants.revealDurationMs,
             PamConstants.revealKey:
            syncTimeBinding(view: view, nodeId: nodeId)
        case PamConstants.scrollAnimated:
            (view as? PamAnchoredScrollView)?.scrollAnimated = false
        case PamConstants.scrollKeyboardPersistTaps:
            applyKeyboardPersistTaps(view, PamKeyboardPersistTaps.none)
        case PamConstants.mediaCachePolicy,
             PamConstants.mediaCacheKey,
             PamConstants.mediaCacheMaxAgeMs,
             PamConstants.mediaCachePinOffline,
             PamConstants.mediaCacheStreaming,
             PamConstants.mediaCacheDownloadWhilePlaying,
             PamConstants.mediaCacheMaxBytes,
             PamConstants.mediaCacheChecksum,
             PamConstants.mediaStartBufferMs,
             PamConstants.mediaThumbnailSource:
            if let media = view as? PamMediaView {
                configureMediaCache(media, state: state)
                configureMediaThumbnail(media, state: state)
            }
        case PamConstants.mediaCacheTags,
             PamConstants.mediaCachePreloadSeconds,
             PamConstants.mediaResizeWidth,
             PamConstants.mediaResizeHeight,
             PamConstants.mediaPriority:
            break
        case PamConstants.draggable,
             PamConstants.dragData,
             PamConstants.dropEnabled,
             PamConstants.contextMenuItems:
            configureNativeInteraction(nodeId: nodeId, view: view)
        case PamConstants.animationKeyframes,
             PamConstants.animationIterations,
             PamConstants.animationDelayMs,
             PamConstants.animationFillMode,
             PamConstants.animationPlayState,
             PamConstants.animationAutoReverse:
            view.layer.removeAnimation(forKey: "pam.keyframes")
            animationDelegates[nodeId] = nil
        case PamConstants.workletProgram,
             PamConstants.workletTarget,
             PamConstants.workletDurationMs,
             PamConstants.workletIterations:
            workletAnimators.removeValue(forKey: nodeId)?.stop()
        case PamConstants.refreshing:
            (view as? PamRefreshContainer)?.setRefreshing(false)
        case PamConstants.refreshColors:
            (view as? PamRefreshContainer)?.setColors(nil)
        case PamConstants.refreshProgressBackgroundColor:
            (view as? PamRefreshContainer)?.setProgressBackgroundColor(nil)
        case PamConstants.refreshProgressViewOffset:
            (view as? PamRefreshContainer)?.setProgressViewOffset(0)
        case PamConstants.refreshIndicatorSize:
            (view as? PamRefreshContainer)?.setIndicatorSize(1)
        case PamConstants.scrollHorizontal:
            if let scroll = view as? UIScrollView {
                configureScrollView(scroll, horizontal: false)
            }
        case PamConstants.listHorizontal:
            if let list = view as? PamVirtualListView {
                configureScrollView(list, horizontal: false)
            }
        case PamConstants.listInverted:
            (view as? PamVirtualListView)?.pamInverted = false
        case PamConstants.listFollowEndOnResize:
            (view as? PamVirtualListView)?.pamFollowEndOnResize = true
        case PamConstants.listStackFromEnd:
            if let list = view as? PamVirtualListView {
                list.pamStackFromEnd = false
                syncVirtualList(nodeId)
            }
        case PamConstants.listInitialScrollIndex:
            (view as? PamVirtualListView)?.pamInitialScrollIndex = 0
        case PamConstants.listPrefetch:
            (view as? PamVirtualListView)?.pamPrefetchItems = 0
        case PamConstants.items, PamConstants.sectionItems, PamConstants.listRowHeight, PamConstants.textColor:
            if let list = view as? PamVirtualListView {
                applyStringRows(list, nodeId: nodeId)
            }
        case PamConstants.listRemoveClippedSubviews:
            (view as? PamVirtualListView)?.pamRemoveClippedSubviews = true
        case PamConstants.scrollEnabled:
            (view as? UIScrollView)?.isScrollEnabled = true
        case PamConstants.showsScrollIndicator:
            if let scroll = view as? UIScrollView {
                (scroll as? PamAnchoredScrollView)?.pamShowsScrollIndicator = true
                (scroll as? PamVirtualListView)?.pamShowsScrollIndicator = true
                let horizontal = (scroll as? PamAnchoredScrollView)?.horizontal
                    ?? (scroll as? PamVirtualListView)?.horizontal
                    ?? false
                applyScrollIndicators(scroll, horizontal: horizontal)
            }
        case PamConstants.scrollContentOffsetX:
            (view as? PamAnchoredScrollView)?.pamRequestedContentOffsetX = nil
        case PamConstants.scrollContentOffsetY:
            (view as? PamAnchoredScrollView)?.pamRequestedContentOffsetY = nil
        case PamConstants.scrollKeyboardDismissMode:
            (view as? UIScrollView)?.keyboardDismissMode = .none
        case PamConstants.scrollIndicatorStyle:
            (view as? UIScrollView)?.indicatorStyle = PamScrollIndicatorStyle.auto.native
        case PamConstants.scrollPageTransform:
            if let scroll = view as? PamAnchoredScrollView {
                scroll.pamPageTransformer.setKind(PamPageTransformKind.none.rawValue, on: scroll)
            }
        case PamConstants.scrollOffsetAnimationMs:
            (view as? PamAnchoredScrollView)?.pamOffsetAnimationMs = 0
        case PamConstants.scrollPagingEnabled:
            (view as? PamAnchoredScrollView)?.pamPagingEnabled = false
            (view as? PamVirtualListView)?.pamPagingEnabled = false
        case PamConstants.scrollSnapInterval:
            (view as? PamAnchoredScrollView)?.pamSnapInterval = 0
        case PamConstants.scrollDecelerationRate:
            (view as? UIScrollView)?.decelerationRate = .normal
        case PamConstants.scrollAnchorToEnd:
            (view as? PamAnchoredScrollView)?.anchorToEnd = false
        case PamConstants.scrollMaintainVisibleContentPosition:
            (view as? PamAnchoredScrollView)?.maintainVisibleContentPosition = false
        case PamConstants.scrollAutoScrollToEndThreshold:
            (view as? PamAnchoredScrollView)?.autoScrollToEndThreshold = 24
        case PamConstants.scrollTargetTestId:
            (view as? PamAnchoredScrollView)?.scrollTargetTestId = ""
        case PamConstants.scrollTargetOffset:
            (view as? PamAnchoredScrollView)?.scrollTargetOffset = -1
        case PamConstants.scrollTargetAlignment:
            (view as? PamAnchoredScrollView)?.scrollTargetAlignment = 1
        case PamConstants.pressOpacity:
            (view as? PamPressButton)?.pamPressedOpacity = 0.72
        case PamConstants.pressScale:
            (view as? PamPressButton)?.pamPressedScale = 1
        case PamConstants.hitSlop,
             PamConstants.hitSlopLeft,
             PamConstants.hitSlopTop,
             PamConstants.hitSlopRight,
             PamConstants.hitSlopBottom:
            configureHitSlop(view as? PamPressButton, state: state)
        case PamConstants.drawingColor:
            (view as? PamDrawingCanvas)?.setBrushColor(Int64(UInt32.max))
        case PamConstants.drawingWidth:
            (view as? PamDrawingCanvas)?.setBrushWidth(6)
        case PamConstants.drawingMode:
            (view as? PamDrawingCanvas)?.setDrawingMode(1)
        case PamConstants.drawingClearRequest:
            (view as? PamDrawingCanvas)?.setClearRequest(0)
        case PamConstants.drawingUndoRequest:
            (view as? PamDrawingCanvas)?.setUndoRequest(0)
        case PamConstants.scrollRequest:
            break
        case PamConstants.drawerOpen:
            break
        case PamConstants.pointerEvents:
            applyPointerEvents(view, mode: PamPointerEvents.auto)
        case PamConstants.activityAnimating:
            (view as? PamVuetifySpinner)?.setAnimating(true)
        case PamConstants.activityHidesWhenStopped:
            (view as? PamVuetifySpinner)?.setHidesWhenStopped(true)
        case PamConstants.activitySize:
            (view as? PamVuetifySpinner)?.setSize(PamVuetifySpinner.defaultSize)
        case PamConstants.progressColor:
            (view as? PamVuetifySpinner)?.setColor(nil)
        case PamMotionKeys.pressRetentionLeft,
             PamMotionKeys.pressRetentionTop,
             PamMotionKeys.pressRetentionRight,
             PamMotionKeys.pressRetentionBottom:
            configurePressRetention(view as? PamPressButton, state: state)
        default:
            break
        }
    }

    /// Corner radii, borders (per-side widths/colors, dashed, gradient ring),
    /// background gradients, CSS box-shadows and overflow clipping.
    private func paintSpec(for state: NodeState) -> PamPaintSpec {
        let properties = state.properties
        var spec = PamPaintSpec()
        let uniformRadius = max(0, properties[PamConstants.borderRadius]?.pamNumber ?? 0)
        func radius(_ key: Int) -> CGFloat {
            CGFloat(max(0, properties[key]?.pamNumber ?? uniformRadius))
        }
        spec.radii = PamCornerRadii(
            topLeft: radius(PamConstants.borderTopLeftRadius),
            topRight: radius(PamConstants.borderTopRightRadius),
            bottomRight: radius(PamConstants.borderBottomRightRadius),
            bottomLeft: radius(PamConstants.borderBottomLeftRadius)
        )
        let uniformWidth = properties[PamConstants.borderWidth]?.pamNumber ?? 0
        func width(_ key: Int) -> CGFloat {
            CGFloat(max(0, properties[key]?.pamNumber ?? uniformWidth))
        }
        spec.borderWidths = [
            width(PamConstants.borderLeftWidth),
            width(PamConstants.borderTopWidth),
            width(PamConstants.borderRightWidth),
            width(PamConstants.borderBottomWidth),
        ]
        let baseColor = nativeColor(
            named: properties[PamConstants.nativeBorderColorResource]?.textOrNil()
        ).map(PamARGB.from) ?? properties[PamConstants.borderColor]?.integerOrNil() ?? 0
        func color(_ key: Int) -> Int64 {
            properties[key]?.integerOrNil() ?? baseColor
        }
        spec.borderColors = [
            color(PamConstants.borderLeftColor),
            color(PamConstants.borderTopColor),
            color(PamConstants.borderRightColor),
            color(PamConstants.borderBottomColor),
        ]
        spec.borderStyle = Int(properties[PamConstants.borderStyle]?.integerOrNil() ?? 1)
        let imageHost = state.kind == .image || state.kind == .imageBackground || state.kind == .drawingCanvas
        if !imageHost {
            spec.gradients = PamGradientLayer.parse(properties[PamConstants.backgroundGradient]?.textOrNil())
            if spec.hasBorder {
                spec.borderGradient = PamGradientLayer.parse(
                    properties[PamConstants.borderGradient]?.textOrNil()
                ).first
            }
        }
        if let list = properties[PamConstants.boxShadows]?.textOrNil(), !list.isEmpty {
            spec.shadows = PamBoxShadow.parse(list)
        } else if let shadowColor = properties[PamConstants.shadowColor]?.integerOrNil() {
            spec.shadows = [PamBoxShadow(
                offsetX: CGFloat(properties[PamConstants.shadowOffsetX]?.pamNumber ?? 0),
                offsetY: CGFloat(properties[PamConstants.shadowOffsetY]?.pamNumber ?? 0),
                blurRadius: CGFloat(max(0, properties[PamConstants.shadowBlurRadius]?.pamNumber ?? 0)),
                spreadRadius: CGFloat(properties[PamConstants.shadowSpreadRadius]?.pamNumber ?? 0),
                color: shadowColor
            )]
        }
        spec.clips = properties[PamConstants.overflow]?.integerOrNil() == 2
        spec.clipsContent = state.kind == .image && !spec.radii.isZero
        return spec
    }

    /// Leaf padding (Android `applyLeafPadding`): the engine lays out flex
    /// children inside the padding box, but text and input content has no
    /// child frame, so those views inset their own content by the authored
    /// padding plus the border widths (Yoga's padding box).
    private func applyLeafPadding(view: UIView, nodeId: Int64) {
        guard view is PamTextView || view is PamInputField || view is PamMultilineInputField || view is PamContentScrollView else { return }
        let insets = nodes[nodeId].map { Self.leafContentInsets($0.properties) } ?? .zero
        switch view {
        case let scroll as PamContentScrollView: scroll.setContentPadding(insets)
        case let text as PamTextView: text.contentInsets = insets
        case let field as PamInputField: field.contentInsets = insets
        case let field as PamMultilineInputField: field.contentInsets = insets
        default: break
        }
    }

    static func leafContentInsets(_ properties: [Int: PropValue]) -> UIEdgeInsets {
        func number(_ key: Int) -> Double? { properties[key]?.pamNumber }
        let all = number(PamConstants.padding) ?? 0
        let horizontal = number(PamConstants.paddingHorizontal) ?? all
        let vertical = number(PamConstants.paddingVertical) ?? all
        let border = max(0, number(PamConstants.borderWidth) ?? 0)
        func edge(_ padding: Int, _ fallback: Double, _ borderKey: Int) -> CGFloat {
            CGFloat(max(0, number(padding) ?? fallback) + max(0, number(borderKey) ?? border))
        }
        return UIEdgeInsets(
            top: edge(PamConstants.paddingTop, vertical, PamConstants.borderTopWidth),
            left: edge(PamConstants.paddingLeft, horizontal, PamConstants.borderLeftWidth),
            bottom: edge(PamConstants.paddingBottom, vertical, PamConstants.borderBottomWidth),
            right: edge(PamConstants.paddingRight, horizontal, PamConstants.borderRightWidth)
        )
    }

    private func applyBorder(view: UIView, nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        let spec = paintSpec(for: state)
        let plain = spec.radii.isZero && !spec.hasBorder && spec.gradients.isEmpty
            && spec.shadows.isEmpty && !spec.clips && !spec.clipsContent
        guard let effects = PamViewEffects.of(view, create: !plain) else {
            if view.layer.borderWidth != 0 { view.layer.borderWidth = 0 }
            return
        }
        effects.apply(spec)
    }

    /// Material `elevation` without a CSS shadow; CSS shadows are painted by
    /// `PamViewEffects` (multiple, inset, spread, clipped views).
    private func applyBoxShadow(view: UIView, nodeId: Int64) {
        guard let state = nodes[nodeId] else {
            view.layer.shadowColor = nil
            view.layer.shadowOpacity = 0
            view.layer.shadowPath = nil
            return
        }
        if state.properties[PamConstants.boxShadows] != nil || state.properties[PamConstants.shadowColor] != nil {
            view.layer.shadowColor = nil
            view.layer.shadowOpacity = 0
            view.layer.shadowPath = nil
            return
        }
        let elevation = max(
            0,
            CGFloat(state.properties[PamConstants.elevation]?.decimalOrNil() ?? 0)
        )
        PamMaterialElevation.apply(
            elevation,
            to: view.layer,
            bounds: view.bounds,
            cornerRadius: view.layer.cornerRadius
        )
    }

    /// 1 left, 2 center, 3 right, 4 justify (React Native defaults when unset).
    private func textAlignmentValue(_ state: NodeState) -> Int {
        if let authored = state.properties[PamConstants.textAlign]?.integerOrNil() {
            return min(4, max(1, Int(authored)))
        }
        guard let parent = nodes[state.parent] else { return 1 }
        let hasAllocatedWidth =
            state.properties[PamConstants.width] != nil
            || state.properties[PamConstants.minWidth] != nil
            || (state.properties[PamConstants.flexGrow]?.decimalOrNil() ?? 0) > 0
        if hasAllocatedWidth { return 1 }
        let defaultDirection: Int64 = parent.kind == .row ? 2 : 1
        let direction = parent.properties[PamConstants.flexDirection]?.integerOrNil()
            ?? defaultDirection
        let parentIsColumn = direction == 1 || direction == 3
        let alignment: Int64
        if parentIsColumn {
            let authoredSelf = state.properties[PamConstants.alignSelf]?.integerOrNil()
            alignment = authoredSelf == 4 || authoredSelf == nil
                ? parent.properties[PamConstants.alignItems]?.integerOrNil() ?? 4
                : authoredSelf!
        } else {
            alignment = parent.properties[PamConstants.justifyContent]?.integerOrNil() ?? 1
        }
        // Parent-driven: the box moves, its wrapped lines stay left (RN/Yoga).
        switch alignment {
        case 2: return 5
        case 3: return 6
        default: return 1
        }
    }

    private func applyTextAlignment(view: UIView, nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        if let text = view as? PamTextView {
            applyTextContent(view: text, nodeId: nodeId)
            return
        }
        let alignment: NSTextAlignment = switch textAlignmentValue(state) {
        case 2, 5: .center
        case 3, 6: .right
        case 4: .justified
        default: .left
        }
        if let label = view as? UILabel {
            label.textAlignment = alignment
        } else if let field = view as? (any PamTextInputHost) {
            field.textAlignment = alignment
        }
    }

    /// Native time primitives (Android `syncTimeBinding`): `clock*` (Text),
    /// `progress*` (any view) and `reveal*` (Text) follow PHP's values frame
    /// by frame in `PamTimeBinding`, with no render per tick.
    private func syncTimeBinding(view: UIView, nodeId: Int64) {
        guard let properties = nodes[nodeId]?.properties else { return }
        func millis(_ key: Int) -> Int64? {
            guard let value = properties[key] else { return nil }
            if let integer = value.integerOrNil() { return integer }
            if let decimal = value.decimalOrNil(), decimal.isFinite { return Int64(max(-9e15, min(9e15, decimal))) }
            return nil
        }
        func running(_ key: Int) -> Bool { properties[key]?.boolOrNil() ?? true }
        let clockStart = millis(PamConstants.clockStartedAt)
        let clockEnd = millis(PamConstants.clockEndsAt)
        let clockDuration = millis(PamConstants.clockDurationMs)
        let clockOffset = millis(PamConstants.clockOffsetMs)
        var clock: PamClockSpec?
        if view is UILabel, clockStart != nil || clockEnd != nil || clockDuration != nil || clockOffset != nil {
            clock = PamClockSpec(
                source: PamTimeSource(startedAt: clockStart, offsetMs: clockOffset ?? 0, running: running(PamConstants.clockRunning)),
                durationMs: clockDuration,
                endsAt: clockEnd,
                format: Int(millis(PamConstants.clockFormat) ?? Int64(PamClockFormat.minutesSeconds))
            )
        }
        let progressStart = millis(PamConstants.progressStartedAt)
        let progressDuration = millis(PamConstants.progressDurationMs)
        var progress: PamProgressSpec?
        if progressStart != nil || progressDuration != nil {
            progress = PamProgressSpec(
                source: PamTimeSource(
                    startedAt: progressStart,
                    offsetMs: millis(PamConstants.progressOffsetMs) ?? 0,
                    running: running(PamConstants.progressRunning)
                ),
                durationMs: progressDuration ?? 0
            )
        }
        let revealChar = millis(PamConstants.revealCharMs) ?? 0
        let revealDuration = millis(PamConstants.revealDurationMs) ?? 0
        var reveal: PamRevealSpec?
        if view is PamTextView, revealChar > 0 || revealDuration > 0 {
            reveal = PamRevealSpec(charMs: revealChar, durationMs: revealDuration, key: properties[PamConstants.revealKey]?.textOrNil())
        }
        PamTimeBinding.sync(view, clock: clock, progress: progress, reveal: reveal)
    }

    /// Builds the `PamTextView` content from the node: the exact inputs the
    /// engine measurer (`PamTextMeasurer`) received for this box.
    private func applyTextContent(view: UIView, nodeId: Int64) {
        guard let textView = view as? PamTextView, let state = nodes[nodeId] else { return }
        let properties = state.properties
        var style = PamTextStyle()
        style.fontFamily = properties[PamConstants.fontFamily]?.textOrNil()
        style.fontSize = CGFloat(max(1, properties[PamConstants.fontSize]?.pamNumber ?? 14))
        style.fontScale = PamTextEnvironment.effectiveScale(
            allowsScaling: properties[PamConstants.textAllowFontScaling]?.boolOrNil() ?? true,
            maximumMultiplier: properties[PamConstants.textMaxFontSizeMultiplier]?.pamNumber ?? 0
        )
        style.fontWeight = Int(min(1000, max(1, properties[PamConstants.fontWeight]?.pamInteger ?? 400)))
        style.italic = properties[PamConstants.fontStyle]?.integerOrNil() == 2
        style.letterSpacing = CGFloat(properties[PamConstants.letterSpacing]?.pamNumber ?? 0)
        style.lineHeight = CGFloat(max(0, properties[PamConstants.lineHeight]?.pamNumber ?? 0))
        style.textTransform = Int(properties[PamConstants.textTransform]?.integerOrNil() ?? 1)
        style.maxLines = Int(max(0, properties[PamConstants.numberOfLines]?.pamInteger ?? 0))
        style.fontFeatures = properties[PamConstants.fontFeatureSettings]?.textOrNil()
        style.decoration = Int(properties[PamConstants.textDecoration]?.integerOrNil() ?? 1)
        var options = PamTextDrawOptions()
        options.alignment = textAlignmentValue(state)
        options.ellipsize = Int(properties[PamConstants.textEllipsizeMode]?.integerOrNil() ?? 1)
        options.shadowOffset = CGSize(
            width: properties[PamConstants.textShadowOffsetX]?.pamNumber ?? 0,
            height: properties[PamConstants.textShadowOffsetY]?.pamNumber ?? 0
        )
        options.shadowRadius = CGFloat(max(0, properties[PamConstants.textShadowRadius]?.pamNumber ?? 0))
        options.shadowColor = properties[PamConstants.textShadowColor]?.integerOrNil() ?? 0
        options.adjustsFontSizeToFit = properties[PamConstants.textAdjustsFontSizeToFit]?.boolOrNil() ?? false
        options.minimumFontScale = CGFloat(properties[PamConstants.textMinimumFontScale]?.pamNumber ?? 0.01)
        textView.pamContent = PamTextContent(
            text: properties[PamConstants.text]?.textOrNil() ?? "",
            spans: properties[PamConstants.textSpans]?.textOrNil(),
            style: style,
            options: options
        )
        textView.onSpanPress = properties[PamConstants.onSpanPress] != nil
            ? { [weak self] slot in
                self?.dispatchEvent(nodeId, EventKind.spanPress.rawValue, Data(String(slot).utf8))
            }
            : nil
        textView.onTextLayout = properties[PamConstants.onTextLayout] != nil
            ? { [weak self] report in
                let widths = report.lineWidths.map { String(format: "%.2f", locale: Locale(identifier: "en_US_POSIX"), Double($0)) }
                let payload = (try? WireMap.encode([
                    "lines": .integer(Int64(report.lines)),
                    "visibleLines": .integer(Int64(report.visibleLines)),
                    "truncated": .flag(report.truncated),
                    "width": .decimal(Double(report.width)),
                    "height": .decimal(Double(report.height)),
                    "lineWidths": .text("[" + widths.joined(separator: ",") + "]"),
                ])) ?? Data()
                self?.dispatchEvent(nodeId, EventKind.textLayout.rawValue, payload)
            }
            : nil
    }

    /// Re-resolves every text node after the device text scale changed.
    func refreshTextScale() {
        guard Thread.isMainThread else {
            DispatchQueue.main.async { [weak self] in self?.refreshTextScale() }
            return
        }
        // The relayout that follows re-measures every row: each ScrollView
        // and list keeps the row under its leading edge (a pixel offset would
        // move the reader as the rows above it grow). Re-applied after each
        // commit with layouts for a moment (the relayout and PHP's re-render
        // with the new fontScale arrive separately).
        if !pendingScrollAnchorsOnce {
            let anchors = captureScrollAnchors()
            if !anchors.isEmpty {
                pendingScrollAnchors = anchors
                pendingScrollAnchorsDeadline = CACurrentMediaTime() + Self.textScaleAnchorWindow
            }
        }
        for (id, view) in views where view is PamTextView {
            applyTextContent(view: view, nodeId: id)
        }
    }

    /// CSS `filter`: images blur/recolor their bitmap; other views report the
    /// effect once (no public per-view filter API on iOS).
    private func applyFilter(view: UIView, nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        let sigma = CGFloat(max(0, state.properties[PamConstants.blurRadius]?.pamNumber ?? 0))
        let matrix = PamImageFilter.colorMatrix(state.properties[PamConstants.filterColorMatrix]?.textOrNil())
        if let image = view as? PamImageView {
            image.pamFilter = PamImageFilter(blurSigma: sigma, matrix: matrix)
            return
        }
        if let value = state.properties[PamConstants.filterColorMatrix] {
            PamUnsupportedEffects.report(key: PamConstants.filterColorMatrix, value: value)
        }
        if let value = state.properties[PamConstants.blurRadius] {
            PamUnsupportedEffects.report(key: PamConstants.blurRadius, value: value)
        }
    }

    private func applyBackdrop(view: UIView, nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        let radius = CGFloat(max(0, state.properties[PamConstants.backdropBlurRadius]?.pamNumber ?? 0))
        if radius > 0 {
            PamViewEffects.of(view)?.setBackdrop(radius: radius)
        } else {
            PamViewEffects.of(view, create: false)?.setBackdrop(radius: 0)
        }
        if let value = state.properties[PamConstants.backdropColorMatrix] {
            PamUnsupportedEffects.report(key: PamConstants.backdropColorMatrix, value: value)
        }
    }

    private func applyShimmer(view: UIView, nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        let enabled = state.properties[PamConstants.shimmerEnabled]?.boolOrNil() ?? false
        if enabled {
            PamViewEffects.of(view)?.setShimmer(
                enabled: true,
                color: state.properties[PamConstants.shimmerGradientColor]?.integerOrNil() ?? 0x59FF_FFFF,
                durationMs: state.properties[PamConstants.shimmerDurationMs]?.pamInteger ?? 1_200
            )
        } else {
            PamViewEffects.of(view, create: false)?.setShimmer(enabled: false, color: 0, durationMs: 0)
        }
    }

    private func configureKeyboardInset(view: UIView, nodeId: Int64) {
        let enabled = nodes[nodeId]?.properties[PamConstants.scrollKeyboardInset]?.boolOrNil() ?? false
        if enabled, let scroll = view as? UIScrollView {
            let observer = keyboardInsetObservers[nodeId] ?? PamKeyboardInsetObserver(scrollView: scroll)
            keyboardInsetObservers[nodeId] = observer
            observer.extraInset = CGFloat(
                nodes[nodeId]?.properties[PamConstants.keyboardVerticalOffset]?.decimalOrNil() ?? 0
            )
        } else {
            keyboardInsetObservers.removeValue(forKey: nodeId)?.reset()
        }
    }

    private func applyTextSizing(view: UIView, state: NodeState?) {
        guard let state else { return }
        let baseSize = CGFloat(
            state.properties[PamConstants.fontSize]?.decimalOrNil() ?? 14
        )
        let numericWeight = Int(
            state.properties[PamConstants.fontWeight]?.integerOrNil() ?? 400
        )
        // Same resolution as Text drawing/measurement: asset fonts, React
        // Native file conventions, installed families, then the system font.
        let baseFont = PamFontResolver.shared.font(
            family: state.properties[PamConstants.fontFamily]?.textOrNil(),
            size: baseSize,
            weight: numericWeight,
            italic: state.properties[PamConstants.fontStyle]?.integerOrNil() == 2
        )

        let allowsScaling =
            state.properties[PamConstants.textAllowFontScaling]?.boolOrNil() ?? true
        let maximumMultiplier =
            state.properties[PamConstants.textMaxFontSizeMultiplier]?.decimalOrNil() ?? 0
        let font = PamTextScalePolicy.font(
            baseFont: baseFont,
            allowsScaling: allowsScaling,
            maximumMultiplier: maximumMultiplier,
            compatibleWith: view.traitCollection
        )

        let adjustsToFit =
            state.properties[PamConstants.textAdjustsFontSizeToFit]?.boolOrNil() ?? false
        let minimumScale = max(
            0,
            min(
                1,
                CGFloat(
                    state.properties[PamConstants.textMinimumFontScale]?.decimalOrNil() ?? 0
                )
            )
        )
        if let label = view as? UILabel {
            label.font = font
            label.adjustsFontForContentSizeCategory = allowsScaling
            label.adjustsFontSizeToFitWidth = adjustsToFit
            label.minimumScaleFactor = minimumScale
        } else if let button = view as? UIButton {
            button.titleLabel?.font = font
            button.titleLabel?.adjustsFontForContentSizeCategory = allowsScaling
            button.titleLabel?.adjustsFontSizeToFitWidth = adjustsToFit
            button.titleLabel?.minimumScaleFactor = minimumScale
        } else if let field = view as? UITextField {
            field.font = font
            field.adjustsFontForContentSizeCategory = allowsScaling
            field.adjustsFontSizeToFitWidth = adjustsToFit
            field.minimumFontSize = adjustsToFit ? baseSize * minimumScale : 0
        } else if let textView = view as? UITextView {
            textView.font = font
            textView.adjustsFontForContentSizeCategory = allowsScaling
        }
    }

    /// Android `inputSubmitBehavior`: a multiline box inserts a newline
    /// unless authored otherwise.
    private func defaultSubmitBehavior(_ view: UIView) -> PamInputSubmitBehavior {
        view is PamMultilineInputField ? .newline : .blurAndSubmit
    }

    private static let textFieldTraits = UITextField().accessibilityTraits
    private static let textViewTraits = UITextView().accessibilityTraits

    static func inputBaseTraits(_ view: UIView) -> UIAccessibilityTraits {
        view is UITextView ? textViewTraits : textFieldTraits
    }

    private func applyAccessibility(view: UIView, state: NodeState?) {
        guard let state else { return }
        let role = Int(
            state.properties[PamConstants.accessibilityRole]?.integerOrNil() ?? 1
        )
        let importance = Int(
            state.properties[PamConstants.accessibilityImportance]?.integerOrNil() ?? 1
        )
        let explicitlyAccessible =
            state.properties[PamConstants.accessible]?.boolOrNil()

        // Text inputs keep UIKit's own traits (text entry, editing state) and
        // stay accessibility elements like Android's EditText: without them
        // VoiceOver and UI tests cannot find the field that has the keyboard.
        let textInput = view is UITextField || view is UITextView
        var traits: UIAccessibilityTraits = textInput ? Self.inputBaseTraits(view) : []
        switch role {
        case 2, 5, 8, 11, 19, 25, 29:
            traits.insert(.button)
        case 4:
            traits.insert(.image)
        case 6, 23:
            traits.insert(.adjustable)
        case 10:
            traits.insert(.header)
        case 13:
            traits.insert(.link)
        case 18, 28:
            traits.insert(.updatesFrequently)
        case 22:
            traits.insert(.searchField)
        case 27:
            traits.insert(.staticText)
        default:
            break
        }

        let selected =
            state.properties[PamConstants.selected]?.boolOrNil() == true
        let checkedState = Int(
            state.properties[PamConstants.accessibilityCheckedState]?.integerOrNil() ?? 0
        )
        if selected || checkedState == 2 {
            traits.insert(.selected)
        }
        // accessibilitySelected overrides the trait without the visual state.
        if let announced = state.properties[PamConstants.accessibilitySelected]?.boolOrNil() {
            if announced { traits.insert(.selected) } else { traits.remove(.selected) }
        }
        if state.properties[PamConstants.enabled]?.boolOrNil() == false {
            traits.insert(.notEnabled)
        }
        if state.properties[PamConstants.accessibilityBusy]?.boolOrNil() == true ||
            state.properties[PamConstants.loading]?.boolOrNil() == true ||
            Int(state.properties[PamConstants.accessibilityLiveRegion]?.integerOrNil() ?? 1) != 1 {
            traits.insert(.updatesFrequently)
        }

        // A Pressable/Button is a button by default, as UIKit makes it without
        // accessibility props and Android announces a clickable view.
        let pressable = view is PamPressButton
        if pressable && role == 1 {
            traits.insert(.button)
        }

        // UIKit computes an input's traits on every read (the editing state
        // marks the field that has the keyboard); assigning them freezes that.
        if !textInput || !traits.subtracting(Self.inputBaseTraits(view)).isEmpty {
            view.accessibilityTraits = traits
        }
        let ownLabel = state.properties[PamConstants.accessibilityLabel]?.textOrNil()
        let element = Self.accessibilityElementPolicy(
            role: role,
            importance: importance,
            explicitlyAccessible: explicitlyAccessible,
            textInput: textInput,
            pressable: pressable,
            groupsChildren: Self.groupsAccessibilityChildren(view),
            labelled: ownLabel?.isEmpty == false
        )
        view.isAccessibilityElement = element.isElement
        if let containerType = element.containerType {
            view.accessibilityContainerType = containerType
        } else if Self.groupsAccessibilityChildren(view) {
            view.accessibilityContainerType = .none
        }
        view.accessibilityElementsHidden = importance == 4

        let liveRegion = Int(
            state.properties[PamConstants.accessibilityLiveRegion]?.integerOrNil() ?? 1
        )
        if liveRegion == 2 || liveRegion == 3 {
            liveRegions[state.id, default: PamLiveRegion()].assertive = liveRegion == 3
        } else if liveRegions[state.id] != nil {
            liveRegions[state.id] = nil
        }

        // VoiceOver's swipe up/down on an adjustable node arrives as the
        // `increment`/`decrement` accessibility action (Android: scroll
        // forward/backward), without declaring them in accessibilityActions.
        if let adjustable = view as? PamAccessibilityAdjustable {
            let nodeId = state.id
            adjustable.pamAccessibilityAdjust =
                role == 6 && state.properties[PamConstants.onAccessibilityAction] != nil
                ? { [weak self] increment in
                    guard let self,
                          self.nodes[nodeId]?.properties[PamConstants.onAccessibilityAction] != nil
                    else { return }
                    self.dispatchEvent(
                        nodeId,
                        EventKind.accessibilityAction.rawValue,
                        Data(PamRenderer.adjustableActionName(increment: increment).utf8)
                    )
                }
                : nil
        }

        let explicitValue =
            state.properties[PamConstants.accessibilityValueText]?.textOrNil()
        let maximum =
            state.properties[PamConstants.accessibilityValueMax]?.decimalOrNil()
        let current =
            state.properties[PamConstants.accessibilityValueNow]?.decimalOrNil()
        var values: [String] = []
        if let explicitValue, !explicitValue.isEmpty {
            values.append(explicitValue)
        } else if let maximum, let current {
            values.append(
                "\(accessibilityNumber(current)) / \(accessibilityNumber(maximum))"
            )
        }
        if checkedState != 0 {
            values.append(
                checkedState == 2 ? "Checked" :
                    (checkedState == 3 ? "Mixed" : "Unchecked")
            )
        }
        if let expanded =
            state.properties[PamConstants.accessibilityExpanded]?.boolOrNil() {
            values.append(expanded ? "Expanded" : "Collapsed")
        }
        if state.properties[PamConstants.accessibilityBusy]?.boolOrNil() == true ||
            state.properties[PamConstants.loading]?.boolOrNil() == true {
            values.append("Loading")
        }
        view.accessibilityValue = values.isEmpty ? nil : values.joined(separator: ", ")

        let actions = accessibilityActions(
            state.properties[PamConstants.accessibilityActions]?.textOrNil()
        )
        if !actions.isEmpty,
           state.properties[PamConstants.onAccessibilityAction] != nil {
            view.isAccessibilityElement = true
            view.accessibilityCustomActions = actions.map { action in
                UIAccessibilityCustomAction(name: action.label) { [weak self] _ in
                    guard let self,
                          self.nodes[state.id]?.properties[
                            PamConstants.onAccessibilityAction
                          ] != nil else {
                        return false
                    }
                    self.dispatchEvent(
                        state.id,
                        EventKind.accessibilityAction.rawValue,
                        Data(action.name.utf8)
                    )
                    return true
                }
            }
        } else {
            view.accessibilityCustomActions = nil
        }
    }

    /// Whether a node is one VoiceOver element and, when it is not, how it
    /// groups its children. Android's TalkBack reaches the children of any
    /// non-focusable ViewGroup; UIKit hides everything below an element, so
    /// container roles (alert, menu, menubar, radiogroup, tablist, toolbar,
    /// grid, list) and label-less header/text/listitem/summary views that
    /// hold children stay containers instead of silent single elements.
    static func accessibilityElementPolicy(
        role: Int,
        importance: Int,
        explicitlyAccessible: Bool?,
        textInput: Bool,
        pressable: Bool,
        groupsChildren: Bool,
        labelled: Bool
    ) -> (isElement: Bool, containerType: UIAccessibilityContainerType?) {
        let containerType = groupsChildren && !pressable && !textInput
            ? accessibilityContainerType(role: role)
            : nil
        if let explicitlyAccessible {
            return (explicitlyAccessible, explicitlyAccessible ? nil : containerType)
        }
        if textInput {
            return (importance != 3, nil)
        }
        // RN `Pressable` is `accessible` by default, whatever its role.
        if pressable {
            return (importance != 3 && importance != 4, nil)
        }
        if containerType != nil {
            return (false, containerType)
        }
        if groupsChildren, !labelled, [10, 24, 27, 33].contains(role) {
            return (false, nil)
        }
        return (role != 1 && role != 17 && role != 34 && importance != 3, nil)
    }

    static func accessibilityContainerType(role: Int) -> UIAccessibilityContainerType? {
        switch role {
        case 32:
            return .list
        case 7, 14, 15, 20, 26, 30, 31:
            return .semanticGroup
        default:
            return nil
        }
    }

    /// Views that lay out child nodes (as opposed to text, image or control leaves).
    static func groupsAccessibilityChildren(_ view: UIView) -> Bool {
        view is PamContainerView || view is PamSafeAreaView || view is UIScrollView
    }

    static func adjustableActionName(increment: Bool) -> String {
        increment ? "increment" : "decrement"
    }

    /// What VoiceOver announces for a live region: its own label, else the
    /// visible labels and texts of its content (as TalkBack reads the
    /// region's subtree).
    static func liveRegionText(_ view: UIView) -> String {
        if let own = view.accessibilityLabel, !own.isEmpty { return own }
        // A Text node's string lives in UILabel.text (PamTextView draws it
        // itself); UILabel only derives accessibilityLabel from it when the
        // accessibility runtime is loaded, so read it directly.
        if let label = view as? UILabel { return label.text ?? "" }
        return PamPressButton.contentAccessibilityLabel(of: view) ?? ""
    }

    /// VoiceOver turned on: what the live regions show now was never heard
    /// and is not news, so it counts as announced (TalkBack drops live
    /// region events while it is off, too). Only later changes are read.
    /// Called from `voiceOverStatusDidChangeNotification`; no work while off.
    func liveRegionAnnouncementsDidChange() {
        guard !liveRegions.isEmpty, liveRegionAnnouncementsEnabled() else { return }
        for id in liveRegions.keys.sorted() {
            guard let view = views[id], Self.isAccessibilityVisible(view) else { continue }
            liveRegions[id]?.announced = Self.liveRegionText(view)
        }
    }

    private static func isAccessibilityVisible(_ view: UIView) -> Bool {
        guard view.window != nil else { return false }
        var current: UIView? = view
        while let candidate = current {
            if candidate.isHidden || candidate.alpha <= 0.01 || candidate.accessibilityElementsHidden {
                return false
            }
            current = candidate.superview
        }
        return true
    }

    /// VoiceOver counterpart of Android live regions: a visible polite or
    /// assertive region whose spoken content changed (it appeared with
    /// content, or its label or a descendant's text changed) is announced
    /// once. Polite queues behind current speech; assertive interrupts it.
    /// Nothing runs while VoiceOver is off.
    private func announceLiveRegions() {
        guard liveRegionAnnouncementsEnabled() else { return }
        for id in liveRegions.keys.sorted() {
            guard let region = liveRegions[id] else { continue }
            guard nodes[id] != nil else {
                liveRegions[id] = nil
                continue
            }
            // A recycled list cell keeps what was announced for its row.
            guard let view = views[id] else { continue }
            guard Self.isAccessibilityVisible(view) else { continue }
            let text = Self.liveRegionText(view)
            guard text != region.announced else { continue }
            liveRegions[id]?.announced = text
            guard !text.isEmpty else { continue }
            liveRegionAnnouncer(NSAttributedString(
                string: text,
                attributes: [.accessibilitySpeechQueueAnnouncement: !region.assertive]
            ))
        }
    }

    private func accessibilityActions(_ encoded: String?) -> [AccessibilityActionSpec] {
        guard let encoded,
              encoded.utf8.count <= 4_096,
              let data = encoded.data(using: .utf8),
              let values = try? JSONSerialization.jsonObject(with: data) as? [[String: Any]],
              (1...8).contains(values.count) else {
            return []
        }
        var names = Set<String>()
        var actions: [AccessibilityActionSpec] = []
        for value in values {
            guard value.count == 2,
                  let name = value["name"] as? String,
                  let label = value["label"] as? String,
                  name.range(
                    of: "^[a-z][a-z0-9._-]{0,63}$",
                    options: .regularExpression
                  ) != nil,
                  !label.isEmpty,
                  label.utf8.count <= 128,
                  names.insert(name).inserted else {
                return []
            }
            actions.append(AccessibilityActionSpec(name: name, label: label))
        }
        return actions
    }

    private func accessibilityNumber(_ value: Double) -> String {
        if value.rounded() == value {
            return String(Int64(value))
        }
        var text = String(format: "%.2f", value)
        while text.last == "0" {
            text.removeLast()
        }
        if text.last == "." {
            text.removeLast()
        }
        return text
    }

    private func configureScrollView(_ scroll: UIScrollView, horizontal: Bool) {
        (scroll as? PamAnchoredScrollView)?.horizontal = horizontal
        if let list = scroll as? PamVirtualListView {
            list.horizontal = horizontal
            if list.pamInverted { list.transform = list.pamInvertedTransform }
        }
        scroll.alwaysBounceVertical = !horizontal
        scroll.alwaysBounceHorizontal = horizontal
        applyScrollIndicators(scroll, horizontal: horizontal)
        scroll.isDirectionalLockEnabled = true
    }

    /// `showsScrollIndicator` resolved against the axis (Android
    /// `setShowsScrollIndicator`): only the primary axis ever shows one.
    private func applyScrollIndicators(_ scroll: UIScrollView, horizontal: Bool) {
        let shows = (scroll as? PamAnchoredScrollView)?.pamShowsScrollIndicator
            ?? (scroll as? PamVirtualListView)?.pamShowsScrollIndicator
            ?? true
        scroll.showsHorizontalScrollIndicator = shows && horizontal
        scroll.showsVerticalScrollIndicator = shows && !horizontal
    }

    /// Lists take their axis from `ListHorizontal`; `ScrollHorizontal` is
    /// still honoured for older bundles.
    private func listIsHorizontal(_ state: NodeState?) -> Bool {
        guard let properties = state?.properties else { return false }
        return properties[PamConstants.listHorizontal]?.boolOrNil()
            ?? properties[PamConstants.scrollHorizontal]?.boolOrNil()
            ?? false
    }

    /// RN `keyboardDismissMode` wire values (Android `KEYBOARD_DISMISS_*`):
    /// 1 none, 2 on-drag, 3 interactive.
    private func keyboardDismissMode(_ value: Int) -> UIScrollView.KeyboardDismissMode {
        switch value {
        case 2: return .onDrag
        case 3: return .interactive
        default: return .none
        }
    }

    /// Inverted lists mirror every cell back (`pamInverted`), composed with
    /// the cell's own transform so a flipped list still animates its rows.
    private func invertedCellTransform(parent: Int64) -> CGAffineTransform {
        guard let list = views[parent] as? PamVirtualListView, list.pamInverted else { return .identity }
        return list.pamInvertedTransform
    }

    private func syncInvertedCells(_ list: PamVirtualListView, cellIds: [Int64]) {
        let flip = list.pamInvertedTransform
        for cellId in cellIds {
            guard let view = views[cellId], view.superview === list,
                  let state = nodes[cellId] else { continue }
            if state.properties[PamConstants.translationX] != nil
                || state.properties[PamConstants.translationY] != nil
                || state.properties[PamConstants.scaleX] != nil
                || state.properties[PamConstants.scaleY] != nil
                || state.properties[PamConstants.rotation] != nil
                || hasSizeDependentTransform(state) {
                applyTransform(view: view, nodeId: cellId)
            } else if view.transform != flip {
                view.transform = flip
            }
        }
    }

    private func decodeBottomSheetSnapPoints(_ value: PropValue) -> [CGFloat] {
        guard let data = value.bytesOrNil(), data.count >= 2 else {
            return [0.5, 0.9]
        }
        let bytes = [UInt8](data)
        let count = Int(bytes[0]) | Int(bytes[1]) << 8
        if count == 0, bytes.count == 2 {
            return []  // Dynamic sizing: the sheet fits its content.
        }
        guard count >= 1, count <= 16, bytes.count == 2 + count * 8 else {
            return [0.5, 0.9]
        }
        return (0..<count).map { index in
            let offset = 2 + index * 8
            var bits: UInt64 = 0
            for byteIndex in 0..<8 {
                bits |= UInt64(bytes[offset + byteIndex]) << UInt64(byteIndex * 8)
            }
            return CGFloat(Double(bitPattern: bits))
        }
    }

    private func configureNativeInteraction(nodeId: Int64, view: UIView) {
        interactionBridges.removeValue(forKey: nodeId)?.detach()
        guard let state = nodes[nodeId] else { return }
        let keys = [
            PamConstants.draggable,
            PamConstants.dragData,
            PamConstants.dropEnabled,
            PamConstants.contextMenuItems,
            PamConstants.onDragStart,
            PamConstants.onDragEnd,
            PamConstants.onDrop,
            PamConstants.onMenuAction,
        ]
        guard keys.contains(where: { state.properties[$0] != nil }) else { return }
        let menuItems: [PamInteractionBridge.MenuItem]
        if let data = state.properties[PamConstants.contextMenuItems]?.bytesOrNil(),
           let values = try? JSONSerialization.jsonObject(with: data) as? [[String: Any]] {
            menuItems = values.prefix(64).compactMap { item in
                guard let id = item["id"] as? String,
                      let title = item["title"] as? String else { return nil }
                return PamInteractionBridge.MenuItem(
                    id: id,
                    title: title,
                    destructive: item["destructive"] as? Bool ?? false,
                    disabled: item["disabled"] as? Bool ?? false
                )
            }
        } else {
            menuItems = []
        }
        let bridge = PamInteractionBridge(
            view: view,
            draggable: state.properties[PamConstants.draggable]?.boolOrNil() ?? false,
            dragData: state.properties[PamConstants.dragData]?.textOrNil() ?? "",
            dropEnabled: state.properties[PamConstants.dropEnabled]?.boolOrNil() ?? false,
            menuItems: menuItems,
            onDragStart: state.properties[PamConstants.onDragStart] != nil ? {
                [weak self] in self?.dispatchEvent(nodeId, EventKind.dragStart.rawValue, Data())
            } : nil,
            onDragEnd: state.properties[PamConstants.onDragEnd] != nil ? {
                [weak self] in self?.dispatchEvent(nodeId, EventKind.dragEnd.rawValue, Data())
            } : nil,
            onDrop: state.properties[PamConstants.onDrop] != nil ? { [weak self] data in
                let payload = (try? WireMap.encode(["data": .text(data)])) ?? Data()
                self?.dispatchEvent(nodeId, EventKind.drop.rawValue, payload)
            } : nil,
            onMenuAction: state.properties[PamConstants.onMenuAction] != nil ? {
                [weak self] id in
                let payload = (try? WireMap.encode(["id": .text(id)])) ?? Data()
                self?.dispatchEvent(nodeId, EventKind.menuAction.rawValue, payload)
            } : nil
        )
        interactionBridges[nodeId] = bridge
    }

    private func configureGestureNavigation(nodeId: Int64, view: UIView) {
        guard let navigation = view as? PamNavigationHost,
              let state = nodes[nodeId] else { return }
        navigation.setGestureNavigation(
            enabled: state.properties[PamConstants.navigationGestureEnabled]?.boolOrNil() ?? true,
            edgeWidth: CGFloat(
                state.properties[PamConstants.navigationGestureEdgeWidth]?.decimalOrNil() ?? 24
            ),
            threshold: CGFloat(
                state.properties[PamConstants.navigationGestureThreshold]?.decimalOrNil() ?? 0.35
            ),
            direction: Int(state.properties[PamConstants.navigationGestureDirection]?.integerOrNil() ?? 1),
            fullScreen: state.properties[PamConstants.navigationFullScreenGestureEnabled]?.boolOrNil() ?? false,
            onPop: state.properties[PamConstants.onNavigationGesturePop] != nil ? {
                [weak self] in
                self?.dispatchEvent(
                    nodeId,
                    EventKind.navigationGesturePop.rawValue,
                    Data()
                )
            } : nil,
            onTransitionEnd: state.properties[PamConstants.onAnimationComplete] != nil ? {
                [weak self] in
                self?.dispatchEvent(nodeId, EventKind.animationComplete.rawValue, Data())
            } : nil,
            onGestureStart: state.properties[PamConstants.onGestureBegin] != nil ? {
                [weak self] in
                self?.dispatchEvent(nodeId, EventKind.gestureBegin.rawValue, Data())
            } : nil,
            onGestureEnd: state.properties[PamConstants.onGestureEnd] != nil ? {
                [weak self] in
                self?.dispatchEvent(nodeId, EventKind.gestureEnd.rawValue, Data())
            } : nil,
            onGestureCancel: state.properties[PamConstants.onGestureCancel] != nil ? {
                [weak self] in
                self?.dispatchEvent(nodeId, EventKind.gestureCancel.rawValue, Data())
            } : nil
        )
    }

    private func configureNavigationChrome(nodeId: Int64, view: UIView) {
        guard let navigation = view as? PamNavigationHost,
              let state = nodes[nodeId] else { return }
        navigation.headerSearchEnabled = state.properties[PamConstants.navigationHeaderSearchEnabled]?.boolOrNil() ?? false
        navigation.headerSearchPlaceholder = state.properties[PamConstants.navigationHeaderSearchPlaceholder]?.textOrNil() ?? "Search"
        navigation.onSearchChange = state.properties[PamConstants.onChange] != nil ? { [weak self] text in
            self?.dispatchEvent(nodeId, EventKind.change.rawValue, Data(text.utf8))
        } : nil
    }

    private func configureNavigationPresentation(nodeId: Int64, view: UIView) {
        guard let navigation = view as? PamNavigationHost,
              let state = nodes[nodeId] else { return }
        navigation.screenPresentation = Int(state.properties[PamConstants.navigationPresentation]?.integerOrNil() ?? 1)
        navigation.sheetDetents = (state.properties[PamConstants.navigationSheetDetents]?.textOrNil() ?? "1")
            .split(separator: ",")
            .compactMap { Double($0) }
            .map { CGFloat($0) }
        navigation.sheetInitialDetentIndex = Int(state.properties[PamConstants.navigationSheetInitialDetentIndex]?.integerOrNil() ?? 1)
        navigation.sheetGrabberVisible = state.properties[PamConstants.navigationSheetGrabberVisible]?.boolOrNil() ?? false
        navigation.sheetCornerRadius = CGFloat(state.properties[PamConstants.navigationSheetCornerRadius]?.decimalOrNil() ?? 0)
        navigation.sheetExpandsWhenScrolledToEdge = state.properties[PamConstants.navigationSheetExpandsWhenScrolledToEdge]?.boolOrNil() ?? true
    }

    private func configureTabHost(nodeId: Int64, view: UIView) {
        guard let tabs = view as? PamTabHost, let state = nodes[nodeId] else { return }
        tabs.configure(
            encodedItems: state.properties[PamConstants.tabItems]?.textOrNil() ?? "[]",
            selectedIndex: Int(state.properties[PamConstants.tabSelectedIndex]?.integerOrNil() ?? 1),
            position: Int(state.properties[PamConstants.tabPosition]?.integerOrNil() ?? 1),
            activeColor: UIColor(argb: state.properties[PamConstants.tabActiveColor]?.integerOrNil() ?? 0xFF000000),
            inactiveColor: UIColor(argb: state.properties[PamConstants.tabInactiveColor]?.integerOrNil() ?? 0xFF777777),
            barColor: UIColor(argb: state.properties[PamConstants.tabBackgroundColor]?.integerOrNil() ?? 0xFFFFFFFF),
            indicatorColor: UIColor(argb: state.properties[PamConstants.tabIndicatorColor]?.integerOrNil() ?? 0xFF000000),
            swipeEnabled: state.properties[PamConstants.tabSwipeEnabled]?.boolOrNil() ?? false
        )
        tabs.onSelect = state.properties[PamConstants.onChange] != nil ? { [weak self] index in
            self?.dispatchEvent(nodeId, EventKind.change.rawValue, Data(String(index).utf8))
        } : nil
    }

    private func configureKeyframeAnimation(nodeId: Int64, view: UIView) {
        workletAnimators.removeValue(forKey: nodeId)?.stop()
        guard let state = nodes[nodeId],
              let data = state.properties[PamConstants.animationKeyframes]?.bytesOrNil(),
              let frames = try? JSONSerialization.jsonObject(with: data) as? [[String: Any]],
              frames.count >= 2 else { return }
        let parentWidth = view.superview?.bounds.width ?? 0
        let translationReferenceWidth = parentWidth > 0 ? parentWidth : UIScreen.main.bounds.width
        let resolvedFrames = frames.map { frame -> [String: Any] in
            guard frame["translationX"] == nil,
                  let percent = (frame["translationXPercent"] as? NSNumber)?.doubleValue else {
                return frame
            }
            var resolved = frame
            resolved["translationX"] = percent * Double(translationReferenceWidth) / 100
            return resolved
        }
        let playState = Int(
            state.properties[PamConstants.animationPlayState]?.integerOrNil() ?? 1
        )
        if playState == 2 {
            if view.layer.speed != 0 {
                view.layer.timeOffset = view.layer.convertTime(CACurrentMediaTime(), from: nil)
                view.layer.speed = 0
            }
            return
        }
        if view.layer.speed == 0 {
            let paused = view.layer.timeOffset
            view.layer.speed = 1
            view.layer.timeOffset = 0
            view.layer.beginTime = view.layer.convertTime(CACurrentMediaTime(), from: nil) - paused
        }
        view.layer.removeAnimation(forKey: "pam.keyframes")
        animationDelegates[nodeId] = nil
        guard playState == 1 else { return }

        let iterations = state.properties[PamConstants.animationIterations]?.integerOrNil() ?? 1
        if PamMotionPolicy.isReduced {
            if let last = resolvedFrames.last {
                PamMotionPolicy.applyTerminalKeyframe(last, to: view)
            }
            if iterations != 0,
               state.properties[PamConstants.onAnimationComplete] != nil {
                dispatchEvent(nodeId, EventKind.animationComplete.rawValue, Data())
            }
            return
        }

        let offsets = resolvedFrames.compactMap { ($0["offset"] as? NSNumber)?.doubleValue }
        guard offsets.count == resolvedFrames.count else { return }
        let specifications: [(String, String, (Double) -> Any)] = [
            ("opacity", "opacity", { NSNumber(value: $0) }),
            ("translationX", "transform.translation.x", { NSNumber(value: $0) }),
            ("translationY", "transform.translation.y", { NSNumber(value: $0) }),
            ("scaleX", "transform.scale.x", { NSNumber(value: $0) }),
            ("scaleY", "transform.scale.y", { NSNumber(value: $0) }),
            ("rotation", "transform.rotation.z", { NSNumber(value: $0 * .pi / 180) }),
        ]
        var animations: [CAAnimation] = []
        for (property, keyPath, transform) in specifications {
            let available = resolvedFrames.compactMap { ($0[property] as? NSNumber)?.doubleValue }
            guard !available.isEmpty else { continue }
            var last = available.first ?? 0
            let values = resolvedFrames.map { frame -> Any in
                if let value = (frame[property] as? NSNumber)?.doubleValue { last = value }
                return transform(last)
            }
            let animation = CAKeyframeAnimation(keyPath: keyPath)
            animation.values = values
            animation.keyTimes = offsets.map { NSNumber(value: $0) }
            // Per-keyframe `easing` applies to the segment leaving that frame.
            if resolvedFrames.contains(where: { ($0["easing"] as? String)?.isEmpty == false }) {
                animation.timingFunctions = resolvedFrames.dropLast().map { frame in
                    PamEasings.timingFunction((frame["easing"] as? String).flatMap { $0.isEmpty ? nil : $0 } ?? "linear")
                }
            }
            animations.append(animation)
        }
        guard !animations.isEmpty else { return }
        let durationMs = state.properties[PamConstants.animationDurationMs]?.integerOrNil() ?? 300
        let fill = Int(state.properties[PamConstants.animationFillMode]?.integerOrNil() ?? 2)
        let group = CAAnimationGroup()
        group.animations = animations
        group.duration = min(max(Double(durationMs) / 1_000, 0.001), 60)
        group.beginTime = CACurrentMediaTime() + min(
            max(Double(state.properties[PamConstants.animationDelayMs]?.integerOrNil() ?? 0) / 1_000, 0),
            60
        )
        group.repeatCount = iterations == 0 ? .infinity : Float(min(max(iterations, 1), 10_000))
        group.autoreverses =
            state.properties[PamConstants.animationAutoReverse]?.boolOrNil() ?? false
        group.timingFunction = animationTimingFunction(
            Int(state.properties[PamConstants.animationEasing]?.integerOrNil() ?? 4)
        )
        group.fillMode = fill == 1 ? .removed : (fill == 3 ? .backwards : .forwards)
        group.isRemovedOnCompletion = fill == 1 || fill == 3
        let delegate = PamAnimationDelegate { [weak self] finished in
            guard finished, let self else { return }
            self.animationDelegates[nodeId] = nil
            guard self.nodes[nodeId]?.properties[PamConstants.onAnimationComplete] != nil else {
                return
            }
            self.dispatchEvent(nodeId, EventKind.animationComplete.rawValue, Data())
        }
        group.delegate = delegate
        animationDelegates[nodeId] = delegate
        view.layer.add(group, forKey: "pam.keyframes")
    }

    /// A commit that turns a transition on and moves the property it animates
    /// (a class adding `transition: transform` with the first zoom) animates
    /// that very change: the transition rule and its animate-changes switch
    /// are applied before the batch's other updates. Specs of nodes created in
    /// the same batch stay after their create; order is otherwise kept.
    static func transitionSpecsFirst(_ batch: [Mutation]) -> [Mutation] {
        func isTransitionSetup(_ mutation: Mutation) -> Bool {
            guard case let .update(_, key, _) = mutation else { return false }
            return key == PamConstants.transitionSpec || key == PamConstants.animateChanges
        }
        guard batch.contains(where: isTransitionSetup) else { return batch }
        var created = Set<Int64>()
        for mutation in batch { if case let .create(node) = mutation { created.insert(node.id) } }
        var early: [Mutation] = []
        var rest: [Mutation] = []
        for mutation in batch {
            if isTransitionSetup(mutation), case let .update(id, _, _) = mutation, !created.contains(id) {
                early.append(mutation)
            } else {
                rest.append(mutation)
            }
        }
        return early.isEmpty ? batch : early + rest
    }

    /// Gesture/animation properties added in 1.5.0 (`nil` = property removed).
    private static let motionPropertyOrder = [
        PamConstants.nativeRef,
        PamConstants.scrollDriver,
        PamConstants.transitionSpec,
        PamConstants.animateChanges,
        PamConstants.gestureDrag,
        PamConstants.gestureDragSnapIndex,
        PamConstants.animationRestartKey,
        PamConstants.animationProgram,
        PamMotionKeys.textEllipsizeMode,
    ]

    /// Props whose change must rebuild the node's gesture/scroll bridges.
    private static let motionEventKeys: Set<Int> = [
        PamConstants.onDoubleTap,
        PamConstants.onGestureSettle,
        PamConstants.onScrollBeginDrag,
        PamConstants.onScrollEndDrag,
        PamConstants.onMomentumScrollEnd,
        PamConstants.onPageChange,
        PamConstants.onTextLayout,
        PamConstants.pressDoubleTapDelayMs,
        PamConstants.pressTapEffect,
        PamConstants.gestureDrag,
        PamConstants.scrollPagingEnabled,
        PamMotionKeys.pressDelayLongMs,
        PamMotionKeys.pressDelayInMs,
        PamMotionKeys.pressDelayOutMs,
    ]

    /// A `Scroll` or list with a `nativeRef` publishes its offset to the
    /// `scrollDriven` views that follow it; without a ref it publishes nothing.
    private func installScrollDriverSource(_ view: UIView) {
        guard let scroll = view as? PamContentScrollView else { return }
        scroll.pamOnOffsetChanged = scroll.pamNativeRef == nil ? nil : { [weak self] source in
            guard let self else { return }
            self.scrollDrivers.publish(source, sources: self.scrollDriverSources)
        }
        scrollDriversDirty = true
    }

    private func scrollDriverSources() -> [PamContentScrollView] {
        views.values.compactMap { view in
            guard let scroll = view as? PamContentScrollView, scroll.pamNativeRef != nil else { return nil }
            return scroll
        }
    }

    private func applyMotionProperty(view: UIView, nodeId: Int64, key: Int, value: PropValue?) {
        switch key {
        case PamConstants.nativeRef:
            view.pamNativeRef = value?.textOrNil()
            installScrollDriverSource(view)
        case PamConstants.scrollDriver:
            if let text = value?.textOrNil(), let spec = PamScrollDriverSpec.parse(text) {
                scrollDrivers.bind(nodeId, PamScrollDriverBinding(view: view, spec: spec), sources: scrollDriverSources)
                scrollDriversDirty = true
            } else {
                scrollDrivers.unbind(nodeId)
                // The view's own opacity and transform win again.
                let own = nodes[nodeId]?.properties ?? [:]
                for key in [PamConstants.opacity, PamConstants.translationX, PamConstants.translationY,
                            PamConstants.scaleX, PamConstants.scaleY, PamConstants.rotation] {
                    if let authored = own[key] { applyProperty(view: view, nodeId: nodeId, key: key, value: authored) }
                }
            }
        case PamConstants.transitionSpec:
            motion.setTransitionSpec(nodeId: nodeId, source: value?.textOrNil())
        case PamConstants.animateChanges,
             PamConstants.animationDurationMs,
             PamConstants.animationEasing:
            // `Element::animate()`: no CSS transition, only duration/easing.
            let properties = nodes[nodeId]?.properties ?? [:]
            motion.setImplicitTransition(
                nodeId: nodeId,
                enabled: properties[PamConstants.animateChanges]?.boolOrNil() ?? false,
                durationMs: properties[PamConstants.animationDurationMs]?.integerOrNil() ?? 180,
                easing: properties[PamConstants.animationEasing]?.integerOrNil() ?? 4
            )
        case PamConstants.gestureDrag:
            _ = motion.configureDrag(nodeId: nodeId, host: view, source: value?.textOrNil())
        case PamConstants.gestureDragSnapIndex:
            motion.applyDragSnap(nodeId: nodeId, view: view, request: value?.integerOrNil())
        case PamConstants.animationProgram:
            if value == nil {
                motion.cancelProgram(nodeId)
            } else {
                motion.configureProgram(nodeId: nodeId, view: view, source: value?.textOrNil())
            }
        case PamConstants.animationRestartKey:
            motion.restart(nodeId: nodeId, key: value?.integerOrNil() ?? 0) {
                let properties = nodes[nodeId]?.properties ?? [:]
                if let program = properties[PamConstants.animationProgram]?.textOrNil() {
                    motion.configureProgram(nodeId: nodeId, view: view, source: program, force: true)
                }
                if properties[PamConstants.animationKeyframes] != nil {
                    configureKeyframeAnimation(nodeId: nodeId, view: view)
                }
            }
        case PamMotionKeys.textEllipsizeMode:
            if let label = view as? UILabel {
                motion.applyEllipsizeMode(label: label, mode: value?.integerOrNil())
            }
        default:
            break
        }
    }

    private func configureWorkletAnimation(nodeId: Int64, view: UIView) {
        workletAnimators.removeValue(forKey: nodeId)?.stop()
        guard let state = nodes[nodeId],
              let data = state.properties[PamConstants.workletProgram]?.bytesOrNil(),
              let program = PamWorkletProgram.decode(data),
              let target = PamWorkletTarget(
                rawValue: Int(state.properties[PamConstants.workletTarget]?.integerOrNil() ?? 0)
              ) else { return }
        view.layer.removeAnimation(forKey: "pam.keyframes")
        animationDelegates[nodeId] = nil
        let iterations = Int(
            min(max(state.properties[PamConstants.workletIterations]?.integerOrNil() ?? 1, 0), 10_000)
        )
        let duration = Int(
            min(max(state.properties[PamConstants.workletDurationMs]?.integerOrNil() ?? 300, 1), 60_000)
        )
        let animator = PamWorkletAnimator(
            view: view,
            program: program,
            target: target,
            durationMs: duration,
            iterations: iterations
        ) { [weak self] in
            guard let self else { return }
            self.workletAnimators[nodeId] = nil
            guard self.nodes[nodeId]?.properties[PamConstants.onAnimationComplete] != nil else {
                return
            }
            self.dispatchEvent(nodeId, EventKind.animationComplete.rawValue, Data())
        }
        workletAnimators[nodeId] = animator
        animator.start()
    }

    private func animationTimingFunction(_ value: Int) -> CAMediaTimingFunction {
        switch value {
        case 1: return CAMediaTimingFunction(name: .linear)
        case 2: return CAMediaTimingFunction(name: .easeIn)
        case 3: return CAMediaTimingFunction(name: .easeOut)
        default: return CAMediaTimingFunction(name: .easeInEaseOut)
        }
    }

    private func applyMotion(view: UIView, state: NodeState?, kind: Int) {
        view.layer.removeAllAnimations()
        guard !PamMotionPolicy.isReduced, kind != 1 else {
            view.alpha = targetAlpha(state)
            return
        }
        let durationMs = state?.properties[PamConstants.animationDurationMs]?.integerOrNil() ?? 240
        let duration = min(
            max(TimeInterval(durationMs) / 1_000, 0.1),
            kind == 2 ? 60 : 2
        )
        let target = targetAlpha(state)

        if kind == 2 {
            UIView.animate(
                withDuration: duration,
                delay: 0,
                options: [
                    .autoreverse,
                    .repeat,
                    .allowUserInteraction,
                    .beginFromCurrentState,
                ],
                animations: { view.alpha = target * 0.55 }
            )
            return
        }

        let finalTransform = view.transform
        switch kind {
        case 3:
            view.alpha = 0
        case 4:
            view.alpha = 0
            view.transform = finalTransform.scaledBy(x: 0.94, y: 0.94)
        case 5:
            view.alpha = 0
            view.transform = finalTransform.translatedBy(x: 0, y: 18)
        case 6:
            view.alpha = 0
            view.transform = finalTransform.translatedBy(x: 0, y: -18)
        case 7:
            view.alpha = target
            view.transform = finalTransform.scaledBy(x: 0.9, y: 0.9)
        case 8:
            view.alpha = target
            view.transform = finalTransform.translatedBy(x: -8, y: 0)
        default:
            view.alpha = target
        }

        let easing = Int(
            state?.properties[PamConstants.animationEasing]?.integerOrNil() ?? 3
        )
        let curve: UIView.AnimationOptions = switch easing {
        case 1: .curveLinear
        case 2: .curveEaseIn
        case 4: .curveEaseInOut
        default: .curveEaseOut
        }
        UIView.animate(
            withDuration: duration,
            delay: 0,
            usingSpringWithDamping: easing == 5 ? 0.72 : 1,
            initialSpringVelocity: easing == 5 ? 0.35 : 0,
            options: [curve, .allowUserInteraction, .beginFromCurrentState],
            animations: {
                view.alpha = target
                view.transform = finalTransform
            }
        )
    }

    private func targetAlpha(_ state: NodeState?) -> CGFloat {
        guard let value = state?.properties[PamConstants.opacity] else {
            return 1
        }
        return CGFloat(value.decimalOrZero())
    }

    private func resolveImageSource(
        fallback: String,
        sourceSet: String?,
        width: CGFloat
    ) -> String {
        guard let sourceSet else { return fallback }
        let density = UIScreen.main.scale
        let candidates: [(String, CGFloat)] = sourceSet.split(separator: ",").compactMap {
            let parts = $0.trimmingCharacters(in: .whitespaces).split(separator: " ")
            guard parts.count >= 2, let descriptor = parts.last else { return nil }
            let source = parts.dropLast().joined(separator: " ")
            if descriptor.hasSuffix("x"),
               let scale = Double(descriptor.dropLast()) {
                return (source, abs(CGFloat(scale) - density))
            }
            if descriptor.hasSuffix("w"),
               let candidateWidth = Double(descriptor.dropLast()) {
                return (source, abs(CGFloat(candidateWidth) - width) / max(width, 1))
            }
            return nil
        }
        return candidates.min(by: { $0.1 < $1.1 })?.0 ?? fallback
    }

    private func parseImageHeaders(_ value: String?) -> [String: String] {
        guard let value else { return [:] }
        return value.split(separator: "\n").prefix(32).reduce(into: [:]) { result, line in
            guard let separator = line.firstIndex(of: ":") else { return }
            let name = String(line[..<separator])
            let header = String(line[line.index(after: separator)...])
            if !name.isEmpty && header.utf8.count <= 4_096 {
                result[name] = header
            }
        }
    }

    private func configureMediaCache(_ view: PamMediaView, state: NodeState) {
        // `preloadSeconds`: the forward buffer (Android plays through ExoPlayer).
        view.setForwardBufferSeconds(
            Double(state.properties[PamConstants.mediaCachePreloadSeconds]?.integerOrNil() ?? 0)
        )
        // `startBufferMs`: playback waits for that much media (ExoPlayer bufferForPlaybackMs).
        view.setStartBufferMs(state.properties[PamConstants.mediaStartBufferMs]?.integerOrNil() ?? 0)
        view.setCache(
            policy: Int(
                state.properties[PamConstants.mediaCachePolicy]?.integerOrNil() ?? 1
            ),
            key: state.properties[PamConstants.mediaCacheKey]?.textOrNil(),
            maxAgeMs: state.properties[PamConstants.mediaCacheMaxAgeMs]?.integerOrNil() ?? 0,
            maxBytes: state.properties[PamConstants.mediaCacheMaxBytes]?.integerOrNil() ?? 0,
            checksum: state.properties[PamConstants.mediaCacheChecksum]?.textOrNil(),
            pinned: state.properties[PamConstants.mediaCachePinOffline]?.boolOrNil() ?? false,
            streaming: state.properties[PamConstants.mediaCacheStreaming]?.boolOrNil() ?? false,
            downloadWhilePlaying:
                state.properties[PamConstants.mediaCacheDownloadWhilePlaying]?.boolOrNil() ?? false
        )
    }

    /// `thumbnail()` poster (Android `configureMediaThumbnail`): drawn over
    /// the video until its first frame, cached under `<cacheKey>:thumbnail`.
    private func configureMediaThumbnail(_ view: PamMediaView, state: NodeState) {
        view.setThumbnail(
            state.properties[PamConstants.mediaThumbnailSource]?.textOrNil(),
            cacheKey: state.properties[PamConstants.mediaCacheKey]?.textOrNil().map { "\($0):thumbnail" },
            policy: Int(state.properties[PamConstants.mediaCachePolicy]?.integerOrNil() ?? 4),
            maxAgeMs: state.properties[PamConstants.mediaCacheMaxAgeMs]?.integerOrNil() ?? 0
        )
    }

    private func dispatchMediaCacheEvent(
        nodeId: Int64,
        kind: EventKind,
        key: String,
        loaded: Int64 = 0,
        total: Int64 = 0,
        disk: Bool = false
    ) {
        let payload = (try? WireMap.encode([
            "key": .text(key),
            "loaded": .integer(loaded),
            "total": .integer(total),
            "disk": .flag(disk),
        ])) ?? Data()
        dispatchEvent(nodeId, kind.rawValue, payload)
    }

    private func decodeImage(
        _ data: Data,
        targetSize: CGSize,
        multiplier: CGFloat,
        scale: CGFloat
    ) -> UIImage? {
        // Decode at the size that covers the view (both edges), not at the
        // view's longest edge: a portrait photo in a square cell kept a
        // shorter edge below the cell and was upscaled.
        if let image = PamImageDownsampling.image(
            data: data,
            targetSize: targetSize,
            scale: scale,
            multiplier: multiplier
        ) {
            return image
        }
        // Small enough already: decode now (background queue) instead of in
        // the first Core Animation commit that draws it.
        guard let image = UIImage(data: data) else { return nil }
        return image.preparingForDisplay() ?? image
    }

    private func localImage(_ source: String, targetSize: CGSize = .zero, scale: CGFloat = UIScreen.main.scale) -> UIImage? {
        if let image = PamInlineImages.image(source) {
            return image
        }
        // Bundled photos and sandbox files decode at the view size through
        // ImageIO instead of keeping their full resolution.
        func fileImage(_ url: URL) -> UIImage? {
            // Animated files (any view size) and large photos go through ImageIO.
            if let image = PamImageDownsampling.image(contentsOf: url, targetSize: targetSize, scale: scale) {
                return image
            }
            return UIImage(contentsOfFile: url.path)
        }
        if source.lowercased().hasPrefix("asset://") {
            if let cached = PamInlineImages.cachedAsset(source) {
                return cached
            }
            guard let path = try? normalizedPamAssetPath(source) else {
                return nil
            }
            if let url = pamAssetFileURL(path) {
                return PamInlineImages.smallAsset(source, url: url) ?? fileImage(url)
            }
            return UIImage(named: path)
        }
        if let url = sandboxFileURL(source) {
            return fileImage(url)
        }
        if source.hasPrefix("file://"), let url = URL(string: source) {
            return fileImage(url)
        }
        return UIImage(named: source)
    }

    private func imageView(for view: UIView) -> UIImageView? {
        if let imageView = view as? UIImageView {
            return imageView
        }
        return (view as? PamDrawingCanvas)?.imageView
    }

    private func notifyDrawingImageChanged(nodeId: Int64) {
        (views[nodeId] as? PamDrawingCanvas)?.imageDidChange()
    }

    private func sandboxFileURL(_ source: String) -> URL? {
        guard let uri = URLComponents(string: source),
              uri.scheme?.lowercased() == "pam-file",
              uri.host == nil || uri.host?.isEmpty == true,
              !uri.path.isEmpty else {
            return nil
        }
        let base = FileManager.default.urls(
            for: .applicationSupportDirectory,
            in: .userDomainMask
        )[0]
            .appendingPathComponent("pam-files", isDirectory: true)
            .resolvingSymlinksInPath()
            .standardizedFileURL
        let relative = String(uri.path.drop(while: { $0 == "/" }))
        let candidate = base
            .appendingPathComponent(relative)
            .resolvingSymlinksInPath()
            .standardizedFileURL
        guard candidate.path.hasPrefix(base.path + "/"),
              FileManager.default.fileExists(atPath: candidate.path) else {
            return nil
        }
        return candidate
    }

    private func loadImagePlaceholder(
        _ source: String,
        into imageView: UIImageView,
        nodeId: Int64,
        generation: Int
    ) {
        guard let state = nodes[nodeId], state.imageGeneration == generation else { return }
        // Tiny inline glyphs and an already warmed asset still paint immediately.
        if let image = PamInlineImages.image(source) ?? PamInlineImages.cachedAsset(source) {
            imageView.image = image
            notifyDrawingImageChanged(nodeId: nodeId)
            return
        }
        let demand = state.imagePlaceholderWork
        let targetSize = imageView.bounds.size
        let scale = UIScreen.main.scale
        let apply: @Sendable (UIImage?) -> Void = { [weak self, weak imageView] image in
            guard !demand.isCancelled, let image else { return }
            DispatchQueue.main.async {
                guard let self, let state = self.nodes[nodeId],
                      state.imageGeneration == generation,
                      state.imageLoading, !demand.isCancelled else { return }
                imageView?.image = image
                self.notifyDrawingImageChanged(nodeId: nodeId)
            }
        }
        if let url = URL(string: source), let scheme = url.scheme?.lowercased(),
           scheme == "https" || scheme == "http" {
            let task = imageSession.dataTask(with: url) { [weak self] data, response, error in
                guard let self, !demand.isCancelled, error == nil, let data,
                      let status = (response as? HTTPURLResponse)?.statusCode,
                      (200..<300).contains(status) else { return }
                demand.submit(on: self.imageDecodeQueue) { [weak self] in
                    guard let self, !demand.isCancelled else { return }
                    apply(self.decodeImage(data, targetSize: targetSize, multiplier: 1, scale: scale))
                }
            }
            state.imagePlaceholderTask = task
            task.resume()
        } else {
            demand.submit(on: imageDecodeQueue) { [weak self] in
                guard let self, !demand.isCancelled else { return }
                apply(self.localImage(source, targetSize: targetSize, scale: scale))
            }
        }
    }

    private func rememberResidentImage(
        nodeId: Int64,
        source: String,
        imageView: UIImageView,
        decodedKey: String
    ) {
        // Only plain image views: canvases and composited hosts keep theirs.
        guard views[nodeId] === imageView, imageView.image?.pamAnimation == nil else {
            residentImages[nodeId] = nil
            return
        }
        residentImages[nodeId] = ResidentImage(source: source, imageView: imageView, decodedKey: decodedKey)
        PamImageResidency.requestSweep()
    }

    /// Releases the pixels of remote images far from the screen and restores
    /// those that came back near it (from the decoded cache when the bitmap
    /// is still there, otherwise a silent reload from the disk cache).
    private func sweepImageResidency() {
        if !imageRecoveries.isEmpty { sweepImageRecoveries() }
        guard !residentImages.isEmpty else { return }
        for (nodeId, entry) in residentImages {
            guard let state = nodes[nodeId],
                  let imageView = entry.imageView,
                  views[nodeId] === imageView else {
                residentImages[nodeId] = nil
                continue
            }
            let hold = PamImageResidency.shouldHold(imageView)
            if !hold, !entry.released {
                guard !state.imageLoading, let image = imageView.image else { continue }
                entry.released = true
                entry.releasedImage = image
                imageView.image = nil
            } else if hold, entry.released {
                entry.released = false
                if let image = entry.releasedImage
                    ?? PamDecodedImageCache.shared.image(forKey: entry.decodedKey) {
                    imageView.image = image
                    notifyDrawingImageChanged(nodeId: nodeId)
                } else {
                    state.imageSilentRestore = true
                    loadImage(entry.source, into: imageView, nodeId: nodeId)
                }
            }
        }
    }

    private func sweepImageRecoveries() {
        for (nodeId, entry) in imageRecoveries {
            guard let state = nodes[nodeId],
                  state.imageGeneration == entry.generation,
                  let view = views[nodeId],
                  let imageView = self.imageView(for: view) else {
                imageRecoveries[nodeId] = nil
                continue
            }
            let near = PamImageResidency.shouldHold(imageView)
            if entry.parked {
                guard near else { continue }
                imageRecoveries[nodeId] = nil
                loadImageFromNetwork(entry.source, into: imageView, nodeId: nodeId, attempt: entry.attempt)
            } else if !near {
                imageRecoveries[nodeId]?.away = true
            } else if entry.away {
                imageRecoveries[nodeId] = nil
                loadImageFromNetwork(entry.source, into: imageView, nodeId: nodeId)
            }
        }
    }

    /// Visible images first, then those near the screen, then the rest.
    private func imageTaskPriority(_ imageView: UIImageView) -> Float {
        guard let window = imageView.window, PamImageResidency.shouldHold(imageView) else {
            return URLSessionTask.lowPriority
        }
        return imageView.convert(imageView.bounds, to: window).intersects(window.bounds)
            ? URLSessionTask.highPriority
            : URLSessionTask.defaultPriority
    }

    /// Retries a transient failure after `delay` while the view is near the
    /// screen; otherwise it waits (parked) until a residency sweep finds it near.
    private func scheduleImageRetry(_ source: String, nodeId: Int64, generation: Int, attempt: Int, delay: TimeInterval) {
        DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in
            guard let self,
                  let state = self.nodes[nodeId],
                  state.imageGeneration == generation,
                  let view = self.views[nodeId],
                  let imageView = self.imageView(for: view) else { return }
            if PamImageResidency.shouldHold(imageView) {
                self.loadImageFromNetwork(source, into: imageView, nodeId: nodeId, attempt: attempt)
            } else {
                self.imageRecoveries[nodeId] = ImageRecovery(
                    source: source,
                    generation: generation,
                    attempt: attempt,
                    parked: true
                )
            }
        }
    }

    /// A `source` set on a view created in this batch arrives before the
    /// batch's layouts: the view still has no size, the decode had no target
    /// and kept the full-resolution bitmap (a feed photo decoded at 12 MB
    /// instead of its cell's size). Like Android's decode plan, a sizeless
    /// view loads once the layouts of its batch are applied.
    private func requestImageLoad(_ source: String, into imageView: UIImageView, nodeId: Int64) {
        residentImages[nodeId] = nil
        // Inline icons (data: URIs) are tiny and paint in the commit that sets them.
        guard imageView.bounds.width <= 0 || imageView.bounds.height <= 0,
              !source.hasPrefix("data:") else {
            pendingImageLoads.removeValue(forKey: nodeId)
            loadImage(source, into: imageView, nodeId: nodeId)
            return
        }
        pendingImageLoads[nodeId] = source
        if !committing && !pendingImageFlushScheduled {
            pendingImageFlushScheduled = true
            DispatchQueue.main.async { [weak self] in
                self?.pendingImageFlushScheduled = false
                self?.flushPendingImageLoads()
            }
        }
    }

    private func flushPendingImageLoads() {
        guard !pendingImageLoads.isEmpty else { return }
        let pending = pendingImageLoads
        pendingImageLoads.removeAll()
        for (nodeId, source) in pending {
            guard let view = views[nodeId], let imageView = imageView(for: view) else { continue }
            if imageView !== view, imageView.bounds.isEmpty, !view.bounds.isEmpty {
                view.layoutIfNeeded()
            }
            loadImage(source, into: imageView, nodeId: nodeId)
        }
    }

    private func loadImage(_ source: String, into imageView: UIImageView, nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        let resolvedSource = resolveImageSource(
            fallback: source,
            sourceSet: state.properties[PamConstants.imageSourceSet]?.textOrNil(),
            width: max(imageView.bounds.width, 1)
        )
        if PamPhotoAssetURI.identifier(resolvedSource) != nil {
            loadPhotoAsset(resolvedSource, into: imageView, nodeId: nodeId)
            return
        }
        guard let url = URL(string: resolvedSource),
              let scheme = url.scheme?.lowercased(),
              scheme == "https" || scheme == "http" else {
            // A local source paints now; a photo-library or network load the
            // view started for its previous source must not finish later and
            // paint that picture over this one (a recycled thumbnail cell).
            cancelImageLoad(for: state)
            state.imageGeneration += 1
            imageView.image = localImage(resolvedSource, targetSize: imageView.bounds.size)
            return
        }
        let policy = Int(
            state.properties[PamConstants.mediaCachePolicy]?.integerOrNil() ?? 4
        )
        guard [3, 4, 5, 7, 8].contains(policy) else {
            loadImageFromNetwork(source, into: imageView, nodeId: nodeId)
            return
        }

        cancelImageLoad(for: state)
        state.imageGeneration += 1
        state.imageLoading = true
        let generation = state.imageGeneration
        let demand = state.imageDecodeWork
        let scale = UIScreen.main.scale
        let key = state.properties[PamConstants.mediaCacheKey]?.textOrNil()
        let identity = PamMediaDiskCache.shared.identity(source: resolvedSource, stableKey: key)
        let targetSize = imageView.bounds.size
        let multiplier = CGFloat(
            state.properties[PamConstants.imageResizeMultiplier]?.decimalOrNil() ?? 1
        )
        let decodedKey = PamDecodedImageCache.key(
            identity: identity,
            targetSize: targetSize,
            scale: UIScreen.main.scale,
            multiplier: multiplier
        )
        if let decoded = PamDecodedImageCache.shared.image(forKey: decodedKey) {
            // Same photo at the same size already decoded: no disk read, no
            // second bitmap.
            imageView.image = decoded
            state.imageLoading = false
            notifyDrawingImageChanged(nodeId: nodeId)
            rememberResidentImage(nodeId: nodeId, source: source, imageView: imageView, decodedKey: decodedKey)
            if !state.imageSilentRestore {
                if state.properties[PamConstants.onMediaCacheHit] != nil {
                    dispatchMediaCacheEvent(nodeId: nodeId, kind: .mediaCacheHit, key: identity, disk: false)
                }
                dispatchCachedImageLoad(nodeId: nodeId, source: resolvedSource, image: decoded)
            }
            state.imageSilentRestore = false
            return
        }
        #if DEBUG
        let traceStart = PamListTrace.enabled ? CACurrentMediaTime() : 0
        #endif
        PamMediaDiskCache.shared.data(
            source: resolvedSource,
            stableKey: key,
            maxAgeMs: state.properties[PamConstants.mediaCacheMaxAgeMs]?.integerOrNil() ?? 0
        ) { [weak self, weak imageView] data in
            guard let self else { return }
            #if DEBUG
            if PamListTrace.enabled {
                NSLog("PamImage lookup %@ %.0fms %@", data == nil ? "miss" : "hit", (CACurrentMediaTime() - traceStart) * 1_000, URL(string: resolvedSource)?.path ?? "")
            }
            #endif
            let deliver: @Sendable (UIImage?) -> Void = { image in
                DispatchQueue.main.async {
                    guard !demand.isCancelled, let current = self.nodes[nodeId],
                          current.imageGeneration == generation,
                          let imageView else { return }
                    let silent = current.imageSilentRestore
                    current.imageSilentRestore = false
                    if let image {
                        imageView.image = image
                        current.imageLoading = false
                        self.rememberResidentImage(
                            nodeId: nodeId,
                            source: source,
                            imageView: imageView,
                            decodedKey: decodedKey
                        )
                        if silent { return }
                        if current.properties[PamConstants.onMediaCacheHit] != nil {
                            self.dispatchMediaCacheEvent(
                                nodeId: nodeId,
                                kind: .mediaCacheHit,
                                key: identity,
                                loaded: Int64(data?.count ?? 0),
                                total: Int64(data?.count ?? 0),
                                disk: true
                            )
                        }
                        self.dispatchCachedImageLoad(
                            nodeId: nodeId,
                            source: resolvedSource,
                            image: image
                        )
                        return
                    }
                    if current.properties[PamConstants.onMediaCacheMiss] != nil {
                        self.dispatchMediaCacheEvent(
                            nodeId: nodeId,
                            kind: .mediaCacheMiss,
                            key: identity
                        )
                    }
                    if policy == 7 {
                        current.imageLoading = false
                        self.dispatchImageCacheOnlyError(nodeId: nodeId)
                    } else {
                        self.loadImageFromNetwork(source, into: imageView, nodeId: nodeId)
                    }
                }
            }
            guard !demand.isCancelled else { return }
            if let decoded = PamDecodedImageCache.shared.image(forKey: decodedKey) {
                deliver(decoded)
                return
            }
            guard let data else {
                deliver(nil)
                return
            }
            // Disk lookup never waits behind pixel work; only actual decode uses these workers.
            demand.submit(on: self.imageDecodeQueue) {
                guard !demand.isCancelled else { return }
                let image = self.decodeImage(data, targetSize: targetSize, multiplier: multiplier, scale: scale)
                guard !demand.isCancelled else { return }
                if let image { PamDecodedImageCache.shared.store(image, forKey: decodedKey) }
                deliver(image)
            }
        }
    }

    private func loadPhotoAsset(_ source: String, into imageView: UIImageView, nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        cancelImageLoad(for: state)
        state.imageGeneration += 1
        state.imageLoading = true
        let generation = state.imageGeneration
        let scale = UIScreen.main.scale
        let layout = frames[nodeId]
        let size = CGSize(
            width: min(4_096, max(256, max(imageView.bounds.width, CGFloat(layout?.width ?? 0)) * scale)),
            height: min(4_096, max(256, max(imageView.bounds.height, CGFloat(layout?.height ?? 0)) * scale))
        )
        // Video assets draw their poster frame, like Android's MediaStore thumbnail.
        let request = PamPhotoLibrary.requestImage(
            source, targetPixels: size, fill: false
        ) { [weak self, weak imageView] image, reason in
            guard let self, let current = self.nodes[nodeId],
                  current.imageGeneration == generation else { return }
            current.photoRequestId = PamPhotoLibrary.noRequest
            current.imageLoading = false
            if let image, let imageView {
                imageView.image = image
                self.notifyDrawingImageChanged(nodeId: nodeId)
                self.dispatchCachedImageLoad(nodeId: nodeId, source: source, image: image)
            } else if current.properties[PamConstants.onImageError] != nil {
                let message = reason ?? "Photo asset could not be loaded"
                let payload = (try? WireMap.encode(["error": .text(message)])) ?? Data()
                self.dispatchEvent(nodeId, EventKind.imageError.rawValue, payload)
            }
            if image == nil && current.properties[PamConstants.onImageLoadEnd] != nil {
                self.dispatchEvent(nodeId, EventKind.imageLoadEnd.rawValue, Data())
            }
        }
        guard let request else {
            state.imageLoading = false
            if state.properties[PamConstants.onImageError] != nil {
                let message = PamPhotoLibrary.isBuilt
                    ? "Photo asset is unavailable or is not an image or video"
                    : PamPhotoLibrary.unavailableMessage
                let payload = (try? WireMap.encode(["error": .text(message)])) ?? Data()
                dispatchEvent(nodeId, EventKind.imageError.rawValue, payload)
            }
            return
        }
        state.photoTargetPixels = size
        state.photoRequestId = request
        if state.properties[PamConstants.onImageLoadStart] != nil {
            dispatchEvent(nodeId, EventKind.imageLoadStart.rawValue, Data())
        }
    }

    private func loadImageFromNetwork(
        _ source: String,
        into imageView: UIImageView,
        nodeId: Int64,
        attempt: Int = 0
    ) {
        guard let state = nodes[nodeId] else {
            return
        }
        let resolvedSource = resolveImageSource(
            fallback: source,
            sourceSet: state.properties[PamConstants.imageSourceSet]?.textOrNil(),
            width: max(imageView.bounds.width, 1)
        )
        guard let url = URL(string: resolvedSource) else { return }

        cancelImageLoad(for: state)
        imageRecoveries[nodeId] = nil
        state.imageGeneration += 1
        state.imageLoading = true
        // The host answered 429/503 a moment ago: no request until its pause ends.
        let paused = PamMediaHostGate.shared.remaining(url.host)
        if paused > 0 {
            let generation = state.imageGeneration
            DispatchQueue.main.asyncAfter(deadline: .now() + paused + Double.random(in: 0...0.3)) { [weak self, weak imageView] in
                guard let self, let imageView,
                      self.nodes[nodeId]?.imageGeneration == generation else { return }
                self.loadImageFromNetwork(source, into: imageView, nodeId: nodeId, attempt: attempt)
            }
            return
        }
        state.imageProgressLoaded = 0
        state.imageProgressTotal = 0
        state.imageProgressScheduled = false

        let generation = state.imageGeneration
        if let placeholder = state.properties[PamConstants.imageLoadingIndicatorSource]?.textOrNil()
            ?? state.properties[PamConstants.imageDefaultSource]?.textOrNil() {
            loadImagePlaceholder(
                placeholder,
                into: imageView,
                nodeId: nodeId,
                generation: generation
            )
        }
        let cachePolicy = Int(
            state.properties[PamConstants.imageCachePolicy]?.integerOrNil() ?? 1
        )
        let requestCachePolicy: URLRequest.CachePolicy
        switch cachePolicy {
        case 2:
            requestCachePolicy = .reloadIgnoringLocalCacheData
        case 3:
            requestCachePolicy = .returnCacheDataElseLoad
        case 4:
            requestCachePolicy = .returnCacheDataDontLoad
        case 5:
            requestCachePolicy = .reloadIgnoringLocalCacheData
        default:
            requestCachePolicy = .useProtocolCachePolicy
        }
        var request = URLRequest(
            url: url,
            cachePolicy: requestCachePolicy,
            timeoutInterval: PamMediaRetry.requestTimeout(attempt: attempt)
        )
        if cachePolicy == 5 {
            request.setValue("no-cache, no-store", forHTTPHeaderField: "Cache-Control")
            request.setValue("no-cache", forHTTPHeaderField: "Pragma")
        }
        parseImageHeaders(
            state.properties[PamConstants.imageRequestHeaders]?.textOrNil()
        ).forEach { request.setValue($0.value, forHTTPHeaderField: $0.key) }
        let task = imageSession.dataTask(with: request)
        task.priority = imageTaskPriority(imageView)
        let context = ImageLoadContext(
            nodeId: nodeId,
            generation: generation,
            source: resolvedSource,
            imageView: imageView,
            progressive:
                state.properties[PamConstants.imageProgressiveRenderingEnabled]?.boolOrNil() ?? false
        )
        state.imageTask = task

        context.onStart = { [weak self] context in
            guard let self else { return }
            guard let state = self.nodes[context.nodeId],
                  state.imageGeneration == context.generation else {
                return
            }
            state.imageLoading = true
            if state.properties[PamConstants.onImageLoadStart] != nil {
                self.dispatchEvent(
                    context.nodeId,
                    EventKind.imageLoadStart.rawValue,
                    Data(),
                )
            }
        }

        context.onProgress = { [weak self] context in
            guard let self else { return }
            guard let state = self.nodes[context.nodeId],
                  state.imageGeneration == context.generation else { return }
            state.imageProgressLoaded = context.progressLoaded
            state.imageProgressTotal = context.progressTotal
            guard state.properties[PamConstants.onImageProgress] != nil else { return }

            if !state.imageProgressScheduled {
                state.imageProgressScheduled = true
                DispatchQueue.main.async {
                    guard let state = self.nodes[context.nodeId], state.imageProgressScheduled else {
                        return
                    }
                    state.imageProgressScheduled = false
                    self.dispatchImageProgress(state)
                }
            }
        }

        #if DEBUG
        let networkStart = PamListTrace.enabled ? CACurrentMediaTime() : 0
        #endif
        context.onSuccess = { [weak self] context, data in
            guard let self else { return }
            #if DEBUG
            if PamListTrace.enabled {
                NSLog("PamImage network %.0fms %dB %@", (CACurrentMediaTime() - networkStart) * 1_000, data.count, url.path)
            }
            #endif
            guard let state = self.nodes[context.nodeId],
                  state.imageGeneration == context.generation,
                  let hostView = self.views[context.nodeId],
                  let imageView = self.imageView(for: hostView) else {
                return
            }
            state.imagePlaceholderTask?.cancel()
            state.imagePlaceholderTask = nil
            state.imagePlaceholderWork.cancel()
            let targetSize = imageView.bounds.size
            let multiplier = CGFloat(
                state.properties[PamConstants.imageResizeMultiplier]?.decimalOrNil() ?? 1
            )
            let mediaPolicy = Int(
                state.properties[PamConstants.mediaCachePolicy]?.integerOrNil() ?? 4
            )
            let cacheKey = state.properties[PamConstants.mediaCacheKey]?.textOrNil()
            let checksum = state.properties[PamConstants.mediaCacheChecksum]?.textOrNil()
            let cacheLimit = state.properties[PamConstants.mediaCacheMaxBytes]?.integerOrNil() ?? 0
            let pinned = state.properties[PamConstants.mediaCachePinOffline]?.boolOrNil() ?? false
            // `Cache-Control: no-store` keeps the bytes off disk unless the app named the cache key.
            if cachePolicy != 5 && [3, 4, 5, 6, 8].contains(mediaPolicy) && !(context.noStore && cacheKey == nil) {
                let identity = PamMediaDiskCache.shared.identity(
                    source: context.source,
                    stableKey: cacheKey
                )
                PamMediaDiskCache.shared.store(
                    data,
                    source: context.source,
                    stableKey: cacheKey,
                    checksum: checksum,
                    limit: cacheLimit,
                    pinned: pinned
                ) { [weak self] stored in
                    guard stored else { return }
                    DispatchQueue.main.async {
                        guard let self, let current = self.nodes[context.nodeId],
                              current.imageGeneration == context.generation,
                              current.properties[PamConstants.onMediaCacheReady] != nil else {
                            return
                        }
                        self.dispatchMediaCacheEvent(
                            nodeId: context.nodeId,
                            kind: .mediaCacheReady,
                            key: identity,
                            loaded: Int64(data.count),
                            total: Int64(data.count),
                            disk: true
                        )
                    }
                }
            }
            let decodedKey = PamDecodedImageCache.key(
                identity: PamMediaDiskCache.shared.identity(source: context.source, stableKey: cacheKey),
                targetSize: targetSize,
                scale: UIScreen.main.scale,
                multiplier: multiplier
            )
            let residentSource = source
            let demand = state.imageDecodeWork
            let scale = UIScreen.main.scale
            let releasable = cachePolicy != 5 && [3, 4, 5, 8].contains(mediaPolicy)
            demand.submit(on: self.imageDecodeQueue) { [weak self, weak imageView] in
                guard let self, !demand.isCancelled,
                      let image = self.decodeImage(
                        data,
                        targetSize: targetSize,
                        multiplier: multiplier,
                        scale: scale
                      ) else { return }
                guard !demand.isCancelled else { return }
                if releasable {
                    PamDecodedImageCache.shared.store(image, forKey: decodedKey)
                }
                DispatchQueue.main.async {
                    guard !demand.isCancelled, let state = self.nodes[context.nodeId],
                          state.imageGeneration == context.generation,
                          let imageView else { return }
                    state.imagePlaceholderTask?.cancel()
                    state.imagePlaceholderTask = nil
                    let fade = state.properties[PamConstants.imageFadeDurationMs]?.integerOrNil() ?? 300
                    if fade > 0 && !PamMotionPolicy.isReduced {
                        UIView.transition(
                            with: imageView,
                            duration: min(Double(fade) / 1_000, 10),
                            options: .transitionCrossDissolve,
                            animations: { imageView.image = image }
                        )
                    } else {
                        imageView.image = image
                    }
                    self.notifyDrawingImageChanged(nodeId: context.nodeId)
                    state.imageLoading = false
                    if releasable {
                        self.rememberResidentImage(
                            nodeId: context.nodeId,
                            source: residentSource,
                            imageView: imageView,
                            decodedKey: decodedKey
                        )
                    }
                    guard state.properties[PamConstants.onImageLoad] != nil else { return }
                    let payload = (try? WireMap.encode(
                        [
                            "uri": .text(context.source),
                            "width": .decimal(Double(image.size.width)),
                            "height": .decimal(Double(image.size.height)),
                        ],
                    )) ?? Data()
                    self.dispatchEvent(
                        context.nodeId,
                        EventKind.imageLoad.rawValue,
                        payload,
                    )
                }
            }
        }

        context.onPartial = { [weak self] context, data in
            guard let self,
                  let state = self.nodes[context.nodeId],
                  state.imageGeneration == context.generation,
                  let hostView = self.views[context.nodeId],
                  let imageView = self.imageView(for: hostView),
                  let image = UIImage(data: data) else { return }
            imageView.image = image
            self.notifyDrawingImageChanged(nodeId: context.nodeId)
        }

        context.onError = { [weak self] context, error in
            guard let self else { return }
            guard let state = self.nodes[context.nodeId],
                  state.imageGeneration == context.generation else {
                return
            }
            if context.failureTransient, attempt < PamMediaRetry.maxImageRetries {
                let delay = context.failureStatus.flatMap {
                    PamMediaRetry.delay(status: $0, retryAfter: context.failureRetryAfter, attempt: attempt)
                } ?? PamMediaRetry.backoff(attempt: attempt)
                context.retrying = true
                self.scheduleImageRetry(
                    source,
                    nodeId: context.nodeId,
                    generation: context.generation,
                    attempt: attempt + 1,
                    delay: delay
                )
                return
            }
            state.imageLoading = false
            state.imageProgressScheduled = false
            self.imageRecoveries[context.nodeId] = ImageRecovery(
                source: source,
                generation: context.generation,
                attempt: 0,
                parked: false
            )
            if state.properties[PamConstants.onImageError] == nil {
                return
            }
            let payload = (try? WireMap.encode(["error": .text(error)])) ?? Data()
            self.dispatchEvent(context.nodeId, EventKind.imageError.rawValue, payload)
        }

        context.onEnd = { [weak self] context in
            guard let self else { return }
            guard let state = self.nodes[context.nodeId],
                  state.imageGeneration == context.generation else {
                return
            }
            if context.retrying {
                // A retry is scheduled: still loading, nothing to report yet.
                if let task = context.task {
                    self.imageSessionDelegate.unregister(taskIdentifier: task.taskIdentifier)
                    self.imageLoadContexts[task.taskIdentifier] = nil
                }
                state.imageTask = nil
                return
            }
            state.imageLoading = false
            if state.properties[PamConstants.onImageLoadEnd] != nil {
                self.dispatchEvent(context.nodeId, EventKind.imageLoadEnd.rawValue, Data())
            }
            if let task = context.task {
                self.imageSessionDelegate.unregister(taskIdentifier: task.taskIdentifier)
                self.imageLoadContexts[task.taskIdentifier] = nil
            }
            state.imageTask = nil
        }

        imageSessionDelegate.register(context, for: task)
        imageLoadContexts[task.taskIdentifier] = context
        task.resume()
        if state.properties[PamConstants.onImageLoadStart] != nil {
            context.onStart?(context)
        }
    }

    private func dispatchCachedImageLoad(nodeId: Int64, source: String, image: UIImage) {
        guard let state = nodes[nodeId] else { return }
        if state.properties[PamConstants.onImageLoad] != nil {
            let payload = (try? WireMap.encode([
                "uri": .text(source),
                "width": .decimal(Double(image.size.width)),
                "height": .decimal(Double(image.size.height)),
            ])) ?? Data()
            dispatchEvent(nodeId, EventKind.imageLoad.rawValue, payload)
        }
        if state.properties[PamConstants.onImageLoadEnd] != nil {
            dispatchEvent(nodeId, EventKind.imageLoadEnd.rawValue, Data())
        }
    }

    private func dispatchImageCacheOnlyError(nodeId: Int64) {
        guard let state = nodes[nodeId] else { return }
        if state.properties[PamConstants.onImageError] != nil {
            let payload = (try? WireMap.encode([
                "error": .text("Image is not available in cache"),
            ])) ?? Data()
            dispatchEvent(nodeId, EventKind.imageError.rawValue, payload)
        }
        if state.properties[PamConstants.onImageLoadEnd] != nil {
            dispatchEvent(nodeId, EventKind.imageLoadEnd.rawValue, Data())
        }
    }

    private func dispatchImageProgress(_ state: NodeState) {
        guard state.properties[PamConstants.onImageProgress] != nil else {
            return
        }
        let payload = (try? WireMap.encode(
            [
                "loaded": .integer(state.imageProgressLoaded),
                "total": .integer(state.imageProgressTotal),
            ],
        )) ?? Data()
        dispatchEvent(
            state.id,
            EventKind.imageProgress.rawValue,
            payload,
        )
    }

    private func cancelImageLoad(for state: NodeState) {
        state.imageDecodeWork.cancel()
        state.imageDecodeWork = PamImageDecodeWork()
        state.imagePlaceholderWork.cancel()
        state.imagePlaceholderWork = PamImageDecodeWork()
        state.imagePlaceholderTask?.cancel()
        state.imagePlaceholderTask = nil
        if state.photoRequestId != PamPhotoLibrary.noRequest {
            PamPhotoLibrary.cancel(state.photoRequestId)
            state.photoRequestId = PamPhotoLibrary.noRequest
        }
        if let task = state.imageTask {
            task.cancel()
            imageSessionDelegate.unregister(taskIdentifier: task.taskIdentifier)
            imageLoadContexts[task.taskIdentifier] = nil
            state.imageTask = nil
        }
        state.imageProgressLoaded = 0
        state.imageProgressTotal = 0
        state.imageProgressScheduled = false
        state.imageLoading = false
        state.photoTargetPixels = .zero
        imageLoadContexts = imageLoadContexts.filter { _, context in
            context.nodeId != state.id
        }
    }

    private func dispatchImageLoadStart(_ state: NodeState) {
        guard let _ = state.properties[PamConstants.onImageLoadStart] else {
            return
        }
        dispatchEvent(
            state.id,
            EventKind.imageLoadStart.rawValue,
            Data(),
        )
    }

    private final class EventBridge: NSObject, UIScrollViewDelegate, UIGestureRecognizerDelegate, PamDragOwning {
        private let nodeId: Int64
        private let kind: Int
        private let dispatchEvent: (Int64, Int, Data) -> Void
        private weak var tap: UITapGestureRecognizer?
        private weak var longPress: UILongPressGestureRecognizer?
        private weak var pressPointer: UILongPressGestureRecognizer?
        private weak var directiveTouch: UILongPressGestureRecognizer?
        private weak var outsideTap: UITapGestureRecognizer?
        private weak var rippleGesture: UILongPressGestureRecognizer?
        private weak var semanticGesture: UIGestureRecognizer?
        private weak var rippleOverlay: UIView?
        private weak var directiveView: UIView?
        private var frameObservation: NSKeyValueObservation?
        private var emitsIntersect = false
        private var emitsMutate = false
        private var emitsResize = false
        private var emitsTouchStart = false
        private var emitsTouchMove = false
        private var emitsTouchEnd = false
        private var lastIntersection: Bool?
        private weak var textField: (any PamTextInputHost)?
        private weak var submitField: (any PamTextInputHost)?
        private var focusField: (any PamTextInputHost)?
        private var inputSyncMode: Int64 = 2
        private var inputDebounce: TimeInterval = 0.048
        private var pendingChange: DispatchWorkItem?
        var onPendingInputChanged: ((Bool) -> Void)?
        private var pendingChangeValue: String? {
            didSet {
                if (oldValue == nil) != (pendingChangeValue == nil) {
                    onPendingInputChanged?(pendingChangeValue != nil)
                }
            }
        }
        var pendingInputValue: String? {
            guard pendingChangeValue == textField?.inputText else { return nil }
            return pendingChangeValue
        }
        func restorePendingInput(_ value: String, deferImmediate: Bool) {
            guard value == textField?.inputText else { return }
            if inputSyncMode == 3 && deferImmediate {
                pendingChangeValue = value
            } else {
                handleTextChange(value)
            }
        }
        func flushImmediateNativeChange() {
            if inputSyncMode == 3 { onInputSyncFlush() }
        }
        func discardSupersededNativeChange() {
            guard pendingChangeValue != nil, pendingChangeValue != textField?.inputText else { return }
            pendingChange?.cancel()
            pendingChange = nil
            pendingChangeValue = nil
        }
        private weak var control: UIControl?
        private weak var scrollView: UIScrollView?
        private weak var refreshControl: PamRefreshContainer?
        private var modal: PamModalHost?
        private weak var modalView: PamModalHost?
        private var pressInKind: Int?
        private var pressOutKind: Int?
        private var pressMoveKind: Int?
        private var scrollOffset: Data = Data()
        private var scrollScheduled = false
        private var emitsScroll = false
        private var emitsEndReached = false
        private var endReachedThreshold: CGFloat = 0.5
        private var endReachedSent = false
        private var lastScrollContentLength: CGFloat = -1
        private var lastScrollViewportLength: CGFloat = -1
        private var inputSelectionStart = 0
        private var inputSelectionEnd = 0
        private var inputSelectionScheduled = false
        private var semanticGestureType = 0
        private var semanticGestureDirection = 1
        private var semanticGestureComposition = 1
        private var semanticGestureMinimumDistance: CGFloat = 12
        private var semanticGestureBegan = false
        private var emitsGestureBegin = false
        private var emitsGestureUpdate = false
        private var emitsGestureEnd = false
        private var emitsGestureCancel = false
        private var pendingGesturePayload: Data?
        private var gestureUpdateScheduled = false
        private var nativeGestureTransform = false
        private var nativeGestureMinimumScale: CGFloat = 1
        private var nativeGestureMaximumScale: CGFloat = 4
        private var nativeGestureTranslationLimitX: CGFloat = 0
        private var nativeGestureResetOnEnd = false
        private var nativeGestureFocalZoom = false
        private var nativeGestureBounds = false
        private var nativeGestureContentAspect: CGFloat = 0
        private var nativeGesture = PamNativeGestureTransform()
        private var nativeGestureApplied: PamMotionTransform?
        var nativeTransformTarget: (() -> UIView?)?
        var takeOverNativeTransform: ((UIView) -> Void)?
        private var scrollGestureStart: CGFloat = 0
        private var doubleTapEnabled = false
        private var emitsSinglePress = true
        private var doubleTapDelay: TimeInterval = 0.25
        private var lastTapPoint: CGPoint?
        private var lastTapTime: TimeInterval = 0
        private var pendingSingleTap: DispatchWorkItem?
        /// TapEffect hook: (point, gesture); the effect itself checks its trigger and `armed`.
        var onTapEffect: ((CGPoint, PamTapEffect.Trigger) -> Void)?
        private var pressInDelay: TimeInterval = 0
        private var pressOutDelay: TimeInterval = 0
        private var pendingPressIn: DispatchWorkItem?
        private var pressInEmitted = false
        var drag: PamDragController?
        private var dragRelease: PamDragRelease?
        private var emitsScrollBeginDrag = false
        private var emitsScrollEndDrag = false
        private var emitsMomentumScrollEnd = false
        private var scrollPhaseDragging = false
        private var emitsPageChange = false
        private var pageTracker = PamPageTracker()

        init(nodeId: Int64, kind: Int, dispatchEvent: @escaping (Int64, Int, Data) -> Void) {
            self.nodeId = nodeId
            self.kind = kind
            self.dispatchEvent = dispatchEvent
        }

        func attachButtonPress(_ button: UIButton) {
            #if os(tvOS)
            // The remote's select button triggers the primary action.
            button.addTarget(self, action: #selector(onButtonPress(_:event:)), for: .primaryActionTriggered)
            #else
            button.addTarget(self, action: #selector(onButtonPress(_:event:)), for: .touchUpInside)
            #endif
            control = button
        }

        /// RN double-tap pattern: with a double-tap handler the single press
        /// waits [delayMs] and is cancelled by a second nearby tap.
        func configureTaps(doubleTap: Bool, emitsPress: Bool, delayMs: Int64) {
            doubleTapEnabled = doubleTap
            emitsSinglePress = emitsPress
            doubleTapDelay = TimeInterval(min(max(delayMs, 80), 1_000)) / 1_000
        }

        func attachSubmit(_ control: UIControl) {
            control.addTarget(self, action: #selector(onSubmit), for: .touchUpInside)
            control.addTarget(self, action: #selector(onSubmit), for: .primaryActionTriggered)
            self.control = control
        }

        func attachInputSubmit(_ field: any PamTextInputHost) {
            submitField = field
            if let control = field as? UIControl {
                attachSubmit(control)
            } else if let multiline = field as? PamMultilineInputField {
                multiline.onSubmit = { [weak self] in self?.onSubmit() }
            }
        }

        func attachPress(to view: UIView) {
            let recognizer = UITapGestureRecognizer(target: self, action: #selector(onTap(_:)))
            recognizer.cancelsTouchesInView = false
            recognizer.delegate = self
            view.addGestureRecognizer(recognizer)
            tap = recognizer
        }

        /// `delayLongPress` (+ `unstable_pressDelay`) in milliseconds; RN default 500 ms.
        func attachLongPress(to view: UIView, minimumDurationMs: Int64 = 500) {
            let recognizer = UILongPressGestureRecognizer(target: self, action: #selector(onLongPress(_:)))
            recognizer.minimumPressDuration = TimeInterval(min(max(minimumDurationMs, 1), 60_000)) / 1_000
            recognizer.name = PamNestedLongPress.recognizerName
            recognizer.delegate = self
            view.addGestureRecognizer(recognizer)
            longPress = recognizer
        }

        /// A long press reaches this Pressable from a nested one only when the
        /// nested one has no `onLongPress` and this is its nearest enclosing
        /// handler, never across a scroll view (React Native responders).
        func gestureRecognizer(_ gestureRecognizer: UIGestureRecognizer, shouldReceive touch: UITouch) -> Bool {
            guard gestureRecognizer === longPress, let receiver = gestureRecognizer.view,
                  let start = touch.view else { return true }
            return PamNestedLongPress.receives(touchView: start, receiver: receiver)
        }

        func attachPressPointer(
            to view: UIView,
            pressIn: Int?,
            pressOut: Int?,
            pressMove: Int?,
            pressInDelayMs: Int64 = 0,
            pressOutDelayMs: Int64 = 0,
        ) {
            pressInKind = pressIn
            pressOutKind = pressOut
            pressMoveKind = pressMove
            pressInDelay = TimeInterval(min(max(pressInDelayMs, 0), 60_000)) / 1_000
            pressOutDelay = TimeInterval(min(max(pressOutDelayMs, 0), 60_000)) / 1_000
            let recognizer = UILongPressGestureRecognizer(
                target: self,
                action: #selector(onPressPointer(_:)),
            )
            recognizer.minimumPressDuration = 0
            recognizer.cancelsTouchesInView = false
            recognizer.delaysTouchesEnded = false
            recognizer.delegate = self
            view.addGestureRecognizer(recognizer)
            pressPointer = recognizer
        }

        func attachDirectives(
            to view: UIView,
            host: UIView,
            clickOutside: Bool,
            intersect: Bool,
            mutate: Bool,
            resize: Bool,
            touchStart: Bool,
            touchMove: Bool,
            touchEnd: Bool
        ) {
            directiveView = view
            emitsIntersect = intersect
            emitsMutate = mutate
            emitsResize = resize
            emitsTouchStart = touchStart
            emitsTouchMove = touchMove
            emitsTouchEnd = touchEnd

            if intersect || mutate || resize {
                frameObservation = view.observe(\.frame, options: [.initial, .old, .new]) {
                    [weak self] _, change in
                    self?.onDirectiveLayout(old: change.oldValue, new: change.newValue)
                }
            }
            if touchStart || touchMove || touchEnd {
                let recognizer = UILongPressGestureRecognizer(
                    target: self,
                    action: #selector(onDirectiveTouch(_:))
                )
                recognizer.minimumPressDuration = 0
                recognizer.cancelsTouchesInView = false
                recognizer.delaysTouchesEnded = false
                view.addGestureRecognizer(recognizer)
                directiveTouch = recognizer
            }
            if clickOutside {
                let recognizer = UITapGestureRecognizer(
                    target: self,
                    action: #selector(onOutsideTap(_:))
                )
                recognizer.cancelsTouchesInView = false
                recognizer.delegate = self
                host.addGestureRecognizer(recognizer)
                outsideTap = recognizer
            }
        }

        func attachRipple(
            to view: UIView,
            color: Int64,
            alpha: Double,
            radius: Double?
        ) {
            let overlay = UIView(frame: view.bounds)
            overlay.isUserInteractionEnabled = false
            overlay.autoresizingMask = [.flexibleWidth, .flexibleHeight]
            let inheritedColor: UIColor
            if color != 0 {
                inheritedColor = UIColor(argb: color)
            } else if let label = view as? UILabel {
                inheritedColor = label.textColor
            } else if let button = view as? UIButton {
                inheritedColor = button.titleColor(for: .normal) ?? button.tintColor
            } else {
                inheritedColor = view.tintColor
            }
            overlay.backgroundColor = inheritedColor.withAlphaComponent(
                CGFloat(max(0, min(1, alpha)))
            )
            overlay.alpha = 0
            overlay.layer.cornerRadius = radius.map { CGFloat($0) }
                ?? view.layer.cornerRadius
            overlay.clipsToBounds = true
            view.addSubview(overlay)

            let recognizer = UILongPressGestureRecognizer(
                target: self,
                action: #selector(onRipple(_:))
            )
            recognizer.minimumPressDuration = 0
            recognizer.cancelsTouchesInView = false
            recognizer.delaysTouchesEnded = false
            recognizer.delegate = self
            view.addGestureRecognizer(recognizer)
            rippleGesture = recognizer
            rippleOverlay = overlay
        }

        func attachSemanticGesture(
            to view: UIView,
            type: Int,
            minimumPointers: Int,
            maximumPointers: Int,
            direction: Int,
            composition: Int,
            minimumDistance: Double,
            minimumDuration: Double,
            emitsBegin: Bool,
            emitsUpdate: Bool,
            emitsEnd: Bool,
            emitsCancel: Bool,
            nativeTransform: Bool,
            nativeMinimumScale: Double,
            nativeMaximumScale: Double,
            nativeTranslationLimitX: Double,
            nativeResetOnEnd: Bool,
            nativeFocalZoom: Bool = false,
            nativeBounds: Bool = false,
            nativeContentAspect: Double = 0
        ) {
            semanticGestureType = type
            semanticGestureDirection = direction
            semanticGestureComposition = composition
            semanticGestureMinimumDistance = max(0, minimumDistance)
            emitsGestureBegin = emitsBegin
            emitsGestureUpdate = emitsUpdate
            emitsGestureEnd = emitsEnd
            emitsGestureCancel = emitsCancel
            nativeGestureTransform = nativeTransform
            nativeGestureMinimumScale = CGFloat(max(0.01, nativeMinimumScale))
            nativeGestureMaximumScale = max(
                nativeGestureMinimumScale,
                CGFloat(nativeMaximumScale)
            )
            nativeGestureTranslationLimitX = CGFloat(max(0, nativeTranslationLimitX))
            nativeGestureResetOnEnd = nativeResetOnEnd
            nativeGestureFocalZoom = nativeFocalZoom
            nativeGestureBounds = nativeBounds
            nativeGestureContentAspect = nativeContentAspect.isFinite ? CGFloat(max(0, nativeContentAspect)) : 0

            let minimum = min(max(minimumPointers, 1), 10)
            let maximum = min(max(maximumPointers, minimum), 10)
            let recognizer: UIGestureRecognizer
            switch type {
            case 1:
                let tap = UITapGestureRecognizer(
                    target: self,
                    action: #selector(onSemanticGesture(_:))
                )
                #if !os(tvOS)
                tap.numberOfTouchesRequired = minimum
                #endif
                recognizer = tap
            case 2, 5:
                let pan = PamHeldPanGestureRecognizer(
                    target: self,
                    action: #selector(onSemanticGesture(_:))
                )
                pan.minimumHoldDuration = type == 2 ? max(0, minimumDuration) : 0
                #if !os(tvOS)
                pan.minimumNumberOfTouches = minimum
                pan.maximumNumberOfTouches = maximum
                #endif
                recognizer = pan
            #if os(tvOS)
            case 3, 4:
                // No pinch or rotation on a remote: the gesture never begins.
                recognizer = UIGestureRecognizer()
                recognizer.isEnabled = false
            #else
            case 3:
                recognizer = UIPinchGestureRecognizer(
                    target: self,
                    action: #selector(onSemanticGesture(_:))
                )
            case 4:
                recognizer = UIRotationGestureRecognizer(
                    target: self,
                    action: #selector(onSemanticGesture(_:))
                )
            #endif
            default:
                let longPress = UILongPressGestureRecognizer(
                    target: self,
                    action: #selector(onSemanticGesture(_:))
                )
                longPress.minimumPressDuration = max(0.001, minimumDuration)
                #if !os(tvOS)
                longPress.numberOfTouchesRequired = minimum
                #endif
                recognizer = longPress
            }
            recognizer.cancelsTouchesInView = composition == 1
            recognizer.delegate = self
            view.addGestureRecognizer(recognizer)
            semanticGesture = recognizer
        }

        func attachTextChange(_ field: any PamTextInputHost) {
            textField = field
            if let control = field as? PamInputField {
                control.addTarget(self, action: #selector(onTextChanged(_:)), for: .editingChanged)
                control.addTarget(self, action: #selector(onInputSyncFlush), for: .editingDidEnd)
                control.addTarget(self, action: #selector(onInputSyncFlush), for: .primaryActionTriggered)
            } else if let multiline = field as? PamMultilineInputField {
                multiline.onTextChanged = { [weak self] value in self?.handleTextChange(value) }
                multiline.onSyncFlush = { [weak self] in self?.onInputSyncFlush() }
            }
        }

        /// Android `inputSyncMode` / `inputDebounceMs`: immediate (3) sends
        /// every edit, debounced (2) coalesces edits within the window, and
        /// native/blur/submit (1/4/5) hold the value until blur or submit.
        func configureInputSync(mode: Int64, debounceMs: Int64, flushImmediately: Bool = true) {
            inputSyncMode = (1...5).contains(mode) ? mode : 2
            inputDebounce = TimeInterval(min(max(debounceMs, 0), 5_000)) / 1_000
            if inputSyncMode == 3 && flushImmediately { onInputSyncFlush() }
        }

        func attachFocus(_ field: any PamTextInputHost) {
            focusField = field
            if let control = field as? PamInputField {
                control.addTarget(self, action: #selector(onFocus), for: .editingDidBegin)
            } else if let multiline = field as? PamMultilineInputField {
                multiline.onEditingBegan = { [weak self] in self?.onFocus() }
            }
        }

        func attachBlur(_ field: any PamTextInputHost) {
            focusField = field
            if let control = field as? PamInputField {
                control.addTarget(self, action: #selector(onBlur), for: .editingDidEnd)
            } else if let multiline = field as? PamMultilineInputField {
                multiline.onEditingEnded = { [weak self] in self?.onBlur() }
            }
        }

        func attachInputCallbacks(
            field: any PamTextInputHost,
            hasSelection: Bool,
            hasContentSize: Bool,
            hasKey: Bool,
            hasEndEditing: Bool,
        ) {
            if hasSelection || hasContentSize || hasKey {
                field.setInputCallbacks(
                    selection: hasSelection ? { [weak self] start, end in
                        self?.scheduleInputSelection(start: start, end: end)
                    } : nil,
                    contentSize: hasContentSize ? { [weak self] width, height in
                        self?.dispatchInputContentSize(width: width, height: height)
                    } : nil,
                    key: hasKey ? { [weak self] key in
                        self?.dispatchInputKey(key)
                    } : nil,
                )
            } else {
                field.setInputCallbacks()
            }
            if hasEndEditing {
                field.onInputEndEditing = { [weak self] value in
                    self?.dispatchInputEndEditing(value: value)
                }
            } else {
                field.onInputEndEditing = nil
            }
            textField = field
        }

        func attachControlValueChanged(_ control: UIControl) {
            control.addTarget(self, action: #selector(onToggle), for: .valueChanged)
            self.control = control
        }

        func attachScrollEvents(
            _ scroll: UIScrollView,
            isHorizontal: Bool,
            emitScroll: Bool,
            emitEndReached: Bool,
            endReachedThreshold: Double,
            emitBeginDrag: Bool = false,
            emitEndDrag: Bool = false,
            emitMomentumEnd: Bool = false,
            emitPageChange: Bool = false,
        ) {
            emitsPageChange = emitPageChange
            pageTracker.reset(Self.pageIndex(scroll))
            emitsScrollBeginDrag = emitBeginDrag
            emitsScrollEndDrag = emitEndDrag
            emitsMomentumScrollEnd = emitMomentumEnd
            scrollPhaseDragging = false
            scroll.delegate = self
            scrollView = scroll
            emitsScroll = emitScroll
            emitsEndReached = emitEndReached
            self.endReachedThreshold = CGFloat(endReachedThreshold)
            endReachedSent = false
            lastScrollContentLength = -1
            lastScrollViewportLength = -1
            scroll.isDirectionalLockEnabled = true
            scroll.alwaysBounceVertical = !isHorizontal
            scroll.alwaysBounceHorizontal = isHorizontal
        }

        func attachRefresh(_ refresh: PamRefreshContainer) {
            refresh.setOnRefresh { [weak self] in
                guard let self else { return }
                self.dispatchEvent(self.nodeId, EventKind.refresh.rawValue, Data())
            }
            refreshControl = refresh
        }

        func attachModalCallbacks(
            _ modal: PamModalHost,
            state: NodeState,
            handleRequestClose: Bool,
            handleShow: Bool,
            handleDismiss: Bool,
            handleOrientationChange: Bool,
            handleBottomSheetChange: Bool,
            handleBottomSheetDismiss: Bool,
        ) {
            modal.setCallbacks(
                onRequestClose: handleRequestClose ? { [weak self] in
                    guard let self else { return }
                    if state.properties[PamConstants.onModalRequestClose] != nil {
                        self.dispatchEvent(
                            self.nodeId,
                            EventKind.modalRequestClose.rawValue,
                            Data(),
                        )
                    }
                    if state.properties[PamConstants.onNativeEvent] != nil {
                        self.dispatchNative(
                            self.nodeId,
                            EventKind.native.rawValue,
                            EventBridge.modalDismissPayload,
                        )
                    }
                } : nil,
                onShow: handleShow ? { [weak self] in
                    guard let self else { return }
                    self.dispatchEvent(self.nodeId, EventKind.modalShow.rawValue, Data())
                } : nil,
                onDismiss: handleDismiss ? { [weak self] in
                    guard let self else { return }
                    self.dispatchEvent(self.nodeId, EventKind.modalDismiss.rawValue, Data())
                } : nil,
                onOrientationChange: handleOrientationChange ? { [weak self] orientation in
                    guard let self else { return }
                    self.dispatchEvent(
                        self.nodeId,
                        EventKind.modalOrientationChange.rawValue,
                        String(orientation).data(using: .utf8) ?? Data(),
                    )
                } : nil,
            )
            modal.setBottomSheetCallbacks(
                onChange: handleBottomSheetChange ? { [weak self] index, position in
                    guard let self else { return }
                    let payload = (try? WireMap.encode([
                        "index": .integer(Int64(index)),
                        "position": .decimal(Double(position)),
                    ])) ?? Data()
                    self.dispatchEvent(
                        self.nodeId,
                        EventKind.bottomSheetChange.rawValue,
                        payload
                    )
                } : nil,
                onDismiss: handleBottomSheetDismiss ? { [weak self] in
                    guard let self else { return }
                    self.dispatchEvent(
                        self.nodeId,
                        EventKind.bottomSheetDismiss.rawValue,
                        Data()
                    )
                } : nil
            )
            self.modal = modal
            self.modalView = modal
        }

        func detach() {
            if let tap {
                tap.view?.removeGestureRecognizer(tap)
            }
            if let longPress {
                longPress.view?.removeGestureRecognizer(longPress)
            }
            if let pressPointer {
                pressPointer.view?.removeGestureRecognizer(pressPointer)
            }
            if let directiveTouch {
                directiveTouch.view?.removeGestureRecognizer(directiveTouch)
            }
            if let outsideTap {
                outsideTap.view?.removeGestureRecognizer(outsideTap)
            }
            if let rippleGesture {
                rippleGesture.view?.removeGestureRecognizer(rippleGesture)
            }
            if let semanticGesture {
                semanticGesture.view?.removeGestureRecognizer(semanticGesture)
            }
            rippleOverlay?.removeFromSuperview()
            frameObservation?.invalidate()
            frameObservation = nil
            pendingChange?.cancel()
            pendingChange = nil
            pendingChangeValue = nil
            if let textField {
                textField.setInputCallbacks()
                textField.onInputEndEditing = nil
                if let control = textField as? PamInputField {
                    control.removeTarget(self, action: #selector(onTextChanged(_:)), for: .editingChanged)
                    control.removeTarget(self, action: #selector(onInputSyncFlush), for: .editingDidEnd)
                    control.removeTarget(self, action: #selector(onInputSyncFlush), for: .primaryActionTriggered)
                    control.removeTarget(self, action: #selector(onSubmit), for: .primaryActionTriggered)
                } else if let multiline = textField as? PamMultilineInputField {
                    multiline.onTextChanged = nil
                    multiline.onSyncFlush = nil
                }
            }
            if let multiline = submitField as? PamMultilineInputField {
                multiline.onSubmit = nil
            }
            if let focusField {
                if let control = focusField as? PamInputField {
                    control.removeTarget(self, action: #selector(onFocus), for: .editingDidBegin)
                    control.removeTarget(self, action: #selector(onBlur), for: .editingDidEnd)
                } else if let multiline = focusField as? PamMultilineInputField {
                    multiline.onEditingBegan = nil
                    multiline.onEditingEnded = nil
                }
            }
            self.focusField = nil
            pendingSingleTap?.cancel()
            pendingSingleTap = nil
            pendingPressIn?.cancel()
            pendingPressIn = nil
            pressInEmitted = false
            lastTapPoint = nil
            onTapEffect = nil
            drag = nil
            dragRelease = nil
            if let control {
                control.removeTarget(self, action: #selector(onButtonPress(_:event:)), for: .touchUpInside)
                control.removeTarget(self, action: #selector(onPress), for: .touchUpInside)
                control.removeTarget(self, action: #selector(onSubmit), for: .touchUpInside)
                control.removeTarget(self, action: #selector(onSubmit), for: .primaryActionTriggered)
                control.removeTarget(self, action: #selector(onToggle), for: .valueChanged)
            }
            if let scrollView, scrollView.delegate === self {
                scrollView.delegate = nil
            }
            if let refreshControl {
                refreshControl.setOnRefresh(nil)
            }
            if let modal {
                modal.setCallbacks(
                    onRequestClose: nil,
                    onShow: nil,
                    onDismiss: nil,
                    onOrientationChange: nil,
                )
            }
            if let modalView {
                modalView.setCallbacks(
                    onRequestClose: nil,
                    onShow: nil,
                    onDismiss: nil,
                    onOrientationChange: nil,
                )
            }
            self.tap = nil
            self.longPress = nil
            self.pressPointer = nil
            self.directiveTouch = nil
            self.outsideTap = nil
            self.rippleGesture = nil
            self.semanticGesture = nil
            self.rippleOverlay = nil
            self.directiveView = nil
            self.textField = nil
            self.submitField = nil
            self.control = nil
            self.scrollView = nil
            self.refreshControl = nil
            self.modal = nil
            self.modalView = nil
            self.pressInKind = nil
            self.pressOutKind = nil
            self.pressMoveKind = nil
            self.pendingGesturePayload = nil
            self.nativeTransformTarget = nil
            self.takeOverNativeTransform = nil
            self.nativeGestureApplied = nil
            self.gestureUpdateScheduled = false
            self.semanticGestureBegan = false
            self.emitsScroll = false
            self.emitsEndReached = false
            self.endReachedSent = false
            self.lastScrollContentLength = -1
            self.lastScrollViewportLength = -1
            self.lastIntersection = nil
        }

        @objc private func onDirectiveTouch(_ sender: UILongPressGestureRecognizer) {
            let eventKind: Int
            switch sender.state {
            case .began:
                guard emitsTouchStart else { return }
                eventKind = EventKind.touchStart.rawValue
            case .changed:
                guard emitsTouchMove else { return }
                eventKind = EventKind.touchMove.rawValue
            case .ended, .cancelled, .failed:
                guard emitsTouchEnd else { return }
                eventKind = EventKind.touchEnd.rawValue
            default:
                return
            }
            dispatchPressPointer(
                sender,
                kind: eventKind,
                locationInView: sender.location(in: sender.view),
                locationInWindow: sender.location(in: sender.view?.window)
            )
        }

        @objc private func onSemanticGesture(_ sender: UIGestureRecognizer) {
            let viewPoint = sender.location(in: sender.view)
            let windowPoint = sender.location(in: sender.view?.window)
            var translation = CGPoint.zero
            // The native transform maps the window-space translation into its
            // target's superview (parentSpaceVector); the detector-space one
            // would undo the detector's and its ancestors' transforms twice.
            var windowTranslation = CGPoint.zero
            var velocity = CGPoint.zero
            var scale: CGFloat = 1
            var rotation: CGFloat = 0
            if let pan = sender as? UIPanGestureRecognizer {
                translation = pan.translation(in: sender.view)
                windowTranslation = pan.translation(in: nil)
                velocity = pan.velocity(in: sender.view)
            }
            #if !os(tvOS)
            if let pinch = sender as? UIPinchGestureRecognizer {
                scale = pinch.scale
                velocity = CGPoint(x: pinch.velocity, y: 0)
            }
            if let rotationGesture = sender as? UIRotationGestureRecognizer {
                rotation = rotationGesture.rotation
                velocity = CGPoint(x: rotationGesture.velocity, y: 0)
            }
            #endif
            // Drag runs on the main thread every frame; PHP only sees the
            // semantic begin/end (with the chosen snap) and the settle.
            let dragging = sender is UIPanGestureRecognizer && drag?.config != nil
            nativeGestureApplied = nil
            if dragging, let drag {
                switch sender.state {
                case .began:
                    drag.begin(location: viewPoint, translation: translation)
                    drag.update(translation: translation)
                case .changed:
                    drag.update(translation: translation)
                case .ended:
                    drag.update(translation: translation)
                    dragRelease = drag.end(velocity: velocity, cancelled: false)
                case .cancelled, .failed:
                    dragRelease = drag.end(velocity: velocity, cancelled: true)
                default:
                    break
                }
            } else {
                applyNativeGestureTransform(
                    sender,
                    translation: windowTranslation,
                    scale: scale,
                    rotation: rotation
                )
            }
            defer {
                if sender.state == .ended || sender.state == .cancelled || sender.state == .failed {
                    dragRelease = nil
                    // A settle completed within the release follows the end.
                    if dragging { drag?.flushReleaseSettle() }
                }
            }

            if (semanticGestureType == 2 || semanticGestureType == 5) && !dragging {
                guard matchesSemanticDirection(translation) else {
                    if sender.state == .ended || sender.state == .cancelled {
                        emitSemanticCancel(
                            viewPoint: viewPoint,
                            windowPoint: windowPoint,
                            translation: translation,
                            velocity: velocity,
                            scale: scale,
                            rotation: rotation,
                            pointers: sender.numberOfTouches
                        )
                    }
                    return
                }
                let distance = hypot(translation.x, translation.y)
                if distance < semanticGestureMinimumDistance,
                   sender.state != .cancelled,
                   sender.state != .failed {
                    return
                }
            }

            let semanticState: Int
            let eventKind: Int
            switch sender.state {
            case .began:
                semanticGestureBegan = true
                semanticState = 1
                eventKind = EventKind.gestureBegin.rawValue
                guard emitsGestureBegin else { return }
            case .changed:
                if !semanticGestureBegan {
                    semanticGestureBegan = true
                    if emitsGestureBegin {
                        dispatchSemanticGesture(
                            kind: EventKind.gestureBegin.rawValue,
                            state: 1,
                            viewPoint: viewPoint,
                            windowPoint: windowPoint,
                            translation: translation,
                            velocity: velocity,
                            scale: scale,
                            rotation: rotation,
                            pointers: sender.numberOfTouches
                        )
                    }
                }
                semanticState = 2
                eventKind = EventKind.gestureUpdate.rawValue
                guard emitsGestureUpdate else { return }
            case .ended:
                if semanticGestureType == 1 && !semanticGestureBegan {
                    semanticGestureBegan = true
                    if emitsGestureBegin {
                        dispatchSemanticGesture(
                            kind: EventKind.gestureBegin.rawValue,
                            state: 1,
                            viewPoint: viewPoint,
                            windowPoint: windowPoint,
                            translation: translation,
                            velocity: velocity,
                            scale: scale,
                            rotation: rotation,
                            pointers: sender.numberOfTouches
                        )
                    }
                }
                semanticState = 3
                eventKind = EventKind.gestureEnd.rawValue
                semanticGestureBegan = false
                guard emitsGestureEnd else { return }
            case .cancelled, .failed:
                semanticState = sender.state == .failed ? 5 : 4
                eventKind = EventKind.gestureCancel.rawValue
                semanticGestureBegan = false
                guard emitsGestureCancel else { return }
            default:
                return
            }
            let payload = semanticGesturePayload(
                state: semanticState,
                viewPoint: viewPoint,
                windowPoint: windowPoint,
                translation: translation,
                velocity: velocity,
                scale: scale,
                rotation: rotation,
                pointers: sender.numberOfTouches
            )
            if semanticState == 2 {
                pendingGesturePayload = payload
                scheduleSemanticGestureUpdate()
            } else {
                dispatchEvent(nodeId, eventKind, payload)
            }
        }

        /// `translation`: the pan's, in window points (`translation(in: nil)`).
        private func applyNativeGestureTransform(
            _ sender: UIGestureRecognizer,
            translation: CGPoint,
            scale: CGFloat,
            rotation: CGFloat
        ) {
            guard nativeGestureTransform,
                  let child = nativeTransformTarget?() ?? sender.view?.subviews.first else { return }
            let focalZoom = nativeGestureFocalZoom && semanticGestureType == 3
            let focal = focalZoom ? sender.view.map { sender.location(in: $0) } : nil
            let pivot: CGPoint? = focalZoom ? sender.view.flatMap { detector in
                child.superview.map { $0.convert(child.center, to: detector) }
            } : nil
            if sender.state == .began {
                takeOverNativeTransform?(child)
                nativeGesture.begin(on: child, focal: focal)
                if focalZoom {
                    PamNativeGestureTransform.focalZoomTargets.insert(ObjectIdentifier(child))
                }
                if nativeGestureBounds, (2...5).contains(semanticGestureType) {
                    PamNativeGestureTransform.boundedGestures[ObjectIdentifier(child), default: 0] += 1
                }
            }
            nativeGestureApplied = nativeGesture.apply(
                on: child,
                type: semanticGestureType,
                translation: translation,
                scale: scale,
                rotation: rotation,
                minimumScale: nativeGestureMinimumScale,
                maximumScale: nativeGestureMaximumScale,
                translationLimitX: nativeGestureTranslationLimitX,
                focal: focal,
                pivot: pivot,
                bounds: nativeGestureBounds,
                contentAspect: nativeGestureContentAspect
            )
            if focalZoom, sender.state == .ended || sender.state == .cancelled || sender.state == .failed {
                PamNativeGestureTransform.focalZoomTargets.remove(ObjectIdentifier(child))
            }
            if nativeGestureBounds, (2...5).contains(semanticGestureType),
               sender.state == .ended || sender.state == .cancelled || sender.state == .failed {
                let key = ObjectIdentifier(child)
                let remaining = max(0, (PamNativeGestureTransform.boundedGestures[key] ?? 1) - 1)
                PamNativeGestureTransform.boundedGestures[key] = remaining == 0 ? nil : remaining
                // The last bounded gesture on the surface settles it (RN OPEN_SPRING).
                if remaining == 0 {
                    let current = PamMotionTarget.transform(of: child)
                    let resting = PamNativeGestureTransform.settled(
                        current,
                        in: child,
                        contentAspect: nativeGestureContentAspect,
                        maximumScale: nativeGestureMaximumScale
                    )
                    nativeGestureApplied = resting
                    takeOverNativeTransform?(child)
                    if UIAccessibility.isReduceMotionEnabled {
                        PamMotionTarget.setTransform(resting, on: child)
                    } else {
                        UIView.animate(
                            withDuration: 0.32,
                            delay: 0,
                            usingSpringWithDamping: 1,
                            initialSpringVelocity: 0,
                            options: [.beginFromCurrentState, .allowUserInteraction]
                        ) {
                            PamMotionTarget.setTransform(resting, on: child)
                        }
                    }
                }
            }
            if nativeGestureResetOnEnd,
               sender.state == .ended || sender.state == .cancelled || sender.state == .failed {
                UIView.animate(
                    withDuration: 0.18,
                    delay: 0,
                    options: [.curveEaseOut, .beginFromCurrentState]
                ) {
                    PamMotionTarget.setTransform(self.nativeGesture.base, on: child)
                }
            }
        }

        private func emitSemanticCancel(
            viewPoint: CGPoint,
            windowPoint: CGPoint,
            translation: CGPoint,
            velocity: CGPoint,
            scale: CGFloat,
            rotation: CGFloat,
            pointers: Int
        ) {
            guard semanticGestureBegan, emitsGestureCancel else { return }
            semanticGestureBegan = false
            dispatchSemanticGesture(
                kind: EventKind.gestureCancel.rawValue,
                state: 4,
                viewPoint: viewPoint,
                windowPoint: windowPoint,
                translation: translation,
                velocity: velocity,
                scale: scale,
                rotation: rotation,
                pointers: pointers
            )
        }

        private func dispatchSemanticGesture(
            kind: Int,
            state: Int,
            viewPoint: CGPoint,
            windowPoint: CGPoint,
            translation: CGPoint,
            velocity: CGPoint,
            scale: CGFloat,
            rotation: CGFloat,
            pointers: Int
        ) {
            dispatchEvent(
                nodeId,
                kind,
                semanticGesturePayload(
                    state: state,
                    viewPoint: viewPoint,
                    windowPoint: windowPoint,
                    translation: translation,
                    velocity: velocity,
                    scale: scale,
                    rotation: rotation,
                    pointers: pointers
                )
            )
        }

        private func semanticGesturePayload(
            state: Int,
            viewPoint: CGPoint,
            windowPoint: CGPoint,
            translation: CGPoint,
            velocity: CGPoint,
            scale: CGFloat,
            rotation: CGFloat,
            pointers: Int
        ) -> Data {
            var values: [String: WireValue] = [
                "type": .integer(Int64(semanticGestureType)),
                "state": .integer(Int64(state)),
                "x": .decimal(viewPoint.x),
                "y": .decimal(viewPoint.y),
                "pageX": .decimal(windowPoint.x),
                "pageY": .decimal(windowPoint.y),
                "translationX": .decimal(translation.x),
                "translationY": .decimal(translation.y),
                "velocityX": .decimal(velocity.x),
                "velocityY": .decimal(velocity.y),
                "scale": .decimal(scale),
                "rotation": .decimal(rotation),
                "pointerCount": .integer(Int64(max(pointers, 1))),
                "timestamp": .integer(
                    Int64(ProcessInfo.processInfo.systemUptime * 1_000)
                ),
                "snapIndex": .integer(Int64(dragRelease?.snapIndex ?? -1)),
                "thresholdReached": .flag(dragRelease?.thresholdReached ?? false),
            ]
            if let applied = nativeGestureApplied {
                values.merge(applied.gesturePayload) { _, native in native }
            }
            return (try? WireMap.encode(values)) ?? Data()
        }

        private func scheduleSemanticGestureUpdate() {
            guard !gestureUpdateScheduled else { return }
            gestureUpdateScheduled = true
            DispatchQueue.main.async { [weak self] in
                guard let self else { return }
                self.gestureUpdateScheduled = false
                guard let payload = self.pendingGesturePayload else { return }
                self.pendingGesturePayload = nil
                self.dispatchEvent(
                    self.nodeId,
                    EventKind.gestureUpdate.rawValue,
                    payload
                )
            }
        }

        private func matchesSemanticDirection(_ translation: CGPoint) -> Bool {
            switch semanticGestureDirection {
            case 2: return translation.x < 0 && abs(translation.x) >= abs(translation.y)
            case 3: return translation.x > 0 && abs(translation.x) >= abs(translation.y)
            case 4: return translation.y < 0 && abs(translation.y) >= abs(translation.x)
            case 5: return translation.y > 0 && abs(translation.y) >= abs(translation.x)
            case 6: return abs(translation.x) >= abs(translation.y)
            case 7: return abs(translation.y) >= abs(translation.x)
            default: return true
            }
        }

        @objc private func onOutsideTap(_ sender: UITapGestureRecognizer) {
            guard sender.state == .ended, let view = directiveView else { return }
            let point = sender.location(in: view)
            if !view.bounds.contains(point) {
                let windowPoint = sender.location(in: view.window)
                let payload = (try? WireMap.encode([
                    "pageX": .decimal(windowPoint.x),
                    "pageY": .decimal(windowPoint.y),
                ])) ?? Data()
                dispatchEvent(nodeId, EventKind.clickOutside.rawValue, payload)
            }
        }

        @objc private func onRipple(_ sender: UILongPressGestureRecognizer) {
            guard let overlay = rippleOverlay else { return }
            if PamMotionPolicy.isReduced {
                overlay.alpha = sender.state == .began ? 1 : 0
                return
            }
            switch sender.state {
            case .began:
                UIView.animate(
                    withDuration: 0.075,
                    delay: 0,
                    options: [.beginFromCurrentState, .allowUserInteraction]
                ) {
                    overlay.alpha = 1
                }
            case .ended, .cancelled, .failed:
                UIView.animate(
                    withDuration: 0.18,
                    delay: 0,
                    options: [.beginFromCurrentState, .allowUserInteraction]
                ) {
                    overlay.alpha = 0
                }
            default:
                break
            }
        }

        /// Axis-locked pans (drags, horizontal/vertical direction) only begin
        /// on their axis so rows still scroll their list (gesture-handler
        /// activeOffset/failOffset semantics).
        func gestureRecognizerShouldBegin(_ gestureRecognizer: UIGestureRecognizer) -> Bool {
            guard gestureRecognizer === semanticGesture,
                  let pan = gestureRecognizer as? UIPanGestureRecognizer else { return true }
            let velocity = pan.velocity(in: pan.view)
            let onAxis: Bool
            if let config = drag?.config {
                onAxis = config.horizontal ? abs(velocity.x) > abs(velocity.y) : abs(velocity.y) > abs(velocity.x)
            } else {
                switch semanticGestureDirection {
                case 2, 3, 6: onAxis = abs(velocity.x) > abs(velocity.y)
                case 4, 5, 7: onAxis = abs(velocity.y) > abs(velocity.x)
                default: onAxis = true
                }
            }
            return onAxis && !contentTakesDrag(pan)
        }

        /// A pan that shares the touch with its content (simultaneous, or a
        /// race) lets a scroll view under the finger inside it keep a drag it
        /// can still move with: a dismiss drag around a list scrolled down
        /// scrolls the list, and the two never move together (Android
        /// parity). Nested detectors compose as configured. An exclusive pan
        /// cancels its content's touches.
        private func contentTakesDrag(_ pan: UIPanGestureRecognizer) -> Bool {
            guard semanticGestureType == 2, semanticGestureComposition != 1, let view = pan.view else { return false }
            let translation = pan.translation(in: view)
            let velocity = pan.velocity(in: view)
            let motion = (abs(velocity.x) + abs(velocity.y)) > 1 ? velocity : translation
            let horizontal = abs(motion.x) >= abs(motion.y)
            let along = horizontal ? motion.x : motion.y
            let location = pan.location(in: view)
            let start = CGPoint(x: location.x - translation.x, y: location.y - translation.y)
            guard let hit = view.hitTest(start, with: nil), hit !== view else { return false }
            return PamGestureArbiter.scrollOwnership(
                from: hit,
                upTo: view,
                horizontal: horizontal,
                sign: along >= 0 ? 1 : -1
            ) >= PamGestureArbiter.directional
        }

        /// How this node's pan or swipe owns a drag ([PamGestureArbiter]):
        /// a zoomed surface owns every drag, a pan the ones its direction
        /// (and its Drag's axis) admits, and a pan from the first point (a
        /// scrubber) owns them like a slider.
        func dragOwnership(of recognizer: UIGestureRecognizer, horizontal: Bool, sign: CGFloat) -> Int {
            guard recognizer === semanticGesture, recognizer.isEnabled,
                  recognizer is UIPanGestureRecognizer else { return PamGestureArbiter.noOwner }
            if zoomedPanOwnsTouch { return PamGestureArbiter.exclusive }
            guard semanticGestureType == 2 || semanticGestureType == 5 else { return PamGestureArbiter.noOwner }
            if let config = drag?.config, config.horizontal != horizontal { return PamGestureArbiter.noOwner }
            let admits: Bool
            switch semanticGestureDirection {
            case 2: admits = horizontal && sign < 0
            case 3: admits = horizontal && sign > 0
            case 4: admits = !horizontal && sign < 0
            case 5: admits = !horizontal && sign > 0
            case 6: admits = horizontal
            case 7: admits = !horizontal
            default: admits = true
            }
            guard admits else { return PamGestureArbiter.noOwner }
            return immediatePanOwnsTouch ? PamGestureArbiter.exclusive : PamGestureArbiter.directional
        }

        /// While a native transform shows its content zoomed in, a drag
        /// over it pans the content for the whole touch: pans of ancestors
        /// (a pager's scroll, a navigator's swipe-back) wait for it, even at
        /// the content edge, so a zoomed photo never leaves the screen. At
        /// scale 1 nothing changes (Android parity).
        var zoomedPanOwnsTouch: Bool {
            guard nativeGestureTransform, drag?.config == nil,
                  semanticGesture is UIPanGestureRecognizer,
                  let child = nativeTransformTarget?() ?? semanticGesture?.view?.subviews.first else { return false }
            return PamNativeGestureTransform.zoomedContentOwnsPan(scale: PamMotionTarget.transform(of: child).scaleX)
        }

        /// A pan from the first point (scrubber, slider, handle) that is not
        /// simultaneous owns its axis like a slider: ancestor pans (a pager's
        /// scroll, a dismiss drag) wait for it to fail, which an off-axis
        /// drag does at once in gestureRecognizerShouldBegin (Android parity).
        var immediatePanOwnsTouch: Bool {
            semanticGesture is UIPanGestureRecognizer && semanticGestureType == 2 &&
                semanticGestureMinimumDistance <= 0 && semanticGestureComposition != 2
        }

        private func isAncestorPan(_ other: UIGestureRecognizer, of recognizer: UIGestureRecognizer) -> Bool {
            guard other is UIPanGestureRecognizer, let mine = recognizer.view,
                  let theirs = other.view, theirs !== mine else { return false }
            return mine.isDescendant(of: theirs)
        }

        func gestureRecognizer(
            _ gestureRecognizer: UIGestureRecognizer,
            shouldBeRequiredToFailBy otherGestureRecognizer: UIGestureRecognizer
        ) -> Bool {
            gestureRecognizer === semanticGesture && (zoomedPanOwnsTouch || immediatePanOwnsTouch) &&
                isAncestorPan(otherGestureRecognizer, of: gestureRecognizer)
        }

        func gestureRecognizer(
            _ gestureRecognizer: UIGestureRecognizer,
            shouldRecognizeSimultaneouslyWith otherGestureRecognizer: UIGestureRecognizer
        ) -> Bool {
            if gestureRecognizer === semanticGesture {
                if zoomedPanOwnsTouch, isAncestorPan(otherGestureRecognizer, of: gestureRecognizer) { return false }
                return semanticGestureComposition == 2
            }
            if gestureRecognizer === pressPointer, pressMoveKind == nil {
                // A press-in/out observer (began on touch down) must not hold
                // the touch against a parent scroll view's pan: like RN, the
                // list still scrolls and the scroll cancels the press. Pointer
                // tracking with onPressMove (scrubbers) keeps exclusivity.
                return true
            }
            if gestureRecognizer === tap || gestureRecognizer === longPress || gestureRecognizer === pressPointer {
                // Press-in/out, long press and tap of one node coexist (hold
                // to record); other views keep UIKit's exclusivity.
                return otherGestureRecognizer.view === gestureRecognizer.view
            }
            return true
        }

        private func onDirectiveLayout(old: CGRect?, new: CGRect?) {
            guard let view = directiveView, let frame = new else { return }
            if emitsResize, old?.size != frame.size {
                let payload = (try? WireMap.encode([
                    "width": .decimal(frame.width),
                    "height": .decimal(frame.height),
                ])) ?? Data()
                dispatchEvent(nodeId, EventKind.resize.rawValue, payload)
            }
            if emitsMutate, old != frame {
                let payload = (try? WireMap.encode([
                    "x": .decimal(frame.minX),
                    "y": .decimal(frame.minY),
                    "width": .decimal(frame.width),
                    "height": .decimal(frame.height),
                ])) ?? Data()
                dispatchEvent(nodeId, EventKind.mutate.rawValue, payload)
            }
            if emitsIntersect {
                let intersecting = view.window != nil &&
                    !view.isHidden &&
                    view.alpha > 0 &&
                    view.convert(view.bounds, to: nil).intersects(UIScreen.main.bounds)
                if lastIntersection != intersecting {
                    lastIntersection = intersecting
                    let payload = (try? WireMap.encode([
                        "intersecting": .flag(intersecting),
                    ])) ?? Data()
                    dispatchEvent(nodeId, EventKind.intersect.rawValue, payload)
                }
            }
        }

        func scrollViewDidScroll(_ scrollView: UIScrollView) {
            let isHorizontal = scrollView.alwaysBounceHorizontal && !scrollView.alwaysBounceVertical
            dispatchEndReachedIfNeeded(scrollView, isHorizontal: isHorizontal)
            if emitsPageChange {
                dispatchPageChangeIfNeeded(scrollView)
            }

            guard emitsScroll else {
                return
            }

            let logical = (scrollView as? PamContentScrollView)?.pamLogicalContentOffset ?? scrollView.contentOffset
            let offset = isHorizontal ? logical.x : logical.y
            scrollOffset = "\(offset)".data(using: .utf8) ?? Data()
            if scrollScheduled {
                return
            }
            scrollScheduled = true
            DispatchQueue.main.async { [weak self] in
                guard let self else { return }
                guard self.scrollScheduled else { return }
                self.scrollScheduled = false
                self.dispatchEvent(
                    self.nodeId,
                    EventKind.scroll.rawValue,
                    self.scrollOffset,
                )
            }
        }

        func scrollViewWillBeginDragging(_ scrollView: UIScrollView) {
            scrollPhaseDragging = true
            if emitsScrollBeginDrag {
                dispatchScrollPhase(scrollView, kind: EventKind.scrollBeginDrag.rawValue, velocity: .zero)
            }
            if let list = scrollView as? PamVirtualListView {
                scrollGestureStart = list.horizontal ? list.contentOffset.x : list.contentOffset.y
                list.pamFlingTarget = nil
                list.pamScrollMoved = true
            }
            guard let scroll = scrollView as? PamAnchoredScrollView else { return }
            scrollGestureStart = scroll.horizontal
                ? scroll.contentOffset.x
                : scroll.contentOffset.y
        }

        func scrollViewDidEndDragging(_ scrollView: UIScrollView, willDecelerate decelerate: Bool) {
            if scrollPhaseDragging {
                // willEndDragging normally reports first; this covers cancels.
                scrollPhaseDragging = false
                if emitsScrollEndDrag {
                    dispatchScrollPhase(scrollView, kind: EventKind.scrollEndDrag.rawValue, velocity: .zero)
                }
            }
            if !decelerate && emitsMomentumScrollEnd {
                dispatchScrollPhase(scrollView, kind: EventKind.momentumScrollEnd.rawValue, velocity: .zero)
            }
        }

        func scrollViewDidEndDecelerating(_ scrollView: UIScrollView) {
            (scrollView as? PamVirtualListView)?.pamFlingTarget = nil
            guard emitsMomentumScrollEnd else { return }
            dispatchScrollPhase(scrollView, kind: EventKind.momentumScrollEnd.rawValue, velocity: .zero)
        }

        /// `ScrollPhaseEvent`: offset, release velocity (points/s, positive
        /// towards larger offsets), page index and RN `contentSize` /
        /// `layoutMeasurement` (the content's end distance for handlers).
        private func dispatchScrollPhase(_ scrollView: UIScrollView, kind: Int, velocity: CGPoint) {
            let insets = scrollView.adjustedContentInset
            let padding = (scrollView as? PamContentScrollView)?.pamContentPadding ?? .zero
            let logical = (scrollView as? PamContentScrollView)?.pamLogicalContentOffset ?? scrollView.contentOffset
            let payload = (try? WireMap.encode([
                "x": .decimal(logical.x),
                "y": .decimal(logical.y),
                "velocityX": .decimal(velocity.x),
                "velocityY": .decimal(velocity.y),
                "page": .integer(Int64(Self.pageIndex(scrollView))),
                "contentWidth": .decimal(scrollView.contentSize.width + padding.left + padding.right),
                "contentHeight": .decimal(scrollView.contentSize.height + padding.top + padding.bottom),
                // Minus the trailing insets: contentSize - layout - offset is
                // then the distance to the end, as on Android.
                "layoutWidth": .decimal(scrollView.bounds.width - insets.right + padding.right),
                "layoutHeight": .decimal(scrollView.bounds.height - insets.bottom + padding.bottom),
            ])) ?? Data()
            dispatchEvent(nodeId, kind, payload)
        }

        /// `on:pageChange`: checked on every scroll step, dispatched only
        /// when the rounded page changes (mid-drag), never per frame.
        private func dispatchPageChangeIfNeeded(_ scrollView: UIScrollView) {
            let page = Self.pageIndex(scrollView)
            guard let previous = pageTracker.advance(page) else { return }
            let payload = (try? WireMap.encode([
                "page": .integer(Int64(page)),
                "previousPage": .integer(Int64(previous)),
            ])) ?? Data()
            dispatchEvent(nodeId, EventKind.pageChange.rawValue, payload)
        }

        static func pageIndex(_ scrollView: UIScrollView) -> Int {
            if let list = scrollView as? PamVirtualListView {
                return list.pageIndex()
            }
            guard let scroll = scrollView as? PamAnchoredScrollView else { return 0 }
            let extent = scroll.pamSnapInterval > 0
                ? scroll.pamSnapInterval
                : (scroll.horizontal
                    ? scroll.bounds.width - scroll.adjustedContentInset.left - scroll.adjustedContentInset.right
                    : scroll.bounds.height - scroll.adjustedContentInset.top - scroll.adjustedContentInset.bottom)
            guard extent > 0 else { return 0 }
            let offset = scroll.horizontal ? scroll.contentOffset.x : scroll.contentOffset.y
            return max(0, Int((offset / extent).rounded()))
        }

        func scrollViewWillEndDragging(
            _ scrollView: UIScrollView,
            withVelocity velocity: CGPoint,
            targetContentOffset: UnsafeMutablePointer<CGPoint>
        ) {
            // After any paging adjustment below: where the fling lands.
            defer { (scrollView as? PamVirtualListView)?.pamFlingTarget = targetContentOffset.pointee }
            if scrollPhaseDragging {
                scrollPhaseDragging = false
                if emitsScrollEndDrag {
                    dispatchScrollPhase(
                        scrollView,
                        kind: EventKind.scrollEndDrag.rawValue,
                        velocity: CGPoint(x: velocity.x * 1_000, y: velocity.y * 1_000)
                    )
                }
            }
            if let list = scrollView as? PamVirtualListView, list.pamPagingEnabled {
                let horizontal = list.horizontal
                let position = horizontal ? list.contentOffset.x : list.contentOffset.y
                let maximum = horizontal
                    ? max(-list.adjustedContentInset.left, list.contentSize.width - list.bounds.width + list.adjustedContentInset.right)
                    : max(-list.adjustedContentInset.top, list.contentSize.height - list.bounds.height + list.adjustedContentInset.bottom)
                let target = PamVirtualListView.itemPageTarget(
                    starts: list.pamItemStarts,
                    start: scrollGestureStart,
                    position: position,
                    velocity: (horizontal ? velocity.x : velocity.y) * 1_000,
                    maximum: maximum
                )
                if horizontal {
                    targetContentOffset.pointee.x = target
                } else {
                    targetContentOffset.pointee.y = target
                }
                return
            }
            guard let scroll = scrollView as? PamAnchoredScrollView else { return }
            let extent = scroll.primaryPageExtent
            guard extent > 0 else { return }
            let horizontal = scroll.horizontal
            let position = horizontal ? scroll.contentOffset.x : scroll.contentOffset.y
            let maximum = horizontal
                ? max(-scroll.adjustedContentInset.left, scroll.contentSize.width - scroll.bounds.width + scroll.adjustedContentInset.right)
                : max(-scroll.adjustedContentInset.top, scroll.contentSize.height - scroll.bounds.height + scroll.adjustedContentInset.bottom)
            let pointsPerSecond = (horizontal ? velocity.x : velocity.y) * 1_000
            let target = PamAnchoredScrollView.onePageTarget(
                start: scrollGestureStart,
                position: position,
                velocity: pointsPerSecond,
                extent: extent,
                maximum: maximum
            )
            if horizontal {
                targetContentOffset.pointee.x = target
            } else {
                targetContentOffset.pointee.y = target
            }
        }

        private func dispatchEndReachedIfNeeded(
            _ scrollView: UIScrollView,
            isHorizontal: Bool,
        ) {
            guard emitsEndReached else {
                return
            }

            let inset = scrollView.adjustedContentInset
            let contentLength = isHorizontal
                ? scrollView.contentSize.width
                : scrollView.contentSize.height
            let viewportLength = isHorizontal
                ? scrollView.bounds.width - inset.left - inset.right
                : scrollView.bounds.height - inset.top - inset.bottom

            guard contentLength > 0, viewportLength > 0 else {
                return
            }

            if contentLength != lastScrollContentLength ||
                viewportLength != lastScrollViewportLength {
                lastScrollContentLength = contentLength
                lastScrollViewportLength = viewportLength
                endReachedSent = false
            }

            guard !endReachedSent else {
                return
            }

            let offset = isHorizontal
                ? scrollView.contentOffset.x + inset.left
                : scrollView.contentOffset.y + inset.top
            var distanceFromEnd = contentLength - (offset + viewportLength)
            // A running fling toward the end counts where it will rest
            // (UIScrollView's projected target), so the next page is asked
            // for before the list rests at a temporary end (Android).
            if let list = scrollView as? PamVirtualListView, list.isDecelerating, let target = list.pamFlingTarget {
                let remaining = isHorizontal ? target.x - scrollView.contentOffset.x : target.y - scrollView.contentOffset.y
                if remaining > 0 { distanceFromEnd -= remaining }
            }
            guard distanceFromEnd <= viewportLength * endReachedThreshold else {
                return
            }

            endReachedSent = true
            dispatchEvent(nodeId, EventKind.endReached.rawValue, Data())
        }

        @objc private func onPress() {
            dispatchEvent(nodeId, kind, Data())
        }

        /// Touch presses carry the release point; accessibility activations
        /// (no touches) report the centre, like Android.
        @objc private func onButtonPress(_ sender: UIControl, event: UIEvent) {
            let touch = event.allTouches?.first
            let point = touch?.location(in: sender) ?? CGPoint(x: sender.bounds.midX, y: sender.bounds.midY)
            let page = touch?.location(in: nil) ?? sender.convert(point, to: nil)
            handleTap(point: point, page: page)
        }

        @objc private func onTap(_ sender: UITapGestureRecognizer) {
            guard sender.state == .ended, let view = sender.view else { return }
            handleTap(point: sender.location(in: view), page: sender.location(in: nil))
        }

        private func handleTap(point: CGPoint, page: CGPoint) {
            let payload = Self.pointerPayload(point: point, page: page)
            guard doubleTapEnabled else {
                onTapEffect?(point, .tap)
                if emitsSinglePress { dispatchEvent(nodeId, kind, payload) }
                return
            }
            let now = ProcessInfo.processInfo.systemUptime
            if let previous = lastTapPoint,
               now - lastTapTime <= doubleTapDelay,
               hypot(point.x - previous.x, point.y - previous.y) <= Self.doubleTapSlop {
                pendingSingleTap?.cancel()
                pendingSingleTap = nil
                lastTapPoint = nil
                onTapEffect?(point, .doubleTap)
                dispatchEvent(nodeId, EventKind.doubleTap.rawValue, payload)
                return
            }
            lastTapPoint = point
            lastTapTime = now
            guard emitsSinglePress else { return }
            pendingSingleTap?.cancel()
            let work = DispatchWorkItem { [weak self] in
                guard let self else { return }
                self.pendingSingleTap = nil
                self.onTapEffect?(point, .tap)
                self.dispatchEvent(self.nodeId, self.kind, payload)
            }
            pendingSingleTap = work
            DispatchQueue.main.asyncAfter(deadline: .now() + doubleTapDelay, execute: work)
        }

        private static let doubleTapSlop: CGFloat = 100

        private static func pointerPayload(point: CGPoint, page: CGPoint) -> Data {
            (try? WireMap.encode([
                "x": .decimal(point.x),
                "y": .decimal(point.y),
                "pageX": .decimal(page.x),
                "pageY": .decimal(page.y),
                "timestamp": .integer(Int64(ProcessInfo.processInfo.systemUptime * 1000)),
                "pointerId": .integer(0),
            ])) ?? Data()
        }

        @objc private func onLongPress(_ sender: UILongPressGestureRecognizer) {
            guard sender.state == .began else { return }
            let view = sender.view
            let point = view.map { sender.location(in: $0) } ?? .zero
            dispatchEvent(
                nodeId,
                EventKind.longPress.rawValue,
                Self.pointerPayload(point: point, page: sender.location(in: nil))
            )
        }

        @objc private func onSubmit() {
            let payload = (try? WireMap.encode([
                "value": .text(submitField?.inputText ?? ""),
            ])) ?? Data()
            dispatchEvent(nodeId, EventKind.submit.rawValue, payload)
        }

        @objc private func onPressPointer(_ sender: UILongPressGestureRecognizer) {
            let point = sender.location(in: sender.view)
            let page = sender.location(in: sender.view?.window)
            switch sender.state {
            case .began:
                pendingPressIn?.cancel()
                pressInEmitted = false
                if pressInDelay <= 0 {
                    emitPressIn(sender, point: point, page: page)
                } else {
                    let work = DispatchWorkItem { [weak self, weak sender] in
                        guard let self, let sender else { return }
                        self.pendingPressIn = nil
                        self.emitPressIn(sender, point: point, page: page)
                    }
                    pendingPressIn = work
                    DispatchQueue.main.asyncAfter(deadline: .now() + pressInDelay, execute: work)
                }
            case .ended, .cancelled, .failed:
                if let pending = pendingPressIn {
                    pending.cancel()
                    pendingPressIn = nil
                    // A completed tap shorter than the press-in delay still
                    // reports press-in before press-out (RN/Android order).
                    if sender.state == .ended { emitPressIn(sender, point: point, page: page) }
                }
                guard pressInEmitted else { return }
                pressInEmitted = false
                guard let pressOutKind else { return }
                let emit: () -> Void = { [weak self] in
                    guard let self else { return }
                    self.dispatchPressPointer(
                        sender,
                        kind: pressOutKind,
                        locationInView: point,
                        locationInWindow: page,
                    )
                }
                if pressOutDelay <= 0 {
                    emit()
                } else {
                    DispatchQueue.main.asyncAfter(deadline: .now() + pressOutDelay, execute: emit)
                }
            case .changed:
                guard let pressMoveKind else { return }
                dispatchPressPointer(sender, kind: pressMoveKind, locationInView: point, locationInWindow: page)
            default:
                return
            }
        }

        private func emitPressIn(_ sender: UILongPressGestureRecognizer, point: CGPoint, page: CGPoint) {
            guard !pressInEmitted else { return }
            pressInEmitted = true
            guard let pressInKind else { return }
            dispatchPressPointer(sender, kind: pressInKind, locationInView: point, locationInWindow: page)
        }

        @objc private func onTextChanged(_ sender: UITextField) {
            guard let field = sender as? PamInputField else {
                return
            }
            if field.suppressTextChangeEvents {
                return
            }
            handleTextChange(field.inputText)
        }

        private func handleTextChange(_ value: String) {
            switch inputSyncMode {
            case 3:
                pendingChange?.cancel()
                pendingChange = nil
                pendingChangeValue = nil
                dispatchTextChange(value)
            case 2:
                pendingChange?.cancel()
                pendingChangeValue = value
                guard inputDebounce > 0 else {
                    pendingChange = nil
                    onInputSyncFlush()
                    return
                }
                let work = DispatchWorkItem { [weak self] in self?.onInputSyncFlush() }
                pendingChange = work
                DispatchQueue.main.asyncAfter(deadline: .now() + inputDebounce, execute: work)
            default:
                pendingChangeValue = value
            }
        }

        /// A press elsewhere drains a native-synced or debounced value still
        /// on the device, so the pressed action sees what the editor shows.
        func flushPendingNativeChange() {
            guard pendingChangeValue != nil else { return }
            onInputSyncFlush()
        }

        /// Sends the coalesced value (debounce window elapsed, blur or submit).
        @objc private func onInputSyncFlush() {
            pendingChange?.cancel()
            pendingChange = nil
            guard let value = pendingChangeValue else { return }
            pendingChangeValue = nil
            // An authored value may have replaced this draft while its
            // debounce/handler update was pending. Stale controlled echoes
            // already rejected by the field leave inputText unchanged.
            guard value == textField?.inputText else { return }
            dispatchTextChange(value)
        }

        private func dispatchTextChange(_ value: String) {
            textField?.recordDispatchedValue(value)
            // Same contract as Android and the other iOS change events: the
            // payload is the UTF-8 text itself (PHP binds it as the value).
            dispatchEvent(nodeId, EventKind.change.rawValue, Data(value.utf8))
        }

        @objc private func onToggle() {
            guard let control = control as? PamVuetifySwitch else {
                dispatchEvent(nodeId, EventKind.toggle.rawValue, Data())
                return
            }
            // Android sends "1"/"0".
            dispatchEvent(nodeId, EventKind.toggle.rawValue, Data((control.isOn ? "1" : "0").utf8))
        }

        @objc private func onFocus() {
            dispatchEvent(nodeId, EventKind.focus.rawValue, Data())
        }

        @objc private func onBlur() {
            dispatchEvent(nodeId, EventKind.blur.rawValue, Data())
        }

        private func dispatchPressPointer(
            _ gesture: UILongPressGestureRecognizer,
            kind: Int,
            locationInView: CGPoint,
            locationInWindow: CGPoint?,
        ) {
            let location = locationInWindow ?? .zero
            let payload = (try? WireMap.encode([
                "x": .decimal(locationInView.x),
                "y": .decimal(locationInView.y),
                "pageX": .decimal(location.x),
                "pageY": .decimal(location.y),
                "timestamp": .integer(Int64(ProcessInfo.processInfo.systemUptime * 1000)),
                "pointerId": .integer(0),
            ])) ?? Data()
            dispatchEvent(nodeId, kind, payload)
        }

        private func scheduleInputSelection(start: Int, end: Int) {
            inputSelectionStart = start
            inputSelectionEnd = end
            if inputSelectionScheduled {
                return
            }
            inputSelectionScheduled = true
            DispatchQueue.main.async { [weak self] in
                guard let self else { return }
                self.inputSelectionScheduled = false
                self.dispatchInputSelection(start: self.inputSelectionStart, end: self.inputSelectionEnd)
            }
        }

        private func dispatchInputEndEditing(value: String) {
            dispatchEvent(nodeId, EventKind.inputEndEditing.rawValue, Data(value.utf8))
        }

        private func dispatchInputSelection(start: Int, end: Int) {
            let payload = (try? WireMap.encode([
                "start": .integer(Int64(start)),
                "end": .integer(Int64(end)),
            ])) ?? Data()
            dispatchEvent(
                nodeId,
                EventKind.inputSelectionChange.rawValue,
                payload,
            )
        }

        private func dispatchInputContentSize(width: Int, height: Int) {
            let payload = (try? WireMap.encode([
                "width": .decimal(Double(width)),
                "height": .decimal(Double(height)),
            ])) ?? Data()
            dispatchEvent(
                nodeId,
                EventKind.inputContentSizeChange.rawValue,
                payload,
            )
        }

        private func dispatchInputKey(_ key: String) {
            let payload = (try? WireMap.encode(["key": .text(key)])) ?? Data()
            dispatchEvent(
                nodeId,
                EventKind.inputKeyPress.rawValue,
                payload,
            )
        }

        private func dispatchNative(_ nodeId: Int64, _ kind: Int, _ payload: Data) {
            dispatchEvent(nodeId, kind, payload)
        }

        private static let modalDismissPayload = (try? WireMap.encode(
            [
                "action": .integer(1),
                "dismissed": .flag(true),
            ],
        )) ?? Data()
    }
}

private extension NodeKind {
    var isContainer: Bool {
        switch self {
        case .text, .input, .button, .activityIndicator, .toggle, .image,
             .drawingCanvas, .spacer, .statusBar:
            return false
        default:
            return true
        }
    }
}

extension PropValue {
    /// Numeric value of a decimal or integer property (Android
    /// `PropValue.decimal()`): PHP sends whole numbers such as `opacity="1"`
    /// or `:opacity="$x ? 0 : 1"` as integers.
    func decimalOrNil() -> Double? {
        switch self {
        case let .decimal(value):
            value
        case let .integer(value):
            Double(value)
        default:
            nil
        }
    }

    func decimalOrZero() -> Double {
        decimalOrNil() ?? 0
    }
}

private extension PropValue {
    func textOrNil() -> String? {
        switch self {
        case let .text(value):
            value
        case .decimal:
            nil
        default:
            nil
        }
    }

    func integerOrNil() -> Int64? {
        switch self {
        case let .integer(value):
            value
        default:
            nil
        }
    }

    func boolOrNil() -> Bool? {
        switch self {
        case let .flag(value):
            value
        default:
            nil
        }
    }

    func bytesOrNil() -> Data? {
        switch self {
        case let .bytes(value):
            value
        default:
            nil
        }
    }

    func propertiesOrNil() -> [String: WireValue]? {
        switch self {
        case let .properties(value):
            value
        default:
            nil
        }
    }
}

private final class PamBorderLayers {
    private let left = CALayer()
    private let top = CALayer()
    private let right = CALayer()
    private let bottom = CALayer()

    init(host: CALayer) {
        for layer in [left, top, right, bottom] {
            layer.zPosition = 10_000
            host.addSublayer(layer)
        }
    }

    func update(
        bounds: CGRect,
        left leftWidth: CGFloat,
        top topWidth: CGFloat,
        right rightWidth: CGFloat,
        bottom bottomWidth: CGFloat,
        color: CGColor
    ) {
        left.backgroundColor = color
        top.backgroundColor = color
        right.backgroundColor = color
        bottom.backgroundColor = color

        left.frame = CGRect(
            x: bounds.minX,
            y: bounds.minY,
            width: leftWidth,
            height: bounds.height,
        )
        top.frame = CGRect(
            x: bounds.minX,
            y: bounds.minY,
            width: bounds.width,
            height: topWidth,
        )
        right.frame = CGRect(
            x: bounds.maxX - rightWidth,
            y: bounds.minY,
            width: rightWidth,
            height: bounds.height,
        )
        bottom.frame = CGRect(
            x: bounds.minX,
            y: bounds.maxY - bottomWidth,
            width: bounds.width,
            height: bottomWidth,
        )
    }

    func remove() {
        left.removeFromSuperlayer()
        top.removeFromSuperlayer()
        right.removeFromSuperlayer()
        bottom.removeFromSuperlayer()
    }
}

private struct PamLiveRegion {
    var assertive = false
    /// nil until the region was first read while visible.
    var announced: String?
}

/// Views that take VoiceOver's adjustable swipes (role `adjustable`).
protocol PamAccessibilityAdjustable: AnyObject {
    /// true = swipe up (increment), false = swipe down (decrement).
    var pamAccessibilityAdjust: ((Bool) -> Void)? { get set }
}

private struct AccessibilityActionSpec {
    let name: String
    let label: String
}

private final class ResidentImage {
    let source: String
    weak var imageView: UIImageView?
    let decodedKey: String
    var released = false
    /// Weak: the bitmap survives only while the decoded cache keeps it.
    weak var releasedImage: UIImage?

    init(source: String, imageView: UIImageView, decodedKey: String) {
        self.source = source
        self.imageView = imageView
        self.decodedKey = decodedKey
    }
}

// MARK: - Keyboard follow (panning KeyboardAvoidingView)

extension PamRenderer {
    /// The keyboard overlap over the host changed to `overlap` points: every
    /// panning KeyboardAvoidingView resting on the old keyboard edge (or the
    /// screen bottom) starts moving to the new one now, in the keyboard's own
    /// animation, as a residual translation. The engine relayout of the same
    /// inset lands frames later; until then the composer stayed under the
    /// rising keyboard (Android 1.46.18 follows every IME frame natively).
    func followKeyboard(overlap: CGFloat, duration: TimeInterval, curve: UInt) {
        dispatchPrecondition(condition: .onQueue(.main))
        let previous = keyboardFollowOverlap
        keyboardFollowOverlap = overlap
        guard let host = hostView, abs(overlap - previous) >= 0.5 else { return }
        let height = host.bounds.height
        for (id, state) in nodes where state.kind == .keyboardAvoidingView {
            guard state.properties[PamConstants.keyboardBehavior]?.integerOrNil() == 2,
                  state.properties[PamConstants.keyboardAvoidingEnabled]?.boolOrNil() ?? true,
                  let view = views[id], let parent = view.superview, view.window != nil,
                  !Self.isInsideModalHost(view) else { continue }
            let offset = keyboardFollowOffsets[id] ?? 0
            guard offset != 0 || CATransform3DIsIdentity(view.layer.transform) else { continue }
            // The engine lays a trailing panning view's bottom on the keyboard
            // edge (`keyboardVerticalOffset` is consumed inside its layout, not
            // by this move), so the residual tracks the overlap alone.
            let bottom = parent.convert(view.center, to: host).y + view.bounds.height / 2 + offset
            let edge = height - previous
            let residual = PamKeyboardFollow.residual(
                offset: offset, bottom: bottom, edge: edge, target: height - overlap
            )
            #if DEBUG
            if PamListTrace.enabled {
                NSLog("PamKeyboard follow id=%lld overlap=%.1f previous=%.1f bottom=%.1f edge=%.1f offset=%.1f next=%@ durationMs=%.0f",
                      id, overlap, previous, bottom, edge, offset, residual.map { String(format: "%.1f", $0) } ?? "skip", duration * 1_000)
            }
            #endif
            guard let next = residual else { continue }
            keyboardFollowOffsets[id] = next
            keyboardFollowAwaitingEngine.insert(id)
            let apply = { view.transform = next == 0 ? .identity : CGAffineTransform(translationX: 0, y: next) }
            if duration > 0, !PamMotionPolicy.isReduced {
                UIView.animate(
                    withDuration: duration, delay: 0,
                    options: [UIView.AnimationOptions(rawValue: curve << 16), .beginFromCurrentState, .allowUserInteraction],
                    animations: apply
                )
            } else {
                apply()
            }
        }
        scheduleKeyboardFollowExpiry(after: max(0, duration) + PamKeyboardFollow.engineSlack)
    }

    /// Host-space y of each followed view's laid out bottom (no transform):
    /// a composer growing upwards keeps its bottom and is not compensated.
    fileprivate func keyboardFollowPositions() -> [Int64: CGFloat] {
        guard !keyboardFollowOffsets.isEmpty, let host = hostView else { return [:] }
        var positions: [Int64: CGFloat] = [:]
        for id in keyboardFollowOffsets.keys {
            guard let view = views[id], let parent = view.superview else { continue }
            positions[id] = parent.convert(view.center, to: host).y + view.bounds.height / 2
        }
        return positions
    }

    /// The engine moved a followed view: its translation gives back exactly
    /// that distance, so the view never moves twice (inside the keyboard's
    /// animation when the commit follows it).
    fileprivate func reconcileKeyboardFollow(_ before: [Int64: CGFloat]) {
        guard let host = hostView else { return }
        for (id, offset) in keyboardFollowOffsets {
            guard let view = views[id], let parent = view.superview, let previous = before[id] else {
                keyboardFollowOffsets[id] = nil
                keyboardFollowAwaitingEngine.remove(id)
                continue
            }
            let moved = parent.convert(view.center, to: host).y + view.bounds.height / 2 - previous
            guard abs(moved) >= 0.5 else { continue }
            keyboardFollowAwaitingEngine.remove(id)
            let next = PamKeyboardFollow.settled(offset - moved)
            #if DEBUG
            if PamListTrace.enabled {
                NSLog("PamKeyboard reconcile id=%lld moved=%.1f offset=%.1f next=%.1f", id, moved, offset, next)
            }
            #endif
            keyboardFollowOffsets[id] = next == 0 ? nil : next
            view.transform = next == 0 ? .identity : CGAffineTransform(translationX: 0, y: next)
        }
    }

    /// Once the keyboard settled (plus slack) the engine layout is the
    /// truth: any residual left (a view the engine never moved, or a move
    /// that differed from the keyboard's) eases back to its laid out place.
    private func scheduleKeyboardFollowExpiry(after delay: TimeInterval) {
        keyboardFollowGeneration &+= 1
        let generation = keyboardFollowGeneration
        DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in
            guard let self, self.keyboardFollowGeneration == generation else { return }
            for id in Array(self.keyboardFollowOffsets.keys) {
                #if DEBUG
                if PamListTrace.enabled {
                    NSLog("PamKeyboard follow expired id=%lld offset=%.1f", id, self.keyboardFollowOffsets[id] ?? 0)
                }
                #endif
                self.keyboardFollowOffsets[id] = nil
                guard let view = self.views[id] else { continue }
                UIView.animate(withDuration: PamKeyboardFollow.minimumDuration, delay: 0, options: [.beginFromCurrentState]) {
                    view.transform = .identity
                }
            }
            self.keyboardFollowAwaitingEngine.removeAll()
        }
    }

    var keyboardFollowTranslations: [Int64: CGFloat] { keyboardFollowOffsets }

    private static func isInsideModalHost(_ view: UIView) -> Bool {
        var current = view.superview
        while let node = current {
            if node is PamModalHost { return true }
            current = node.superview
        }
        return false
    }
}

private final class NodeState {
    let id: Int64
    var parent: Int64
    var index: Int
    let kind: NodeKind
    var properties: [Int: PropValue]
    let mountOrder: Int64
    var imageTask: URLSessionTask?
    var imagePlaceholderTask: URLSessionTask?
    var imageDecodeWork = PamImageDecodeWork()
    var imagePlaceholderWork = PamImageDecodeWork()
    var photoRequestId: PamPhotoLibrary.RequestID = PamPhotoLibrary.noRequest
    var photoTargetPixels: CGSize = .zero
    var childrenNeedRethrow: UIView?
    var imageGeneration: Int
    var imageLoading: Bool
    /// Reloading pixels released away from the screen: no load events again.
    var imageSilentRestore = false
    var imageProgressLoaded: Int64
    var imageProgressTotal: Int64
    var imageProgressScheduled: Bool

    init(
        id: Int64,
        parent: Int64,
        index: Int,
        kind: NodeKind,
        properties: [Int: PropValue],
        mountOrder: Int64,
        imageTask: URLSessionTask?,
        imageGeneration: Int,
        imageLoading: Bool,
        imageProgressLoaded: Int64,
        imageProgressTotal: Int64,
        imageProgressScheduled: Bool,
    ) {
        self.id = id
        self.parent = parent
        self.index = index
        self.kind = kind
        self.properties = properties
        self.mountOrder = mountOrder
        self.imageTask = imageTask
        self.imageGeneration = imageGeneration
        self.imageLoading = imageLoading
        self.imageProgressLoaded = imageProgressLoaded
        self.imageProgressTotal = imageProgressTotal
        self.imageProgressScheduled = imageProgressScheduled
    }
}

extension UIColor {
    convenience init(argb: Int64) {
        let value = UInt64(truncatingIfNeeded: argb)
        let r = CGFloat((value >> 16) & 0xFF) / 255.0
        let g = CGFloat((value >> 8) & 0xFF) / 255.0
        let b = CGFloat(value & 0xFF) / 255.0
        let a = CGFloat((value >> 24) & 0xFF) / 255.0
        self.init(red: r, green: g, blue: b, alpha: a)
    }
}

private extension PropValue {
    var protocolScalar: WireValue? {
        switch self {
        case let .text(value): return .text(value)
        case let .integer(value): return .integer(value)
        case let .decimal(value): return .decimal(value)
        case let .flag(value): return .flag(value)
        default: return nil
        }
    }
}


#if DEBUG
/// Debug layout evidence for UI geometry checks (parity with Android's
/// `CAPTURE_LAYOUT` broadcast). `xcrun simctl spawn booted notifyutil -p
/// dev.pam.native.layout` makes the app write `Library/Caches/pam-layout.json`
/// in its data container: every shown view of the committed tree with its
/// engine frame and window frame in points, the visible part, the real touch
/// target, and for text the baseline, line count and truncation.
enum PamLayoutSnapshot {
    static let notification = "dev.pam.native.layout"
    fileprivate static weak var renderer: PamRenderer?
    private static var installed = false

    static func install(_ renderer: PamRenderer) {
        self.renderer = renderer
        guard !installed else { return }
        installed = true
        CFNotificationCenterAddObserver(
            CFNotificationCenterGetDarwinNotifyCenter(),
            nil,
            { _, _, _, _, _ in DispatchQueue.main.async { PamLayoutSnapshot.publish() } },
            notification as CFString,
            nil,
            .deliverImmediately
        )
    }

    static func publish() {
        guard let renderer, let json = renderer.layoutSnapshotJSON() else { return }
        // The UI driver passes a host directory on the Simulator; otherwise Caches.
        let directory = ProcessInfo.processInfo.environment["PAM_LAYOUT_DIR"].map { URL(fileURLWithPath: $0, isDirectory: true) }
            ?? FileManager.default.urls(for: .cachesDirectory, in: .userDomainMask)[0]
        try? json.write(to: directory.appendingPathComponent("pam-layout.json"), options: .atomic)
    }
}

extension PamRenderer {
    fileprivate func layoutSnapshotJSON() -> Data? {
        guard let window = views.values.lazy.compactMap(\.window).first else { return nil }
        var list: [[String: Any]] = []
        for (id, state) in nodes {
            guard let view = views[id], view.window != nil, !view.isHidden, view.bounds.size != .zero else { continue }
            var hidden = false
            var ancestor = view.superview
            while let current = ancestor {
                if current.isHidden || current.alpha <= 0.01 { hidden = true; break }
                ancestor = current.superview
            }
            if hidden { continue }
            let frame = view.convert(view.bounds, to: window)
            var visible = frame.intersection(window.bounds)
            ancestor = view.superview
            while let current = ancestor, !visible.isNull {
                if current.clipsToBounds {
                    visible = visible.intersection(current.convert(current.bounds, to: window))
                }
                ancestor = current.superview
            }
            var node: [String: Any] = [
                "id": id,
                "parent": state.parent,
                "kind": String(describing: state.kind).uppercased(),
                "x": Double(frame.minX), "y": Double(frame.minY),
                "w": Double(frame.width), "h": Double(frame.height),
                "alpha": Double(view.alpha),
                "visible": visible.isNull ? [] : [Double(visible.minX), Double(visible.minY), Double(visible.maxX), Double(visible.maxY)],
            ]
            if let engine = frames[id] {
                node["frame"] = [Double(engine.x), Double(engine.y), Double(engine.width), Double(engine.height)]
            }
            if let label = view.accessibilityLabel, !label.isEmpty { node["label"] = label }
            if let identifier = view.accessibilityIdentifier, !identifier.isEmpty { node["testId"] = identifier }
            if view.transform != .identity || view.layer.transform.m34 != 0 { node["transformed"] = true }
            // Layout keys the geometry checks read (protocol codes, as on Android).
            if let position = state.properties[112]?.integer() { node["position"] = position }
            if let justify = state.properties[PamConstants.justifyContent]?.integer() { node["justify"] = justify }
            if let button = view as? PamPressButton {
                node["clickable"] = true
                if !button.isEnabled { node["disabled"] = true }
                let hit = button.touchBounds(retaining: false)
                node["hit"] = [Double(hit.width), Double(hit.height)]
            } else if let control = view as? UIControl, !(control is UITextField) {
                node["clickable"] = true
                if !control.isEnabled { node["disabled"] = true }
            }
            if let label = view as? UILabel, let text = label.text ?? label.attributedText?.string {
                let font = label.font ?? UIFont.systemFont(ofSize: 17)
                let fitted = label.sizeThatFits(CGSize(width: label.bounds.width, height: .greatestFiniteMagnitude))
                let lineHeight = max(1, font.lineHeight)
                node["text"] = text
                node["textSize"] = Double(font.pointSize)
                node["baseline"] = Double(frame.minY + (label.bounds.height - fitted.height) / 2 + font.ascender)
                node["lines"] = Int((min(fitted.height, label.bounds.height) / lineHeight).rounded())
                node["textHeight"] = Double(fitted.height)
                node["contentHeight"] = Double(label.bounds.height)
                node["ellipsized"] = label.numberOfLines > 0 && fitted.height > label.bounds.height + 0.5
                    && label.lineBreakMode == .byTruncatingTail
            }
            list.append(node)
        }
        let insets = window.safeAreaInsets
        let root: [String: Any] = [
            "schemaVersion": 1,
            "density": Double(window.screen.scale),
            "units": "pt",
            "screen": [Double(window.bounds.width), Double(window.bounds.height)],
            "insets": [Double(insets.left), Double(insets.top), Double(insets.right), Double(insets.bottom)],
            "fontScale": Double(UIFontMetrics.default.scaledValue(for: 17) / 17),
            "rtl": window.effectiveUserInterfaceLayoutDirection == .rightToLeft,
            "nodes": list,
        ]
        return try? JSONSerialization.data(withJSONObject: root)
    }
}
#endif
