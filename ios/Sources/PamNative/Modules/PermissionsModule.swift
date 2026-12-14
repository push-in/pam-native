#if PAM_PERMISSION_CAMERA || PAM_PERMISSION_MICROPHONE
import AVFoundation
#endif
#if PAM_PERMISSION_BLUETOOTH
import CoreBluetooth
#endif
#if PAM_PERMISSION_LOCATION
import CoreLocation
#endif
#if PAM_PERMISSION_CONTACTS && canImport(Contacts)
import Contacts
#endif
import Foundation
import UIKit
import UserNotifications

/// Device permissions. The code of camera, microphone, photos, contacts,
/// location and Bluetooth builds only under its `PAM_PERMISSION_*` condition,
/// which `pam mobile ios:prepare` sets from the app's usage descriptions: App
/// Store review rejects a binary that references a protected API without one
/// (ITMS-90683, board #738). A kind that is not built answers "unavailable"
/// (status 5), like a permission Android pruned from the manifest.
final class PermissionsModule: NSObject, NativeModule, ClosableNativeModule {
    #if PAM_PERMISSION_LOCATION
    private let location = PamLocationPermission()
    #endif
    #if PAM_PERMISSION_BLUETOOTH
    private let bluetooth = PamBluetoothPermission()
    #endif
    /// Callers waiting on the photo-library prompt (main thread). A second
    /// request while the system alert is up shares its answer: every caller
    /// hears the decision the person made, not a stale "not determined".
    private var photoCompletions: [ModuleCompletion] = []

