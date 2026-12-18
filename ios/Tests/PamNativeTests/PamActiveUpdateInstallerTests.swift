import CryptoKit
import Foundation
import XCTest
@testable import PamNative

/// Board #881: OTA slots live out of Documents and out of backups; a slot in
/// Documents (where a restored backup can put one) is discarded, never run.
final class PamActiveUpdateInstallerTests: XCTestCase {
    private var sandbox: URL!
    private var support: URL!
    private var documents: URL!
    private var embedded: URL!

    override func setUpWithError() throws {
        sandbox = FileManager.default.temporaryDirectory.appendingPathComponent("pam-ios-ota-\(UUID().uuidString)")
        support = sandbox.appendingPathComponent("Library/Application Support/pam", isDirectory: true)
        documents = sandbox.appendingPathComponent("Documents/pam", isDirectory: true)
        let app = sandbox.appendingPathComponent("App/PamBundle", isDirectory: true)
        try FileManager.default.createDirectory(at: app, withIntermediateDirectories: true)
        embedded = app.appendingPathComponent("index.php")
        try Data("<?php // embedded".utf8).write(to: embedded)
        try Data("embedded-release\n".utf8).write(to: app.appendingPathComponent("manifest.sha256"))
    }

    override func tearDownWithError() throws {
        try? FileManager.default.removeItem(at: sandbox)
    }

    private func resolve() -> URL {
        PamActiveUpdateInstaller.resolve(embeddedEntry: embedded, root: support, legacyRoot: documents, manager: .default)
    }

    func testBothOtaDirectoriesAreExcludedFromBackup() throws {
        XCTAssertEqual(resolve(), embedded)
        for name in ["updates", "ota-releases"] {
            let directory = support.appendingPathComponent(name, isDirectory: true)
            XCTAssertTrue(FileManager.default.fileExists(atPath: directory.path), name)
            XCTAssertEqual(try directory.resourceValues(forKeys: [.isExcludedFromBackupKey]).isExcludedFromBackup, true, name)
        }
    }

    func testASlotInDocumentsIsDiscardedAndNeverRun() throws {
        // what an edited backup restore could plant: a coherent bundle + manifest, and an extracted slot
        let (bundle, digest) = slotBundle("<?php // planted")
        try writeSlot(bundle, digest: digest, in: documents.appendingPathComponent("updates", isDirectory: true))
        let planted = documents.appendingPathComponent("ota-releases/\(digest)", isDirectory: true)
        try FileManager.default.createDirectory(at: planted, withIntermediateDirectories: true)
        try Data("<?php // planted".utf8).write(to: planted.appendingPathComponent("index.php"))

        XCTAssertEqual(resolve(), embedded)
        XCTAssertFalse(FileManager.default.fileExists(atPath: documents.appendingPathComponent("updates").path))
        XCTAssertFalse(FileManager.default.fileExists(atPath: documents.appendingPathComponent("ota-releases").path))
        XCTAssertTrue(FileManager.default.fileExists(atPath: documents.path), "Documents/pam itself (state) stays")
    }

    func testAVerifiedSlotInApplicationSupportRuns() throws {
        XCTAssertEqual(resolve(), embedded) // records the embedded release the slot applies to
        let (bundle, digest) = slotBundle("<?php // update")
        try writeSlot(bundle, digest: digest, in: support.appendingPathComponent("updates", isDirectory: true))

        let entry = resolve()
        XCTAssertEqual(entry.standardizedFileURL.path, support.appendingPathComponent("ota-releases/\(digest)/index.php").standardizedFileURL.path)
        XCTAssertEqual(try String(contentsOf: entry, encoding: .utf8), "<?php // update")
        // the next launch reuses the sealed slot
        XCTAssertEqual(resolve().standardizedFileURL.path, entry.standardizedFileURL.path)
    }

    private func slotBundle(_ source: String) -> (Data, String) {
        var data = Data("PNA1".utf8)
        data.appendLittleEndian(UInt32(1))
        let path = Data("index.php".utf8)
        data.appendLittleEndian(UInt16(path.count))
        data.append(path)
        let contents = Data(source.utf8)
        data.appendLittleEndian(UInt32(contents.count))
        data.append(contents)
        return (data, SHA256.hash(data: data).map { String(format: "%02x", $0) }.joined())
    }

    private func writeSlot(_ bundle: Data, digest: String, in updates: URL) throws {
        try FileManager.default.createDirectory(at: updates, withIntermediateDirectories: true)
        try bundle.write(to: updates.appendingPathComponent("active.bundle"))
        try JSONSerialization.data(withJSONObject: ["version": 1, "bundleSha256": digest])
            .write(to: updates.appendingPathComponent("active.json"))
    }
}

private extension Data {
    mutating func appendLittleEndian<T: FixedWidthInteger>(_ value: T) {
        var encoded = value.littleEndian
        Swift.withUnsafeBytes(of: &encoded) { append(contentsOf: $0) }
    }
}
