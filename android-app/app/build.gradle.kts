import org.gradle.api.DefaultTask
import org.gradle.api.configuration.BuildFeatures
import org.gradle.api.file.RegularFileProperty
import org.gradle.api.provider.Property
import org.gradle.api.tasks.Input
import org.gradle.api.tasks.InputFile
import org.gradle.api.tasks.Internal
import org.gradle.api.tasks.Optional
import org.gradle.api.tasks.TaskAction
import java.security.KeyStore
import java.security.MessageDigest
import java.util.HexFormat
import javax.inject.Inject

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.plugin.compose")
}

abstract class ProtectedReleaseSigningTask : DefaultTask() {
    @get:Input
    abstract val signingRequired: Property<Boolean>

    @get:Input
    abstract val signingConfigured: Property<Boolean>

    @get:Input
    abstract val expectedCertificateSha256: Property<String>

    @get:InputFile
    @get:Optional
    abstract val keystoreFile: RegularFileProperty

    @get:Internal
    abstract val keystorePassword: Property<String>

    @get:Internal
    abstract val keyAlias: Property<String>

    @TaskAction
    fun validateProtectedSigning() {
        if (!signingRequired.get()) {
            throw GradleException(
                "Release packaging is protected. Use verification builds for CI/local checks, " +
                    "or set CA_ANDROID_REQUIRE_SIGNING=true with protected signing inputs.",
            )
        }
        if (!signingConfigured.get()) {
            throw GradleException(
                "Release packaging requires the four keystore values " +
                    "(CA_ANDROID_KEYSTORE_FILE, CA_ANDROID_KEYSTORE_PASSWORD, " +
                    "CA_ANDROID_KEY_ALIAS, CA_ANDROID_KEY_PASSWORD).",
            )
        }
        if (!keystoreFile.isPresent || !keystoreFile.get().asFile.isFile) {
            throw GradleException("CA_ANDROID_KEYSTORE_FILE is not a readable file.")
        }
        val password = keystorePassword.get().toCharArray()
        val certificate = try {
            var loadedCertificate: java.security.cert.Certificate? = null
            var loadedStore = false
            for (type in listOf(KeyStore.getDefaultType(), "JKS", "PKCS12").distinct()) {
                try {
                    val keyStore = KeyStore.getInstance(type)
                    keystoreFile.get().asFile.inputStream().use {
                        keyStore.load(it, password)
                    }
                    loadedStore = true
                    loadedCertificate = keyStore.getCertificate(keyAlias.get())
                    if (loadedCertificate != null) break
                } catch (_: Exception) {
                    // Try the next standard keystore encoding without exposing
                    // password-bearing parser errors in build logs.
                }
            }
            if (loadedCertificate == null) {
                if (loadedStore) {
                    throw GradleException(
                        "CA_ANDROID_KEY_ALIAS does not identify a certificate in the keystore.",
                    )
                }
                throw GradleException(
                    "CA_ANDROID_KEYSTORE_FILE could not be opened with the supplied password.",
                )
            }
            loadedCertificate
        } finally {
            password.fill('\u0000')
        }
        val actualFingerprint = HexFormat.of().formatHex(
            MessageDigest.getInstance("SHA-256").digest(certificate.encoded),
        )
        if (actualFingerprint != expectedCertificateSha256.get()) {
            throw GradleException(
                "The configured keystore alias certificate is not the release " +
                    "certificate pinned in scripts/release-signing-certificate.sha256.",
            )
        }
    }
}

abstract class BuildFeaturesAccess @Inject constructor(
    val buildFeatures: BuildFeatures,
)

fun environmentValue(name: String): String? =
    providers.environmentVariable(name).orNull

val configurationCacheActive =
    objects.newInstance<BuildFeaturesAccess>().buildFeatures.configurationCache.active.get()
val releaseSigningRequired = when (val value = environmentValue("CA_ANDROID_REQUIRE_SIGNING")) {
    null, "false" -> false
    "true" -> true
    else -> throw GradleException("CA_ANDROID_REQUIRE_SIGNING must be exactly true or false.")
}
if (releaseSigningRequired && configurationCacheActive) {
    throw GradleException(
        "Protected release builds require --no-configuration-cache so signing " +
            "credentials are never read into Gradle configuration state.",
    )
}
// Never resolve credential providers while configuration caching is active.
// A protected build is rejected above; ordinary verification builds do not
// need or inspect signing inputs that happen to exist in the environment.
val releaseStoreFile = if (configurationCacheActive) null else environmentValue("CA_ANDROID_KEYSTORE_FILE")
val releaseStorePassword = if (configurationCacheActive) null else environmentValue("CA_ANDROID_KEYSTORE_PASSWORD")
val releaseKeyAlias = if (configurationCacheActive) null else environmentValue("CA_ANDROID_KEY_ALIAS")
val releaseKeyPassword = if (configurationCacheActive) null else environmentValue("CA_ANDROID_KEY_PASSWORD")
// Older release helpers still export this. It can no longer choose the
// certificate: if present it must repeat the committed pin read below.
val suppliedReleaseCertificateSha256 =
    if (configurationCacheActive) null else environmentValue("CA_ANDROID_SIGNING_CERT_SHA256")
