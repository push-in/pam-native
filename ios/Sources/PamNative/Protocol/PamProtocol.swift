import Foundation

public enum PamProtocolError: Error {
    case invalidProtocol(String)
    case invalidPayload(String)
}

public let PAM_PROTOCOL_VERSION = 1
/// Closed core tables; later IDs live in the extension table from
/// `PAM_EXTENSION_BASE`, in the same u16 property field.
public let PAM_CORE_PROPERTY_LIMIT = 543
public let PAM_CORE_EVENT_LIMIT = 80
public let PAM_EXTENSION_BASE = 1001
/// Highest IDs this renderer implements, exported in the renderer contract.
/// `scripts/protocol-parity.py` pins them to the PHP tables.
public let PAM_PROPERTY_CEILING = 543
public let PAM_EXTENSION_PROPERTY_CEILING = 1043
public let PAM_EVENT_CEILING = 80
public let PAM_EXTENSION_EVENT_CEILING = 1002
private let MAX_FRAME_BYTES = 16 * 1024 * 1024
private let MAX_MUTATIONS = 800_000
private let MAX_PROPERTIES = 128
private let MAX_VALUE_BYTES = 1024 * 1024
private let MAX_PACKED_LIST_ITEMS = 100_000
private let MAX_PACKED_SECTIONS = 10_000
private let MAX_PACKED_SECTION_ENTRIES = 100_000

private func strictUTF8(_ value: Data, label: String) throws -> String {
    guard let decoded = String(data: value, encoding: .utf8) else {
        throw PamProtocolError.invalidPayload("\(label) is not valid UTF-8")
    }
    return decoded
}

public enum NodeKind: Int {
    case screen = 1
    case column = 2
    case row = 3
    case text = 4
    case button = 5
    case input = 6
    case image = 7
    case scroll = 8
    case list = 9
    case spacer = 10
    case view = 11
    case pressable = 12
    case activityIndicator = 13
    case toggle = 14
    case modal = 15
    case imageBackground = 16
    case keyboardAvoidingView = 17
    case sectionList = 18
    case refreshControl = 19
    case statusBar = 20
    case safeAreaView = 21
    case drawerLayout = 22
    case inputAccessoryView = 23
    case customView = 24
    case navigationHost = 25
    case virtualList = 26
    case webView = 27
    case media = 28
    case drawingCanvas = 29
    case tabHost = 30
    case canvas = 31

    public init(_ rawValue: Int) throws {
        guard let kind = NodeKind(rawValue: rawValue) else {
            throw PamProtocolError.invalidProtocol("Unknown node kind: \(rawValue)")
        }
        self = kind
    }
}

public enum EventKind: Int {
    case press = 1
    case change = 2
    case back = 3
    case moduleResult = 4
    case longPress = 5
    case focus = 6
    case blur = 7
    case submit = 8
    case scroll = 9
    case refresh = 10
    case toggle = 11
    case endReached = 12
    case drawerOpen = 13
    case drawerClose = 14
    case native = 15
    case appState = 16
    case dimensions = 17
    case memoryPressure = 18
    case imageLoadStart = 19
    case imageProgress = 20
    case imageLoad = 21
    case imageError = 22
    case imageLoadEnd = 23
    case inputEndEditing = 24
    case inputSelectionChange = 25
    case inputContentSizeChange = 26
    case inputKeyPress = 27
    case pressIn = 28
    case pressOut = 29
    case pressMove = 30
    case modalRequestClose = 31
    case modalShow = 32
    case modalDismiss = 33
    case modalOrientationChange = 34
    case clickOutside = 35
    case intersect = 36
    case mutate = 37
    case resize = 38
    case touchStart = 39
    case touchMove = 40
    case touchEnd = 41
    case gestureBegin = 42
    case gestureUpdate = 43
    case gestureEnd = 44
    case gestureCancel = 45
    case bottomSheetChange = 46
    case bottomSheetDismiss = 47
    case webViewLoad = 48
    case webViewError = 49
    case webViewMessage = 50
    case mediaReady = 51
    case mediaProgress = 52
    case mediaEnd = 53
    case mediaError = 54
    case dragStart = 55
    case dragEnd = 56
    case drop = 57
    case menuAction = 58
    case navigationGesturePop = 59
    case animationComplete = 60
    case mediaCacheHit = 61
    case mediaCacheMiss = 62
    case mediaCacheProgress = 63
    case mediaCacheReady = 64
    case accessibilityAction = 65
    case spanPress = 66
    case layout = 67
    case mediaBuffering = 68
    case mediaLoadStart = 69
    case doubleTap = 70
    case gestureSettle = 71
    case scrollBeginDrag = 72
    case scrollEndDrag = 73
    case momentumScrollEnd = 74
    case textLayout = 75
    case keyboardVisibility = 76
    case pageChange = 77
    case routeCovered = 78
    case routeFocused = 79
    case listWindow = 80
    case keyDown = 1001
    case mediaTracks = 1002
}

public enum PropValue {
    case text(String)
    case integer(Int64)
    case decimal(Double)
    case flag(Bool)
    case bytes(Data)
    case strings(PackedStringList)
    case sections(PackedSectionList)
    case properties([String: WireValue])

    public func text() -> String {
        if case let .text(value) = self { return value }
        return ""
    }

    public func integer() -> Int64 {
        if case let .integer(value) = self { return value }
        return 0
    }

