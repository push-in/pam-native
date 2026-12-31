import Foundation
#if PAM_PERMISSION_PHOTOS
import Photos
#endif
import UIKit
import UniformTypeIdentifiers

public enum PamPhotoAssetURI {
    public static func make(_ identifier: String) -> String {
        let token = Data(identifier.utf8).base64EncodedString()
            .replacingOccurrences(of: "+", with: "-")
            .replacingOccurrences(of: "/", with: "_")
            .replacingOccurrences(of: "=", with: "")
        return "phasset://asset/\(token)"
    }

    public static func identifier(_ source: String) -> String? {
        guard let url = URL(string: source), url.scheme == "phasset",
              url.host == "asset", url.pathComponents.count == 2 else { return nil }
        let token = url.lastPathComponent
            .replacingOccurrences(of: "-", with: "+")
            .replacingOccurrences(of: "_", with: "/")
        let padded = token + String(repeating: "=", count: (4 - token.count % 4) % 4)
        guard let data = Data(base64Encoded: padded),
              let identifier = String(data: data, encoding: .utf8),
              !identifier.isEmpty else { return nil }
        return identifier
    }

    #if PAM_PERMISSION_PHOTOS
    // The asset API builds with the core's photo-library support only (board
    // #738): an app gets it from NSPhotoLibraryUsageDescription, or from a
    // plugin that links Photos.
    public static func asset(_ source: String) -> PHAsset? {
        guard let identifier = identifier(source) else { return nil }
        return PHAsset.fetchAssets(withLocalIdentifiers: [identifier], options: nil).firstObject
    }

    /// The file that holds what Photos shows for the asset, or the original
    /// when Photos has no file with its edit (see `needsRendering(_:)`).
    public static func primaryResource(for asset: PHAsset) -> PHAssetResource? {
        let resources = PHAssetResource.assetResources(for: asset)
        guard let index = primaryIndex(resources.map(\.type), video: asset.mediaType == .video) else { return nil }
        return resources[index]
    }

    /// An edited asset keeps its original next to the rendered edit, and Photos
    /// lists the original first: the edit wins, so what the user covered or
    /// cropped out stays on the device.
    static func primaryIndex(_ types: [PHAssetResourceType], video: Bool) -> Int? {
        let preferred: [PHAssetResourceType] = video
            ? [.fullSizeVideo, .video]
            : [.fullSizePhoto, .photo, .alternatePhoto]
        for type in preferred {
            if let index = types.firstIndex(of: type) { return index }
        }
        return nil
    }

    /// The asset has an edit without a file of its own (slow motion, an edit
    /// iCloud has not brought yet): only Photos can render it.
    static func needsRendering(_ asset: PHAsset) -> Bool {
        needsRendering(
            PHAssetResource.assetResources(for: asset).map(\.type) + (asset.hasAdjustments ? [.adjustmentData] : []),
            video: asset.mediaType == .video
        )
    }

    static func needsRendering(_ types: [PHAssetResourceType], video: Bool) -> Bool {
        types.contains(.adjustmentData) && !types.contains(video ? .fullSizeVideo : .fullSizePhoto)
    }
    #endif
}
