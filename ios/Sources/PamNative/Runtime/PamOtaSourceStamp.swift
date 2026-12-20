import Foundation
#if canImport(Darwin)
import Darwin
#elseif canImport(Glibc)
import Glibc
#endif

/// `ota-releases/<sha>/.source`: the `lstat` of the `active.bundle` whose
/// SHA-256 matched `active.json` when that release was extracted or last
/// verified (board #875). While `active.bundle` keeps the same device, inode,
/// size, modification and change time, a launch reuses the verified release
/// instead of reading and hashing the whole bundle again.
///
/// `UpdateSlotManager` swaps `active.bundle` and `active.json` in separate
/// renames, so a rollback without `previous.json` or a process killed between
/// them leaves a bundle that does not match the manifest. Every rename puts
/// another inode at `active.bundle` (and a rename changes the file's ctime,
/// which `utimensat` cannot set back), so the stamp no longer matches, the
/// launch hashes the bundle and quarantines it as before.
///
/// Out of scope, like `PamReleaseIntegrity.isComplete`: whoever writes in the
/// app's sandbox (or restores an edited backup of `Documents`) can rewrite the
/// bundle in place and restore its times, but can as well edit the extracted
/// PHP, which no launch reads back. The stamp guards against stale and
/// accidentally corrupted state, not local tampering.
///
/// Format, one line: `pam-ota-source 1 <dev> <ino> <size> <mtime ns> <ctime ns>`.
/// Anything else, or a missing or unreadable file, means "hash the bundle".
struct PamOtaSourceStamp: Equatable {
    static let fileName = ".source"
    private static let header = "pam-ota-source 1"
    private static let maximumBytes = 256
    private static let nanosecondsPerSecond: Int64 = 1_000_000_000

    let device: Int64
    let inode: UInt64
    let size: Int64
    let modifiedNanoseconds: Int64
    let changedNanoseconds: Int64

    var encoded: String {
        "\(Self.header) \(device) \(inode) \(size) \(modifiedNanoseconds) \(changedNanoseconds)\n"
    }

    static func parse(_ text: String) -> PamOtaSourceStamp? {
        guard text.hasPrefix(header + " "), text.hasSuffix("\n") else { return nil }
        let fields = text.dropFirst(header.count + 1).dropLast().split(separator: " ", omittingEmptySubsequences: false)
        guard fields.count == 5, fields.allSatisfy(isDecimal),
              let device = Int64(fields[0]), let inode = UInt64(fields[1]), let size = Int64(fields[2]), size >= 0,
              let modified = Int64(fields[3]), let changed = Int64(fields[4]) else {
            return nil
        }
        return PamOtaSourceStamp(
            device: device, inode: inode, size: size,
            modifiedNanoseconds: modified, changedNanoseconds: changed
        )
    }

    /// `-` at most once in front, then 1 to 20 ASCII digits (nothing `Int64(_:)` would also take, like `+`).
    private static func isDecimal(_ field: Substring) -> Bool {
        let digits = field.utf8.first == UInt8(ascii: "-") ? field.utf8.dropFirst() : field.utf8[...]
        return (1...20).contains(digits.count) && digits.allSatisfy { (0x30...0x39).contains($0) }
    }

    /// The stamp of the regular file at `path` (a symlink is not followed), or nil.
    static func of(path: String) -> PamOtaSourceStamp? {
        var status = stat()
        guard lstat(path, &status) == 0, (status.st_mode & S_IFMT) == S_IFREG else { return nil }
        #if canImport(Darwin)
        let modified = status.st_mtimespec
        let changed = status.st_ctimespec
        #else
        let modified = status.st_mtim
        let changed = status.st_ctim
        #endif
        return PamOtaSourceStamp(
            device: Int64(status.st_dev),
            inode: UInt64(status.st_ino),
            size: Int64(status.st_size),
            modifiedNanoseconds: Int64(modified.tv_sec) * nanosecondsPerSecond + Int64(modified.tv_nsec),
            changedNanoseconds: Int64(changed.tv_sec) * nanosecondsPerSecond + Int64(changed.tv_nsec)
        )
    }

    /// The stamp recorded in `slot`, or nil when absent, too long or malformed.
    static func read(slot: URL) -> PamOtaSourceStamp? {
        guard let handle = try? FileHandle(forReadingFrom: slot.appendingPathComponent(fileName, isDirectory: false)) else {
            return nil
        }
        defer { try? handle.close() }
        guard let data = try? handle.read(upToCount: maximumBytes + 1), data.count <= maximumBytes,
              let text = String(data: data, encoding: .utf8) else {
            return nil
        }
        return parse(text)
    }

    /// Records `stamp` in `slot` atomically (temporary file, then rename).
    static func write(_ stamp: PamOtaSourceStamp, slot: URL) throws {
        try Data(stamp.encoded.utf8).write(to: slot.appendingPathComponent(fileName, isDirectory: false), options: .atomic)
    }

    static func remove(slot: URL) {
        try? FileManager.default.removeItem(at: slot.appendingPathComponent(fileName, isDirectory: false))
    }
}
