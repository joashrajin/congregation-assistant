#!/usr/bin/env bash
set -euo pipefail

readonly package_name='com.congregation_assistant.debug'
readonly activity_name='za.org.congregationassistant.MainActivity'
readonly component_name="${package_name}/${activity_name}"
readonly device_ui_tree='/sdcard/clm-target-os-launch.xml'

ui_tree_file="$(mktemp)"
cleanup() {
    rm -f "$ui_tree_file"
    adb shell rm -f "$device_ui_tree" >/dev/null 2>&1 || true
}
trap cleanup EXIT

adb install -r app/build/outputs/apk/debug/app-debug.apk
adb shell pm clear "$package_name"
adb shell am force-stop "$package_name"
adb logcat -c

launch_output="$(adb shell am start -W -n "$component_name")"
printf '%s\n' "$launch_output"
[[ "$launch_output" == *'Status: ok'* ]]
[[ "$launch_output" == *"Activity: ${component_name}"* ]]

ui_ready=false
for _attempt in {1..20}; do
    if adb shell uiautomator dump "$device_ui_tree" >/dev/null 2>&1 \
        && adb exec-out cat "$device_ui_tree" > "$ui_tree_file"; then
        ui_tree="$(<"$ui_tree_file")"
        if [[ "$ui_tree" == *"package=\"${package_name}\""* \
            && "$ui_tree" == *'text="Congregation Assistant"'* \
            && "$ui_tree" == *'text="Scan pairing QR code"'* ]]; then
            ui_ready=true
            break
        fi
    fi
    sleep 1
done
[[ "$ui_ready" == true ]]

activity_state="$(adb shell dumpsys activity activities)"
[[ "$activity_state" =~ topResumedActivity=.*${component_name} ]]

app_pid="$(adb shell pidof "$package_name")"
[[ -n "$app_pid" ]]
app_log="$(adb logcat -d -v brief --pid="$app_pid")"
printf '%s\n' "$app_log"
if [[ "$app_log" == *'FATAL EXCEPTION'* \
    || "$app_log" == *"Process: ${package_name}"* ]]; then
    echo 'The target-OS app process crashed during launch.' >&2
    exit 1
fi

echo 'Android target-OS launch smoke passed.'
