CREATE TABLE telemetry_events (
    time TIMESTAMPTZ NOT NULL,
    trace_id VARCHAR(32) NOT NULL,
    span_id VARCHAR(16) NOT NULL,
    service_name VARCHAR(128) NOT NULL,
    severity VARCHAR(16) NOT NULL, -- ERROR, FATAL, LATENCY_BREACH
    fingerprint VARCHAR(64) NOT NULL, -- xxh3 hash of (service + route + normalized stack)
    message TEXT NOT NULL,
    stack_trace TEXT,
    duration_ms DOUBLE PRECISION,
    attributes JSONB DEFAULT '{}'::jsonb
);

SELECT create_hypertable('telemetry_events', 'time');

CREATE INDEX idx_telemetry_service_fp_time
    ON telemetry_events (service_name, fingerprint, time DESC);

-- Auto-compress telemetry chunks older than 24 hours to shrink storage footprint
ALTER TABLE telemetry_events SET (
    timescaledb.compress,
    timescaledb.compress_segmentby = 'service_name, fingerprint',
    timescaledb.compress_orderby = 'time DESC'
);
SELECT add_compression_policy('telemetry_events', INTERVAL '24 hours', if_not_exists => TRUE);

-- Auto-drop raw telemetry older than 14 days to keep disk usage flat
SELECT add_retention_policy('telemetry_events', INTERVAL '14 days', if_not_exists => TRUE);


CREATE TABLE incident_episodes (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    service_name VARCHAR(128) NOT NULL,
    fingerprint VARCHAR(64) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'open', -- open, triaging, mitigated, resolved
    title VARCHAR(255) NOT NULL,
    occurrence_count INT NOT NULL DEFAULT 1,
    first_seen_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    last_seen_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    suspected_commit VARCHAR(40),
    root_cause_report TEXT,
    mitigation_pr_url TEXT,
    tokens_consumed INT NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Guarantees only one active episode per (service + fingerprint)
CREATE UNIQUE INDEX idx_active_episode_unique
    ON incident_episodes (service_name, fingerprint)
    WHERE status IN ('open', 'triaging');


CREATE TABLE commit_diffs (
    sha VARCHAR(40) PRIMARY KEY,
    repo VARCHAR(255) NOT NULL,
    author VARCHAR(128) NOT NULL,
    message TEXT NOT NULL,
    changed_files TEXT[] NOT NULL,
    diff_summary TEXT NOT NULL,
    committed_at TIMESTAMPTZ NOT NULL,
    embedding vector(768),
    search_vector tsvector GENERATED ALWAYS AS (
        to_tsvector('english', coalesce(message, '') || ' ' || coalesce(diff_summary, ''))
    ) STORED
);

CREATE INDEX idx_commits_embedding ON commit_diffs USING hnsw (embedding vector_cosine_ops);
CREATE INDEX idx_commits_fts ON commit_diffs USING gin (search_vector);
CREATE INDEX idx_commits_time ON commit_diffs (committed_at DESC);


CREATE TABLE postmortems (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    episode_id UUID REFERENCES incident_episodes(id) ON DELETE SET NULL,
    service_name VARCHAR(128) NOT NULL,
    title TEXT NOT NULL,
    symptoms TEXT NOT NULL,
    root_cause TEXT NOT NULL,
    resolution TEXT NOT NULL,
    embedding vector(768),
    search_vector tsvector GENERATED ALWAYS AS (
        to_tsvector('english', coalesce(title, '') || ' ' || coalesce(symptoms, '') || ' ' || coalesce(root_cause, ''))
    ) STORED,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX idx_postmortems_embedding ON postmortems USING hnsw (embedding vector_cosine_ops);
CREATE INDEX idx_postmortems_fts ON postmortems USING gin (search_vector);