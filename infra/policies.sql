-- Idempotent TimescaleDB compression and retention policy upgrade for existing deployments.
-- Apply with:
--   docker exec -i incident-mcp-postgres psql -U postgres -d incident_mcp < infra/policies.sql

ALTER TABLE telemetry_events SET (
    timescaledb.compress,
    timescaledb.compress_segmentby = 'service_name, fingerprint',
    timescaledb.compress_orderby = 'time DESC'
);

SELECT add_compression_policy('telemetry_events', INTERVAL '24 hours', if_not_exists => TRUE);
SELECT add_retention_policy('telemetry_events', INTERVAL '14 days', if_not_exists => TRUE);
