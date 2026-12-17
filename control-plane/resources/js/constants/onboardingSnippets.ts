export const OTLP_ENV_SNIPPET = `OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/json
OTEL_SERVICE_NAME=my-service`;

export const GIT_WEBHOOK_SNIPPET = `curl -X POST http://localhost:8000/api/webhooks/git \\
  -H "Content-Type: application/json" \\
  -d '{
    "sha": "a1b2c3d4e5f678901234567890abcdef12345678",
    "repo": "acme/my-service",
    "author": "ci-bot",
    "message": "Update DB connection pool settings",
    "changed_files": ["src/db/pool.ts"],
    "diff_summary": "--- a/src/db/pool.ts\\n+++ b/src/db/pool.ts\\n-  max: 20\\n+  max: 2"
  }'`;

export const SIMULATOR_CMD = './simulator/run.sh';
