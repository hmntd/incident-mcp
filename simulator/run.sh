#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

if [[ -f "${SCRIPT_DIR}/.env" ]]; then
    set -a
    # shellcheck disable=SC1091
    source "${SCRIPT_DIR}/.env"
    set +a
fi

read_env_value() {
    local file="$1"
    local key="$2"
    if [[ -f "${file}" ]]; then
        grep -E "^${key}=" "${file}" | head -n1 | cut -d'=' -f2- | tr -d '"' | tr -d "'" || true
    fi
}

read_control_plane_env() {
    local key="$1"
    local val
    val="$(read_env_value "${ROOT_DIR}/.env" "${key}")"
    if [[ -z "${val}" ]]; then
        val="$(read_env_value "${ROOT_DIR}/control-plane/.env" "${key}")"
    fi
    printf '%s' "${val}"
}

OTLP_URL="${OTLP_URL:-http://127.0.0.1:4318}"
MCP_URL="${MCP_URL:-http://127.0.0.1:4319}"
CONTROL_PLANE_URL="${CONTROL_PLANE_URL:-http://127.0.0.1:8000}"
BURST_COUNT="${BURST_COUNT:-100}"
TRIAGE_WAIT_SECONDS="${TRIAGE_WAIT_SECONDS:-60}"
CONTAINER_WEB="${CONTAINER_WEB:-incident-mcp-web}"
CONTAINER_REDIS="${CONTAINER_REDIS:-incident-mcp-redis}"

REDIS_HOST="${REDIS_HOST:-$(read_control_plane_env REDIS_HOST)}"
REDIS_HOST="${REDIS_HOST:-127.0.0.1}"
REDIS_PORT="${REDIS_PORT:-$(read_control_plane_env REDIS_PORT)}"
REDIS_PORT="${REDIS_PORT:-6379}"
TRIAGE_GIT_WEBHOOK_SECRET="${TRIAGE_GIT_WEBHOOK_SECRET:-$(read_control_plane_env TRIAGE_GIT_WEBHOOK_SECRET)}"
OTLP_AUTH_TOKEN="${OTLP_AUTH_TOKEN:-$(read_control_plane_env OTLP_AUTH_TOKEN)}"
MCP_AUTH_TOKEN="${MCP_AUTH_TOKEN:-$(read_control_plane_env MCP_AUTH_TOKEN)}"
CONTROL_PLANE_AUTH_TOKEN="${CONTROL_PLANE_AUTH_TOKEN:-$(read_control_plane_env CONTROL_PLANE_AUTH_TOKEN)}"

otlp_auth_args=()
[[ -n "${OTLP_AUTH_TOKEN}" ]] && otlp_auth_args=(-H "Authorization: Bearer ${OTLP_AUTH_TOKEN}")
mcp_auth_args=()
[[ -n "${MCP_AUTH_TOKEN}" ]] && mcp_auth_args=(-H "Authorization: Bearer ${MCP_AUTH_TOKEN}")
cp_auth_args=()
[[ -n "${CONTROL_PLANE_AUTH_TOKEN}" ]] && cp_auth_args=(-H "Authorization: Bearer ${CONTROL_PLANE_AUTH_TOKEN}")

DRY_RUN=0

usage() {
    cat <<EOF
Usage: $(basename "$0") [--dry-run] [--help]

End-to-end outage simulator for incident-mcp:
  1. Seeds 2 historical postmortems into PostgreSQL.
  2. Posts a simulated buggy commit diff to ${CONTROL_PLANE_URL}/api/webhooks/git.
  3. Fires ${BURST_COUNT} identical OTLP error logs to ${OTLP_URL}/v1/logs.
  4. Verifies Redis deduplication, autonomous triage, commit correlation, MCP, and Vue 3 UI.

Options:
  --dry-run   Validate local tooling & configuration and print planned steps without calling services.
  --help      Show this help text.
EOF
}

for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        --help|-h) usage; exit 0 ;;
        *) echo "Unknown option: $arg" >&2; usage; exit 1 ;;
    esac
done

for bin in curl jq; do
    if ! command -v "${bin}" >/dev/null 2>&1; then
        echo "Missing required command: ${bin}" >&2
        exit 1
    fi
