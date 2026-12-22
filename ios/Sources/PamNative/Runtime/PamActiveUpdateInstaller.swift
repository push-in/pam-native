import CryptoKit
import Foundation

/// Selects an app-private OTA slot previously authenticated by the PHP update API.
///
/// The OTA lives in `Library/Application Support/pam/{updates,ota-releases}`,
/// both excluded from iCloud and Finder backups: the host runs that PHP inside
/// the app, so a restored (possibly edited) backup must never bring any. After
/// a restore the app starts from its embedded bundle and downloads the update
/// again. `Documents/pam/{updates,ota-releases}`, where older releases kept
/// it, is discarded, never read.
public enum PamActiveUpdateInstaller {
    private static let maximumBundleBytes = 256 * 1024 * 1024
    private static let directoryNames = ["updates", "ota-releases"]

    /// Environment variable that tells the PHP update API where to write.
    public static let updatesVariable = "PAM_NATIVE_UPDATES_DIR"

    public static func resolve(embeddedEntry: URL) -> URL {
        let manager = FileManager.default
        guard let root = otaRoot(manager: manager) else { return embeddedEntry }
        return resolve(embeddedEntry: embeddedEntry, root: root, legacyRoot: legacyRoot(manager: manager), manager: manager)
    }

    /// `…/Application Support/pam/updates`, created and excluded from backups.
    public static func updatesDirectory(manager: FileManager = .default) -> URL? {
        guard let root = otaRoot(manager: manager), prepare(root: root, manager: manager) else { return nil }
        return root.appendingPathComponent("updates", isDirectory: true)
    }

    static func resolve(embeddedEntry: URL, root: URL, legacyRoot: URL?, manager: FileManager) -> URL {
        if let legacyRoot { discardLegacy(root: legacyRoot, manager: manager) }
        guard prepare(root: root, manager: manager) else { return embeddedEntry }
        let updates = root.appendingPathComponent("updates", isDirectory: true)
        let releases = root.appendingPathComponent("ota-releases", isDirectory: true)
        let bundle = updates.appendingPathComponent("active.bundle", isDirectory: false)
        let metadata = updates.appendingPathComponent("active.json", isDirectory: false)
        guard manager.fileExists(atPath: bundle.path), manager.fileExists(atPath: metadata.path) else {
            return embeddedEntry
        }
        // An OTA slot patches the app bundle it was activated over. Once an
        // app update ships a different embedded bundle, that bundle wins: the
        // slot is discarded instead of masking the update.
        let embeddedRelease = embeddedReleaseIdentity(embeddedEntry: embeddedEntry)
        let base = updates.appendingPathComponent(baseStamp, isDirectory: false)
        let recordedBase = (try? String(contentsOf: base, encoding: .utf8))?
            .trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
        if recordedBase.isEmpty {
            try? embeddedRelease.write(to: base, atomically: true, encoding: .utf8)
        } else if recordedBase != embeddedRelease {
            discardSupersededUpdates(updates: updates, releases: releases, manager: manager)
            return embeddedEntry
        }

        do {
            let manifestData = try Data(contentsOf: metadata, options: [.mappedIfSafe])
            guard manifestData.count <= 64 * 1024,
                  let manifest = try JSONSerialization.jsonObject(with: manifestData) as? [String: Any],
                  let version = manifest["version"] as? Int, (1...2).contains(version),
                  let expected = manifest["bundleSha256"] as? String,
                  isDigest(expected) else {
                throw UpdateError.invalidManifest
            }
            let values = try bundle.resourceValues(forKeys: [.fileSizeKey, .isRegularFileKey])
            guard values.isRegularFile == true, let size = values.fileSize,
                  (1...maximumBundleBytes).contains(size) else {
                throw UpdateError.invalidBundle
            }
            let destination = releases.appendingPathComponent(expected, isDirectory: true)
            let entry = destination.appendingPathComponent("index.php", isDirectory: false)

            // The bundle verified into this release is still the one in place
            // (PamOtaSourceStamp): skip reading and hashing the whole bundle.
            let source = PamOtaSourceStamp.of(path: bundle.path)
            if let source, PamOtaSourceStamp.read(slot: destination) == source,
               PamReleaseIntegrity.isComplete(release: destination, version: expected) {
                return entry
            }

            let data = try Data(contentsOf: bundle, options: [.mappedIfSafe])
            let actual = SHA256.hash(data: data).map { String(format: "%02x", $0) }.joined()
            guard actual == expected else { throw UpdateError.invalidBundle }
            // Only for the bundle that was hashed: a rename during the hash
            // changes the stat, and the next launch hashes again.
            func stamp() {
                if let source, PamOtaSourceStamp.of(path: bundle.path) == source {
                    try? PamOtaSourceStamp.write(source, slot: destination)
                }
            }
            // Reused only when its completion marker lists every file at its
            // size: an extraction interrupted by a killed process is redone,
            // never run truncated.
            if PamReleaseIntegrity.isComplete(release: destination, version: expected) {
                stamp()
                return entry
            }
            if manager.fileExists(atPath: destination.path) {
                // Same path, new bytes: opcodes cached from the truncated
                // sources (keyed by path, never revalidated) must go too.
                PamPhpRuntimeConfiguration.invalidateOpcache()
            }
            PamOtaSourceStamp.remove(slot: destination)
            let extracted = try PamDevBundle.extract(
                data,
                to: destination,
                maximumBytes: maximumBundleBytes,
                durableVersion: expected
            )
            stamp()
            return extracted
        } catch {
            quarantine(updates: updates, manager: manager)
            return embeddedEntry
        }
    }

