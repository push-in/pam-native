import Foundation
#if canImport(Darwin)
import Darwin
#else
import Glibc
#endif

/// Copies a file the user picked into the app's private files.
///
/// `FileManager.copyItem` copies a symbolic link as a link, so a picked link that points into
/// the app's container would make the import read the app's own private files ("Dirty Stream").
/// The source is opened without following a final symbolic link (`O_NOFOLLOW`) and without
/// blocking on a FIFO (`O_NONBLOCK`), `fstat` on that descriptor must report a regular file, and
/// the bytes are copied from the same descriptor: nothing can swap the file between the check
/// and the copy.
enum PickedFileCopy {
    struct Refused: LocalizedError {
        let message: String
        var errorDescription: String? { message }
    }

    /// Copies `source` to the new file `destination` and returns its size in bytes.
    @discardableResult
    static func copy(_ source: URL, to destination: URL, maximumBytes: Int) throws -> Int {
        let descriptor = open(source.path, O_RDONLY | O_NOFOLLOW | O_NONBLOCK | O_CLOEXEC)
        guard descriptor >= 0 else {
            let error = errno
            if error == ELOOP {
                throw Refused(message: "The selected item is a symbolic link, not a file")
            }
            throw Refused(message: "The selected file cannot be read (\(String(cString: strerror(error))))")
        }
        let input = FileHandle(fileDescriptor: descriptor, closeOnDealloc: true)
        defer { try? input.close() }
        var status = stat()
        guard fstat(descriptor, &status) == 0 else {
            throw Refused(message: "The selected file cannot be read")
        }
        guard (status.st_mode & mode_t(S_IFMT)) == mode_t(S_IFREG) else {
            throw Refused(message: "The selected item is not a regular file")
        }
        guard status.st_size <= off_t(maximumBytes) else {
            throw tooLarge(maximumBytes)
        }
        guard FileManager.default.createFile(atPath: destination.path, contents: nil) else {
            throw Refused(message: "The selected file cannot be imported")
        }
        do {
            let output = try FileHandle(forWritingTo: destination)
            defer { try? output.close() }
            var copied = 0
            while let chunk = try input.read(upToCount: 64 * 1_024), !chunk.isEmpty {
                copied += chunk.count
                guard copied <= maximumBytes else { throw tooLarge(maximumBytes) }
                try output.write(contentsOf: chunk)
            }
            return copied
        } catch {
            try? FileManager.default.removeItem(at: destination)
            throw error
        }
    }

    private static func tooLarge(_ maximumBytes: Int) -> Refused {
        Refused(message: "Selected file exceeds \(maximumBytes / 1_024 / 1_024) MiB")
    }
}
