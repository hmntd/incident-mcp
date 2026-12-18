use axum::{
    Json, Router,
    body::Bytes,
    extract::State,
    http::{
        HeaderMap, StatusCode,
        header::{CONTENT_TYPE, WWW_AUTHENTICATE},
    },
    response::{IntoResponse, Response},
    routing::{get, post},
};
use serde::de::DeserializeOwned;
use serde_json::{Value, json};

use crate::auth;
use crate::otlp::{self, TelemetryEvent};
use crate::otlp_proto;
use crate::stream::{EnqueueError, IngestSender};

#[derive(Clone)]
pub struct AppState {
    sender: IngestSender,
    auth_token: Option<String>,
}

impl AppState {
    pub fn new(sender: IngestSender, auth_token: Option<String>) -> Self {
        Self { sender, auth_token }
    }
}

pub fn build_router(sender: IngestSender) -> Router {
    build_router_with_auth(sender, None)
}

pub fn build_router_with_auth(sender: IngestSender, auth_token: Option<String>) -> Router {
    Router::new()
        .route("/health", get(health))
        .route("/v1/logs", post(ingest_logs))
        .route("/v1/traces", post(ingest_traces))
        .with_state(AppState::new(sender, auth_token))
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
    headers: HeaderMap,
    body: Bytes,
) -> impl IntoResponse {
    if !auth::is_authorized_http(&headers, state.auth_token.as_deref()) {
        return unauthorized_json();
    }

    if is_protobuf_content_type(&headers) {
        let payload = match otlp_proto::decode_logs_proto(&body) {
            Ok(req) => req,
            Err(err) => {
                return bad_request_json(format!("invalid OTLP protobuf logs payload: {err}"));
            }
        };
        let (events, filtered) = otlp::parse_logs(payload);
        return enqueue_protobuf_response(
            &state.sender,
            events,
            filtered,
            otlp_proto::encode_logs_response_proto,
        );
    }

    let payload = match parse_json_payload(&body) {
        Ok(req) => req,
        Err(err) => return err,
    };
    let (events, filtered) = otlp::parse_logs(payload);
    enqueue_json_response(&state.sender, events, filtered).into_response()
}

async fn ingest_traces(
    State(state): State<AppState>,
    headers: HeaderMap,
    body: Bytes,
) -> impl IntoResponse {
    if !auth::is_authorized_http(&headers, state.auth_token.as_deref()) {
        return unauthorized_json();
    }

    if is_protobuf_content_type(&headers) {
        let payload = match otlp_proto::decode_traces_proto(&body) {
            Ok(req) => req,
            Err(err) => {
                return bad_request_json(format!("invalid OTLP protobuf trace payload: {err}"));
            }
        };
        let (events, filtered) = otlp::parse_traces(payload);
        return enqueue_protobuf_response(
            &state.sender,
            events,
            filtered,
            otlp_proto::encode_traces_response_proto,
        );
    }

    let payload = match parse_json_payload(&body) {
        Ok(req) => req,
        Err(err) => return err,
    };
    let (events, filtered) = otlp::parse_traces(payload);
    enqueue_json_response(&state.sender, events, filtered).into_response()
}

fn is_protobuf_content_type(headers: &HeaderMap) -> bool {
    headers
        .get(CONTENT_TYPE)
        .and_then(|value| value.to_str().ok())
        .map(|raw| {
            let media_type = raw.split(';').next().unwrap_or("").trim();
            media_type.eq_ignore_ascii_case("application/x-protobuf")
                || media_type.eq_ignore_ascii_case("application/protobuf")
        })
        .unwrap_or(false)
}

fn parse_json_payload<T: DeserializeOwned>(body: &[u8]) -> Result<T, Response> {
    serde_json::from_slice(body)
        .map_err(|err| bad_request_json(format!("invalid OTLP JSON payload: {err}")))
}

fn bad_request_json(message: String) -> Response {
    (StatusCode::BAD_REQUEST, Json(json!({ "error": message }))).into_response()
}

fn unauthorized_json() -> Response {
    (
        StatusCode::UNAUTHORIZED,
        [(WWW_AUTHENTICATE, "Bearer")],
        Json(json!({ "error": "unauthorized" })),
    )
        .into_response()
}

fn enqueue_protobuf_response(
    sender: &IngestSender,
    events: Vec<TelemetryEvent>,
    _filtered: usize,
    encode_ok: fn() -> Vec<u8>,
) -> Response {
    match sender.try_enqueue_batch(events) {
        Ok(_accepted) => (
            StatusCode::OK,
            [(CONTENT_TYPE, "application/x-protobuf")],
            encode_ok(),
        )
            .into_response(),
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
                .into_response()
        }
        Err(EnqueueError::Closed) => {
            tracing::error!("ingestion worker channel closed");
            (
                StatusCode::SERVICE_UNAVAILABLE,
                Json(json!({
                    "error": "ingestion worker unavailable",
                })),
            )
                .into_response()
        }
    }
}

fn enqueue_json_response(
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
