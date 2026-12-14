use std::future::Future;

use serde_json::json;
use sqlx::PgPool;
use tokio::sync::mpsc::{self, error::TrySendError};

use crate::otlp::TelemetryEvent;

pub const DEFAULT_CHANNEL_CAPACITY: usize = 4096;
pub const DEDUP_TTL_SECONDS: i64 = 60;
pub const ANOMALY_STREAM_KEY: &str = "incident:anomalies";
pub const ANOMALY_STREAM_MAXLEN: usize = 10_000;

pub fn should_publish_anomaly(count: i64) -> bool {
    matches!(count, 1 | 50 | 500)
}

#[derive(Debug, PartialEq, Eq)]
pub enum EnqueueError {
    Full { accepted: usize, dropped: usize },
    Closed,
}

#[derive(Clone)]
pub struct IngestSender {
    tx: mpsc::Sender<TelemetryEvent>,
    capacity: usize,
}

pub fn channel(capacity: usize) -> (IngestSender, mpsc::Receiver<TelemetryEvent>) {
    let (tx, rx) = mpsc::channel(capacity);
    (IngestSender { tx, capacity }, rx)
}

impl IngestSender {
    pub fn capacity(&self) -> usize {
        self.capacity
    }

    pub fn depth(&self) -> usize {
        self.capacity.saturating_sub(self.tx.capacity())
    }

    pub fn try_enqueue_batch(&self, events: Vec<TelemetryEvent>) -> Result<usize, EnqueueError> {
        let total = events.len();
        let mut accepted = 0usize;

        for event in events {
            match self.tx.try_send(event) {
                Ok(()) => accepted += 1,
                Err(TrySendError::Full(_)) => {
                    return Err(EnqueueError::Full {
                        accepted,
                        dropped: total.saturating_sub(accepted),
                    });
                }
                Err(TrySendError::Closed(_)) => {
                    return Err(EnqueueError::Closed);
                }
            }
        }

        Ok(accepted)
    }
}

pub trait TelemetryRepository: Send + Sync {
    fn insert(&self, event: &TelemetryEvent) -> impl Future<Output = Result<(), String>> + Send;
}

pub trait AnomalyPublisher: Send {
    fn record_and_publish(
        &mut self,
        event: &TelemetryEvent,
    ) -> impl Future<Output = Result<Option<String>, String>> + Send;
}

pub struct PgTelemetryRepository {
    pool: PgPool,
}

impl PgTelemetryRepository {
    pub fn new(pool: PgPool) -> Self {
        Self { pool }
    }
}

impl TelemetryRepository for PgTelemetryRepository {
    async fn insert(&self, event: &TelemetryEvent) -> Result<(), String> {
        sqlx::query(
            r#"
            INSERT INTO telemetry_events (
                time,
                trace_id,
                span_id,
                service_name,
                severity,
                fingerprint,
                message,
                stack_trace,
                duration_ms,
                attributes
            ) VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10)
            "#,
        )
        .bind(event.time)
        .bind(&event.trace_id)
        .bind(&event.span_id)
        .bind(&event.service_name)
        .bind(event.severity.as_str())
        .bind(&event.fingerprint)
        .bind(&event.message)
        .bind(&event.stack_trace)
        .bind(event.duration_ms)
        .bind(sqlx::types::Json(&event.attributes))
        .execute(&self.pool)
        .await
        .map_err(|err| err.to_string())?;

        Ok(())
    }
}

pub struct RedisAnomalyPublisher {
    client: redis::Client,
    conn: Option<redis::aio::MultiplexedConnection>,
}

impl RedisAnomalyPublisher {
    pub fn new(client: redis::Client) -> Self {
        Self { client, conn: None }
    }

    async fn ensure_connection(
        &mut self,
    ) -> Result<&mut redis::aio::MultiplexedConnection, redis::RedisError> {
        if self.conn.is_none() {
            let conn = self.client.get_multiplexed_async_connection().await?;
            self.conn = Some(conn);
        }
        Ok(self.conn.as_mut().expect("connection just initialized"))
    }
}

impl AnomalyPublisher for RedisAnomalyPublisher {
    async fn record_and_publish(&mut self, event: &TelemetryEvent) -> Result<Option<String>, String> {
        let conn = self
            .ensure_connection()
            .await
            .map_err(|err| err.to_string())?;

        let dedup_key = format!("dedup:{}:{}", event.service_name, event.fingerprint);

        let result: Result<Option<String>, redis::RedisError> = async {
            let count: i64 = redis::cmd("INCR")
                .arg(&dedup_key)
                .query_async(conn)
                .await?;

            if count == 1 {
                let _: () = redis::cmd("EXPIRE")
                    .arg(&dedup_key)
                    .arg(DEDUP_TTL_SECONDS)
                    .query_async(conn)
                    .await?;
            }

            if should_publish_anomaly(count) {
                let payload = json!({
                    "time": event.time.to_rfc3339(),
                    "trace_id": event.trace_id,
                    "span_id": event.span_id,
                    "service_name": event.service_name,
                    "severity": event.severity,
                    "fingerprint": event.fingerprint,
                    "message": event.message,
                    "stack_trace": event.stack_trace,
                    "duration_ms": event.duration_ms,
                    "attributes": event.attributes,
                    "occurrence_count": count,
                })
                .to_string();

                let stream_id: String = redis::cmd("XADD")
                    .arg(ANOMALY_STREAM_KEY)
                    .arg("MAXLEN")
                    .arg("~")
                    .arg(ANOMALY_STREAM_MAXLEN)
                    .arg("*")
                    .arg("event_type")
                    .arg("episode.triggered")
                    .arg("service_name")
                    .arg(&event.service_name)
                    .arg("fingerprint")
                    .arg(&event.fingerprint)
                    .arg("severity")
                    .arg(event.severity.as_str())
                    .arg("payload")
                    .arg(&payload)
                    .query_async(conn)
                    .await?;

                tracing::info!(
                    stream_id = %stream_id,
                    service_name = %event.service_name,
                    fingerprint = %event.fingerprint,
                    severity = %event.severity.as_str(),
                    occurrence_count = count,
                    "published anomaly episode trigger to redis stream"
                );

                return Ok(Some(stream_id));
            }

            Ok(None)
        }
        .await;

        if let Err(err) = result {
            self.conn = None;
            return Err(err.to_string());
        }

        result.map_err(|err| err.to_string())
    }
}

pub struct IngestionWorker<R, P> {
    repository: R,
    publisher: P,
}

impl<R, P> IngestionWorker<R, P>
where
    R: TelemetryRepository,
    P: AnomalyPublisher,
{
    pub fn new(repository: R, publisher: P) -> Self {
        Self {
            repository,
            publisher,
        }
    }

    pub async fn run(mut self, mut rx: mpsc::Receiver<TelemetryEvent>) {
        while let Some(event) = rx.recv().await {
            if let Err(err) = self.repository.insert(&event).await {
                tracing::error!(
                    error = %err,
                    service_name = %event.service_name,
                    fingerprint = %event.fingerprint,
                    "failed to insert telemetry event into postgres"
                );
            }

            if let Err(err) = self.publisher.record_and_publish(&event).await {
                tracing::error!(
                    error = %err,
                    service_name = %event.service_name,
                    fingerprint = %event.fingerprint,
                    "redis deduplication/stream publish failed"
                );
            }
        }

        tracing::info!("ingestion worker shutting down cleanly");
    }
}
