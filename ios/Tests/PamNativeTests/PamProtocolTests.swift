import XCTest
@testable import PamNative

final class PamProtocolTests: XCTestCase {
    func testDirectiveProtocolIdsRemainSequentialAndAppendOnly() {
        let events = [
            EventKind.press,
            .change,
            .back,
            .moduleResult,
            .longPress,
            .focus,
            .blur,
            .submit,
            .scroll,
            .refresh,
            .toggle,
            .endReached,
            .drawerOpen,
            .drawerClose,
            .native,
            .appState,
            .dimensions,
            .memoryPressure,
            .imageLoadStart,
            .imageProgress,
            .imageLoad,
            .imageError,
            .imageLoadEnd,
            .inputEndEditing,
            .inputSelectionChange,
            .inputContentSizeChange,
            .inputKeyPress,
            .pressIn,
            .pressOut,
            .pressMove,
            .modalRequestClose,
            .modalShow,
            .modalDismiss,
            .modalOrientationChange,
            .clickOutside,
            .intersect,
            .mutate,
            .resize,
            .touchStart,
            .touchMove,
            .touchEnd,
            .gestureBegin,
            .gestureUpdate,
            .gestureEnd,
            .gestureCancel,
            .bottomSheetChange,
            .bottomSheetDismiss,
            .webViewLoad,
            .webViewError,
            .webViewMessage,
            .mediaReady,
            .mediaProgress,
            .mediaEnd,
            .mediaError,
            .dragStart,
            .dragEnd,
            .drop,
            .menuAction,
            .navigationGesturePop,
            .animationComplete,
            .mediaCacheHit,
            .mediaCacheMiss,
            .mediaCacheProgress,
            .mediaCacheReady,
            .accessibilityAction,
        ]
        XCTAssertEqual(events.map(\.rawValue), events.map(\.rawValue).sorted())
        // Event kinds are append-only and dense (1.5.0 added 70-75).
        for raw in 1...80 {
            XCTAssertNotNil(EventKind(rawValue: raw), "missing event kind \(raw)")
        }
        XCTAssertNil(EventKind(rawValue: 81))
        XCTAssertEqual(EventKind.listWindow.rawValue, 80)
        XCTAssertEqual(PamConstants.listPlaceholder, 541)
        XCTAssertEqual(PamConstants.listWindowed, 542)
        XCTAssertEqual(PamConstants.listPlaceholderRows, 543)
        XCTAssertEqual(EventKind.pageChange.rawValue, 77)
        XCTAssertEqual(EventKind.routeCovered.rawValue, 78)
        XCTAssertEqual(EventKind.routeFocused.rawValue, 79)
        XCTAssertEqual(PamConstants.onPageChange, 528)
        XCTAssertEqual(PamConstants.mediaKeepAliveWhenCovered, 530)
        XCTAssertEqual(PamConstants.onRouteCovered, 531)
        XCTAssertEqual(PamConstants.onRouteFocused, 532)
        XCTAssertEqual(PamConstants.scrollAnimated, 533)
        XCTAssertEqual(PamConstants.mediaClock, 534)
        XCTAssertEqual(PamConstants.mediaClockFormat, 535)
        XCTAssertEqual(PamConstants.mediaProgress, 536)
        XCTAssertEqual(PamConstants.accessibilitySelected, 537)
        XCTAssertEqual(PamConstants.scrollKeyboardPersistTaps, 538)
        XCTAssertEqual(EventKind.doubleTap.rawValue, 70)
        XCTAssertEqual(EventKind.textLayout.rawValue, 75)
        XCTAssertEqual(PamConstants.onClickOutside, 285)
        XCTAssertEqual(PamConstants.onIntersect, 286)
        XCTAssertEqual(PamConstants.onMutate, 287)
        XCTAssertEqual(PamConstants.onResize, 288)
        XCTAssertEqual(PamConstants.onTouchStart, 289)
        XCTAssertEqual(PamConstants.onTouchMove, 290)
        XCTAssertEqual(PamConstants.onTouchEnd, 291)
        XCTAssertEqual(PamConstants.gestureType, 303)
        XCTAssertEqual(PamConstants.onGestureCancel, 314)
        XCTAssertEqual(PamConstants.bottomSheetSnapPoints, 315)
        XCTAssertEqual(PamConstants.onBottomSheetDismiss, 324)
        XCTAssertEqual(NodeKind.media.rawValue, 28)
        XCTAssertEqual(NodeKind.drawingCanvas.rawValue, 29)
        XCTAssertEqual(NodeKind.canvas.rawValue, 31)
        XCTAssertEqual(PamConstants.drawingUndoRequest, 395)
        XCTAssertEqual(PamConstants.flexWrap, 396)
        XCTAssertEqual(PamConstants.bottomPercent, 400)
        XCTAssertEqual(PamConstants.shadowColor, 405)
        XCTAssertEqual(PamConstants.onMediaError, 346)
        XCTAssertEqual(PamConstants.onMenuAction, 354)
        XCTAssertEqual(PamConstants.onNavigationGesturePop, 358)
        XCTAssertEqual(PamConstants.onAnimationComplete, 365)
        XCTAssertEqual(PamConstants.webViewAllowedHosts, 366)
        XCTAssertEqual(PamConstants.mediaCacheChecksum, 384)
        XCTAssertEqual(PamConstants.canvasCommands, 440)
        XCTAssertEqual(PamConstants.workletIterations, 444)
        XCTAssertEqual(PamConstants.navigationBarHidden, 445)
        XCTAssertEqual(PamConstants.borderStyle, 446)
        XCTAssertEqual(PamConstants.scrollTargetAlignment, 447)
        XCTAssertEqual(PamConstants.pressScale, 448)
        XCTAssertEqual(PamConstants.hitSlop, 96)
        XCTAssertEqual(PamConstants.hitSlopLeft, 233)
        XCTAssertEqual(PamConstants.hitSlopTop, 234)
        XCTAssertEqual(PamConstants.hitSlopRight, 235)
        XCTAssertEqual(PamConstants.hitSlopBottom, 236)
        XCTAssertEqual(PamConstants.sharedTransitionConfig, 449)
        XCTAssertEqual(PamConstants.accessibilityActions, 450)
        XCTAssertEqual(PamConstants.onAccessibilityAction, 451)
        XCTAssertEqual(PamConstants.nativeBackgroundColorResource, 452)
        XCTAssertEqual(PamConstants.nativeTextColorResource, 453)
        XCTAssertEqual(PamConstants.nativeBorderColorResource, 454)
        XCTAssertEqual(PamConstants.nativeStateStyles, 455)
        XCTAssertEqual(PamConstants.inputFormat, 456)
        XCTAssertEqual(PamConstants.inputFormatLocale, 464)
        XCTAssertEqual(PamConstants.elevation, 56)
        XCTAssertEqual(
            [
                NativeOperation.httpGet,
                .storageGet,
                .storageSet,
                .alert,
                .toast,
                .share,
                .openUrl,
                .canOpenUrl,
                .vibrate,
                .deviceInfo,
                .keyboardDismiss,
                .permissionCheck,
                .permissionRequest,
                .closeApp,
                .haptic,
                .clipboardSetText,
                .clipboardGetText,
                .clipboardHasText,
                .sensorRead,
            ].map(\.rawValue),
            Array(1...19)
        )
    }

