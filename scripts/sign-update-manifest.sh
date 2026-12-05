#!/bin/bash
##
## sign-update-manifest.sh — build the checksum/signature sidecar files for a release.
##
## Generates a "<artifact>.sha256" file (format: "<hex digest>  <filename>", the
## format sha256sum --check expects) for every artifact in DIRECTORY. Consumers
## (scripts/upgrade.sh, scripts/install.sh, UpdateXlaunch, the CDN jobs) refuse
## to run an artifact whose checksum file is missing or mismatching, so ALWAYS
## run this script before publishing a release to the CDN.
##
## Usage:
##   ./scripts/sign-update-manifest.sh <directory> [artifact...]
##
##     <directory>  directory holding the release artifacts (upgrade.sh,
##                  docker-compose.yml, docker-compose.prod.yml, versions.json,
##                  .env.production.example, upgrade-postgres.sh, ...)
##     [artifact]   optional: only sign these files (default: all regular files
##                  that do not already carry a .sha256/.minisig sidecar)
##
## Minisign signatures (optional but strongly recommended):
##   If MINISIGN_KEY is set to the path of the signing secret key, a
##   "<artifact>.minisig" signature is generated next to every .sha256 file.
##   Self-hosted instances verify these signatures when MINISIGN_PUBKEY is
##   configured; MINISIGN_REQUIRE_SIG (default true) makes a valid signature
##   mandatory for upgrade.sh.
##
##     MINISIGN_KEY=~/.minisign/xlaunch.release.key ./scripts/sign-update-manifest.sh dist/
##
## Example release flow:
##   cp scripts/upgrade.sh docker-compose.yml dist/
##   ./scripts/sign-update-manifest.sh dist/
##   # then upload dist/* (artifacts + .sha256 + .minisig sidecars) to the CDN

set -euo pipefail

DIR="${1:-}"
if [ -z "$DIR" ] || [ ! -d "$DIR" ]; then
    echo "Usage: $0 <directory> [artifact...]" >&2
    exit 1
fi

MINISIGN_KEY="${MINISIGN_KEY:-}"

# Collect the artifacts to sign: explicit arguments, or every regular file in
# DIR that is not itself a checksum/signature sidecar.
artifacts=()
if [ $# -gt 1 ]; then
    for name in "${@:2}"; do
        if [ ! -f "$DIR/$name" ]; then
            echo "ERROR: $DIR/$name is not a file." >&2
            exit 1
        fi
        artifacts+=("$name")
    done
else
    for path in "$DIR"/*; do
        [ -f "$path" ] || continue
        case "$(basename "$path")" in
            *.sha256 | *.minisig) continue ;;
        esac
        artifacts+=("$(basename "$path")")
    done
fi

if [ ${#artifacts[@]} -eq 0 ]; then
    echo "No artifacts found in $DIR." >&2
    exit 1
fi

for name in "${artifacts[@]}"; do
    (cd "$DIR" && sha256sum "$name" > "$name.sha256")
    echo "sha256: $DIR/$name.sha256"

    if [ -n "$MINISIGN_KEY" ]; then
        if ! command -v minisign >/dev/null 2>&1; then
            echo "ERROR: MINISIGN_KEY is set but the minisign binary is not installed." >&2
            exit 1
        fi
        (cd "$DIR" && minisign -S -k "$MINISIGN_KEY" -m "$name")
        echo "minisig: $DIR/$name.minisig"
    fi
done

if [ -z "$MINISIGN_KEY" ]; then
    echo "Note: MINISIGN_KEY not set; .sha256 files written without .minisig signatures." >&2
    echo "      Instances with MINISIGN_REQUIRE_SIG=true will refuse unsigned upgrade.sh files." >&2
fi
