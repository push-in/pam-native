import SQLite3
import XCTest
@testable import PamNative

/// Deleted text must not stay in the files, and removing it must never cost data.
final class SQLiteSecureDeleteTests: XCTestCase {
    private var module = SQLiteModule(cleaningIdle: 0.1)
    private let databaseName = "secure-\(UUID().uuidString).db"
    private let support = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
    private var file: URL { support.appendingPathComponent("pam-databases").appendingPathComponent(databaseName) }
    private var state: URL { support.appendingPathComponent("pam-database-state").appendingPathComponent(databaseName) }

    override func tearDown() {
        module.close()
        for suffix in ["", "-wal", "-shm"] { try? FileManager.default.removeItem(atPath: file.path + suffix) }
        try? FileManager.default.removeItem(at: state)
        super.tearDown()
    }

    @discardableResult
    private func call(_ method: String, _ sql: String = "", _ arguments: String = "[]") throws -> [String: WireValue] {
        let done = expectation(description: method)
        var answer: (ModuleResultStatus, Data) = (.failure, Data())
        module.invoke(method: method, payload: try WireMap.encode(["database": .text(databaseName), "sql": .text(sql), "arguments": .text(arguments)])) {
            answer = ($0, $1)
            done.fulfill()
        }
        wait(for: [done], timeout: 60)
        XCTAssertTrue(answer.0 == .success, String(decoding: answer.1, as: UTF8.self))
        return answer.1.isEmpty ? [:] : try WireMap.decode(answer.1)
    }

    private func value(_ sql: String) throws -> String {
        guard case let .text(json)? = try call("query", sql)["rows"],
              let rows = try JSONSerialization.jsonObject(with: Data(json.utf8)) as? [[String: Any]] else { return "" }
        return (rows.first?["busy"] ?? rows.first?.values.first).map { "\($0)" } ?? ""
    }

    private func compact() throws -> Bool { try call("compact")["compacted"] == .flag(true) }

    private func onDisk(_ text: String) -> Bool {
        ["", "-wal"].contains { (try? Data(contentsOf: URL(fileURLWithPath: file.path + $0)))?.range(of: Data(text.utf8)) != nil }
    }

    @discardableResult
    private func waitForState(_ expected: String) -> Bool {
        let limit = Date().addingTimeInterval(30)
        while (try? String(contentsOf: state, encoding: .utf8)) != expected, Date() < limit { usleep(20_000) }
        let found = try? String(contentsOf: state, encoding: .utf8)
        XCTAssertEqual(found, expected)
        return found == expected
    }

    private func raw(_ sql: [String], mode: String = "OFF") throws {
        try FileManager.default.createDirectory(at: file.deletingLastPathComponent(), withIntermediateDirectories: true)
        var database: OpaquePointer?
        XCTAssertEqual(sqlite3_open(file.path, &database), SQLITE_OK)
        defer { sqlite3_close(database) }
        for statement in ["PRAGMA auto_vacuum=0", "PRAGMA journal_mode=WAL", "PRAGMA secure_delete=\(mode)"] + sql {
            XCTAssertEqual(sqlite3_exec(database, statement, nil, nil, nil), SQLITE_OK, statement)
        }
    }

    /// A database written before this version: secrets deleted without secure_delete, no state.
    private func older(rows: Int = 400) throws {
        let numbers = "WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < \(rows - 1))"
        try raw([
            "CREATE TABLE m (id TEXT PRIMARY KEY, body TEXT)", "BEGIN",
            "INSERT INTO m \(numbers) SELECT 's' || i, 'OLDSECRET-' || i || '-' || hex(zeroblob(100)) FROM n",
            "INSERT INTO m \(numbers) SELECT 'k' || i, 'kept-' || i FROM n", "COMMIT",
            "DELETE FROM m WHERE id LIKE 's%'",
        ])
        XCTAssertTrue(onDisk("OLDSECRET"), "the fixture must have a residue")
    }

