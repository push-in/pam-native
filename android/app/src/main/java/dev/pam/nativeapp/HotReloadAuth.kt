package dev.pam.nativeapp

import java.io.File
import java.net.URL
import java.security.MessageDigest
import java.security.SecureRandom
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

/**
 * The `pam dev` session token, which the CLI writes into this app's files
 * with `adb shell run-as` (the CLI's `DevToken`). It never leaves the app:
 * each request is signed with
 * `X-Pam-Dev-Auth: <nonce>.<HMAC-SHA256(token, "client:" + nonce + "\n" + METHOD + " " + request-target)>`
 * and an answer is used only with `X-Pam-Dev-Proof: <HMAC-SHA256(token, "server:" + nonce)>`,
 * so whatever else listens on the port (another app while `pam dev` is down)
 * cannot make this app load its code, and a captured header is good for no
 * other route or query.
 */
internal class HotReloadAuth private constructor(private val key: ByteArray) {
    /**
     * The request header value for [method] on [target], the request-target
     * the connection sends (path and query); [nonce] is 32 lowercase hex digits.
     */
    fun sign(nonce: String, method: String, target: String): String = "$nonce.${hmacHex("client:$nonce\n$method $target")}"

    /** Whether [proof] is this session's answer to [nonce]; constant time. */
    fun proves(nonce: String, proof: String?): Boolean =
        proof != null && MessageDigest.isEqual(hmacHex("server:$nonce").toByteArray(Charsets.US_ASCII), proof.toByteArray(Charsets.US_ASCII))

    private fun hmacHex(message: String): String {
        val mac = Mac.getInstance("HmacSHA256")
        mac.init(SecretKeySpec(key, "HmacSHA256"))
        return mac.doFinal(message.toByteArray(Charsets.US_ASCII)).joinToString("") { "%02x".format(it) }
    }

    internal companion object {
        const val AUTH_HEADER = "X-Pam-Dev-Auth"
        const val PROOF_HEADER = "X-Pam-Dev-Proof"
        private val TOKEN = Regex("[0-9a-f]{64}")
        private val random = SecureRandom()

        /** `files/pam-dev/token`, where the CLI's `DevToken::ANDROID_FILE` puts it. */
        fun tokenFile(filesDir: File): File = File(filesDir, "pam-dev/token")

        /** The token in [file], or null while there is none or it is malformed. */
        fun read(file: File): HotReloadAuth? {
            val text = runCatching { if (file.length() in 1..256) file.readText(Charsets.US_ASCII).trim() else null }.getOrNull()
                ?: return null
            if (!TOKEN.matches(text)) return null
            return HotReloadAuth(ByteArray(32) { index -> text.substring(index * 2, index * 2 + 2).toInt(16).toByte() })
        }

        fun nonce(): String = ByteArray(16).also(random::nextBytes).joinToString("") { "%02x".format(it) }

        /** The request-target HttpURLConnection sends for [url]: path and query, "/" for an empty path. */
        fun target(url: URL): String = url.file.ifEmpty { "/" }
    }
}
