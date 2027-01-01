# Secure Android distribution

Only the protected `release` APK is suitable for an administrator connected to
real congregation data. The Gradle variants have intentionally different
purposes:

| Variant | Purpose | Debuggable | Minified | Signing |
| --- | --- | --- | --- | --- |
| `debug` | Local development and instrumentation only | Yes | No | Android debug key |
| `verification` | Ordinary CI inspection only | No | Yes | Intentionally unsigned |
| `release` | Administrator sideload/managed distribution | No | Yes | Protected release key |

Never pair the `debug` app with the production WordPress site or enter a real
administrator pairing code into it. Debug builds contain tooling/test
activities, permit debugger attachment, and are not a credential boundary.
Use test accounts and disposable local servers only.

## One-time GitHub setup

Create an `android-production` GitHub environment and:

1. Require one or more release reviewers.
2. Restrict deployment to the protected `main` branch.
3. Add these environment secrets:
   - `CA_ANDROID_KEYSTORE_BASE64`
   - `CA_ANDROID_KEYSTORE_PASSWORD`
   - `CA_ANDROID_KEY_ALIAS`
   - `CA_ANDROID_KEY_PASSWORD`
4. Store the original keystore and recovery material in the approved encrypted
   credential vault. Loss of that key prevents trusted upgrades; disclosure
   requires an incident response and signing-key migration.
5. Delete the `CA_ANDROID_SIGNING_CERT_SHA256` environment secret if it still
   exists. Nothing reads it any more.

The release certificate is public identity, not a password, and it is not
stored with the key. Its SHA-256 is committed in
`scripts/release-signing-certificate.sha256` as one line of 64 lowercase
hexadecimal characters. That file is the only place that names the
certificate:

- Gradle refuses to package a release when the keystore's certificate differs
  from it.
- The APK and AAB verifier reads the same file and accepts no other
  certificate from the command line or the environment.

Someone who can replace the keystore secret therefore cannot also choose which
certificate is accepted. Changing the file is a reviewed change to `main`.

To compare the committed line with a keystore:

```sh
keytool -list -v -keystore /protected/path/release.jks -alias your-alias
```

Do not place the keystore password on the command line. Let `keytool` prompt for
it. The `SHA256:` line it prints must equal the committed line once the colons
are removed and the letters are lowercase.

## Produce a distributable

From the GitHub Actions page, run **Android app quality** on `main`. The signed
job waits for approval from the `android-production` environment and then:

1. runs the release script tests, unit tests and release lint first, before
   the keystore exists and before any step is given a signing secret;
2. materializes the keystore only in the temporary runner directory;
3. builds the minified, resource-shrunk APK and AAB. This job restores no
   shared Gradle cache: it downloads its build dependencies itself and checks
   each one (see "Pinned build dependencies" below);
4. inspects the packaged APK rather than trusting source configuration;
5. inspects the AAB with the same checks, because the AAB is the file Google
   Play receives;
6. verifies the APK signature, and the AAB's single signer, against the
   committed certificate;
7. deletes the keystore from the runner, also when an earlier step failed;
8. emits SHA-256 checksums;
9. generates GitHub build provenance attestations for the signed APK, AAB, and
   `mapping.txt`; and
10. uploads `congregation-assistant-admin-<commit>` for 14 days.

The verifier fails if the package is debuggable or test-only; backup or
cleartext traffic is enabled; platform permissions or exported components
leave their allowlists; Compose Preview/Test `ComponentActivity` entries are
present; the Android 10 minimum, Android 17 target, or task-hijacking controls
change; a crash-reporting, analytics, Firebase or Google Play services SDK, or a
crash handler, is packaged (see `DATA-SAFETY.md`, "Crash and ANR reports"); R8
mapping is absent; or the signer differs from the committed
certificate. The only exported components besides `MainActivity` are
AndroidX's profile-install receiver, protected by the signature-level
`android.permission.DUMP` permission, and WorkManager's `SystemJobService`,
protected by `android.permission.BIND_JOB_SERVICE`. The verifier pins both
components and the complete WorkManager permission surface.

