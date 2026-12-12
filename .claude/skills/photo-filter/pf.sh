#!/usr/bin/env bash
# photo-filter API client. Usage: pf.sh GET 'queue?limit=10&format=text' | pf.sh POST apply < payload.json
# Token: $PHOTO_FILTER_API_TOKEN, else PHOTO_FILTER_API_TOKEN= in ./.env (the project root in Claude Code).
# Prints the response body; exits 1 on an HTTP error, 2 on bad usage or no token.
set -uo pipefail
base=${PHOTO_FILTER_API_URL:-https://api.abysim.com/flickr-photo/filter}
token=${PHOTO_FILTER_API_TOKEN:-}
[ -n "$token" ] || [ ! -f .env ] || token=$(sed -n 's/^PHOTO_FILTER_API_TOKEN=//p' .env | head -n1 | tr -d "\"' \r")
[ -n "$token" ] || { echo "pf: no PHOTO_FILTER_API_TOKEN" >&2; exit 2; }
method=${1:-}
path=${2:-}
[[ $method == GET || $method == POST ]] && [[ $path =~ ^(queue|gone|apply|undo|followup)(\?[A-Za-z0-9=\&:,_.-]*)?$ ]] \
    || { echo "usage: pf.sh GET|POST <queue|gone|apply|undo|followup>[?query]" >&2; exit 2; }
headers=$(mktemp) || exit 1
trap 'rm -f "$headers"' EXIT
chmod 600 "$headers"
printf 'Authorization: Bearer %s\nAccept: application/json\n' "$token" > "$headers"
args=(-sS --max-time 300 -w '\n%{http_code}' -H "@$headers")
[ "$method" = POST ] && args+=(-X POST -H 'Content-Type: application/json' --data-binary @-)
resp=$(curl "${args[@]}" "$base/$path") || exit 1
code=${resp##*$'\n'}
printf '%s\n' "${resp%$'\n'*}"
[[ $code == 2* ]] || { echo "pf: HTTP $code" >&2; exit 1; }
