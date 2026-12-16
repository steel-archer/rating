#!/bin/bash
# Updates Composer packages that have security advisories.
# Usage: docker compose exec app bin/fix-audit.sh   (runs inside the app container)

set -u

PARSE_PHP='
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    echo implode(" ", array_keys($data["advisories"] ?? []));
'

vulnerable_packages() {
    local json
    # composer audit exits non-zero when advisories exist, which is expected here
    json=$(composer audit --format=json --no-interaction 2>/dev/null) || true
    if [ -z "$json" ]; then
        return 0
    fi
    printf '%s' "$json" | php -r "$PARSE_PHP"
}

# 1. Collect packages with advisories
echo ">>> composer audit"
echo
PKGS=$(vulnerable_packages)

if [ -z "$PKGS" ]; then
    echo "No vulnerable packages found."
    echo
    exit 0
fi

echo "Vulnerable packages: $PKGS"
echo

# 2. Update the vulnerable packages; retry once with -W when composer asks for it
#    or when advisories remain because dependent packages block the fix
FLAGS=()

for attempt in 1 2; do
    echo ">>> Running (attempt $attempt): composer update $PKGS ${FLAGS[*]:-} --no-interaction"
    echo
    # shellcheck disable=SC2086
    OUT=$(composer update $PKGS ${FLAGS[@]+"${FLAGS[@]}"} --no-interaction 2>&1)
    RC=$?
    echo "$OUT"
    echo

    if [ $RC -eq 0 ]; then
        echo ">>> composer audit (verifying update)"
        echo
        PKGS=$(vulnerable_packages)
        if [ -z "$PKGS" ]; then
            break
        fi
        echo "Still vulnerable after update: $PKGS"
        echo
        RC=1
    elif ! echo "$OUT" | grep -qE -- '(-w|-W|--with-all-dependencies|--with-dependencies)'; then
        echo "Update failed for a reason other than missing -W. Stopping."
        echo
        exit $RC
    fi

    if [ ${#FLAGS[@]} -gt 0 ]; then
        echo "Still failing even with -W. Stopping."
        echo
        exit $RC
    fi

    FLAGS=("-W")
    echo ">>> Adding flags: -W"
    echo
done

echo ">>> Running: composer audit"
echo
composer audit
echo
