import AVFoundation
import AVKit
import Foundation
import Photos
import UIKit

final class PamPlayerLayerView: UIView {
    override class var layerClass: AnyClass { AVPlayerLayer.self }
    var playerLayer: AVPlayerLayer { layer as! AVPlayerLayer }
}

/// One audio or text track of the source; `id` stays the same while the source does.
struct PamMediaTrack {
    let id: String
    let type: String
    let language: String
    let label: String
    let selected: Bool
}

final class PamMediaView: UIView {
    /// A hidden (not covered) player keeps its decoder this long before it is
    /// released, Android `HIDDEN_RELEASE_MS`.
    static var hiddenReleaseDelay: TimeInterval = 5

    private let playerView = PamPlayerLayerView()
    private(set) var controller: AVPlayerViewController?
    /// Poster (`thumbnail()`), shown until the first video frame is drawn.
    let posterView = PamImageView()
    private var controls = true
    private var gravity: AVLayerVideoGravity = .resizeAspect
    private var readyForDisplayObservation: NSKeyValueObservation?
    /// Invalidates already queued KVO callbacks when a surface is rebound.
    private var surfaceGeneration: UInt64 = 0
    private(set) var videoReadyForDisplay = false
    /// `onReady` waits for the first frame on the surface (or a short
    /// fallback): `readyToPlay` lands before that frame, and a reveal (poster
    /// fade) at that moment showed a black surface (Android 1.46.18).
    private var pendingReady: (() -> Void)?
    private var pendingReadyFallback: DispatchWorkItem?
    static var firstFrameReadyFallback: TimeInterval = 0.4
    private var hiddenSince: CFTimeInterval?
    private var thumbnail: PamMediaThumbnail?
    private var thumbnailLoaded = false
    private var thumbnailGeneration: UInt64 = 0
    private var thumbnailRequestId: PHImageRequestID = PHInvalidImageRequestID
    private var thumbnailTask: URLSessionDataTask?
    private var thumbnailFailures = 0
    private var thumbnailRetryAfter: CFTimeInterval = 0
    /// Decodes local poster sources (asset://, pam-file://, data:), set by the renderer.
    var localImageResolver: ((String, CGSize) -> UIImage?)?
    private var player: AVPlayer?
    private var source = ""
    private var autoPlay = false
    private var looping = false
    private var muted = false
    private var volume: Float = 1
    private var currentTime = 0.0
    private var observer: Any?
    private var endToken: NSObjectProtocol?
    private var statusObservation: NSKeyValueObservation?
    private var bufferingObservation: NSKeyValueObservation?
    private var buffering = false
    private var playbackRate: Float = 1
    private var resumeAfterPause = false
    /// Playing when an audio interruption (call, alarm) began.
    private var resumeAfterInterruption = false
    private var sourceGeneration: UInt64 = 0
    private var photoVideoRequestId: PHImageRequestID = PHInvalidImageRequestID
    private var cachePolicy = 1
    private var cacheKey: String?
    private var cacheMaxAgeMs: Int64 = 0
    private var cacheMaxBytes: Int64 = 0
    private var cacheChecksum: String?
    private var cachePinned = false
    private var streamingCache = false
    private var downloadWhilePlaying = false
    /// `preloadSeconds`: `AVPlayerItem.preferredForwardBufferDuration`
    /// (0 = the system chooses), the same forward buffer as Android.
    private var forwardBufferSeconds: Double = 0
    /// `startBufferMs`: playback starts once this much media is loaded ahead
    /// of the playhead (ExoPlayer `bufferForPlaybackMs`); 0 = play at once.
    private var startBufferSeconds: Double = 0
    /// KVO on `loadedTimeRanges` while a play waits for the start buffer.
    private var startBufferObservation: NSKeyValueObservation?
    /// Natural width/height (pixels) and duration (seconds) — `MediaReadyEvent`.
    var onReady: ((Int, Int, Double) -> Void)?
    var onLoadStart: (() -> Void)?
    var onBuffering: ((Bool) -> Void)?
    var onProgress: ((Double, Double) -> Void)?
    var onEnd: (() -> Void)?
    var onError: ((String) -> Void)?
    var onTracks: (([PamMediaTrack]) -> Void)?
    // The app's track choice ("" = default audio, no subtitles) and the
    // current item's selection groups, loaded once it is ready.
    private var audioTrack = ""
    private var textTrack = ""
    private var audioGroup: AVMediaSelectionGroup?
    private var textGroup: AVMediaSelectionGroup?
    var onCacheHit: ((String) -> Void)?
    var onCacheMiss: ((String) -> Void)?
    var onCacheReady: ((String, Int64) -> Void)?

    /// Covered-route policy (Android parity): a covered route frees its
    /// AVPlayer/decoder and recreates it at the same position when visible.
    private var keepAliveWhenCovered = false
    private(set) var releasedForCover = false
    private var resumeSource = ""
    private var resumeAt: Double = 0
    private var resumePlaying = false
    /// Background suspension (Android parity): the decoder is released while
    /// the app is not active and only a player with play intent comes back
    /// on resume; a paused one is restored on demand (play, seek).
    private(set) var releasedForBackground = false
    private(set) var pendingRestore = false
    /// Set by the renderer between `didEnterBackground` and `didBecomeActive`.
    static var appInBackground = false
    /// `idleSurface`: no AVPlayer or cache work while true; the view and its
    /// player layer stay mounted for the same cell to play again.
    private(set) var idleSurface = false
    private var coverageObserver: NSObjectProtocol?
    /// Views bound to this player's `nativeRef` (`mediaClock`/`mediaProgress`), resolved by the renderer.
    var boundViews: (() -> [UIView])?

    /// `autoPlayVisible` (0 = off): `PamMediaVisibility` grants playback
    /// while this share of the view shows and its lists are at rest. Without
    /// the grant no player exists; a withdrawn grant pauses at once and
    /// releases the player after `autoplayReleaseDelay`, keeping the position.
    private var autoplayFraction: CGFloat = 0
    private var autoplayGroup = ""
    private var autoplayGrant = false
    private var autoplayReleaseGeneration: UInt64 = 0
    /// A withdrawn autoplay grant keeps the paused player this long (scrolling back resumes at once).
    static var autoplayReleaseDelay: TimeInterval = 1.5
    /// Runs the release of a withdrawn player after the delay. Tests take the
    /// work and run it themselves, so a busy main thread cannot decide when it comes.
    static var scheduleAutoplayReleaseWork: (PamMediaView, TimeInterval, @escaping () -> Void) -> Void = { _, delay, work in
        DispatchQueue.main.asyncAfter(deadline: .now() + delay, execute: work)
    }
    /// Last positions of visible-autoplay sources (bounded, main thread).
    private static var autoplayPositions: [String: Double] = [:]
    private static var autoplayPositionOrder: [String] = []
    /// Bound ahead of the viewport in a scrolling list: prepared once on screen outside a fling.
    private(set) var awaitingScreen = false
    /// Waiting for a pager's programmatic glide to end before preparing.
    private(set) var awaitingGlide = false

    /// A scroll view holding this view runs a programmatic offset glide.
    var ancestorGlideRunning: Bool {
        var parent = superview
        while let current = parent {
            if let scroll = current as? PamAnchoredScrollView, scroll.pamOffsetGlide?.isRunning == true { return true }
            parent = current.superview
        }
        return false
    }

