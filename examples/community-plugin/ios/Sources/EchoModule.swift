import Foundation
import PamNative

public final class EchoModule: NativeModule {
    public init() {}

    public func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        switch method {
        case "echo":
            completion(.success, payload)
        case "timestamp":
            let milliseconds = Int64((Date().timeIntervalSince1970 * 1000).rounded())
            do {
                completion(.success, try WireMap.encode(["milliseconds": .integer(milliseconds)]))
            } catch {
                completion(.failure, Data("\(error)".utf8))
            }
        default:
            completion(.failure, Data("Unknown method \(method)".utf8))
        }
    }
}