    func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        do {
            switch method {
            case "status":
                status(try kind(payload), completion)
            case "request":
                request(try kind(payload), completion)
            case "shouldShowRationale":
                // iOS has no rationale concept: the system dialog is shown once.
                let requested = try kind(payload)
                guard (1...9).contains(requested) else {
                    throw PermissionModuleError("Unknown permission kind \(requested)")
                }
                completion(.success, try WireMap.encode(["show": .flag(false)]))
            case "openSettings":
                DispatchQueue.main.async {
                    guard let url = URL(string: UIApplication.openSettingsURLString) else {
                        completion(.failure, Data("Application settings are unavailable".utf8))
                        return
                    }
                    UIApplication.shared.open(url) { opened in
                        completion(opened ? .success : .failure, Data())
                    }
                }
            default:
                throw PermissionModuleError("Unknown permissions method \(method)")
            }
        } catch {
            completion(.failure, Data(error.localizedDescription.utf8))
        }
    }

    private func status(_ kind: Int, _ completion: @escaping ModuleCompletion) {
        switch kind {
        #if !os(tvOS) && PAM_PERMISSION_CAMERA
        case 1:
            finish(AVCaptureDevice.authorizationStatus(for: .video), completion)
        #endif
        #if !os(tvOS) && PAM_PERMISSION_MICROPHONE
        case 2:
            finish(AVCaptureDevice.authorizationStatus(for: .audio), completion)
        #endif
        case 3:
            finish(PamPhotoLibrary.access(), completion)
        case 4:
            UNUserNotificationCenter.current().getNotificationSettings { settings in
                let status: Int
                switch settings.authorizationStatus {
                case .authorized, .provisional, .ephemeral: status = 1
                case .denied: status = 3
                case .notDetermined: status = 2
                @unknown default: status = 2
                }
                self.finish(status: status, canAskAgain: status == 2, completion)
            }
        #if PAM_PERMISSION_LOCATION
        case 5:
            location.status(completion)
        #endif
        #if PAM_PERMISSION_CONTACTS && canImport(Contacts)
        case 6:
            finishContacts(CNContactStore.authorizationStatus(for: .contacts), completion)
        #endif
        #if PAM_PERMISSION_BLUETOOTH
        case 7:
            bluetooth.status(completion)
        #endif
        case 1...9:
            // Not built into this app (no usage description, or no such
            // hardware on an Apple TV); full-screen intents and phone state
            // are Android-only concepts.
            finish(status: 5, canAskAgain: false, completion)
        default:
            completion(.failure, Data("Unknown permission kind \(kind)".utf8))
        }
    }

    private func request(_ kind: Int, _ completion: @escaping ModuleCompletion) {
        switch kind {
        #if !os(tvOS) && PAM_PERMISSION_CAMERA
        case 1:
            AVCaptureDevice.requestAccess(for: .video) { _ in self.status(kind, completion) }
        #endif
        #if !os(tvOS) && PAM_PERMISSION_MICROPHONE
        case 2:
            AVCaptureDevice.requestAccess(for: .audio) { _ in self.status(kind, completion) }
        #endif
        case 3 where PamPhotoLibrary.isBuilt:
            DispatchQueue.main.async {
                self.photoCompletions.append(completion)
                guard self.photoCompletions.count == 1 else { return }
                PamPhotoLibrary.requestAccess { _ in
                    DispatchQueue.main.async {
                        let pending = self.photoCompletions
                        self.photoCompletions.removeAll()
                        for waiting in pending { self.status(kind, waiting) }
                    }
                }
            }
        case 4:
            UNUserNotificationCenter.current().requestAuthorization(
                options: [.alert, .badge, .sound]
            ) { _, _ in self.status(kind, completion) }
        #if PAM_PERMISSION_LOCATION
        case 5:
            location.request(completion)
        #endif
        #if PAM_PERMISSION_CONTACTS && canImport(Contacts)
        case 6:
            CNContactStore().requestAccess(for: .contacts) { _, _ in
                self.status(kind, completion)
            }
        #endif
        #if PAM_PERMISSION_BLUETOOTH
        case 7:
            bluetooth.request(completion)
        #endif
        case 1...9:
            status(kind, completion)
        default:
            completion(.failure, Data("Unknown permission kind \(kind)".utf8))
        }
    }

    #if !os(tvOS) && (PAM_PERMISSION_CAMERA || PAM_PERMISSION_MICROPHONE)
    private func finish(
        _ status: AVAuthorizationStatus,
        _ completion: @escaping ModuleCompletion
    ) {
        switch status {
        case .authorized: finish(status: 1, canAskAgain: false, completion)
        case .notDetermined: finish(status: 2, canAskAgain: true, completion)
        case .denied, .restricted: finish(status: 3, canAskAgain: false, completion)
        @unknown default: finish(status: 2, canAskAgain: false, completion)
        }
    }
    #endif

    private func finish(
        _ access: PamPhotoLibrary.Access,
        _ completion: @escaping ModuleCompletion
    ) {
        switch access {
        case .authorized: finish(status: 1, canAskAgain: false, completion)
        case .limited: finish(status: 4, canAskAgain: false, completion)
        case .notDetermined: finish(status: 2, canAskAgain: true, completion)
        case .denied: finish(status: 3, canAskAgain: false, completion)
        case .unavailable: finish(status: 5, canAskAgain: false, completion)
        }
    }

    private func finish(
        status: Int,
        canAskAgain: Bool,
        _ completion: @escaping ModuleCompletion
    ) {
        Self.reply(status: status, canAskAgain: canAskAgain, completion)
    }

    fileprivate static func reply(
        status: Int,
        canAskAgain: Bool,
        _ completion: @escaping ModuleCompletion
    ) {
        completion(.success, (try? WireMap.encode([
            "status": .integer(Int64(status)),
            "canAskAgain": .flag(canAskAgain),
        ])) ?? Data())
    }

    #if PAM_PERMISSION_CONTACTS && canImport(Contacts)
    private func finishContacts(
        _ status: CNAuthorizationStatus,
        _ completion: @escaping ModuleCompletion
    ) {
        if #available(iOS 18.0, *), status == .limited {
            finish(status: 4, canAskAgain: false, completion)
            return
        }
        switch status {
        case .authorized:
            finish(status: 1, canAskAgain: false, completion)
        case .notDetermined:
            finish(status: 2, canAskAgain: true, completion)
        case .denied, .restricted:
            finish(status: 3, canAskAgain: false, completion)
        case .limited:
            finish(status: 4, canAskAgain: false, completion)
        @unknown default:
            finish(status: 2, canAskAgain: false, completion)
        }
    }
    #endif

    private func kind(_ payload: Data) throws -> Int {
        let values = try WireMap.decode(payload)
        guard case let .integer(kind)? = values["kind"] else {
            throw PermissionModuleError("Missing permission kind")
        }
        return Int(kind)
    }

    func close() {
        #if PAM_PERMISSION_LOCATION
        location.close()
        #endif
    }
}

