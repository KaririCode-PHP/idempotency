#!/usr/bin/env bash
# Install the exact admitted PHAR, including its signed tag and build provenance.
# The job token is stage-local. Never expand it under shell tracing.
set +x
set -euo pipefail
: "${KCODE_GITHUB_API_TOKEN:?the workflow must provide its read-only GitHub token}"
api_token="$KCODE_GITHUB_API_TOKEN"
unset KCODE_GITHUB_API_TOKEN
export -n api_token
[[ "$api_token" =~ ^[A-Za-z0-9._-]+$ ]] || { echo "Invalid tag-metadata token format" >&2; exit 1; }

: "${GH_CLI_VERSION:?pin the GitHub CLI verifier version}"
: "${GH_CLI_SHA256:?pin the GitHub CLI archive digest}"
: "${KCODE_VERSION:?pin the admitted DevKit version}"
: "${KCODE_SHA256:?pin the PHAR digest}"
: "${KCODE_TAG_OBJECT:?pin the signed tag object}"
: "${KCODE_SOURCE_COMMIT:?pin the attested source commit}"
: "${KCODE_BUNDLE_SHA256:?pin the attestation bundle digest}"
: "${RUNNER_TEMP:?a GitHub-hosted runner is required}"
: "${GITHUB_PATH:?the runner PATH output file is required}"

[[ "$KCODE_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
[[ "$GH_CLI_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
[[ "$(uname -m)" == x86_64 ]]
for digest in "$KCODE_SHA256" "$KCODE_BUNDLE_SHA256" "$GH_CLI_SHA256"; do
    [[ "$digest" =~ ^[a-f0-9]{64}$ ]]
done
for revision in "$KCODE_TAG_OBJECT" "$KCODE_SOURCE_COMMIT"; do
    [[ "$revision" =~ ^[a-f0-9]{40}$ ]]
done

repository=KaririCode-PHP/devkit
tag="v${KCODE_VERSION}"
directory="$(mktemp -d "$RUNNER_TEMP/kcode-admission.XXXXXX")"
trap 'rm -rf "$directory"' EXIT

fetch() {
    curl --retry 3 --retry-all-errors --retry-max-time 60 --connect-timeout 10 \
        --max-time 30 -fsSLo "$2" "$1"
}

# Bootstrap the independent verifier from the versioned official GitHub CLI
# release. Archive integrity is rooted in the explicitly reviewed SHA-256.
cli="gh_${GH_CLI_VERSION}_linux_amd64"
fetch "https://github.com/cli/cli/releases/download/v${GH_CLI_VERSION}/$cli.tar.gz" "$directory/gh.tar.gz"
(
    cd "$directory"
    printf '%s  gh.tar.gz\n' "$GH_CLI_SHA256" | sha256sum -c -
    tar -xzf gh.tar.gz -- "$cli/bin/gh"
)
verifier="$directory/$cli/bin/gh"
"$verifier" --version | grep -F "gh version $GH_CLI_VERSION " >/dev/null

# Public tag metadata may exhaust the anonymous REST quota. Use only the
# existing workflow token on these two fixed HTTPS endpoints; no redirects,
# ambient curl config, credential forwarding, unauthenticated fallback, or
# token in argv. A denied or incomplete response still blocks admission.
fetch_tag_metadata() {
    local endpoint status
    case "$1" in
        ref) endpoint="https://api.github.com/repos/$repository/git/ref/tags/$tag" ;;
        tag) endpoint="https://api.github.com/repos/$repository/git/tags/$KCODE_TAG_OBJECT" ;;
        *) return 1 ;;
    esac
    status="$(printf 'Authorization: Bearer %s\n' "$api_token" |
        curl --disable --proto '=https' --retry 3 --retry-max-time 60 \
            --connect-timeout 10 --max-time 30 --fail --silent --show-error \
            --header @- --output "$2" --write-out '%{http_code}' "$endpoint")"
    [[ "$status" == 200 ]]
}

fetch_tag_metadata ref "$directory/tag-ref.json"
jq -e --arg sha "$KCODE_TAG_OBJECT" --arg ref "refs/tags/$tag" \
    '.ref == $ref and .object.type == "tag" and .object.sha == $sha' \
    "$directory/tag-ref.json" >/dev/null
fetch_tag_metadata tag "$directory/tag.json"
unset api_token
jq -e --arg sha "$KCODE_SOURCE_COMMIT" \
    '.object.type == "commit" and .object.sha == $sha and .verification.verified == true and .verification.reason == "valid"' \
    "$directory/tag.json" >/dev/null

release="https://github.com/$repository/releases/download/$tag"
fetch "$release/kcode.phar" "$directory/kcode.phar"
fetch "$release/kcode.phar.sha256" "$directory/kcode.phar.sha256"
fetch "$release/kcode.phar.sigstore.json" "$directory/kcode.phar.sigstore.json"
printf '%s  kcode.phar\n' "$KCODE_SHA256" | cmp - "$directory/kcode.phar.sha256"

(
    cd "$directory"
    sha256sum -c kcode.phar.sha256
    printf '%s  kcode.phar.sigstore.json\n' "$KCODE_BUNDLE_SHA256" | sha256sum -c -
    "$verifier" attestation verify kcode.phar --repo "$repository" \
        --bundle kcode.phar.sigstore.json \
        --signer-workflow "$repository/.github/workflows/ci.yml" \
        --source-ref refs/heads/main --source-digest "$KCODE_SOURCE_COMMIT" \
        --deny-self-hosted-runners --format json > verified-attestation.json
    jq -e 'type == "array" and length > 0' verified-attestation.json >/dev/null
)
printf 'Verified DevKit %s: signed tag %s, attested source %s.\n' \
    "$KCODE_VERSION" "$KCODE_TAG_OBJECT" "$KCODE_SOURCE_COMMIT"

destination="$(mktemp -d "$RUNNER_TEMP/kariricode-kcode.XXXXXX")"
install -m 0755 "$directory/kcode.phar" "$destination/kcode"
printf '%s\n' "$destination" >> "$GITHUB_PATH"
"$destination/kcode" --version
