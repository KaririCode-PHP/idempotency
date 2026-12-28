#!/usr/bin/env bash
# Offline synthetic transport controls, not signature or release evidence.
set -euo pipefail
installer="$(cd "$(dirname "$0")" && pwd)/install-admitted-devkit.sh"
fixture="$(mktemp -d)"
trap 'rm -rf "$fixture"' EXIT
mkdir -p "$fixture/bin" "$fixture/gh_9.9.9_linux_amd64/bin"

export CI_FIXTURE_ROOT="$fixture" CI_FIXTURE_VALUE="fixture"
export GH_CLI_VERSION=9.9.9 KCODE_VERSION=9.9.9
export KCODE_TAG_OBJECT=1111111111111111111111111111111111111111
export KCODE_SOURCE_COMMIT=2222222222222222222222222222222222222222

cat > "$fixture/gh_9.9.9_linux_amd64/bin/gh" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
[[ ! -v KCODE_GITHUB_API_TOKEN && ! -v api_token ]]
[[ "$*" != *"Authorization:"* ]]
for arg in "$@"; do
    [[ "$arg" != "$CI_FIXTURE_VALUE" && "$arg" != *"Bearer $CI_FIXTURE_VALUE"* ]]
done
case "$1" in
    --version)
        echo gh-version >> "$CI_FIXTURE_EVENTS"
        echo "gh version 9.9.9 (synthetic)" ;;
    attestation)
        echo attestation >> "$CI_FIXTURE_EVENTS"
        [[ "$*" == "attestation verify kcode.phar --repo KaririCode-PHP/devkit --bundle kcode.phar.sigstore.json --signer-workflow KaririCode-PHP/devkit/.github/workflows/ci.yml --source-ref refs/heads/main --source-digest $KCODE_SOURCE_COMMIT --deny-self-hosted-runners --format json" ]]
        [[ "$CI_FIXTURE_MODE" != invalid-attestation ]]
        printf '[{"synthetic":true}]\n' ;;
    *) exit 1 ;;
esac
STUB
cat > "$fixture/kcode.phar" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
[[ ! -v KCODE_GITHUB_API_TOKEN && ! -v api_token ]]
[[ "$*" == --version ]]
echo kcode-version >> "$CI_FIXTURE_EVENTS"
echo "synthetic kcode"
STUB
chmod +x "$fixture/gh_9.9.9_linux_amd64/bin/gh" "$fixture/kcode.phar"
tar -C "$fixture" -czf "$fixture/gh.tar.gz" gh_9.9.9_linux_amd64
printf '{"synthetic":true}\n' > "$fixture/kcode.phar.sigstore.json"
export GH_CLI_SHA256="$(sha256sum "$fixture/gh.tar.gz" | cut -d ' ' -f1)"
export KCODE_SHA256="$(sha256sum "$fixture/kcode.phar" | cut -d ' ' -f1)"
export KCODE_BUNDLE_SHA256="$(sha256sum "$fixture/kcode.phar.sigstore.json" | cut -d ' ' -f1)"
printf '%s  kcode.phar\n' "$KCODE_SHA256" > "$fixture/kcode.phar.sha256"

cat > "$fixture/bin/curl" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
[[ ! -v KCODE_GITHUB_API_TOKEN && ! -v api_token ]]
[[ "$*" != *"Authorization:"* ]]
for arg in "$@"; do
    [[ "$arg" != "$CI_FIXTURE_VALUE" && "$arg" != *"Bearer $CI_FIXTURE_VALUE"* ]]
done
destination= header= output_format= protocol= follow=false
first="$1"
url="${@: -1}"
while (( $# > 1 )); do
    case "$1" in
        -fsSLo|--output) destination="$2"; shift ;;
        --header) header="$2"; shift ;;
        --write-out) output_format="$2"; shift ;;
        --proto) protocol="$2"; shift ;;
        --location|-L) follow=true ;;
        --retry|--retry-max-time|--connect-timeout|--max-time) shift ;;
    esac
    shift
done
[[ -n "$destination" ]]

case "$url" in
    https://api.github.com/repos/KaririCode-PHP/devkit/git/ref/tags/v9.9.9)
        kind=ref ;;
    https://api.github.com/repos/KaririCode-PHP/devkit/git/tags/1111111111111111111111111111111111111111)
        kind=tag ;;
    *) kind=asset ;;
