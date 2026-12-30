#!/usr/bin/env bash
# Block until the connected emulator's framework services are usable, not just
# until sys.boot_completed flips. Preview system images (API 37) can report boot
# completion while system_server is still settling or restarting, which makes
# Gradle's installer fail with "cmd: Can't find service: package".
set -euo pipefail

readonly timeout_seconds="${DEVICE_READY_TIMEOUT_SECONDS:-300}"
readonly required_stable_checks="${DEVICE_READY_STABLE_CHECKS:-5}"
readonly required_services=(package activity input settings window)

# Bound every adb call so a wedged device cannot hang the job past the deadline.
adb_bounded() {
    if command -v timeout >/dev/null 2>&1; then
        timeout 20 adb "$@"
    else
        adb "$@"
    fi
}

device_ready() {
    [[ "$(adb_bounded shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" == '1' ]] || return 1
    local service
    for service in "${required_services[@]}"; do
        adb_bounded shell service check "$service" 2>/dev/null | grep -q ': found' || return 1
    done
    adb_bounded shell pm path android 2>/dev/null | grep -q '^package:' || return 1
    adb_bounded shell cmd package list packages android >/dev/null 2>&1 || return 1
}

deadline=$((SECONDS + timeout_seconds))
stable_checks=0
while (( stable_checks < required_stable_checks )); do
    if (( SECONDS >= deadline )); then
        echo "Device framework services were not stable within ${timeout_seconds}s." >&2
        adb_bounded shell getprop sys.boot_completed >&2 || true
        for service in "${required_services[@]}"; do
            adb_bounded shell service check "$service" >&2 || true
        done
        # `adb shell logcat` fails fast without a device; bare `adb logcat` waits.
        adb_bounded shell logcat -d -b crash >&2 || true
        exit 1
    fi
    if device_ready; then
        stable_checks=$((stable_checks + 1))
    else
        stable_checks=0
    fi
    sleep 2
done

echo "Device framework services stable for ${required_stable_checks} consecutive checks."