done

if ! command -v docker >/dev/null 2>&1 && ! command -v php >/dev/null 2>&1; then
    echo "Missing required runtime: install docker (recommended) or php." >&2
    exit 1
fi

docker_container_running() {
    local container="$1"
    if ! command -v docker >/dev/null 2>&1; then
        return 1
    fi
    local state
    state="$(docker inspect -f '{{.State.Running}}' "${container}" 2>/dev/null || true)"
    [[ "${state}" == "true" ]]
}

detect_seed_mode() {
    if docker_container_running "${CONTAINER_WEB}"; then
        echo "docker (${CONTAINER_WEB})"
    elif command -v php >/dev/null 2>&1; then
        echo "host php"
    elif command -v docker >/dev/null 2>&1; then
        echo "docker (${CONTAINER_WEB}, start stack first)"
    else
        echo "unavailable"
    fi
}

run_seed_postmortems() {
    if docker_container_running "${CONTAINER_WEB}"; then
        docker exec -i "${CONTAINER_WEB}" php < "${SCRIPT_DIR}/seed_postmortems.php"
    elif command -v php >/dev/null 2>&1; then
        php "${SCRIPT_DIR}/seed_postmortems.php"
    else
        echo "Cannot seed postmortems: container '${CONTAINER_WEB}' is not running and host 'php' is not installed." >&2
        echo "Run 'docker compose up -d' first or install PHP on the host." >&2
        return 1
    fi
}

redis_cmd() {
    if command -v redis-cli >/dev/null 2>&1; then
        redis-cli -h "${REDIS_HOST}" -p "${REDIS_PORT}" "$@"
    elif command -v docker >/dev/null 2>&1; then
        docker exec "${CONTAINER_REDIS}" redis-cli "$@"
    else
        echo "Neither redis-cli nor docker is available." >&2
        return 1
    fi
}

if [[ "${DRY_RUN}" -eq 1 ]]; then
    seed_mode="$(detect_seed_mode)"
    echo "[dry-run] Configuration verified:"
    echo "  OTLP_URL          = ${OTLP_URL}"
    echo "  MCP_URL           = ${MCP_URL}"
    echo "  CONTROL_PLANE_URL = ${CONTROL_PLANE_URL}"
    echo "  REDIS             = ${REDIS_HOST}:${REDIS_PORT}"
    echo "  BURST_COUNT       = ${BURST_COUNT}"
    echo "  WAIT_SECONDS      = ${TRIAGE_WAIT_SECONDS}"
    echo "  SEED_RUNNER       = ${seed_mode}"
    echo "[dry-run] Planned phases:"
    echo "  1. Seed 2 postmortems via ${seed_mode}"
    echo "  2. POST simulated buggy commit diff to ${CONTROL_PLANE_URL}/api/webhooks/git"
    echo "  3. POST ${BURST_COUNT} identical OTLP error logs to ${OTLP_URL}/v1/logs"
    echo "  4. Verify Redis dedup + stream triggers, Laravel triage report (when LLM configured), MCP tool output, and UI link"
    exit 0
fi

echo "==> Pre-flight health checks..."
for url in "${OTLP_URL}/health" "${MCP_URL}/health" "${CONTROL_PLANE_URL}/up"; do
    code="$(curl -s -o /dev/null -w "%{http_code}" "${url}" || true)"
    if [[ "${code}" != "200" ]]; then
        echo "Service check failed for ${url} (HTTP ${code})." >&2
        echo "Ensure docker compose, ingest-mcp, and Laravel (FrankenPHP + horizon + triage:consume) are running." >&2
        exit 1
    fi
done
stats_json="$(curl -s "${cp_auth_args[@]}" "${CONTROL_PLANE_URL}/api/stats" || true)"
llm_configured="$(echo "${stats_json}" | jq -r '.llm_configured // false' 2>/dev/null || echo "false")"
echo "    All HTTP health checks passed (llm_configured=${llm_configured})."

echo "==> Phase 1: Seeding 2 historical postmortems..."
seed_out="$(run_seed_postmortems)"
echo "    ${seed_out}"