    public func decimal() -> Double {
        if case let .decimal(value) = self { return value }
        return 0
    }

    public func flag() -> Bool {
        if case let .flag(value) = self { return value }
        return false
    }
}

public struct PackedStringList {
    private let bytes: Data
    private let offsets: [Int]
    private let lengths: [Int]

    public var size: Int { offsets.count }

    public init(_ source: Data, _ offsets: [Int], _ lengths: [Int]) {
        self.bytes = source
        self.offsets = offsets
        self.lengths = lengths
    }

    public subscript(index: Int) -> String {
        guard index >= 0 && index < offsets.count else {
            return ""
        }
        let start = offsets[index]
        let length = lengths[index]
        let value = bytes.subdata(in: start ..< start + length)
        return String(decoding: value, as: UTF8.self)
    }

    public static func decode(_ source: Data) throws -> PackedStringList {
        return try BinaryReader.withSource(source) { reader in
            let count = try reader.u32()
            let safeCount = Int(count)
            guard safeCount <= MAX_PACKED_LIST_ITEMS else {
                throw PamProtocolError.invalidPayload("List contains too many items")
            }
            var offsets = [Int]()
            offsets.reserveCapacity(safeCount)
            var lengths = [Int]()
            lengths.reserveCapacity(safeCount)

            for _ in 0..<safeCount {
                let length = try reader.u32()
                guard length <= MAX_VALUE_BYTES else {
                    throw PamProtocolError.invalidPayload("List item is too large")
                }
                let offset = reader.offset
                let value = try reader.bytes(Int(length))
                _ = try strictUTF8(value, label: "List item")
                offsets.append(offset)
                lengths.append(Int(length))
            }
            try reader.finish()

            return PackedStringList(source, offsets, lengths)
        }
    }
}

public struct PackedSectionList {
    public struct Entry {
        let kind: Int
        let offset: Int
        let length: Int

        fileprivate static func decode(source: inout BinaryReader, kind: Int) throws -> Entry {
            let length = try source.u32()
            guard length <= MAX_VALUE_BYTES else {
                throw PamProtocolError.invalidPayload("Section value too large")
            }
            let value = source.offset
            let bytes = try source.bytes(Int(length))
            _ = try strictUTF8(bytes, label: "Section value")
            return Entry(kind: kind, offset: value, length: Int(length))
        }
    }

    private let bytes: Data
    private let entries: [Entry]

    public static let headerKind = 1
    public static let itemKind = 2
    public var size: Int { entries.count }

    public init(_ source: Data, _ entries: [Entry]) {
        self.bytes = source
        self.entries = entries
    }

    public func isHeader(index: Int) -> Bool {
        guard index >= 0 && index < entries.count else { return false }
        return entries[index].kind == Self.headerKind
    }

    public subscript(index: Int) -> String {
        let entry = entries[index]
        let value = bytes.subdata(in: entry.offset ..< (entry.offset + entry.length))
        return String(decoding: value, as: UTF8.self)
    }

    public static func decode(_ source: Data) throws -> PackedSectionList {
        return try BinaryReader.withSource(source) { reader in
            let sections = try reader.u32()
            let safeSections = Int(sections)
            guard safeSections <= MAX_PACKED_SECTIONS else {
                throw PamProtocolError.invalidPayload("Section list contains too many sections")
            }

            var entries: [Entry] = []
            for _ in 0..<safeSections {
                entries.append(
                    try Entry.decode(source: &reader, kind: Self.headerKind)
                )
                let itemCount = try reader.u32()
                let safeItemCount = Int(itemCount)
                guard safeItemCount <= MAX_PACKED_LIST_ITEMS,
                      entries.count + safeItemCount <= MAX_PACKED_SECTION_ENTRIES else {
                    throw PamProtocolError.invalidPayload("Section list contains too many items")
                }
                for _ in 0..<safeItemCount {
                    entries.append(
                        try Entry.decode(source: &reader, kind: Self.itemKind)
                    )
                }
            }
            try reader.finish()
            return PackedSectionList(source, entries)
        }
    }

}

public struct NodeSpec {
    public let id: Int64
    public let parent: Int64
    public let index: Int
    public let kind: NodeKind
    public var properties: [Int: PropValue]

    init(id: Int64, parent: Int64, index: Int, kind: NodeKind, properties: [Int: PropValue]) {
        self.id = id
        self.parent = parent
        self.index = index
        self.kind = kind
        self.properties = properties
    }
}

public struct Frame {
    public let x: Float
    public let y: Float
    public let width: Float
    public let height: Float
}

public enum Mutation {
    case create(NodeSpec)
    case remove(Int64)
    case update(id: Int64, key: Int, value: PropValue?)
    case move(id: Int64, parent: Int64, index: Int)
    case layout(id: Int64, frame: Frame)
    case setRoot(Int64)
}

