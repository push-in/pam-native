import Foundation
import SQLite3

final class SQLiteModule: NativeModule, ClosableNativeModule {
    private let queue = DispatchQueue(label: "dev.pam.native.sqlite")
    private var databases: [String: OpaquePointer] = [:]
    /// Compiled statements per database, reused across calls like Android's
    /// SQLiteDatabase statement cache (LRU, finalized on close/eviction).
    private var statements: [String: SQLiteStatementCache] = [:]

    private enum Compaction { case done, skipped, interrupted, failed }
    private static let clean = "clean"
    private static let maxAttempts = 3
    static let maxRebuildBytes: Int64 = 64 * 1_024 * 1_024
    private static let spareBytes: Int64 = 16 * 1_024 * 1_024
    private let cleaningIdle: TimeInterval
    /// Databases an older version wrote, waiting for an idle moment; queue only.
    private var uncleaned: [String] = []
    private var cleaningScheduled = false
    /// Guards `lastRequest` and `cleaning`, used by the callers' threads.
    private let lock = NSLock()
    private var lastRequest = DispatchTime.now()
    private var cleaning: OpaquePointer?

    init(cleaningIdle: TimeInterval = 5) { self.cleaningIdle = cleaningIdle }

    func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        // The one-time cleaning always gives way to the app.
        lock.lock()
        lastRequest = .now()
        if let cleaning { sqlite3_interrupt(cleaning) }
        lock.unlock()
        queue.async {
            do {
                let values = try WireMap.decode(payload)
                guard case let .text(name)? = values["database"],
                      case let .text(sql)? = values["sql"],
                      case let .text(argumentsJSON)? = values["arguments"] else {
                    throw SQLiteError("Invalid SQLite payload")
                }
                let database = try self.open(name)
                switch method {
                case "compact":
                    completion(.success, try WireMap.encode(["compacted": .flag(self.compactNow(name, database))]))
                case "execute":
                    let arguments = try self.decodeArguments(argumentsJSON)
                    let statement = try self.prepare(database, sql, cache: name)
                    defer { sqlite3_reset(statement) }
                    try self.bind(arguments, to: statement)
                    guard sqlite3_step(statement) == SQLITE_DONE else {
                        throw SQLiteError(String(cString: sqlite3_errmsg(database)))
                    }
                    completion(.success, Data())
                case "query":
                    let arguments = try self.decodeArguments(argumentsJSON)
                    let rows = try self.query(database, sql, arguments, cache: name)
                    let json = try JSONSerialization.data(withJSONObject: rows)
                    let text = String(data: json, encoding: .utf8) ?? "[]"
                    completion(.success, try WireMap.encode(["rows": .text(text)]))
                case "executeMany":
                    let argumentSets = try self.decodeArgumentSets(argumentsJSON)
                    try self.executeMany(database, sql, argumentSets, cache: name)
                    completion(.success, Data())
                case "transaction":
                    let statements = try self.decodeStatements(argumentsJSON)
                    try self.executeTransaction(database, statements, cache: name)
                    completion(.success, Data())
                default:
                    throw SQLiteError("Unknown SQLite method \(method)")
                }
            } catch {
                completion(.failure, Data(error.localizedDescription.utf8))
            }
        }
    }

    private func open(_ name: String) throws -> OpaquePointer {
        if let database = databases[name] { return database }
        let root = FileManager.default.urls(
            for: .applicationSupportDirectory,
            in: .userDomainMask
        )[0].appendingPathComponent("pam-databases", isDirectory: true)
        try FileManager.default.createDirectory(at: root, withIntermediateDirectories: true)
        let path = root.appendingPathComponent(name).path
        let existed = ((try? FileManager.default.attributesOfItem(atPath: path)[.size]) as? Int64 ?? 0) > 0
        var database: OpaquePointer?
        guard sqlite3_open(path, &database) == SQLITE_OK, let database else {
            throw SQLiteError("Unable to open SQLite database")
        }
        try execute(database, "PRAGMA journal_mode=WAL")
        try execute(database, "PRAGMA synchronous=NORMAL")
        try execute(database, "PRAGMA foreign_keys=ON")
        try execute(database, "PRAGMA busy_timeout=5000")
        try execute(database, "PRAGMA temp_store=MEMORY")
        // Deleted text is overwritten with zeros. The system default (FAST)
        // leaves it in the pages a deletion frees.
        try? execute(database, "PRAGMA secure_delete=ON")
        databases[name] = database
        if !existed {
            writeState(name, Self.clean)
        } else {
            let state = readState(name)
            if state != Self.clean, (Int(state) ?? 0) < Self.maxAttempts {
                uncleaned.append(name)
                scheduleCleaning(after: cleaningIdle)
            }
        }
        return database
    }

    /// `compact`: true only when nothing deleted is left in the file or its
    /// log. Never fails and never loses data.
    private func compactNow(_ name: String, _ database: OpaquePointer) -> Bool {
        // Until it finishes the database counts as uncleaned, so the next
        // launch retries a killed or refused one.
        writeState(name, "0")
        guard compact(database) == .done else { return false }
        uncleaned.removeAll { $0 == name }
        writeState(name, Self.clean)
        return true
    }

    private func compact(_ database: OpaquePointer) -> Compaction {
        // sqlite3_interrupt stops whatever is running, the checkpoints and the checks included.
        var interrupted: Bool { sqlite3_errcode(database) == SQLITE_INTERRUPT }
        // A rebuild that stopped halfway leaves its pages in the log.
        defer { _ = checkpoint(database) }
        if !checkpoint(database), interrupted { return .interrupted }
        guard canRebuild(database) else { return interrupted ? .interrupted : .skipped }
        // On any error, a full disk included, SQLite rolls the rebuild back.
        switch sqlite3_exec(database, "VACUUM", nil, nil, nil) {
        case SQLITE_OK:
            if checkpoint(database) { return .done }
            // Rebuilt already: what is left is short, so it ends now instead of starting over later.
            if interrupted, checkpoint(database) { return .done }
            if interrupted { return .interrupted }
            NSLog("PamNative: SQLite compaction could not empty the log")
            return .failed
        case SQLITE_INTERRUPT: return .interrupted
        default:
            NSLog("PamNative: SQLite compaction failed: %@", String(cString: sqlite3_errmsg(database)))
            return .failed
        }
    }

    /// Moves the log into the database and empties it; false when a reader is in the way.
    private func checkpoint(_ database: OpaquePointer) -> Bool {
        first(database, "PRAGMA wal_checkpoint(TRUNCATE)") == 0
    }

    /// VACUUM rebuilds the live data in memory and writes it to the log first.
    private func canRebuild(_ database: OpaquePointer) -> Bool {
        guard let pages = first(database, "PRAGMA page_count"), let free = first(database, "PRAGMA freelist_count"),
              let size = first(database, "PRAGMA page_size") else { return false }
        let live = (pages - free) * size
        return live <= Self.maxRebuildBytes && hasRoom(for: live * 2 + Self.spareBytes) && keepsRowIds(database)
    }

    /// The host's privacy manifest declares this reading (E174.1). Unknown counts as room: a full disk rolls back.
    private func hasRoom(for bytes: Int64) -> Bool {
        let home = URL(fileURLWithPath: NSHomeDirectory())
        guard let free = try? home.resourceValues(forKeys: [.volumeAvailableCapacityKey]).volumeAvailableCapacity else { return true }
        return Int64(free) > bytes
    }

    /// VACUUM renumbers the rowids of a table without an INTEGER PRIMARY KEY
    /// or an index, and the app may have stored them.
    private func keepsRowIds(_ database: OpaquePointer) -> Bool {
        first(database, """
            SELECT COUNT(*) FROM sqlite_master AS t WHERE t.type = 'table' AND t.rootpage > 0
            AND t.name NOT LIKE 'sqlite~_%' ESCAPE '~'
            AND NOT EXISTS (SELECT 1 FROM pragma_index_list(t.name))
            AND NOT EXISTS (SELECT 1 FROM pragma_table_info(t.name) WHERE pk > 0 AND upper(type) = 'INTEGER')
            """) == 0
    }

    /// First column of the first row, or nil.
    private func first(_ database: OpaquePointer, _ sql: String) -> Int64? {
        guard let statement = try? prepare(database, sql) else { return nil }
        defer { sqlite3_finalize(statement) }
        return sqlite3_step(statement) == SQLITE_ROW ? sqlite3_column_int64(statement, 0) : nil
    }

    private func scheduleCleaning(after delay: TimeInterval) {
        guard !cleaningScheduled else { return }
        cleaningScheduled = true
        queue.asyncAfter(deadline: .now() + delay) { [weak self] in self?.cleanWhenIdle() }
    }

    /// Once per database after the update that brought secure_delete: what was
    /// deleted before it is still in the file.
    private func cleanWhenIdle() {
        cleaningScheduled = false
        guard let name = uncleaned.first, let database = databases[name] else { return }
        let attempts = Int(readState(name)) ?? 0
        lock.lock()
        let idle = TimeInterval(DispatchTime.now().uptimeNanoseconds - lastRequest.uptimeNanoseconds) / 1_000_000_000
        if idle >= cleaningIdle { cleaning = database }
        lock.unlock()
        guard idle >= cleaningIdle else { return scheduleCleaning(after: cleaningIdle - idle) }
        // Counted before it starts: one that kills the process does not run forever.
        writeState(name, "\(attempts + 1)")
        let outcome = compact(database)
        lock.lock()
        cleaning = nil
        lock.unlock()
        switch outcome {
        case .done: writeState(name, Self.clean)
        case .skipped, .interrupted: writeState(name, "\(attempts)")
        case .failed: break
        }
        if outcome != .interrupted { uncleaned.removeFirst() }
        if !uncleaned.isEmpty { scheduleCleaning(after: cleaningIdle) }
    }

    /// `clean`, or how many cleanings were tried; nothing for a database of an older version.
    private func stateFile(_ name: String) -> URL {
        FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("pam-database-state", isDirectory: true).appendingPathComponent(name)
    }

    private func readState(_ name: String) -> String {
        (try? String(contentsOf: stateFile(name), encoding: .utf8)) ?? ""
    }

    private func writeState(_ name: String, _ state: String) {
        let file = stateFile(name)
        try? FileManager.default.createDirectory(at: file.deletingLastPathComponent(), withIntermediateDirectories: true)
        try? Data(state.utf8).write(to: file, options: .atomic)
    }

    private func execute(_ database: OpaquePointer, _ sql: String) throws {
        guard sqlite3_exec(database, sql, nil, nil, nil) == SQLITE_OK else {
            throw SQLiteError(String(cString: sqlite3_errmsg(database)))
        }
    }

    /// Cached statement for [sql] (reset and unbound), preparing it on a miss.
    /// Callers reset it after use instead of finalizing it.
    private func prepare(_ database: OpaquePointer, _ sql: String, cache name: String) throws -> OpaquePointer {
        let cache = statements[name] ?? SQLiteStatementCache()
        statements[name] = cache
        if let cached = cache.take(sql) {
            sqlite3_reset(cached)
            sqlite3_clear_bindings(cached)
            return cached
        }
        let statement = try prepare(database, sql)
        cache.put(sql, statement)
        return statement
    }

    private func prepare(_ database: OpaquePointer, _ sql: String) throws -> OpaquePointer {
        var statement: OpaquePointer?
        guard sqlite3_prepare_v2(database, sql, -1, &statement, nil) == SQLITE_OK,
              let statement else {
            throw SQLiteError(String(cString: sqlite3_errmsg(database)))
        }
        return statement
    }

    private func decodeArguments(_ json: String) throws -> [Any] {
        let value = try JSONSerialization.jsonObject(with: Data(json.utf8))
        guard let arguments = value as? [Any] else {
            throw SQLiteError("SQLite arguments must be an array")
        }
        return arguments
    }

    private func decodeArgumentSets(_ json: String) throws -> [[Any]] {
        let value = try JSONSerialization.jsonObject(with: Data(json.utf8))
        guard let argumentSets = value as? [[Any]],
              (1...10_000).contains(argumentSets.count) else {
            throw SQLiteError("SQLite executeMany requires between 1 and 10000 argument sets")
        }
        return argumentSets
    }

    private func executeMany(
        _ database: OpaquePointer,
        _ sql: String,
        _ argumentSets: [[Any]],
        cache name: String
    ) throws {
        let statement = try prepare(database, sql, cache: name)
        defer { sqlite3_reset(statement) }
        try execute(database, "BEGIN IMMEDIATE")
        do {
            for arguments in argumentSets {
                sqlite3_reset(statement)
                sqlite3_clear_bindings(statement)
                try bind(arguments, to: statement)
                guard sqlite3_step(statement) == SQLITE_DONE else {
                    throw SQLiteError(String(cString: sqlite3_errmsg(database)))
                }
            }
            try execute(database, "COMMIT")
        } catch {
            try? execute(database, "ROLLBACK")
            throw error
        }
    }

    private func decodeStatements(_ json: String) throws -> [(String, [[Any]])] {
        let value = try JSONSerialization.jsonObject(with: Data(json.utf8))
        guard let rawStatements = value as? [[String: Any]],
              (1...10_000).contains(rawStatements.count) else {
            throw SQLiteError("SQLite transaction requires between 1 and 10000 statements")
        }
        return try rawStatements.map { raw in
            guard let sql = raw["sql"] as? String,
                  !sql.isEmpty,
                  sql.utf8.count <= 1_048_576 else {
                throw SQLiteError("Invalid SQLite transaction statement")
            }
            if let argumentSets = raw["argumentSets"] as? [[Any]],
               (1...10_000).contains(argumentSets.count) {
                return (sql, argumentSets)
            }
            guard let arguments = raw["arguments"] as? [Any] else {
                throw SQLiteError("Invalid SQLite transaction arguments")
            }
            return (sql, [arguments])
        }
    }

    private func executeTransaction(
        _ database: OpaquePointer,
        _ statements: [(String, [[Any]])],
        cache name: String
    ) throws {
        try execute(database, "BEGIN IMMEDIATE")
        do {
            for (sql, argumentSets) in statements {
                let statement = try prepare(database, sql, cache: name)
                defer { sqlite3_reset(statement) }
                for arguments in argumentSets {
                    sqlite3_reset(statement)
                    sqlite3_clear_bindings(statement)
                    try bind(arguments, to: statement)
                    guard sqlite3_step(statement) == SQLITE_DONE else {
                        throw SQLiteError(String(cString: sqlite3_errmsg(database)))
                    }
                }
            }
            try execute(database, "COMMIT")
        } catch {
            try? execute(database, "ROLLBACK")
            throw error
        }
    }

    private func bind(_ arguments: [Any], to statement: OpaquePointer) throws {
        for (offset, value) in arguments.enumerated() {
            let index = Int32(offset + 1)
            let result: Int32
            switch value {
            case is NSNull:
                result = sqlite3_bind_null(statement, index)
            case let value as Bool:
                result = sqlite3_bind_int64(statement, index, value ? 1 : 0)
            case let value as NSNumber:
                result = sqlite3_bind_double(statement, index, value.doubleValue)
            case let value as String:
                result = sqlite3_bind_text(statement, index, value, -1, SQLITE_TRANSIENT)
            default:
                throw SQLiteError("SQLite arguments must be scalar")
            }
            guard result == SQLITE_OK else { throw SQLiteError("Unable to bind SQLite argument") }
        }
    }

    private func query(
        _ database: OpaquePointer,
        _ sql: String,
        _ arguments: [Any],
        cache name: String
    ) throws -> [[String: Any]] {
        let statement = try prepare(database, sql, cache: name)
        // Reset releases the read snapshot (WAL) as soon as rows are copied.
        defer { sqlite3_reset(statement) }
        try bind(arguments, to: statement)
        var rows: [[String: Any]] = []
        while sqlite3_step(statement) == SQLITE_ROW {
            guard rows.count < 1_000 else {
                throw SQLiteError("SQLite query exceeded the 1000-row bridge limit; paginate the query")
            }
            guard sqlite3_column_count(statement) <= 256 else {
                throw SQLiteError("SQLite query exceeded the 256-column bridge limit")
            }
            var row: [String: Any] = [:]
            for index in 0..<sqlite3_column_count(statement) {
                let name = String(cString: sqlite3_column_name(statement, index))
                switch sqlite3_column_type(statement, index) {
                case SQLITE_INTEGER:
                    row[name] = sqlite3_column_int64(statement, index)
                case SQLITE_FLOAT:
                    row[name] = sqlite3_column_double(statement, index)
                case SQLITE_TEXT:
                    row[name] = String(cString: sqlite3_column_text(statement, index))
                case SQLITE_BLOB:
                    let count = Int(sqlite3_column_bytes(statement, index))
                    let bytes = sqlite3_column_blob(statement, index)
                    row[name] = bytes.map { Data(bytes: $0, count: count).base64EncodedString() } ?? ""
                default:
                    row[name] = NSNull()
                }
            }
            rows.append(row)
        }
        return rows
    }

    func close() {
        lock.lock()
        if let cleaning { sqlite3_interrupt(cleaning) }
        lock.unlock()
        queue.sync {
            uncleaned.removeAll()
            statements.values.forEach { $0.finalizeAll() }
            statements.removeAll()
            databases.values.forEach { database in
                _ = sqlite3_close(database)
            }
            databases.removeAll()
        }
    }
}

