#!/usr/bin/env bash
# Check a release ZIP built by `make package`.
# Usage: tools/check-package.sh LearningObjectAdapter-X.Y.Z.zip X.Y.Z
set -euo pipefail

zip_file="${1:?Usage: $0 ZIP VERSION}"
version="${2:?Usage: $0 ZIP VERSION}"
root="LearningObjectAdapter"
status=0

fail() {
    echo "::error::$1"
    status=1
}

listing="$(unzip -Z1 "$zip_file")"

if grep -qv "^$root/" <<< "$listing"; then
    fail "Every entry must be inside $root/."
fi

for required in \
    Module.php LICENSE config/module.ini config/module.config.php \
    src/Service/ScormPackageManager.php src/Media/Ingester/LearningObject.php \
    src/Media/Renderer/LearningObject.php view/common/scorm-package.phtml \
    asset/css/learning-object.css asset/img/learning-object-thumb.png language/es.mo; do
    grep -qxF "$root/$required" <<< "$listing" || fail "Missing $required."
done

# Development, test and agent tooling must stay out of the release.
forbidden='^'"$root"'/(\.agents/|\.claude/|\.github/|test/|tests/|vendor/|tools/|node_modules/|coverage|AGENTS\.md|CLAUDE\.md|Makefile|composer\.lock|docker-compose\.yml|blueprint\.json|codecov\.yml|\.git|\.phpunit|[^/]+\.zip$)'
if unexpected="$(grep -E "$forbidden" <<< "$listing")"; then
    fail "Unexpected files in the package:"$'\n'"$unexpected"
fi

module_ini="$(unzip -p "$zip_file" "$root/config/module.ini" || true)"
if ! grep -Eq "^version[[:space:]]*=[[:space:]]*\"${version//./\\.}\"$" <<< "$module_ini"; then
    fail "config/module.ini does not declare version \"$version\"."
fi

if [ "$status" -eq 0 ]; then
    echo "$zip_file: $(wc -l <<< "$listing") entries, version $version."
fi
exit "$status"