    private static let baseStamp = "active.base"

    private static func otaRoot(manager: FileManager) -> URL? {
        manager.urls(for: .applicationSupportDirectory, in: .userDomainMask).first?
            .appendingPathComponent("pam", isDirectory: true)
    }

    private static func legacyRoot(manager: FileManager) -> URL? {
        manager.urls(for: .documentDirectory, in: .userDomainMask).first?
            .appendingPathComponent("pam", isDirectory: true)
    }

    /// Creates both OTA directories under `root` and keeps them out of backups
    /// (the attribute covers everything inside). Two lookups on a later launch.
    static func prepare(root: URL, manager: FileManager) -> Bool {
        for name in directoryNames {
            var directory = root.appendingPathComponent(name, isDirectory: true)
            do {
                if !manager.fileExists(atPath: directory.path) {
                    try manager.createDirectory(at: directory, withIntermediateDirectories: true)
                }
                if try directory.resourceValues(forKeys: [.isExcludedFromBackupKey]).isExcludedFromBackup != true {
                    var values = URLResourceValues()
                    values.isExcludedFromBackup = true
                    try directory.setResourceValues(values)
                }
            } catch {
                return false
            }
        }
        return true
    }

    /// Removes the OTA directories older releases kept in Documents (backed up).
    static func discardLegacy(root: URL, manager: FileManager) {
        for name in directoryNames {
            let directory = root.appendingPathComponent(name, isDirectory: true)
            if manager.fileExists(atPath: directory.path) {
                try? manager.removeItem(at: directory)
            }
        }
    }

    /// The digest names the release directory: exactly 64 lowercase hex
    /// digits. A regular expression's `$` would also accept a final newline.
    static func isDigest(_ value: String) -> Bool {
        value.utf8.count == 64 && value.utf8.allSatisfy { (0x30...0x39).contains($0) || (0x61...0x66).contains($0) }
    }

    /// Content digest the CLI writes beside the embedded entry (manifest.sha256).
    private static func embeddedReleaseIdentity(embeddedEntry: URL) -> String {
        let manifest = embeddedEntry.deletingLastPathComponent()
            .appendingPathComponent("manifest.sha256", isDirectory: false)
        let digest = (try? String(contentsOf: manifest, encoding: .utf8))?
            .split(whereSeparator: \.isNewline).first.map(String.init)?
            .trimmingCharacters(in: .whitespaces) ?? ""
        if !digest.isEmpty { return digest }
        let info = Bundle.main.infoDictionary
        let version = info?["CFBundleShortVersionString"] as? String ?? ""
        let build = info?["CFBundleVersion"] as? String ?? ""
        return "\(version)+\(build)"
    }

    private static func discardSupersededUpdates(updates: URL, releases: URL, manager: FileManager) {
        for directory in [updates, releases] {
            for item in (try? manager.contentsOfDirectory(at: directory, includingPropertiesForKeys: nil)) ?? [] {
                try? manager.removeItem(at: item)
            }
        }
    }

    private static func quarantine(updates: URL, manager: FileManager) {
        for name in ["bundle", "json"] {
            let active = updates.appendingPathComponent("active.\(name)")
            let failed = updates.appendingPathComponent("failed.\(name)")
            try? manager.removeItem(at: failed)
            try? manager.moveItem(at: active, to: failed)
        }
    }

    private enum UpdateError: Error {
        case invalidManifest
        case invalidBundle
    }
}