public enum PamConstants {
    // Common property keys used by the runtime/renderer.
    public static let text = 1
    public static let value = 2
    public static let placeholder = 3
    public static let keyboardType = 47
    public static let secure = 46
    public static let inputMode = 218
    public static let inputAutoCorrect = 211
    public static let inputAutoCapitalize = 212
    public static let maxLength = 93
    public static let inputEditable = 210
    public static let autoComplete = 48
    public static let returnKeyType = 95
    public static let inputSubmitBehavior = 224
    public static let inputSelectionStart = 221
    public static let inputSelectionEnd = 222
    public static let autoFocus = 94
    public static let inputShowSoftInputOnFocus = 223
    public static let multiline = 45
    public static let inputDebounceMs = 49
    public static let inputSyncMode = 50
    public static let placeholderColor = 91
    public static let selectionColor = 92
    public static let textSelectable = 161
    public static let textDataDetectorType = 169
    public static let inputCaretHidden = 213
    public static let inputContextMenuHidden = 214
    public static let inputCursorColor = 215
    public static let inputMinLines = 219
    public static let inputSelectTextOnFocus = 220
    public static let inputTextAlignVertical = 225
    public static let inputScrollEnabled = 227
    public static let source = 4
    public static let width = 5
    public static let height = 6
    public static let minWidth = 31
    public static let items = 16
    public static let onPress = 14
    public static let onChange = 15
    public static let onLongPress = 19
    public static let onFocus = 20
    public static let onBlur = 21
    public static let onSubmit = 22
    public static let onScroll = 23
    public static let onRefresh = 24
    public static let onToggle = 25
    public static let onEndReached = 83
    public static let endReachedThreshold = 84
    public static let onDrawerOpen = 87
    public static let onDrawerClose = 88
    public static let visible = 57
    public static let progressColor = 53
    public static let pointerEvents = 133
    public static let activityAnimating = 189
    public static let activityHidesWhenStopped = 190
    public static let activitySize = 191
    public static let refreshing = 63
    public static let checked = 51
    public static let loading = 52
    public static let selected = 66
    public static let elevation = 56
    public static let drawerOpen = 85
    public static let drawerPosition = 86
    public static let modalPresentation = 58
    public static let refreshColors = 157
    public static let refreshProgressBackgroundColor = 158
    public static let refreshProgressViewOffset = 159
    public static let refreshIndicatorSize = 160
    public static let switchTrackColorFalse = 192
    public static let switchTrackColorTrue = 193
    public static let switchThumbColor = 194
    public static let scrollEnabled = 64
    public static let showsScrollIndicator = 65
    public static let listRowHeight = 81
    public static let listPrefetch = 82
    public static let listHorizontal = 172
    public static let listInverted = 174
    public static let listInitialScrollIndex = 175
    public static let listRemoveClippedSubviews = 176
    public static let scrollHorizontal = 177
    public static let scrollContentOffsetX = 178
    public static let scrollContentOffsetY = 179
    public static let scrollKeyboardDismissMode = 188
    public static let scrollPagingEnabled = 185
    public static let scrollSnapInterval = 186
    public static let scrollDecelerationRate = 187
    public static let scrollAnchorToEnd = 385
    public static let scrollMaintainVisibleContentPosition = 386
    public static let scrollAutoScrollToEndThreshold = 387
    public static let scrollTargetTestId = 388
    public static let scrollRequest = 389
    public static let scrollTargetOffset = 390
    public static let drawingColor = 391
    public static let drawingWidth = 392
    public static let drawingMode = 393
    public static let drawingClearRequest = 394
    public static let drawingUndoRequest = 395
    public static let flexWrap = 396
    public static let leftPercent = 397
    public static let topPercent = 398
    public static let rightPercent = 399
    public static let bottomPercent = 400
    public static let shadowOffsetX = 401
    public static let shadowOffsetY = 402
    public static let shadowBlurRadius = 403
    public static let shadowSpreadRadius = 404
    public static let shadowColor = 405
    public static let gestureNativeTransform = 406
    public static let gestureNativeMinScale = 407
    public static let gestureNativeMaxScale = 408
    public static let gestureNativeResetKey = 409
    public static let navigationOrientation = 410
    public static let navigationAutoHideHomeIndicator = 411
    public static let sharedTransitionTag = 412
    public static let navigationTitle = 413
    public static let navigationHeaderShown = 414
    public static let navigationHeaderTransparent = 415
    public static let navigationHeaderBackgroundColor = 416
    public static let navigationHeaderTintColor = 417
    public static let navigationHeaderShadowVisible = 418
    public static let navigationHeaderLargeTitleEnabled = 419
    public static let navigationHeaderSearchEnabled = 420
    public static let navigationHeaderSearchPlaceholder = 421
    public static let navigationPresentation = 422
    public static let navigationGestureDirection = 423
    public static let navigationFullScreenGestureEnabled = 424
    public static let navigationFreezeOnBlur = 425
    public static let navigationSheetDetents = 426
    public static let navigationSheetInitialDetentIndex = 427
    public static let navigationSheetGrabberVisible = 428
    public static let navigationSheetCornerRadius = 429
    public static let navigationSheetExpandsWhenScrolledToEdge = 430
    public static let tabItems = 431
    public static let tabSelectedIndex = 432
    public static let tabPosition = 433
    public static let tabActiveColor = 434
    public static let tabInactiveColor = 435
    public static let tabBackgroundColor = 436
    public static let tabIndicatorColor = 437
    public static let tabSwipeEnabled = 438
    public static let tabScrollEnabled = 439
    public static let canvasCommands = 440
    public static let workletProgram = 441
    public static let workletTarget = 442
    public static let workletDurationMs = 443
    public static let workletIterations = 444
    public static let navigationBarHidden = 445
    public static let statusBarColor = 59
    public static let statusBarStyle = 60
    public static let statusBarHidden = 61
    public static let statusBarAnimated = 170
    public static let statusBarTranslucent = 171
    public static let borderStyle = 446
    public static let scrollTargetAlignment = 447
    public static let pressScale = 448
    public static let sharedTransitionConfig = 449
    public static let accessibilityActions = 450
    public static let onAccessibilityAction = 451
    public static let nativeBackgroundColorResource = 452
    public static let nativeTextColorResource = 453
    public static let nativeBorderColorResource = 454
    public static let nativeStateStyles = 455
    public static let inputFormat = 456
    public static let inputFormatPattern = 457
    public static let inputFormatPlaceholder = 458
    public static let inputFormatPrefix = 459
    public static let inputFormatSuffix = 460
    public static let inputFormatDecimalDigits = 461
    public static let gestureNativeTranslationLimitX = 462
    public static let gestureNativeResetOnEnd = 463
    public static let inputFormatLocale = 464
    public static let scrollIndicatorStyle = 465
    public static let gridMinColumnWidth = 466
    public static let gridTemplate = 467
    public static let gridSpan2xl = 468
    public static let gridOffset2xl = 469
    public static let gridOrder2xl = 470
    public static let flexBasis = 471
    public static let flexBasisPercent = 472
    public static let flexBasisContent = 473
    public static let alignContent = 474
    public static let marginTopAuto = 475
    public static let marginRightAuto = 476
    public static let marginBottomAuto = 477
    public static let minWidthPercent = 478
    public static let minHeightPercent = 479
    public static let borderTopColor = 480
    public static let borderRightColor = 481
    public static let borderBottomColor = 482
    public static let borderLeftColor = 483
    public static let textShadowOffsetX = 484
    public static let textShadowOffsetY = 485
    public static let textShadowRadius = 486
    public static let textShadowColor = 487
    public static let fontFeatureSettings = 488
    public static let transformOriginX = 489
    public static let transformOriginY = 490
    public static let translationYPercent = 491
    public static let backgroundGradient = 492
    public static let boxShadows = 493
    public static let filterColorMatrix = 494
    public static let backdropBlurRadius = 495
    public static let backdropColorMatrix = 496
    public static let borderGradient = 497
    public static let shimmerGradientColor = 498
    public static let shimmerDurationMs = 499
    public static let shimmerEnabled = 500
    public static let textSpans = 501
    public static let onSpanPress = 502
    public static let includeFontPadding = 503
    public static let onLayout = 504
    public static let stickyHeader = 505
    public static let onMediaBuffering = 506
    public static let onMediaLoadStart = 507
    public static let scrollKeyboardInset = 508
    public static let pressDoubleTapDelayMs = 509
    public static let onDoubleTap = 510
    public static let pressTapEffect = 511
    public static let gestureDrag = 512
    public static let gestureDragSnapIndex = 513
    public static let onGestureSettle = 514
    public static let nativeRef = 515
    public static let animationProgram = 516
    public static let animationRestartKey = 517
    public static let transitionSpec = 518
    public static let onScrollBeginDrag = 519
    public static let onScrollEndDrag = 520
    public static let onMomentumScrollEnd = 521
    public static let onTextLayout = 522
    public static let listFullSpan = 523
    public static let listSection = 524
    public static let listActiveSection = 525
    public static let gestureNativeFocalZoom = 526
    public static let needsOffscreenAlphaCompositing = 527
    public static let onPageChange = 528
    public static let refreshEnabled = 529
    public static let mediaKeepAliveWhenCovered = 530
    public static let onRouteCovered = 531
    public static let onRouteFocused = 532
    public static let scrollAnimated = 533
    public static let mediaClock = 534
    public static let mediaClockFormat = 535
    public static let mediaProgress = 536
    public static let accessibilitySelected = 537
    public static let scrollKeyboardPersistTaps = 538
    public static let gestureNativeBounds = 539
    public static let gestureNativeContentAspect = 540
    public static let listPlaceholder = 541
    public static let listWindowed = 542
    public static let listPlaceholderRows = 543
    // Extension table (PAM_EXTENSION_BASE and up).
    public static let listFollowEndOnResize = 1001
    public static let scrollPageTransform = 1002
    public static let mediaStartBufferMs = 1003
    public static let mediaIdleSurface = 1004
    public static let scrollOffsetAnimationMs = 1005
    public static let mediaAutoPlayVisible = 1006
    public static let mediaAutoPlayGroup = 1007
    public static let pressBackgroundColor = 1008
    public static let keyboardProgress = 1009
    public static let modalNavigationBarColor = 1010
    public static let listStackFromEnd = 1011
    public static let onKeyDown = 1012
    public static let captureKeys = 1013
    public static let focusable = 1014
    public static let nextFocusUp = 1015
    public static let nextFocusDown = 1016
    public static let nextFocusLeft = 1017
    public static let nextFocusRight = 1018
    public static let focusGroup = 1019
    public static let focusRing = 1020
    public static let blocksNavigationGesture = 1021
    public static let clockStartedAt = 1022
    public static let clockEndsAt = 1023
    public static let clockDurationMs = 1024
    public static let clockOffsetMs = 1025
    public static let clockRunning = 1026
    public static let clockFormat = 1027
    public static let progressStartedAt = 1028
    public static let progressDurationMs = 1029
    public static let progressOffsetMs = 1030
    public static let progressRunning = 1031
    public static let revealCharMs = 1032
    public static let revealDurationMs = 1033
    public static let revealKey = 1034
    public static let pressNavigationIntent = 1035
    public static let navigationWarmIntent = 1036
    public static let navigationWarmTransition = 1037
    public static let navigationWarmDurationMs = 1038
    public static let mediaAudioTrack = 1039
    public static let mediaTextTrack = 1040
    public static let onMediaTracks = 1041
    public static let sensitive = 1042
    public static let scrollDriver = 1043
    public static let sectionItems = 80
    public static let hostProperties = 100
    public static let zIndex = 97
    public static let opacity = 38
    public static let pressOpacity = 68
    public static let hitSlop = 96
    public static let hitSlopLeft = 233
    public static let hitSlopTop = 234
    public static let hitSlopRight = 235
    public static let hitSlopBottom = 236
    public static let alignItems = 39
    public static let alignSelf = 40
    public static let justifyContent = 41
    public static let textAlign = 42
    public static let overflow = 98
    public static let backgroundColor = 10
    public static let textColor = 11
    public static let fontSize = 12
    public static let enabled = 13
    public static let borderRadius = 35
    public static let rippleColor = 67
    public static let rippleBorderless = 245
    public static let rippleRadius = 246
    public static let rippleForeground = 247
    public static let rippleAlpha = 248
    public static let borderWidth = 36
    public static let borderColor = 37
    public static let borderLeftWidth = 122
    public static let borderTopWidth = 123
    public static let borderRightWidth = 124
    public static let borderBottomWidth = 125
    public static let margin = 26
    public static let marginHorizontal = 27
    public static let marginVertical = 28
    public static let marginLeft = 108
    public static let marginTop = 109
    public static let marginRight = 110
    public static let marginBottom = 111
    public static let testId = 18
    public static let padding = 8
    public static let paddingHorizontal = 29
    public static let paddingVertical = 30
    public static let paddingLeft = 104
    public static let paddingTop = 105
    public static let paddingRight = 106
    public static let paddingBottom = 107
    public static let flexGrow = 7
    public static let accessibilityLabel = 17
    public static let fontWeight = 43
    public static let imageFit = 54
    public static let tintColor = 55
    public static let letterSpacing = 89
    public static let lineHeight = 90
    public static let fontStyle = 128
    public static let fontFamily = 136
    public static let accessibilityRole = 70
    public static let accessibilityHint = 71
    public static let accessible = 140
    public static let accessibilityLiveRegion = 141
    public static let accessibilityImportance = 142
    public static let accessibilityExpanded = 143
    public static let accessibilityBusy = 144
    public static let accessibilityCheckedState = 145
    public static let accessibilityValueMin = 146
    public static let accessibilityValueMax = 147
    public static let accessibilityValueNow = 148
    public static let accessibilityValueText = 149
    public static let safeAreaBottom = 134
    public static let safeAreaTop = 150
    public static let safeAreaRight = 151
    public static let safeAreaLeft = 153
    public static let safeAreaMode = 154
    /// `keyboardVerticalOffset`: extra clearance above the keyboard
    /// (KeyboardAvoidingView, and `<ScrollView keyboardInset>` like Android).
    public static let keyboardVerticalOffset = 155
    /// KeyboardAvoidingView `behavior` (2 = pan: the engine lays a trailing
    /// view directly above the keyboard) and `enabled`.
    public static let keyboardBehavior = 62
    public static let keyboardAvoidingEnabled = 156
    public static let textAllowFontScaling = 163
    public static let textMaxFontSizeMultiplier = 164
    public static let textAdjustsFontSizeToFit = 165
    public static let textMinimumFontScale = 166
    public static let translationX = 72
    public static let translationY = 73
    public static let scaleX = 74
    public static let scaleY = 75
    public static let rotation = 76
    public static let animationDurationMs = 77
    public static let animationEasing = 78
    public static let animateChanges = 79
    public static let animationKind = 139
    public static let navigationOperation = 281
    public static let navigationTransition = 282
    public static let navigationDurationMs = 283
    public static let navigationRevision = 284
    public static let hostName = 99
    public static let onNativeEvent = 101
    public static let flexDirection = 102
    public static let imageDefaultSource = 195
    public static let imageLoadingIndicatorSource = 196
    public static let imageFadeDurationMs = 197
    public static let imageResizeMethod = 198
    public static let imageResizeMultiplier = 199
    public static let imageProgressiveRenderingEnabled = 200
    @available(*, deprecated, renamed: "imageProgressiveRenderingEnabled")
    public static let imageProgressiveRendering = imageProgressiveRenderingEnabled
    public static let imageCachePolicy = 201
    public static let imageOverlayColor = 202
    public static let imageSourceSet = 203
    public static let imageRequestHeaders = 204
    public static let onImageLoadStart = 205
    public static let onImageProgress = 206
    public static let onImageLoad = 207
    public static let onImageError = 208
    public static let onImageLoadEnd = 209
    public static let onInputEndEditing = 229
    public static let onInputSelectionChange = 230
    public static let onInputContentSizeChange = 231
    public static let onInputKeyPress = 232
    public static let onPressIn = 249
    public static let onPressOut = 250
    public static let onPressMove = 251
    public static let onModalRequestClose = 259
    public static let onModalShow = 260
    public static let onModalDismiss = 261
    public static let onModalOrientationChange = 262
    public static let onClickOutside = 285
    public static let onIntersect = 286
    public static let onMutate = 287
    public static let onResize = 288
    public static let onTouchStart = 289
    public static let onTouchMove = 290
    public static let onTouchEnd = 291
    public static let drawerType = 292
    public static let drawerWidth = 293
    public static let drawerOverlayColor = 294
    public static let drawerSwipeEnabled = 295
    public static let drawerSwipeEdgeWidth = 296
    public static let drawerSwipeMinDistance = 297
    public static let drawerKeyboardDismissMode = 298
    public static let drawerHideStatusBarOnOpen = 299
    public static let drawerStatusBarAnimation = 300
    public static let drawerPermanentBreakpoint = 301
    public static let layoutDirection = 302
    public static let gestureType = 303
    public static let gestureEnabled = 304
    public static let gestureMinPointers = 305
    public static let gestureMaxPointers = 306
    public static let gestureDirection = 307
    public static let gestureComposition = 308
    public static let gestureMinDistance = 309
    public static let gestureMinDurationMs = 310
    public static let onGestureBegin = 311
    public static let onGestureUpdate = 312
    public static let onGestureEnd = 313
    public static let onGestureCancel = 314
    public static let bottomSheetSnapPoints = 315
    public static let bottomSheetIndex = 316
    public static let bottomSheetDismissible = 317
    public static let bottomSheetBackdropDismiss = 318
    public static let bottomSheetHandleVisible = 319
    public static let bottomSheetDragEnabled = 320
    public static let bottomSheetKeyboardBehavior = 321
    public static let bottomSheetCornerRadius = 322
    public static let onBottomSheetChange = 323
    public static let onBottomSheetDismiss = 324
    public static let webViewSource = 325
    public static let webViewJavaScriptEnabled = 326
    public static let webViewDomStorageEnabled = 327
    public static let webViewUserAgent = 328
    public static let webViewInjectedJavaScript = 329
    public static let webViewAllowsInlineMedia = 330
    public static let onWebViewLoad = 331
    public static let onWebViewError = 332
    public static let onWebViewMessage = 333
    public static let mediaSource = 334
    public static let mediaType = 335
    public static let mediaAutoPlay = 336
    public static let mediaControls = 337
    public static let mediaLoop = 338
    public static let mediaMuted = 339
    public static let mediaVolume = 340
    public static let mediaCurrentTime = 341
    public static let mediaPlaybackRate = 342
    public static let onMediaReady = 343
    public static let onMediaProgress = 344
    public static let onMediaEnd = 345
    public static let onMediaError = 346
    public static let draggable = 347
    public static let dragData = 348
    public static let dropEnabled = 349
    public static let contextMenuItems = 350
    public static let onDragStart = 351
    public static let onDragEnd = 352
    public static let onDrop = 353
    public static let onMenuAction = 354
    public static let navigationGestureEnabled = 355
    public static let navigationGestureEdgeWidth = 356
    public static let navigationGestureThreshold = 357
    public static let onNavigationGesturePop = 358
    public static let animationKeyframes = 359
    public static let animationIterations = 360
    public static let animationDelayMs = 361
    public static let animationFillMode = 362
    public static let animationPlayState = 363
    public static let animationAutoReverse = 364
    public static let onAnimationComplete = 365
    public static let webViewAllowedHosts = 366
    public static let mediaCachePolicy = 367
    public static let mediaCacheKey = 368
    public static let mediaCacheMaxAgeMs = 369
    public static let mediaCacheTags = 370
    public static let mediaCachePinOffline = 371
    public static let mediaCacheStreaming = 372
    public static let mediaCachePreloadSeconds = 373
    public static let mediaCacheDownloadWhilePlaying = 374
    public static let mediaCacheMaxBytes = 375
    public static let mediaThumbnailSource = 376
    public static let mediaResizeWidth = 377
    public static let mediaResizeHeight = 378
    public static let mediaPriority = 379
    public static let onMediaCacheHit = 380
    public static let onMediaCacheMiss = 381
    public static let onMediaCacheProgress = 382
    public static let onMediaCacheReady = 383
    public static let mediaCacheChecksum = 384
    public static let numberOfLines = 44
    public static let borderTopLeftRadius = 118
    public static let borderTopRightRadius = 119
    public static let borderBottomRightRadius = 120
    public static let borderBottomLeftRadius = 121
    public static let textDecoration = 126
    public static let textTransform = 127
    public static let blurRadius = 135
    public static let translationXPercent = 138
    public static let textEllipsizeMode = 162
    public static let modalAnimationType = 252
    public static let modalBackdropColor = 253
    public static let modalTransparent = 254
    public static let modalAllowSwipeDismissal = 258
}