    func testDeletedTextLeavesTheFileAndTheLog() throws {
        try call("execute", "CREATE TABLE m (id TEXT PRIMARY KEY, body TEXT)")
        XCTAssertEqual(try value("PRAGMA secure_delete"), "1")
        try call("execute", "WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < 299) INSERT INTO m SELECT i, 'SECRET-' || i || '-' || hex(zeroblob(150)) FROM n")
        let rowid = try value("SELECT rowid FROM m WHERE id = '250'")
        try call("execute", "DELETE FROM m WHERE CAST(id AS INTEGER) < 200")
        // Without any rebuild: what the deletion freed is zeroed.
        XCTAssertEqual(try value("PRAGMA wal_checkpoint(TRUNCATE)"), "0")
        XCTAssertFalse(onDisk("SECRET-7-"))
        XCTAssertTrue(try compact())
        XCTAssertFalse(onDisk("SECRET-7-"))
        XCTAssertTrue(onDisk("SECRET-250-"))
        XCTAssertEqual(try FileManager.default.attributesOfItem(atPath: file.path + "-wal")[.size] as? Int, 0)
        XCTAssertEqual(try value("SELECT COUNT(*) FROM m"), "100")
        XCTAssertEqual(try value("SELECT rowid FROM m WHERE id = '250'"), rowid, "a rowid the app may have stored")
    }

    func testADatabaseOfAnOlderVersionIsCleanedOnceWhenIdle() throws {
        try older()
        XCTAssertEqual(try value("SELECT COUNT(*) FROM m"), "400")
        waitForState("clean")
        XCTAssertFalse(onDisk("OLDSECRET"))
        XCTAssertEqual(try value("SELECT COUNT(*) FROM m"), "400")
        XCTAssertEqual(try value("PRAGMA integrity_check"), "ok")
        module.close()
        module = SQLiteModule(cleaningIdle: 0.1)
        _ = try value("SELECT COUNT(*) FROM m")
        let modified = try FileManager.default.attributesOfItem(atPath: file.path)[.modificationDate] as? Date
        usleep(400_000)
        XCTAssertEqual(try FileManager.default.attributesOfItem(atPath: file.path)[.modificationDate] as? Date, modified)
    }

    func testTheCleaningGivesWayToTheApp() throws {
        try older(rows: 60_000)
        module = SQLiteModule(cleaningIdle: 0.001)
        var slowest: TimeInterval = 0
        let end = Date().addingTimeInterval(3)
        while Date() < end {
            let start = Date()
            XCTAssertEqual(try value("SELECT COUNT(*) FROM m"), "60000")
            slowest = max(slowest, Date().timeIntervalSince(start))
            usleep(15_000)
        }
        print("BENCH slowest query while cleaning \(Int(slowest * 1_000)) ms")
        waitForState("clean")
        XCTAssertEqual(try value("SELECT COUNT(*) FROM m"), "60000")
        XCTAssertFalse(onDisk("OLDSECRET"))
    }

    /// The app may ask for something at any point of a cleaning, the log's
    /// last checkpoint included: it is an interruption, never a failed attempt.
    func testAnInterruptionAtAnyPointIsNotAFailedAttempt() throws {
        try older(rows: 20_000)
        /// Reopens as an older version's database and returns when its cleaning started.
        func start() throws -> Date {
            module.close()
            try? FileManager.default.removeItem(at: state)
            module = SQLiteModule(cleaningIdle: 0.02)
            _ = try value("SELECT 1")
            let limit = Date().addingTimeInterval(30)
            while (try? String(contentsOf: state, encoding: .utf8)) == nil, Date() < limit { usleep(200) }
            return Date()
        }
        let began = try start()
        waitForState("clean")
        let length = max(Date().timeIntervalSince(began), 0.04)
        for step in 0..<40 {
            let began = try start()
            let request = length * Double(step) / 36
            while Date().timeIntervalSince(began) < request { usleep(100) }
            XCTAssertEqual(try value("SELECT COUNT(*) FROM m"), "20000")
            guard waitForState("clean") else { return XCTFail("stopped by a request \(Int(request * 1_000)) of \(Int(length * 1_000)) ms into the cleaning") }
        }
    }

