package dev.pam.nativeapp.modules

import android.Manifest
import dev.pam.nativeapp.modules.PermissionsModule.Companion.KIND_BLUETOOTH_CONNECT
import dev.pam.nativeapp.modules.PermissionsModule.Companion.KIND_CAMERA
import dev.pam.nativeapp.modules.PermissionsModule.Companion.KIND_LOCATION
import dev.pam.nativeapp.modules.PermissionsModule.Companion.KIND_NOTIFICATIONS
import dev.pam.nativeapp.modules.PermissionsModule.Companion.KIND_PHOTOS
import dev.pam.nativeapp.modules.PermissionsModule.Companion.STATUS_BLOCKED
import dev.pam.nativeapp.modules.PermissionsModule.Companion.STATUS_DENIED
import dev.pam.nativeapp.modules.PermissionsModule.Companion.STATUS_GRANTED
import dev.pam.nativeapp.modules.PermissionsModule.Companion.STATUS_LIMITED
import dev.pam.nativeapp.modules.PermissionsModule.Companion.declaredRuntimePermissions
import dev.pam.nativeapp.modules.PermissionsModule.Companion.missingDeclarationMessage
import dev.pam.nativeapp.modules.PermissionsModule.Companion.photosStatus
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Requests ask only for what the merged manifest declares (board #360). */
class PermissionDeclarationTest {
    private val coarse = Manifest.permission.ACCESS_COARSE_LOCATION
    private val fine = Manifest.permission.ACCESS_FINE_LOCATION
    private val images = Manifest.permission.READ_MEDIA_IMAGES
    private val video = Manifest.permission.READ_MEDIA_VIDEO
    private val selected = Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED
    private val storage = Manifest.permission.READ_EXTERNAL_STORAGE

    @Test
    fun approximateLocationAloneIsAskedWithoutPreciseLocation() {
        // pam-native-location 0.2.0 declares only the approximate location.
        assertEquals(listOf(coarse), declaredRuntimePermissions(KIND_LOCATION, 34, setOf(coarse, "android.permission.INTERNET")))
        assertEquals(listOf(fine, coarse), declaredRuntimePermissions(KIND_LOCATION, 34, setOf(coarse, fine)))
        assertNull("no location line: unavailable, nothing requested", declaredRuntimePermissions(KIND_LOCATION, 34, emptySet()))
    }

    @Test
    fun photosWithoutMediaLinesAreUnavailable() {
        // pam-native-media 0.8.0 no longer declares them: the app does (#364).
        assertNull(declaredRuntimePermissions(KIND_PHOTOS, 34, setOf(Manifest.permission.CAMERA)))
        assertNull(declaredRuntimePermissions(KIND_PHOTOS, 33, emptySet()))
        // READ_EXTERNAL_STORAGE capped at API 32 is not a 13+ media permission
        assertNull(declaredRuntimePermissions(KIND_PHOTOS, 34, setOf(storage)))
        assertEquals(listOf(storage), declaredRuntimePermissions(KIND_PHOTOS, 30, setOf(storage, images)))
        assertEquals(listOf(images, selected), declaredRuntimePermissions(KIND_PHOTOS, 34, setOf(images, selected)))
    }

    @Test
    fun kindsWithoutARuntimePermissionOnThisReleaseStayAvailable() {
        assertEquals(emptyList<String>(), declaredRuntimePermissions(KIND_NOTIFICATIONS, 32, emptySet()))
        assertNull(declaredRuntimePermissions(KIND_NOTIFICATIONS, 33, emptySet()))
        assertEquals(emptyList<String>(), declaredRuntimePermissions(KIND_BLUETOOTH_CONNECT, 30, emptySet()))
        assertEquals(listOf(Manifest.permission.CAMERA), declaredRuntimePermissions(KIND_CAMERA, 34, setOf(Manifest.permission.CAMERA)))
        assertNull(declaredRuntimePermissions(KIND_CAMERA, 34, emptySet()))
    }

    @Test
    fun photosAreGrantedWhenEveryDeclaredLibraryPermissionIs() {
        assertEquals(
            "an images-only app with images granted has the whole library it asked for",
            STATUS_GRANTED,
            photosStatus(34, listOf(images), setOf(images), canAskAgain = true),
        )
        assertEquals(STATUS_GRANTED, photosStatus(34, listOf(images, video, selected), setOf(images, video), true))
        assertEquals(
            "Android 14 partial access",
            STATUS_LIMITED,
            photosStatus(34, listOf(images, video, selected), setOf(selected), true),
        )
        assertEquals(STATUS_LIMITED, photosStatus(33, listOf(images, video), setOf(images), true))
        assertEquals(STATUS_DENIED, photosStatus(34, listOf(images, video, selected), emptySet(), true))
        assertEquals(STATUS_BLOCKED, photosStatus(34, listOf(images, video, selected), emptySet(), false))
        assertEquals(STATUS_GRANTED, photosStatus(30, listOf(storage), setOf(storage), false))
    }

    @Test
    fun theUnavailableMessageNamesTheMissingManifestLines() {
        val message = missingDeclarationMessage(KIND_PHOTOS, 34)
        assertTrue(message, message.startsWith("PermissionKind::Photos is unavailable"))
        for (line in listOf(images, video, selected)) {
            assertTrue(message, message.contains("\"$line\""))
        }
        assertTrue(message, message.contains("android.permissions in pam-native.json"))
        val location = missingDeclarationMessage(KIND_LOCATION, 34)
        assertTrue(location, location.contains("PermissionKind::LocationWhenInUse") && location.contains("\"$coarse\""))
    }
}
