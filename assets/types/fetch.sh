#!/usr/bin/env bash
# Downloads the declarations Stimulus publishes on npm into assets/types/vendor/, at the version pinned in importmap.php.
set -euo pipefail
cd "$(dirname "$0")/../.."

version="$(sed -n "s/^ *'@hotwired\/stimulus' => \['version' => '\([^']*\)'\],$/\1/p" importmap.php)"
target=assets/types/vendor/@hotwired/stimulus

if [ -z "$version" ]; then
    echo "No @hotwired/stimulus version found in importmap.php" >&2
    exit 1
fi

if [ "$(cat "$target/.version" 2>/dev/null)" = "$version" ]; then
    exit 0
fi

rm -rf "$target"
mkdir -p "$target"
curl -L --fail --no-progress-meter "https://registry.npmjs.org/@hotwired/stimulus/-/stimulus-${version}.tgz" \
    | tar -xz -C "$target" --strip-components=3 package/dist/types
# Written last, so that an interrupted download is repeated on the next run.
echo "$version" > "$target/.version"