BUGGY_SHA="deadbeef1234567890abcdef1234567890abcdef"
echo "==> Phase 2: Posting simulated buggy commit (${BUGGY_SHA})..."
commit_payload="$(jq -n \
    --arg sha "${BUGGY_SHA}" \
    --arg committed_at "$(date -u +"%Y-%m-%dT%H:%M:%SZ")" \
    '{
        sha: $sha,
        repo: "acme/checkout-api",
        author: "dev-simulator",
        message: "Reduce checkout-api pg pool max_connections to 2",
        changed_files: ["pool.php"],
        diff_summary: "--- a/pool.php\n+++ b/pool.php\n@@ -1,4 +1,4 @@\n <?php\n function checkout_pool_max_connections(): int {\n-    return 20;\n+    return 2;\n }",
        committed_at: $committed_at
    }')"

webhook_headers=(-H "Content-Type: application/json" -H "Accept: application/json")
if [[ -n "${TRIAGE_GIT_WEBHOOK_SECRET}" ]]; then
    webhook_headers+=(-H "X-Webhook-Secret: ${TRIAGE_GIT_WEBHOOK_SECRET}")
fi

webhook_resp="$(curl -s -w "\n%{http_code}" -X POST "${CONTROL_PLANE_URL}/api/webhooks/git" \
    "${webhook_headers[@]}" \
    -d "${commit_payload}")"
webhook_code="$(echo "${webhook_resp}" | tail -n1)"
webhook_body="$(echo "${webhook_resp}" | sed '$d')"
if [[ "${webhook_code}" != "201" ]]; then
    echo "Git webhook failed (HTTP ${webhook_code}): ${webhook_body}" >&2
    exit 1
fi
echo "    Commit stored: ${webhook_body}"

echo "==> Phase 3: Firing burst of ${BURST_COUNT} identical OTLP error logs..."
before_xlen="$(redis_cmd XLEN incident:anomalies || echo 0)"
while IFS= read -r key; do
    [[ -n "${key}" ]] && redis_cmd DEL "${key}" >/dev/null
done < <(redis_cmd KEYS "dedup:checkout-api:*" || true)

otlp_payload="$(jq -n \
    --arg ts "$(date +%s)000000000" \
    '{
        resourceLogs: [{
            resource: {
                attributes: [{ key: "service.name", value: { stringValue: "checkout-api" } }]
            },
            scopeLogs: [{
                logRecords: [{
                    timeUnixNano: $ts,
                    severityNumber: 17,
                    severityText: "ERROR",
                    body: { stringValue: "PoolAcquireTimeoutError: DB connection pool exhausted" },
                    traceId: "abcdef0123456789abcdef0123456789",
                    spanId: "0123456789abcdef",
                    attributes: [{
                        key: "exception.stacktrace",
                        value: { stringValue: "PoolAcquireTimeoutError: timeout\n    at Pool.acquire (pool.php:4)" }
                    }]
                }]
            }]
        }]
    }')"

failed_requests=0
for _ in $(seq 1 "${BURST_COUNT}"); do
    status_code="$(curl -s -o /dev/null -w "%{http_code}" -X POST "${OTLP_URL}/v1/logs" \
        -H "Content-Type: application/json" \
        "${otlp_auth_args[@]}" \
        -d "${otlp_payload}")"
    if [[ "${status_code}" != "200" ]]; then
        failed_requests=$((failed_requests + 1))
    fi
done

if [[ "${failed_requests}" -gt 0 ]]; then
    echo "${failed_requests}/${BURST_COUNT} OTLP requests did not return HTTP 200." >&2
    exit 1
fi
echo "    All ${BURST_COUNT} OTLP log requests accepted (HTTP 200)."

sleep 2
after_xlen="$(redis_cmd XLEN incident:anomalies || echo 0)"
stream_delta=$((after_xlen - before_xlen))
dedup_key="$(redis_cmd KEYS "dedup:checkout-api:*" | head -n1 || true)"
dedup_val="0"
if [[ -n "${dedup_key}" ]]; then
    dedup_val="$(redis_cmd GET "${dedup_key}" || echo 0)"
