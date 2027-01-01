#!/usr/bin/env bash
set -euo pipefail

plugin_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
project_dir="$(dirname "$plugin_dir")"
dist_dir="$project_dir/dist"
# The default build is the ZIP installed by hand on the live and demo sites.
# `--wporg` builds the WordPress.org submission instead: the same files, but
# without the Update URI header, which WordPress.org does not allow.
usage() {
  printf 'Usage: build-zip.sh [--wporg] [--skip-release-gate]\n' >&2
  exit 2
}

build_target='site'
skip_release_gate=0
wporg_seen=0
for arg in "$@"; do
  case "$arg" in
    --wporg)
      if [[ "$wporg_seen" -ne 0 ]]; then
        usage
      fi
      wporg_seen=1
      build_target='wporg'
      ;;
    --skip-release-gate)
      if [[ "$skip_release_gate" -ne 0 ]]; then
        usage
      fi
      skip_release_gate=1
      ;;
    *)
      usage
      ;;
  esac
done
inspect_flags=()
other_inspect_flags=(--wporg)
zip_path="$dist_dir/clm-overseer-suite.zip"
if [[ "$build_target" == 'wporg' ]]; then
  inspect_flags=(--wporg)
  other_inspect_flags=()
  zip_path="$dist_dir/clm-overseer-suite-wporg.zip"
fi
source_date_epoch="${SOURCE_DATE_EPOCH:-315532800}"
composer_command="${COMPOSER_BIN:-composer}"

fail() {
  printf 'Build failed: %s\n' "$1" >&2
  exit 1
}

for command in php rsync zip; do
  if ! command -v "$command" >/dev/null 2>&1; then
    fail "$command is required."
  fi
done
if ! command -v "$composer_command" >/dev/null 2>&1; then
  fail 'Composer is required.'
fi

if [[ -L "$dist_dir" ]]; then
  fail 'the distribution directory must not be a symlink.'
fi
if find "$plugin_dir" -type l -print -quit | grep -q .; then
  fail 'the plugin source tree contains a symlink.'
fi

if [[ "$skip_release_gate" -eq 0 ]]; then
  bash "$plugin_dir/bin/release-gate.sh"
fi

mkdir -p "$dist_dir"
rm -f "$zip_path"

build_dir="$(mktemp -d "${TMPDIR:-/tmp}/clm-overseer-build.XXXXXX")"
stage_dir="$build_dir/clm-overseer-suite"
cleanup() {
  rm -rf "$build_dir"
}
trap cleanup EXIT INT TERM

mkdir -p "$stage_dir"

rsync -a \
  --exclude '.DS_Store' \
  --exclude '.phpunit.cache' \
  --exclude 'bin' \
  --exclude 'vendor' \
  --exclude 'phpcs.xml.dist' \
  --exclude 'phpstan-stubs' \
  --exclude 'phpstan.neon.dist' \
  --exclude 'phpunit.xml.dist' \
  --exclude 'tests' \
  "$plugin_dir/" "$stage_dir/"

update_uri_line=' * Update URI: https://github.com/joashrajin/congregation-assistant/tree/main/wordpress-plugin/clm-overseer-suite'
if [[ "$(grep -c 'Update URI' "$stage_dir/clm-overseer-suite.php")" != '1' ]] \
  || ! grep -Fxq -- "$update_uri_line" "$stage_dir/clm-overseer-suite.php"; then
  fail 'the main plugin file must declare its Update URI exactly once.'
fi
if [[ "$build_target" == 'wporg' ]]; then
  grep -Fxv -- "$update_uri_line" "$stage_dir/clm-overseer-suite.php" >"$build_dir/clm-overseer-suite.php"
  mv "$build_dir/clm-overseer-suite.php" "$stage_dir/clm-overseer-suite.php"
  if grep -q 'Update URI' "$stage_dir/clm-overseer-suite.php"; then
    fail 'the WordPress.org build still declares an Update URI.'
  fi
  php -l "$stage_dir/clm-overseer-suite.php" >/dev/null
fi