val releaseSigningCredentials = listOf(
    releaseStoreFile,
    releaseStorePassword,
    releaseKeyAlias,
    releaseKeyPassword,
)
val releaseSigningInputs = releaseSigningCredentials + suppliedReleaseCertificateSha256
val releaseSigningInputsSupplied = releaseSigningInputs.any { it != null }
val releaseSigningConfigured = releaseSigningCredentials.all { !it.isNullOrBlank() }
val releaseSigningPartiallyConfigured =
    releaseSigningCredentials.any { !it.isNullOrBlank() } && !releaseSigningConfigured
val releaseStoreFileOnDisk = releaseStoreFile?.let { rootProject.file(it) }

// The release certificate is named in one committed file, which the APK and
// bundle verifier reads as well. A keystore that reaches the build some other
// way (a replaced CI secret, a wrong local file) cannot bring its own digest.
val pinnedReleaseCertificatePath = "scripts/release-signing-certificate.sha256"
val pinnedReleaseCertificateSha256 =
    providers.fileContents(rootProject.layout.projectDirectory.file(pinnedReleaseCertificatePath))
        .asText.orNull
        ?.takeIf { it.matches(Regex("[0-9a-f]{64}\n")) }
        ?.trim()
        ?: throw GradleException(
            "$pinnedReleaseCertificatePath must hold exactly one line: the release " +
                "certificate's SHA-256 as 64 lowercase hexadecimal characters.",
        )

if (!releaseSigningRequired && releaseSigningInputsSupplied) {
    throw GradleException(
        "Signing inputs are accepted only when CA_ANDROID_REQUIRE_SIGNING=true.",
    )
}
if (releaseSigningPartiallyConfigured) {
    throw GradleException(
        "Release signing is partially configured. Set all of " +
            "CA_ANDROID_KEYSTORE_FILE, CA_ANDROID_KEYSTORE_PASSWORD, " +
            "CA_ANDROID_KEY_ALIAS, and CA_ANDROID_KEY_PASSWORD.",
    )
}
if (
    suppliedReleaseCertificateSha256 != null &&
    suppliedReleaseCertificateSha256.replace(":", "").lowercase() != pinnedReleaseCertificateSha256
) {
    throw GradleException(
        "CA_ANDROID_SIGNING_CERT_SHA256 differs from the release certificate pinned in " +
            "$pinnedReleaseCertificatePath. The committed file is the only place that " +
            "names the release certificate; remove the variable.",
    )
}
if (releaseSigningRequired && !releaseSigningConfigured) {
    throw GradleException(
        "Protected release signing requires the four keystore values " +
            "(CA_ANDROID_KEYSTORE_FILE, CA_ANDROID_KEYSTORE_PASSWORD, " +
            "CA_ANDROID_KEY_ALIAS, CA_ANDROID_KEY_PASSWORD).",
    )
}

