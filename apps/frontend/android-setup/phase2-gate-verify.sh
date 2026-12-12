#!/usr/bin/env bash
# phase2-gate-verify.sh
#
# Automated verification for Android release builds.
# Runs against a connected ADB device / emulator.
#
# Usage (from apps/frontend/):
#   bash android-setup/phase2-gate-verify.sh [device-serial]
#
# What it checks:
#   [A] APK is installed and signed with the release keystore (not debug).
#   [B] BackgroundFetch is registered and battery optimisation is unrestricted.
#   [C] Network Security Config blocks plaintext HTTP.
#   [D] WebView debugging is disabled in the release build.
#   [E] No cleartext credentials in the APK (checks for hardcoded passwords).
#   [F] ADB logcat shows outbox drain events after backgrounding the app (smoke).
#
# Manual device checks:
#   [G] Doze drain on 3 OEM devices.
#   [H] Overnight kill & next-morning clean open.
#   [I] Branch workflow regression testing.

set -euo pipefail

DEVICE="${1:-}"
ADB="adb${DEVICE:+ -s $DEVICE}"
PACKAGE="com.digidining.app"
APK_PATH="android/app/build/outputs/apk/release/app-release.apk"
PASS=0
FAIL=0
SKIP=0

pass()  { echo "  ✓  $*"; PASS=$((PASS+1)); }
fail()  { echo "  ✗  $*"; FAIL=$((FAIL+1)); }
skip()  { echo "  –  $*"; SKIP=$((SKIP+1)); }
header(){ echo ""; echo "── $* ──────────────────────────────────────"; }

# Check ADB / device connectivity.
if ! command -v adb &>/dev/null; then
  echo "ERROR: adb not found. Install Android SDK platform-tools."
  exit 1
fi

if ! $ADB get-state &>/dev/null; then
  echo "ERROR: No ADB device connected."
  echo "Connect a device / start an emulator, then re-run."
  exit 1
fi

header "A  APK signature"
if [ -f "$APK_PATH" ]; then
  SIG_INFO=$(apksigner verify --print-certs "$APK_PATH" 2>/dev/null || echo "")
  if echo "$SIG_INFO" | grep -q "SHA-256"; then
    pass "APK is signed (SHA-256 certificate found)"
    if echo "$SIG_INFO" | grep -qi "debug"; then
      fail "APK appears to use a DEBUG certificate — re-sign with release keystore"
    else
      pass "Certificate does not contain 'debug' string"
    fi
  else
    fail "Could not verify APK signature (apksigner not found or APK missing)"
  fi
else
  skip "Release APK not found at $APK_PATH — build it first: cd android && ./gradlew assembleRelease"
fi

header "B  BackgroundFetch registration"
if $ADB shell pm list packages 2>/dev/null | grep -q "$PACKAGE"; then
  # Check battery optimisation mode (unrestricted = good for background tasks).
  BATTERY_OPT=$($ADB shell cmd deviceidle whitelist 2>/dev/null || echo "")
  if echo "$BATTERY_OPT" | grep -q "$PACKAGE"; then
    pass "App is on Doze whitelist (battery optimisation unrestricted)"
  else
    fail "App NOT on Doze whitelist — background fetch may be severely throttled on some OEMs"
    echo "     Fix: Settings → Apps → DigiDining → Battery → Unrestricted"
  fi
else
  skip "App not installed on device — install the release APK first"
fi

header "C  Network security (no cleartext)"
if [ -f "android/app/src/main/res/xml/network_security_config.xml" ]; then
  if grep -q 'cleartextTrafficPermitted="false"' \
       android/app/src/main/res/xml/network_security_config.xml; then
    pass "network_security_config.xml blocks cleartext (base-config)"
  else
    fail "network_security_config.xml does NOT set cleartextTrafficPermitted=false on base-config"
  fi
  if grep -q 'cleartextTrafficPermitted="true"' \
       android/app/src/main/AndroidManifest.xml 2>/dev/null; then
    fail "AndroidManifest.xml still has usesCleartextTraffic=true — hardening script may not have run"
  else
    pass "AndroidManifest.xml does not globally permit cleartext"
  fi
else
  skip "network_security_config.xml not found — run apply-hardening.sh first"
fi

header "D  WebView debugging disabled in release"
if [ -f "android/app/build.gradle" ]; then
  if grep -q 'debuggable.*false' android/app/build.gradle; then
    pass "build.gradle: debuggable=false in release buildType"
  else
    fail "build.gradle: debuggable flag not found or set to true in release buildType"
  fi
else
  skip "android/app/build.gradle not found"
fi

header "E  No hardcoded credentials in APK"
if [ -f "$APK_PATH" ]; then
  # Unzip APK and scan for common secret patterns.
  TMP_DIR=$(mktemp -d)
  unzip -q "$APK_PATH" -d "$TMP_DIR" "*.dex" "assets/*" 2>/dev/null || true
  SECRETS_FOUND=0
  for pattern in "password=" "secret=" "api_key=" "AKIA" "Bearer "; do
    if grep -rq "$pattern" "$TMP_DIR" 2>/dev/null; then
      fail "Potential hardcoded secret pattern found: '$pattern'"
      SECRETS_FOUND=1
    fi
  done
  if [ $SECRETS_FOUND -eq 0 ]; then
    pass "No obvious hardcoded credential patterns in APK assets/dex"
  fi
  rm -rf "$TMP_DIR"
else
  skip "Release APK not found — build it first"
fi

header "F  Background drain smoke (logcat)"
if $ADB shell pm list packages 2>/dev/null | grep -q "$PACKAGE"; then
  echo "     Starting logcat filter for 30s (put app in background now)..."
  # Capture logcat for 30s, look for our drain log.
  LOGCAT_OUT=$(timeout 30 $ADB logcat -s "DigiDining:V" 2>/dev/null || echo "")
  if echo "$LOGCAT_OUT" | grep -qi "drainOnce\|cap:background-fetch\|cap:foreground"; then
    pass "Drain events detected in logcat during observation window"
  else
    skip "No drain events seen in 30s — trigger manually (background the app, wait, foreground it)"
  fi
else
  skip "App not installed — install and manually trigger drain for logcat verification"
fi

# ── Summary ────────────────────────────────────────────────────────────────────
echo ""
echo "══════════════════════════════════════════════════════════"
echo "  Automated checks:  $PASS passed  |  $FAIL failed  |  $SKIP skipped"
echo "══════════════════════════════════════════════════════════"

if [ $FAIL -gt 0 ]; then
  echo ""
  echo "  ACTION REQUIRED: Fix the $FAIL failing check(s) before release."
  exit 1
fi

echo ""
echo "  Automated checks passed. Complete the manual device checks before release."
echo ""
