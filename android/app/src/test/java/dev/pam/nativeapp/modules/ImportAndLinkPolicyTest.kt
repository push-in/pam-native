package dev.pam.nativeapp.modules

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class ImportAndLinkPolicyTest {
    private val app = "com.example.app"

    @Test fun importsContentUrisOfOtherAppsOnly() {
        val providers = mutableListOf<String>()
        val refusal = { scheme: String?, authority: String? ->
            importRefusal(scheme, authority, app) { authority ->
                providers += authority
                authority == "provider.registered.by.app"
            }
        }

        assertNull(refusal("content", "com.android.providers.media.documents"))
        assertNull(refusal("content", "media"))
        assertNull(refusal("content", "com.example.application.files"))
        assertEquals(listOf("com.android.providers.media.documents", "media", "com.example.application.files"), providers)

        for (scheme in listOf(null, "", "file", "FILE", "Content", "https", "android.resource")) {
            assertEquals(scheme.toString(), "Only content URIs can be imported", refusal(scheme, "media"))
        }
        for (authority in listOf(null, "", " ", "10@")) {
            assertEquals(authority.toString(), "The content URI has no authority", refusal("content", authority))
        }
        for (authority in listOf(
            "com.example.app",
            "com.example.app.pam.files",
            "COM.EXAMPLE.APP.pam.files",
            "10@com.example.app.pam.files",
            "com.example.app.androidx-startup",
            "provider.registered.by.app",
        )) {
            assertEquals(authority, "Files of this app cannot be imported through a content URI", refusal("content", authority))
        }
    }

    @Test fun onlyDeclaredLinksReachPhp() {
        val looked = mutableListOf<String>()
        val declared = { url: String? ->
            PamDeepLinks.declared(url) { candidate ->
                looked += candidate
                candidate.startsWith("myapp://") || candidate.startsWith("https://example.com/")
            }
        }

        assertEquals("myapp://orders/7", declared("  myapp://orders/7 "))
        assertEquals("https://example.com/orders/7", declared("https://example.com/orders/7"))
        assertNull(declared("evil://orders/7"))
        assertNull(declared("https://attacker.test/orders/7"))
        assertNull(declared("javascript:alert(1)"))
        assertNull(declared(null))
        assertNull(declared("   "))
        assertNull(declared("myapp://" + "a".repeat(8_192)))
        assertEquals(
            listOf("myapp://orders/7", "https://example.com/orders/7", "evil://orders/7", "https://attacker.test/orders/7", "javascript:alert(1)"),
            looked,
        )
    }
}
