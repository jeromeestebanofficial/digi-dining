# DigiDining release ProGuard / R8 rules.
#
# Applied by android/app/build.gradle for release builds.
# Merged with the Capacitor default rules that ship in the plugin AARs.

# ── Capacitor core ────────────────────────────────────────────────────────────
-keep class com.getcapacitor.** { *; }
-keep @com.getcapacitor.annotation.CapacitorPlugin class * { *; }
-keepclassmembers class * extends com.getcapacitor.Plugin {
    @com.getcapacitor.annotation.CapacitorPlugin <methods>;
    @com.getcapacitor.PluginMethod <methods>;
}

# ── Capacitor plugins ─────────────────────────────────────────────────────────
# @capacitor/network
-keep class com.capacitorjs.plugins.network.** { *; }
# @capacitor/app
-keep class com.capacitorjs.plugins.app.** { *; }
# @capacitor/preferences
-keep class com.capacitorjs.plugins.preferences.** { *; }
# @capacitor/local-notifications
-keep class com.capacitorjs.plugins.localnotifications.** { *; }

# ── @transistorsoft/capacitor-background-fetch ────────────────────────────────
-keep class com.transistorsoft.** { *; }
-dontwarn com.transistorsoft.**

# ── @capacitor-community/zeroconf (Phase 3) ────────────────────────────────────
-keep class com.capacitorcommunityplugins.zeroconf.** { *; }
-dontwarn com.capacitorcommunityplugins.zeroconf.**

# ── @capacitor-community/sqlite (Phase 3 coordinator) ─────────────────────────
-keep class com.getcapacitor.community.database.sqlite.** { *; }

# ── WebView / JavaScript bridge ───────────────────────────────────────────────
-keepclassmembers class * {
    @android.webkit.JavascriptInterface <methods>;
}

# ── OkHttp (used by Capacitor HTTP) ───────────────────────────────────────────
-dontwarn okhttp3.**
-dontwarn okio.**
-keep class okhttp3.** { *; }
-keep interface okhttp3.** { *; }

# ── Gson / JSON serialisation ─────────────────────────────────────────────────
-keepattributes Signature
-keepattributes *Annotation*
-dontwarn sun.misc.**
-keep class com.google.gson.** { *; }
-keep class * implements com.google.gson.TypeAdapterFactory
-keep class * implements com.google.gson.JsonSerializer
-keep class * implements com.google.gson.JsonDeserializer

# ── AndroidX / Jetpack ────────────────────────────────────────────────────────
-keep class androidx.** { *; }
-dontwarn androidx.**

# ── Coroutines (used by some Capacitor plugin internals) ──────────────────────
-keepnames class kotlinx.coroutines.internal.MainDispatcherFactory {}
-keepnames class kotlinx.coroutines.CoroutineExceptionHandler {}
-dontwarn kotlinx.coroutines.**

# ── General safety nets ───────────────────────────────────────────────────────
# Preserve line numbers in stack traces for crash reporting.
-keepattributes SourceFile,LineNumberTable
-renamesourcefileattribute SourceFile
