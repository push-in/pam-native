import CryptoKit
import Foundation
import XCTest
@testable import PamNative

/// Board #875: a launch with an OTA update active reuses the verified release
/// without hashing `active.bundle` while the bundle's `lstat` matches the
/// release's `PamOtaSourceStamp`; any other state hashes it as before, so a
/// bundle that no longer matches `active.json` is still quarantined.
final class PamActiveUpdateInstallerTests: XCTestCase {
    private var sandbox: URL!
    private var root: URL!
    private var updates: URL!
    private var embedded: URL!

    override func setUpWithError() throws {
        sandbox = FileManager.default.temporaryDirectory.appendingPathComponent("pam-ota-\(UUID().uuidString)")
        root = sandbox.appendingPathComponent("pam", isDirectory: true)
        updates = root.appendingPathComponent("updates", isDirectory: true)
        try FileManager.default.createDirectory(at: updates, withIntermediateDirectories: true)
        let release = sandbox.appendingPathComponent("embedded/release", isDirectory: true)
        try FileManager.default.createDirectory(at: release, withIntermediateDirectories: true)
        embedded = release.appendingPathComponent("index.php")
        try Data("<?php".utf8).write(to: embedded)
        let identity = String(repeating: "e", count: 64)
        try Data("\(identity)\n".utf8).write(to: release.appendingPathComponent("manifest.sha256"))
        try Data(identity.utf8).write(to: updates.appendingPathComponent("active.base"))
    }

    override func tearDownWithError() throws {
        try? FileManager.default.removeItem(at: sandbox)
    }

    private func resolve() -> URL {
        PamActiveUpdateInstaller.resolve(embeddedEntry: embedded, root: root, legacyRoot: nil, manager: .default)
    }

    private func file(_ name: String) -> URL { updates.appendingPathComponent(name) }

    private func slot(_ digest: String) -> URL {
        root.appendingPathComponent("ota-releases/\(digest)", isDirectory: true)
    }

    private func release(_ name: String) -> Data {
        bundle([
            ("index.php", Data("<?php require __DIR__.'/src/App.php';".utf8)),
            ("src/App.php", Data("<?php final class App { const NAME = '\(name)'; }".utf8)),
        ])
    }

    /// Writes `data` at `url` through a rename (a new inode), as `UpdateSlotManager` does.
    private func put(_ data: Data, at url: URL, modified: Date? = nil) throws {
        let incoming = url.deletingLastPathComponent().appendingPathComponent(url.lastPathComponent + ".incoming")
        try data.write(to: incoming)
        if let modified {
            try FileManager.default.setAttributes([.modificationDate: modified], ofItemAtPath: incoming.path)
        }
        try? FileManager.default.removeItem(at: url)
        try FileManager.default.moveItem(at: incoming, to: url)
    }

    @discardableResult
    private func activate(_ data: Data, digest: String? = nil) throws -> String {
        let sha = digest ?? hex(data)
        try put(data, at: file("active.bundle"))
        try Data("{\"version\":1,\"bundleSha256\":\"\(sha)\"}".utf8).write(to: file("active.json"))
        return sha
    }

    private func rename(_ from: String, _ to: String) throws {
        try FileManager.default.moveItem(at: file(from), to: file(to))
    }

    private func assertQuarantined(file path: StaticString = #filePath, line: UInt = #line) {
        XCTAssertFalse(FileManager.default.fileExists(atPath: file("active.bundle").path), file: path, line: line)
        XCTAssertTrue(FileManager.default.fileExists(atPath: file("failed.bundle").path), file: path, line: line)
        XCTAssertTrue(FileManager.default.fileExists(atPath: file("failed.json").path), file: path, line: line)
    }

    func testAVerifiedLaunchStampsTheReleaseWithTheBundleItHashed() throws {
        let digest = try activate(release("a"))

        XCTAssertEqual(resolve().path, slot(digest).appendingPathComponent("index.php").path)
        let stamp = try XCTUnwrap(PamOtaSourceStamp.read(slot: slot(digest)))
        XCTAssertEqual(stamp, PamOtaSourceStamp.of(path: file("active.bundle").path))
        XCTAssertEqual(resolve().path, slot(digest).appendingPathComponent("index.php").path)
    }

    /// Shows the hash is skipped: a bundle whose stat was stamped by hand
    /// (here, over other bytes) runs its release. Only a writer inside the
    /// app's sandbox can do that, and it could edit the extracted PHP as well.
    func testAMatchingStampSkipsTheHash() throws {
        let digest = try activate(release("a"))
        _ = resolve()
        try put(release("b"), at: file("active.bundle"))
        try PamOtaSourceStamp.write(XCTUnwrap(PamOtaSourceStamp.of(path: file("active.bundle").path)), slot: slot(digest))

        XCTAssertEqual(resolve().path, slot(digest).appendingPathComponent("index.php").path)
        XCTAssertTrue(FileManager.default.fileExists(atPath: file("active.bundle").path))
    }