`MainActivity` has exactly two intent filters, both pinned: the launcher, and
the connect-link filter (`VIEW`, `DEFAULT`, `BROWSABLE`, scheme
`congregation-assistant`, host `connect`; no `https` data, path or
`autoVerify`). No other component may be `BROWSABLE`. Verified Android App
Links would need one `assetlinks.json` on every congregation's own domain and
every domain listed in this one manifest, so they cannot serve self-hosted
sites. Instead the link opens a page on the congregation's site
(`/clm/connect/`), whose "Open in the app" button is an `intent:` link naming
this package: Chrome then starts only Congregation Assistant, or opens its
Google Play listing when it is missing, and another app claiming the same
scheme never receives the code. The app only fills in its pairing review and
waits for a tap.

It also fails if the app shares a user ID with another app, declares any
`<queries>` entry or is `profileable`; if any content provider is exported, or
one other than the report `FileProvider` can grant access to its files; if the
report `FileProvider` shares anything except the `shared-reports/` cache
folder; or if the set of native libraries changes. Every configuration variant
of the network, backup and shared-file rules is inspected, not only the
default one. A deliberate change to any of these means changing the matching
pin in `scripts/verify_distributable_apk.py` in the same pull request.

For the AAB the verifier reads the bundle's own `base` module (manifest,
resources, code and native libraries) and applies every check above to it. It
does not assume the AAB matches the APK. It also fails if the bundle holds a
second module, an entry outside the known bundle layout, or an R8 mapping
other than the one this build produced. `bundleRelease` and
`bundleVerification` run it automatically, so a bundle is not produced
without it. The tools come from the Android SDK's `build-tools` and the JDK
running the build; a copy on `PATH` is used only when the SDK has none, and
the verifier says so.

For an approved offline release workstation, run the tests and lint first, in
a shell that holds no signing values:

```sh
python3 -m unittest discover -s scripts -p 'test_*.py'
./gradlew testDebugUnitTest lintRelease
```

Then provide the four signing values without committing them:

```sh
export CA_ANDROID_KEYSTORE_FILE=/protected/path/release.jks
export CA_ANDROID_KEYSTORE_PASSWORD
export CA_ANDROID_KEY_ALIAS
export CA_ANDROID_KEY_PASSWORD
export CA_ANDROID_REQUIRE_SIGNING=true
./gradlew --no-configuration-cache verifyReleaseApk bundleRelease
```

The expected certificate is read from
`scripts/release-signing-certificate.sha256`. A `CA_ANDROID_SIGNING_CERT_SHA256`
value left over from an older setup is accepted only if it repeats that file;
any other value stops the build.

Prefer interactive secret injection from the organization’s credential vault.
Clear exported secrets and shell history according to the workstation policy
afterward. The release gate rejects configuration-cache-enabled signing so
keystore passwords cannot be serialized into reusable Gradle state.

### Pinned build dependencies

Every plugin, library and metadata file Gradle downloads must match a SHA-256
in `gradle/verification-metadata.xml`. A file that is missing from that list,
or differs from it, stops the build with "Dependency verification failed".
`settings.gradle.kts` also fixes where each group may come from: Android and
AndroidX groups only from Google Maven, everything else only from Maven
Central.

The list has to change whenever a dependency or plugin version changes.
Dependabot does not update it, so a Dependabot Gradle pull request fails this
check until someone regenerates the list on its branch:

```sh
scripts/update-dependency-verification.sh
```

The script downloads everything again into an empty Gradle home, rewrites the
list, and adds the entries for the Linux, macOS and Windows copies of the build
tools so that a list written on a Mac also passes on the Linux CI runners. It
needs no signing key and no device. Review the diff before committing it: each
added or changed line is a file the build trusts from then on. For a version
bump, expect new lines for the new version and its own new dependencies, and
nothing else.

Never clear a verification failure by editing an entry by hand, deleting the
file, or running Gradle with `--dependency-verification off` or `lenient`.

## Sideload safely

1. Compare the downloaded APK SHA-256 with `SHA256SUMS` (for example,
   `sha256sum --check SHA256SUMS` inside the extracted artifact folder).
2. Verify the CI build provenance attestation with the GitHub CLI before
   installing:

   ```sh
   gh attestation verify congregation-assistant-admin.apk \
     --repo joashrajin/congregation-assistant \
     --signer-workflow joashrajin/congregation-assistant/.github/workflows/android-app.yml \
     --source-ref refs/heads/main
   ```

   Keep the last two options: without them a file from any workflow or branch
   of the repository passes. The same command verifies
   `congregation-assistant-admin.aab` and `mapping.txt`.