struct InvalidPropertyContent: Error {
    let reason: String
}

public struct TolerantBatch {
    public let mutations: [Mutation]
    /// One line per property value that was dropped instead of failing the
    /// whole batch (Android parity: `guardProperty` / `onPropertyError`).
    public let skippedProperties: [String]
}

public enum BatchDecoder {
    /// Strict decoding: any invalid value rejects the batch (wire contract).
    public static func decode(_ input: Data) throws -> [Mutation] {
        try decode(input, tolerant: false).mutations
    }

    /// Runtime decoding: a property whose value is invalid but whose size is
    /// known (malformed UTF-8, non-finite decimal, invalid boolean, malformed
    /// packed list or host map, duplicate id) is skipped and reported, so one
    /// bad prop never breaks the tree. Framing errors still reject the batch.
    public static func decodeTolerant(_ input: Data) throws -> TolerantBatch {
        try decode(input, tolerant: true)
    }

    private static func decode(_ input: Data, tolerant: Bool) throws -> TolerantBatch {
        guard input.count <= MAX_FRAME_BYTES else {
            throw PamProtocolError.invalidProtocol("Batch exceeds 16 MiB")
        }
        return try BinaryReader.withSource(input) { reader in
            reader.tolerant = tolerant
            guard try reader.ascii(4) == "PNB1" else {
                throw PamProtocolError.invalidProtocol("Invalid batch magic")
            }
            let version = try reader.u16()
            guard version == PAM_PROTOCOL_VERSION else {
                throw PamProtocolError.invalidProtocol("Unsupported protocol version")
            }
            let count = try reader.u32()
            guard count <= MAX_MUTATIONS else {
                throw PamProtocolError.invalidPayload("Batch has too many mutations")
            }

            var mutations: [Mutation] = []
            mutations.reserveCapacity(count)

            for _ in 0..<count {
                let kind = try reader.u8()
                switch kind {
                case 1:
                    let spec = try reader.node()
                    mutations.append(.create(spec))
                case 2:
                    let id = try reader.positiveId()
                    mutations.append(.remove(id))
                case 3:
                    let id = try reader.positiveId()
                    let key = try reader.u16()
                    let presence = try reader.u8()
                    let value: PropValue?
                    if presence == 1 {
                        guard let decoded = try reader.guardedValue(for: key, node: id) else {
                            // Keep the previous value instead of clearing it.
                            continue
                        }
                        value = decoded
                    } else if presence == 2 {
                        value = nil
                    } else {
                        throw PamProtocolError.invalidPayload("Unknown update marker")
                    }
                    mutations.append(.update(id: id, key: key, value: value))
                case 4:
                    mutations.append(
                        .move(
                            id: try reader.positiveId(),
                            parent: try reader.u64(),
                            index: try reader.u32(),
                        )
                    )
                case 5:
                    let id = try reader.positiveId()
                    let frame = Frame(
                        x: try reader.coordinate(),
                        y: try reader.coordinate(),
                        width: try reader.extent(),
                        height: try reader.extent(),
                    )
                    mutations.append(.layout(id: id, frame: frame))
                case 6:
                    mutations.append(.setRoot(try reader.positiveId()))
                default:
                    throw PamProtocolError.invalidProtocol("Unknown mutation type")
                }
            }

            try reader.finish()
            return TolerantBatch(mutations: mutations, skippedProperties: reader.skippedProperties)
        }
    }
}