composer_bin="$(command -v "$composer_command")"

(
  cd "$stage_dir"
  "$composer_bin" install \
    --no-dev \
    --prefer-dist \
    --classmap-authoritative \
    --no-interaction \
    --no-progress \
    --no-plugins \
    --no-scripts
)

# Composer packages may include maintainer tooling that is never part of the
# runtime autoload path. Nested bin scripts are especially unsafe under a
# web-addressable WordPress plugin directory, so remove them generically rather
# than maintaining a package-name denylist.
find "$stage_dir/vendor" -type d -iname 'bin' -prune -exec rm -rf {} +
find "$stage_dir/vendor" -type f \
  \( \
    -iname 'phpunit.xml' \
    -o -iname 'phpunit.xml.dist' \
    -o -iname 'rector-migrate.php' \
    -o -iname '*.phar' \
    -o -iname '*.phar.php' \
  \) -delete
while IFS= read -r -d '' dependency_file; do
  if [[ "$(LC_ALL=C head -c 2 "$dependency_file")" == '#!' ]]; then
    rm -f -- "$dependency_file"
  fi
done < <(find "$stage_dir/vendor" -type f -print0)

rm -f "$stage_dir/composer.json" "$stage_dir/composer.lock"
test -f "$stage_dir/vendor/autoload.php"
for qr_runtime_file in \
  'vendor/endroid/qr-code/src/QrCode.php' \
  'vendor/endroid/qr-code/src/Writer/SvgWriter.php' \
  'vendor/bacon/bacon-qr-code/src/Encoder/Encoder.php' \
  'vendor/dasprid/enum/src/AbstractEnum.php'; do
  if [[ ! -f "$stage_dir/$qr_runtime_file" ]]; then
    fail "the production QR runtime is incomplete: $qr_runtime_file is missing."
  fi
done
(
  cd "$stage_dir"
  php -r '
    require "vendor/autoload.php";
    foreach (
      array(
        "Endroid\\QrCode\\QrCode",
        "Endroid\\QrCode\\Writer\\SvgWriter",
        "BaconQrCode\\Encoder\\Encoder",
        "DASPRiD\\Enum\\AbstractEnum",
      ) as $class
    ) {
      if ( ! class_exists( $class ) ) {
        fwrite( STDERR, "Production QR class is not autoloadable: {$class}\n" );
        exit( 1 );
      }
    }
  '
)
test ! -e "$stage_dir/vendor/bin"
test ! -e "$stage_dir/vendor/phpunit"
test ! -e "$stage_dir/vendor/phpstan"
test ! -e "$stage_dir/vendor/squizlabs"
test ! -e "$stage_dir/vendor/wp-coding-standards"
test ! -e "$stage_dir/vendor/phpcompatibility"
test ! -e "$stage_dir/vendor/smalot"
test -f "$stage_dir/vendor/symfony/polyfill-mbstring/bootstrap.php"
if find "$stage_dir/vendor" -type d -iname 'bin' -print -quit | grep -q .; then
  fail 'nested dependency tooling remained in the staged production tree.'
fi
if find "$stage_dir/vendor" -type f \( -iname '*.phar' -o -iname '*.phar.php' \) -print -quit | grep -q .; then
  fail 'a dependency executable archive remained in the staged production tree.'
fi
# Capture executable metadata before normalize-tree.php deliberately rewrites
# every regular file to 0644. Runtime libraries do not require an execute bit;
# after bin/shebang cleanup, any remaining executable dependency is an
# unapproved entry point and must stop the build rather than be laundered.
dependency_executable="$(
  find "$stage_dir/vendor" -type f \
    \( -perm -0100 -o -perm -0010 -o -perm -0001 \) \
    -print -quit
)"
if [[ -n "$dependency_executable" ]]; then
  fail 'a dependency command-line executable remained in the staged production tree.'
fi
dependency_executable=''
while IFS= read -r -d '' dependency_file; do
  if [[ "$(LC_ALL=C head -c 2 "$dependency_file")" == '#!' ]]; then
    dependency_executable="$dependency_file"
    break
  fi