    override init(frame: CGRect) {
        super.init(frame: frame)
        coverageObserver = NotificationCenter.default.addObserver(
            forName: PamRouteCoverage.didChange, object: nil, queue: .main
        ) { [weak self] _ in self?.syncCoverage() }
        // Transparent like Android's TextureView: no black box before the
        // first frame (the app's own background or the poster shows).
        backgroundColor = .clear
        clipsToBounds = true
        playerView.frame = bounds
        playerView.autoresizingMask = [.flexibleWidth, .flexibleHeight]
        playerView.isUserInteractionEnabled = false
        playerView.playerLayer.videoGravity = gravity
        addSubview(playerView)
        posterView.frame = bounds
        posterView.autoresizingMask = [.flexibleWidth, .flexibleHeight]
        posterView.isUserInteractionEnabled = false
        posterView.contentMode = .scaleAspectFit
        posterView.clipsToBounds = true
        posterView.isHidden = true
        addSubview(posterView)
        // No tap recognizer: like Android, a tap only shows the controls when
        // `controls=true` (AVPlayerViewController's own), and with
        // `controls=false` touches reach the app's Pressable/gestures
        // (reels mute, double-tap like, hold to pause) untouched.
    }

    override func layoutSubviews() {
        super.layoutSubviews()
        if thumbnail != nil, !thumbnailLoaded, bounds.width > 0, bounds.height > 0,
           autoplayFraction == 0 || autoplayGrant {
            loadThumbnail()
        }
        if autoplayFraction > 0 || awaitingScreen { PamMediaVisibility.schedule() }
        if releasedForCover { syncCoverage() }
    }

    required init?(coder: NSCoder) {
        fatalError("init(coder:) has not been implemented")
    }

    deinit {
        thumbnailTask?.cancel()
        if let coverageObserver { NotificationCenter.default.removeObserver(coverageObserver) }
        if thumbnailRequestId != PHInvalidImageRequestID {
            PHImageManager.default().cancelImageRequest(thumbnailRequestId)
        }
        // No poster reload while deallocating: loadThumbnail() captures
        // `[weak self]`, and forming a weak reference to an object in deinit
        // aborts the process (a loops page recycled while its video played).
        releasePlayer(restoresPoster: false)
    }

    override func didMoveToWindow() {
        super.didMoveToWindow()
        // Next turn: a reparent (remove + add) must not recreate the player.
        DispatchQueue.main.async { [weak self] in self?.syncCoverage() }
        if window == nil {
            if autoplayFraction > 0 {
                rememberAutoplayPosition()
                PamMediaVisibility.leave(self)
                if autoplayGrant {
                    autoplayGrant = false
                    pause()
                    scheduleAutoplayRelease()
                }
            }
            if awaitingScreen { PamMediaVisibility.schedule() }
        } else {
            if autoplayFraction > 0 { PamMediaVisibility.join(self) }
            if awaitingScreen { PamMediaVisibility.awaitScreen(self) }
            if failedSource != nil, failedSource == source {
                // Back on screen: a video that failed prepares again.
                playbackRecoveries = 0
                DispatchQueue.main.async { [weak self] in
                    guard let self, self.window != nil else { return }
                    self.reloadFailedSource()
                }
            }
        }
    }

    /// The remote source whose player failed: the failed player is released
    /// (poster shown) and the source prepares again when the view returns to
    /// a window, or after a backoff while it stays near the screen. A
    /// rate-limited feed video recovers instead of staying black until rebound.
    private var failedSource: String?
    private var playbackRecoveries = 0