    func testDamageFoundByTheRebuildLosesNothingAndStopsAfterThreeLaunches() throws {
        try older(rows: 4_000)
        // One page with rows is ruined; the app can still read the others.
        let row = try XCTUnwrap(Data(contentsOf: file).range(of: Data("kept-2000".utf8))).lowerBound
        let handle = try FileHandle(forWritingTo: file)
        let size = try handle.seekToEnd()
        try handle.seek(toOffset: UInt64(row / 4_096 * 4_096))
        try handle.write(contentsOf: Data(repeating: 0x55, count: 4_096))
        try handle.close()
        for attempt in 1...3 {
            // Closing during an attempt interrupts it, and that does not count: then the next launch repeats it.
            for _ in 0..<20 {
                _ = try value("SELECT 1")
                waitForState("\(attempt)")
                usleep(50_000)
                module.close()
                module = SQLiteModule(cleaningIdle: 0.1)
                if (try? String(contentsOf: state, encoding: .utf8)) == "\(attempt)" { break }
            }
        }
        _ = try value("SELECT 1")
        usleep(400_000)
        waitForState("3")
        XCTAssertFalse(try compact())
        XCTAssertEqual(try FileManager.default.attributesOfItem(atPath: file.path)[.size] as? UInt64, size)
        XCTAssertEqual(try value("SELECT body FROM m WHERE id = 'k3999'"), "kept-3999")
    }

    func testClosingWithAFullQueueLosesNoWrite() throws {
        try call("execute", "CREATE TABLE q (id INTEGER PRIMARY KEY)")
        for index in 0..<500 {
            module.invoke(method: "execute", payload: try WireMap.encode([
                "database": .text(databaseName), "sql": .text("INSERT INTO q VALUES (?)"), "arguments": .text("[\(index)]"),
            ])) { status, _ in XCTAssertTrue(status == .success) }
        }
        module.close()
        module = SQLiteModule(cleaningIdle: 0.1)
        XCTAssertEqual(try value("SELECT COUNT(*) FROM q"), "500")
    }

    func testATableWhoseRowidsWouldChangeIsLeftAlone() throws {
        try call("execute", "CREATE TABLE plain (body TEXT)")
        try call("execute", "INSERT INTO plain VALUES ('a'), ('b'), ('c')")
        try call("execute", "DELETE FROM plain WHERE body = 'a'")
        XCTAssertFalse(try compact())
        XCTAssertEqual(try value("SELECT rowid FROM plain WHERE body = 'c'"), "3")
    }

    /// Cost of the pragma on this device; read the BENCH lines.
    func testWriteCost() throws {
        for mode in ["OFF", "FAST", "ON", "OFF", "FAST", "ON"] {
            let path = NSTemporaryDirectory() + "bench-\(UUID().uuidString)"
            defer { ["", "-wal", "-shm"].forEach { try? FileManager.default.removeItem(atPath: path + $0) } }
            var database: OpaquePointer?
            XCTAssertEqual(sqlite3_open(path, &database), SQLITE_OK)
            defer { sqlite3_close(database) }
            func time(_ sql: String...) -> Int {
                let start = Date()
                for statement in sql { XCTAssertEqual(sqlite3_exec(database, statement, nil, nil, nil), SQLITE_OK, statement) }
                return Int(Date().timeIntervalSince(start) * 1_000_000)
            }
            _ = time("PRAGMA journal_mode=WAL", "PRAGMA synchronous=NORMAL", "PRAGMA secure_delete=\(mode)", "CREATE TABLE m (id TEXT PRIMARY KEY, body TEXT)")
            let rows = "WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < 9999) INSERT OR REPLACE INTO m SELECT i, hex(zeroblob(100)) FROM n"
            let insert = time(rows), replace = time(rows)
            let start = Date()
            for index in 0..<500 { _ = time("UPDATE m SET body = hex(zeroblob(75)) WHERE id = '\(index * 17)'") }
            let single = Int(Date().timeIntervalSince(start) * 1_000_000)
            let delete = time("DELETE FROM m WHERE CAST(id AS INTEGER) % 2 = 0")
            let clear = time("DELETE FROM m WHERE id <> ''")
            let refill = time(rows.replacingOccurrences(of: "9999", with: "49999"))
            let vacuum = time("VACUUM", "PRAGMA wal_checkpoint(TRUNCATE)")
            let size = (try? FileManager.default.attributesOfItem(atPath: path)[.size] as? Int) ?? 0
            print("BENCH \(mode) insert=\(insert) replace=\(replace) update500=\(single) delete=\(delete) clear=\(clear) refill=\(refill) vacuum=\(vacuum) us, \(size / 1_024) KiB")
        }
    }
}
