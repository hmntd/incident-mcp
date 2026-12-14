use std::future::Future;

use serde::Serialize;
use serde_json::Value;
use sqlx::types::Uuid;
use sqlx::types::chrono::{DateTime, Utc};
use sqlx::{PgPool, Row};

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct EpisodeFilter {
    pub status: Option<String>,
    pub service_name: Option<String>,
    pub limit: i64,
}

#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct IncidentEpisodeRecord {
    pub id: String,
    pub service_name: String,
    pub fingerprint: String,
    pub status: String,
    pub title: String,
    pub occurrence_count: i32,
    pub first_seen_at: String,
    pub last_seen_at: String,
    pub suspected_commit: Option<String>,
    pub root_cause_report: Option<String>,
    pub mitigation_pr_url: Option<String>,
    pub tokens_consumed: i32,
}

#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct TraceEventRecord {
    pub time: String,
    pub trace_id: String,
    pub span_id: String,
    pub service_name: String,
    pub severity: String,
    pub fingerprint: String,
    pub message: String,
    pub stack_trace: Option<String>,
    pub duration_ms: Option<f64>,
    pub attributes: Value,
}

#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct CommitDiffRecord {
    pub sha: String,
    pub repo: String,
    pub author: String,
    pub message: String,
    pub changed_files: Vec<String>,
    pub diff_summary: String,
    pub committed_at: String,
}

#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct PostmortemMatchRecord {
    pub id: String,
    pub episode_id: Option<String>,
    pub service_name: String,
    pub title: String,
    pub symptoms: String,
    pub root_cause: String,
    pub resolution: String,
    pub created_at: String,
    pub rank: f64,
}

pub trait McpStore: Send + Sync {
    fn list_incident_episodes(
        &self,
        filter: EpisodeFilter,
    ) -> impl Future<Output = Result<Vec<IncidentEpisodeRecord>, String>> + Send;

    fn inspect_trace_waterfall(
        &self,
        trace_id: &str,
    ) -> impl Future<Output = Result<Vec<TraceEventRecord>, String>> + Send;

    fn find_suspect_commits(
        &self,
        service_name: &str,
        since_minutes: i64,
    ) -> impl Future<Output = Result<Vec<CommitDiffRecord>, String>> + Send;

    fn search_similar_incidents(
        &self,
        query_text: &str,
        limit: i64,
    ) -> impl Future<Output = Result<Vec<PostmortemMatchRecord>, String>> + Send;
}

#[derive(Clone)]
pub struct PgMcpStore {
    pool: PgPool,
}

impl PgMcpStore {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl McpStore for PgMcpStore {
    async fn list_incident_episodes(
        &self,
        filter: EpisodeFilter,
    ) -> Result<Vec<IncidentEpisodeRecord>, String> {
        let rows = sqlx::query(
            r#"
            SELECT id, service_name, fingerprint, status, title, occurrence_count,
                   first_seen_at, last_seen_at, suspected_commit, root_cause_report,
                   mitigation_pr_url, tokens_consumed
            FROM incident_episodes
            WHERE ($1::text IS NULL OR status = $1)
              AND ($2::text IS NULL OR service_name = $2)
            ORDER BY last_seen_at DESC
            LIMIT $3
            "#,
        )
        .bind(filter.status)
        .bind(filter.service_name)
        .bind(filter.limit)
        .fetch_all(&self.pool)
        .await
        .map_err(|err| err.to_string())?;

        rows.into_iter()
            .map(|row| {
                let id: Uuid = row.try_get("id").map_err(|e| e.to_string())?;
                let first_seen_at: DateTime<Utc> =
                    row.try_get("first_seen_at").map_err(|e| e.to_string())?;
                let last_seen_at: DateTime<Utc> =
                    row.try_get("last_seen_at").map_err(|e| e.to_string())?;

                Ok(IncidentEpisodeRecord {
                    id: id.to_string(),
                    service_name: row.try_get("service_name").map_err(|e| e.to_string())?,
                    fingerprint: row.try_get("fingerprint").map_err(|e| e.to_string())?,
                    status: row.try_get("status").map_err(|e| e.to_string())?,
                    title: row.try_get("title").map_err(|e| e.to_string())?,
                    occurrence_count: row.try_get("occurrence_count").map_err(|e| e.to_string())?,
                    first_seen_at: first_seen_at.to_rfc3339(),
                    last_seen_at: last_seen_at.to_rfc3339(),
                    suspected_commit: row.try_get("suspected_commit").map_err(|e| e.to_string())?,
                    root_cause_report: row
                        .try_get("root_cause_report")
                        .map_err(|e| e.to_string())?,
                    mitigation_pr_url: row
                        .try_get("mitigation_pr_url")
                        .map_err(|e| e.to_string())?,
                    tokens_consumed: row.try_get("tokens_consumed").map_err(|e| e.to_string())?,
                })
            })
            .collect()
    }

