#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../../.."
fixture="$(mktemp -d "${TMPDIR:-/tmp}/pages-artifact.XXXXXX")"
trap 'rm -rf -- "$fixture"' EXIT

cat > "$fixture/gh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
[[ "$*" == 'api --paginate --slurp repos/owner/repo/actions/runs/123/artifacts?per_page=100' ]]
attempt="$(cat "$MOCK_CALLS")"
printf '%s\n' "$((attempt + 1))" > "$MOCK_CALLS"
if ((attempt == 0)); then
  exit 1
fi
if ((attempt == 1)) || [[ "$MOCK_RESULT" == missing ]]; then
  echo '[{"artifacts":[{"id":99,"name":"github-pages-2","expired":false},{"id":42,"name":"github-pages-2","expired":true}]}]'
  exit 0
fi
echo '[{"artifacts":[]},{"artifacts":[{"id":42,"name":"github-pages-2","expired":false}]}]'
SH
chmod +x "$fixture/gh"
export PATH="$fixture:$PATH"
export MOCK_CALLS="$fixture/calls" GITHUB_REPOSITORY=owner/repo GITHUB_RUN_ID=123
export DOCS_ARTIFACT_ATTEMPTS=3 DOCS_ARTIFACT_INTERVAL=0

echo 0 > "$MOCK_CALLS"
MOCK_RESULT=visible bash scripts/docs/wait-for-pages-artifact.sh github-pages-2 42
[[ "$(cat "$MOCK_CALLS")" == 3 ]]

echo 0 > "$MOCK_CALLS"
if MOCK_RESULT=missing bash scripts/docs/wait-for-pages-artifact.sh github-pages-2 42 > "$fixture/result" 2>&1; then
  echo "Expected the visibility check to fail for a missing artifact." >&2
  exit 1
fi
[[ "$(cat "$MOCK_CALLS")" == 3 ]]
grep -q 'did not become visible after 3 attempts' "$fixture/result"
