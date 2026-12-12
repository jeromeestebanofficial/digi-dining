#!/usr/bin/env bash
# apply-hardening.sh
#
# Run ONCE after `npx cap add android` (or `pnpm exec cap add android`).
# Patches the generated android/ directory with release-hardened configuration:
#
#   1. Copies ProGuard rules           → android/app/proguard-rules.pro
#   2. Copies network security config  → android/app/src/main/res/xml/
#   3. Patches AndroidManifest.xml     → usesCleartextTraffic=false, networkSecurityConfig,
#                                         permissions for BackgroundFetch
#   4. Patches android/app/build.gradle → signing config + R8 minification
#   5. Creates keystore.properties.example in android/
#   6. Adds android/keystore.properties to .gitignore
#
# Usage (from apps/frontend/):
#   bash android-setup/apply-hardening.sh
#
# Requirements: bash, sed, xmllint (optional, for validation)
# Platform: works on Windows via Git Bash / WSL.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FRONTEND_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
ANDROID_DIR="$FRONTEND_DIR/android"

if [ ! -d "$ANDROID_DIR" ]; then
  echo "ERROR: android/ directory not found."
  echo "Run 'pnpm exec cap add android' first (requires Node >=22)."
  exit 1
fi

APP_DIR="$ANDROID_DIR/app"
MANIFEST="$APP_DIR/src/main/AndroidManifest.xml"
BUILD_GRADLE="$APP_DIR/build.gradle"
RES_XML_DIR="$APP_DIR/src/main/res/xml"

echo "── DigiDining Android hardening ──────────────────────────────────────────"

# ── 1. ProGuard rules ──────────────────────────────────────────────────────────
echo "[1/6] Copying ProGuard rules..."
cp "$SCRIPT_DIR/proguard-rules.pro" "$APP_DIR/proguard-rules.pro"
echo "      → $APP_DIR/proguard-rules.pro"

# ── 2. Network security config ────────────────────────────────────────────────
echo "[2/6] Copying network_security_config.xml..."
mkdir -p "$RES_XML_DIR"
cp "$SCRIPT_DIR/network_security_config.xml" "$RES_XML_DIR/network_security_config.xml"
echo "      → $RES_XML_DIR/network_security_config.xml"

# ── 3. Patch AndroidManifest.xml ──────────────────────────────────────────────
echo "[3/6] Patching AndroidManifest.xml..."

# 3a. Disable cleartext traffic and add networkSecurityConfig on the <application> tag.
# We only add the attributes if they aren't already present.
if ! grep -q 'android:usesCleartextTraffic' "$MANIFEST"; then
  sed -i 's|android:label="@string/app_name"|android:label="@string/app_name"\n        android:usesCleartextTraffic="false"\n        android:networkSecurityConfig="@xml/network_security_config"|' "$MANIFEST"
  echo "      + usesCleartextTraffic=false, networkSecurityConfig"
fi

# 3b. Remove any existing allowMixedContent / usesCleartextTraffic="true" from
#     Capacitor's debug default if present (paranoia guard).
sed -i 's/android:usesCleartextTraffic="true"/android:usesCleartextTraffic="false"/' "$MANIFEST"

# 3c. Required permissions (idempotent: adds only if not already present).
add_permission() {
  local perm="$1"
  if ! grep -q "$perm" "$MANIFEST"; then
    sed -i "/<manifest /a\\    <uses-permission android:name=\"$perm\" />" "$MANIFEST"
    echo "      + permission: $perm"
  fi
}

add_permission "android.permission.INTERNET"
add_permission "android.permission.ACCESS_NETWORK_STATE"
add_permission "android.permission.RECEIVE_BOOT_COMPLETED"
add_permission "android.permission.FOREGROUND_SERVICE"
# BackgroundFetch requires scheduling exact alarms on Android 12+.
add_permission "android.permission.SCHEDULE_EXACT_ALARM"
# Local notifications
add_permission "android.permission.POST_NOTIFICATIONS"
# Wake lock for BackgroundFetch
add_permission "android.permission.WAKE_LOCK"

echo "      → $MANIFEST patched"

# ── 4. Patch build.gradle — signing + R8 ─────────────────────────────────────
echo "[4/6] Patching android/app/build.gradle (signing + R8)..."