struct BinaryReader {
    private let source: Data
    private let raw: UnsafeRawBufferPointer
    private var cursor: Data.Index
    var tolerant = false
    private(set) var skippedProperties: [String] = []

    var offset: Int { cursor }

    private init(source: Data, raw: UnsafeRawBufferPointer) {
        self.source = source
        self.raw = raw
        self.cursor = source.startIndex
    }

    static func withSource<T>(_ source: Data, _ body: (inout BinaryReader) throws -> T) rethrows -> T {
        try source.withUnsafeBytes { raw in
            var reader = BinaryReader(source: source, raw: raw)
            return try body(&reader)
        }
    }

    mutating func ascii(_ length: Int) throws -> String {
        let bytes = try bytes(length)
        guard let value = String(data: bytes, encoding: .ascii) else {
            throw PamProtocolError.invalidPayload("Invalid ascii payload")
        }
        return value
    }

    mutating func u8() throws -> Int {
        Int(try unsigned(1))
    }

    mutating func u16() throws -> Int {
        Int(try unsigned(2))
    }

    mutating func u32() throws -> Int {
        let value = Int(try unsigned(4))
        guard value >= 0 else {
            throw PamProtocolError.invalidPayload("Cannot decode u32")
        }
        return value
    }

    mutating func u64() throws -> Int64 {
        Int64(bitPattern: try unsigned(8))
    }

