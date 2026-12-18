export const OTLP_ENV_SNIPPET = `# Standard OTLP gRPC (:4317) or HTTP Protobuf/JSON (:4318)
OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4317
OTEL_EXPORTER_OTLP_PROTOCOL=grpc        # or: http/protobuf | http/json (on :4318)
OTEL_SERVICE_NAME=my-service`;

export const GIT_WEBHOOK_SNIPPET = `# Native GitHub/GitLab push webhooks:
#   GitHub: POST /api/webhooks/github (X-Hub-Signature-256)
#   GitLab: POST /api/webhooks/gitlab (X-Gitlab-Token)
# Or custom CI diff payload:
curl -X POST http://localhost:8000/api/webhooks/git \\
  -H "Content-Type: application/json" \\
  -d '{
    "sha": "a1b2c3d4e5f678901234567890abcdef12345678",
    "repo": "acme/my-service",
    "author": "ci-bot",
    "message": "Update DB connection pool settings",
    "changed_files": ["src/db/pool.ts"],
    "diff_summary": "--- a/src/db/pool.ts\\n+++ b/src/db/pool.ts\\n-  max: 20\\n+  max: 2"
  }'`;

export const NOTIFY_ENV_SNIPPET = `# Root .env (configure any combination — alerts dispatch via Horizon):
NOTIFY_SLACK_WEBHOOK_URL=https://hooks.slack.com/services/...
NOTIFY_DISCORD_WEBHOOK_URL=https://discord.com/api/webhooks/...
NOTIFY_TEAMS_WEBHOOK_URL=https://...webhook.office.com/...
NOTIFY_PAGERDUTY_ROUTING_KEY=...`;

export const SIMULATOR_CMD = './simulator/run.sh';
