import Photos
import XCTest
@testable import PamNative

final class PhotoAssetResourceTests: XCTestCase {
    func testAnEditedPhotoIsImportedWithItsEdit() {
        XCTAssertEqual(PamPhotoAssetURI.primaryIndex([.photo, .adjustmentData, .fullSizePhoto], video: false), 2)
        XCTAssertEqual(PamPhotoAssetURI.primaryIndex([.fullSizePhoto, .photo], video: false), 0)
        // An edited Live Photo also lists its paired clips.
        XCTAssertEqual(
            PamPhotoAssetURI.primaryIndex([.photo, .pairedVideo, .fullSizePairedVideo, .fullSizePhoto], video: false), 3
        )
    }

    func testAnEditedVideoIsImportedWithItsEdit() {
        XCTAssertEqual(PamPhotoAssetURI.primaryIndex([.video, .adjustmentData, .fullSizeVideo], video: true), 2)
    }

    func testAnUneditedAssetKeepsItsOriginal() {
        XCTAssertEqual(PamPhotoAssetURI.primaryIndex([.photo], video: false), 0)
        XCTAssertEqual(PamPhotoAssetURI.primaryIndex([.pairedVideo, .photo], video: false), 1)
        XCTAssertEqual(PamPhotoAssetURI.primaryIndex([.video], video: true), 0)
        XCTAssertEqual(PamPhotoAssetURI.primaryIndex([.alternatePhoto], video: false), 0)
        XCTAssertNil(PamPhotoAssetURI.primaryIndex([], video: false))
        XCTAssertNil(PamPhotoAssetURI.primaryIndex([.adjustmentData, .pairedVideo], video: false))
    }

    func testAnEditWithoutAFileOfItsOwnIsRenderedInsteadOfGivingTheOriginal() {
        XCTAssertTrue(PamPhotoAssetURI.needsRendering([.photo, .adjustmentData], video: false))
        XCTAssertTrue(PamPhotoAssetURI.needsRendering([.video, .adjustmentData], video: true))
        XCTAssertFalse(PamPhotoAssetURI.needsRendering([.photo, .adjustmentData, .fullSizePhoto], video: false))
        XCTAssertFalse(PamPhotoAssetURI.needsRendering([.video, .adjustmentData, .fullSizeVideo], video: true))
        XCTAssertFalse(PamPhotoAssetURI.needsRendering([.photo], video: false))
        XCTAssertFalse(PamPhotoAssetURI.needsRendering([.photo, .pairedVideo], video: false))
    }
}