    async fn inspect_trace_waterfall(
        &self,
        trace_id: &str,
    ) -> Result<Vec<TraceEventRecord>, String> {
        let rows = sqlx::query(
            r#"
            SELECT time, trace_id, span_id, service_name, severity, fingerprint,
                   message, stack_trace, duration_ms, attributes
            FROM telemetry_events
            WHERE trace_id = $1
            ORDER BY time ASC
            LIMIT 500
            "#,
        )
        .bind(trace_id)
        .fetch_all(&self.pool)
        .await
        .map_err(|err| err.to_string())?;

        rows.into_iter()
            .map(|row| {
                let time: DateTime<Utc> = row.try_get("time").map_err(|e| e.to_string())?;
                let attributes: sqlx::types::Json<Value> =
                    row.try_get("attributes").map_err(|e| e.to_string())?;

                Ok(TraceEventRecord {
                    time: time.to_rfc3339(),
                    trace_id: row.try_get("trace_id").map_err(|e| e.to_string())?,
                    span_id: row.try_get("span_id").map_err(|e| e.to_string())?,
                    service_name: row.try_get("service_name").map_err(|e| e.to_string())?,
                    severity: row.try_get("severity").map_err(|e| e.to_string())?,
                    fingerprint: row.try_get("fingerprint").map_err(|e| e.to_string())?,
                    message: row.try_get("message").map_err(|e| e.to_string())?,
                    stack_trace: row.try_get("stack_trace").map_err(|e| e.to_string())?,
                    duration_ms: row.try_get("duration_ms").map_err(|e| e.to_string())?,
                    attributes: attributes.0,
                })
            })
            .collect()
    }

    async fn find_suspect_commits(
        &self,
        service_name: &str,
        since_minutes: i64,
    ) -> Result<Vec<CommitDiffRecord>, String> {
        let rows = sqlx::query(
            r#"
            SELECT sha, repo, author, message, changed_files, diff_summary, committed_at
            FROM commit_diffs
            WHERE committed_at >= NOW() - ($2::bigint * INTERVAL '1 minute')
              AND (
                  repo ILIKE '%' || $1 || '%'
                  OR message ILIKE '%' || $1 || '%'
                  OR diff_summary ILIKE '%' || $1 || '%'
                  OR array_to_string(changed_files, ' ') ILIKE '%' || $1 || '%'
              )
            ORDER BY committed_at DESC
            LIMIT 25
            "#,
        )
        .bind(service_name)
        .bind(since_minutes)
        .fetch_all(&self.pool)
        .await
        .map_err(|err| err.to_string())?;

        rows.into_iter()
            .map(|row| {
                let committed_at: DateTime<Utc> =
                    row.try_get("committed_at").map_err(|e| e.to_string())?;

                Ok(CommitDiffRecord {
                    sha: row.try_get("sha").map_err(|e| e.to_string())?,
                    repo: row.try_get("repo").map_err(|e| e.to_string())?,
                    author: row.try_get("author").map_err(|e| e.to_string())?,
                    message: row.try_get("message").map_err(|e| e.to_string())?,
                    changed_files: row.try_get("changed_files").map_err(|e| e.to_string())?,
                    diff_summary: row.try_get("diff_summary").map_err(|e| e.to_string())?,
                    committed_at: committed_at.to_rfc3339(),
                })
            })
            .collect()
    }

    async fn search_similar_incidents(
        &self,
        query_text: &str,
        limit: i64,
    ) -> Result<Vec<PostmortemMatchRecord>, String> {
        let rows = sqlx::query(
            r#"
            SELECT id, episode_id, service_name, title, symptoms, root_cause, resolution, created_at,
                   ts_rank(search_vector, plainto_tsquery('english', $1))::double precision AS rank
            FROM postmortems
            WHERE search_vector @@ plainto_tsquery('english', $1)
            ORDER BY rank DESC, created_at DESC
            LIMIT $2
            "#,
        )
        .bind(query_text)
        .bind(limit)
        .fetch_all(&self.pool)
        .await
        .map_err(|err| err.to_string())?;

        rows.into_iter()
            .map(|row| {
                let id: Uuid = row.try_get("id").map_err(|e| e.to_string())?;
                let episode_id: Option<Uuid> =
                    row.try_get("episode_id").map_err(|e| e.to_string())?;
                let created_at: DateTime<Utc> =
                    row.try_get("created_at").map_err(|e| e.to_string())?;

                Ok(PostmortemMatchRecord {
                    id: id.to_string(),
                    episode_id: episode_id.map(|u| u.to_string()),
                    service_name: row.try_get("service_name").map_err(|e| e.to_string())?,
                    title: row.try_get("title").map_err(|e| e.to_string())?,
                    symptoms: row.try_get("symptoms").map_err(|e| e.to_string())?,
                    root_cause: row.try_get("root_cause").map_err(|e| e.to_string())?,
                    resolution: row.try_get("resolution").map_err(|e| e.to_string())?,
                    created_at: created_at.to_rfc3339(),
                    rank: row.try_get("rank").map_err(|e| e.to_string())?,
                })
            })
            .collect()
    }
}