#if PAM_PERMISSION_LOCATION
/// The when-in-use location prompt; built with NSLocationWhenInUseUsageDescription.
private final class PamLocationPermission: NSObject, CLLocationManagerDelegate {
    private let manager = CLLocationManager()
    private var completion: ModuleCompletion?
    private var generation = 0

    override init() {
        super.init()
        manager.delegate = self
    }

    func status(_ completion: @escaping ModuleCompletion) {
        finish(manager.authorizationStatus, completion)
    }

    func request(_ completion: @escaping ModuleCompletion) {
        DispatchQueue.main.async {
            guard self.completion == nil else {
                completion(.failure, Data("A location permission request is already active".utf8))
                return
            }
            guard self.manager.authorizationStatus == .notDetermined else {
                self.status(completion)
                return
            }
            self.completion = completion
            self.generation += 1
            let generation = self.generation
            self.manager.requestWhenInUseAuthorization()
            DispatchQueue.main.asyncAfter(deadline: .now() + 15) {
                guard self.generation == generation, let pending = self.completion else { return }
                self.completion = nil
                pending(.failure, Data("Location permission request timed out".utf8))
            }
        }
    }

    func locationManagerDidChangeAuthorization(_ manager: CLLocationManager) {
        guard manager.authorizationStatus != .notDetermined, let completion else { return }
        self.completion = nil
        generation += 1
        finish(manager.authorizationStatus, completion)
    }

    func close() {
        DispatchQueue.main.async {
            let pending = self.completion
            self.completion = nil
            self.generation += 1
            pending?(.failure, Data("Permissions module closed".utf8))
        }
    }

    private func finish(_ status: CLAuthorizationStatus, _ completion: @escaping ModuleCompletion) {
        switch status {
        case .authorizedAlways, .authorizedWhenInUse:
            PermissionsModule.reply(status: 1, canAskAgain: false, completion)
        case .notDetermined:
            PermissionsModule.reply(status: 2, canAskAgain: true, completion)
        case .denied, .restricted:
            PermissionsModule.reply(status: 3, canAskAgain: false, completion)
        @unknown default:
            PermissionsModule.reply(status: 2, canAskAgain: false, completion)
        }
    }
}
#endif

#if PAM_PERMISSION_BLUETOOTH
/// The Bluetooth prompt; built with NSBluetoothAlwaysUsageDescription.
private final class PamBluetoothPermission: NSObject, CBCentralManagerDelegate {
    private var central: CBCentralManager?
    private var completions: [ModuleCompletion] = []

    func status(_ completion: @escaping ModuleCompletion) {
        switch CBManager.authorization {
        case .allowedAlways: PermissionsModule.reply(status: 1, canAskAgain: false, completion)
        case .notDetermined: PermissionsModule.reply(status: 2, canAskAgain: true, completion)
        case .denied, .restricted: PermissionsModule.reply(status: 3, canAskAgain: false, completion)
        @unknown default: PermissionsModule.reply(status: 2, canAskAgain: false, completion)
        }
    }

    func request(_ completion: @escaping ModuleCompletion) {
        DispatchQueue.main.async {
            guard CBManager.authorization == .notDetermined else {
                self.status(completion)
                return
            }
            self.completions.append(completion)
            if self.central == nil {
                // Creating a central manager shows the Bluetooth prompt once.
                self.central = CBCentralManager(
                    delegate: self,
                    queue: nil,
                    options: [CBCentralManagerOptionShowPowerAlertKey: false]
                )
            }
        }
    }

    func centralManagerDidUpdateState(_ central: CBCentralManager) {
        guard CBManager.authorization != .notDetermined else { return }
        let pending = completions
        completions.removeAll()
        for completion in pending { status(completion) }
    }
}
#endif

private struct PermissionModuleError: LocalizedError {
    let message: String
    init(_ message: String) { self.message = message }
    var errorDescription: String? { message }
}
