- Android: the host, the plugin API, the macrobenchmark and the generated
  plugin modules compile with Kotlin 2.4 (Kotlin Gradle plugin 2.4.21 over
  the 2.2.10 that the Android Gradle Plugin 9.2 bundles). Plugins can now
  depend on libraries compiled with Kotlin 2.3 or 2.4, such as Filament
  1.81.1 and later, which failed with `Module was compiled with an
  incompatible version of Kotlin`. Plugin authors: Kotlin sources must build
  with Kotlin 2.4; the application packages `kotlin-stdlib` 2.4.21.