private struct SQLiteError: LocalizedError {
    let message: String
    init(_ message: String) { self.message = message }
    var errorDescription: String? { message }
}

private let SQLITE_TRANSIENT = unsafeBitCast(-1, to: sqlite3_destructor_type.self)

/// LRU of compiled statements keyed by SQL text. Large one-off statements
/// (> 16 KiB, e.g. generated multi-row inserts) are not cached.
final class SQLiteStatementCache {
    static let capacity = 32
    static let maxSqlBytes = 16 * 1_024
    private var entries: [String: OpaquePointer] = [:]
    private var order: [String] = []
    private var transient: Set<OpaquePointer> = []

    /// Returns the cached statement and marks it most recently used.
    func take(_ sql: String) -> OpaquePointer? {
        guard let statement = entries[sql] else { return nil }
        if let index = order.firstIndex(of: sql) { order.remove(at: index) }
        order.append(sql)
        return statement
    }

    func put(_ sql: String, _ statement: OpaquePointer) {
        guard sql.utf8.count <= Self.maxSqlBytes else {
            // Finalize the previous oversized one-off before keeping this one.
            transient.forEach { sqlite3_finalize($0) }
            transient = [statement]
            return
        }
        entries[sql] = statement
        order.append(sql)
        while order.count > Self.capacity {
            let evicted = order.removeFirst()
            if let old = entries.removeValue(forKey: evicted) { sqlite3_finalize(old) }
        }
    }

    var count: Int { entries.count }

    func finalizeAll() {
        entries.values.forEach { sqlite3_finalize($0) }
        transient.forEach { sqlite3_finalize($0) }
        entries.removeAll()
        order.removeAll()
        transient.removeAll()
    }
}
