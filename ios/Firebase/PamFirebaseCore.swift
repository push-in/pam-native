import FirebaseCore
import Foundation

/// The bridge for `ios.firebaseMessaging: false`. `pam mobile ios:prepare`
/// compiles this file into the generated PamNativePlugins package instead of
/// PamFirebaseMessaging when the project ships `GoogleService-Info.plist`
/// (root or `.pam/`) but keeps push off Firebase. It only configures the
/// default Firebase app from that plist, for Firebase SDKs that plugins link
/// (Analytics, for example). Firebase Messaging is not linked and no token
/// provider is installed, so `Notifications::registerPush()` keeps reporting
/// the raw APNs token with `PushProvider::Apns`.
enum PamFirebaseCore {
    private static var installed = false

    /// Called from `PamNativePluginRegistry.modules()`, before PHP starts.
    static func install() {
        guard Thread.isMainThread else {
            DispatchQueue.main.async { install() }
            return
        }
        guard !installed else { return }
        installed = true
        // Same as PamFirebaseMessaging: configured once, with no
        // FirebaseApp.app() probe first (it logs I-COR000003 / I-COR000005).
        guard let path = Bundle.module.path(forResource: "GoogleService-Info", ofType: "plist"),
              let options = FirebaseOptions(contentsOfFile: path) else {
            NSLog("PAM Native: GoogleService-Info.plist is unreadable; Firebase stays unconfigured")
            return
        }
        FirebaseApp.configure(options: options)
    }
}
