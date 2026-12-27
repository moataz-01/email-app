#!/usr/bin/env bash
#
# Checks the installers and update files that NativePHP built, before anything is published.
# NativePHP reports success even when the Electron build failed, so this is what fails the release.
#
# Usage: check-installers.sh <win|mac> <version> <dist directory>

set -uo pipefail

os="${1:?os}" version="${2:?version}" dist="${3:?dist directory}"
problems=0

problem() {
    echo "::error::$1"
    problems=$((problems + 1))
}

require_file() {
    if [ ! -s "$1" ]; then
        problem "Missing or empty: ${1#"$dist"/}"
        return 1
    fi
}

# The updater refuses a download whose checksum differs from the update file.
check_update_file() {
    local file="$dist/$1" name expected actual count=0
    shift
    require_file "$file" || return

    grep -qx "version: $version" <(tr -d '\r' <"$file") || problem "$(basename "$file") is not for version $version"

    while read -r name expected; do
        count=$((count + 1))
        require_file "$dist/$name" || continue
        actual="$(openssl dgst -sha512 -binary "$dist/$name" | openssl base64 -A)"
        [ "$actual" = "$expected" ] || problem "The checksum of $name differs from $(basename "$file")"
    done < <(tr -d '\r' <"$file" | awk '$1 == "-" && $2 == "url:" { name = $3 } $1 == "sha512:" && name != "" { print name, $2; name = "" }')

    [ "$count" -gt 0 ] || problem "$(basename "$file") lists no installers"

    for name in "$@"; do
        grep -qF -- "- url: $name" "$file" || problem "$(basename "$file") does not list $name"
    done
}

# What electron-builder put inside the app: PHP, Letter's code, its built pages and the update address.
check_app() {
    local resources="$1" php="$2" env

    if [ ! -d "$resources" ]; then
        problem "Missing app folder: ${resources#"$dist"/}"
        return
    fi

    require_file "$resources/build/php/$php"
    require_file "$resources/build/app/vendor/autoload.php"
    require_file "$resources/build/app/public/build/manifest.json"
    grep -q '^provider: github' "$resources/app-update.yml" 2>/dev/null || problem "The app does not know where to look for updates"

    for unwanted in tests docs .github .claude bootstrap/ssr public/hot; do
        [ ! -e "$resources/build/app/$unwanted" ] || problem "The app contains $unwanted"
    done

    env="$resources/build/app/.env"
    require_file "$env" || return
    grep -Eq '^APP_ENV="?production"?\s*$' "$env" || problem "The app is not set to production"
    grep -Eq '^APP_DEBUG="?false"?\s*$' "$env" || problem "The app has debugging switched on"
    ! grep -Eq '^(GITHUB_TOKEN|AZURE_[A-Z_]+|NATIVEPHP_APPLE_[A-Z_]+|[A-Z_]+_SECRET)=.+' "$env" || problem "The app contains build secrets"
}

case "$os" in
    win)
        installer="Letter-$version-setup.exe"
        require_file "$dist/$installer"
        require_file "$dist/$installer.blockmap"
        check_update_file latest.yml "$installer"
        check_app "$dist/win-unpacked/resources" php.exe
        ;;
    mac)
        for arch in arm64 x64; do
            require_file "$dist/Letter-$version-$arch.dmg"
            require_file "$dist/Letter-$version-$arch.zip"
            require_file "$dist/Letter-$version-$arch.zip.blockmap"
        done
        check_update_file latest-mac.yml "Letter-$version-arm64.zip" "Letter-$version-x64.zip"
        check_app "$dist/mac-arm64/Letter.app/Contents/Resources" php
        check_app "$dist/mac/Letter.app/Contents/Resources" php
        ;;
    *)
        problem "Unknown system: $os"
        ;;
esac

if [ "$problems" -gt 0 ]; then
    echo "$problems problem(s) found. Nothing will be published."
    exit 1
fi

echo "All $os files for version $version are present and match."