done < <(find "$stage_dir/vendor" -type f -print0)
if [[ -n "$dependency_executable" ]]; then
  fail 'a dependency command-line executable remained in the staged production tree.'
fi
if find "$stage_dir" -type l -print -quit | grep -q .; then
  fail 'the staged production tree contains a symlink.'
fi
if find "$stage_dir" ! -type f ! -type d -print -quit | grep -q .; then
  fail 'the staged production tree contains a non-regular filesystem entry.'
fi
if grep -Eiq 'phpunit|phpstan|phpcodesniffer|phpcompatibility' "$stage_dir/vendor/composer/autoload_files.php"; then
  fail 'development bootstrap code leaked into the production autoloader.'
fi

php "$plugin_dir/bin/normalize-tree.php" "$stage_dir" "$source_date_epoch"

(
  cd "$build_dir"
  find clm-overseer-suite -print | LC_ALL=C sort | TZ=UTC zip -X -q "$zip_path" -@
)

php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$zip_path"

# Mutation-test the independent archive inspector. A future relaxation of its
# nested dependency-tooling rule must fail the release build immediately.
mutation_zip="$build_dir/rejected-dependency-tooling.zip"
cp "$zip_path" "$mutation_zip"
php -r '
  $archive = new ZipArchive();
  if ( true !== $archive->open( $argv[1] ) ) {
    fwrite( STDERR, "Could not open the archive-policy mutation.\n" );
    exit( 1 );
  }
  if ( ! $archive->addFromString(
    "clm-overseer-suite/vendor/example/package/bin/unsafe.php",
    "<?php file_get_contents(\"http://example.invalid/tooling\");"
  ) ) {
    fwrite( STDERR, "Could not add the archive-policy mutation.\n" );
    exit( 1 );
  }
  $archive->close();
' "$mutation_zip"
if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$mutation_zip" >"$build_dir/mutation-output.txt" 2>&1; then
  fail 'the archive inspector accepted nested dependency tooling.'
fi
if ! grep -q 'dependency tooling or test configuration' "$build_dir/mutation-output.txt"; then
  fail 'the archive inspector rejected the mutation for an unexpected reason.'
fi

# A basename rule independently removes tool configuration even when a package
# moves it between generated/versioned directories.
rector_mutation_zip="$build_dir/rejected-rector-config.zip"
cp "$zip_path" "$rector_mutation_zip"
php -r '
  $archive = new ZipArchive();
  if ( true !== $archive->open( $argv[1] ) ) {
    fwrite( STDERR, "Could not open the Rector archive-policy mutation.\n" );
    exit( 1 );
  }
  if ( ! $archive->addFromString(
    "clm-overseer-suite/vendor/example/package/generated/8.6/rector-migrate.php",
    "<?php return static function (): void {};"
  ) ) {
    fwrite( STDERR, "Could not add the Rector archive-policy mutation.\n" );
    exit( 1 );
  }
  $archive->close();
' "$rector_mutation_zip"
if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$rector_mutation_zip" >"$build_dir/rector-mutation-output.txt" 2>&1; then
  fail 'the archive inspector accepted a nested Rector migration config.'
fi
if ! grep -q 'dependency tooling or test configuration' "$build_dir/rector-mutation-output.txt"; then
  fail 'the archive inspector rejected the Rector mutation for an unexpected reason.'
fi

# Executable dependency entry points remain forbidden even if they are moved
# outside a conventional bin directory and omit a shebang.
executable_mutation_zip="$build_dir/rejected-dependency-executable.zip"
cp "$zip_path" "$executable_mutation_zip"
php -r '
  $archive = new ZipArchive();
  if ( true !== $archive->open( $argv[1] ) ) {
    fwrite( STDERR, "Could not open the dependency-executable mutation.\n" );
    exit( 1 );
  }
  if ( ! $archive->addFromString(
    "clm-overseer-suite/vendor/example/package/generate.php",
    "<?php file_get_contents(\"https://example.invalid/tooling\");"
  ) ) {
    fwrite( STDERR, "Could not add the dependency-executable mutation.\n" );
    exit( 1 );
  }
  if ( ! $archive->setExternalAttributesName(
    "clm-overseer-suite/vendor/example/package/generate.php",
    ZipArchive::OPSYS_UNIX,
    0100755 << 16
  ) ) {
    fwrite( STDERR, "Could not mark the archive-policy mutation executable.\n" );
    exit( 1 );
  }
  $archive->close();
