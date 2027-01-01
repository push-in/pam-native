import org.gradle.api.tasks.bundling.AbstractArchiveTask

plugins {
    id("com.android.application") version "9.2.0" apply false
    id("com.android.library") version "9.2.0" apply false
    id("com.android.test") version "9.2.0" apply false
    // AGP 9 compiles Kotlin with its built-in KGP 2.2.10, which cannot read
    // libraries compiled with Kotlin 2.4 (Filament 1.81.1+, for example).
    // Declaring a newer KGP here makes every module use it, plugins included.
    id("org.jetbrains.kotlin.android") version "2.4.21" apply false
    id("com.google.gms.google-services") version "4.5.0" apply false
}

subprojects {
    tasks.withType<AbstractArchiveTask>().configureEach {
        isPreserveFileTimestamps = false
        isReproducibleFileOrder = true
    }
}
