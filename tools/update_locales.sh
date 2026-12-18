#!/usr/bin/env bash
set -e

locale_dir="$(dirname -- "${BASH_SOURCE[0]}")/../locales"
for source in "$locale_dir"/*.po; do
    echo "Updating $(basename -- "$source" .po)"
    msgfmt "$source" -o "${source%.po}.mo"
done
