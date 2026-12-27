#!/usr/bin/env bash
#
# Refuses to publish drafts that still have [OWNER: ...] gaps for the owner to fill in.
#
# Usage: check-owner-details.sh <file or directory>...

set -uo pipefail

for path in "$@"; do
    if [ ! -e "$path" ]; then
        echo "::error::Missing: $path"
        exit 1
    fi
done

if grep -rnF '[OWNER:' -- "$@"; then
    echo "::error::Fill in the [OWNER: ...] details listed above before publishing."
    exit 1
fi

echo "No owner details are missing."