    mutating func f32() throws -> Float {
        Float(bitPattern: UInt32(truncatingIfNeeded: try unsigned(4)))
    }

    /// A layout origin. CSS offsets and margins move a box outside its parent
    /// (`top: -200px`, `margin-top: -14px`), so any finite value is valid.
    mutating func coordinate() throws -> Float {
        let value = try f32()
        guard value.isFinite else {
            throw PamProtocolError.invalidPayload("Layout coordinate must be finite")
        }
        return value
    }

    /// A layout width or height: finite and never negative.
    mutating func extent() throws -> Float {
        let value = try f32()
        guard value.isFinite && value >= 0 else {
            throw PamProtocolError.invalidPayload("Layout size must be finite and non-negative")
        }
        return value
    }

    mutating func node() throws -> NodeSpec {
        let id = try positiveId()
        let parent = try u64()
        let index = try u32()
        let kindRaw = try u8()
        let kind = try NodeKind(kindRaw)
        let propertyCount = try u16()
        guard propertyCount <= MAX_PROPERTIES else {
            throw PamProtocolError.invalidPayload("Node has too many properties")
        }

        var properties: [Int: PropValue] = [:]
        properties.reserveCapacity(propertyCount)
        for _ in 0..<propertyCount {
            let key = try u16()
            if properties[key] != nil {
                guard tolerant else {
                    throw PamProtocolError.invalidPayload("Duplicate property id")
                }
                skip(key: key, node: id, reason: "duplicate property id (last value kept)")
            }
            if let value = try guardedValue(for: key, node: id) {
                properties[key] = value
            }
        }

        return NodeSpec(
            id: id,
            parent: parent,
            index: index,
            kind: kind,
            properties: properties,
        )
    }

