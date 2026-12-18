use std::collections::HashMap;
use std::convert::Infallible;
use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{SystemTime, UNIX_EPOCH};

use axum::{
    Json, Router,
    extract::{Query, State},
    http::{HeaderMap, HeaderValue, StatusCode, header::WWW_AUTHENTICATE},
    response::{
        IntoResponse,
        sse::{Event, KeepAlive, Sse},
    },
    routing::{get, post},
};
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::{RwLock, mpsc};
use tokio_stream::wrappers::ReceiverStream;
use xxhash_rust::xxh3::xxh3_128;

use crate::auth;
use crate::mcp::protocol::{JsonRpcRequest, JsonRpcResponse, PARSE_ERROR};
use crate::mcp::rate_limit::RateLimiter;
use crate::mcp::server::{HandleOutcome, McpServer};
use crate::mcp::store::McpStore;

static SESSION_SEQ: AtomicU64 = AtomicU64::new(1);

pub struct SessionRegistry {
    sessions: RwLock<HashMap<String, mpsc::Sender<Result<Event, Infallible>>>>,
}

impl SessionRegistry {
    pub fn new() -> Self {
        Self {
            sessions: RwLock::new(HashMap::new()),
        }
    }

    pub async fn create_session(&self) -> (String, mpsc::Receiver<Result<Event, Infallible>>) {
        let seq = SESSION_SEQ.fetch_add(1, Ordering::Relaxed);
        let nanos = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map(|d| d.as_nanos())
            .unwrap_or(0);
        let pid = std::process::id();
        let raw = format!("{pid}:{seq}:{nanos}");
        let session_id = format!("{:032x}", xxh3_128(raw.as_bytes()));

        let (tx, rx) = mpsc::channel(64);
        self.sessions.write().await.insert(session_id.clone(), tx);
        (session_id, rx)
    }

    pub async fn has_session(&self, session_id: &str) -> bool {
        self.sessions.read().await.contains_key(session_id)
    }

    pub async fn send_message(&self, session_id: &str, json_payload: String) -> bool {
        let sender = { self.sessions.read().await.get(session_id).cloned() };
        let Some(tx) = sender else {
            return false;
        };

        let event = Event::default().event("message").data(json_payload);
        if tx.send(Ok(event)).await.is_err() {
            self.remove_session(session_id).await;
            return false;
        }
        true
    }

    pub async fn remove_session(&self, session_id: &str) {
        self.sessions.write().await.remove(session_id);
    }

    pub async fn active_count(&self) -> usize {
        self.sessions.read().await.len()
    }
}

impl Default for SessionRegistry {
    fn default() -> Self {
        Self::new()
    }
}

pub struct SseState<S, L> {
    server: Arc<McpServer<S, L>>,
    sessions: Arc<SessionRegistry>,
    auth_token: Option<String>,
}

