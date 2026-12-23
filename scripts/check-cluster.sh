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
# 保持探针进程和 SDK 连接池存活。仅宿主操作固定的 Compose 服务，探针通过集群状态确认切换。
"${compose[@]}" run --rm -T probe | while IFS= read -r line; do
    printf '%s\n' "$line"
    case "$line" in
        'STOP es1')  "${compose[@]}" stop -t 25 es1 </dev/null ;;
        'START es1') "${compose[@]}" start es1 </dev/null ;;
        "ES $ES_TEST_SERVER_VERSION "*)
            # 仅归档探针断言通过后的固定摘要，不写入 SDK 异常、环境变量或容器日志。
            if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then
                printf -- '- %s\n' "$line" >> "$GITHUB_STEP_SUMMARY"
            fi
            ;;
    esac
done