    /// Strict mode: same as `value(for:)`. Tolerant mode: a value whose
    /// frame was read but whose content is invalid is dropped and reported;
    /// the cursor already sits on the next property.
    mutating func guardedValue(for key: Int, node: Int64) throws -> PropValue? {
        guard tolerant else { return try value(for: key) }
        do {
            return try framedValue(for: key)
        } catch let invalid as InvalidPropertyContent {
            skip(key: key, node: node, reason: invalid.reason)
            return nil
        }
    }

    mutating func value(for key: Int) throws -> PropValue {
        do {
            return try framedValue(for: key)
        } catch let invalid as InvalidPropertyContent {
            throw PamProtocolError.invalidPayload(invalid.reason)
        }
    }

    private mutating func skip(key: Int, node: Int64, reason: String) {
        if skippedProperties.count < 32 {
            skippedProperties.append("Invalid property \(key) on node \(node) skipped: \(reason)")
        }
    }

    /// Reads the whole framed value before validating its content, so a
    /// content error (`InvalidPropertyContent`) never desynchronizes the
    /// stream. Framing errors stay `PamProtocolError`.
    private mutating func framedValue(for key: Int) throws -> PropValue {
        let tag = try u8()
        switch tag {
        case 1:
            let bytes = try sizedBytes()
            return .text(try validated { try strictUTF8(bytes, label: "Text property") })
        case 2:
            return .integer(try i64())
        case 3:
            let value = Double(bitPattern: UInt64(bitPattern: try i64()))
            guard value.isFinite else {
                throw InvalidPropertyContent(reason: "Floating property must be finite")
            }
            return .decimal(value)
        case 4:
            switch try u8() {
            case 0: return .flag(false)
            case 1: return .flag(true)
            default: throw InvalidPropertyContent(reason: "Invalid boolean value")
            }
        case 5:
            let value = try sizedBytes()
            switch key {
            case PamConstants.items:
                return .strings(try validated { try PackedStringList.decode(value) })
            case PamConstants.sectionItems:
                return .sections(try validated { try PackedSectionList.decode(value) })
            case PamConstants.hostProperties:
                return .properties(try validated { try WireMap.decode(value) })
            default:
                return .bytes(value)
            }
        default:
            throw PamProtocolError.invalidPayload("Unknown property tag")
        }
    }