impl<S, L> Clone for SseState<S, L> {
    fn clone(&self) -> Self {
        Self {
            server: Arc::clone(&self.server),
            sessions: Arc::clone(&self.sessions),
            auth_token: self.auth_token.clone(),
        }
    }
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct MessageQuery {
    pub session_id: Option<String>,
}

pub fn build_router<S, L>(server: Arc<McpServer<S, L>>) -> Router
where
    S: McpStore + 'static,
    L: RateLimiter + 'static,
{
    build_router_with_auth(server, None)
}

pub fn build_router_with_auth<S, L>(
    server: Arc<McpServer<S, L>>,
    auth_token: Option<String>,
) -> Router
where
    S: McpStore + 'static,
    L: RateLimiter + 'static,
{
    let state = SseState {
        server,
        sessions: Arc::new(SessionRegistry::new()),
        auth_token,
    };

    Router::new()
        .route("/health", get(health::<S, L>))
        .route("/mcp/sse", get(sse_stream::<S, L>))
        .route("/mcp/messages", post(post_message::<S, L>))
        .with_state(state)
}

async fn health<S, L>(State(state): State<SseState<S, L>>) -> (StatusCode, Json<Value>)
where
    S: McpStore + 'static,
    L: RateLimiter + 'static,
{
    let active_sessions = state.sessions.active_count().await;
    (
        StatusCode::OK,
        Json(json!({
            "status": "ok",
            "service": "incident-mcp",
            "active_sessions": active_sessions,
        })),
    )
}

async fn sse_stream<S, L>(
    State(state): State<SseState<S, L>>,
    headers: HeaderMap,
) -> impl IntoResponse
where
    S: McpStore + 'static,
    L: RateLimiter + 'static,
{
    if !auth::is_authorized_http(&headers, state.auth_token.as_deref()) {
        return unauthorized_sse_response().into_response();
    }

    let (session_id, rx) = state.sessions.create_session().await;
    let endpoint_uri = format!("/mcp/messages?sessionId={session_id}");

    if let Some(tx) = state
        .sessions
        .sessions
        .read()
        .await
        .get(&session_id)
        .cloned()
    {
        let _ = tx
            .send(Ok(Event::default().event("endpoint").data(endpoint_uri)))
            .await;
    }

    Sse::new(ReceiverStream::new(rx))
        .keep_alive(KeepAlive::default())
        .into_response()
}

async fn post_message<S, L>(
    State(state): State<SseState<S, L>>,
    Query(query): Query<MessageQuery>,
    headers: HeaderMap,
    body: String,
) -> impl IntoResponse
where
    S: McpStore + 'static,
    L: RateLimiter + 'static,
{
    if !auth::is_authorized_http(&headers, state.auth_token.as_deref()) {
        return unauthorized_sse_response().into_response();
    }
    let session_id = query
        .session_id
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty());

    if let Some(sid) = session_id
        && !state.sessions.has_session(sid).await
    {
        return (
            StatusCode::NOT_FOUND,
            Json(JsonRpcResponse::err(
                Value::Null,
                -32004,
                format!("Unknown or expired SSE session: {sid}"),
                None,
            )),
        )
            .into_response();
    }

    let req: JsonRpcRequest = match serde_json::from_str(&body) {
        Ok(parsed) => parsed,
        Err(err) => {
            return (
                StatusCode::BAD_REQUEST,
                Json(JsonRpcResponse::err(
                    Value::Null,
                    PARSE_ERROR,
                    format!("Invalid JSON-RPC payload: {err}"),
                    None,
                )),
            )
                .into_response();
        }
    };

    let client_id = resolve_client_id(&headers, session_id);

    match state.server.handle_request(&client_id, req).await {
        HandleOutcome::Notification => StatusCode::ACCEPTED.into_response(),
        HandleOutcome::RateLimited(resp, retry_after_ms) => {
            let retry_after_secs = retry_after_ms.div_ceil(1000).max(1);
            let mut out = (StatusCode::TOO_MANY_REQUESTS, Json(resp)).into_response();
            if let Ok(val) = HeaderValue::from_str(&retry_after_secs.to_string()) {
                out.headers_mut().insert("Retry-After", val);
            }
            out
        }
        HandleOutcome::Response(resp) => {
            if let Some(sid) = session_id {
                if let Ok(serialized) = serde_json::to_string(&resp) {
                    let _ = state.sessions.send_message(sid, serialized).await;
                }
                (StatusCode::ACCEPTED, Json(resp)).into_response()
            } else {
                (StatusCode::OK, Json(resp)).into_response()
            }
        }
    }
}

fn resolve_client_id(headers: &HeaderMap, session_id: Option<&str>) -> String {
    if let Some(header_val) = headers
        .get("x-mcp-client-id")
        .and_then(|v| v.to_str().ok())
        .map(str::trim)
        .filter(|v| !v.is_empty())
    {
        return header_val.to_string();
    }

    if let Some(sid) = session_id {
        return sid.to_string();
    }

    "anonymous".to_string()
}

fn unauthorized_sse_response() -> impl IntoResponse {
    (
        StatusCode::UNAUTHORIZED,
        [(WWW_AUTHENTICATE, "Bearer")],
        Json(json!({ "error": "unauthorized" })),
    )
}
