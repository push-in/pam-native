package dev.pam.nativeapp.modules

import android.Manifest
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Settings
import android.util.Log
import androidx.core.app.NotificationManagerCompat
import dev.pam.nativeapp.PamActivity
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue

internal class PermissionsModule(private val activity: PamActivity) : NativeModule {
    private val history = activity.getSharedPreferences("pam-permissions", 0)

    override fun invoke(method: String, payload: ByteArray, completion: ModuleCompletion) {
        runCatching {
            when (method) {
                "status" -> result(kind(payload), completion)
                "request" -> request(kind(payload), completion)
                "shouldShowRationale" -> shouldShowRationale(kind(payload), completion)
                "openSettings" -> {
                    activity.startActivity(
                        Intent(
                            Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                            Uri.fromParts("package", activity.packageName, null),
                        ),
                    )
                    completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
                }
                else -> error("Unknown permissions method $method")
            }
        }.onFailure { completion.failure(it.message ?: "Permission operation failed") }
    }

    private fun shouldShowRationale(kind: Int, completion: ModuleCompletion) {
        val permissions = PermissionRationalePermissions.forKind(kind, Build.VERSION.SDK_INT)
        val show = permissions.any { activity.checkSelfPermission(it) != PackageManager.PERMISSION_GRANTED } &&
            permissions.any(activity::shouldShowRequestPermissionRationale)
        completion.complete(
            ModuleResultStatus.SUCCESS,
            WireMap.encode(mapOf("show" to WireValue.Flag(show))),
        )
    }

    private fun request(kind: Int, completion: ModuleCompletion) {
        if (kind == KIND_FULL_SCREEN_INTENT) {
            requestFullScreenIntent(completion)
            return
        }
        // Only what the merged manifest declares: Android denies an undeclared
        // permission without a dialog, and the denial lands in the system log.
        val permissions = declaredRuntimePermissions(kind, Build.VERSION.SDK_INT, declaredPermissions())
        if (permissions == null) {
            unavailable(kind, completion)
            return
        }
        if (kind == KIND_PHOTOS) {
            history.edit().putBoolean("photos", true).apply()
            activity.requestPamPermissions(permissions.toTypedArray()) {
                result(kind, completion)
            }
            return
        }
        if (kind == KIND_LOCATION) {
            history.edit().putBoolean("location", true).apply()
            activity.requestPamPermissions(permissions.toTypedArray()) { result(kind, completion) }
            return
        }
        val permission = permission(kind)
        if (permission == null) {
            result(kind, completion)
            return
        }
        history.edit().putBoolean(permission, true).apply()
        activity.requestPamPermission(permission) { result(kind, completion) }
    }

    private fun unavailable(kind: Int, completion: ModuleCompletion) {
        Log.w(TAG, missingDeclarationMessage(kind, Build.VERSION.SDK_INT))
        completion.decision(STATUS_UNAVAILABLE, false)
    }

