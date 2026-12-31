package dev.pam.nativeapp

import java.io.File
import java.net.HttpURLConnection
import java.net.InetAddress
import java.net.ServerSocket
import java.net.URL
import java.nio.file.Files
import java.util.concurrent.atomic.AtomicReference
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Board #112: the app signs with the `pam dev` session token and uses only answers that prove it. */
class HotReloadAuthTest {
    private val nonce = "1".repeat(32)

    private fun tokenIn(text: String?): File {
        val files = Files.createTempDirectory("pam-dev-auth").toFile()
        if (text != null) {
            HotReloadAuth.tokenFile(files).apply { parentFile!!.mkdirs() }.writeText(text)
        }
        return HotReloadAuth.tokenFile(files)
    }

    @Test
    fun signaturesAndProofsMatchTheCli() {
        // Vectors from the CLI's DevToken::authFor()/proofFor() for token "ab" * 32.
        val auth = HotReloadAuth.read(tokenIn("ab".repeat(32) + "\n"))!!
        assertEquals("$nonce.bd7530345087840aede475ebc48efb70c5b6465286ac73171b21417ccc41a276", auth.sign(nonce, "GET", "/status"))
        assertEquals("$nonce.783ab0c7c063463135b659097a3f44851b0705647c598e08d107e07a2870c301", auth.sign(nonce, "GET", "/status?version=&wait=1"))
        assertTrue(auth.proves(nonce, "15f8241b33b4e9f2568928b890fa1993f1e9a0bc52aa1d3dda5b1debf87f9fdb"))
    }

    @Test
    fun answersWithoutTheProofAreRefused() {
        val auth = HotReloadAuth.read(tokenIn("ab".repeat(32)))!!
        val proof = "15f8241b33b4e9f2568928b890fa1993f1e9a0bc52aa1d3dda5b1debf87f9fdb"
        assertFalse("a server that took the port sends none", auth.proves(nonce, null))
        assertFalse(auth.proves(nonce, ""))
        assertFalse("the proof is bound to the nonce", auth.proves("2".repeat(32), proof))
        assertFalse("echoing the request signature is not a proof", auth.proves(nonce, auth.sign(nonce, "GET", "/status").substringAfter('.')))
        assertFalse(auth.proves(nonce, proof.uppercase()))
        val other = HotReloadAuth.read(tokenIn("cd".repeat(32)))!!
        assertFalse("another session's server", other.proves(nonce, proof))
    }

    @Test
    fun aSignatureCoversTheMethodAndTheWholeTarget() {
        val auth = HotReloadAuth.read(tokenIn("ab".repeat(32)))!!
        val signature = auth.sign(nonce, "GET", "/manifest?version=a")
        assertNotEquals(signature, auth.sign(nonce, "GET", "/manifest?version=b"))
        assertNotEquals(signature, auth.sign(nonce, "POST", "/manifest?version=a"))
        assertNotEquals(signature, auth.sign(nonce, "GET", "/status"))
    }

    @Test
    fun theSignedTargetIsTheOneHttpUrlConnectionSends() {
        ServerSocket(0, 1, InetAddress.getLoopbackAddress()).use { server ->
            val url = URL("http://127.0.0.1:${server.localPort}/status?version=${"f".repeat(64)}&wait=1&delta=1")
            val requestLine = AtomicReference<String>()
            val answer = Thread {
                server.accept().use { socket ->
                    requestLine.set(socket.getInputStream().bufferedReader(Charsets.US_ASCII).readLine())
                    socket.getOutputStream().write("HTTP/1.1 204 No Content\r\nContent-Length: 0\r\nConnection: close\r\n\r\n".toByteArray())
                }
            }.apply { start() }
            val connection = url.openConnection() as HttpURLConnection
            connection.requestMethod = "GET"
            assertEquals(204, connection.responseCode)
            connection.disconnect()
            answer.join(5_000)
            assertEquals("GET ${HotReloadAuth.target(connection.url)} HTTP/1.1", requestLine.get())
        }
        assertEquals("/", HotReloadAuth.target(URL("http://127.0.0.1:39100")))
    }

    @Test
    fun aMissingOrMalformedTokenMeansWaiting() {
        assertNull(HotReloadAuth.read(tokenIn(null)))
        assertNull(HotReloadAuth.read(tokenIn("")))
        assertNull(HotReloadAuth.read(tokenIn("ab".repeat(31))))
        assertNull(HotReloadAuth.read(tokenIn("AB".repeat(32))))
        assertNull(HotReloadAuth.read(tokenIn("ab".repeat(32) + "x".repeat(300))))
    }

    @Test
    fun noncesAreFreshHex() {
        val first = HotReloadAuth.nonce()
        assertTrue(Regex("[0-9a-f]{32}").matches(first))
        assertNotEquals(first, HotReloadAuth.nonce())
    }
}