    func testExtensionPropertyDecodesFromTheOrdinaryU16Field() throws {
        // Update(id 7, key 1001, set, bool true): the engine encoder's bytes.
        let mutations = try BatchDecoder.decode(Data(hex: "504e4231010001000000030700000000000000e903010401"))
        guard case let .update(id, key, _) = mutations.first else {
            return XCTFail("Expected an Update mutation")
        }
        XCTAssertEqual(id, 7)
        XCTAssertEqual(key, PamConstants.listFollowEndOnResize)
        XCTAssertEqual(PAM_CORE_PROPERTY_LIMIT, 543)
        XCTAssertEqual(PAM_CORE_EVENT_LIMIT, 80)
        XCTAssertEqual(PAM_EXTENSION_BASE, 1001)
    }

    func testRustGoldenSetRootBatchDecodesOnSwift() throws {
        let bytes = Data(hex: "504e4231010001000000060100000000000000")
        let mutations = try BatchDecoder.decode(bytes)
        guard case let .setRoot(root) = mutations.first else {
            return XCTFail("Expected a SetRoot mutation")
        }
        XCTAssertEqual(mutations.count, 1)
        XCTAssertEqual(root, 1)
    }

    func testRustGoldenLayoutWithNegativeOriginDecodesOnSwift() throws {
        // `position: absolute; top: -200px; left: -34px` child of the root.
        let bytes = Data(hex: "504e4231010001000000050200000000000000000008c2000048c30000c34300004843")
        let mutations = try BatchDecoder.decode(bytes)
        guard mutations.count == 1, case let .layout(id, frame) = mutations[0] else {
            return XCTFail("Expected one Layout mutation")
        }
        XCTAssertEqual(id, 2)
        XCTAssertEqual(frame.x, -34)
        XCTAssertEqual(frame.y, -200)
        XCTAssertEqual(frame.width, 390)
        XCTAssertEqual(frame.height, 200)
    }