' "$executable_mutation_zip"
if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$executable_mutation_zip" >"$build_dir/executable-mutation-output.txt" 2>&1; then
  fail 'the archive inspector accepted a network-capable dependency executable.'
fi
if ! grep -q 'dependency executable present' "$build_dir/executable-mutation-output.txt"; then
  fail 'the archive inspector rejected the dependency executable for an unexpected reason.'
fi

# Exercise each credential-family rule independently so one broad match cannot
# hide a regression in a later basename or private-key-store rule.
while IFS='|' read -r mutation_label credential_entry; do
  credential_mutation_zip="$build_dir/rejected-credential-$mutation_label.zip"
  cp "$zip_path" "$credential_mutation_zip"
  php -r '
    $archive = new ZipArchive();
    if ( true !== $archive->open( $argv[1] ) ) {
      fwrite( STDERR, "Could not open the credential-artifact mutation.\n" );
      exit( 1 );
    }
    if ( ! $archive->addFromString( $argv[2], "release-policy-test\n" ) ) {
      fwrite( STDERR, "Could not add the credential-artifact mutation.\n" );
      exit( 1 );
    }
    $archive->close();
  ' "$credential_mutation_zip" "$credential_entry"
  if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$credential_mutation_zip" >"$build_dir/credential-mutation-output.txt" 2>&1; then
    fail "the archive inspector accepted a latent credential artifact: $credential_entry"
  fi
  if ! grep -q 'forbidden release artifact present' "$build_dir/credential-mutation-output.txt"; then
    fail "the archive inspector rejected $credential_entry for an unexpected reason."
  fi
done <<'CREDENTIAL_MUTATIONS'
composer-auth|clm-overseer-suite/auth.json
git-credentials-backup|clm-overseer-suite/.git-credentials.bak
npm-token|clm-overseer-suite/vendor/example/.npmrc
netrc|clm-overseer-suite/.netrc
wordpress-config|clm-overseer-suite/wp-config.php
ssh-private-key|clm-overseer-suite/keys/id_rsa
pkcs12|clm-overseer-suite/keys/signing.p12
pfx|clm-overseer-suite/keys/signing.pfx
java-key-store|clm-overseer-suite/keys/signing.jks
generic-key-store|clm-overseer-suite/keys/signing.keystore
password-vault|clm-overseer-suite/keys/passwords.kdbx
renamed-ssh-private-key|clm-overseer-suite/keys/id_rsa_work
htpasswd|clm-overseer-suite/.htpasswd
CREDENTIAL_MUTATIONS

# Private-key serialization is forbidden independently of names and extensions.
# Exercise each supported family so the generic PEM branch cannot mask a
# regression in OpenPGP, SSH2, or PuTTY detection.
while IFS='|' read -r mutation_label private_key_header; do
  private_key_mutation_zip="$build_dir/rejected-private-key-content-$mutation_label.zip"
  private_key_entry="clm-overseer-suite/credentials/runtime-cache-$mutation_label.dat"
  cp "$zip_path" "$private_key_mutation_zip"
  php -r '
    $archive = new ZipArchive();
    if ( true !== $archive->open( $argv[1] ) ) {
      fwrite( STDERR, "Could not open the private-key content mutation.\n" );
      exit( 1 );
    }
    if ( ! $archive->addFromString( $argv[2], $argv[3] . "\nrelease-policy-test\n" ) ) {
      fwrite( STDERR, "Could not add the private-key content mutation.\n" );
      exit( 1 );
    }
    $archive->close();
  ' "$private_key_mutation_zip" "$private_key_entry" "$private_key_header"
  if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$private_key_mutation_zip" >"$build_dir/private-key-mutation-output.txt" 2>&1; then
    fail "the archive inspector accepted $mutation_label private-key content under an unrecognized filename."
  fi
  if ! grep -q 'forbidden release artifact present' "$build_dir/private-key-mutation-output.txt"; then
    fail "the archive inspector rejected the $mutation_label private-key content mutation for an unexpected reason."
  fi
