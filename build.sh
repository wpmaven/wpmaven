#!/bin/bash
#
# Builds dist/wpmaven-ai.zip, the WPMaven plugin as WordPress.org ships it
# (its slug there is wpmaven-ai), from this repository:
#
#   bash build.sh                 installs the app's packages (npm ci), then builds
#   SKIP_INSTALL=1 bash build.sh  builds with the packages already installed
#
# plugin/                the plugin's PHP, copied as it is
# app/                   the admin app (React, TypeScript), built by webpack
#                        into the plugin's assets/
# packages/webmaven-ui/  the shared interface packages the app compiles
#                        from their source
#
# Needs Node.js 20 or later, npm, and zip: on Linux and macOS as they are,
# on Windows inside WSL (the npm build sets its variables the Unix way).

set -euo pipefail
cd "$(dirname "$0")"

VERSION=$(grep -E '^[[:space:]]*\*[[:space:]]*Version:' plugin/wpmaven.php | head -1 | sed -E 's/.*Version:[[:space:]]*//' | tr -d '\r')
if [ -z "$VERSION" ]; then
    echo "❌ Could not read Version from plugin/wpmaven.php"
    exit 1
fi
SLUG="wpmaven-ai"
OUT="dist/$SLUG"

echo "🚀 Building WPMaven ${VERSION}..."
rm -rf dist
mkdir -p "$OUT/assets"

if [ -z "${SKIP_INSTALL:-}" ]; then
    echo "📦 Installing the app's packages..."
    (cd app && npm ci --no-audit --no-fund)
fi

echo "📦 Building the app..."
(cd app && npm run build)

# The app (dashboard.js and dashboard.css), every lazy chunk with its own
# stylesheet, and the license notes the minifier moves out of a chunk.
cp app/dist/*.js app/dist/*.css "$OUT/assets/"
for notes in app/dist/*.LICENSE.txt; do
    if [ -f "$notes" ]; then cp "$notes" "$OUT/assets/"; fi
done
# The app's static files: its fonts (served by the plugin itself), the
# visitor statistics script, and the Markdown library.
cp -r app/assets/* "$OUT/assets/"

echo "🔧 Copying the plugin..."
cp -r plugin/. "$OUT/"
# The directory reads the release from readme.txt's Stable tag. (No sed -i:
# macOS's sed would take -E as a backup suffix and leave readme.txt-E in the zip.)
sed -E "s/^(Stable tag:[[:space:]]*).*/\1${VERSION}/" "$OUT/readme.txt" > "$OUT/readme.txt.new"
mv "$OUT/readme.txt.new" "$OUT/readme.txt"

# A vendored script's last line names its source map (marked.umd.js.map,
# purify.min.js.map), which the zip does not ship: that line goes, so no file
# points to one that is not there. The code itself stays as released.
while IFS= read -r -d '' script; do
    map=$(sed -n -E 's@^//# sourceMappingURL=([^[:space:]]+\.map)[[:space:]]*$@\1@p' "$script" | tail -n 1)
    if [ -n "$map" ] && [ ! -f "$(dirname "$script")/$map" ]; then
        sed -E '/^\/\/# sourceMappingURL=/d' "$script" > "$script.new"
        mv "$script.new" "$script"
    fi
done < <(find "$OUT" -name '*.js' -type f -print0)

echo "📦 Creating the zip..."
(cd dist && zip -9 -X -r -q "$SLUG.zip" "$SLUG" -x "*.DS_Store" "*/README.md" "*/CHANGELOG.md")

echo "✅ dist/$SLUG.zip ($(wc -c < "dist/$SLUG.zip" | tr -d ' ') bytes)"
