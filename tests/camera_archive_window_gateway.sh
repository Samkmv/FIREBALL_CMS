#!/usr/bin/env bash
set -euo pipefail

tests=$(cd -- "$(dirname -- "$0")" && pwd)
plugin=${1:-"$tests/../plugins/camera-archive"}
mkdir -p -- "$tests/.tmp"
scratch=$(mktemp -d "$tests/.tmp/archive-window-gateway.XXXXXXXX")
server=
cleanup() {
    if [[ -n $server ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    rm -rf -- "$scratch"
}
trap cleanup EXIT
export TMPDIR="$scratch"

mkdir -- "$scratch/server" "$scratch/src" "$scratch/work"
cp -- "$plugin/server/gateway.php" "$plugin/server/command.php" "$scratch/server/"
cp -- "$plugin/src/Archive.php" "$plugin/src/MediaResponse.php" "$scratch/src/"
# Keep the expiry check short while leaving the build and delivery logic intact.
sed 's/READY_TIMEOUT = 900;/READY_TIMEOUT = 3;/' "$plugin/server/WindowExport.php" > "$scratch/server/WindowExport.php"

ffmpeg -nostdin -v error -f lavfi -i 'color=black:size=160x90:rate=10' -t 4 -c:v libx264 "$scratch/a.mp4"
ffmpeg -nostdin -v error -f lavfi -i 'color=red:size=160x90:rate=10' -f lavfi -i 'sine=frequency=440:sample_rate=48000' \
    -t 4 -c:v libx264 -c:a aac "$scratch/b.mp4"
now=$(date +%s)
from=$((now - 1200))
to=$((from + 600))
first=$((from + 10))
second=$((from + 30))
cat > "$scratch/helper" <<SH
#!/bin/sh
cat >/dev/null
if [ "\$1" = list ]; then
    printf '%s\\n' '$first-$((first + 14))' '$second-$((second + 14))'
elif [ "\$1" = window-file ] && [ "\$3" = '$first' ]; then
    cp '$scratch/a.mp4' "\$5"
elif [ "\$1" = window-file ] && [ "\$3" = '$second' ]; then
    cp '$scratch/b.mp4' "\$5"
else
    exit 5
fi
SH
chmod 700 "$scratch/helper"

php=${PHP_BIN:-/usr/bin/php}
address=$("$php" -n -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false);')
token=$(printf '%064d' 1)
CAMERA_ARCHIVE_TOKEN="$token" CAMERA_ARCHIVE_CACHE_DIR="$scratch/work" CAMERA_ARCHIVE_NETSDK="$scratch/helper" \
    "$php" -n -S "$address" -t "$scratch/server" > "$scratch/cli.log" 2>&1 &
server=$!
url="http://$address/gateway.php"
for attempt in {1..25}; do
    if curl -s --max-time 1 -o /dev/null "$url"; then break; fi
    sleep .1
done

request() {
    local action=$1 extra=${2:-} bound=${3:-$from}
    local body
    body=$(printf '{"action":"%s","host":"127.0.0.1","port":1,"user":"fixture","password":"fixture","timezone":"UTC","channel":1,"from":%s,"to":%s,"access_from":%s,"access_to":%s%s}' \
        "$action" "$from" "$to" "$bound" "$now" "$extra")
    curl -sS --max-time 15 -H "Authorization: Bearer $token" -H 'Content-Type: application/json' \
        --data "$body" -D "$scratch/headers" -o "$scratch/response" -w '%{http_code}' "$url"
}

status() { "$php" -n -r '$d=json_decode(file_get_contents($argv[1]), true); echo $d["state"] ?? "";' "$scratch/response"; }
test "$(request window_prepare)" = 200
test "$(status)" = preparing
for attempt in {1..100}; do
    test "$(request window_status)" = 200
    state=$(status)
    if [[ $state == ready ]]; then break; fi
    test "$state" = preparing
    sleep .15
done
test "${state:-}" = ready
test "$(request window_video)" = 200
cp "$scratch/response" "$scratch/result.mp4"
duration=$(ffprobe -v error -show_entries format=duration -of csv=p=0 "$scratch/result.mp4")
awk -v duration="$duration" 'BEGIN {exit !(duration >= 7.8 && duration <= 8.2)}'
test "$(request window_video ',"range":"bytes=0-15"')" = 206
test "$(wc -c < "$scratch/response")" -eq 16
head -c 16 "$scratch/result.mp4" | cmp - "$scratch/response"
test "$(request window_video ',"head":true')" = 200
grep -qi '^X-Archive-Length: [1-9]' "$scratch/headers"
test ! -s "$scratch/response"

sleep 4
test "$(request window_status)" = 200
test "$(status)" = missing
test -z "$(find "$scratch/work" -type f -name '*.mp4' -print -quit)"
printf 'PASS: detached 10-minute MP4 job, two source clips, byte range and automatic expiry.\n'
