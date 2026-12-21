#!/usr/bin/env bash
set -euo pipefail

# 仅创建一次性 Compose 项目，不接入宿主 ES，也不发布端口。
case "${1:-}" in
    7.17.29) sdk='7.17.*'; illuminate=11 ;;
    8.19.0)  sdk='8.19.*'; illuminate=12 ;;
    9.6.0)   sdk='9.6.*'; illuminate=12 ;;
    *) echo 'Usage: bash scripts/check-cluster.sh 7.17.29|8.19.0|9.6.0' >&2; exit 2 ;;
esac
cd "$(dirname "$0")/cluster"
export ES_TEST_SERVER_VERSION="$1"
suffix=$(openssl rand -hex 8)
ES_PASSWORD=$(openssl rand -hex 20)
export ES_PASSWORD ES_TEST_INDEX="lowell_esqb_test_tls_$suffix"
compose=(docker compose --project-name "esqb-tls-$suffix" -f compose.yaml)
cleanup() {
    "${compose[@]}" down --volumes --timeout 15
}
trap cleanup EXIT
"${compose[@]}" run --rm -T certs
"${compose[@]}" up -d es1 es2 es3
"${compose[@]}" run --rm -T consumer "$sdk" "$illuminate" --prepare /app
"${compose[@]}" run --rm -T probe healthy
"${compose[@]}" stop -t 25 es1
"${compose[@]}" run --rm -T probe outage
"${compose[@]}" start es1
"${compose[@]}" run --rm -T probe recovered
