import AVFoundation
import Foundation
#if !os(tvOS)
import QuickLook
#endif
#if PAM_PERMISSION_PHOTOS
import Photos
#endif
#if !os(tvOS)
import PhotosUI
#endif
import UniformTypeIdentifiers
import UIKit

final class FilesModule: NSObject, NativeModule, ClosableNativeModule {
    private let queue = DispatchQueue(label: "dev.pam.native.files")
    private let root: URL
    private var pending: ModuleCompletion?
    private var pendingMultiple = false
    private var pendingLimit = 10
    private var pendingMaximumBytes = 64 * 1_024 * 1_024
    private var captureType = 1
    private var previewURL: URL?
    #if !os(tvOS)
    private weak var previewController: QLPreviewController?
    #endif
    private var nextDownloadId: Int64 = 1
    private var downloads: [Int64: (RemoteFileDownload, FileDownloadChannel)] = [:]

    override init() {
        let base = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
        root = base.appendingPathComponent("pam-files", isDirectory: true)
        super.init()
        try? FileManager.default.createDirectory(at: root, withIntermediateDirectories: true)
    }

    func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        do {
            switch method {
            case "read":
                queue.async { self.read(payload, completion) }
            case "sha256":
                queue.async { self.sha256(payload, completion) }
            case "write":
                queue.async { self.write(payload, completion) }
            case "copyAsset":
                queue.async { self.copyAsset(payload, completion) }
            case "download":
                queue.async { self.download(payload, completion) }
            case "downloadStart":
                queue.async { self.startObservedDownload(payload, completion) }
            case "downloadNext":
                queue.async { self.nextObservedDownload(payload, completion) }
            case "downloadCancel":
                queue.async { self.cancelObservedDownload(payload, completion) }
            case "open":
                openFile(payload, completion: completion)
            case "stat":
                queue.async { self.stat(payload, completion) }
            case "exists":
                queue.async { self.exists(payload, completion) }
            case "list":
                queue.async { self.list(payload, completion) }
            case "delete":
                queue.async { self.delete(payload, completion) }
            case "move":
                queue.async { self.transfer(payload, move: true, completion) }
            case "copy":
                queue.async { self.transfer(payload, move: false, completion) }
            case "makeDirectory":
                queue.async { self.makeDirectory(payload, completion) }
            case "isPackageInstalled":
                completion(.success, try WireMap.encode(["supported": .flag(false)]))
            case "share":
                shareFiles(payload, completion: completion)
            case "pick":
                let values = try WireMap.decode(payload)
                let type = values["type"]?.integerValue ?? 4
                let mimeType = values["mimeType"]?.textValue ?? ""
                let maximumBytes = values["maximumBytes"]?.integerValue ?? 64 * 1_024 * 1_024
                guard (1...8_589_934_592).contains(maximumBytes), maximumBytes <= Int64(Int.max) else {
                    throw FileModuleError("Picker import limit must be between 1 byte and 8 GiB")
                }
                let requestedType: UTType?
                if mimeType.isEmpty {
                    requestedType = nil
                } else {
                    guard let resolved = UTType(mimeType: mimeType) else {
                        throw FileModuleError("Picker MIME type is invalid")
                    }
                    requestedType = resolved
                }
                presentPicker(type: Int(type), multiple: false, limit: 1,
                              requestedType: requestedType, maximumBytes: Int(maximumBytes),
                              completion: completion)
            case "pickMany":
                let values = try WireMap.decode(payload)
                let type = values["type"]?.integerValue ?? 4
                let limit = min(50, max(1, Int(values["limit"]?.integerValue ?? 10)))
                let maximumBytes = Int(values["maximumBytes"]?.integerValue ?? 64 * 1_024 * 1_024)
                guard (1...8 * 1_024 * 1_024 * 1_024).contains(maximumBytes) else {
                    throw FileModuleError("Picker import limit must be between 1 byte and 8 GiB")
                }
                presentPicker(type: Int(type), multiple: true, limit: limit,
                              requestedType: nil, maximumBytes: maximumBytes,
                              completion: completion)
            case "importUri":
                importPhotoAsset(payload, completion: completion)
            case "capture":
                let values = try WireMap.decode(payload)
                presentCapture(type: Int(values["type"]?.integerValue ?? 1), completion: completion)
            default:
                throw FileModuleError("Unknown files method \(method)")
            }
        } catch {
            completion(.failure, Data(error.localizedDescription.utf8))
        }
    }

    private func sha256(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard case let .text(path)? = values["path"] else { throw FileModuleError("Hash source path is required") }
            let digest = try PrivateFileSha256.digest(root: root, path: path)
            completion(.success, try WireMap.encode(["sha256": .text(digest)]))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func stat(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let file = try requiredPath(payload)
            var isDirectory: ObjCBool = false
            guard FileManager.default.fileExists(atPath: file.path, isDirectory: &isDirectory),
                  !isDirectory.boolValue else {
                throw FileModuleError("File does not exist")
            }
            completion(.success, try WireMap.encode(reference(file)))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func exists(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let file = try requiredPath(payload)
            var isDirectory: ObjCBool = false
            let found = FileManager.default.fileExists(atPath: file.path, isDirectory: &isDirectory)
            completion(.success, try WireMap.encode([
                "exists": .flag(found && !isDirectory.boolValue),
                "directory": .flag(found && isDirectory.boolValue),
            ]))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func list(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            let relative = values["path"]?.textValue ?? ""
            let directory = relative.isEmpty ? root : try resolve(relative)
            let urls = try FileManager.default.contentsOfDirectory(
                at: directory,
                includingPropertiesForKeys: [.isRegularFileKey, .fileSizeKey],
                options: [.skipsHiddenFiles]
            )
            let items = try urls
                .filter { try $0.resourceValues(forKeys: [.isRegularFileKey]).isRegularFile == true }
                .sorted { $0.lastPathComponent.localizedCaseInsensitiveCompare($1.lastPathComponent) == .orderedAscending }
                .map { url -> [String: Any] in
                    let values = try url.resourceValues(forKeys: [.fileSizeKey])
                    return [
                        "path": relativePath(url),
                        "name": url.lastPathComponent,
                        "mimeType": mimeType(url),
                        "size": values.fileSize ?? 0,
                    ]
                }
            let data = try JSONSerialization.data(withJSONObject: items)
            completion(.success, try WireMap.encode([
                "items": .text(String(decoding: data, as: UTF8.self)),
            ]))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func delete(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let file = try requiredPath(payload)
            var isDirectory: ObjCBool = false
            // Idempotent: a file that is already gone counts as deleted.
            if FileManager.default.fileExists(atPath: file.path, isDirectory: &isDirectory) {
                guard !isDirectory.boolValue else { throw FileModuleError("Path is a directory") }
                try FileManager.default.removeItem(at: file)
            }
            completion(.success, Data())
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func transfer(_ payload: Data, move: Bool, _ completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard let from = values["from"]?.textValue, let to = values["to"]?.textValue else {
                throw FileModuleError("Source and destination are required")
            }
            var overwrite = false
            if case let .flag(value)? = values["overwrite"] { overwrite = value }
            let source = try resolve(from)
            let target = try resolve(to)
            let manager = FileManager.default
            var sourceIsDirectory: ObjCBool = false
            guard manager.fileExists(atPath: source.path, isDirectory: &sourceIsDirectory) else {
                throw FileModuleError("Source does not exist")
            }
            guard source.path != target.path else { throw FileModuleError("Source and destination are the same") }
            guard move || !sourceIsDirectory.boolValue else { throw FileModuleError("Only files can be copied") }
            guard !target.path.hasPrefix(source.path + "/") else {
                throw FileModuleError("Cannot move a directory inside itself")
            }
            try manager.createDirectory(at: target.deletingLastPathComponent(), withIntermediateDirectories: true)
            if manager.fileExists(atPath: target.path) {
                guard overwrite else { throw FileModuleError("Destination already exists") }
                guard !sourceIsDirectory.boolValue else {
                    throw FileModuleError("Only files can replace an existing destination")
                }
                let staged = target.deletingLastPathComponent()
                    .appendingPathComponent(".\(target.lastPathComponent).tmp-\(UUID().uuidString)")
                if move {
                    try manager.moveItem(at: source, to: staged)
                } else {
                    try manager.copyItem(at: source, to: staged)
                }
                _ = try manager.replaceItemAt(target, withItemAt: staged)
            } else if move {
                try manager.moveItem(at: source, to: target)
            } else {
                try manager.copyItem(at: source, to: target)
            }
            completion(.success, try WireMap.encode(reference(target)))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func makeDirectory(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let directory = try requiredPath(payload)
            var isDirectory: ObjCBool = false
            if FileManager.default.fileExists(atPath: directory.path, isDirectory: &isDirectory), !isDirectory.boolValue {
                throw FileModuleError("A file already exists at this path")
            }
            try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
            completion(.success, try WireMap.encode(["path": .text(relativePath(directory))]))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

#if !os(tvOS)
    private func shareFiles(_ payload: Data, completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard (values["packageName"]?.textValue ?? "").isEmpty else {
                throw FileModuleError("Targeted package sharing is only supported on Android")
            }
            guard let raw = values["paths"]?.textValue,
                  let paths = try JSONSerialization.jsonObject(with: Data(raw.utf8)) as? [String],
                  (1...50).contains(paths.count) else {
                throw FileModuleError("Share between 1 and 50 files")
            }
            let files = try paths.map { path -> URL in
                let file = try resolve(path)
                var isDirectory: ObjCBool = false
                guard FileManager.default.fileExists(atPath: file.path, isDirectory: &isDirectory),
                      !isDirectory.boolValue else { throw FileModuleError("File does not exist") }
                return file
            }
            DispatchQueue.main.async {
                guard let presenter = Self.presenter() else {
                    completion(.failure, Data("No window is available for sharing".utf8))
                    return
                }
                // Optional caption shared beside the files (e.g. a link).
                var items: [Any] = files
                if let text = values["text"]?.textValue, !text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
                    items.append(text)
                }
                let activity = UIActivityViewController(activityItems: items, applicationActivities: nil)
                if let popover = activity.popoverPresentationController {
                    popover.sourceView = presenter.view
                    popover.sourceRect = CGRect(x: presenter.view.bounds.midX, y: presenter.view.bounds.midY, width: 0, height: 0)
                    popover.permittedArrowDirections = []
                }
                presenter.present(activity, animated: true) { completion(.success, Data()) }
            }
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }
#else
    private func shareFiles(_ payload: Data, completion: @escaping ModuleCompletion) {
        completion(.failure, Data("Sharing files is not available on tvOS".utf8))
    }
#endif

    private func read(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let path = try requiredPath(payload)
            let data = try Data(contentsOf: path)
            guard data.count <= 1_048_576 else { throw FileModuleError("File exceeds bridge limit") }
            completion(.success, try WireMap.encode(["data": .text(data.base64EncodedString())]))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func write(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard case let .text(path)? = values["path"],
                  case let .text(encoded)? = values["data"],
                  let data = Data(base64Encoded: encoded),
                  data.count <= 1_048_576 else {
                throw FileModuleError("Invalid file payload")
            }
            let destination = try resolve(path)
            try FileManager.default.createDirectory(
                at: destination.deletingLastPathComponent(),
                withIntermediateDirectories: true
            )
            try data.write(to: destination, options: .atomic)
            completion(.success, Data())
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func copyAsset(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard case let .text(assetPath)? = values["assetPath"],
                  case let .text(path)? = values["path"],
                  let bundledPath = try normalizedPamAssetPath("asset://\(assetPath)") else {
                throw FileModuleError("Invalid bundled asset payload")
            }
            guard let source = pamAssetFileURL(bundledPath) else {
                throw FileModuleError("Bundled asset does not exist")
            }
            var isDirectory: ObjCBool = false
            guard FileManager.default.fileExists(atPath: source.path, isDirectory: &isDirectory),
                  !isDirectory.boolValue else {
                throw FileModuleError("Bundled asset does not exist")
            }
            let destination = try resolve(path)
            try FileManager.default.createDirectory(
                at: destination.deletingLastPathComponent(),
                withIntermediateDirectories: true
            )
            let temporary = destination.deletingLastPathComponent()
                .appendingPathComponent("\(destination.lastPathComponent).tmp-\(UUID().uuidString)")
            defer { try? FileManager.default.removeItem(at: temporary) }
            try FileManager.default.copyItem(at: source, to: temporary)
            if FileManager.default.fileExists(atPath: destination.path) {
                _ = try FileManager.default.replaceItemAt(destination, withItemAt: temporary)
            } else {
                try FileManager.default.moveItem(at: temporary, to: destination)
            }
            completion(.success, try WireMap.encode(reference(destination)))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func download(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard case let .text(rawURL)? = values["url"],
                  let url = URL(string: rawURL),
                  url.scheme?.lowercased() == "https",
                  url.host?.isEmpty == false,
                  url.user == nil,
                  url.password == nil,
                  case let .text(path)? = values["path"] else {
                throw FileModuleError("Download URL must be an absolute HTTPS URL without credentials")
            }
            let maximumBytes = values["maximumBytes"]?.integerValue ?? 64 * 1_024 * 1_024
            guard maximumBytes > 0, maximumBytes <= 256 * 1_024 * 1_024 else {
                throw FileModuleError("Invalid download size limit")
            }
            let headers = try downloadHeaders(values["headers"]?.textValue ?? "")
            let destination = try resolve(path)
            try FileManager.default.createDirectory(
                at: destination.deletingLastPathComponent(),
                withIntermediateDirectories: true
            )
            RemoteFileDownload.start(
                url: url,
                destination: destination,
                root: root,
                maximumBytes: maximumBytes,
                headers: headers,
                completion: completion
            )
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func startObservedDownload(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard case let .text(rawURL)? = values["url"],
                  let url = URL(string: rawURL),
                  url.scheme?.lowercased() == "https",
                  url.host?.isEmpty == false,
                  url.user == nil, url.password == nil,
                  case let .text(path)? = values["path"] else {
                throw FileModuleError("Download URL must be an absolute HTTPS URL without credentials")
            }
            let maximumBytes = values["maximumBytes"]?.integerValue ?? 64 * 1_024 * 1_024
            guard maximumBytes > 0, maximumBytes <= 256 * 1_024 * 1_024 else {
                throw FileModuleError("Invalid download size limit")
            }
            let destination = try resolve(path)
            let headers = try downloadHeaders(values["headers"]?.textValue ?? "")
            try FileManager.default.createDirectory(
                at: destination.deletingLastPathComponent(), withIntermediateDirectories: true
            )
            let id = nextDownloadId
            nextDownloadId += 1
            let channel = FileDownloadChannel { [weak self] in
                self?.queue.async { self?.downloads.removeValue(forKey: id) }
            }
            let task = RemoteFileDownload.start(
                url: url,
                destination: destination,
                root: root,
                maximumBytes: maximumBytes,
                headers: headers,
                progress: { bytes, total in
                    channel.offer((try? WireMap.encode([
                        "state": .integer(1),
                        "bytesWritten": .integer(bytes),
                        "totalBytes": .integer(total),
                    ])) ?? Data())
                },
                completion: { status, payload in
                    let result: Data
                    if status == .success,
                       let reference = try? WireMap.decode(payload) {
                        var values = reference
                        values["state"] = .integer(2)
                        result = (try? WireMap.encode(values)) ?? Data()
                    } else {
                        result = (try? WireMap.encode([
                            "state": .integer(3),
                            "message": .text(String(decoding: payload, as: UTF8.self)),
                        ])) ?? Data()
                    }
                    channel.offer(result, terminal: true)
                }
            )
            downloads[id] = (task, channel)
            completion(.success, try WireMap.encode(["subscription": .integer(id)]))
        } catch {
            completion(.failure, Data(error.localizedDescription.utf8))
        }
    }

    private func nextObservedDownload(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let id = try downloadSubscription(payload)
            guard let (_, channel) = downloads[id] else {
                throw FileModuleError("File download not found")
            }
            channel.next(completion)
        } catch {
            completion(.failure, Data(error.localizedDescription.utf8))
        }
    }

    private func cancelObservedDownload(_ payload: Data, _ completion: @escaping ModuleCompletion) {
        do {
            let id = try downloadSubscription(payload)
            if let active = downloads.removeValue(forKey: id) {
                active.1.close()
                active.0.cancel()
            }
            completion(.success, Data())
        } catch {
            completion(.failure, Data(error.localizedDescription.utf8))
        }
    }

    private func downloadSubscription(_ payload: Data) throws -> Int64 {
        let values = try WireMap.decode(payload)
        guard case let .integer(id)? = values["subscription"], id > 0 else {
            throw FileModuleError("File download subscription is required")
        }
        return id
    }

    private func downloadHeaders(_ raw: String) throws -> [String: String] {
        if raw.isEmpty { return [:] }
        guard let data = raw.data(using: .utf8),
              let values = try JSONSerialization.jsonObject(with: data) as? [String: String],
              values.count <= 32 else {
            throw FileModuleError("Download request headers are invalid or unsafe")
        }
        let blocked: Set<String> = ["connection", "content-length", "host", "transfer-encoding"]
        for (name, value) in values {
            guard name.count <= 64,
                  name.range(of: "^[!#$%&'*+.^_`|~0-9A-Za-z-]+$", options: .regularExpression) != nil,
                  value.utf8.count <= 8_192,
                  !value.contains("\r"), !value.contains("\n"),
                  !blocked.contains(name.lowercased()) else {
                throw FileModuleError("Download request headers are invalid or unsafe")
            }
        }
        return values
    }

#if !os(tvOS)
    private func openFile(_ payload: Data, completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard case let .text(path)? = values["path"] else {
                throw FileModuleError("File path is required")
            }
            let file = try resolve(path)
            var directory: ObjCBool = false
            guard FileManager.default.fileExists(atPath: file.path, isDirectory: &directory),
                  !directory.boolValue else {
                throw FileModuleError("File does not exist")
            }
            DispatchQueue.main.async {
                guard QLPreviewController.canPreview(file as NSURL) else {
                    completion(.failure, Data("No application can open this file type".utf8))
                    return
                }
                guard self.previewController == nil,
                      let presenter = Self.presenter() else {
                    completion(.failure, Data("Another file preview is active".utf8))
                    return
                }
                let controller = QLPreviewController()
                self.previewURL = file
                self.previewController = controller
                controller.dataSource = self
                controller.delegate = self
                presenter.present(controller, animated: true) {
                    completion(.success, Data())
                }
            }
        } catch {
            completion(.failure, Data(error.localizedDescription.utf8))
        }
    }

    func numberOfPreviewItems(in controller: QLPreviewController) -> Int {
        previewURL == nil ? 0 : 1
    }

    func previewController(
        _ controller: QLPreviewController, previewItemAt index: Int
    ) -> QLPreviewItem {
        (previewURL ?? URL(fileURLWithPath: "/dev/null")) as NSURL
    }

    func previewControllerDidDismiss(_ controller: QLPreviewController) {
        previewURL = nil
        previewController = nil
    }

    private func presentPicker(
        type: Int,
        multiple: Bool,
        limit: Int,
        requestedType: UTType?,
        maximumBytes: Int,
        completion: @escaping ModuleCompletion
    ) {
        DispatchQueue.main.async {
            guard self.pending == nil, let presenter = Self.presenter() else {
                completion(.failure, Data("Another picker is active".utf8))
                return
            }
            let types: [UTType]
            if let requestedType {
                types = [requestedType]
            } else {
                types = switch type {
                case 1: [.image]
                case 2: [.movie]
                case 3: [.audio]
                case 5: [.image, .movie]
                default: [.item]
                }
            }
            self.pending = completion
            self.pendingMultiple = multiple
            self.pendingLimit = limit
            self.pendingMaximumBytes = maximumBytes
            // Photos and videos come from the system photo picker (PHPicker),
            // like the Android Photo Picker; other types keep the documents UI.
            if requestedType == nil, let filter = Self.photoPickerFilter(type) {
                var configuration = PHPickerConfiguration()
                configuration.filter = filter
                configuration.selectionLimit = multiple ? max(1, limit) : 1
                configuration.preferredAssetRepresentationMode = .current
                let photoPicker = PHPickerViewController(configuration: configuration)
                photoPicker.delegate = self
                presenter.present(photoPicker, animated: true)
                return
            }
            // asCopy: the picker hands over copies in the app's temporary Inbox, never
            // a reference into another app's or the system's storage.
            let picker = UIDocumentPickerViewController(forOpeningContentTypes: types, asCopy: true)
            picker.delegate = self
            picker.allowsMultipleSelection = multiple
            presenter.present(picker, animated: true)
        }
    }

    private func presentCapture(type: Int, completion: @escaping ModuleCompletion) {
        // UIImagePickerController ends the app when the camera opens without
        // NSCameraUsageDescription; an app without it gets an error instead.
        #if PAM_PERMISSION_CAMERA
        DispatchQueue.main.async {
            guard self.pending == nil,
                  UIImagePickerController.isSourceTypeAvailable(.camera),
                  let presenter = Self.presenter() else {
                completion(.failure, Data("Camera is unavailable".utf8))
                return
            }
            self.pending = completion
            self.captureType = type
            self.pendingMaximumBytes = 64 * 1_024 * 1_024
            let picker = UIImagePickerController()
            picker.delegate = self
            picker.sourceType = .camera
            picker.mediaTypes = [type == 2 ? UTType.movie.identifier : UTType.image.identifier]
            presenter.present(picker, animated: true)
        }
        #else
        completion(.failure, Data(
            "Camera capture is not built into this app: declare NSCameraUsageDescription in ios.usageDescriptions".utf8
        ))
        #endif
    }

    func documentPicker(
        _ controller: UIDocumentPickerViewController,
        didPickDocumentsAt urls: [URL]
    ) {
        guard !urls.isEmpty else { return finishFailure("No document was selected") }
        let multiple = pendingMultiple
        let maximumBytes = pendingMaximumBytes
        let selected = Array(urls.prefix(pendingLimit))
        queue.async {
            // The picker's copies (asCopy) are only needed until they are imported.
            defer { urls.forEach { try? FileManager.default.removeItem(at: $0) } }
            if multiple {
                self.importFiles(selected, maximumBytes: maximumBytes, completion: self.takePending())
            } else if let source = selected.first {
                self.importFile(source, maximumBytes: maximumBytes, completion: self.takePending())
            }
        }
    }

    private static func photoPickerFilter(_ type: Int) -> PHPickerFilter? {
        switch type {
        case 1: .images
        case 2: .videos
        case 5: .any(of: [.images, .videos])
        default: nil
        }
    }

    func picker(_ picker: PHPickerViewController, didFinishPicking results: [PHPickerResult]) {
        picker.dismiss(animated: true)
        guard !results.isEmpty else {
            return documentPickerCancelled()
        }
        let multiple = pendingMultiple
        let maximumBytes = pendingMaximumBytes
        let selected = Array(results.prefix(multiple ? min(results.count, max(1, pendingLimit)) : 1))
        let completion = takePending()
        let staging = FileManager.default.temporaryDirectory
            .appendingPathComponent("pam-photo-picker-\(UUID().uuidString)", isDirectory: true)
        try? FileManager.default.createDirectory(at: staging, withIntermediateDirectories: true)
        var staged = [URL?](repeating: nil, count: selected.count)
        let stagedLock = NSLock()
        let group = DispatchGroup()
        for (index, result) in selected.enumerated() {
            let provider = result.itemProvider
            let identifier = provider.hasItemConformingToTypeIdentifier(UTType.movie.identifier)
                ? UTType.movie.identifier : UTType.image.identifier
            group.enter()
            // The provided file only lives inside this callback: copy it first.
            provider.loadFileRepresentation(forTypeIdentifier: identifier) { url, _ in
                defer { group.leave() }
                guard let url else { return }
                let name = provider.suggestedName.map { "\($0).\(url.pathExtension)" } ?? url.lastPathComponent
                let destination = staging.appendingPathComponent("\(index)-\(name)")
                if (try? FileManager.default.copyItem(at: url, to: destination)) != nil {
                    stagedLock.lock()
                    staged[index] = destination
                    stagedLock.unlock()
                }
            }
        }
        group.notify(queue: queue) {
            stagedLock.lock()
            let urls = staged.compactMap { $0 }
            stagedLock.unlock()
            defer { try? FileManager.default.removeItem(at: staging) }
            guard !urls.isEmpty else {
                completion?(.failure, Data("The selected media could not be read".utf8))
                return
            }
            if multiple {
                self.importFiles(urls, maximumBytes: maximumBytes, completion: completion)
            } else if let source = urls.first {
                self.importFile(source, maximumBytes: maximumBytes, completion: completion)
            }
        }
    }

    private func documentPickerCancelled() {
        let multiple = pendingMultiple
        let completion = takePending()
        if multiple {
            let emptyItems = try? WireMap.encode(["items": .text("[]")])
            completion?(.success, emptyItems ?? Data())
        } else {
            completion?(.success, Data())
        }
    }

    func documentPickerWasCancelled(_ controller: UIDocumentPickerViewController) {
        documentPickerCancelled()
    }

    func imagePickerController(
        _ picker: UIImagePickerController,
        didFinishPickingMediaWithInfo info: [UIImagePickerController.InfoKey: Any]
    ) {
        picker.dismiss(animated: true)
        let maximumBytes = pendingMaximumBytes
        let completion = takePending()
        queue.async {
            if self.captureType == 2, let url = info[.mediaURL] as? URL {
                self.importFile(url, maximumBytes: maximumBytes, completion: completion)
            } else if let image = info[.originalImage] as? UIImage,
                      let data = image.jpegData(compressionQuality: 0.92) {
                self.store(data, name: "capture.jpg", mime: "image/jpeg", completion: completion)
            } else {
                completion?(.failure, Data("Camera returned no media".utf8))
            }
        }
    }

    func imagePickerControllerDidCancel(_ picker: UIImagePickerController) {
        picker.dismiss(animated: true)
        takePending()?(.success, Data())
    }
#else
    private func openFile(_ payload: Data, completion: @escaping ModuleCompletion) {
        completion(.failure, Data("Opening files is not available on tvOS".utf8))
    }

    private func presentPicker(
        type: Int,
        multiple: Bool,
        limit: Int,
        requestedType: UTType?,
        maximumBytes: Int,
        completion: @escaping ModuleCompletion
    ) {
        completion(.failure, Data("File and photo pickers are not available on tvOS".utf8))
    }

    private func presentCapture(type: Int, completion: @escaping ModuleCompletion) {
        completion(.failure, Data("The camera is not available on tvOS".utf8))
    }
#endif

    private func importFile(_ source: URL, maximumBytes: Int, completion: ModuleCompletion?) {
        guard let completion else { return }
        do {
            let item = try importFileReference(source, maximumBytes: maximumBytes)
            do {
                completion(.success, try WireMap.encode([
                    "path": .text(item.reference["path"] as? String ?? ""),
                    "name": .text(item.reference["name"] as? String ?? ""),
                    "mimeType": .text(item.reference["mimeType"] as? String ?? "application/octet-stream"),
                    "size": .integer(Int64(item.size)),
                ]))
            } catch {
                try? FileManager.default.removeItem(at: item.url)
                throw error
            }
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    #if PAM_PERMISSION_PHOTOS
    private func importPhotoAsset(_ payload: Data, completion: @escaping ModuleCompletion) {
        do {
            let values = try WireMap.decode(payload)
            guard [.authorized, .limited].contains(PamPhotoLibrary.access()) else {
                throw FileModuleError("Photos permission is not granted")
            }
            guard case let .text(source)? = values["uri"],
                  let asset = PamPhotoAssetURI.asset(source),
                  let resource = PamPhotoAssetURI.primaryResource(for: asset) else {
                throw FileModuleError("Photo asset URI is invalid or unavailable")
            }
            let safeName = resource.originalFilename.replacingOccurrences(
                of: "[^A-Za-z0-9_.-]", with: "_", options: .regularExpression
            ).prefix(120)
            let name = safeName.isEmpty ? "photo-asset" : String(safeName)
            let relative = "imports/\(UUID().uuidString)-\(name)"
            let destination = try resolve(relative)
            try FileManager.default.createDirectory(
                at: destination.deletingLastPathComponent(), withIntermediateDirectories: true
            )
            if PamPhotoAssetURI.needsRendering(asset) {
                importRenderedAsset(asset, name: resource.originalFilename, completion: completion)
                return
            }
            let export = try BoundedPhotoAssetExport(destination: destination)
            let options = PHAssetResourceRequestOptions()
            options.isNetworkAccessAllowed = true
            let manager = PHAssetResourceManager.default()
            let requestID = manager.requestData(
                for: resource,
                options: options,
                dataReceivedHandler: { chunk in export.append(chunk) },
                completionHandler: { error in
                    self.queue.async {
                        do {
                            let size = try export.finish(error: error)
                            let mime = UTType(resource.uniformTypeIdentifier)?.preferredMIMEType
                                ?? "application/octet-stream"
                            completion(.success, try WireMap.encode([
                                "path": .text(relative),
                                "name": .text(resource.originalFilename),
                                "mimeType": .text(mime),
                                "size": .integer(Int64(size)),
                            ]))
                        } catch {
                            try? FileManager.default.removeItem(at: destination)
                            completion(.failure, Data(error.localizedDescription.utf8))
                        }
                    }
                }
            )
            export.setRequestID(requestID)
        } catch {
            completion(.failure, Data(error.localizedDescription.utf8))
        }
    }

    /// Imports the picture or the video as Photos shows it. It fails instead of
    /// handing out the original, which may show what the edit covers.
    private func importRenderedAsset(_ asset: PHAsset, name: String, completion: @escaping ModuleCompletion) {
        let maximumBytes = 64 * 1_024 * 1_024
        let stem = (name as NSString).deletingPathExtension
        func fail(_ error: Error?) {
            let reason = error?.localizedDescription ?? "Photos cannot render the edited asset"
            completion(.failure, Data(reason.utf8))
        }
        func finish(_ relative: String, _ file: URL, _ name: String, _ type: UTType) {
            do {
                let size = try file.resourceValues(forKeys: [.fileSizeKey]).fileSize ?? 0
                guard size > 0, size <= maximumBytes else { throw FileModuleError("Selected file exceeds 64 MiB") }
                completion(.success, try WireMap.encode([
                    "path": .text(relative),
                    "name": .text(name),
                    "mimeType": .text(type.preferredMIMEType ?? "application/octet-stream"),
                    "size": .integer(Int64(size)),
                ]))
            } catch {
                try? FileManager.default.removeItem(at: file)
                fail(error)
            }
        }
        func target(_ type: UTType) throws -> (relative: String, file: URL, name: String) {
            let name = "\(stem.isEmpty ? "photo-asset" : stem).\(type.preferredFilenameExtension ?? "bin")"
            let safeName = name.replacingOccurrences(of: "[^A-Za-z0-9_.-]", with: "_", options: .regularExpression).suffix(120)
            let relative = "imports/\(UUID().uuidString)-\(safeName)"
            return (relative, try resolve(relative), name)
        }

        if asset.mediaType == .video {
            let options = PHVideoRequestOptions()
            options.version = .current
            options.deliveryMode = .highQualityFormat
            options.isNetworkAccessAllowed = true
            PHImageManager.default().requestExportSession(
                forVideo: asset, options: options, exportPreset: AVAssetExportPresetHighestQuality
            ) { session, info in
                guard let session else { return fail(info?[PHImageErrorKey] as? Error) }
                do {
                    let output = try target(.mpeg4Movie)
                    session.outputURL = output.file
                    session.outputFileType = .mp4
                    session.shouldOptimizeForNetworkUse = true
                    // No fileLengthLimit: it can cut the video short and still complete. finish() checks the size.
                    session.exportAsynchronously {
                        self.queue.async {
                            guard session.status == .completed else {
                                try? FileManager.default.removeItem(at: output.file)
                                return fail(session.error)
                            }
                            finish(output.relative, output.file, output.name, .mpeg4Movie)
                        }
                    }
                } catch { fail(error) }
            }
            return
        }
        let options = PHImageRequestOptions()
        options.version = .current
        options.deliveryMode = .highQualityFormat
        options.isNetworkAccessAllowed = true
        PHImageManager.default().requestImageDataAndOrientation(for: asset, options: options) { data, uti, _, info in
            guard let data, let type = uti.flatMap({ UTType($0) }) else { return fail(info?[PHImageErrorKey] as? Error) }
            self.queue.async {
                do {
                    guard data.count <= maximumBytes else { throw FileModuleError("Selected file exceeds 64 MiB") }
                    let output = try target(type)
                    try data.write(to: output.file, options: .atomic)
                    finish(output.relative, output.file, output.name, type)
                } catch { fail(error) }
            }
        }
    }

    #else
    private func importPhotoAsset(_ payload: Data, completion: @escaping ModuleCompletion) {
        completion(.failure, Data(PamPhotoLibrary.unavailableMessage.utf8))
    }
    #endif

    private func importFiles(
        _ sources: [URL],
        maximumBytes: Int = 64 * 1_024 * 1_024,
        completion: ModuleCompletion?
    ) {
        guard let completion else { return }
        var imported: [URL] = []
        var totalBytes = 0
        // Each file may use the per-file limit; the selection at least 256 MiB, at most 8 GiB.
        let selectionLimit = min(8 * 1_024 * 1_024 * 1_024, max(256 * 1_024 * 1_024, maximumBytes))
        do {
            let items = try sources.map { source -> [String: Any] in
                let remaining = selectionLimit - totalBytes
                guard remaining > 0 else {
                    throw FileModuleError("Selected files exceed \(selectionLimit / (1_024 * 1_024)) MiB")
                }
                let item = try importFileReference(
                    source,
                    maximumBytes: min(maximumBytes, remaining)
                )
                imported.append(item.url)
                totalBytes += item.size
                return item.reference
            }
            let data = try JSONSerialization.data(withJSONObject: items)
            completion(.success, try WireMap.encode([
                "items": .text(String(decoding: data, as: UTF8.self)),
            ]))
        } catch {
            imported.forEach { try? FileManager.default.removeItem(at: $0) }
            completion(.failure, Data(error.localizedDescription.utf8))
        }
    }

    private func importFileReference(
        _ source: URL,
        maximumBytes: Int
    ) throws -> (url: URL, reference: [String: Any], size: Int) {
        let accessing = source.startAccessingSecurityScopedResource()
        defer { if accessing { source.stopAccessingSecurityScopedResource() } }
        let safe = source.lastPathComponent.replacingOccurrences(
            of: "[^A-Za-z0-9_.-]",
            with: "_",
            options: .regularExpression
        )
        let relative = "imports/\(UUID().uuidString)-\(safe)"
        let destination = try resolve(relative)
        try FileManager.default.createDirectory(
            at: destination.deletingLastPathComponent(),
            withIntermediateDirectories: true
        )
        // A regular file only, never a symbolic link into the container (PickedFileCopy).
        let importedSize = try PickedFileCopy.copy(source, to: destination, maximumBytes: maximumBytes)
        let mime = UTType(filenameExtension: source.pathExtension)?.preferredMIMEType
            ?? "application/octet-stream"

        return (
            destination,
            [
                "path": relative,
                "name": source.lastPathComponent,
                "mimeType": mime,
                "size": importedSize,
            ],
            importedSize
        )
    }

    private func store(
        _ data: Data,
        name: String,
        mime: String,
        completion: ModuleCompletion?
    ) {
        guard let completion else { return }
        do {
            guard data.count <= 64 * 1_024 * 1_024 else {
                throw FileModuleError("Selected file exceeds 64 MiB")
            }
            let safe = name.replacingOccurrences(
                of: "[^A-Za-z0-9_.-]",
                with: "_",
                options: .regularExpression
            )
            let relative = "imports/\(UUID().uuidString)-\(safe)"
            let destination = try resolve(relative)
            try FileManager.default.createDirectory(
                at: destination.deletingLastPathComponent(),
                withIntermediateDirectories: true
            )
            try data.write(to: destination, options: .atomic)
            completion(.success, try WireMap.encode([
                "path": .text(relative),
                "name": .text(name),
                "mimeType": .text(mime),
                "size": .integer(Int64(data.count)),
            ]))
        } catch { completion(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func requiredPath(_ payload: Data) throws -> URL {
        let values = try WireMap.decode(payload)
        guard case let .text(path)? = values["path"] else {
            throw FileModuleError("Missing file path")
        }
        return try resolve(path)
    }

    private func reference(_ url: URL) throws -> [String: WireValue] {
        let values = try url.resourceValues(forKeys: [.fileSizeKey])
        return [
            "path": .text(relativePath(url)),
            "name": .text(url.lastPathComponent),
            "mimeType": .text(mimeType(url)),
            "size": .integer(Int64(values.fileSize ?? 0)),
        ]
    }

    private func relativePath(_ url: URL) -> String {
        String(url.standardizedFileURL.path.dropFirst(root.standardizedFileURL.path.count + 1))
    }

    private func mimeType(_ url: URL) -> String {
        UTType(filenameExtension: url.pathExtension)?.preferredMIMEType ?? "application/octet-stream"
    }

    private func resolve(_ path: String) throws -> URL {
        guard !path.isEmpty, !path.hasPrefix("/") else { throw FileModuleError("Invalid file path") }
        let value = root.appendingPathComponent(path).standardizedFileURL
        guard value.path.hasPrefix(root.standardizedFileURL.path + "/") else {
            throw FileModuleError("File path escapes sandbox")
        }
        return value
    }

    private func takePending() -> ModuleCompletion? {
        defer {
            pending = nil
            pendingMultiple = false
            pendingLimit = 10
            pendingMaximumBytes = 64 * 1_024 * 1_024
        }
        return pending
    }

    private func finishFailure(_ message: String) {
        takePending()?(.failure, Data(message.utf8))
    }

    private static func presenter() -> UIViewController? {
        let scenes = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }
        var controller = scenes.flatMap(\.windows).first(where: \.isKeyWindow)?.rootViewController
        while let presented = controller?.presentedViewController { controller = presented }
        return controller
    }

    func close() {
        queue.async {
            let active = Array(self.downloads.values)
            self.downloads.removeAll()
            for (task, channel) in active {
                channel.close()
                task.cancel()
            }
        }
        DispatchQueue.main.async { self.finishFailure("Files module closed") }
        #if !os(tvOS)
        DispatchQueue.main.async {
            self.previewController?.dismiss(animated: false)
            self.previewURL = nil
            self.previewController = nil
        }
        #endif
    }
}

#if !os(tvOS)
extension FilesModule: UIDocumentPickerDelegate, UINavigationControllerDelegate, UIImagePickerControllerDelegate,
    PHPickerViewControllerDelegate, QLPreviewControllerDataSource, QLPreviewControllerDelegate {}
#endif

private struct FileModuleError: LocalizedError {
    let message: String
    init(_ message: String) { self.message = message }
    var errorDescription: String? { message }
}

#if PAM_PERMISSION_PHOTOS
final class BoundedPhotoAssetExport: @unchecked Sendable {
    private let lock = NSLock()
    private let manager: PHAssetResourceManager
    private let handle: FileHandle
    private let maximumBytes: Int
    private var requestID: PHAssetResourceDataRequestID?
    private var bytesWritten = 0
    private var exceeded = false
    private var writeError: Error?
    private var finished = false

    init(
        destination: URL,
        maximumBytes: Int = 64 * 1_024 * 1_024,
        manager: PHAssetResourceManager = .default()
    ) throws {
        guard maximumBytes > 0,
              FileManager.default.createFile(atPath: destination.path, contents: nil) else {
            throw FileModuleError("Cannot create photo import file")
        }
        do {
            handle = try FileHandle(forWritingTo: destination)
        } catch {
            try? FileManager.default.removeItem(at: destination)
            throw error
        }
        self.maximumBytes = maximumBytes
        self.manager = manager
    }

    func setRequestID(_ id: PHAssetResourceDataRequestID) {
        lock.lock()
        requestID = id
        let cancel = exceeded || writeError != nil
        lock.unlock()
        if cancel { manager.cancelDataRequest(id) }
    }

    func append(_ chunk: Data) {
        lock.lock()
        guard !finished, !exceeded, writeError == nil else {
            lock.unlock()
            return
        }
        if chunk.count > maximumBytes - bytesWritten {
            exceeded = true
        } else {
            do {
                try handle.write(contentsOf: chunk)
                bytesWritten += chunk.count
            } catch {
                writeError = error
            }
        }
        let cancel = exceeded || writeError != nil
        let id = requestID
        lock.unlock()
        if cancel, let id { manager.cancelDataRequest(id) }
    }

    func finish(error: Error?) throws -> Int {
        lock.lock()
        defer { lock.unlock() }
        finished = true
        try handle.close()
        if exceeded { throw FileModuleError("Selected file exceeds 64 MiB") }
        if let writeError { throw writeError }
        if let error { throw error }
        return bytesWritten
    }
}
#endif

final class FileDownloadChannel {
    private let lock = NSLock()
    private var events: [(payload: Data, terminal: Bool)] = []
    private var waiter: ModuleCompletion?
    private var closed = false
    private var terminalQueued = false
    private let onTerminalDelivered: (() -> Void)?

    init(onTerminalDelivered: (() -> Void)? = nil) {
        self.onTerminalDelivered = onTerminalDelivered
    }

    func next(_ completion: @escaping ModuleCompletion) {
        lock.lock()
        if closed {
            lock.unlock()
            completion(.failure, Data("Observation is closed".utf8))
        } else if !events.isEmpty {
            let event = events.removeFirst()
            if event.terminal { closed = true }
            lock.unlock()
            completion(.success, event.payload)
            if event.terminal { onTerminalDelivered?() }
        } else if waiter != nil {
            lock.unlock()
            completion(.failure, Data("Observation already has a pending read".utf8))
        } else {
            waiter = completion
            lock.unlock()
        }
    }

    func offer(_ payload: Data, terminal: Bool = false) {
        lock.lock()
        if closed || terminalQueued {
            lock.unlock()
            return
        }
        if terminal { terminalQueued = true }
        let pending = waiter
        waiter = nil
        if pending == nil {
            if events.count >= 4 { events.removeFirst() }
            events.append((payload, terminal))
        } else if terminal {
            closed = true
        }
        lock.unlock()
        pending?(.success, payload)
        if pending != nil && terminal { onTerminalDelivered?() }
    }

    func close() {
        lock.lock()
        if closed {
            lock.unlock()
            return
        }
        closed = true
        events.removeAll()
        let pending = waiter
        waiter = nil
        lock.unlock()
        pending?(.failure, Data("Observation stopped".utf8))
    }
}

private final class RemoteFileDownload: NSObject, URLSessionDownloadDelegate, @unchecked Sendable {
    private let destination: URL
    private let root: URL
    private let maximumBytes: Int64
    private let completion: ModuleCompletion
    private let progress: ((Int64, Int64) -> Void)?
    private var session: URLSession?
    private var finished = false
    private let finishLock = NSLock()
    private var lastProgressPercent: Int64 = -1

    private init(
        destination: URL,
        root: URL,
        maximumBytes: Int64,
        progress: ((Int64, Int64) -> Void)?,
        completion: @escaping ModuleCompletion
    ) {
        self.destination = destination
        self.root = root
        self.maximumBytes = maximumBytes
        self.progress = progress
        self.completion = completion
    }

    @discardableResult static func start(
        url: URL,
        destination: URL,
        root: URL,
        maximumBytes: Int64,
        headers: [String: String] = [:],
        progress: ((Int64, Int64) -> Void)? = nil,
        completion: @escaping ModuleCompletion
    ) -> RemoteFileDownload {
        let delegate = RemoteFileDownload(
            destination: destination,
            root: root,
            maximumBytes: maximumBytes,
            progress: progress,
            completion: completion
        )
        let configuration = URLSessionConfiguration.ephemeral
        configuration.httpShouldSetCookies = false
        configuration.httpShouldUsePipelining = true
        configuration.timeoutIntervalForRequest = 30
        configuration.timeoutIntervalForResource = 120
        let queue = OperationQueue()
        queue.maxConcurrentOperationCount = 1
        let session = URLSession(configuration: configuration, delegate: delegate, delegateQueue: queue)
        delegate.session = session
        var request = URLRequest(url: url)
        request.setValue("identity", forHTTPHeaderField: "Accept-Encoding")
        headers.forEach { request.setValue($0.value, forHTTPHeaderField: $0.key) }
        session.downloadTask(with: request).resume()
        return delegate
    }

    func cancel() {
        finish(.failure, Data("Download cancelled".utf8))
    }

    func urlSession(
        _ session: URLSession,
        downloadTask: URLSessionDownloadTask,
        didWriteData bytesWritten: Int64,
        totalBytesWritten: Int64,
        totalBytesExpectedToWrite: Int64
    ) {
        finishLock.lock()
        let alreadyFinished = finished
        finishLock.unlock()
        if alreadyFinished { return }
        if totalBytesWritten > maximumBytes
            || (totalBytesExpectedToWrite > maximumBytes && totalBytesExpectedToWrite > 0) {
            downloadTask.cancel()
            finish(.failure, Data("Download exceeds configured size limit".utf8))
            return
        }
        let total = max(0, totalBytesExpectedToWrite)
        let percent = total > 0 ? (totalBytesWritten * 100) / total : 0
        if percent != lastProgressPercent {
            lastProgressPercent = percent
            progress?(totalBytesWritten, total)
        }
    }

    func urlSession(
        _ session: URLSession,
        task: URLSessionTask,
        willPerformHTTPRedirection response: HTTPURLResponse,
        newRequest request: URLRequest,
        completionHandler: @escaping (URLRequest?) -> Void
    ) {
        guard let url = request.url,
              url.scheme?.lowercased() == "https",
              url.host?.isEmpty == false,
              url.user == nil,
              url.password == nil else {
            completionHandler(nil)
            finish(.failure, Data("Download redirect must use HTTPS without credentials".utf8))
            return
        }
        completionHandler(nil)
        finish(.failure, Data("Download redirects are not allowed".utf8))
    }

    func urlSession(
        _ session: URLSession,
        downloadTask: URLSessionDownloadTask,
        didFinishDownloadingTo location: URL
    ) {
        do {
            guard let response = downloadTask.response as? HTTPURLResponse,
                  (200...299).contains(response.statusCode),
                  response.url?.scheme?.lowercased() == "https" else {
                throw FileModuleError(
                    "Download failed with HTTP \((downloadTask.response as? HTTPURLResponse)?.statusCode ?? 0)"
                )
            }
            let size = try location.resourceValues(forKeys: [.fileSizeKey]).fileSize ?? 0
            guard size <= maximumBytes else {
                throw FileModuleError("Download exceeds configured size limit")
            }
            if FileManager.default.fileExists(atPath: destination.path) {
                _ = try FileManager.default.replaceItemAt(destination, withItemAt: location)
            } else {
                try FileManager.default.moveItem(at: location, to: destination)
            }
            let relative = String(destination.standardizedFileURL.path.dropFirst(root.standardizedFileURL.path.count + 1))
            finish(.success, try WireMap.encode([
                "path": .text(relative),
                "name": .text(destination.lastPathComponent),
                "mimeType": .text(response.mimeType
                    ?? UTType(filenameExtension: destination.pathExtension)?.preferredMIMEType
                    ?? "application/octet-stream"),
                "size": .integer(Int64(size)),
            ]))
        } catch { finish(.failure, Data(error.localizedDescription.utf8)) }
    }

    func urlSession(
        _ session: URLSession,
        task: URLSessionTask,
        didCompleteWithError error: Error?
    ) {
        if let error { finish(.failure, Data(error.localizedDescription.utf8)) }
    }

    private func finish(_ status: ModuleResultStatus, _ data: Data) {
        finishLock.lock()
        guard !finished else {
            finishLock.unlock()
            return
        }
        finished = true
        let active = session
        session = nil
        finishLock.unlock()
        completion(status, data)
        if status == .success {
            active?.finishTasksAndInvalidate()
        } else {
            active?.invalidateAndCancel()
        }
    }
}

private extension WireValue {
    var integerValue: Int64? {
        if case let .integer(value) = self { return value }
        return nil
    }

    var textValue: String? {
        if case let .text(value) = self { return value }
        return nil
    }
}
