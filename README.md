# incident-mcp

**Self-hosted OpenTelemetry ingestor, alert-storm deduplicator, Model Context Protocol (MCP) server, and autonomous incident triage platform.**

`incident-mcp` receives OTLP logs and traces from your applications, collapses noisy error bursts into single incident episodes, correlates them with recent Git commits and past postmortems, exposes live diagnostics to your AI assistant over MCP, and optionally runs autonomous AI root-cause analysis with sandboxed patch verification — all running locally via Docker Compose.

No LLM or external API key is enabled or required by default: out of the box you get OTLP ingestion, deduplication, live incident episodes, Git commit correlation, the Vue 3 Triage UI, and the MCP server for bring-your-own AI clients (Claude Desktop, Cursor, etc.).

---

## Architecture & Data Flow

```text
  Apps (OTLP gRPC :4317 / HTTP :4318) ──▶ ingest-mcp ──▶ Bounded Queue (4096, 429 / RESOURCE_EXHAUSTED)
                                             │                             │
                                             │                             ▼
  AI Clients (Claude/Cursor)                 │                   PostgreSQL 18 (TimescaleDB + pgvector)
       ▲                                     │                             ▲
       │ MCP SSE (:4319)                     ▼                             │
  ingest-mcp (:4319 / --stdio) ◀──── Redis 8.12 (Dedup + Streams) ──▶ triage-consumer
                                                                           │
  GitHub / GitLab / CI ──▶ control-plane (:8000 /api/webhooks/*)           ▼
                                │                                    Laravel Horizon ──▶ Slack / Discord / Teams / PagerDuty
                                ▼                                          │
                         Vue 3 Triage UI (:8000) ◀──── LlmClient + HybridSearch (RRF) + SandboxVerifier
```

### Core Components

| Service / Directory | Stack | Ports | Responsibility |
| --- | --- | --- | --- |
| **`ingest-mcp/`** | Rust (Axum, Tonic, Tokio, SQLx, xxHash3) | `:4317`, `:4318`, `:4319` | High-throughput OTLP gRPC (`:4317`) & HTTP Protobuf/JSON (`:4318`) ingestor, bounded backpressure queue (`4096` slots), Redis deduplication + Redis Streams producer, and JSON-RPC 2.0 MCP server (`:4319` SSE + `--stdio` CLI) with Redis token-bucket rate limiting. |
| **`control-plane/`** (API + UI + Horizon + Consumer) | Laravel 13, PHP, FrankenPHP, Horizon, Vue 3, TypeScript, PrimeVue v4, Tailwind CSS v4 | `:8000` | Consumes `incident:anomalies` via Redis consumer group (`triage:consume`), dispatches `TriageIncidentJob` through Horizon, runs hybrid search (Reciprocal Rank Fusion over `pgvector` cosine distance + PostgreSQL `ts_rank`), enforces per-episode & daily Redis token budgets, verifies generated patches in a sandbox, and serves the dark-mode Triage SPA & Horizon dashboard over FrankenPHP. |
| **`postgres`** | TimescaleDB (`timescale/timescaledb-ha:pg18`) + `pgvector` | `:5432` | Stores raw `telemetry_events` (TimescaleDB hypertable with 14-day retention policy), `incident_episodes`, `commit_diffs` (`vector(768)` + `tsvector`), and `postmortems` (`vector(768)` + `tsvector`). |
| **`redis`** | Redis `8.12-alpine` | `:6379` | Holds deduplication counters (`dedup:{service}:{fp}`), anomaly stream (`incident:anomalies`), MCP token buckets (`mcp:rate:{client}`), LLM token budgets, and Laravel Horizon queues. |
| **`simulator/`** | Bash, PHP, curl, jq | — | End-to-end outage simulator that seeds historical postmortems, posts a buggy commit diff, fires a burst of 100 identical OTLP errors, and verifies deduplication, triage, MCP output, and UI links. |
| **`scripts/`** | Bash | — | `add-local-llm.sh` — generates/removes Docker Compose overlays to attach a local containerized LLM (`qwen`, `deepseek`, or `ollama`). |

---

## Quick Start (Docker Compose)

Prerequisites: **Docker** & **Docker Compose** (plus `curl` and `jq` if you want to run `./simulator/run.sh`).

### 1. Clone and configure `.env`

```bash
git clone <your-repo-url> incident-mcp
cd incident-mcp
cp .env.example .env
```

