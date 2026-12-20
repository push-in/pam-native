import XCTest
@testable import PamNative

final class PickedFileCopyTests: XCTestCase {
    func testCopiesARegularFile() throws {
        try temporary { picked, imports in
            let source = picked.appendingPathComponent("report.pdf")
            try Data([1, 2, 3, 255]).write(to: source)
            let destination = imports.appendingPathComponent("report.pdf")

            XCTAssertEqual(try PickedFileCopy.copy(source, to: destination, maximumBytes: 4), 4)
            XCTAssertEqual(try Data(contentsOf: destination), Data([1, 2, 3, 255]))
        }
    }

    func testRefusesASymbolicLinkIntoTheContainerAndOtherNonRegularItems() throws {
        try temporary { picked, imports in
            let secret = imports.appendingPathComponent("private.sqlite")
            try Data("session token".utf8).write(to: secret)
            let link = picked.appendingPathComponent("innocent.pdf")
            try FileManager.default.createSymbolicLink(at: link, withDestinationURL: secret)
            let directory = picked.appendingPathComponent("folder.pages", isDirectory: true)
            try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
            let fifo = picked.appendingPathComponent("pipe")
            XCTAssertEqual(mkfifo(fifo.path, 0o600), 0)

            for (item, reason) in [(link, "symbolic link"), (directory, "not a regular file"), (fifo, "not a regular file")] {
                let destination = imports.appendingPathComponent("imported-\(item.lastPathComponent)")
                XCTAssertThrowsError(try PickedFileCopy.copy(item, to: destination, maximumBytes: 1_024)) { error in
                    XCTAssertTrue(error.localizedDescription.contains(reason), error.localizedDescription)
                }
                XCTAssertFalse(FileManager.default.fileExists(atPath: destination.path), item.lastPathComponent)
            }
            XCTAssertEqual(try Data(contentsOf: secret), Data("session token".utf8))
        }
    }

    func testRefusesAFileOverTheLimitWithoutLeavingACopy() throws {
        try temporary { picked, imports in
            let source = picked.appendingPathComponent("large.bin")
            try Data(count: 2 * 1_024 * 1_024 + 1).write(to: source)
            let destination = imports.appendingPathComponent("large.bin")

            XCTAssertThrowsError(try PickedFileCopy.copy(source, to: destination, maximumBytes: 2 * 1_024 * 1_024)) { error in
                XCTAssertEqual(error.localizedDescription, "Selected file exceeds 2 MiB")
            }
            XCTAssertFalse(FileManager.default.fileExists(atPath: destination.path))
        }
    }

    private func temporary(_ body: (URL, URL) throws -> Void) throws {
        let root = FileManager.default.temporaryDirectory.appendingPathComponent("pam-picked-\(UUID().uuidString)")
        let picked = root.appendingPathComponent("picked", isDirectory: true)
        let imports = root.appendingPathComponent("imports", isDirectory: true)
        try FileManager.default.createDirectory(at: picked, withIntermediateDirectories: true)
        try FileManager.default.createDirectory(at: imports, withIntermediateDirectories: true)
        defer { try? FileManager.default.removeItem(at: root) }
        try body(picked, imports)
    }
}