# 4a. Add keystore properties loader at the top (after first line).
if ! grep -q 'keystorePropertiesFile' "$BUILD_GRADLE"; then
  cat > /tmp/ksp_block.txt << 'GROOVY'

def keystorePropertiesFile = rootProject.file("keystore.properties")
def keystoreProperties = new Properties()
if (keystorePropertiesFile.exists()) {
    keystoreProperties.load(new FileInputStream(keystorePropertiesFile))
}

GROOVY
  # Insert after the first line (apply plugin line).
  sed -i "1r /tmp/ksp_block.txt" "$BUILD_GRADLE"
  echo "      + keystore.properties loader"
fi

# 4b. Add signingConfigs block and update release buildType.
#     We use a Python helper for multi-line Groovy edits because sed
#     doesn't handle multi-line well on all platforms.
python3 - "$BUILD_GRADLE" << 'PYEOF'
import sys, re

path = sys.argv[1]
with open(path, 'r') as f:
    content = f.read()

# Add signingConfigs block inside the android { } block if not present.
if 'signingConfigs' not in content:
    signing_block = """
    signingConfigs {
        release {
            storeFile     file(keystoreProperties['storeFile'])
            storePassword keystoreProperties['storePassword']
            keyAlias      keystoreProperties['keyAlias']
            keyPassword   keystoreProperties['keyPassword']
        }
    }
"""
    content = content.replace('    buildTypes {', signing_block + '    buildTypes {', 1)

# Replace the release buildType to enable R8 + signing.
release_replacement = """        release {
            debuggable          false
            minifyEnabled       true
            shrinkResources     true
            signingConfig       signingConfigs.release
            proguardFiles(
                getDefaultProguardFile('proguard-android-optimize.txt'),
                'proguard-rules.pro'
            )
        }"""
content = re.sub(
    r'        release \{[^}]*\}',
    release_replacement,
    content,
    flags=re.DOTALL
)

with open(path, 'w') as f:
    f.write(content)
print("      + signingConfigs block + R8 release buildType")
PYEOF

echo "      → $BUILD_GRADLE patched"

# ── 5. keystore.properties.example ────────────────────────────────────────────
echo "[5/6] Copying keystore.properties.example..."
cp "$SCRIPT_DIR/keystore.properties.example" "$ANDROID_DIR/keystore.properties.example"
mkdir -p "$ANDROID_DIR/keystore"
touch "$ANDROID_DIR/keystore/.gitkeep"
echo "      → $ANDROID_DIR/keystore.properties.example"
echo "      NEXT: copy to keystore.properties and fill in real credentials."
echo "      NEXT: generate keystore — see keystore.properties.example for keytool command."

# ── 6. Update .gitignore ──────────────────────────────────────────────────────
echo "[6/6] Updating android/.gitignore..."
ANDROID_GITIGNORE="$ANDROID_DIR/.gitignore"
add_to_gitignore() {
  local entry="$1"
  if ! grep -qF "$entry" "$ANDROID_GITIGNORE" 2>/dev/null; then
    echo "$entry" >> "$ANDROID_GITIGNORE"
    echo "      + $entry"
  fi
}

add_to_gitignore "keystore.properties"
add_to_gitignore "keystore/*.jks"
add_to_gitignore "keystore/*.keystore"
add_to_gitignore "*.jks"

echo ""
echo "── Hardening complete ────────────────────────────────────────────────────"
echo ""
echo "Next steps:"
echo "  1. Generate the release keystore (see keystore.properties.example)."
echo "  2. Copy keystore.properties.example → android/keystore.properties"
echo "     and fill in real passwords. NEVER commit this file."
echo "  3. Store keystore + passwords as GitHub Secrets for CI:"
echo "       KEYSTORE_BASE64, KEYSTORE_PASSWORD, KEY_ALIAS, KEY_PASSWORD"
echo "  4. Build release APK:"
echo "       cd android && ./gradlew assembleRelease"
echo "       # APK: android/app/build/outputs/apk/release/app-release.apk"
echo "  5. Install on pilot device:"
echo "       adb install android/app/build/outputs/apk/release/app-release.apk"
echo ""
