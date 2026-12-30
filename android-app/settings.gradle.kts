// Where build plugins and dependencies may come from.
//
// Every downloaded file is also checked against the SHA-256 digests in
// gradle/verification-metadata.xml (see scripts/update-dependency-verification.sh).
// The filters below are the second half of that protection: a group that Google
// publishes is only ever requested from Google Maven, and Google Maven is only
// ever asked for those groups, so neither repository can answer for a name that
// belongs to the other. Everything else comes from Maven Central.
//
// The Gradle Plugin Portal is deliberately absent. Both plugins this build
// applies (the Android Gradle plugin and the Kotlin Compose compiler plugin)
// are published to the two repositories below.
//
// A pluginManagement block cannot share code with the rest of this file, so the
// same filter is written out twice. Keep the two copies identical.

pluginManagement {
    repositories {
        exclusiveContent {
            forRepository { google() }
            filter {
                includeGroupAndSubgroups("androidx")
                includeGroupAndSubgroups("com.android")
            }
        }
        mavenCentral()
    }
}

dependencyResolutionManagement {
    repositoriesMode.set(RepositoriesMode.FAIL_ON_PROJECT_REPOS)
    repositories {
        exclusiveContent {
            forRepository { google() }
            filter {
                includeGroupAndSubgroups("androidx")
                includeGroupAndSubgroups("com.android")
            }
        }
        mavenCentral()
    }
}

rootProject.name = "CongregationAssistant"
include(":app")