    private fun result(kind: Int, completion: ModuleCompletion) {
        if (kind == KIND_FULL_SCREEN_INTENT) {
            fullScreenIntentResult(completion)
            return
        }
        val permissions = declaredRuntimePermissions(kind, Build.VERSION.SDK_INT, declaredPermissions())
        if (permissions == null) {
            completion.decision(STATUS_UNAVAILABLE, false) // request() logs the missing lines; status() may poll
            return
        }
        if (kind == KIND_PHOTOS) {
            photosResult(permissions, completion)
            return
        }
        if (kind == KIND_LOCATION) {
            val fine = activity.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) ==
                PackageManager.PERMISSION_GRANTED
            val coarse = activity.checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION) ==
                PackageManager.PERMISSION_GRANTED
            val asked = history.getBoolean("location", false)
            val canAskAgain = !asked ||
                activity.shouldShowRequestPermissionRationale(Manifest.permission.ACCESS_FINE_LOCATION) ||
                activity.shouldShowRequestPermissionRationale(Manifest.permission.ACCESS_COARSE_LOCATION)
            val status = when {
                fine -> STATUS_GRANTED
                coarse -> STATUS_LIMITED
                canAskAgain -> STATUS_DENIED
                else -> STATUS_BLOCKED
            }
            completion.decision(status, canAskAgain)
            return
        }
        val permission = permission(kind)
        val granted = permission == null ||
            activity.checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED
        val asked = permission != null && history.getBoolean(permission, false)
        val canAskAgain = permission != null &&
            (!asked || activity.shouldShowRequestPermissionRationale(permission))
        if (kind == KIND_NOTIFICATIONS) {
            val (status, again) = notificationPermissionDecision(
                runtimeGranted = granted,
                enabled = NotificationManagerCompat.from(activity).areNotificationsEnabled(),
                canAskAgain = canAskAgain,
            )
            completion.decision(status, again)
            return
        }
        val status = when {
            granted -> STATUS_GRANTED
            canAskAgain -> STATUS_DENIED
            else -> STATUS_BLOCKED
        }
        completion.decision(status, canAskAgain)
    }

    private fun requestFullScreenIntent(completion: ModuleCompletion) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.UPSIDE_DOWN_CAKE || canUseFullScreenIntent()) {
            fullScreenIntentResult(completion)
            return
        }
        history.edit().putBoolean("fullScreenIntent", true).apply()
        val settings = Intent(
            Settings.ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT,
            Uri.fromParts("package", activity.packageName, null),
        )
        activity.runOnUiThread {
            runCatching {
                activity.launchForResult(settings) { _, _ -> fullScreenIntentResult(completion) }
            }.onFailure { fullScreenIntentResult(completion) }
        }
    }

    private fun fullScreenIntentResult(completion: ModuleCompletion) {
        if (!declares(Manifest.permission.USE_FULL_SCREEN_INTENT)) {
            completion.decision(STATUS_BLOCKED, false)
            return
        }
        if (canUseFullScreenIntent()) {
            completion.decision(STATUS_GRANTED, false)
        } else {
            // Special app access is toggled in Settings, so it can always be requested again.
            completion.decision(STATUS_DENIED, true)
        }
    }

    private fun canUseFullScreenIntent(): Boolean =
        Build.VERSION.SDK_INT < Build.VERSION_CODES.UPSIDE_DOWN_CAKE ||
            activity.getSystemService(android.app.NotificationManager::class.java).canUseFullScreenIntent()

    private fun declares(permission: String): Boolean = declaredPermissions().contains(permission)

    /** The merged manifest's `<uses-permission>` entries that apply to this Android release. */
    private fun declaredPermissions(): Set<String> = runCatching {
        @Suppress("DEPRECATION")
        activity.packageManager.getPackageInfo(activity.packageName, PackageManager.GET_PERMISSIONS)
            .requestedPermissions.orEmpty().toSet()
    }.getOrDefault(emptySet())

    private fun photosResult(permissions: List<String>, completion: ModuleCompletion) {
        val granted = permissions.filterTo(mutableSetOf()) {
            activity.checkSelfPermission(it) == PackageManager.PERMISSION_GRANTED
        }
        val asked = history.getBoolean("photos", false)
        val canAskAgain = !asked || permissions.any(activity::shouldShowRequestPermissionRationale)
        completion.decision(photosStatus(Build.VERSION.SDK_INT, permissions, granted, canAskAgain), canAskAgain)
    }

    private fun permission(kind: Int): String? = when (kind) {
        KIND_CAMERA -> Manifest.permission.CAMERA
        KIND_MICROPHONE -> Manifest.permission.RECORD_AUDIO
        KIND_PHOTOS -> error("Photos use a versioned grouped permission request")
        KIND_NOTIFICATIONS ->
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                Manifest.permission.POST_NOTIFICATIONS
            } else {
                null
            }
        KIND_LOCATION -> error("Location uses a grouped permission request")
        KIND_CONTACTS -> Manifest.permission.READ_CONTACTS
        KIND_BLUETOOTH_CONNECT ->
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                Manifest.permission.BLUETOOTH_CONNECT
            } else {
                null
            }
        KIND_FULL_SCREEN_INTENT -> error("Full-screen intents use special app access")
        KIND_PHONE_STATE -> Manifest.permission.READ_PHONE_STATE
        else -> error("Unknown permission kind $kind")
    }

    private fun kind(payload: ByteArray): Int =
        ((WireMap.decode(payload)["kind"] as? WireValue.Integer)?.value
            ?: error("Missing permission kind")).toInt()

    private fun ModuleCompletion.failure(message: String) {
        complete(ModuleResultStatus.FAILURE, message.toByteArray())
    }

    private fun ModuleCompletion.decision(status: Int, canAskAgain: Boolean) {
        complete(
            ModuleResultStatus.SUCCESS,
            WireMap.encode(mapOf(
                "status" to WireValue.Integer(status.toLong()),
                "canAskAgain" to WireValue.Flag(canAskAgain),
            )),
        )
    }

    internal companion object {
        private const val TAG = "PamNativePermissions"

        /**
         * The runtime permissions a request for [kind] asks for: the kind's
         * permissions on this release ([sdk]) that the merged manifest
         * declares ([declared]). Empty when the kind needs no runtime
         * permission on this release (notifications below 13, Bluetooth below
         * 12); null when it needs some and the app declares none, so the kind
         * is Unavailable and nothing is requested. Location with only
         * ACCESS_COARSE_LOCATION declared asks for that one alone.
         */
        internal fun declaredRuntimePermissions(kind: Int, sdk: Int, declared: Set<String>): List<String>? {
            val runtime = PermissionRationalePermissions.forKind(kind, sdk)
            val permissions = runtime.filter(declared::contains)
            return if (runtime.isNotEmpty() && permissions.isEmpty()) null else permissions
        }

        /**
         * Photos are Granted when every declared full-library permission is:
         * READ_MEDIA_IMAGES and READ_MEDIA_VIDEO on 13+ (an app that declares
         * only images is Granted with images), READ_EXTERNAL_STORAGE before.
         * Some of them, or the partial READ_MEDIA_VISUAL_USER_SELECTED of 14+,
         * is Limited.
         */
        // Permission names are plain strings; the 13+ ones are used only when [sdk] is 13+.
        @android.annotation.SuppressLint("InlinedApi")
        internal fun photosStatus(sdk: Int, permissions: List<String>, granted: Set<String>, canAskAgain: Boolean): Int {
            val library = if (sdk >= Build.VERSION_CODES.TIRAMISU) {
                permissions.filter { it == Manifest.permission.READ_MEDIA_IMAGES || it == Manifest.permission.READ_MEDIA_VIDEO }
            } else {
                permissions
            }
            return when {
                library.isNotEmpty() && granted.containsAll(library) -> STATUS_GRANTED
                permissions.any(granted::contains) -> STATUS_LIMITED
                canAskAgain -> STATUS_DENIED
                else -> STATUS_BLOCKED
            }
        }

        internal fun missingDeclarationMessage(kind: Int, sdk: Int): String {
            val name = when (kind) {
                KIND_CAMERA -> "Camera"
                KIND_MICROPHONE -> "Microphone"
                KIND_PHOTOS -> "Photos"
                KIND_NOTIFICATIONS -> "Notifications"
                KIND_LOCATION -> "LocationWhenInUse"
                KIND_CONTACTS -> "Contacts"
                KIND_BLUETOOTH_CONNECT -> "BluetoothConnect"
                KIND_PHONE_STATE -> "PhoneState"
                else -> "kind $kind"
            }
            val lines = PermissionRationalePermissions.forKind(kind, sdk).joinToString(", ") { "\"$it\"" }
            return "PermissionKind::$name is unavailable: the app does not declare $lines. " +
                "Add the ones it uses to android.permissions in pam-native.json (or install the plugin that declares them)."
        }

        /**
         * Notifications are granted only while the app's notifications are on
         * in system settings. Below Android 13 there is no runtime permission
         * ([runtimeGranted] is true) and the switch lives only in Settings, so
         * "off" is BLOCKED with nothing to ask; on 13+ a granted
         * POST_NOTIFICATIONS with the switch turned off is BLOCKED too.
         */
        internal fun notificationPermissionDecision(
            runtimeGranted: Boolean,
            enabled: Boolean,
            canAskAgain: Boolean,
        ): Pair<Int, Boolean> = when {
            runtimeGranted && enabled -> STATUS_GRANTED to canAskAgain
            runtimeGranted -> STATUS_BLOCKED to false
            canAskAgain -> STATUS_DENIED to true
            else -> STATUS_BLOCKED to false
        }

        const val KIND_CAMERA = 1
        const val KIND_MICROPHONE = 2
        const val KIND_PHOTOS = 3
        const val KIND_NOTIFICATIONS = 4
        const val KIND_LOCATION = 5
        const val KIND_CONTACTS = 6
        const val KIND_BLUETOOTH_CONNECT = 7
        const val KIND_FULL_SCREEN_INTENT = 8
        const val KIND_PHONE_STATE = 9
        const val STATUS_GRANTED = 1
        const val STATUS_DENIED = 2
        const val STATUS_BLOCKED = 3
        const val STATUS_LIMITED = 4
        const val STATUS_UNAVAILABLE = 5
    }
}
