#!/bin/bash
# Visual check of pages in a real browser at mobile widths (see docs/PREVIEW.md).
#   ./bin/preview.sh            dump pages + open them in Chrome (all widths)
#   ./bin/preview.sh dump       only render HTML into var/preview
#   ./bin/preview.sh shots ...  only the browser part; extra args go to preview.mjs
#   ./bin/preview.sh serve ...  serve the dumped pages on the LAN for a real phone
#                               (add --dump to re-render first); extra args go to serve.mjs
set -eo pipefail
cd "$(dirname "$0")/.."

step="${1:-all}"
[ $# -gt 0 ] && shift

dump() {
    # PHPUnit is only ever started through test.sh (it selects the test DB).
    ./bin/test.sh tests/Preview
}

shots() {
    if [ ! -d tools/preview/node_modules ]; then
        (cd tools/preview && npm install --no-audit --no-fund)
    fi
    node tools/preview/preview.mjs "$@"
}

serve() {
    if [ "$1" = "--dump" ]; then
        shift
        dump
    fi
    node tools/preview/serve.mjs "$@"
}

case "$step" in
    dump) dump ;;
    shots) shots "$@" ;;
    serve) serve "$@" ;;
    all) dump && shots "$@" ;;
    *) echo "Usage: $0 [dump|shots|serve|all] [preview.mjs options]" >&2; exit 1 ;;
esac
