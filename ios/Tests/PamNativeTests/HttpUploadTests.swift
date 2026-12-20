import XCTest
import CryptoKit
@testable import PamNative

final class HttpUploadTests: XCTestCase {
    func testClosingModuleInterruptsUploadAndRemovesSnapshot() throws {
        try assertInterruptedUpload(timeout: false)
    }

    func testUploadDeadlineRemovesSnapshotWhenServerNeverResponds() throws {
        try assertInterruptedUpload(timeout: true)
    }

    private func assertInterruptedUpload(timeout: Bool) throws {
        let directory = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        let root = directory.appendingPathComponent("files")
        let cache = directory.appendingPathComponent("snapshots")
        try FileManager.default.createDirectory(at: root, withIntermediateDirectories: true)
        defer { try? FileManager.default.removeItem(at: directory) }
        let source = root.appendingPathComponent("document.bin")
        try Data(repeating: 42, count: 65_536).write(to: source)
        let ready = expectation(description: "Stalled server ready")
        let received = expectation(description: "Server received upload")
        let server = try UploadHTTPServer(length: 65_536, source: source, responds: false,
                                          received: { received.fulfill() }, ready: { ready.fulfill() })
        let module = HttpModule(configuration: .ephemeral, filesRoot: root, uploadCache: cache)
        defer { module.close(); server.stop() }
        wait(for: [ready], timeout: 5)
        let completed = expectation(description: "Interrupted upload completed")
        module.invoke(method: "upload", payload: try WireMap.encode([
            "url": .text(try XCTUnwrap(server.url)), "path": .text("document.bin"),
            "headers": .text(#"{"Content-Type":"application/octet-stream"}"#),
            "timeoutMs": .integer(timeout ? 1_000 : 60_000),
        ])) { status, _ in
            XCTAssertEqual(status, .failure)
            completed.fulfill()
        }
        wait(for: [received], timeout: 20)
        if !timeout { module.close() }
        wait(for: [completed], timeout: 5)
        XCTAssertEqual(try FileManager.default.contentsOfDirectory(atPath: cache.path), [])
        XCTAssertTrue(FileManager.default.fileExists(atPath: source.path))
    }

    func testStreamsTwoMiBFromStableSnapshotAndRemovesTemporaryFile() throws {
        try assertStreamedUpload(status: 204)
    }

    func testDoesNotForwardFileUploadToRedirectLocation() throws {
        try assertStreamedUpload(status: 307)
    }

    private func assertStreamedUpload(status expectedStatus: Int64) throws {
        let directory = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        let root = directory.appendingPathComponent("files")
        let cache = directory.appendingPathComponent("snapshots")
        try FileManager.default.createDirectory(at: root, withIntermediateDirectories: true)
        defer { try? FileManager.default.removeItem(at: directory) }
        let source = root.appendingPathComponent("document.bin")
        let bytes = Data((0..<(2 * 1024 * 1024)).map { UInt8($0 % 251) })
        try bytes.write(to: source)
        let ready = expectation(description: "Upload server ready")
        let server = try UploadHTTPServer(length: bytes.count, source: source, responseStatus: expectedStatus) { ready.fulfill() }
        let module = HttpModule(configuration: .ephemeral, filesRoot: root, uploadCache: cache)
        defer { module.close(); server.stop() }
        wait(for: [ready], timeout: 5)
        let completed = expectation(description: "File upload completed")
        module.invoke(method: "upload", payload: try WireMap.encode([
            "url": .text(try XCTUnwrap(server.url)), "path": .text("document.bin"),
            "headers": .text(#"{"Content-Type":"application/octet-stream"}"#),
            "timeoutMs": .integer(60_000),
        ])) { status, payload in
            defer { completed.fulfill() }
            guard status == .success else {
                XCTFail("Upload failed: \(String(data: payload, encoding: .utf8) ?? "unknown")")
                return
            }
            do {
                let values = try WireMap.decode(payload)
                XCTAssertEqual(values["statusCode"], .integer(expectedStatus))
            } catch {
                XCTFail("Invalid upload response: \(error)")
            }
        }
        wait(for: [completed], timeout: 75)
        XCTAssertEqual(server.digest, SHA256.hash(data: bytes))
        XCTAssertEqual(try Data(contentsOf: source), Data("changed original".utf8))
        XCTAssertEqual(try FileManager.default.contentsOfDirectory(atPath: cache.path), [])
    }
}

extension HttpUploadTests {
    /// Mirrors NativeCapabilitiesInstrumentedTest transfer coverage: streamed
    /// upload with byte progress pulled through `transferNext`.
    func testStreamedTransferReportsProgressThenCompletes() throws {
        let directory = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        let root = directory.appendingPathComponent("files")
        let cache = directory.appendingPathComponent("snapshots")
        try FileManager.default.createDirectory(at: root, withIntermediateDirectories: true)
        defer { try? FileManager.default.removeItem(at: directory) }
        let source = root.appendingPathComponent("clip.bin")
        let bytes = Data((0..<(1024 * 1024)).map { UInt8($0 % 241) })
        try bytes.write(to: source)
        let ready = expectation(description: "Transfer server ready")
        let server = try UploadHTTPServer(length: bytes.count, source: source, responseStatus: 201) { ready.fulfill() }
        let module = HttpModule(configuration: .ephemeral, filesRoot: root, uploadCache: cache)
        defer { module.close(); server.stop() }
        wait(for: [ready], timeout: 5)
        let started = expectation(description: "Transfer started")
        var transferId: Int64 = 0
        module.invoke(method: "transferStart", payload: try WireMap.encode([
            "url": .text(try XCTUnwrap(server.url)),
            "method": .text("PUT"),
            "kind": .integer(2),
            "path": .text("clip.bin"),
        ])) { status, payload in
            XCTAssertEqual(status, .success)
            if case let .integer(id)? = (try? WireMap.decode(payload))?["transfer"] { transferId = id }
            started.fulfill()
        }
        wait(for: [started], timeout: 5)
        XCTAssertGreaterThan(transferId, 0)
        var progress: [Int64] = []
        var finalStatus: Int64 = -1
        let finished = expectation(description: "Transfer finished")
        func pull() {
            module.invoke(method: "transferNext", payload: (try? WireMap.encode(["transfer": .integer(transferId)])) ?? Data()) { status, payload in
                guard status == .success, let values = try? WireMap.decode(payload) else {
                    XCTFail("transferNext failed")
                    finished.fulfill()
                    return
                }
                switch values["state"] {
                case .integer(1)?:
                    if case let .integer(sent)? = values["bytesSent"] { progress.append(sent) }
                    pull()
                case .integer(2)?:
                    if case let .integer(code)? = values["statusCode"] { finalStatus = code }
                    finished.fulfill()
                default:
                    XCTFail("Transfer failed: \(values)")
                    finished.fulfill()
                }
            }
        }
        pull()
        wait(for: [finished], timeout: 20)
        XCTAssertEqual(finalStatus, 201)
        XCTAssertEqual(progress.first, 0)
        XCTAssertEqual(progress, progress.sorted())
        XCTAssertEqual(server.digest, SHA256.hash(data: bytes))
    }

    func testCancelledTransferFailsPendingReadAndRemovesBody() throws {
        let directory = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        let root = directory.appendingPathComponent("files")
        let cache = directory.appendingPathComponent("snapshots")
        try FileManager.default.createDirectory(at: root, withIntermediateDirectories: true)
        defer { try? FileManager.default.removeItem(at: directory) }
        try Data(repeating: 1, count: 4_096).write(to: root.appendingPathComponent("a.txt"))
        let module = HttpModule(configuration: .ephemeral, filesRoot: root, uploadCache: cache)
        defer { module.close() }
        let started = expectation(description: "Multipart transfer started")
        var transferId: Int64 = 0
        module.invoke(method: "transferStart", payload: try WireMap.encode([
            "url": .text("http://127.0.0.1:9/never"),
            "kind": .integer(1),
            "parts": .text(#"[{"type":1,"name":"caption","value":"oi"},{"type":2,"name":"file","path":"a.txt"}]"#),
        ])) { status, payload in
            XCTAssertEqual(status, .success)
            if case let .integer(id)? = (try? WireMap.decode(payload))?["transfer"] { transferId = id }
            started.fulfill()
        }
        wait(for: [started], timeout: 5)
        let cancelled = expectation(description: "Transfer cancelled")
        module.invoke(method: "transferCancel", payload: try WireMap.encode(["transfer": .integer(transferId)])) { status, _ in
            XCTAssertEqual(status, .success)
            cancelled.fulfill()
        }
        wait(for: [cancelled], timeout: 5)
        let next = expectation(description: "Next after cancel")
        module.invoke(method: "transferNext", payload: try WireMap.encode(["transfer": .integer(transferId)])) { status, _ in
            XCTAssertEqual(status, .failure)
            next.fulfill()
        }
        wait(for: [next], timeout: 5)
        module.drainTransfersForTesting()
        let leftovers = (try? FileManager.default.contentsOfDirectory(atPath: cache.path)) ?? []
        XCTAssertTrue(leftovers.allSatisfy { !$0.hasPrefix("pam-multipart-") })
    }

    /// A cancel that lands after the body file was handed to the transfer but
    /// before the file exists must not leave it behind (push-in/pam-team#919).
    func testCancelBeforeTheMultipartBodyExistsLeavesNoFile() throws {
        let directory = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString)
        let root = directory.appendingPathComponent("files")
        let cache = directory.appendingPathComponent("snapshots")
        try FileManager.default.createDirectory(at: root, withIntermediateDirectories: true)
        defer { try? FileManager.default.removeItem(at: directory) }
        try Data(repeating: 1, count: 4_096).write(to: root.appendingPathComponent("a.txt"))
        let module = HttpModule(configuration: .ephemeral, filesRoot: root, uploadCache: cache)
        defer { module.close() }
        let reachedWriter = expectation(description: "Writer reached the body file")
        module.multipartBodyWillBeWrittenForTesting = { transfer in
            transfer.cancel()
            reachedWriter.fulfill()
        }
        let started = expectation(description: "Multipart transfer started")
        module.invoke(method: "transferStart", payload: try WireMap.encode([
            "url": .text("http://127.0.0.1:9/never"),
            "kind": .integer(1),
            "parts": .text(#"[{"type":1,"name":"caption","value":"oi"},{"type":2,"name":"file","path":"a.txt"}]"#),
        ])) { status, _ in
            XCTAssertEqual(status, .success)
            started.fulfill()
        }
        wait(for: [started, reachedWriter], timeout: 5)
        module.drainTransfersForTesting()
        let leftovers = (try? FileManager.default.contentsOfDirectory(atPath: cache.path)) ?? []
        XCTAssertEqual(leftovers.filter { $0.hasPrefix("pam-multipart-") }, [])
    }
}

private final class UploadHTTPServer: @unchecked Sendable {
    private var listener: LoopbackTCPListener!
    private let queue = DispatchQueue(label: "pam.test.http.upload")
    private let length: Int
    private let source: URL
    private let responds: Bool
    private let onReceived: () -> Void
    private let responseStatus: Int64
    private var received = Data()
    private var headersRead = false
    private var connections: [LoopbackTCPConnection] = []

    var url: String? { "http://127.0.0.1:\(listener.port)/upload" }
    var digest: SHA256.Digest { queue.sync { SHA256.hash(data: received) } }

    init(length: Int, source: URL, responds: Bool = true, responseStatus: Int64 = 204,
         received: @escaping () -> Void = {}, ready: @escaping () -> Void) throws {
        self.length = length
        self.source = source
        self.responds = responds
        self.onReceived = received
        self.responseStatus = responseStatus
        listener = try LoopbackTCPListener(queue: queue) { [weak self] connection in
            guard let self else { connection.cancel(); return }
            self.connections.append(connection)
            self.read(connection)
        }
        // Bound and listening already: no readiness to wait for.
        queue.async(execute: ready)
    }

    private func read(_ connection: LoopbackTCPConnection) {
        connection.receive(maximumLength: 65_536) { [weak self] data, finished, error in
            guard let self, let data, error == nil else { connection.cancel(); return }
            self.received.append(data)
            guard self.received.count <= self.length + 16_384 else { connection.cancel(); return }
            if !self.headersRead {
                guard let end = self.received.range(of: Data("\r\n\r\n".utf8)) else {
                    if finished { connection.cancel() } else { self.read(connection) }
                    return
                }
                let head = String(decoding: self.received[..<end.lowerBound], as: UTF8.self)
                let lines = head.components(separatedBy: "\r\n")
                XCTAssertEqual(lines.first, "PUT /upload HTTP/1.1")
                var headers: [String: String] = [:]
                for line in lines.dropFirst() {
                    if let colon = line.firstIndex(of: ":") {
                        headers[line[..<colon].lowercased()] = line[line.index(after: colon)...].trimmingCharacters(in: .whitespaces)
                    }
                }
                XCTAssertEqual(headers["content-length"], String(self.length))
                XCTAssertEqual(headers["content-type"], "application/octet-stream")
                XCTAssertNil(headers["transfer-encoding"])
                self.received.removeSubrange(..<end.upperBound)
                self.headersRead = true
                do { try Data("changed original".utf8).write(to: self.source) }
                catch { XCTFail("Could not replace source: \(error)") }
            }
            if self.received.count == self.length {
                self.onReceived()
                guard self.responds else { return }
                let statusLine: String
                switch self.responseStatus {
                case 201: statusLine = "201 Created"
                case 204: statusLine = "204 No Content"
                case 307: statusLine = "307 Temporary Redirect"
                default: statusLine = "\(self.responseStatus) Test Response"
                }
                let redirect = self.responseStatus == 307 ? "Location: http://127.0.0.1:1/must-not-receive-file\r\n" : ""
                let response = Data("HTTP/1.1 \(statusLine)\r\n\(redirect)Content-Length: 0\r\nConnection: close\r\n\r\n".utf8)
                connection.send(response) { connection.cancel() }
            } else if finished {
                connection.cancel()
            } else { self.read(connection) }
        }
    }

    func stop() {
        listener.cancel()
        queue.sync { connections.forEach { $0.cancel() }; connections.removeAll() }
    }
}