android {
    namespace = "za.org.congregationassistant"
    compileSdk = 37
    compileSdkMinor = 1

    defaultConfig {
        // The Play Console listing was created with this application ID, and Play
        // never lets it change. The Kotlin namespace above keeps the original name.
        applicationId = "com.congregation_assistant"
        // Android 10 is the minimum for administrator credentials: legacy admin
        // signing keys below Android 15 require a device unlock within the
        // last hour instead of the locked-device policy. Platform overlay hiding
        // (setHideOverlayWindows) applies on Android 12+; on 10-11 the
        // obscured-touch rejection compensates.
        minSdk = 29
        targetSdk = 37
        versionCode = 189
        versionName = "0.100.1"

        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        vectorDrawables.useSupportLibrary = true
    }

    signingConfigs {
        if (releaseSigningRequired && releaseSigningConfigured) {
            create("release") {
                storeFile = rootProject.file(requireNotNull(releaseStoreFile))
                storePassword = releaseStorePassword
                keyAlias = releaseKeyAlias
                keyPassword = releaseKeyPassword
                enableV1Signing = true
                enableV2Signing = true
                enableV3Signing = true
                enableV4Signing = true
            }
        }
    }

    buildTypes {
        debug {
            // Debug contains tooling/test activities and uses the Android debug
            // certificate. A distinct package prevents it from replacing or
            // being mistaken for the real administrator app.
            applicationIdSuffix = ".debug"
            versionNameSuffix = "-local-debug"
            isDebuggable = true
            isMinifyEnabled = false
            resValue("string", "app_name", "Congregation Assistant (Local Debug)")
        }

        release {
            isDebuggable = false
            isMinifyEnabled = true
            isShrinkResources = true
            if (releaseSigningRequired) {
                signingConfigs.findByName("release")?.let { signingConfig = it }
            }
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro",
            )
        }

        create("verification") {
            // Ordinary CI must inspect the same security posture and R8/resource
            // shrinking as release without ever receiving the production key.
            // This artifact is intentionally unsigned and must never be shipped.
            isDebuggable = false
            isMinifyEnabled = true
            isShrinkResources = true
            matchingFallbacks += listOf("release")
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro",
            )
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    buildFeatures {
        buildConfig = true
        compose = true
        resValues = true
    }

    testOptions {
        unitTests.isReturnDefaultValues = true
    }

    lint {
        warningsAsErrors = true
        abortOnError = true
        sarifReport = true
    }
}

kotlin {
    compilerOptions {
        allWarningsAsErrors.set(true)
    }
}

dependencies {
    val composeBom = platform("androidx.compose:compose-bom:2026.12.00")

    implementation("androidx.core:core-ktx:1.20.0")
    implementation("androidx.lifecycle:lifecycle-runtime-ktx:2.11.0")
    implementation("androidx.lifecycle:lifecycle-runtime-compose:2.11.0")
    implementation("androidx.lifecycle:lifecycle-viewmodel-compose:2.11.0")
    implementation("androidx.activity:activity-compose:1.13.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.11.0")
    implementation("androidx.work:work-runtime-ktx:2.12.0")

    implementation(composeBom)
    implementation("androidx.compose.ui:ui")
    implementation("androidx.compose.ui:ui-tooling-preview")
    implementation("androidx.compose.material3:material3")
    debugImplementation("androidx.compose.ui:ui-tooling")

    // QR frames are decoded locally. No scanner SDK, model, image, or result is
    // sent to a third party; manual pairing remains available without a camera.
    implementation("androidx.camera:camera-camera2:1.7.0")
    implementation("androidx.camera:camera-lifecycle:1.7.0")
    implementation("androidx.camera:camera-view:1.7.0")
    implementation("com.google.zxing:core:3.6.0")

    // Asks the phone's own Google Play services for a push address. Plain Kotlin:
    // no Firebase or Google SDK and no Firebase project. See GooglePush.kt.
    implementation("org.unifiedpush.android:embedded-fcm-distributor:3.1.0")
    constraints {
        // camera-view (up to 1.7.0-rc02 at least) still asks for fragment 1.1.0,
        // which Google Play reports as outdated (it wants 1.2.1 or newer). The app
        // has no fragments of its own. 1.8.9 needs nothing newer than this build
        // already resolves; 1.9.x would also move androidx.tracing to 2.0
        // underneath Compose. (Compose 1.13 itself brought androidx.collection 1.6.)
        implementation("androidx.fragment:fragment:1.8.9") {
            because("Google Play flags androidx.fragment 1.1.0 from camera-view as outdated")
        }
    }

    testImplementation("junit:junit:4.13.2")
    testImplementation("org.json:json:20261213")

    androidTestImplementation(composeBom)
    androidTestImplementation("androidx.compose.ui:ui-test-junit4")
    // Espresso 3.5.0 reflectively calls InputManager.getInstance(), which no
    // longer exists on Android 17. Keep the runner and its idling resource on
    // the Android-17-compatible release even when Compose requests an older
    // transitive version.
    androidTestImplementation("androidx.test.espresso:espresso-core:3.7.0")
    androidTestImplementation("androidx.test.espresso:espresso-idling-resource:3.7.0")
    androidTestImplementation("androidx.test.ext:junit:1.3.0")
    androidTestImplementation("androidx.work:work-testing:2.12.0")
    debugImplementation("androidx.compose.ui:ui-test-manifest")
}

val discardPriorReleaseArtifacts = tasks.register<Delete>("discardPriorReleaseArtifacts") {
    group = "distribution"
    description = "Removes stale APK/AAB outputs before evaluating the protected release gate."
    delete(
        layout.buildDirectory.dir("outputs/apk/release"),
        layout.buildDirectory.dir("outputs/bundle/release"),
    )
}