esac
if [[ "$kind" != asset ]]; then
    [[ "$first" == --disable && "$header" == @- && "$protocol" == '=https' ]]
    [[ "$follow" == false && "$output_format" == '%{http_code}' ]]
    IFS= read -r line
    [[ "$line" == "Authorization: Bearer $CI_FIXTURE_VALUE" ]]
    if IFS= read -r extra; then exit 1; fi
    echo "$kind-authenticated" >> "$CI_FIXTURE_EVENTS"
    [[ "$CI_FIXTURE_MODE" != "denied-$kind" ]] || exit 22
    status=200
    [[ "$CI_FIXTURE_MODE" != "redirect-$kind" ]] || status=302
    if [[ "$kind" == ref ]]; then
        object="$KCODE_TAG_OBJECT"
        [[ "$CI_FIXTURE_MODE" != wrong-ref ]] || object=0000000000000000000000000000000000000000
        printf '{"ref":"refs/tags/v9.9.9","object":{"type":"tag","sha":"%s"}}\n' "$object" > "$destination"
    else
        source="$KCODE_SOURCE_COMMIT"
        verified=true
        reason=valid
        [[ "$CI_FIXTURE_MODE" != wrong-source ]] || source=0000000000000000000000000000000000000000
        if [[ "$CI_FIXTURE_MODE" == unsigned-tag ]]; then verified=false; reason=unsigned; fi
        printf '{"object":{"type":"commit","sha":"%s"},"verification":{"verified":%s,"reason":"%s"}}\n' "$source" "$verified" "$reason" > "$destination"
    fi
    printf '%s' "$status"
    exit
fi

# Asset downloads never receive the authorization header, even by argument reference.
[[ -z "$header" && -z "$output_format" ]]
case "$url" in
    https://github.com/cli/cli/releases/download/v9.9.9/gh_9.9.9_linux_amd64.tar.gz)
        asset=gh.tar.gz ;;
    https://github.com/KaririCode-PHP/devkit/releases/download/v9.9.9/kcode.phar)
        asset=kcode.phar ;;
    https://github.com/KaririCode-PHP/devkit/releases/download/v9.9.9/kcode.phar.sha256)
        asset=kcode.phar.sha256 ;;
    https://github.com/KaririCode-PHP/devkit/releases/download/v9.9.9/kcode.phar.sigstore.json)
        asset=kcode.phar.sigstore.json ;;
    *) exit 22 ;;
esac
echo "asset:$asset" >> "$CI_FIXTURE_EVENTS"
cp "$CI_FIXTURE_ROOT/$asset" "$destination"
if [[ "$CI_FIXTURE_MODE" == bad-phar && "$asset" == kcode.phar ]]; then
    printf 'tampered\n' >> "$destination"
fi
STUB
chmod +x "$fixture/bin/curl"
export PATH="$fixture/bin:$PATH"

for mode in clean missing-token malformed-token denied-ref denied-tag redirect-ref redirect-tag wrong-ref wrong-source unsigned-tag bad-phar invalid-attestation; do
    export CI_FIXTURE_MODE="$mode"
    export RUNNER_TEMP="$fixture/$mode" GITHUB_PATH="$fixture/$mode.path" CI_FIXTURE_EVENTS="$fixture/$mode.events"
    mkdir -p "$RUNNER_TEMP"
    : > "$GITHUB_PATH"
    : > "$CI_FIXTURE_EVENTS"
    export KCODE_GITHUB_API_TOKEN="$CI_FIXTURE_VALUE"
    [[ "$mode" != missing-token ]] || unset KCODE_GITHUB_API_TOKEN
    [[ "$mode" != malformed-token ]] || export KCODE_GITHUB_API_TOKEN="$CI_FIXTURE_VALUE"$'\ninvalid'
    if bash -x "$installer" > "$fixture/$mode.log" 2>&1; then code=0; else code=$?; fi

    # The synthetic value is deliberately short; only an authorization header
    # or traced assignment would establish a leak, not the fixture directory name.
    if grep -Eq 'Authorization: Bearer fixture|api_token=fixture|KCODE_GITHUB_API_TOKEN=fixture' "$fixture/$mode.log"; then
        printf 'FAIL synthetic credential leaked: %s\n' "$mode" >&2
        exit 1
    fi
    if [[ "$mode" == clean ]]; then
        [[ "$code" == 0 && -s "$GITHUB_PATH" && -x "$(cat "$GITHUB_PATH")/kcode" ]]
        diff -u <(printf '%s\n' asset:gh.tar.gz gh-version ref-authenticated tag-authenticated asset:kcode.phar asset:kcode.phar.sha256 asset:kcode.phar.sigstore.json attestation kcode-version) "$CI_FIXTURE_EVENTS"
    else
        [[ "$code" != 0 && ! -s "$GITHUB_PATH" ]]
        [[ -z "$(find "$RUNNER_TEMP" -name kcode -print -quit)" ]]
        case "$mode" in
            missing-token|malformed-token) [[ ! -s "$CI_FIXTURE_EVENTS" ]] ;;
            denied-ref|redirect-ref|wrong-ref)
                diff -u <(printf '%s\n' asset:gh.tar.gz gh-version ref-authenticated) "$CI_FIXTURE_EVENTS" ;;
            denied-tag|redirect-tag|wrong-source|unsigned-tag)
                diff -u <(printf '%s\n' asset:gh.tar.gz gh-version ref-authenticated tag-authenticated) "$CI_FIXTURE_EVENTS" ;;
            bad-phar)
                if grep -qx attestation "$CI_FIXTURE_EVENTS"; then exit 1; fi ;;
            invalid-attestation)
                grep -qx attestation "$CI_FIXTURE_EVENTS"
                if grep -qx kcode-version "$CI_FIXTURE_EVENTS"; then exit 1; fi ;;
        esac
    fi
    printf 'PASS synthetic installer transport control: %s\n' "$mode"
done
