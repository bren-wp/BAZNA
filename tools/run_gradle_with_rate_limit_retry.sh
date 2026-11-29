#!/usr/bin/env bash
# Retry only explicit upstream HTTP 429 responses, without suppressing build failures.
set -euo pipefail
log=$(mktemp)
trap 'rm -f "$log"' EXIT
for attempt in 1 2 3; do
    set +e
    gradle "$@" 2>&1 | tee "$log"
    result=${PIPESTATUS[0]}
    set -e
    if (( result == 0 )); then exit 0; fi
    if (( attempt == 3 )) || ! grep -Eq 'Received status code 429 from server|HTTP (status )?429|429 Too Many Requests' "$log"; then
        exit "$result"
    fi
    delay=$((attempt * 60))
    printf 'Maven dependency rate limit detected; retry %s/3 after %s seconds.\n' "$((attempt+1))" "$delay"
    sleep "$delay"
done
