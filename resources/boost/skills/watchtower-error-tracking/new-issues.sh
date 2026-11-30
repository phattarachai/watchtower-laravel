#!/usr/bin/env bash
# Watchtower issues that are new, or seen again, since a baseline. Read watch.md first.
#
#   new-issues.sh --init [--window 2h] [--may-fix watch|local|ship] [--deployed-at ISO]
#   new-issues.sh                      # one tick: new / seen-again issues since the baseline
#   new-issues.sh --all                # digest every open issue (a sweep), no state
#   new-issues.sh --notified ID...     # record issue ids already pushed to the user's phone
#   new-issues.sh --status             # the watch's state
#
# Options: --env NAME (default production, '' for all), --project SLUG (repeatable),
#          --state FILE, --deployed-at ISO (also on a tick, after a new deploy).
#
# Projects come from the `watchtower*` entries in .mcp.json (https://host/mcp/<slug>); --project
# without one needs WATCHTOWER_URL. Token: $WATCHTOWER_TOKEN, else ~/.watchtower/token.
#
# Exit: 0 nothing new · 10 issues printed · 3 window over · 2 setup missing (message says what)
set -euo pipefail

die() { echo "watchtower: $*" >&2; exit 2; }

command -v jq >/dev/null || die "jq is not installed"
command -v curl >/dev/null || die "curl is not installed"

MODE=tick WT_ENV=production STATE_FILE="" WINDOW=2h MAY_FIX=watch DEPLOYED_AT=""
PROJECTS="" IDS=""
while [ $# -gt 0 ]; do
    case $1 in
        --init) MODE=init ;;
        --all) MODE=all ;;
        --status) MODE=status ;;
        --notified) MODE=notified ;;
        --env) WT_ENV=${2-}; shift ;;
        --state) STATE_FILE=${2-}; shift ;;
        --window) WINDOW=${2-}; shift ;;
        --may-fix) MAY_FIX=${2-}; shift ;;
        --deployed-at) DEPLOYED_AT=${2-}; shift ;;
        --project) PROJECTS="$PROJECTS ${2-}"; shift ;;
        -h|--help) sed -n '2,16p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        [0-9]*) IDS="$IDS $1" ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
    shift
done

case $MAY_FIX in watch|local|ship) ;; *) die "--may-fix must be watch, local or ship" ;; esac