done <<'PRIVATE_KEY_CONTENT_MUTATIONS'
pkcs8|-----BEGIN PRIVATE KEY-----
encrypted-pkcs8|-----BEGIN ENCRYPTED PRIVATE KEY-----
rsa-pem|-----BEGIN RSA PRIVATE KEY-----
openssh|-----BEGIN OPENSSH PRIVATE KEY-----
openpgp|-----BEGIN PGP PRIVATE KEY BLOCK-----
ssh2|---- BEGIN SSH2 ENCRYPTED PRIVATE KEY ----
putty|PuTTY-User-Key-File-3: ssh-ed25519
PRIVATE_KEY_CONTENT_MUTATIONS

# ZIP path syntax and UNIX file type metadata must agree. Type-zero/DOS
# metadata remains accepted, but a claimed directory cannot masquerade as a
# regular path or vice versa.
while IFS='|' read -r mutation_label mutation_entry mutation_mode; do
  type_mutation_zip="$build_dir/rejected-path-type-$mutation_label.zip"
  cp "$zip_path" "$type_mutation_zip"
  php -r '
    $archive = new ZipArchive();
    if ( true !== $archive->open( $argv[1] ) ) {
      fwrite( STDERR, "Could not open the path-type mutation.\n" );
      exit( 1 );
    }
    if (
      ! $archive->addFromString( $argv[2], "" )
      || ! $archive->setExternalAttributesName( $argv[2], ZipArchive::OPSYS_UNIX, intval( $argv[3], 8 ) << 16 )
      || ! $archive->close()
    ) {
      fwrite( STDERR, "Could not finalize the path-type mutation.\n" );
      exit( 1 );
    }
  ' "$type_mutation_zip" "$mutation_entry" "$mutation_mode"
  if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$type_mutation_zip" >"$build_dir/path-type-mutation-output.txt" 2>&1; then
    fail "the archive inspector accepted inconsistent path/type metadata: $mutation_entry"
  fi
  if ! grep -q 'entry path and filesystem type disagree' "$build_dir/path-type-mutation-output.txt"; then
    fail "the archive inspector rejected $mutation_entry for an unexpected reason."
  fi
done <<'PATH_TYPE_MUTATIONS'
directory-type-on-file|clm-overseer-suite/cache/runtime-state.dat|040755
file-type-on-directory|clm-overseer-suite/cache/runtime-state/|0100644
PATH_TYPE_MUTATIONS

# Directory records are metadata only. A trailing-slash entry with content can
# otherwise conceal credentials from every non-directory content check.
directory_payload_mutation_zip="$build_dir/rejected-directory-payload.zip"
directory_payload_entry="clm-overseer-suite/cache/credential-cache/"
cp "$zip_path" "$directory_payload_mutation_zip"
php -r '
  $archive = new ZipArchive();
  if ( true !== $archive->open( $argv[1] ) ) {
    fwrite( STDERR, "Could not open the directory-payload mutation.\n" );
    exit( 1 );
  }
  if (
    ! $archive->addFromString( $argv[2], "-----BEGIN OPENSSH PRIVATE KEY-----\n" )
    || ! $archive->setExternalAttributesName( $argv[2], ZipArchive::OPSYS_UNIX, 0040755 << 16 )
    || ! $archive->close()
  ) {
    fwrite( STDERR, "Could not finalize the directory-payload mutation.\n" );
    exit( 1 );
  }
' "$directory_payload_mutation_zip" "$directory_payload_entry"
if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$directory_payload_mutation_zip" >"$build_dir/directory-payload-mutation-output.txt" 2>&1; then
  fail 'the archive inspector accepted hidden content in a directory entry.'