val requireProtectedReleaseSigning =
    tasks.register<ProtectedReleaseSigningTask>("requireProtectedReleaseSigning") {
    group = "distribution"
    description = "Fails unless protected, certificate-pinned release signing is configured."
    dependsOn(discardPriorReleaseArtifacts)
    signingRequired.set(releaseSigningRequired)
    signingConfigured.set(releaseSigningConfigured)
    expectedCertificateSha256.set(pinnedReleaseCertificateSha256)
    if (releaseStoreFileOnDisk != null) {
        keystoreFile.set(releaseStoreFileOnDisk)
    }
    releaseStorePassword?.let(keystorePassword::set)
    releaseKeyAlias?.let(keyAlias::set)
}

// These are the public packaging/install entry points that can produce or place
// a release artifact. Lower-level compile/minify tasks remain usable for IDE
// analysis, but no distributable can be assembled without the protected gate.
tasks.configureEach {
    // The bundle is what Google Play receives, so producing one always runs
    // the same policy check as the APK.
    if (name == "bundleVerification") dependsOn("verifyVerificationBundle")
    if (name == "bundleRelease") dependsOn("verifyReleaseBundle")
    if (
        name == "assembleRelease" ||
        name == "bundleRelease" ||
        name == "packageRelease" ||
        name == "packageReleaseBundle" ||
        name == "packageReleaseUniversalApk" ||
        name == "signReleaseBundle" ||
        name == "makeApkFromBundleForRelease" ||
        name == "zipApksForRelease" ||
        name == "extractApksForRelease" ||
        name == "extractApksFromBundleForRelease" ||
        name == "installRelease"
    ) {
        dependsOn(requireProtectedReleaseSigning)
    }
}

tasks.register<Exec>("verifyVerificationApk") {
    group = "verification"
    description = "Builds and policy-checks the unsigned release-equivalent CI APK."
    dependsOn("assembleVerification")
    workingDir(rootProject.projectDir)
    commandLine(
        "python3",
        rootProject.file("scripts/verify_distributable_apk.py").absolutePath,
        "--apk",
        layout.buildDirectory.file("outputs/apk/verification/app-verification-unsigned.apk")
            .get().asFile.absolutePath,
        "--mapping",
        layout.buildDirectory.file("outputs/mapping/verification/mapping.txt")
            .get().asFile.absolutePath,
        "--allow-unsigned-verification-artifact",
    )
}

tasks.register<Exec>("verifyVerificationBundle") {
    group = "verification"
    description = "Builds and policy-checks the unsigned release-equivalent CI bundle."
    // sign<Variant>Bundle writes the final .aab; for this variant it has no
    // signing configuration and only copies the packaged bundle into place.
    dependsOn("signVerificationBundle")
    workingDir(rootProject.projectDir)
    commandLine(
        "python3",
        rootProject.file("scripts/verify_distributable_apk.py").absolutePath,
        "--bundle",
        layout.buildDirectory.file("outputs/bundle/verification/app-verification.aab")
            .get().asFile.absolutePath,
        "--mapping",
        layout.buildDirectory.file("outputs/mapping/verification/mapping.txt")
            .get().asFile.absolutePath,
        "--allow-unsigned-verification-artifact",
    )
}

tasks.register<Exec>("verifyReleaseBundle") {
    group = "distribution"
    description = "Builds and verifies the signed, certificate-pinned Google Play bundle."
    dependsOn("signReleaseBundle")
    workingDir(rootProject.projectDir)
    commandLine(
        "python3",
        rootProject.file("scripts/verify_distributable_apk.py").absolutePath,
        "--bundle",
        layout.buildDirectory.file("outputs/bundle/release/app-release.aab")
            .get().asFile.absolutePath,
        "--mapping",
        layout.buildDirectory.file("outputs/mapping/release/mapping.txt")
            .get().asFile.absolutePath,
        "--pinned-release-certificate",
        // keytool and jarsigner from the JDK that runs this build.
        "--java-home",
        providers.systemProperty("java.home").get(),
    )
}

tasks.register<Exec>("verifyReleaseApk") {
    group = "distribution"
    description = "Builds and verifies the signed, certificate-pinned administrator APK."
    dependsOn("assembleRelease")
    workingDir(rootProject.projectDir)
    commandLine(
        "python3",
        rootProject.file("scripts/verify_distributable_apk.py").absolutePath,
        "--apk",
        layout.buildDirectory.file("outputs/apk/release/app-release.apk")
            .get().asFile.absolutePath,
        "--mapping",
        layout.buildDirectory.file("outputs/mapping/release/mapping.txt")
            .get().asFile.absolutePath,
        "--pinned-release-certificate",
    )
}