    private func validated<T>(_ body: () throws -> T) throws -> T {
        do {
            return try body()
        } catch PamProtocolError.invalidPayload(let reason) {
            throw InvalidPropertyContent(reason: reason)
        } catch PamProtocolError.invalidProtocol(let reason) {
            throw InvalidPropertyContent(reason: reason)
        }
    }

    mutating func positiveId() throws -> Int64 {
        let value = try u64()
        if value <= 0 {
            throw PamProtocolError.invalidPayload("Node ids must be positive")
        }
        return value
    }

    mutating func sizedBytes() throws -> Data {
        let length = try u32()
        guard length <= MAX_VALUE_BYTES else {
            throw PamProtocolError.invalidPayload("Property exceeds one MiB")
        }
        return try bytes(length)
    }

    mutating func bytes(_ count: Int) throws -> Data {
        guard count >= 0 else {
            throw PamProtocolError.invalidPayload("Invalid length")
        }
        let end = cursor + count
        guard end <= source.endIndex else {
            throw PamProtocolError.invalidPayload("Payload truncated")
        }
        defer { cursor = end }
        return source.subdata(in: cursor..<end)
    }

    // Numeric fields are read for every mutation. Avoid allocating a Data slice
    // for each one; only variable-size values need a standalone Data value.
    @inline(__always)
    private mutating func unsigned(_ count: Int) throws -> UInt64 {
        guard source.endIndex - cursor >= count else {
            throw PamProtocolError.invalidPayload("Payload truncated")
        }
        let start = cursor - source.startIndex
        let value: UInt64
        switch count {
        case 1:
            value = UInt64(raw[start])
        case 2:
            value = UInt64(UInt16(littleEndian: raw.loadUnaligned(fromByteOffset: start, as: UInt16.self)))
        case 4:
            value = UInt64(UInt32(littleEndian: raw.loadUnaligned(fromByteOffset: start, as: UInt32.self)))
        case 8:
            value = UInt64(littleEndian: raw.loadUnaligned(fromByteOffset: start, as: UInt64.self))
        default:
            preconditionFailure("Unsupported scalar length")
        }
        cursor += count
        return value
    }

    mutating func skip(_ count: Int) throws {
        _ = try bytes(count)
    }

    mutating func i64() throws -> Int64 {
        Int64(bitPattern: try unsigned(8))
    }

    mutating func d64() throws -> Double {
        let value = Double(bitPattern: try unsigned(8))
        guard value.isFinite else {
            throw PamProtocolError.invalidPayload("Floating property must be finite")
        }
        return value
    }

    func finish() throws {
        if offset != source.endIndex {
            throw PamProtocolError.invalidPayload("Batch has trailing bytes")
        }
    }
}