fi
if ! grep -q 'directory entry contains a payload' "$build_dir/directory-payload-mutation-output.txt"; then
  fail 'the archive inspector rejected the directory-payload mutation for an unexpected reason.'
fi

# Private-key content must remain forbidden after the former 8192-byte prefix
# boundary, including when it is stored under an otherwise innocuous name.
padded_private_key_mutation_zip="$build_dir/rejected-padded-private-key-content.zip"
padded_private_key_entry="clm-overseer-suite/cache/runtime-state.dat"
cp "$zip_path" "$padded_private_key_mutation_zip"
php -r '
  $archive = new ZipArchive();
  if ( true !== $archive->open( $argv[1] ) ) {
    fwrite( STDERR, "Could not open the padded private-key content mutation.\n" );
    exit( 1 );
  }
  $content = str_repeat( "A", 16 * 1024 ) . "\n-----BEGIN OPENSSH PRIVATE KEY-----\nrelease-policy-test\n";
  if ( ! $archive->addFromString( $argv[2], $content ) ) {
    fwrite( STDERR, "Could not add the padded private-key content mutation.\n" );
    exit( 1 );
  }
  if ( ! $archive->close() ) {
    fwrite( STDERR, "Could not finalize the padded private-key content mutation.\n" );
    exit( 1 );
  }
' "$padded_private_key_mutation_zip" "$padded_private_key_entry"
if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$padded_private_key_mutation_zip" >"$build_dir/padded-private-key-mutation-output.txt" 2>&1; then
  fail 'the archive inspector accepted private-key content beyond the former 8192-byte prefix boundary.'
fi
if ! grep -q 'forbidden release artifact present' "$build_dir/padded-private-key-mutation-output.txt"; then
  fail 'the archive inspector rejected the padded private-key content mutation for an unexpected reason.'
fi

# ZipArchive::CHECKCONS and getFromIndex() do not reliably reject a payload
# whose bytes no longer match its central-directory CRC, so exercise the
# inspector's explicit per-entry integrity check.
crc_mutation_zip="$build_dir/rejected-crc-mismatch.zip"
crc_mutation_entry="clm-overseer-suite/cache/release-integrity.dat"
cp "$zip_path" "$crc_mutation_zip"
php -r '
  $archive = new ZipArchive();
  $payload = "clm-release-crc-policy-test-original";
  if ( true !== $archive->open( $argv[1] ) ) {
    fwrite( STDERR, "Could not open the CRC mutation.\n" );
    exit( 1 );
  }
  if ( ! $archive->addFromString( $argv[2], $payload ) ) {
    fwrite( STDERR, "Could not add the CRC mutation.\n" );
    exit( 1 );
  }
  if ( ! $archive->setCompressionName( $argv[2], ZipArchive::CM_STORE ) || ! $archive->close() ) {
    fwrite( STDERR, "Could not finalize the CRC mutation.\n" );
    exit( 1 );
  }
  $bytes  = file_get_contents( $argv[1] );
  $offset = is_string( $bytes ) ? strpos( $bytes, $payload ) : false;
  if ( false === $offset || false !== strpos( $bytes, $payload, $offset + 1 ) ) {
    fwrite( STDERR, "Could not locate the unique CRC mutation payload.\n" );
    exit( 1 );
  }
  $bytes[ $offset ] = "X";
  if ( strlen( $bytes ) !== file_put_contents( $argv[1], $bytes ) ) {
    fwrite( STDERR, "Could not corrupt the CRC mutation payload.\n" );
    exit( 1 );
  }
' "$crc_mutation_zip" "$crc_mutation_entry"
if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$crc_mutation_zip" >"$build_dir/crc-mutation-output.txt" 2>&1; then
  fail 'the archive inspector accepted entry content with a mismatched CRC.'