    func testLayoutOriginsAcceptAnyFiniteValueAndSizesMustBeNonNegative() throws {
        let accepted = try BatchDecoder.decode(layoutBatch(x: -0.5, y: -1e6, width: 0, height: 0))
        guard case let .layout(_, frame)? = accepted.first else {
            return XCTFail("Expected a Layout mutation")
        }
        XCTAssertEqual(frame.x, -0.5)
        XCTAssertEqual(frame.y, -1e6)
        for (x, y, width, height) in [
            (Float.nan, 0, 1, 1),
            (0, -Float.infinity, 1, 1),
            (0, 0, -1, 1),
            (0, 0, 1, -0.01),
            (0, 0, Float.infinity, 1),
            (0, 0, 1, Float.nan),
        ] as [(Float, Float, Float, Float)] {
            XCTAssertThrowsError(
                try BatchDecoder.decode(layoutBatch(x: x, y: y, width: width, height: height))
            )
        }
    }

    func testDecoderEnforcesSharedPropertyAndNodeLimits() throws {
        let acceptedText = try BatchDecoder.decode(textBatch(length: 1024 * 1024))
        guard case let .create(textNode)? = acceptedText.first,
              case let .text(text)? = textNode.properties[PamConstants.text]
        else {
            return XCTFail("Expected a text property")
        }
        XCTAssertEqual(text.utf8.count, 1024 * 1024)
        XCTAssertThrowsError(try BatchDecoder.decode(textBatch(length: 1024 * 1024 + 1)))

        let acceptedProperties = try BatchDecoder.decode(propertyBatch(count: 128))
        guard case let .create(propertyNode)? = acceptedProperties.first else {
            return XCTFail("Expected a created node")
        }
        XCTAssertEqual(propertyNode.properties.count, 128)
        XCTAssertThrowsError(try BatchDecoder.decode(propertyBatch(count: 129)))
    }

    func testDecoderRejectsMalformedUTF8AcrossTextContainers() {
        let invalid = Data([0xc3, 0x28])
        XCTAssertThrowsError(try BatchDecoder.decode(textBatch(payload: invalid)))

        var list = Data()
        list.appendLittleEndian(UInt32(1))
        list.appendLittleEndian(UInt32(invalid.count))
        list.append(invalid)
        XCTAssertThrowsError(try PackedStringList.decode(list))

        var sections = Data()
        sections.appendLittleEndian(UInt32(1))
        sections.appendLittleEndian(UInt32(invalid.count))
        sections.append(invalid)
        sections.appendLittleEndian(UInt32(0))
        XCTAssertThrowsError(try PackedSectionList.decode(sections))

        var wire = Data()
        wire.appendLittleEndian(UInt16(1))
        wire.appendLittleEndian(UInt16(1))
        wire.append(0x61)
        wire.append(1)
        wire.appendLittleEndian(UInt32(invalid.count))
        wire.append(invalid)
        XCTAssertThrowsError(try WireMap.decode(wire))
        XCTAssertThrowsError(try WireMap.encode(["1invalid": .text("value")]))

        var invalidBoolean = Data()
        invalidBoolean.appendLittleEndian(UInt16(1))
        invalidBoolean.appendLittleEndian(UInt16(4))
        invalidBoolean.append(contentsOf: "flag".utf8)
        invalidBoolean.append(4)
        invalidBoolean.append(2)
        XCTAssertThrowsError(try WireMap.decode(invalidBoolean))

        var duplicate = Data()
        duplicate.appendLittleEndian(UInt16(2))
        for flag in [UInt8(0), UInt8(1)] {
            duplicate.appendLittleEndian(UInt16(3))
            duplicate.append(contentsOf: "key".utf8)
            duplicate.append(4)
            duplicate.append(flag)
        }
        XCTAssertThrowsError(try WireMap.decode(duplicate))
    }

