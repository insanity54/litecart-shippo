#!/usr/bin/env bash
#
# Build the LiteCart add-on zip and create its GitHub release.
#
# The zip contains the *contents* of public_html/ at its root (exported
# from the exact commit being released via git archive), ready to
# upload to a LiteCart store or to the LiteCart add-ons site. The
# release tag comes from $version in sm_shippo.inc.php (e.g. v0.1.0):
# bump that version, commit, and push main. The husky pre-push hook
# (.husky/pre-push) runs this script with --pre-push, which waits for
# the push to land on origin and then creates the release in the
# background. Hook mode is best-effort: a missing tool or a failed
# release never blocks a push.
#
# Manual use (after pushing):
#   tools/release.sh            Create the release for HEAD
#   tools/release.sh --dry-run  Build the zip only; publish nothing
#
# Requires: git, tar, zip, and an authenticated GitHub CLI (gh).

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(dirname "$SCRIPT_DIR")"
cd "$REPO_ROOT"

MODULE_FILE="public_html/includes/modules/shipping/sm_shippo.inc.php"
ZERO_SHA="0000000000000000000000000000000000000000"
ZIP_FILE=""

log() { printf '[release] %s\n' "$*"; }
warn() { printf '[release] WARNING: %s\n' "$*" >&2; }
err() { printf '[release] ERROR: %s\n' "$*" >&2; }

module_version() {
    awk -F"'" '/\$version =/{print $2; exit}' "$MODULE_FILE"
}

version_is_sane() {
    case "$1" in
        ""|*[!0-9.]*) return 1 ;;
        *) return 0 ;;
    esac
}

missing_tools() {
    local missing=""
    command -v git >/dev/null 2>&1 || missing="$missing git"
    command -v tar >/dev/null 2>&1 || missing="$missing tar"
    command -v zip >/dev/null 2>&1 || missing="$missing zip"
    command -v gh >/dev/null 2>&1 || missing="$missing gh"
    printf '%s' "$missing"
}

remote_has_sha() {
    git ls-remote origin 2>/dev/null | grep -q "^$1"
}

release_exists() {
    gh release view "$1" >/dev/null 2>&1
}

# Export public_html at $2 (default HEAD) into build/litecart-shippo-v$1.zip
build_zip() {
    local version="$1" ref="${2:-HEAD}" tmp
    ZIP_FILE="$REPO_ROOT/build/litecart-shippo-v$version.zip"
    mkdir -p "$REPO_ROOT/build"
    rm -f "$ZIP_FILE"
    tmp="$(mktemp -d)"
    if ! git archive "$ref" public_html | tar -x -C "$tmp"; then
        rm -rf "$tmp"
        err "Failed to export public_html at $ref."
        return 1
    fi
    (cd "$tmp/public_html" && zip -rq "$ZIP_FILE" .)
    rm -rf "$tmp"
    log "Built build/litecart-shippo-v$version.zip from $ref (contents of public_html/)"
}

create_release() {
    local sha="$1" version="$2" tag="v$2"
    if release_exists "$tag"; then
        log "Release $tag already exists; nothing to do."
        return 0
    fi
    build_zip "$version" "$sha" || return 1
    if ! gh release create "$tag" "$ZIP_FILE" \
        --title "litecart-shippo $tag" \
        --target "$sha" \
        --generate-notes; then
        err "Failed to create release $tag (run 'gh auth status' if authentication is the problem)."
        return 1
    fi
    log "Created release $tag with asset build/litecart-shippo-v$version.zip"
}

wait_for_remote() {
    local sha="$1" tries=60
    while [ "$tries" -gt 0 ]; do
        if remote_has_sha "$sha"; then
            return 0
        fi
        tries=$((tries - 1))
        [ "$tries" -eq 0 ] && break
        sleep 5
    done
    return 1
}

mode="${1:-}"

case "$mode" in
    --dry-run)
        version="$(module_version)"
        if ! version_is_sane "$version"; then
            err "Could not read a valid \$version from $MODULE_FILE."
            exit 1
        fi
        command -v zip >/dev/null 2>&1 || { err "zip is required but was not found."; exit 1; }
        command -v tar >/dev/null 2>&1 || { err "tar is required but was not found."; exit 1; }
        build_zip "$version" HEAD || exit 1
        log "Dry run: would create release v$version at $(git rev-parse --short HEAD). Nothing published."
        ;;

    --wait-for)
        # Background mode spawned by --pre-push: wait until the pushed
        # commit is on origin, then release it.
        sha="${2:-}"
        if [ -z "$sha" ]; then
            err "--wait-for requires a commit SHA."
            exit 1
        fi
        if ! wait_for_remote "$sha"; then
            err "Commit $sha did not appear on origin within 5 minutes; release not created. Run tools/release.sh manually."
            exit 1
        fi
        sleep 2
        version="$(module_version)"
        if ! version_is_sane "$version"; then
            err "Could not read a valid \$version from $MODULE_FILE."
            exit 1
        fi
        create_release "$sha" "$version" || exit 1
        ;;

    --pre-push)
        # Husky hook mode: stdin carries one
        # "<local ref> <local sha> <remote ref> <remote sha>" line per
        # ref being pushed. This runs before the push lands, so it
        # hands off to a background waiter and always exits 0.
        push_sha=""
        while read -r local_ref local_sha _remote_ref _remote_sha; do
            if [ "$local_ref" = "refs/heads/main" ]; then
                push_sha="$local_sha"
            fi
        done

        if [ -z "$push_sha" ] || [ "$push_sha" = "$ZERO_SHA" ]; then
            exit 0
        fi

        version="$(module_version)"
        if ! version_is_sane "$version"; then
            warn "Could not read a valid \$version from $MODULE_FILE; skipping release."
            exit 0
        fi
        tag="v$version"

        missing="$(missing_tools)"
        if [ -n "$missing" ]; then
            warn "Skipping release $tag: missing tool(s):$missing (the GitHub CLI is at https://cli.github.com/ — install it and run: gh auth login)."
            exit 0
        fi

        if release_exists "$tag"; then
            log "Release $tag already exists; skipping."
            exit 0
        fi

        if ! gh auth status >/dev/null 2>&1; then
            warn "Skipping release $tag: gh is not authenticated (run: gh auth login)."
            exit 0
        fi

        logfile="$(git rev-parse --git-dir)/release.log"
        nohup bash "$REPO_ROOT/tools/release.sh" --wait-for "$push_sha" >>"$logfile" 2>&1 &
        log "Release $tag will be created once this push lands on origin (background log: $logfile)."
        exit 0
        ;;

    "")
        # Manual mode: HEAD must already be on origin.
        version="$(module_version)"
        if ! version_is_sane "$version"; then
            err "Could not read a valid \$version from $MODULE_FILE."
            exit 1
        fi
        missing="$(missing_tools)"
        if [ -n "$missing" ]; then
            err "Missing tool(s):$missing (the GitHub CLI is at https://cli.github.com/ — install it and run: gh auth login)."
            exit 1
        fi
        if ! gh auth status >/dev/null 2>&1; then
            err "gh is not authenticated (run: gh auth login)."
            exit 1
        fi
        head_sha="$(git rev-parse HEAD)"
        if ! remote_has_sha "$head_sha"; then
            err "HEAD ($head_sha) is not on origin yet. Push first — the pre-push hook then releases automatically — or run this after pushing."
            exit 1
        fi
        create_release "$head_sha" "$version" || exit 1
        ;;

    *)
        err "Unknown option: $mode"
        err "Usage: tools/release.sh [--dry-run | --pre-push | --wait-for <sha>]"
        exit 1
        ;;
esac