fi
# Newer libzip releases fail the entry read on CRC mismatch instead of
# returning the corrupted bytes, so the inspector reports 'entry cannot be
# inspected' rather than 'entry failed CRC validation'. Both prove the
# tampered payload is rejected; accept either rejection reason.
if ! grep -Eq 'entry (failed CRC validation|cannot be inspected)' "$build_dir/crc-mutation-output.txt"; then
  fail 'the archive inspector rejected the CRC mutation for an unexpected reason.'
fi

# The two builds differ only in the Update URI header, and each must be refused
# as the other. A hand-installed ZIP without the header would let WordPress.org
# offer it updates by folder name; a WordPress.org ZIP with it is rejected there.
if php "$plugin_dir/bin/inspect-zip.php" ${other_inspect_flags[@]+"${other_inspect_flags[@]}"} "$zip_path" >"$build_dir/other-target-output.txt" 2>&1; then
  fail 'the archive inspector accepted this build as the other build target.'
fi
if ! grep -Eq 'declares an Update URI|is missing its Update URI' "$build_dir/other-target-output.txt"; then
  fail 'the archive inspector rejected the other build target for an unexpected reason.'
fi
update_uri_mutation_zip="$build_dir/rejected-update-uri.zip"
cp "$zip_path" "$update_uri_mutation_zip"
php -r '
  $archive = new ZipArchive();
  if ( true !== $archive->open( $argv[1] ) ) {
    fwrite( STDERR, "Could not open the Update URI mutation.\n" );
    exit( 1 );
  }
  $name   = "clm-overseer-suite/clm-overseer-suite.php";
  $source = $archive->getFromName( $name );
  $line   = " * Update URI: https://github.com/joashrajin/congregation-assistant/tree/main/wordpress-plugin/clm-overseer-suite\n";
  if ( ! is_string( $source ) ) {
    fwrite( STDERR, "Could not read the plugin header for the Update URI mutation.\n" );
    exit( 1 );
  }
  if ( "wporg" === $argv[2] ) {
    $mutated = str_replace( " * Text Domain:", $line . " * Text Domain:", $source );
  } else {
    $mutated = str_replace( $line, " * Update URI: https://example.invalid/other-plugin\n", $source );
  }
  if ( $mutated === $source || ! $archive->addFromString( $name, $mutated ) ) {
    fwrite( STDERR, "Could not add the Update URI mutation.\n" );
    exit( 1 );
  }
  $archive->close();
' "$update_uri_mutation_zip" "$build_target"
if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$update_uri_mutation_zip" >"$build_dir/update-uri-mutation-output.txt" 2>&1; then
  fail 'the archive inspector accepted a changed Update URI header.'
fi
if ! grep -Eq 'declares an Update URI|is missing its Update URI' "$build_dir/update-uri-mutation-output.txt"; then
  fail 'the archive inspector rejected the Update URI mutation for an unexpected reason.'
fi

# The readme lists only recent releases, so the full history must ship too.
changelog_mutation_zip="$build_dir/rejected-missing-changelog.zip"
cp "$zip_path" "$changelog_mutation_zip"
php -r '
  $archive = new ZipArchive();
  if ( true !== $archive->open( $argv[1] ) ) {
    fwrite( STDERR, "Could not open the changelog mutation.\n" );
    exit( 1 );
  }
  if ( ! $archive->deleteName( "clm-overseer-suite/changelog.txt" ) ) {
    fwrite( STDERR, "Could not remove changelog.txt for the changelog mutation.\n" );
    exit( 1 );
  }
  $archive->close();
' "$changelog_mutation_zip"
if php "$plugin_dir/bin/inspect-zip.php" ${inspect_flags[@]+"${inspect_flags[@]}"} "$changelog_mutation_zip" >"$build_dir/changelog-mutation-output.txt" 2>&1; then
  fail 'the archive inspector accepted an archive without changelog.txt.'
fi
if ! grep -q 'required entry is missing: clm-overseer-suite/changelog.txt' "$build_dir/changelog-mutation-output.txt"; then
  fail 'the archive inspector rejected the changelog mutation for an unexpected reason.'
fi

printf 'Built %s\n' "$zip_path"