    func testWireProtocolsRejectNonFiniteDecimals() {
        XCTAssertThrowsError(try BatchDecoder.decode(decimalBatch(value: .nan)))
        XCTAssertThrowsError(try WireMap.encode(["value": .decimal(.infinity)]))

        var wire = Data()
        wire.appendLittleEndian(UInt16(1))
        wire.appendLittleEndian(UInt16(5))
        wire.append(contentsOf: "value".utf8)
        wire.append(3)
        wire.appendLittleEndian((-Double.infinity).bitPattern)
        XCTAssertThrowsError(try WireMap.decode(wire))
    }

    func testWireMapEncodingIsCanonicalAcrossInsertionOrders() throws {
        let expected = Data(hex:
            "04000500616c706861010300000050616d0700656e61626c65640401" +
            "0500726174696f03000000000000f83f04007a657461022a00000000000000"
        )
        let first = try WireMap.encode([
            "zeta": .integer(42),
            "ratio": .decimal(1.5),
            "enabled": .flag(true),
            "alpha": .text("Pam"),
        ])
        let second = try WireMap.encode([
            "alpha": .text("Pam"),
            "enabled": .flag(true),
            "ratio": .decimal(1.5),
            "zeta": .integer(42),
        ])
        XCTAssertEqual(expected, first)
        XCTAssertEqual(first, second)
    }

    func testWireMapsEnforceTheExactTotalPayloadBoundary() throws {
        let boundary = String(repeating: "x", count: 1024 * 1024 - 10)
        XCTAssertEqual(
            try WireMap.encode(["a": .text(boundary)]).count,
            1024 * 1024
        )
        XCTAssertThrowsError(try WireMap.encode(["a": .text(boundary + "x")]))

        var oversized = Data()
        oversized.appendLittleEndian(UInt16(1))
        oversized.appendLittleEndian(UInt16(1))
        oversized.append(0x61)
        oversized.append(1)
        oversized.appendLittleEndian(UInt32(boundary.utf8.count + 1))
        oversized.append(contentsOf: boundary.utf8)
        oversized.append(0x78)
        XCTAssertEqual(oversized.count, 1024 * 1024 + 1)
        XCTAssertThrowsError(try WireMap.decode(oversized))
    }

    func testPackedCollectionsRejectExcessiveCardinalityBeforeAllocation() {
        var list = Data()
        list.appendLittleEndian(UInt32(100_001))
        XCTAssertThrowsError(try PackedStringList.decode(list))

        var sections = Data()
        sections.appendLittleEndian(UInt32(10_001))
        XCTAssertThrowsError(try PackedSectionList.decode(sections))

        var aggregate = Data()
        aggregate.appendLittleEndian(UInt32(1))
        aggregate.appendLittleEndian(UInt32(0))
        aggregate.appendLittleEndian(UInt32(100_000))
        XCTAssertThrowsError(try PackedSectionList.decode(aggregate))
    }

    func testDirectiveGeometryPayloadRoundTrips() throws {
        let encoded = try WireMap.encode([
            "x": .decimal(12.5),
            "y": .decimal(18.25),
            "width": .decimal(120),
            "height": .decimal(48),
            "intersecting": .flag(true),
        ])
        let decoded = try WireMap.decode(encoded)
        XCTAssertEqual(decoded["x"]?.decimal, 12.5)
        XCTAssertEqual(decoded["y"]?.decimal, 18.25)
        XCTAssertEqual(decoded["width"]?.decimal, 120)
        XCTAssertEqual(decoded["height"]?.decimal, 48)
        XCTAssertEqual(decoded["intersecting"]?.flag, true)
    }

