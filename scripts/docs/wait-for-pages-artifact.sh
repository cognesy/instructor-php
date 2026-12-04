#!/usr/bin/env bash
set -euo pipefail

if (($# != 2)) || [[ ! "$2" =~ ^[0-9]+$ ]]; then
  echo "Usage: $0 <artifact-name> <artifact-id>" >&2
  exit 2
fi

artifact_name="$1"
artifact_id="$2"
attempts="${DOCS_ARTIFACT_ATTEMPTS:-10}"
interval="${DOCS_ARTIFACT_INTERVAL:-3}"
endpoint="repos/${GITHUB_REPOSITORY:?}/actions/runs/${GITHUB_RUN_ID:?}/artifacts?per_page=100"

for ((attempt = 1; attempt <= attempts; attempt++)); do
  if gh api --paginate --slurp "$endpoint" | jq -e --arg name "$artifact_name" --arg id "$artifact_id" '
      any(.[].artifacts[]; .name == $name and (.id | tostring) == $id and .expired == false)
    ' >/dev/null; then
    echo "Pages artifact $artifact_name ($artifact_id) is visible."
    exit 0
  fi

  if ((attempt < attempts)); then
    echo "Waiting for Pages artifact $artifact_name ($artifact_id), attempt $attempt/$attempts."
    sleep "$interval"
  fi
done

echo "Pages artifact $artifact_name ($artifact_id) did not become visible after $attempts attempts." >&2
exit 1
