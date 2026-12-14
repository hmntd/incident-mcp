use axum::{
    Json, Router,
    extract::State,
    http::StatusCode,
    response::IntoResponse,
    routing::{get, post},
};
use serde_json::{Value, json};

use crate::otlp::{self, ExportLogsServiceRequest, ExportTraceServiceRequest, TelemetryEvent};
use crate::stream::{EnqueueError, IngestSender};

#[derive(Clone)]
pub struct AppState {
    sender: IngestSender,
}

impl AppState {
    pub fn new(sender: IngestSender) -> Self {
        Self { sender }
    }
}

pub fn build_router(sender: IngestSender) -> Router {
    Router::new()
        .route("/health", get(health))
        .route("/v1/logs", post(ingest_logs))
        .route("/v1/traces", post(ingest_traces))
        .with_state(AppState::new(sender))
}

async fn health(State(state): State<AppState>) -> (StatusCode, Json<Value>) {
    (
        StatusCode::OK,
        Json(json!({
            "status": "ok",
            "queue_depth": state.sender.depth(),
            "queue_capacity": state.sender.capacity(),
        })),
    )
}

async fn ingest_logs(
    State(state): State<AppState>,
    Json(payload): Json<ExportLogsServiceRequest>,
) -> impl IntoResponse {
    let (events, filtered) = otlp::parse_logs(payload);
    enqueue_response(&state.sender, events, filtered)
}

async fn ingest_traces(
    State(state): State<AppState>,
    Json(payload): Json<ExportTraceServiceRequest>,
) -> impl IntoResponse {
    let (events, filtered) = otlp::parse_traces(payload);
    enqueue_response(&state.sender, events, filtered)
}

fn enqueue_response(
    sender: &IngestSender,
    events: Vec<TelemetryEvent>,
    filtered: usize,
) -> (StatusCode, Json<Value>) {
    match sender.try_enqueue_batch(events) {
        Ok(accepted) => (
            StatusCode::OK,
            Json(json!({
                "partialSuccess": {},
                "accepted": accepted,
                "filtered": filtered,
            })),
        ),
        Err(EnqueueError::Full { accepted, dropped }) => {
            tracing::warn!(
                accepted,
                dropped,
                "bounded ingestion channel full; returning 429"
            );
            (
                StatusCode::TOO_MANY_REQUESTS,
                Json(json!({
                    "error": "ingestion queue full",
                    "accepted": accepted,
                    "dropped": dropped,
                })),
            )
        }
        Err(EnqueueError::Closed) => {
            tracing::error!("ingestion worker channel closed");
            (
                StatusCode::SERVICE_UNAVAILABLE,
                Json(json!({
                    "error": "ingestion worker unavailable",
                })),
            )
        }
    }
}
