import AVFoundation
import Foundation
#if PAM_PERMISSION_PHOTOS
import Photos
#endif
import UIKit

/// The core's photo-library access: the Photos permission, `phasset://`
/// sources in Image and Video, and `Files::importUri`.
///
/// It builds only under `PAM_PERMISSION_PHOTOS`, which `pam mobile
/// ios:prepare` sets when the app declares NSPhotoLibraryUsageDescription or a
/// plugin links Photos. Otherwise the binary references no Photos API (App
/// Store review rejects one without the usage description, ITMS-90683) and
/// every call answers "unavailable" (board #738).
enum PamPhotoLibrary {
    typealias RequestID = Int32

    enum Access {
        case notDetermined, authorized, limited, denied, unavailable
    }

    static let unavailableMessage =
        "Photo library access is not built into this app: declare NSPhotoLibraryUsageDescription in ios.usageDescriptions"

    #if PAM_PERMISSION_PHOTOS
    static let isBuilt = true

    /// `PHInvalidImageRequestID`: no request in flight.
    static let noRequest: RequestID = PHInvalidImageRequestID

    static func access() -> Access {
        access(PHPhotoLibrary.authorizationStatus(for: .readWrite))
    }

    /// Shows the read-write prompt once; `done` runs on an arbitrary queue.
    static func requestAccess(_ done: @escaping (Access) -> Void) {
        PHPhotoLibrary.requestAuthorization(for: .readWrite) { done(access($0)) }
    }

    private static func access(_ status: PHAuthorizationStatus) -> Access {
        switch status {
        case .authorized: .authorized
        case .limited: .limited
        case .denied, .restricted: .denied
        case .notDetermined: .notDetermined
        @unknown default: .notDetermined
        }
    }

    /// The picture of an image asset, or a video asset's poster frame, in
    /// pixels. `nil` without a request when `source` is not such an asset.
    /// `done` runs once on the main queue with the final image, or `nil` and
    /// the reason.
    static func requestImage(
        _ source: String,
        targetPixels: CGSize,
        fill: Bool,
        _ done: @escaping (UIImage?, String?) -> Void
    ) -> RequestID? {
        guard let asset = PamPhotoAssetURI.asset(source),
              asset.mediaType == .image || asset.mediaType == .video else { return nil }
        let options = PHImageRequestOptions()
        options.isNetworkAccessAllowed = true
        options.deliveryMode = .highQualityFormat
        return PHImageManager.default().requestImage(
            for: asset,
            targetSize: targetPixels,
            contentMode: fill ? .aspectFill : .aspectFit,
            options: options
        ) { image, info in
            if info?[PHImageResultIsDegradedKey] as? Bool == true { return }
            let reason = (info?[PHImageErrorKey] as? Error)?.localizedDescription
            DispatchQueue.main.async { done(image, reason) }
        }
    }

    /// The playable asset of a video asset. `nil` without a request when
    /// `source` is not one. `done` runs once on the main queue.
    static func requestVideo(
        _ source: String,
        _ done: @escaping (AVAsset?, String?) -> Void
    ) -> RequestID? {
        guard let asset = PamPhotoAssetURI.asset(source), asset.mediaType == .video else { return nil }
        let options = PHVideoRequestOptions()
        options.isNetworkAccessAllowed = true
        return PHImageManager.default().requestAVAsset(forVideo: asset, options: options) { video, _, info in
            let reason = (info?[PHImageErrorKey] as? Error)?.localizedDescription
            DispatchQueue.main.async { done(video, reason) }
        }
    }

    static func cancel(_ request: RequestID) {
        if request != noRequest {
            PHImageManager.default().cancelImageRequest(request)
        }
    }
    #else
    static let isBuilt = false

    static let noRequest: RequestID = 0

    static func access() -> Access { .unavailable }

    static func requestAccess(_ done: @escaping (Access) -> Void) { done(.unavailable) }

    static func requestImage(
        _ source: String,
        targetPixels: CGSize,
        fill: Bool,
        _ done: @escaping (UIImage?, String?) -> Void
    ) -> RequestID? { nil }

    static func requestVideo(
        _ source: String,
        _ done: @escaping (AVAsset?, String?) -> Void
    ) -> RequestID? { nil }

    static func cancel(_ request: RequestID) {}
    #endif
}
