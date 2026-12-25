#!/usr/bin/env bash
# Runs on a started emulator (see .github/workflows/mobile.yml): the
# integration test against the server on this machine, then the release APK
# ($1) opens and stays open. Screens and the device log go to build/device.
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p build/device
adb logcat -c
( i=0; while true; do adb exec-out screencap -p > "build/device/$(printf '%03d' $i).png" 2>/dev/null || true; i=$((i+1)); sleep 4; done ) &
shots=$!
finish() { kill $shots 2>/dev/null || true; adb logcat -d > build/device/logcat.txt || true; }
trap finish EXIT

# flutter sometimes installs the app and then never connects to it: only that
# (the time limit, code 124) gets a second try, a failing test does not
try() { timeout -k 10 600 flutter test integration_test --dart-define=API_BASE_URL=http://10.0.2.2:8765; }
code=0; try || code=$?
if [ $code = 124 ] || [ $code = 137 ]; then
  echo "no connection to the app in 10 minutes, once more"
  adb shell am force-stop com.masarerp.masar_erp || true
  code=0; try || code=$?
fi
[ $code = 0 ] || exit $code

app=com.masarerp.masar_erp
adb uninstall $app >/dev/null 2>&1 || true
adb install "$1"
adb shell monkey -p $app -c android.intent.category.LAUNCHER 1 >/dev/null
sleep 25
adb exec-out screencap -p > build/device/release.png
adb shell pidof $app || { echo "the release build closed by itself"; exit 1; }
if adb logcat -d | grep -E "FATAL EXCEPTION|E/flutter|E flutter"; then echo "the release build logged an error"; exit 1; fi
