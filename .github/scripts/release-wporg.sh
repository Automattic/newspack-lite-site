#!/usr/bin/env bash
#
# Publish a built release to the WordPress.org plugin repository (SVN).
#
# Two things go out in one commit:
#   - the plugin: release/<slug>/ replaces trunk and is copied to
#     tags/<version>. Skipped when that tag already exists, so a re-run never
#     rewrites a published version.
#   - the listing images: .wordpress-org/ mirrors to the SVN assets/ directory.
#     This runs on every deploy, so a banner or screenshot change reaches the
#     plugin page even when the version is already published.
#
# Run from the repository root, after `npm run release:archive`.
#
# Required environment:
#   WP_ORG_PLUGIN_SLUG      WordPress.org slug; also the release/ subdirectory.
#   WP_ORG_PLUGIN_VERSION   Version being published, e.g. 1.2.3.
#   WP_ORG_USERNAME         WordPress.org SVN username (not needed for a dry run).
#   WP_ORG_PASSWORD         WordPress.org SVN password (not needed for a dry run).
# Optional:
#   WP_ORG_ASSETS_DIR       Directory holding the listing images. Defaults to
#                           .wordpress-org.
#   WP_ORG_DRY_RUN          "true" prints the pending SVN changes and commits
#                           nothing.

set -euo pipefail

: "${WP_ORG_PLUGIN_SLUG:?WP_ORG_PLUGIN_SLUG is required}"
: "${WP_ORG_PLUGIN_VERSION:?WP_ORG_PLUGIN_VERSION is required}"
DRY_RUN="${WP_ORG_DRY_RUN:-false}"
if [ "$DRY_RUN" != "true" ]; then
  : "${WP_ORG_USERNAME:?WP_ORG_USERNAME is required}"
  : "${WP_ORG_PASSWORD:?WP_ORG_PASSWORD is required}"
fi

SVN_URL="https://plugins.svn.wordpress.org/$WP_ORG_PLUGIN_SLUG"
SVN_DIR="release/svn"
BUILD_DIR="release/$WP_ORG_PLUGIN_SLUG"
ASSETS_DIR="${WP_ORG_ASSETS_DIR:-.wordpress-org}"
VERSION="$WP_ORG_PLUGIN_VERSION"

if [ ! -d "$BUILD_DIR" ]; then
  echo "::error::$BUILD_DIR not found. Run release:archive before this script."
  exit 1
fi

# WordPress.org reads the version from the main file's header (readme.txt says
# `Stable tag: trunk`), so the header is what an update check sees. Refuse to
# publish a build whose header disagrees with the version being tagged.
header_line=$( grep -m1 -iE '^[[:space:]]*\*?[[:space:]]*Version:' "$BUILD_DIR/$WP_ORG_PLUGIN_SLUG.php" || true )
header_version=$( printf '%s' "$header_line" | sed -E 's/.*[Vv]ersion:[[:space:]]*//; s/[[:space:]].*$//' )
if [ "$header_version" != "$VERSION" ]; then
  echo "::error::$BUILD_DIR/$WP_ORG_PLUGIN_SLUG.php declares version '${header_version:-none}' but this deploy is publishing $VERSION."
  exit 1
fi

# Decide whether the plugin itself needs publishing. Only a "not found" answer
# means the tag is missing: any other failure (network, rate limit) must stop
# the run, or it would read as "not published" and overwrite a live version.
publish_plugin=true
if ls_error=$( svn ls "$SVN_URL/tags/$VERSION" 2>&1 >/dev/null ); then
  publish_plugin=false
  echo "::notice::Version $VERSION is already on WordPress.org. Checking the listing images only."
elif ! printf '%s' "$ls_error" | grep -qE 'E200009|W160013|non-existent'; then
  echo "::error::Could not check WordPress.org for tag $VERSION: $ls_error"
  exit 1
fi

# Brief pause to avoid a 429 from the WordPress.org SVN server.
sleep 3

# Check out only what this run changes. tags/ stays empty locally: adding one
# new tag does not need every earlier release downloaded.
rm -rf "$SVN_DIR"
svn checkout -q --depth immediates "$SVN_URL" "$SVN_DIR"
svn update -q --set-depth infinity "$SVN_DIR/assets"

if [ "$publish_plugin" = "true" ]; then
  svn update -q --set-depth infinity "$SVN_DIR/trunk"
  rm -rf "$SVN_DIR/trunk"
  cp -R "$BUILD_DIR" "$SVN_DIR/trunk"
  cp -R "$BUILD_DIR" "$SVN_DIR/tags/$VERSION"
fi

if [ -d "$ASSETS_DIR" ]; then
  rsync -rc --delete --exclude='.DS_Store' "$ASSETS_DIR/" "$SVN_DIR/assets/"
fi

cd "$SVN_DIR"

# Stage additions and deletions. The path starts at column 9 of `svn stat`;
# the trailing `@` stops SVN reading an `@` in a file name as a revision.
svn stat | { grep '^?' || true; } | cut -c9- | while IFS= read -r path; do
  svn add -q "$path@"
done
svn stat | { grep '^!' || true; } | cut -c9- | while IFS= read -r path; do
  svn rm -q --force "$path@"
done

# Without a MIME type, WordPress.org serves an image as a download instead of
# showing it on the plugin page.
set_mime_type() {
  local extension="$1" mime_type="$2" file
  for file in assets/*."$extension"; do
    [ -e "$file" ] || continue
    svn propset -q svn:mime-type "$mime_type" "$file@"
  done
}
set_mime_type png image/png
set_mime_type jpg image/jpeg
set_mime_type gif image/gif
set_mime_type svg image/svg+xml

changes=$( svn stat )
if [ -z "$changes" ]; then
  echo "::notice::WordPress.org already matches this build. Nothing to commit."
  exit 0
fi

if [ "$publish_plugin" = "true" ]; then
  message="Deploy version $VERSION"
else
  message="Update listing assets"
fi

echo "Pending changes ($message):"
# Collapse the new tag to one line; it is a copy of trunk.
printf '%s\n' "$changes" | { grep -vE "^A[[:space:]]+tags/$VERSION/" || true; }

if [ "$DRY_RUN" = "true" ]; then
  echo "::notice::Dry run. Nothing was committed to WordPress.org."
  exit 0
fi

svn ci -q --non-interactive --no-auth-cache --username "$WP_ORG_USERNAME" --password "$WP_ORG_PASSWORD" -m "$message"
echo "::notice::Committed to WordPress.org: $message"