    func testBinaryReaderScalarsPreserveLittleEndianAndSliceOffsets() throws {
        var payload = Data([0xff])
        payload.appendLittleEndian(UInt16(0x1234))
        payload.appendLittleEndian(UInt32(0x89abcdef))
        payload.appendLittleEndian(UInt64(bitPattern: -7))
        payload.appendLittleEndian(Float(12.5).bitPattern)
        payload.appendLittleEndian(Double(3.25).bitPattern)

        try BinaryReader.withSource(payload.dropFirst()) { reader in
            XCTAssertEqual(try reader.u16(), 0x1234)
            XCTAssertEqual(try reader.u32(), 0x89abcdef)
            XCTAssertEqual(try reader.i64(), -7)
            XCTAssertEqual(try reader.f32(), 12.5)
            XCTAssertEqual(try reader.d64(), 3.25)
            XCTAssertNoThrow(try reader.finish())
            XCTAssertThrowsError(try reader.u8())
        }

        try BinaryReader.withSource(Data([0x01, 0x02, 0x03])) { truncated in
            XCTAssertThrowsError(try truncated.u32())
            XCTAssertEqual(try truncated.u16(), 0x0201)
        }
    }
}

private func textBatch(length: Int) -> Data {
    textBatch(payload: Data(repeating: 0x61, count: length))
}

private func textBatch(payload: Data) -> Data {
    var data = batch(propertyCount: 1, payloadBytes: payload.count)
    data.appendLittleEndian(UInt16(PamConstants.text))
    data.append(1)
    data.appendLittleEndian(UInt32(payload.count))
    data.append(payload)
    return data
}

private func propertyBatch(count: Int) -> Data {
    var data = batch(propertyCount: count, payloadBytes: count * 4)
    for key in 1...count {
        data.appendLittleEndian(UInt16(key))
        data.append(4)
        data.append(1)
    }
    return data
}

private func decimalBatch(value: Double) -> Data {
    var data = batch(propertyCount: 1, payloadBytes: 11)
    data.appendLittleEndian(UInt16(PamConstants.width))
    data.append(3)
    data.appendLittleEndian(value.bitPattern)
    return data
}

private func batch(propertyCount: Int, payloadBytes: Int) -> Data {
    var data = Data(capacity: 32 + payloadBytes)
    data.append(contentsOf: "PNB1".utf8)
    data.appendLittleEndian(UInt16(1))
    data.appendLittleEndian(UInt32(1))
    data.append(1)
    data.appendLittleEndian(UInt64(1))
    data.appendLittleEndian(UInt64(0))
    data.appendLittleEndian(UInt32(0))
    data.append(UInt8(NodeKind.screen.rawValue))
    data.appendLittleEndian(UInt16(propertyCount))
    return data
}

private func layoutBatch(x: Float, y: Float, width: Float, height: Float) -> Data {
    var data = Data("PNB1".utf8)
    data.appendLittleEndian(UInt16(1))
    data.appendLittleEndian(UInt32(1))
    data.append(UInt8(5))
    data.appendLittleEndian(UInt64(2))
    for value in [x, y, width, height] {
        data.appendLittleEndian(value.bitPattern)
    }
    return data
}

private extension Data {
    mutating func appendLittleEndian<T: FixedWidthInteger>(_ value: T) {
        var littleEndian = value.littleEndian
        Swift.withUnsafeBytes(of: &littleEndian) { append(contentsOf: $0) }
    }

    init(hex: String) {
        self.init(
            stride(from: 0, to: hex.count, by: 2).compactMap { offset in
                let start = hex.index(hex.startIndex, offsetBy: offset)
                let end = hex.index(start, offsetBy: 2)
                return UInt8(hex[start..<end], radix: 16)
            }
        )
    }
}

private extension WireValue {
    var decimal: Double? {
        if case let .decimal(value) = self { return value }
        return nil
    }

    var flag: Bool? {
        if case let .flag(value) = self { return value }
        return nil
    }
}
