package dev.pam.nativeapp

import java.io.File
import java.nio.file.Files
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
        assertEquals("$nonce.4bbc3521b7c11e58161a9bffe0ed26dedbd54cb61d9d1e7d2b6d8ca951cdd490", auth.sign(nonce))
        assertTrue(auth.proves(nonce, "15f8241b33b4e9f2568928b890fa1993f1e9a0bc52aa1d3dda5b1debf87f9fdb"))
    }

    @Test
    fun answersWithoutTheProofAreRefused() {
        val auth = HotReloadAuth.read(tokenIn("ab".repeat(32)))!!
        val proof = "15f8241b33b4e9f2568928b890fa1993f1e9a0bc52aa1d3dda5b1debf87f9fdb"
        assertFalse("a server that took the port sends none", auth.proves(nonce, null))
        assertFalse(auth.proves(nonce, ""))
        assertFalse("the proof is bound to the nonce", auth.proves("2".repeat(32), proof))
        assertFalse("echoing the request signature is not a proof", auth.proves(nonce, auth.sign(nonce).substringAfter('.')))
        assertFalse(auth.proves(nonce, proof.uppercase()))
        val other = HotReloadAuth.read(tokenIn("cd".repeat(32)))!!
        assertFalse("another session's server", other.proves(nonce, proof))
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
