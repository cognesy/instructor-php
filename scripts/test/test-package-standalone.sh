#!/usr/bin/env bash
set -euo pipefail

root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
package="${1:-}"

if (($# != 1)) || [[ ! "$package" =~ ^[a-z0-9][a-z0-9-]*$ ]]; then
    echo "Usage: $0 <package>" >&2
    exit 2
fi

package_dir="$root_dir/packages/$package"
if [[ ! -f "$package_dir/composer.json" ]]; then
    echo "No Composer manifest in packages/$package." >&2
    exit 2
fi

fixture="$(mktemp -d "${TMPDIR:-/tmp}/instructor-standalone.XXXXXX")"
trap 'rm -rf -- "$fixture"' EXIT

# Copy the package's tracked files from the working tree, including local edits.
# Resolve released dependencies with no package or monorepo vendor directory.
(
    cd "$package_dir"
    git ls-files -z -- . ':(exclude)composer.lock' | COPYFILE_DISABLE=1 tar --null -T - -cf -
) | tar -xf - -C "$fixture"

composer --working-dir="$fixture" install --no-interaction --prefer-dist --no-progress
composer --working-dir="$fixture" run tests
