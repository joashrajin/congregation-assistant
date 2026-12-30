#!/usr/bin/env bash
#
# Rewrites gradle/verification-metadata.xml: the SHA-256 digest that every
# plugin, library and metadata file this build downloads has to match. Gradle
# stops with "Dependency verification failed" when a file is missing from that
# list or differs from it.
#
# Run this after changing a dependency or plugin version (including a
# Dependabot pull request, which does not update the list itself), then read
# the diff before committing it: every added or changed line is a file the
# build trusts from then on.
#
#   scripts/update-dependency-verification.sh
#
# Needs: network access to Google Maven and Maven Central, python3, and the
# Android SDK an ordinary build needs. Needs no signing key and no device, and
# takes several minutes because it downloads everything again.
set -euo pipefail

app_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$app_dir"

metadata=gradle/verification-metadata.xml
dry_run_metadata=gradle/verification-metadata.dryrun.xml

# Signing has no part in this. A half-set signing environment would stop the
# build, and a complete one would sign a release nobody asked for.
unset CA_ANDROID_REQUIRE_SIGNING CA_ANDROID_KEYSTORE_FILE CA_ANDROID_KEYSTORE_PASSWORD \
    CA_ANDROID_KEY_ALIAS CA_ANDROID_KEY_PASSWORD CA_ANDROID_SIGNING_CERT_SHA256

# Gradle records the files it fetches during this run. With an empty Gradle
# home it has to fetch all of them; a warm cache can leave out parent POMs.
usual_gradle_home="${GRADLE_USER_HOME:-$HOME/.gradle}"
gradle_home="$(mktemp -d "${TMPDIR:-/tmp}/ca-dependency-verification.XXXXXX")"
finish() {
    status=$?
    rm -rf "$gradle_home"
    rm -f "$dry_run_metadata"
    if [ "$status" -ne 0 ]; then
        echo "The list was not completed. Put the committed one back with:" >&2
        echo "  git checkout -- $metadata" >&2
    fi
}
trap finish EXIT
if [ -d "$usual_gradle_home/wrapper" ]; then
    # Reuse the Gradle distribution the wrapper already downloaded and checked
    # against distributionSha256Sum instead of fetching it again.
    ln -s "$usual_gradle_home/wrapper" "$gradle_home/wrapper"
fi
export GRADLE_USER_HOME="$gradle_home"

# Start from the settings alone, so entries nothing uses any more disappear.
rm -f "$metadata" "$dry_run_metadata"
cat > "$metadata" <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<verification-metadata xmlns="https://schema.gradle.org/dependency-verification" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="https://schema.gradle.org/dependency-verification https://schema.gradle.org/dependency-verification/dependency-verification-1.3.xsd">
   <configuration>
      <verify-metadata>true</verify-metadata>
      <verify-signatures>false</verify-signatures>
      <trusted-artifacts>
         <trust file=".*-javadoc[.]jar" regex="true"/>
         <trust file=".*-sources[.]jar" regex="true"/>
      </trusted-artifacts>
   </configuration>
   <components/>
</verification-metadata>
XML

gradle_write=(./gradlew --no-daemon --no-configuration-cache --write-verification-metadata sha256)

# 1. Every task the checks and the release run, executed for real: some build
#    tools (aapt2, R8, lint) are only fetched while a task is running. Gradle
#    also resolves every other configuration of the project at the end, which
#    covers the signed release variant without a key.
"${gradle_write[@]}" help \
    testDebugUnitTest assembleDebug assembleDebugAndroidTest lintDebug lintRelease \
    verifyVerificationApk bundleVerification

# 2. The emulator jobs. Nothing is installed or run here: a dry run only sets
#    the task up, which is enough for Gradle to see and record the test
#    runner's own dependencies. Gradle writes a dry run to a second file that
#    also holds everything from step 1.
"${gradle_write[@]}" --dry-run connectedDebugAndroidTest
mv "$dry_run_metadata" "$metadata"

# 3. Gradle only fetched the build tools for this operating system. Add the
#    ones for the others, so a list written on a Mac also passes on Linux CI.
python3 scripts/add_platform_dependency_hashes.py --metadata "$metadata"

echo
echo "Wrote $app_dir/$metadata"
echo "Review the change (git diff -- $metadata), then run the usual checks before committing."
