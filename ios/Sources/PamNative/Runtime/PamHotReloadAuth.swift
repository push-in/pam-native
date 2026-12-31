import CryptoKit
import Foundation

/// The `pam ios:dev` session token, which the CLI writes into this app's
/// data container (`Library/Application Support/pam-dev/token`, the CLI's
/// `DevToken`). It never leaves the app: each request is signed with
/// `X-Pam-Dev-Auth: <nonce>.<HMAC-SHA256(token, "client:" + nonce + "\n" + METHOD + " " + request-target)>`
/// and an answer is used only with `X-Pam-Dev-Proof: <HMAC-SHA256(token, "server:" + nonce)>`,
/// so whatever else listens on the port while `pam ios:dev` is down cannot
/// make this app load its code, and a captured header is good for no other
/// route or query.
struct PamHotReloadAuth {
    static let authHeader = "X-Pam-Dev-Auth"
    static let proofHeader = "X-Pam-Dev-Proof"

    private let key: SymmetricKey

    init?(hex: String) {
        let text = hex.trimmingCharacters(in: .whitespacesAndNewlines)
        guard text.utf8.count == 64, text.utf8.allSatisfy({ (48...57).contains($0) || (97...102).contains($0) }),
              let bytes = Self.bytes(hex: text) else { return nil }
        key = SymmetricKey(data: bytes)
    }

    /// `Library/Application Support/pam-dev/token` of this app.
    static var tokenFile: URL? {
        FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask).first?
            .appendingPathComponent("pam-dev/token", isDirectory: false)
    }

    /// The token in `file`, or nil while there is none or it is malformed.
    static func read(_ file: URL?) -> PamHotReloadAuth? {
        guard let file,
              let attributes = try? FileManager.default.attributesOfItem(atPath: file.path),
              let size = attributes[.size] as? NSNumber, (1...256).contains(size.intValue),
              let data = try? Data(contentsOf: file) else { return nil }
        return PamHotReloadAuth(hex: String(decoding: data, as: UTF8.self))
    }

    /// 16 random bytes as 32 lowercase hex digits.
    static func nonce() -> String {
        var generator = SystemRandomNumberGenerator()
        return (0..<16).map { _ in String(format: "%02x", UInt8.random(in: 0...255, using: &generator)) }.joined()
    }

    /// The request header value for `method` on `target`, the request-target
    /// (path and query) the request is sent with.
    func sign(_ nonce: String, method: String, target: String) -> String {
        let message = Data("client:\(nonce)\n\(method) \(target)".utf8)
        return "\(nonce).\(Self.hex(Data(HMAC<SHA256>.authenticationCode(for: message, using: key))))"
    }

    /// Signs `request` (its URL and method must be set) for `nonce`.
    func sign(_ request: inout URLRequest, nonce: String) {
        guard let url = request.url else { return }
        request.setValue(sign(nonce, method: request.httpMethod ?? "GET", target: Self.target(of: url)), forHTTPHeaderField: Self.authHeader)
    }

    /// The request-target URLSession sends for `url`: the percent-encoded
    /// path ("/" when empty) and query.
    static func target(of url: URL) -> String {
        guard let components = URLComponents(url: url, resolvingAgainstBaseURL: true) else { return url.path.isEmpty ? "/" : url.path }
        let path = components.percentEncodedPath.isEmpty ? "/" : components.percentEncodedPath
        return components.percentEncodedQuery.map { "\(path)?\($0)" } ?? path
    }

    /// The proof the session's server sends for `nonce` (the test server uses it).
    func proof(_ nonce: String) -> String {
        Self.hex(Data(HMAC<SHA256>.authenticationCode(for: Data("server:\(nonce)".utf8), using: key)))
    }

    /// Whether `proof` is this session's answer to `nonce`; constant time.
    func proves(_ nonce: String, proof: String?) -> Bool {
        guard let proof, proof.utf8.count == 64, let code = Self.bytes(hex: proof), Self.hex(code) == proof else { return false }
        return HMAC<SHA256>.isValidAuthenticationCode(code, authenticating: Data("server:\(nonce)".utf8), using: key)
    }

    private static func hex(_ data: Data) -> String {
        data.map { String(format: "%02x", $0) }.joined()
    }

    /// Lowercase or uppercase hex digits, two per byte; nil otherwise.
    private static func bytes(hex: String) -> Data? {
        let digits = Array(hex.utf8)
        guard digits.count % 2 == 0 else { return nil }
        var data = Data(capacity: digits.count / 2)
        for index in stride(from: 0, to: digits.count, by: 2) {
            guard let high = nibble(digits[index]), let low = nibble(digits[index + 1]) else { return nil }
            data.append(high << 4 | low)
        }
        return data
    }

    private static func nibble(_ digit: UInt8) -> UInt8? {
        switch digit {
        case 48...57: return digit - 48
        case 97...102: return digit - 87
        case 65...70: return digit - 55
        default: return nil
        }
    }
}
