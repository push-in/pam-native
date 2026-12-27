package dev.pam.nativeapp.modules

import android.app.Activity
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import dev.pam.nativeapp.render.PamSecureContent

/** Window-level privacy controls: secure mode (see [PamSecureContent]). */
internal class WindowModule(private val activity: Activity) : NativeModule {
    override fun invoke(method: String, payload: ByteArray, completion: ModuleCompletion) {
        runCatching {
            when (method) {
                "secure" -> {
                    val enabled = (WireMap.decode(payload)["enabled"] as? WireValue.Flag)?.value
                        ?: error("Secure flag is required")
                    activity.runOnUiThread {
                        runCatching { PamSecureContent.setSecure(activity, enabled) }.fold(
                            onSuccess = { completion.secure(PamSecureContent.isSecure(activity)) },
                            onFailure = { completion.failure(it) },
                        )
                    }
                }
                "isSecure" -> activity.runOnUiThread { completion.secure(PamSecureContent.isSecure(activity)) }
                // App::reload(): answered first, the runtime is swapped on the next main-thread turn.
                "reload" -> {
                    val host = activity as? dev.pam.nativeapp.PamActivity ?: error("This host cannot reload the app")
                    completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
                    host.requestRuntimeReload()
                }
                else -> error("Unknown window method $method")
            }
        }.onFailure { completion.failure(it) }
    }

    private fun ModuleCompletion.secure(enabled: Boolean) = complete(
        ModuleResultStatus.SUCCESS,
        WireMap.encode(
            mapOf("enabled" to WireValue.Flag(enabled), "supported" to WireValue.Flag(true)),
        ),
    )

    private fun ModuleCompletion.failure(error: Throwable) =
        complete(ModuleResultStatus.FAILURE, (error.message ?: "Window operation failed").toByteArray())
}