> **Note:** In local development (`APP_ENV=local`), `control-plane/docker/entrypoint.sh` derives a deterministic `APP_KEY` automatically if it is left empty. For non-local environments, generate and set `APP_KEY` explicitly in `.env`:
> ```bash
> php control-plane/artisan key:generate --show
> ```

### 2. Start the stack

```bash
docker compose up -d --build
```

Once healthy, open:
- **Triage UI:** [http://127.0.0.1:8000](http://127.0.0.1:8000)
- **Laravel Horizon:** [http://127.0.0.1:8000/horizon](http://127.0.0.1:8000/horizon)
- **OTLP Ingestor:** `http://127.0.0.1:4318`
- **MCP SSE Server:** `http://127.0.0.1:4319/mcp/sse`

### 3. Run the end-to-end simulator

```bash
./simulator/run.sh
```

The simulator runs without requiring PHP on the host (it executes `simulator/seed_postmortems.php` inside the running `incident-mcp-web` container when available), pushes a simulated buggy commit, fires 100 identical OTLP error logs, verifies Redis deduplication (`100` logs → `1–3` stream triggers at counts `1`, `50`, `500`), checks the MCP `list_incident_episodes` tool, and prints the direct UI link to the created episode.

If `LLM_DRIVER` is unset, the simulator cleanly completes ingestion, deduplication, and MCP checks and skips the autonomous AI report.

---

## Connecting Your Applications

### 1. Export OpenTelemetry Logs & Traces (`:4317` gRPC or `:4318` HTTP)

Point any OpenTelemetry SDK or collector at `ingest-mcp` using **gRPC** (`:4317`), **HTTP/Protobuf** (`:4318`, SDK default), or **HTTP/JSON** (`:4318`):

```bash
# Option A: Standard OTLP gRPC (recommended default)
OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4317
OTEL_EXPORTER_OTLP_PROTOCOL=grpc
OTEL_SERVICE_NAME=my-service

# Option B: OTLP HTTP Protobuf or JSON on :4318
OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf   # or http/json
OTEL_SERVICE_NAME=my-service
```

**How ingestion works:**
- Accepts OTLP gRPC (`LogsService/Export`, `TraceService/Export`) on `:4317` and HTTP `POST /v1/logs` & `POST /v1/traces` (`application/x-protobuf` or `application/json`) on `:4318`.
- Filters for `ERROR` / `FATAL` log records and trace spans with `duration_ms > 2000.0` (recorded as `LATENCY_BREACH`).
- Computes a deterministic 64-bit `xxh3_64` fingerprint over `service_name` + normalized top stack frame.
- Buffers events through a bounded `4096`-item channel (returns HTTP `429` / gRPC `RESOURCE_EXHAUSTED` instead of exhausting memory under traffic spikes).
- Inserts raw events into `telemetry_events` and increments `dedup:{service_name}:{fingerprint}` in Redis (`60s` TTL), publishing an `episode.triggered` message to `incident:anomalies` only on counts `1`, `50`, and `500`.

### 2. Native GitHub, GitLab & Custom Git Webhooks

Configure repository push webhooks natively or post custom CI diffs:

- **GitHub (`POST /api/webhooks/github`):** Point a GitHub repository webhook (`push` events) and set `TRIAGE_GITHUB_WEBHOOK_SECRET` in `.env` — verified via `X-Hub-Signature-256` HMAC-SHA256.
- **GitLab (`POST /api/webhooks/gitlab`):** Point a GitLab Push Events webhook and set `TRIAGE_GITLAB_WEBHOOK_SECRET` in `.env` — verified via `X-Gitlab-Token`.
- **Custom CI (`POST /api/webhooks/git`):**
```bash
curl -X POST http://localhost:8000/api/webhooks/git \
  -H "Content-Type: application/json" \
  -d '{
    "sha": "a1b2c3d4e5f678901234567890abcdef12345678",
    "repo": "acme/my-service",
    "author": "ci-bot",
    "message": "Update DB connection pool settings",
    "changed_files": ["src/db/pool.ts"],
    "diff_summary": "--- a/src/db/pool.ts\n+++ b/src/db/pool.ts\n-  max: 20\n+  max: 2"
  }'
```

If `TRIAGE_GIT_WEBHOOK_SECRET` is set in `.env`, pass it in the `X-Webhook-Secret` header. Optional `committed_at` (ISO 8601) defaults to the current timestamp. If an embedding provider is configured, `commit_diffs` automatically stores a 768-dim vector alongside the full-text `tsvector`.

### 3. Outbound Alert Notifications (Slack, Discord, Teams, PagerDuty)

Set any combination of these environment variables in root `.env` to receive async alerts (dispatched via Horizon) whenever a new incident episode opens or when autonomous triage produces a verified patch:

| Channel | Variable |
| --- | --- |
| Slack | `NOTIFY_SLACK_WEBHOOK_URL` |
| Discord | `NOTIFY_DISCORD_WEBHOOK_URL` |
| Microsoft Teams | `NOTIFY_TEAMS_WEBHOOK_URL` |
| PagerDuty Events v2 | `NOTIFY_PAGERDUTY_ROUTING_KEY` |

---

## Connecting Your AI Client via MCP (`:4319` or `--stdio`)

`ingest-mcp` exposes a JSON-RPC 2.0 MCP server so engineers can query live incidents, traces, suspect commits, and historical postmortems directly from Claude Desktop, Cursor, or custom CI agents — even without enabling autonomous server-side LLM triage.

### HTTP SSE Client Configuration

```json
{
  "mcpServers": {
    "incident-mcp": {
      "url": "http://localhost:4319/mcp/sse"
    }
  }
}
```

SSE clients pass `X-MCP-Client-Id` (or rely on default client bucket) subject to Redis token-bucket rate limiting (`MCP_RATE_LIMIT_CAPACITY=60`, `MCP_RATE_LIMIT_REFILL_PER_SEC=1.0`).

### `--stdio` Mode

For local stdio MCP clients:

```bash
./ingest-mcp/target/release/ingest-mcp --stdio
```

### Exposed MCP Tools

| Tool | Arguments | Purpose |
| --- | --- | --- |
| `list_incident_episodes` | `status?`, `service_name?`, `limit?` | Lists recent/active episodes from `incident_episodes`. |
| `inspect_trace_waterfall` | `trace_id` | Returns chronologically ordered spans/logs for a trace from `telemetry_events`. |
| `find_suspect_commits` | `service_name`, `since_minutes?` | Queries recent entries in `commit_diffs` around an incident window. |
| `search_similar_incidents` | `query_text`, `limit?` | Runs PostgreSQL full-text (`ts_rank`) search against `postmortems`. |

---

## Enabling Autonomous AI Triage (Optional)

When `LLM_DRIVER` is configured, `TriageIncidentJob` embeds the incident context, runs hybrid RRF search across `postmortems` and `commit_diffs`, prompts the LLM for a structured JSON root-cause report + unified diff patch, and runs `SandboxVerifier` before marking any patch `verified`.

You can inspect these options interactively anytime in the UI via **Connect LLM** (or **Setup & Integrations**).

### Option 1: One-Command Local Docker LLM (`qwen`, `deepseek`, or `ollama`)

Attach a containerized local model server using [`scripts/add-local-llm.sh`](scripts/add-local-llm.sh):

```bash
# Qwen2.5-Coder-7B + nomic-embed-text (via llama.cpp)
./scripts/add-local-llm.sh qwen --override

# OR DeepSeek-R1-Distill-Qwen-7B + nomic-embed-text (via llama.cpp)
./scripts/add-local-llm.sh deepseek --override

# OR Ollama + automatic model puller
./scripts/add-local-llm.sh ollama --override

docker compose up -d --build
```

Use `--override` to write a gitignored `docker-compose.override.yml`, or omit it to write `docker-compose.llm.yml` (`docker compose -f docker-compose.yml -f docker-compose.llm.yml up -d --build`). To detach it later:

```bash
./scripts/add-local-llm.sh --remove
docker compose up -d
```

### Option 2: Cloud API Drivers in `.env`

Set `LLM_DRIVER` and its API key in root `.env`, then restart (`docker compose up -d`):

| `LLM_DRIVER` | Required Variables | Notes |
| --- | --- | --- |
| `qwen` | `QWEN_API_KEY` | OpenAI-compatible chat + 768-dim embeddings (also works with custom `QWEN_BASE_URL` / `QWEN_EMBED_BASE_URL`). |
| `deepseek` | `DEEPSEEK_API_KEY` | OpenAI-compatible chat + embeddings endpoint (`DEEPSEEK_EMBED_BASE_URL`). |
| `openai` | `OPENAI_API_KEY` | Chat + embeddings (`OPENAI_CHAT_MODEL`, `OPENAI_EMBED_MODEL`). |
| `gemini` | `GEMINI_API_KEY` | Chat + 768-dim embeddings (`gemini-2.5-flash`, `text-embedding-004`). |
| `anthropic` | `ANTHROPIC_API_KEY` | Chat triage; set `LLM_EMBED_DRIVER` (e.g., `ollama` or `openai`) for vector embeddings. |
| `ollama` | `OLLAMA_BASE_URL` | Defaults to `http://host.docker.internal:11434` to reach host Ollama/LM Studio from Docker. |

### Token Budgets & Sandboxed Patch Verification

- **Token Budgets (`.env`):** `TRIAGE_EPISODE_TOKEN_BUDGET=15000` (24h Redis TTL per episode) and `TRIAGE_DAILY_TOKEN_BUDGET=250000` (48h Redis TTL).
- **Patch Verification (`.env`):** Set `TRIAGE_SANDBOX_REPO_PATH` and `TRIAGE_SANDBOX_TEST_CMD` (e.g., `/sandbox/sample-service` and `php test.php`). `SandboxVerifier` copies the directory to an isolated temp path, applies the LLM's unified diff with `patch`, runs the test command under `TRIAGE_SANDBOX_TIMEOUT`, and marks the mitigation `verified` only on exit code `0`.

---

## API & Schema Reference

### HTTP Endpoints

| Service | Method & Path | Description |
| --- | --- | --- |
| `ingest-mcp` (`:4317`) | gRPC `LogsService` / `TraceService` | Standard OTLP gRPC ingestion for logs and spans. |
| `ingest-mcp` (`:4318`) | `GET /health` | Liveness + PostgreSQL/Redis readiness check. |
| `ingest-mcp` (`:4318`) | `POST /v1/logs` | OTLP HTTP/Protobuf and HTTP/JSON log ingestion. |
| `ingest-mcp` (`:4318`) | `POST /v1/traces` | OTLP HTTP/Protobuf and HTTP/JSON span ingestion (`>2000ms` marked `LATENCY_BREACH`). |
| `ingest-mcp` (`:4319`) | `GET /health`, `GET /mcp/sse`, `POST /mcp/messages` | MCP SSE stream and JSON-RPC 2.0 endpoint. |
| `control-plane` (`:8000`) | `GET /api/episodes` | List episodes (`status`, `service_name`, `limit` filters). |
| `control-plane` (`:8000`) | `GET /api/episodes/{id}` | Detailed episode, telemetry timeline, suspect commit, matched postmortems, report, patch verification, and saved postmortem. |
| `control-plane` (`:8000`) | `POST /api/episodes/{id}/resolve` | Mark an episode as `resolved` and optionally save an embedded (or FTS-fallback) record into `postmortems`. |
| `control-plane` (`:8000`) | `POST /api/episodes/{id}/triage` | Manually queue `TriageIncidentJob` for an `open` or `mitigated` episode when an LLM is configured. |
| `control-plane` (`:8000`) | `GET /api/stats` | Dashboard metrics, active services, token budget, `llm_driver` / `llm_configured`, and `notification_channels`. |
| `control-plane` (`:8000`) | `POST /api/webhooks/git` | Ingest a custom Git commit diff payload into `commit_diffs`. |
| `control-plane` (`:8000`) | `POST /api/webhooks/github` | Native GitHub `push` / `ping` webhook (`X-Hub-Signature-256` HMAC-SHA256). |
| `control-plane` (`:8000`) | `POST /api/webhooks/gitlab` | Native GitLab `push` webhook (`X-Gitlab-Token`). |

### PostgreSQL Schema ([`infra/schema.sql`](infra/schema.sql))

- **`telemetry_events`** — TimescaleDB hypertable partitioned on `time` with a 14-day automatic retention policy.
- **`incident_episodes`** — Tracks aggregated incidents with a partial unique index ensuring one active (`open` / `triaging`) episode per `(service_name, fingerprint)`.
- **`commit_diffs`** — Stores recent Git commits with `vector(768)` HNSW index and generated GIN `tsvector`.
- **`postmortems`** — Historical incident resolutions with `vector(768)` HNSW index and generated GIN `tsvector`.

---

## Production Hardening

All services stay open out-of-the-box for fast local testing; before exposing `incident-mcp` outside localhost or a private VPC, enable these hardening controls:

### 1. Authentication & Access Control

Set tokens/headers in root `.env` and recreate the containers (`docker compose up -d`):

- **OTLP Ingestor (`:4317` gRPC & `:4318` HTTP):** Set `OTLP_AUTH_TOKEN=...` — requires `Authorization: Bearer <token>` on `/v1/logs`, `/v1/traces`, and gRPC `Export` RPCs (`/health` remains open for Docker healthchecks).
- **MCP Server (`:4319`):** Set `MCP_AUTH_TOKEN=...` — requires `Authorization: Bearer <token>` on `/mcp/sse` and `/mcp/messages`.
- **Control Plane UI, `/api/*`, & `/horizon` (`:8000`):**
  - **Bearer Token + HttpOnly Session Cookie:** Set `CONTROL_PLANE_AUTH_TOKEN=...`. The Vue 3 UI presents an authentication gate calling `POST /api/auth/login` (which issues an `HttpOnly` cookie usable by both `/api/*` and `/horizon`), while API clients can send `Authorization: Bearer <token>`.
  - **Reverse-Proxy SSO (OAuth2 Proxy / Cloudflare Access / Pomerium):** Set `CONTROL_PLANE_SSO_HEADER=X-Forwarded-Email` (or `Cf-Access-Authenticated-User-Email`), optionally restrict with `CONTROL_PLANE_SSO_ALLOWED_EMAILS=alice@corp.com,bob@corp.com`, and configure `TRUSTED_PROXIES` (e.g., `10.0.0.0/8` or `*`).
  - **Webhooks (`/api/webhooks/*`):** Protect separately with `TRIAGE_GIT_WEBHOOK_SECRET`, `TRIAGE_GITHUB_WEBHOOK_SECRET` (HMAC-SHA256), and `TRIAGE_GITLAB_WEBHOOK_SECRET`.

### 2. Production Web Runtime (FrankenPHP)

`control-plane` runs on **FrankenPHP** ([`control-plane/Dockerfile`](control-plane/Dockerfile) + [`control-plane/docker/Caddyfile`](control-plane/docker/Caddyfile)) instead of PHP's single-threaded built-in dev server, providing concurrent request handling and built-in `zstd` / `brotli` / `gzip` compression.

### 3. TimescaleDB Compression & Retention Policies

`infra/schema.sql` enables automatic columnar compression for chunks older than **24 hours** (segmented by `(service_name, fingerprint)`) and drops raw `telemetry_events` chunks older than **14 days**. To apply both policies idempotently to an existing Postgres volume:

```bash
docker exec -i incident-mcp-postgres psql -U postgres -d incident_mcp < infra/policies.sql
```

---

## Native Development, Testing & CI

### Running Without Full Docker (Postgres & Redis in Docker only)

```bash
docker compose up -d postgres redis

# Terminal 1: Rust OTLP + MCP server
cd ingest-mcp && cp .env.example .env && cargo run

# Terminal 2–5: Laravel API + Vite HMR + Horizon + Redis Stream Consumer
cd control-plane && cp .env.example .env && php artisan key:generate
npm ci && npm run dev
php artisan serve --port=8000
php artisan horizon
php artisan triage:consume
```

### Verification Commands

```bash
# Rust checks & tests
cd ingest-mcp && cargo fmt --all -- --check && cargo clippy --all-targets -- -D warnings && cargo test --all-targets

# PHP lint, code style (Pint), & PHPUnit tests
cd control-plane && ./vendor/bin/pint --test && php artisan test

# Frontend TypeScript check, Vitest unit/component tests, & Vite build
cd control-plane && npm run typecheck && npm run test && npm run build

# Simulator syntax & dry-run check
bash -n simulator/run.sh && ./simulator/run.sh --dry-run && php -l simulator/seed_postmortems.php

# Docker Compose validation
docker compose config -q
```

Every push to any branch runs [`.github/workflows/ci.yml`](.github/workflows/ci.yml), covering `rust-ingest-mcp` (`cargo fmt`, `clippy`, `test`, `cargo audit`), `php-control-plane` (`php -l`, `pint`, `phpunit`, `composer audit`), `frontend-control-plane` (`typecheck`, `vitest`, `vite build`, `npm audit`), and `security-and-infra` (`gitleaks`, `docker compose config -q`, local LLM overlay checks, and script syntax checks). An optional `e2e-simulator` job (`docker compose up -d --build` + `infra/policies.sql` + `./simulator/run.sh`) runs on manual `workflow_dispatch` or when `[run-e2e]` is included in a commit message.

---

## License

Licensed under the [MIT License](LICENSE) — Copyright (c) 2026 Ruslan Bazavluk.