ROOT=$(git rev-parse --show-toplevel 2>/dev/null || pwd)
COMMON=$(git -C "$ROOT" rev-parse --git-common-dir 2>/dev/null || echo "$ROOT/.git")
case $COMMON in /*) ;; *) COMMON="$ROOT/$COMMON" ;; esac
REPO=$(basename "$(dirname "$COMMON")")
STATE_FILE=${STATE_FILE:-${WATCHTOWER_STATE:-${XDG_STATE_HOME:-$HOME/.local/state}/watchtower/$REPO.json}}

# jq helpers: ISO-8601 (fractional seconds, Z or ±HH:MM) → epoch, and a short local time.
JQ_DEFS='
def epoch: if . == null or . == "" then null else
    sub("\\.[0-9]+"; "") | capture("^(?<d>.{19})(?<z>Z|[+-][0-9]{2}:?[0-9]{2})?$") as $c
    | ($c.d + "Z" | fromdateiso8601)
      - (($c.z // "Z") as $z | if $z == "Z" then 0
         else (($z[1:3] | tonumber) * 3600 + ($z[-2:] | tonumber) * 60) * (if $z[0:1] == "+" then 1 else -1 end) end)
  end;
def short: if . == null then "-" else epoch | strflocaltime("%m-%d %H:%M") end;
def left: if . <= 0 then "over" else "\(. / 3600 | floor)h\(. % 3600 / 60 | floor | tostring | if length < 2 then "0" + . else . end)m left" end;
'

# ---- state-only modes ---------------------------------------------------------------------

if [ "$MODE" = status ] || [ "$MODE" = notified ]; then
    [ -f "$STATE_FILE" ] || die "no watch state at $STATE_FILE — run --init first"
    if [ "$MODE" = notified ]; then
        [ -n "$IDS" ] || die "--notified needs issue ids"
        jq --argjson ids "[$(echo $IDS | tr ' ' ',')]" '.notified = (.notified + $ids | unique)' "$STATE_FILE" > "$STATE_FILE.tmp"
        mv "$STATE_FILE.tmp" "$STATE_FILE"
    fi
    jq -r "$JQ_DEFS"' "repo: \(.repo)  env: \(.env // "all")  may fix: \(.may_fix)",
        "window: \(.window_end - now | floor | left) (ends \(.window_end | todate | short))",
        "deployed: \(.deployed_at | short)  ticks: \(.ticks)  quiet ticks: \(.quiet_ticks)",
        "projects: \(.projects | to_entries | map("\(.key) (\(.value.issues | length) tracked)") | join(", "))",
        "notified: \(.notified | map("#\(.)") | join(" ") | if . == "" then "-" else . end)"' "$STATE_FILE"
    exit 0
fi

# ---- credentials and targets --------------------------------------------------------------

TOKEN=${WATCHTOWER_TOKEN:-}
if [ -z "$TOKEN" ] && [ -r "$HOME/.watchtower/token" ]; then
    TOKEN=$(tr -d '[:space:]' < "$HOME/.watchtower/token")
fi
[ -n "$TOKEN" ] || die "no token: set WATCHTOWER_TOKEN or write ~/.watchtower/token (see connect.md)"

RETRY_SLEEP=${WATCHTOWER_RETRY_SLEEP:-10}

# GET a Watchtower API path; prints the body. 429 → back off and retry; 401/403 → setup error.
api() {
    local url=$1 attempt=0 out code
    while :; do
        out=$(curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' -w $'\n%{http_code}' "$url") \
            || die "cannot reach $url"
        code=${out##*$'\n'}
        out=${out%$'\n'*}
        case $code in
            200) printf '%s' "$out"; return 0 ;;
            429) attempt=$((attempt + 1))
                 [ "$attempt" -le 3 ] || die "rate limited by ${url%%/api/*}"
                 sleep $((attempt * RETRY_SLEEP)) ;;
            401|403) die "token rejected (HTTP $code) by ${url%%/api/*} — mint a new one (see connect.md)" ;;
            *) echo "watchtower: HTTP $code from $url" >&2; return 1 ;;
        esac
    done
}

# "base slug" lines: from the watch state on a tick, else from .mcp.json (+ WATCHTOWER_URL).
targets() {
    if [ "$MODE" = tick ]; then
        jq -r '.projects | to_entries[] | "\(.value.base) \(.key)"' "$STATE_FILE"
        return
    fi
    local found=""
    if [ -f "$ROOT/.mcp.json" ]; then
        found=$(jq -r '.mcpServers // {} | to_entries[] | select(.key | startswith("watchtower"))
            | .value.url // empty | capture("^(?<b>https?://[^/]+)/mcp/(?<s>[^/?#]+)/?$")? | "\(.b) \(.s)"' "$ROOT/.mcp.json")
    fi
    if [ -z "$PROJECTS" ]; then
        printf '%s\n' "$found" | sed '/^$/d'
        return
    fi
    local p line
    for p in $PROJECTS; do
        line=$(printf '%s\n' "$found" | awk -v s="$p" '$2 == s' | head -1)
        if [ -z "$line" ]; then
            [ -n "${WATCHTOWER_URL:-}" ] || die "project $p is not in .mcp.json and WATCHTOWER_URL is unset (see connect.md)"
            line="${WATCHTOWER_URL%/} $p"
        fi
        echo "$line"
    done
}

# Every unresolved issue for one project, all pages, as one JSON array. $3 = since (ISO) or empty.
list_issues() {
    local base=$1 slug=$2 since=$3 page=1 last acc='[]' resp q
    while :; do
        q="status=unresolved&per_page=100&page=$page"
        [ -n "$WT_ENV" ] && q="$q&environment=$WT_ENV"
        [ -n "$since" ] && q="$q&since=$since"
        resp=$(api "$base/api/v1/projects/$slug/issues?$q") || return 1
        acc=$(jq -c --argjson acc "$acc" '$acc + .data' <<<"$resp")
        last=$(jq -r '.meta.last_page // 1' <<<"$resp")
        [ "$page" -ge "$last" ] && break
        page=$((page + 1))
    done
    printf '%s' "$acc"
}

# One block per issue, from its latest event. REST quirks handled here: the issue has no event id
# (take the newest from events?group_id=), .data.stacktrace is the thrown exception's flat frame
# list (innermost last), and previous exceptions sit in .data.causes (nearest first).
digest() {
    local base=$1 slug=$2 issue=$3 tag=$4 notified=$5 deployed=$6 id ev detail
    id=$(jq -r '.id' <<<"$issue")
    ev=$(api "$base/api/v1/projects/$slug/events?group_id=$id&per_page=1" | jq -r '.data[0].id // empty') || ev=""
    detail='{"data":{}}'
    [ -n "$ev" ] && { detail=$(api "$base/api/v1/projects/$slug/events/$ev") || detail='{"data":{}}'; }
    jq -r --arg slug "$slug" --arg tag "$tag" --argjson issue "$issue" --arg notified "$notified" \
        --arg deployed "$deployed" "$JQ_DEFS"'
        .data as $e
        | ($e.stacktrace // [] | map(select(.in_app == true)) | reverse | .[0:2]
            | map("\(.filename // .abs_path // "?"):\(.lineno // "?")" + (if .function then " in \(.function | sub("^([A-Za-z0-9_]+\\\\)+"; ""))()" else "" end))
            | join("  <-  ")) as $frames
        | ($e.causes // []) as $causes
        | "[\($slug)] #\($issue.id) \($tag)\(if $notified == "1" then " (notified)" else "" end)  users=\($issue.user_count // 0) events=\($issue.event_count // 0) level=\($issue.level // "-")  first=\($issue.first_seen_at | short) last=\($issue.last_seen_at | short)",
          (if $e.id == null then "  (no event found)" else
            "  event \($e.id[0:8]) \(($e.sdk_name // "-") | sub("^sentry\\."; "")) release=\(($e.release // "-") | .[0:12]) at=\($e.received_at | short)\(if $deployed != "" and ($e.received_at | epoch) < ($deployed | tonumber) then "  BEFORE LAST DEPLOY" else "" end)",
            "  \(if $e.request.url then "\($e.request.method // "GET") \($e.request.url)" else "(no request: CLI, queue or scheduler)" end)",
            "  \(if $e.exception.type then "\($e.exception.type): \($e.exception.value // "" | gsub("\\s+"; " ") | .[0:240])" else $issue.title end)",
            (if $frames != "" then "  at \($frames)" else "  at (no in-app frame)" end),
            (if ($causes | length) > 0 then "  caused by \($causes[0].type): \($causes[0].value // "" | gsub("\\s+"; " ") | .[0:160])\(if ($causes | length) > 1 then " (+\(($causes | length) - 1) more)" else "" end)" else empty end)
          end),
          (if $issue.permalink then "  \($issue.permalink)" else empty end)' <<<"$detail"
    echo
}

save_state() { mkdir -p "$(dirname "$STATE_FILE")"; printf '%s\n' "$1" > "$STATE_FILE.tmp"; mv "$STATE_FILE.tmp" "$STATE_FILE"; }

# ISO → epoch seconds; empty in, empty out; a date jq can't read is a usage error.
deployed_epoch() {
    [ -n "$1" ] || { echo ""; return; }
    jq -rn --arg d "$1" "$JQ_DEFS"'$d | epoch | floor' 2>/dev/null || die "--deployed-at must be ISO-8601, e.g. 2026-11-30T09:15:00+07:00"
}

if [ "$MODE" = tick ] && [ ! -f "$STATE_FILE" ]; then
    die "no watch state at $STATE_FILE — run --init first"
fi
TARGETS=$(targets) || exit 2
[ -n "$TARGETS" ] || die "no Watchtower project for this repo: no watchtower* entry in .mcp.json (see connect.md)"

# ---- --all: a digest of every open issue ---------------------------------------------------

if [ "$MODE" = all ]; then
    total=0
    while read -r base slug; do
        issues=$(list_issues "$base" "$slug" "") || exit 2
        total=$((total + $(jq 'length' <<<"$issues")))
        while read -r issue; do
            digest "$base" "$slug" "$issue" OPEN 0 ""
        done < <(jq -c '.[]' <<<"$issues")
    done <<<"$TARGETS"
    echo "$total open issue(s)${WT_ENV:+ in $WT_ENV}"
    [ "$total" -gt 0 ] && exit 10 || exit 0
fi

# ---- --init: the baseline ------------------------------------------------------------------

if [ "$MODE" = init ]; then
    secs=$(awk -v w="$WINDOW" 'BEGIN { s = 0; while (match(w, /^[0-9]+[hm]/)) { n = substr(w, 1, RLENGTH - 1); s += (substr(w, RLENGTH, 1) == "h" ? n * 3600 : n * 60); w = substr(w, RLENGTH + 1) } print (w == "" ? s : -1) }')
    [ "$secs" -ge 0 ] || die "--window must look like 2h, 90m or 1h30m"
    dep=$(deployed_epoch "$DEPLOYED_AT")
    state=$(jq -n --arg repo "$REPO" --arg env "$WT_ENV" --arg may "$MAY_FIX" --argjson secs "$secs" \
        --arg dep "$dep" '{version: 1, repo: $repo, env: (if $env == "" then null else $env end), may_fix: $may,
        started_at: (now | floor), window_end: (now + $secs | floor), last_tick: (now | floor),
        deployed_at: (if $dep == "" then null else ($dep | tonumber | todate) end),
        ticks: 0, quiet_ticks: 0, notified: [], projects: {}}')
    while read -r base slug; do
        issues=$(list_issues "$base" "$slug" "") || exit 2
        state=$(jq --arg base "$base" --arg slug "$slug" --argjson issues "$issues" \
            '.projects[$slug] = {base: $base, issues: ($issues | map({key: (.id | tostring), value: .last_seen_at}) | from_entries)}' <<<"$state")
    done <<<"$TARGETS"
    save_state "$state"
    jq -r --arg file "$STATE_FILE" "$JQ_DEFS"'"baseline: \(.projects | to_entries | map("\(.key) \(.value.issues | length) open") | join(", "))",
        "window: \(.window_end - now | floor | left)  may fix: \(.may_fix)  deployed: \(.deployed_at | short)",
        "state: \($file)"' <<<"$state"
    exit 0
fi

# ---- a tick --------------------------------------------------------------------------------

state=$(cat "$STATE_FILE")
if [ -n "$DEPLOYED_AT" ]; then
    dep=$(deployed_epoch "$DEPLOYED_AT")
    state=$(jq --argjson d "$dep" '.deployed_at = ($d | todate) | .quiet_ticks = 0' <<<"$state")
fi
WT_ENV=$(jq -r '.env // ""' <<<"$state")
dep=$(deployed_epoch "$(jq -r '.deployed_at // ""' <<<"$state")")
started=$(jq -rn 'now | floor')
# Ask only for issues seen since the last tick, with ten minutes of slack for ingest lag.
since=$(jq -r '.last_tick - 600 | todate' <<<"$state")
hits=0
while read -r base slug; do
    rc=0
    issues=$(list_issues "$base" "$slug" "$since") || rc=$?
    [ "$rc" -eq 2 ] && exit 2
    [ "$rc" -eq 0 ] || { echo "watchtower: skipped $slug this tick" >&2; continue; }
    while read -r issue; do
        verdict=$(jq -r --arg slug "$slug" --argjson issue "$issue" \
            '(.projects[$slug].issues[$issue.id | tostring]) as $seen
             | if $seen == null then "NEW" elif $seen != $issue.last_seen_at then "AGAIN" else "" end' <<<"$state")
        [ -n "$verdict" ] || continue
        hits=$((hits + 1))
        notified=$(jq -r --argjson issue "$issue" 'if (.notified | index($issue.id)) then 1 else 0 end' <<<"$state")
        digest "$base" "$slug" "$issue" "$verdict" "$notified" "$dep"
        state=$(jq --arg slug "$slug" --argjson issue "$issue" \
            '.projects[$slug].issues[$issue.id | tostring] = $issue.last_seen_at' <<<"$state")
    done < <(jq -c '.[]' <<<"$issues")
done <<<"$TARGETS"

state=$(jq --argjson t "$started" --argjson h "$hits" \
    '.last_tick = $t | .ticks += 1 | .quiet_ticks = (if $h > 0 then 0 else .quiet_ticks + 1 end)' <<<"$state")
save_state "$state"
jq -r --argjson h "$hits" "$JQ_DEFS"'"tick \(.ticks): \($h) new or seen again  quiet ticks: \(.quiet_ticks)  window: \(.window_end - now | floor | left)  may fix: \(.may_fix)"' <<<"$state"

[ "$hits" -gt 0 ] && exit 10
over=$(jq -r 'if .window_end <= now then 1 else 0 end' <<<"$state")
[ "$over" = 1 ] && exit 3
exit 0