    private func playbackFailed(_ item: AVPlayerItem) {
        guard let url = (item.asset as? AVURLAsset)?.url, !url.isFileURL else { return }
        let failed = source
        failedSource = failed
        releasePlayer()
        guard playbackRecoveries < PamMediaRetry.maxPlaybackRecoveries else { return }
        let delay = max(
            PamMediaRetry.backoff(attempt: playbackRecoveries + 2),
            PamMediaHostGate.shared.remaining(url.host)
        )
        let generation = sourceGeneration
        DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in
            guard let self, self.sourceGeneration == generation, self.failedSource == failed,
                  PamImageResidency.shouldHold(self) else { return }
            self.playbackRecoveries += 1
            self.reloadFailedSource()
        }
    }

    private func reloadFailedSource() {
        guard let failed = failedSource, failed == source, player == nil else { return }
        source = ""
        setSource(failed)
    }

    func setKeepAliveWhenCovered(_ value: Bool) {
        guard keepAliveWhenCovered != value else { return }
        keepAliveWhenCovered = value
        syncCoverage()
    }

    private func syncCoverage() {
        hiddenSince = nil
        if autoplayFraction > 0 { PamMediaVisibility.schedule() }
        let covered = !keepAliveWhenCovered && !source.isEmpty && PamRouteCoverage.isCovered(self)
        guard covered != releasedForCover else { return }
        releasedForCover = covered
        if covered {
            rememberResumePoint()
            sourceGeneration &+= 1
            releasePlayer()
        } else if !releasedForBackground, !idleSurface {
            restorePlayer()
        }
    }

    /// A track id from onTracks, or "" for the source's default audio.
    func setAudioTrack(_ value: String) {
        guard audioTrack != value else { return }
        audioTrack = value
        applyTracks()
    }

    /// A text track id from onTracks, or "" for no subtitles (the layer draws the selected one).
    func setTextTrack(_ value: String) {
        guard textTrack != value else { return }
        textTrack = value
        applyTracks()
    }

    private func loadTracks(_ item: AVPlayerItem) {
        Task { @MainActor [weak self] in
            let audio = try? await item.asset.loadMediaSelectionGroup(for: .audible)
            let text = try? await item.asset.loadMediaSelectionGroup(for: .legible)
            guard let self, self.player?.currentItem === item else { return }
            self.audioGroup = audio
            self.textGroup = text
            self.applyTracks()
        }
    }

    private func applyTracks() {
        guard let item = player?.currentItem, audioGroup != nil || textGroup != nil else { return }
        if let group = audioGroup, let option = Self.option(audioTrack, "a", group) ?? group.defaultOption {
            item.select(option, in: group)
        }
        if let group = textGroup {
            item.select(Self.option(textTrack, "t", group), in: group)
        }
        guard let onTracks else { return }
        var tracks: [PamMediaTrack] = []
        for (prefix, type, group) in [("a", "audio", audioGroup), ("t", "text", textGroup)] {
            guard let group else { continue }
            let selected = item.currentMediaSelection.selectedMediaOption(in: group)
            for (index, option) in group.options.enumerated() {
                tracks.append(PamMediaTrack(
                    id: "\(prefix):\(index)",
                    type: type,
                    language: option.extendedLanguageTag ?? option.locale?.identifier ?? "",
                    label: option.displayName,
                    selected: option == selected
                ))
            }
        }
        onTracks(tracks)
    }

    private static func option(_ id: String, _ prefix: String, _ group: AVMediaSelectionGroup) -> AVMediaSelectionOption? {
        guard id.hasPrefix(prefix + ":"), let index = Int(id.dropFirst(prefix.count + 1)),
              group.options.indices.contains(index) else { return nil }
        return group.options[index]
    }

    func setIdleSurface(_ value: Bool) {
        guard idleSurface != value else { return }
        idleSurface = value
        if value {
            // An idle cell starts over when it plays again (no resume point).
            resumeSource = ""
            resumeAt = 0
            resumePlaying = false
            pendingRestore = false
            sourceGeneration &+= 1
            releasePlayer()
            return
        }
        if releasedForBackground {
            if !source.isEmpty { pendingRestore = true }
            return
        }
        guard !releasedForCover, !source.isEmpty else { return }
        restorePlayer()
    }

    /// True while the view keeps only its empty surface (tests, diagnostics).
    var holdsIdleSurface: Bool { idleSurface && player == nil && playerView.superview === self }

    /// Keeps the position and play intent of the player about to be released.
    private func rememberResumePoint() {
        guard let player, player.currentItem?.status == .readyToPlay else { return }
        resumeSource = source
        resumeAt = player.currentTime().seconds.isFinite ? player.currentTime().seconds : 0
        resumePlaying = player.timeControlStatus != .paused
    }

    /// Prepares the current source again (at the remembered position).
    private func restorePlayer() {
        pendingRestore = false
        let current = source
        source = ""
        setSource(current)
    }

    private func bindingTargets() -> [UIView] {
        guard let ref = pamNativeRef, let all = boundViews?(), !all.isEmpty else { return [] }
        return all.filter { $0.pamMediaClockRef == ref || $0.pamMediaProgressRef == ref }
    }

    /// `mediaClock` labels and `mediaProgress` fills follow the player natively.
    private func updateBindings(position: Double, duration: Double, animated: Bool) {
        guard let ref = pamNativeRef else { return }
        for target in bindingTargets() {
            if target.pamMediaClockRef == ref, let label = target as? UILabel {
                let text = PamMediaClock.format(target.pamMediaClockFormat, position: position, duration: duration)
                if label.attributedText?.string != text {
                    // Keep the label's styled attributes (font, color, tabular digits).
                    if let current = label.attributedText, current.length > 0 {
                        label.attributedText = NSAttributedString(
                            string: text,
                            attributes: current.attributes(at: 0, effectiveRange: nil)
                        )
                    } else {
                        label.text = text
                    }
                }
            }
            if target.pamMediaProgressRef == ref {
                let fraction = max(PamMediaClock.fraction(position: position, duration: duration), 0.0001)
                // Scale from the leading edge without moving the anchor point
                // (the renderer positions transformed views through center).
                let rtl = target.effectiveUserInterfaceLayoutDirection == .rightToLeft
                let shift = (1 - fraction) * target.bounds.width / 2 * (rtl ? 1 : -1)
                let transform = CGAffineTransform(translationX: shift, y: 0).scaledBy(x: fraction, y: 1)
                if animated {
                    UIView.animate(withDuration: 0.25, delay: 0, options: [.curveLinear, .beginFromCurrentState]) {
                        target.transform = transform
                    }
                } else {
                    target.transform = transform
                }
            }
        }
    }

    func setSource(_ value: String) {
        guard value != source else { return }
        if value != failedSource {
            failedSource = nil
            playbackRecoveries = 0
        }
        source = value
        if value != resumeSource {
            resumeSource = ""
            resumeAt = 0
            resumePlaying = false
        }
        sourceGeneration &+= 1
        releasePlayer()
        pendingRestore = false
        guard !value.isEmpty else { return }
        // An idle surface prepares nothing until it is active again.
        if idleSurface { return }
        // A suspended app never allocates a decoder; resume prepares it.
        if Self.appInBackground, !keepAliveWhenCovered { releasedForBackground = true }
        if releasedForBackground {
            pendingRestore = true
            return
        }
        // A covered route prepares its player when it is visible again.
        if window != nil, !keepAliveWhenCovered, PamRouteCoverage.isCovered(self) {
            releasedForCover = true
            return
        }
        // Visible autoplay: prepared once the policy grants playback.
        if autoplayFraction > 0, !autoplayGrant {
            if window != nil { PamMediaVisibility.join(self) }
            return
        }
        // A pager gliding to this page: the player is created once the glide
        // ends (an AVPlayer set up inside the page mount stalled the glide).
        if !keepAliveWhenCovered, window != nil, ancestorGlideRunning {
            awaitingGlide = true
            PamMediaVisibility.awaitScreen(self)
            return
        }
        // Bound ahead of the viewport (a list materializing rows ahead):
        // prepared when the view first shows on screen, outside a fling.
        if awaitScreen() { return }
        if PamPhotoAssetURI.identifier(value) != nil {
            guard let asset = PamPhotoAssetURI.asset(value), asset.mediaType == .video else {
                onError?("Photo asset is unavailable or is not a video")
                return
            }
            let generation = sourceGeneration
            let options = PHVideoRequestOptions()
            options.isNetworkAccessAllowed = true
            photoVideoRequestId = PHImageManager.default().requestAVAsset(
                forVideo: asset, options: options
            ) { [weak self] video, _, info in
                DispatchQueue.main.async {
                    guard let self, self.sourceGeneration == generation else { return }
                    self.photoVideoRequestId = PHInvalidImageRequestID
                    if let video {
                        self.installPlayer(AVPlayerItem(asset: video))
                    } else {
                        self.onError?((info?[PHImageErrorKey] as? Error)?.localizedDescription
                            ?? "Photo video could not be loaded")
                    }
                }
            }
            return
        }
        let url: URL
        if let candidate = URL(string: value), candidate.scheme != nil {
            url = candidate
        } else {
            let root = FileManager.default.urls(
                for: .applicationSupportDirectory,
                in: .userDomainMask
            )[0].appendingPathComponent("pam-files", isDirectory: true)
            let local = root.appendingPathComponent(value).standardizedFileURL
            guard local.path.hasPrefix(root.standardizedFileURL.path + "/") else {
                onError?("Media path escapes the application sandbox")
                return
            }
            url = local
        }
        let generation = sourceGeneration
        if Self.isUnsupportedContainer(url) {
            // AVFoundation has no WebM/Matroska demuxer (Android plays them
            // through ExoPlayer). No download, no player: the poster stays
            // and `on:error` lets the app show its fallback (WebM sticker).
            DispatchQueue.main.async { [weak self] in
                guard let self, self.sourceGeneration == generation else { return }
                self.onError?(Self.unsupportedContainerMessage)
            }
            return
        }
        let remote = url.scheme == "https" || url.scheme == "http"
        if remote && cachePolicy >= 3 {
            let identity = PamMediaDiskCache.shared.identity(source: value, stableKey: cacheKey)
            if streamingCache || downloadWhilePlaying {
                // A cached copy plays from disk (it streamed from the network
                // again before). Otherwise the player streams the start alone
                // and the copy for the cache waits until it buffered: both
                // requests split the bandwidth and the first frame took twice
                // as long (Android's NativeMediaFileCache does the same).
                let source = value
                PamMediaDiskCache.shared.cachedFile(source: source, stableKey: cacheKey, maxAgeMs: cacheMaxAgeMs) { [weak self] cached in
                    let playable = cached.map { PamMediaDiskCache.playableURL(for: $0) }
                    DispatchQueue.main.async {
                        guard let self, self.sourceGeneration == generation else { return }
                        if let playable {
                            self.onCacheHit?(identity)
                            self.installPlayer(playable)
                            return
                        }
                        self.onCacheMiss?(identity)
                        self.installPlayer(url)
                        DispatchQueue.main.asyncAfter(deadline: .now() + .seconds(4)) { [weak self] in
                            guard let self, self.sourceGeneration == generation else { return }
                            self.cacheStreamedMedia(source: source, identity: identity, generation: generation)
                        }
                    }
                }
                return
            }
            PamMediaDiskCache.shared.mediaURL(
                source: value,
                stableKey: cacheKey,
                maxAgeMs: cacheMaxAgeMs,
                maximumBytes: cacheMaxBytes,
                checksum: cacheChecksum,
                pinned: cachePinned,
                cacheOnly: cachePolicy == 7
            ) { [weak self] result in
                // Off the main thread: the cache file gets a name AVFoundation
                // can open (`.media` alone fails with "Cannot Open").
                let playable = (try? result.get()).map { PamMediaDiskCache.playableURL(for: $0.url) }
                DispatchQueue.main.async {
                    guard let self, self.sourceGeneration == generation else { return }
                    switch result {
                    case let .success(resolution):
                        if resolution.hit {
                            self.onCacheHit?(identity)
                        } else {
                            self.onCacheMiss?(identity)
                        }
                        let size = (try? resolution.url.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? 0
                        self.onCacheReady?(identity, Int64(size))
                        if !self.streamingCache && !self.downloadWhilePlaying {
                            self.installPlayer(playable ?? resolution.url)
                        }
                    case let .failure(error):
                        if self.cachePolicy == 7 {
                            #if DEBUG
                            if PamListTrace.enabled { NSLog("PamMedia cache-only miss error=%@", String(describing: error)) }
                            #endif
                            self.onError?(error.localizedDescription)
                        } else if !self.streamingCache && !self.downloadWhilePlaying {
                            self.installPlayer(url)
                        }
                    }
                }
            }
            return
        }
        installPlayer(url)
    }

    /// The copy for the cache of a streamed media, started once the player buffered.
    private func cacheStreamedMedia(source: String, identity: String, generation: UInt64) {
        PamMediaDiskCache.shared.mediaURL(
            source: source,
            stableKey: cacheKey,
            maxAgeMs: cacheMaxAgeMs,
            maximumBytes: cacheMaxBytes,
            checksum: cacheChecksum,
            pinned: cachePinned
        ) { [weak self] result in
            guard case let .success(resolution) = result else { return }
            let size = (try? resolution.url.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? 0
            DispatchQueue.main.async {
                guard let self, self.sourceGeneration == generation else { return }
                self.onCacheReady?(identity, Int64(size))
            }
        }
    }

    static let unsupportedContainerMessage = "WebM video is not supported on iOS"

    /// WebM/Matroska sources (by extension): AVPlayer cannot open them.
    static func isUnsupportedContainer(_ url: URL) -> Bool {
        let ext = url.pathExtension.lowercased()
        return ext == "webm" || ext == "mkv"
    }

    func setCache(
        policy: Int,
        key: String?,
        maxAgeMs: Int64,
        maxBytes: Int64,
        checksum: String?,
        pinned: Bool,
        streaming: Bool,
        downloadWhilePlaying: Bool
    ) {
        cachePolicy = policy
        cacheKey = key
        cacheMaxAgeMs = maxAgeMs
        cacheMaxBytes = maxBytes
        cacheChecksum = checksum
        cachePinned = pinned
        streamingCache = streaming
        self.downloadWhilePlaying = downloadWhilePlaying
    }

    private func installPlayer(_ url: URL) {
        installPlayer(AVPlayerItem(url: url))
    }

    /// Applies to the current item at once; later items get it on install.
    func setForwardBufferSeconds(_ seconds: Double) {
        let value = min(max(seconds, 0), 300)
        guard value != forwardBufferSeconds else { return }
        forwardBufferSeconds = value
        player?.currentItem?.preferredForwardBufferDuration = value
    }

    /// `startBufferMs`, applied to the next play.
    func setStartBufferMs(_ milliseconds: Int64) {
        startBufferSeconds = Double(min(max(milliseconds, 0), 30_000)) / 1_000
        if startBufferSeconds == 0, startBufferObservation != nil {
            cancelStartBuffer()
            play()
        }
    }

    private func installPlayer(_ item: AVPlayerItem) {
        releasePlayer()
        item.preferredForwardBufferDuration = forwardBufferSeconds
        let next = AVPlayer(playerItem: item)
        player = next
        attachSurface()
        next.isMuted = muted
        next.volume = volume
        PamAudioSession.shared.register(self)
        onLoadStart?()
        buffering = false
        bufferingObservation = next.observe(\.timeControlStatus, options: [.new]) { [weak self] player, _ in
            DispatchQueue.main.async {
                guard let self, self.player === player else { return }
                let waiting = player.timeControlStatus == .waitingToPlayAtSpecifiedRate
                guard waiting != self.buffering else { return }
                self.buffering = waiting
                self.onBuffering?(waiting)
            }
        }
        statusObservation = item.observe(\.status, options: [.initial, .new]) { [weak self] item, _ in
            DispatchQueue.main.async {
                guard let self, self.player?.currentItem === item else { return }
                switch item.status {
                case .readyToPlay:
                    self.failedSource = nil
                    if self.audioGroup == nil, self.textGroup == nil { self.loadTracks(item) }
                    self.playbackRecoveries = 0
                    let resuming = !self.resumeSource.isEmpty && self.resumeSource == self.source
                    // A recycled view playing a source again resumes where it
                    // stopped (visible autoplay, React Native feed rule).
                    let startAt = resuming ? self.resumeAt : (self.autoplayFraction > 0
                        ? Self.autoplayPositions[self.source] ?? self.currentTime
                        : self.currentTime)
                    let willPlay = self.autoPlay || (resuming && self.resumePlaying)
                    if startAt > 0 || !willPlay {
                        // A paused player (autoPlay=false) draws the exact
                        // frame at currentTime (Android SEEK_CLOSEST).
                        self.player?.seek(
                            to: CMTime(seconds: startAt, preferredTimescale: 600),
                            toleranceBefore: willPlay ? .positiveInfinity : .zero,
                            toleranceAfter: willPlay ? .positiveInfinity : .zero
                        )
                    }
                    let size = item.presentationSize
                    let duration = item.duration.seconds
                    self.announceReadyAfterFirstFrame(
                        hasVideo: size.width > 0 && size.height > 0
                    ) { [weak self] in
                        self?.onReady?(
                            Int(size.width.rounded()),
                            Int(size.height.rounded()),
                            duration.isFinite ? max(0, duration) : 0
                        )
                    }
                    self.updateBindings(position: startAt, duration: duration, animated: false)
                    if self.autoPlay || (resuming && self.resumePlaying),
                       self.autoplayFraction == 0 || self.autoplayGrant {
                        self.play()
                    }
                case .failed:
                    self.videoReadyForDisplay = false
                    self.updatePoster()
                    if Self.isAudioRenderFailure(item.error) {
                        // The audio renderer failed (-12746, e.g. a simulator
                        // without audio output): the poster stays, no error
                        // card, the same as React Native expo-video.
                        if self.buffering {
                            self.buffering = false
                            self.onBuffering?(false)
                        }
                        NSLog("PamMedia audio render failed; poster kept: %@", String(describing: item.error))
                        return
                    }
                    #if DEBUG
                    if PamListTrace.enabled {
                        let asset = (item.asset as? AVURLAsset)?.url
                        NSLog("PamMedia failed url=%@ error=%@", asset.map { $0.isFileURL ? $0.lastPathComponent : ($0.host ?? "") + $0.path } ?? "?",
                              String(describing: item.error))
                    }
                    #endif
                    self.onError?(item.error?.localizedDescription ?? "Media could not be loaded")
                    self.playbackFailed(item)
                case .unknown:
                    break
                @unknown default:
                    self.onError?("Media entered an unsupported state")
                }
            }
        }
        observer = next.addPeriodicTimeObserver(
            forInterval: CMTime(seconds: 0.25, preferredTimescale: 600),
            queue: .main
        ) { [weak self] time in
            guard let self, let item = self.player?.currentItem else { return }
            if self.checkHiddenRelease() { return }
            let duration = item.duration.seconds
            let position = time.seconds.isFinite ? time.seconds : 0
            self.onProgress?(position, duration.isFinite ? duration : 0)
            self.updateBindings(position: position, duration: duration, animated: true)
        }
        endToken = NotificationCenter.default.addObserver(
            forName: .AVPlayerItemDidPlayToEndTime,
            object: next.currentItem,
            queue: .main
        ) { [weak self] _ in
            guard let self else { return }
            self.onEnd?()
            if self.looping {
                self.player?.seek(to: .zero)
                self.player?.play()
            }
        }
    }

    func setAutoPlay(_ value: Bool) {
        autoPlay = value
        if value, pendingRestore, !releasedForBackground, !releasedForCover, !idleSurface {
            restorePlayer()
            return
        }
        guard player?.currentItem?.status == .readyToPlay else { return }
        if value, autoplayFraction > 0, !autoplayGrant { return }
        if value { play() } else { pause() }
    }
    func setControls(_ value: Bool) {
        guard controls != value else { return }
        controls = value
        attachSurface()
    }

    func setResizeMode(_ value: Int) {
        gravity = switch value {
        case 1: .resizeAspectFill
        case 3: .resize
        default: .resizeAspect
        }
        playerView.playerLayer.videoGravity = gravity
        controller?.videoGravity = gravity
        posterView.contentMode = switch value {
        case 1: .scaleAspectFill
        case 3: .scaleToFill
        default: .scaleAspectFit
        }
    }

    /// Puts the player on the bare layer (`controls=false`) or on an
    /// `AVPlayerViewController` created only for `controls=true`.
    private func attachSurface() {
        surfaceGeneration &+= 1
        let generation = surfaceGeneration
        readyForDisplayObservation?.invalidate()
        readyForDisplayObservation = nil
        videoReadyForDisplay = false
        if controls, player != nil {
            let controller = controller ?? makeController()
            playerView.playerLayer.player = nil
            controller.player = player
            controller.videoGravity = gravity
            controller.view.isHidden = false
            readyForDisplayObservation = controller.observe(
                \.isReadyForDisplay, options: [.initial, .new]
            ) { [weak self] controller, _ in
                let ready = controller.isReadyForDisplay
                DispatchQueue.main.async {
                    guard let self, self.surfaceGeneration == generation else { return }
                    self.setVideoReadyForDisplay(ready)
                }
            }
        } else {
            if let controller {
                controller.player = nil
                controller.view.removeFromSuperview()
                self.controller = nil
            }
            playerView.playerLayer.player = player
            if player != nil {
                readyForDisplayObservation = playerView.playerLayer.observe(
                    \.isReadyForDisplay, options: [.initial, .new]
                ) { [weak self] layer, _ in
                    let ready = layer.isReadyForDisplay
                    DispatchQueue.main.async {
                        guard let self, self.surfaceGeneration == generation else { return }
                        self.setVideoReadyForDisplay(ready)
                    }
                }
            }
        }
        updatePoster()
    }

    private func makeController() -> AVPlayerViewController {
        let controller = AVPlayerViewController()
        controller.showsPlaybackControls = true
        // No black box behind a letterboxed or loading video.
        controller.view.backgroundColor = .clear
        controller.view.frame = bounds
        controller.view.autoresizingMask = [.flexibleWidth, .flexibleHeight]
        insertSubview(controller.view, belowSubview: posterView)
        self.controller = controller
        return controller
    }

    /// The player surface's `isReadyForDisplay` (KVO). Internal so tests
    /// drive the first frame signal without waiting on AVFoundation.
    func setVideoReadyForDisplay(_ ready: Bool) {
        guard player != nil else { return }
        videoReadyForDisplay = ready
        if ready { cancelThumbnailRequests() }
        updatePoster()
        if ready { flushPendingReady() }
    }

    /// Runs `announce` now when the first frame is already drawn (or there is
    /// no video track), else once the surface reports it or after the fallback.
    func announceReadyAfterFirstFrame(hasVideo: Bool, _ announce: @escaping () -> Void) {
        cancelPendingReady()
        guard hasVideo, !videoReadyForDisplay else {
            announce()
            return
        }
        pendingReady = announce
        let fallback = DispatchWorkItem { [weak self] in self?.flushPendingReady() }
        pendingReadyFallback = fallback
        DispatchQueue.main.asyncAfter(deadline: .now() + Self.firstFrameReadyFallback, execute: fallback)
    }

    private func flushPendingReady() {
        guard let announce = pendingReady else { return }
        cancelPendingReady()
        announce()
    }

    private func cancelPendingReady() {
        pendingReadyFallback?.cancel()
        pendingReadyFallback = nil
        pendingReady = nil
    }

    /// True while `onReady` waits for the first drawn frame (tests).
    var isReadyPendingFirstFrame: Bool { pendingReady != nil }

    /// The poster covers the video until its first frame (Android hides it in
    /// `onSurfaceTextureUpdated`) and comes back when the player is released.
    ///
    /// While the painted video covers it the poster bitmap is released (the
    /// decoded image is the largest allocation of a full-screen cell); it is
    /// decoded again from the media cache whenever it must cover the surface.
    private func updatePoster() {
        if autoplayFraction > 0, !autoplayGrant, player == nil {
            // Visible autoplay: the poster is decoded when playback is
            // granted; until then whatever the application draws under the
            // player shows through.
            posterView.isHidden = true
            if posterView.image != nil {
                posterView.image = nil
                thumbnailLoaded = false
            }
            return
        }
        if player != nil && videoReadyForDisplay {
            posterView.isHidden = true
            if posterView.image != nil {
                posterView.image = nil
                thumbnailLoaded = false
            }
            return
        }
        posterView.isHidden = posterView.image == nil
        if posterView.image == nil, thumbnail != nil, !thumbnailLoaded, bounds.width > 0, bounds.height > 0 {
            loadThumbnail()
        }
    }

    /// True once the covered poster gave its bitmap back (tests, diagnostics).
    var isPosterReleased: Bool { thumbnail != nil && posterView.image == nil && !thumbnailLoaded }

    var isPosterVisible: Bool { !posterView.isHidden }

    // MARK: Poster (`thumbnail()`)

    func setThumbnail(_ source: String?, cacheKey: String?, policy: Int, maxAgeMs: Int64) {
        let next = source.flatMap { $0.isEmpty ? nil : PamMediaThumbnail(
            source: $0, cacheKey: cacheKey, policy: policy, maxAgeMs: maxAgeMs
        ) }
        guard next != thumbnail else { return }
        thumbnail = next
        thumbnailLoaded = false
        cancelThumbnailRequests()
        posterView.image = nil
        updatePoster()
        if next != nil, !thumbnailLoaded, bounds.width > 0, bounds.height > 0 {
            loadThumbnail()
        }
    }

    private func cancelThumbnailRequests() {
        thumbnailGeneration &+= 1
        thumbnailFailures = 0
        thumbnailRetryAfter = 0
        thumbnailTask?.cancel()
        thumbnailTask = nil
        if thumbnailRequestId != PHInvalidImageRequestID {
            PHImageManager.default().cancelImageRequest(thumbnailRequestId)
            thumbnailRequestId = PHInvalidImageRequestID
        }
        if posterView.image == nil { thumbnailLoaded = false }
    }

    private func loadThumbnail() {
        // A playing surface has already given the covered bitmap back.
        // Subsequent layouts must not decode it again only to discard it in
        // updatePoster(), especially local posters decoded on the main thread.
        guard !(player != nil && videoReadyForDisplay),
              thumbnailFailures < 3, CACurrentMediaTime() >= thumbnailRetryAfter,
              let thumbnail else { return }
        thumbnailLoaded = true
        let generation = thumbnailGeneration
        let size = bounds.size
        let deliver: (UIImage?) -> Void = { [weak self] image in
            guard let self, self.thumbnailGeneration == generation else { return }
            self.thumbnailTask = nil
            self.thumbnailRequestId = PHInvalidImageRequestID
            guard let image else {
                // Retry only on a later layout, with a bounded budget and
                // backoff. A failed response is not a successfully loaded
                // poster, but must not trigger a network loop either.
                self.thumbnailLoaded = false
                self.thumbnailFailures += 1
                self.thumbnailRetryAfter = CACurrentMediaTime() + Double(self.thumbnailFailures)
                return
            }
            self.thumbnailFailures = 0
            self.thumbnailRetryAfter = 0
            self.posterView.image = image
            self.updatePoster()
        }
        let source = thumbnail.source
        if PamPhotoAssetURI.identifier(source) != nil {
            guard let asset = PamPhotoAssetURI.asset(source) else { return }
            let options = PHImageRequestOptions()
            options.isNetworkAccessAllowed = true
            options.deliveryMode = .highQualityFormat
            let scale = window?.screen.scale ?? UIScreen.main.scale
            thumbnailRequestId = PHImageManager.default().requestImage(
                for: asset,
                targetSize: CGSize(width: size.width * scale, height: size.height * scale),
                contentMode: .aspectFill,
                options: options
            ) { image, info in
                if info?[PHImageResultIsDegradedKey] as? Bool == true { return }
                DispatchQueue.main.async { deliver(image) }
            }
            return
        }
        guard let url = URL(string: source),
              let scheme = url.scheme?.lowercased(),
              scheme == "https" || scheme == "http" else {
            deliver(localImageResolver?(source, size))
            return
        }
        let decode: (Data) -> UIImage? = { data in
            PamImageDownsampling.image(data: data, targetSize: size)
                ?? UIImage(data: data).map { $0.preparingForDisplay() ?? $0 }
        }
        let fetch: () -> Void = { [weak self] in
            DispatchQueue.main.async {
                guard let self, self.thumbnailGeneration == generation,
                      !(self.player != nil && self.videoReadyForDisplay) else { return }
                let task = URLSession.shared.dataTask(with: url) { data, response, _ in
                    guard let data, !data.isEmpty,
                          (response as? HTTPURLResponse).map({ (200..<300).contains($0.statusCode) }) ?? true else {
                        DispatchQueue.main.async { deliver(nil) }
                        return
                    }
                    if thumbnail.policy >= 3 {
                        PamMediaDiskCache.shared.store(
                            data,
                            source: source,
                            stableKey: thumbnail.cacheKey,
                            checksum: nil,
                            limit: 0,
                            pinned: false
                        )
                    }
                    let image = decode(data)
                    DispatchQueue.main.async { deliver(image) }
                }
                self.thumbnailTask = task
                task.resume()
            }
        }
        guard thumbnail.policy >= 3 else {
            fetch()
            return
        }
        PamMediaDiskCache.shared.data(
            source: source,
            stableKey: thumbnail.cacheKey,
            maxAgeMs: thumbnail.maxAgeMs
        ) { data in
            guard let data else {
                if thumbnail.policy != 7 { fetch() }
                return
            }
            let image = decode(data)
            DispatchQueue.main.async { deliver(image) }
        }
    }

    // MARK: Hidden release

    /// A playing view that is hidden without a coverage notification (an
    /// ancestor hidden or made transparent, the view scrolled into a detached
    /// pager page) keeps decoding unseen: after `hiddenReleaseDelay` it is
    /// released like a covered route and comes back at the same position.
    /// Returns true when the player was released.
    @discardableResult
    func checkHiddenRelease(now: CFTimeInterval = CACurrentMediaTime()) -> Bool {
        guard !keepAliveWhenCovered, !source.isEmpty, PamRouteCoverage.isCovered(self) else {
            hiddenSince = nil
            return false
        }
        guard let since = hiddenSince else {
            hiddenSince = now
            return false
        }
        guard now - since >= Self.hiddenReleaseDelay else { return false }
        syncCoverage()
        return releasedForCover
    }
    func setLoop(_ value: Bool) { looping = value }
    func setMuted(_ value: Bool) {
        muted = value
        player?.isMuted = value
        PamAudioSession.shared.update()
    }
    func setVolume(_ value: Float) {
        volume = min(max(value, 0), 1)
        player?.volume = volume
        PamAudioSession.shared.update()
    }
    func seek(_ seconds: Double) {
        currentTime = max(seconds, 0)
        if pendingRestore, !releasedForBackground, !releasedForCover, !idleSurface {
            // A seek on a suspended paused player draws that frame on demand.
            resumeSource = source
            resumeAt = currentTime
            restorePlayer()
            return
        }
        guard let player else { return }
        let time = CMTime(seconds: currentTime, preferredTimescale: 600)
        if player.timeControlStatus == .paused {
            // Paused: draw the exact frame (Android SEEK_CLOSEST).
            player.seek(to: time, toleranceBefore: .zero, toleranceAfter: .zero)
        } else {
            player.seek(to: time)
        }
    }
    func setPlaybackRate(_ value: Float) {
        playbackRate = min(max(value, 0.25), 4)
        if player?.timeControlStatus == .playing { player?.rate = playbackRate }
    }

    private func play() {
        guard let player else { return }
        guard startBufferSeconds > 0, let item = player.currentItem,
              pamBufferedAhead(item.loadedTimeRanges.map(\.timeRangeValue), at: item.currentTime().seconds)
                < startBufferSeconds,
              !item.isPlaybackBufferFull else {
            cancelStartBuffer()
            startPlayback(player)
            return
        }
        // Wait for the start buffer (event-driven, no polling); the stall is
        // reported like any other buffering.
        guard startBufferObservation == nil else { return }
        if !buffering {
            buffering = true
            onBuffering?(true)
        }
        startBufferObservation = item.observe(\.loadedTimeRanges, options: [.new]) { [weak self] item, _ in
            DispatchQueue.main.async {
                guard let self, self.player?.currentItem === item, self.startBufferObservation != nil else { return }
                let ahead = pamBufferedAhead(item.loadedTimeRanges.map(\.timeRangeValue), at: item.currentTime().seconds)
                guard ahead >= self.startBufferSeconds || item.isPlaybackBufferFull else { return }
                self.cancelStartBuffer()
                if let player = self.player { self.startPlayback(player) }
            }
        }
    }

    private func startPlayback(_ player: AVPlayer) {
        player.playImmediately(atRate: playbackRate)
        PamAudioSession.shared.update()
    }

    /// Pauses the player (and a play still waiting for its start buffer).
    private func pause() {
        if startBufferObservation != nil, buffering {
            buffering = false
            onBuffering?(false)
        }
        cancelStartBuffer()
        player?.pause()
        PamAudioSession.shared.update()
    }

    /// An item failure caused by the audio renderer (OSStatus -12746, usually
    /// wrapped in AVFoundation -11800), not by the network or the file.
    static func isAudioRenderFailure(_ error: Error?) -> Bool {
        var current = error.map { $0 as NSError }
        var depth = 0
        while let nsError = current, depth < 8 {
            if nsError.code == -12746 { return true }
            current = nsError.userInfo[NSUnderlyingErrorKey] as? NSError
            depth += 1
        }
        return false
    }

    var hasPendingStartBuffer: Bool { startBufferObservation != nil }

    private func cancelStartBuffer() {
        startBufferObservation?.invalidate()
        startBufferObservation = nil
    }

    /// App no longer active (system UI over it): the player only pauses.
    func onHostPause() {
        resumeAfterPause = resumeAfterPause || player?.timeControlStatus == .playing
            || startBufferObservation != nil
        pause()
    }

    /// App in background: unless `keepAliveWhenCovered`, the decoder is
    /// released, keeping position and play intent (Android parity).
    func onHostBackground() {
        guard !keepAliveWhenCovered, !releasedForBackground else { return }
        releasedForBackground = true
        guard !source.isEmpty else { return }
        if !releasedForCover {
            rememberResumePoint()
            if resumeSource != source {
                resumeSource = source
                resumeAt = currentTime
            }
            resumePlaying = resumeAfterPause
            sourceGeneration &+= 1
            releasePlayer()
        }
        resumeAfterPause = false
        pendingRestore = true
    }

    /// App active again: only a player that was playing (or asked to play)
    /// is prepared now; a paused one waits for play or seek.
    func onHostResume() {
        guard releasedForBackground else {
            if resumeAfterPause {
                resumeAfterPause = false
                play()
            }
            return
        }
        releasedForBackground = false
        guard pendingRestore, !releasedForCover, !idleSurface, !source.isEmpty else { return }
        if autoPlay || resumePlaying {
            restorePlayer()
        }
    }

    private func releasePlayer(restoresPoster: Bool = true) {
        surfaceGeneration &+= 1
        cancelStartBuffer()
        audioGroup = nil
        textGroup = nil
        if photoVideoRequestId != PHInvalidImageRequestID {
            PHImageManager.default().cancelImageRequest(photoVideoRequestId)
            photoVideoRequestId = PHInvalidImageRequestID
        }
        if let observer, let player { player.removeTimeObserver(observer) }
        if let endToken { NotificationCenter.default.removeObserver(endToken) }
        observer = nil
        endToken = nil
        statusObservation?.invalidate()
        statusObservation = nil
        bufferingObservation?.invalidate()
        bufferingObservation = nil
        readyForDisplayObservation?.invalidate()
        readyForDisplayObservation = nil
        videoReadyForDisplay = false
        cancelPendingReady()
        // The surface lets go first, then the player is torn down off the
        // main thread (Android releases on the player's own thread): pausing
        // or freeing an AVPlayer whose item is still loading over the network
        // waits for that load, which froze the UI for seconds (a pager glide
        // stopped between pages, a first story page stayed black).
        playerView.playerLayer.player = nil
        controller?.player = nil
        if let doomed = player {
            player = nil
            Self.retire(doomed)
        }
        resumeAfterInterruption = false
        // Not while deallocating (`restoresPoster == false`): the weak
        // registry drops this view by itself, and `self` must not escape deinit.
        if restoresPoster {
            PamAudioSession.shared.unregister(self)
            PamAudioSession.shared.update()
            updatePoster()
        } else {
            DispatchQueue.main.async { PamAudioSession.shared.update() }
        }
    }

    /// Serial queue where released players are paused, emptied and freed.
    private static let retireQueue = DispatchQueue(label: "dev.pam.native.media-retire", qos: .utility)

    /// Players handed to `retireQueue` and not freed yet (tests, diagnostics).
    private(set) static var retiringPlayers = 0

    /// Cancels the item's loading on the caller (non-blocking) and pauses,
    /// empties and frees the player on `retireQueue`.
    static func retire(_ player: AVPlayer) {
        let item = player.currentItem
        item?.cancelPendingSeeks()
        (item?.asset as? AVURLAsset)?.cancelLoading()
        retiringPlayers += 1
        retireQueue.async {
            player.pause()
            player.replaceCurrentItem(with: nil)
            DispatchQueue.main.async { retiringPlayers -= 1 }
        }
    }

    // MARK: Visible autoplay and screen-gated prepare

    func setAutoPlayVisible(_ fraction: CGFloat) {
        let value = fraction.isFinite ? min(max(fraction, 0), 1) : 0
        guard value != autoplayFraction else { return }
        let enabling = autoplayFraction == 0
        autoplayFraction = value
        if value > 0 {
            if enabling {
                autoplayGrant = false
                // A player prepared before the policy took over waits for its grant.
                if player != nil {
                    rememberAutoplayPosition()
                    sourceGeneration &+= 1
                    releasePlayer()
                }
                updatePoster()
            }
            if window != nil { PamMediaVisibility.join(self) }
        } else {
            PamMediaVisibility.leave(self)
            autoplayReleaseGeneration &+= 1
            autoplayGrant = false
            updatePoster()
            if player == nil, !source.isEmpty, !releasedForCover, !releasedForBackground, !idleSurface {
                restorePlayer()
            }
        }
    }

    func setAutoPlayGroup(_ value: String) {
        guard autoplayGroup != value else { return }
        autoplayGroup = value
        PamMediaVisibility.schedule()
    }

    var autoplayThreshold: CGFloat { autoplayFraction }
    var autoplayGroupName: String { autoplayGroup }
    /// True while the visible-autoplay policy lets this player play (tests, diagnostics).
    var autoplayGranted: Bool { autoplayGrant }

    /// The visible part of the view in window coordinates, nil when it
    /// cannot play (hidden, covered, suspended, idle, no source).
    func visibleRect() -> CGRect? {
        guard !source.isEmpty, !releasedForCover, !releasedForBackground, !idleSurface,
              !Self.appInBackground, !PamRouteCoverage.isCovered(self) else { return nil }
        return pamVisibleRectInWindow()
    }

    /// The policy's decision: playback granted (prepare and play) or
    /// withdrawn (pause now, release later).
    func grantAutoplay(_ granted: Bool) {
        guard autoplayFraction > 0, granted != autoplayGrant else { return }
        autoplayGrant = granted
        autoplayReleaseGeneration &+= 1
        if granted {
            if let player, player.currentItem?.status == .readyToPlay {
                if autoPlay { play() }
            } else if player == nil, !source.isEmpty, !releasedForCover, !releasedForBackground, !idleSurface {
                restorePlayer()
            }
            updatePoster()
        } else {
            pause()
            scheduleAutoplayRelease()
        }
    }

    private func scheduleAutoplayRelease() {
        let generation = autoplayReleaseGeneration
        Self.scheduleAutoplayReleaseWork(self, Self.autoplayReleaseDelay) { [weak self] in
            guard let self, self.autoplayReleaseGeneration == generation, !self.autoplayGrant,
                  self.autoplayFraction > 0 else { return }
            self.releaseForAutoplay()
        }
    }

    /// Frees a player whose grant was withdrawn; its position resumes the next grant.
    func releaseForAutoplay() {
        guard player != nil else { return }
        rememberAutoplayPosition()
        sourceGeneration &+= 1
        releasePlayer()
    }

    private func rememberAutoplayPosition() {
        guard autoplayFraction > 0, !source.isEmpty, let player,
              let item = player.currentItem, item.status == .readyToPlay else { return }
        let position = player.currentTime().seconds
        let total = item.duration.seconds
        guard position.isFinite else { return }
        // Stopped at its end: the next grant starts over.
        let value = total.isFinite && total > 0 && position >= total - 0.25 ? 0 : position
        Self.autoplayPositions[source] = value
        Self.autoplayPositionOrder.removeAll { $0 == source }
        Self.autoplayPositionOrder.append(source)
        if Self.autoplayPositionOrder.count > 64 {
            Self.autoplayPositions[Self.autoplayPositionOrder.removeFirst()] = nil
        }
    }

    /// The nearest virtual list, when it scrolls (not a pager: pagers prepare
    /// their next page on purpose).
    private var scrollingList: PamVirtualListView? {
        var parent = superview
        while let current = parent {
            if let list = current as? PamVirtualListView { return list.pamPagingEnabled ? nil : list }
            parent = current.superview
        }
        return nil
    }

    /// True when the source must wait until this view shows on screen
    /// outside a fling (Android `awaitScreen`).
    private func awaitScreen() -> Bool {
        guard !keepAliveWhenCovered, let list = scrollingList else {
            stopAwaitingScreen()
            return false
        }
        if window != nil, pamVisibleRectInWindow() != nil, !list.isDecelerating {
            stopAwaitingScreen()
            return false
        }
        awaitingScreen = true
        if window != nil { PamMediaVisibility.awaitScreen(self) }
        return true
    }

    private func stopAwaitingScreen() {
        guard awaitingScreen else { return }
        awaitingScreen = false
        PamMediaVisibility.stopAwaiting(self)
    }

    /// Checked by `PamMediaVisibility`: on screen and its list not flinging.
    func screenReadyToPrepare() -> Bool {
        if awaitingGlide {
            guard window != nil, !ancestorGlideRunning else { return false }
            if !awaitingScreen { return true }
        }
        guard awaitingScreen, window != nil, pamVisibleRectInWindow() != nil else { return false }
        return !(scrollingList?.isDecelerating ?? false)
    }

    /// Prepares the source once it shows on screen (posted after that frame).
    func prepareAfterScreen() {
        // setSource decides again (a list row still ahead keeps waiting).
        awaitingGlide = false
        awaitingScreen = false
        guard player == nil, !source.isEmpty, !releasedForCover, !releasedForBackground, !idleSurface else { return }
        restorePlayer()
    }

    /// Player state for tests.
    var hasPlayer: Bool { player != nil }
    var isUsingPlayerLayer: Bool { playerView.playerLayer.player != nil }
}

/// Poster request of a `PamMediaView` (`thumbnail()` and its cache options).
struct PamMediaThumbnail: Equatable, Sendable {
    let source: String
    let cacheKey: String?
    let policy: Int
    let maxAgeMs: Int64
}

/// Seconds of media loaded contiguously ahead of [position] in [ranges]
/// (`AVPlayerItem.loadedTimeRanges`); 0 when the playhead is outside them.
func pamBufferedAhead(_ ranges: [CMTimeRange], at position: Double) -> Double {
    let playhead = position.isFinite ? max(0, position) : 0
    for range in ranges {
        let start = range.start.seconds
        let end = (range.start + range.duration).seconds
        guard start.isFinite, end.isFinite else { continue }
        // A small tolerance: the playhead sits a frame before the range start after a seek.
        if playhead >= start - 0.05 && playhead < end {
            return end - playhead
        }
    }
    return 0
}

extension PamMediaView: PamSharedContentView {
    var sharedFit: Int? {
        switch gravity {
        case .resizeAspectFill: return PamSharedFit.cover
        case .resize: return PamSharedFit.fill
        default: return PamSharedFit.contain
        }
    }

    /// A frame is on the surface (the poster went away after the first one).
    private var frameShown: Bool { player != nil && videoReadyForDisplay && window != nil }

    var hasSharedContent: Bool {
        frameShown || (!posterView.isHidden && posterView.hasSharedContent)
    }

    /// The frame on screen (a render-server snapshot, so a closing viewer
    /// keeps its current frame) cropped to the drawn video rect, or the poster.
    func sharedContent() -> PamSharedContent? {
        if frameShown {
            #if os(tvOS)
            let rect = playerView.playerLayer.videoRect
            #else
            let rect = controller.map { $0.videoBounds } ?? playerView.playerLayer.videoRect
            #endif
            let surface: UIView = controller?.view ?? playerView
            if rect.width > 0, rect.height > 0,
               let snapshot = surface.snapshotView(afterScreenUpdates: false) {
                let frame = UIView(frame: CGRect(origin: .zero, size: rect.size))
                frame.clipsToBounds = true
                snapshot.frame = CGRect(
                    x: -rect.minX, y: -rect.minY,
                    width: surface.bounds.width, height: surface.bounds.height
                )
                frame.addSubview(snapshot)
                return PamSharedContent(view: frame, size: rect.size)
            }
        }
        return posterView.isHidden ? nil : posterView.sharedContent()
    }

    /// The poster slot shows what flew in until the real poster decodes or
    /// the first frame covers it: no black frame while a video loads.
    func adoptSharedPlaceholder(_ image: UIImage) -> Bool {
        guard !hasSharedContent else { return false }
        posterView.image = image
        posterView.isHidden = false
        return true
    }
}

// MARK: Audio session (expo-video `auto` mixing, interruptions, route)

extension PamMediaView: PamAudioParticipant {
    var audioPlaying: Bool {
        guard let player else { return false }
        return player.rate != 0 || hasPendingStartBuffer
    }

    var audioAudible: Bool { !muted && volume > 0 }

    func audioInterruptionBegan() {
        resumeAfterInterruption = resumeAfterInterruption || audioPlaying
        pause()
    }

    func audioInterruptionEnded(shouldResume: Bool) {
        let resume = resumeAfterInterruption && shouldResume
        resumeAfterInterruption = false
        guard resume, player != nil, !Self.appInBackground else { return }
        play()
    }

    func audioOutputLost() {
        resumeAfterPause = false
        resumeAfterInterruption = false
        pause()
    }
}
