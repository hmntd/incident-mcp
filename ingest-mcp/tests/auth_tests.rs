use std::net::SocketAddr;
use std::sync::Arc;

use opentelemetry_proto::tonic::collector::logs::v1::ExportLogsServiceRequest as ProtoLogsRequest;
use opentelemetry_proto::tonic::collector::logs::v1::logs_service_client::LogsServiceClient;
use serde_json::{Value, json};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::watch;
use tonic::Request;
use tonic::metadata::MetadataValue;

use ingest_mcp::grpc;
use ingest_mcp::http;
use ingest_mcp::mcp::rate_limit::{RateLimitDecision, RateLimiter};
use ingest_mcp::mcp::server::McpServer;
use ingest_mcp::mcp::sse;
use ingest_mcp::mcp::store::{
    CommitDiffRecord, EpisodeFilter, IncidentEpisodeRecord, McpStore, PostmortemMatchRecord,
    TraceEventRecord,
};
use ingest_mcp::stream;

struct DummyStore;

impl McpStore for DummyStore {
    async fn list_incident_episodes(
        &self,
        _filter: EpisodeFilter,
    ) -> Result<Vec<IncidentEpisodeRecord>, String> {
        Ok(vec![])
    }

    async fn inspect_trace_waterfall(
        &self,
        _trace_id: &str,
    ) -> Result<Vec<TraceEventRecord>, String> {
        Ok(vec![])
    }

    async fn find_suspect_commits(
        &self,
        _service_name: &str,
        _since_minutes: i64,
    ) -> Result<Vec<CommitDiffRecord>, String> {
        Ok(vec![])
    }

    async fn search_similar_incidents(
        &self,
        _query_text: &str,
        _limit: i64,
    ) -> Result<Vec<PostmortemMatchRecord>, String> {
        Ok(vec![])
    }
}

struct AllowAllLimiter;

impl RateLimiter for AllowAllLimiter {
    async fn check(&self, _client_id: &str) -> Result<RateLimitDecision, String> {
        Ok(RateLimitDecision {
            allowed: true,
            remaining: 59,
            retry_after_ms: 0,
        })
    }
}

async fn send_http(
    addr: SocketAddr,
    method: &str,
    path: &str,
    auth_header: Option<&str>,
    body: Option<&str>,
) -> (u16, Value) {
    let mut stream = TcpStream::connect(addr).await.unwrap();
    let payload = body.unwrap_or("");
    let auth_line = auth_header
        .map(|v| format!("Authorization: {v}\r\n"))
        .unwrap_or_default();

    let req = if body.is_some() {
        format!(
            "{method} {path} HTTP/1.1\r\nHost: {addr}\r\n{auth_line}Content-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{payload}",
            payload.len()
        )
    } else {
        format!("{method} {path} HTTP/1.1\r\nHost: {addr}\r\n{auth_line}Connection: close\r\n\r\n")
    };

    stream.write_all(req.as_bytes()).await.unwrap();
    stream.flush().await.unwrap();

    let mut raw = Vec::new();
    stream.read_to_end(&mut raw).await.unwrap();

    let sep = raw.windows(4).position(|w| w == b"\r\n\r\n").unwrap();
    let head = std::str::from_utf8(&raw[..sep]).unwrap();
    let status: u16 = head
        .lines()
        .next()
        .unwrap()
        .split_whitespace()
        .nth(1)
        .unwrap()
        .parse()
        .unwrap();

    let json: Value = serde_json::from_slice(&raw[sep + 4..]).unwrap_or_else(|_| json!({}));
    (status, json)
}

#[tokio::test]
async fn http_otlp_enforces_bearer_token_and_keeps_health_public() {
    let (sender, _rx) = stream::channel(16);
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();

    tokio::spawn(async move {
        axum::serve(
            listener,
            http::build_router_with_auth(sender, Some("test-otlp-token".to_string())),
        )
        .await
        .unwrap();
    });

    // /health stays accessible without auth for container healthchecks
    let (status, body) = send_http(addr, "GET", "/health", None, None).await;
    assert_eq!(status, 200);
    assert_eq!(body["status"], "ok");

    let logs_payload = r#"{"resourceLogs":[]}"#;

    let (status, _) = send_http(addr, "POST", "/v1/logs", None, Some(logs_payload)).await;
    assert_eq!(status, 401);

    let (status, _) = send_http(
        addr,
        "POST",
        "/v1/logs",
        Some("Bearer wrong-token"),
        Some(logs_payload),
    )
    .await;
    assert_eq!(status, 401);

    let (status, body) = send_http(
        addr,
        "POST",
        "/v1/logs",
        Some("Bearer test-otlp-token"),
        Some(logs_payload),
    )
    .await;
    assert_eq!(status, 200);
    assert_eq!(body["accepted"], 0);
}

#[tokio::test]
async fn grpc_otlp_enforces_bearer_token() {
    let (sender, _rx) = stream::channel(16);
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    let (shutdown_tx, shutdown_rx) = watch::channel(false);

    let server_handle = tokio::spawn(async move {
        grpc::serve_grpc_with_auth(
            listener,
            sender,
            Some("test-otlp-token".to_string()),
            shutdown_rx,
        )
        .await
        .unwrap();
    });

    let mut client = LogsServiceClient::connect(format!("http://{addr}"))
        .await
        .unwrap();

    // Missing metadata -> Unauthenticated
    let err = client
        .export(Request::new(ProtoLogsRequest::default()))
        .await
        .unwrap_err();
    assert_eq!(err.code(), tonic::Code::Unauthenticated);

    // Valid Bearer metadata -> OK
    let mut authed_req = Request::new(ProtoLogsRequest::default());
    let header_val: MetadataValue<_> = "Bearer test-otlp-token".parse().unwrap();
    authed_req
        .metadata_mut()
        .insert("authorization", header_val);
    client.export(authed_req).await.unwrap();

    let _ = shutdown_tx.send(true);
    server_handle.await.unwrap();
}

#[tokio::test]
async fn mcp_sse_and_messages_enforce_bearer_token_and_keep_health_public() {
    let server = Arc::new(McpServer::new(DummyStore, AllowAllLimiter));
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();

    tokio::spawn(async move {
        axum::serve(
            listener,
            sse::build_router_with_auth(server, Some("test-mcp-token".to_string())),
        )
        .await
        .unwrap();
    });

    let (status, body) = send_http(addr, "GET", "/health", None, None).await;
    assert_eq!(status, 200);
    assert_eq!(body["status"], "ok");

    let rpc = r#"{"jsonrpc":"2.0","id":1,"method":"tools/list"}"#;
    let (status, _) = send_http(addr, "POST", "/mcp/messages", None, Some(rpc)).await;
    assert_eq!(status, 401);

    let (status, body) = send_http(
        addr,
        "POST",
        "/mcp/messages",
        Some("Bearer test-mcp-token"),
        Some(rpc),
    )
    .await;
    assert_eq!(status, 200);
    assert!(body["result"]["tools"].is_array());
}
