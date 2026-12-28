#!/usr/bin/env bash
# tests/run.sh <panel> (byteprint-mail ...) [own]: every test. The extension of this folder has to be installed there.
# "own" as the second word: the code of this folder is tested inside the test processes, not the installed one.
# No letter leaves the computer: a mail server of our own (catcher.py) stands beside the panel, and only the test process sends to it.
# People, servers and letters are made for the test and taken away again.
cd "$(dirname "$0")/.." || exit 2
export MSYS_NO_PATHCONV=1
[ -n "$1" ] || { echo "usage: tests/run.sh <panel> [own]"; exit 2; }
own=""; [ "$2" = own ] && own="-e MAILX=/tmp/mailx"
box=$1-panel-1 catch=$1-mailx-test bad=0

want=$(sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' extension.json | head -1)
have=$(docker exec "$box" sed -n 's/.*"version": *"\([^"]*\)".*/\1/p' /app/extensions/mail/extension.json 2>/dev/null | head -1)
[ -n "$own" ] || [ "$want" = "$have" ] || { echo "panel: did not run, $1 has version '${have:-none}' installed and this folder is $want"; exit 1; }
docker exec "$box" sh -c 'rm -rf /tmp/mailx; mkdir -p /tmp/mailx' && tar -cf - tests php routes resources database LICENSE extension.json fingerprint.json | docker exec -i "$box" tar -C /tmp/mailx -xf - || { echo "panel: did not run, the files could not be copied"; exit 1; }
net=$(docker inspect -f '{{range $name, $one := .NetworkSettings.Networks}}{{$name}}{{end}}' "$box")
docker rm -f "$catch" >/dev/null 2>&1
docker create --name "$catch" --network "$net" --memory 100m "${PYTHON_IMAGE:-python:3.13-alpine}" python -u /catcher.py >/dev/null && docker cp -q tests/catcher.py "$catch:/catcher.py" && docker start "$catch" >/dev/null || { echo "panel: did not run, there is no mail server for the test"; exit 1; }
trap 'docker rm -f "$catch" >/dev/null' EXIT
sleep 1

part() {
    out=$(docker exec -u nginx -e CATCHER="$catch" $own "$box" timeout "$2" php "/tmp/mailx/tests/$1.php" 2>&1)
    code=$?
    count=$(printf '%s\n' "$out" | tail -1 | sed -n 's/^\([0-9]*\) asked, 0 wrong$/\1/p')
    if [ "$code" = 0 ] && [ -n "$count" ]; then
        printf '%s\n' "$out" | grep -E '^waited ' | sed 's/^/  /'
        echo "$1: $count right"
    else
        printf '%s\n' "$out" | head -80 | cut -c1-700
        echo "$1: FAILED (code $code)"
        bad=1
    fi
}
if command -v node >/dev/null && [ -d node_modules ]; then
    out=$(node tests/page.mjs 2>&1) && echo "page: $(printf '%s\n' "$out" | tail -1 | sed 's/ asked, 0 wrong/ right/')" || { printf '%s\n' "$out" | tail -25; echo "page: FAILED"; bad=1; }
else echo "page: did not run, node or node_modules is missing"; fi
part units 120
part panel 900
docker exec "$box" rm -rf /tmp/mailx
exit $bad