3. Keep Android Play Protect enabled and install only the verified
   `congregation-assistant-admin.apk`.
4. From version 0.23.2 the app installs as `com.congregation_assistant`, the
   ID its Google Play listing was created with. Earlier versions used
   `za.org.congregationassistant` and install as a separate app. Uninstall the
   old app once the new one is paired (step 5).
5. Pair the protected release again from the WordPress Mobile App screen
   (QR code, one-time code, or a connect link; since 0.64.0 an
   administrator's link connects as their WordPress account).
6. Revoke the old device entry in WordPress.

Administrator mode also requires a configured PIN, pattern, or password. If a
secure token refresh is interrupted, the app keeps its credentials and sends
the same refresh token again. Only the plugin’s own refusal of a refresh (a
401 with the code `clm_mobile_auth_failed`) erases them. A 401 or 403 from
anything in front of the plugin, such as a firewall, a security plugin or a
site set to private, leaves them in place for a retry. So does a refusal that
arrives while the phone’s clock is more than four minutes from the site’s: the
app asks for the date and time to be corrected instead. If the app says its
credentials were erased, revoke the old WordPress device entry and pair again.

Uninstalling clears that app installation’s local credentials and Android
Keystore entries. Do not attempt to migrate credential files between debug and
release apps.

## Read a crash from a sideloaded APK

Android vitals never counts a sideloaded APK (see "Crash and ANR reports" in
[`DATA-SAFETY.md`](DATA-SAFETY.md#crash-and-anr-reports)). So its crashes and
freezes (ANRs) reach nobody on their own. The app keeps no log, but Android's
DropBox keeps recent crash and ANR reports on the phone for about three days,
even after a restart. A restart empties the `logcat` crash buffer, so don't
rely on that.

The reports can contain congregation data, and other apps' reports are stored
beside them. The steps below save only this app's reports, into a folder
outside the repository. The SDK tools are not on this Mac's `PATH`, so the
commands find them through `ANDROID_HOME`. When that isn't set, they use
Android Studio's SDK folder on macOS (`~/Library/Android/sdk`).

1. Ask the phone's owner to turn on **Developer options** → **USB debugging**,
   connect the phone, and allow this Mac. These steps only read from the phone.
   Never run tests or install builds on a congregation member's phone.

   Set `S` to the phone's serial from `adb devices`. For a version before
   0.23.2, set `P` to `za.org.congregationassistant`. Then run:

   ```sh
   ADB="${ANDROID_HOME:-$HOME/Library/Android/sdk}/platform-tools/adb"
   S=PHONE_SERIAL
   P=com.congregation_assistant
   mkdir -p ~/crash-reports && cd ~/crash-reports
   for tag in data_app_crash data_app_anr; do
     "$ADB" -s $S shell dumpsys dropbox --print $tag
   done | awk -v p="Process: $P" '
     /^={20,}$/ { if (keep) printf "%s", buf; buf = ""; keep = 0 }
     { buf = buf $0 "\n" }
     $0 == p { keep = 1 }
     END { if (keep) printf "%s", buf }' > crash.txt
   "$ADB" -s $S shell "sha256sum \$(pm path $P | sed s/package://)"
   ```

   The last command prints the installed APK's SHA-256. If `crash.txt` is
   empty, DropBox no longer has the report.

2. Find the release whose `SHA256SUMS` lists that hash for
   `congregation-assistant-admin.apk`. Several builds can show the same
   version in Settings, so only the hash identifies the build. Its
   `mapping.txt` is beside it:
   - For a local build, look in
     `~/Library/Application Support/Congregation Assistant/releases/<version>-<sha>/`.
   - For a CI build, look in the `congregation-assistant-admin-<commit>`
     artifact. GitHub keeps that artifact for 14 days only, so save its
     `mapping.txt` with the APK.

   A mapping from any other build gives wrong names.

3. Retrace with that mapping:

   ```sh
   "${ANDROID_HOME:-$HOME/Library/Android/sdk}/cmdline-tools/latest/bin/retrace" "RELEASE_FOLDER/mapping.txt" crash.txt
   ```

4. Ask the owner to turn **USB debugging** off again and to tap **Revoke USB
   debugging authorizations**.

Keep `crash.txt` out of the repository, issues and chats. Delete
`~/crash-reports` once the crash is fixed.