fi

echo "==> Phase 4: Verifying deduplication & autonomous triage..."
echo "    Redis dedup key   : ${dedup_key:-none} (count=${dedup_val})"
echo "    Stream delta      : +${stream_delta} entries in incident:anomalies (deduplicated from ${BURST_COUNT} logs)"

if [[ "${stream_delta}" -lt 1 || "${stream_delta}" -gt 3 ]]; then
    echo "Unexpected Redis Stream delta (${stream_delta}); expected deduplicated triggers (1..3)." >&2
    exit 1
fi

echo "    Waiting up to ${TRIAGE_WAIT_SECONDS}s for episode ingestion$( [[ "${llm_configured}" == "true" ]] && echo " & autonomous triage" )..."
episode_id=""
has_report="false"
deadline=$((SECONDS + TRIAGE_WAIT_SECONDS))

while [[ "${SECONDS}" -lt "${deadline}" ]]; do
    episodes_json="$(curl -s "${cp_auth_args[@]}" "${CONTROL_PLANE_URL}/api/episodes?service_name=checkout-api&limit=5")"
    episode_id="$(echo "${episodes_json}" | jq -r '.episodes[0].id // empty')"
    has_report="$(echo "${episodes_json}" | jq -r '.episodes[0].has_report // false')"
    if [[ -n "${episode_id}" && ( "${has_report}" == "true" || "${llm_configured}" != "true" ) ]]; then
        break
    fi
    sleep 2
done

if [[ -z "${episode_id}" ]]; then
    echo "No checkout-api episode found in control-plane yet. Ensure php artisan triage:consume is running." >&2
    exit 1
fi

detail_json="$(curl -s "${cp_auth_args[@]}" "${CONTROL_PLANE_URL}/api/episodes/${episode_id}")"
ep_status="$(echo "${detail_json}" | jq -r '.episode.status')"
ep_count="$(echo "${detail_json}" | jq -r '.episode.occurrence_count')"
ep_tokens="$(echo "${detail_json}" | jq -r '.episode.tokens_consumed')"
ep_commit="$(echo "${detail_json}" | jq -r '.episode.suspected_commit // "none"')"
pm_count="$(echo "${detail_json}" | jq -r '(.episode.report.matched_postmortems // []) | length')"
patch_status="$(echo "${detail_json}" | jq -r '.episode.report.verification.status // "none"')"
summary="$(echo "${detail_json}" | jq -r '.episode.report.summary // "pending"')"

echo ""
echo "=== Simulation Result ==="
echo "  Episode ID        : ${episode_id}"
echo "  Status            : ${ep_status}"
echo "  Occurrences       : ${ep_count}"
echo "  Tokens Consumed   : ${ep_tokens}"
echo "  Suspected Commit  : ${ep_commit}"
echo "  Matched Postmortems: ${pm_count}"
echo "  Patch Verification: ${patch_status}"
echo "  Summary           : ${summary}"
echo "  Vue 3 Triage UI   : ${CONTROL_PLANE_URL}/episodes/${episode_id}"

echo "==> Checking MCP server tool response..."
mcp_resp="$(curl -s -X POST "${MCP_URL}/mcp/messages" \
    -H "Content-Type: application/json" \
    -H "X-MCP-Client-Id: simulator" \
    "${mcp_auth_args[@]}" \
    -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"list_incident_episodes","arguments":{"service_name":"checkout-api","limit":1}}}')"
echo "    MCP tool response ok: $(echo "${mcp_resp}" | jq -r '(.result.isError // true) == false')"

if [[ "${llm_configured}" != "true" ]]; then
    echo ""
    echo "Note: No server-side LLM is configured (LLM_DRIVER is unset), so autonomous AI root-cause triage was skipped."
    echo "      Open ${CONTROL_PLANE_URL} -> 'Connect LLM' (or run ./scripts/add-local-llm.sh <qwen|deepseek|ollama>) to enable AI reports."
elif [[ "${has_report}" != "true" ]]; then
    echo "Warning: Triage report did not complete within ${TRIAGE_WAIT_SECONDS}s (check Horizon & LLM driver)." >&2
    exit 1
fi