    /// `UpdateSlotManager::rollback()` without `previous.json`.
    func testARollbackWithoutPreviousMetadataIsStillQuarantined() throws {
        try put(release("previous"), at: file("previous.bundle"))
        try activate(release("reverted"))
        _ = resolve()
        try rename("active.bundle", "failed.bundle")
        try rename("previous.bundle", "active.bundle")

        XCTAssertEqual(resolve().path, embedded.path)
        assertQuarantined()
    }

    /// `UpdateSlotManager::activate()` killed after the bundle rename, before the manifest rename.
    func testAnActivationInterruptedBetweenTheRenamesIsStillQuarantined() throws {
        try activate(release("old"))
        _ = resolve()
        try put(release("new"), at: file("candidate.bundle"))
        try rename("active.bundle", "previous.bundle")
        try rename("candidate.bundle", "active.bundle")

        XCTAssertEqual(resolve().path, embedded.path)
        assertQuarantined()
    }

    func testAnotherBundleWithTheSameSizeAndModificationTimeIsHashed() throws {
        let modified = Date(timeIntervalSince1970: 1_766_000_000)
        let first = release("a")
        try put(first, at: file("active.bundle"), modified: modified)
        try Data("{\"version\":1,\"bundleSha256\":\"\(hex(first))\"}".utf8).write(to: file("active.json"))
        _ = resolve()

        let other = release("b")
        XCTAssertEqual(first.count, other.count)
        try put(other, at: file("active.bundle"), modified: modified)

        XCTAssertEqual(resolve().path, embedded.path)
        assertQuarantined()
    }

    func testACorruptStampHashesAgainAndRunsAGoodBundle() throws {
        let digest = try activate(release("a"))
        _ = resolve()
        let expected = PamOtaSourceStamp.read(slot: slot(digest))
        for corrupt in ["", "pam-ota-source 1 1 2", "garbage\n", String(repeating: "x", count: 4096)] {
            try Data(corrupt.utf8).write(to: slot(digest).appendingPathComponent(PamOtaSourceStamp.fileName))

            XCTAssertEqual(resolve().path, slot(digest).appendingPathComponent("index.php").path, corrupt)
            XCTAssertTrue(FileManager.default.fileExists(atPath: file("active.bundle").path), corrupt)
            XCTAssertEqual(PamOtaSourceStamp.read(slot: slot(digest)), expected, corrupt)
        }
    }

    func testADigestWithAFinalNewlineIsAnInvalidManifest() throws {
        let data = release("a")
        try activate(data, digest: hex(data) + "\\n")

        XCTAssertEqual(resolve().path, embedded.path)
        assertQuarantined()
        XCTAssertFalse(PamActiveUpdateInstaller.isDigest(hex(data) + "\n"))
        XCTAssertFalse(PamActiveUpdateInstaller.isDigest(hex(data) + "\r\n"))
        XCTAssertFalse(PamActiveUpdateInstaller.isDigest(hex(data).uppercased()))
        XCTAssertTrue(PamActiveUpdateInstaller.isDigest(hex(data)))
    }

    func testStampsOnlyParseTheirOwnLine() {
        let stamp = PamOtaSourceStamp(
            device: 16_777_232, inode: 9_223_372_036_854_775_900, size: 7_340_032,
            modifiedNanoseconds: 1_766_082_000_123_456_789, changedNanoseconds: 1_766_082_001_000_000_001
        )
        let line = stamp.encoded
        XCTAssertEqual(line, "pam-ota-source 1 16777232 9223372036854775900 7340032 1766082000123456789 1766082001000000001\n")
        XCTAssertEqual(PamOtaSourceStamp.parse(line), stamp)
        for bad in [
            "", String(line.dropLast()), line + "\n", line.replacingOccurrences(of: "\n", with: "\r\n"),
            line.replacingOccurrences(of: " 7340032 ", with: " -7340032 "),
            line.replacingOccurrences(of: " 7340032 ", with: " +7340032 "),
            line.replacingOccurrences(of: " 7340032 ", with: "  7340032 "),
            "pam-ota-source 1 1 2 3 4\n", "pam-ota-source 2 1 2 3 4 5\n",
        ] {
            XCTAssertNil(PamOtaSourceStamp.parse(bad), bad.debugDescription)
        }
    }

    private func hex(_ data: Data) -> String {
        SHA256.hash(data: data).map { String(format: "%02x", $0) }.joined()
    }

    private func bundle(_ files: [(String, Data)]) -> Data {
        var data = Data("PNA1".utf8)
        append(&data, UInt32(files.count))
        for (path, contents) in files {
            append(&data, UInt16(path.utf8.count))
            data.append(Data(path.utf8))
            append(&data, UInt32(contents.count))
            data.append(contents)
        }
        return data
    }

    private func append<T: FixedWidthInteger>(_ data: inout Data, _ value: T) {
        var encoded = value.littleEndian
        Swift.withUnsafeBytes(of: &encoded) { data.append(contentsOf: $0) }
    }
}
