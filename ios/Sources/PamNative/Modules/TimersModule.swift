import Foundation

/// PHP timers (`Timers::timeout` / `interval`).
///
/// Timers fire on a serial queue owned by the module, not on the main queue:
/// the main thread spends most of a state stream drawing frames, so a
/// main-queue timer armed for 8 ms waited for the frame to finish (board
/// #730/#797). Completing a timer only hands a result to the PHP worker;
/// mounting stays on the main thread.
///
/// Each timer is a one-shot `DispatchSourceTimer`. Nothing is scheduled while
/// no timer is pending, so an idle app has nothing woken by this module.
final class TimersModule: NativeModule, ClosableNativeModule, @unchecked Sendable {
    static let queueLabel = "dev.pam.native.timers"

    private let queue: DispatchQueue
    private let lock = NSLock()
    private var closed = false
    private var nextToken: UInt64 = 0
    private var armed: [UInt64: Armed] = [:]
    private var tokensByTimer: [Int64: UInt64] = [:]

    private struct Armed {
        let timer: Int64?
        let source: DispatchSourceTimer
        let completion: ModuleCompletion
    }

    init(queue: DispatchQueue = DispatchQueue(label: TimersModule.queueLabel, qos: .userInteractive)) {
        self.queue = queue
    }

    func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        guard method == "after" || method == "cancel" else {
            completion(.failure, Data("Unknown timers method \(method)".utf8))
            return
        }
        let values: [String: WireValue]
        do {
            values = try WireMap.decode(payload)
        } catch {
            completion(.failure, Data(error.localizedDescription.utf8))
            return
        }
        var timer: Int64?
        if case let .integer(value)? = values["timer"] { timer = value }

        if method == "cancel" {
            guard let timer else {
                completion(.failure, Data("Timer id is required".utf8))
                return
            }
            if let cancelled = take(timer: timer) {
                cancelled.source.cancel()
                cancelled.completion(.failure, Data("Timer cancelled".utf8))
            }
            completion(.success, Data())
            return
        }

        var milliseconds: Int64 = 0
        if case let .integer(value)? = values["milliseconds"] {
            milliseconds = min(max(value, 0), 86_400_000)
        }
        arm(timer: timer, milliseconds: milliseconds, completion: completion)
    }

    /// Timers armed and not yet fired or cancelled.
    var pendingCount: Int {
        lock.lock()
        defer { lock.unlock() }
        return armed.count
    }

    func close() {
        lock.lock()
        guard !closed else {
            lock.unlock()
            return
        }
        closed = true
        let sources = armed.values.map(\.source)
        armed.removeAll()
        tokensByTimer.removeAll()
        lock.unlock()
        sources.forEach { $0.cancel() }
    }

    private func arm(timer: Int64?, milliseconds: Int64, completion: @escaping ModuleCompletion) {
        lock.lock()
        if closed {
            lock.unlock()
            completion(.failure, Data("Timers module is closed".utf8))
            return
        }
        // Created only once it will be resumed: libdispatch traps on releasing a never-resumed source.
        let source = DispatchSource.makeTimerSource(queue: queue)
        nextToken &+= 1
        let token = nextToken
        var replaced: Armed?
        if let timer, let previous = tokensByTimer[timer] {
            replaced = armed.removeValue(forKey: previous)
        }
        armed[token] = Armed(timer: timer, source: source, completion: completion)
        if let timer { tokensByTimer[timer] = token }
        lock.unlock()

        // Re-arming an id drops the earlier timer, as on Android.
        replaced?.source.cancel()
        source.setEventHandler { [weak self] in
            self?.fire(token)
        }
        source.schedule(deadline: .now() + .milliseconds(Int(milliseconds)), leeway: .milliseconds(1))
        source.resume()
    }

    private func fire(_ token: UInt64) {
        lock.lock()
        guard !closed, let fired = armed.removeValue(forKey: token) else {
            lock.unlock()
            return
        }
        if let timer = fired.timer, tokensByTimer[timer] == token {
            tokensByTimer.removeValue(forKey: timer)
        }
        lock.unlock()
        fired.source.cancel()
        fired.completion(.success, Data())
    }

    private func take(timer: Int64) -> Armed? {
        lock.lock()
        defer { lock.unlock() }
        guard let token = tokensByTimer.removeValue(forKey: timer) else { return nil }
        return armed.removeValue(forKey: token)
    }
}
