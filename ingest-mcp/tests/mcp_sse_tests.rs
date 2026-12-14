use std::net::SocketAddr;
use std::sync::Arc;
use std::sync::atomic::{AtomicU32, Ordering};
use std::time::Duration;

use serde_json::{Value, json};
use tokio::io::{AsyncBufReadExt, AsyncReadExt, AsyncWriteExt, BufReader};
use tokio::net::{TcpListener, TcpStream};
use tokio::time::timeout;

use ingest_mcp::mcp::protocol::PARSE_ERROR;
use ingest_mcp::mcp::rate_limit::{RateLimitDecision, RateLimiter};
use ingest_mcp::mcp::server::McpServer;
use ingest_mcp::mcp::sse;
use ingest_mcp::mcp::store::{
    CommitDiffRecord, EpisodeFilter, IncidentEpisodeRecord, McpStore, PostmortemMatchRecord,
    TraceEventRecord,
};

struct EmptyStore;

impl McpStore for EmptyStore {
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

struct QuotaLimiter {
    remaining: AtomicU32,
}

impl QuotaLimiter {
    fn new(allowance: u32) -> Self {
        Self {
            remaining: AtomicU32::new(allowance),
        }
    }
}

impl RateLimiter for QuotaLimiter {
    async fn check(&self, _client_id: &str) -> Result<RateLimitDecision, String> {
        let prev = self.remaining.load(Ordering::SeqCst);
        if prev == 0 {
            return Ok(RateLimitDecision {
                allowed: false,
                remaining: 0,
                retry_after_ms: 1200,
            });
        }
        self.remaining.fetch_sub(1, Ordering::SeqCst);
        Ok(RateLimitDecision {
            allowed: true,
            remaining: prev - 1,
            retry_after_ms: 0,
        })
    }
}

async fn spawn_mcp_server(allowance: u32) -> SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    let server = Arc::new(McpServer::new(EmptyStore, QuotaLimiter::new(allowance)));
    let router = sse::build_router(server);
    tokio::spawn(async move {
        axum::serve(listener, router).await.unwrap();
    });
    addr
}

async fn send_http(
    addr: SocketAddr,
    method: &str,
    path: &str,
    headers: &[(&str, &str)],
    body: Option<&str>,
) -> (u16, String, Value) {
    let mut stream = TcpStream::connect(addr).await.unwrap();
    let body_bytes = body.unwrap_or("").as_bytes();

    let mut req = format!("{method} {path} HTTP/1.1\r\nHost: {addr}\r\nConnection: close\r\n");
    for (k, v) in headers {
        req.push_str(&format!("{k}: {v}\r\n"));
    }
    if body.is_some() {
        req.push_str("Content-Type: application/json\r\n");
        req.push_str(&format!("Content-Length: {}\r\n", body_bytes.len()));
    }
    req.push_str("\r\n");

    stream.write_all(req.as_bytes()).await.unwrap();
    if !body_bytes.is_empty() {
        stream.write_all(body_bytes).await.unwrap();
    }
    stream.flush().await.unwrap();

    let mut raw = Vec::new();
    stream.read_to_end(&mut raw).await.unwrap();

    let header_end = raw.windows(4).position(|w| w == b"\r\n\r\n").unwrap();
    let head = std::str::from_utf8(&raw[..header_end]).unwrap().to_string();
    let status: u16 = head
        .lines()
        .next()
        .unwrap()
        .split_whitespace()
        .nth(1)
        .unwrap()
        .parse()
        .unwrap();
    let json_body: Value = serde_json::from_slice(&raw[header_end + 4..]).unwrap();
    (status, head, json_body)
}

async fn open_sse_stream(addr: SocketAddr) -> (BufReader<TcpStream>, bool) {
    let mut stream = TcpStream::connect(addr).await.unwrap();
    let req = format!(
        "GET /mcp/sse HTTP/1.1\r\nHost: {addr}\r\nAccept: text/event-stream\r\n\r\n"
    );
    stream.write_all(req.as_bytes()).await.unwrap();
    stream.flush().await.unwrap();

    let mut reader = BufReader::new(stream);
    let mut status_line = String::new();
    reader.read_line(&mut status_line).await.unwrap();
    assert!(status_line.contains("200"), "unexpected status: {status_line}");

    let mut chunked = false;
    loop {
        let mut line = String::new();
        reader.read_line(&mut line).await.unwrap();
        if line == "\r\n" || line == "\n" {
            break;
        }
        if line.to_ascii_lowercase().starts_with("transfer-encoding:")
            && line.to_ascii_lowercase().contains("chunked")
        {
            chunked = true;
        }
    }

    (reader, chunked)
}

async fn read_sse_event(
    reader: &mut BufReader<TcpStream>,
    chunked: bool,
    buf: &mut String,
) -> (Option<String>, String) {
    timeout(Duration::from_secs(3), async {
        loop {
            if let Some(idx) = buf.find("\n\n") {
                let block = buf[..idx].to_string();
                buf.drain(..idx + 2);
                return parse_sse_block(&block);
            }

            if chunked {
                let mut size_line = String::new();
                let n = reader.read_line(&mut size_line).await.unwrap();
                assert!(n > 0, "SSE stream closed unexpectedly");
                let size_hex = size_line.trim().split(';').next().unwrap();
                let chunk_len = usize::from_str_radix(size_hex, 16).unwrap();
                if chunk_len == 0 {
                    panic!("unexpected zero-length SSE chunk");
                }
                let mut chunk = vec![0u8; chunk_len];
                reader.read_exact(&mut chunk).await.unwrap();
                let mut crlf = [0u8; 2];
                reader.read_exact(&mut crlf).await.unwrap();
                buf.push_str(&String::from_utf8_lossy(&chunk));
            } else {
                let mut line = String::new();
                let n = reader.read_line(&mut line).await.unwrap();
                assert!(n > 0, "SSE stream closed unexpectedly");
                buf.push_str(&line);
            }
        }
    })
    .await
    .expect("timed out waiting for SSE event")
}

fn parse_sse_block(block: &str) -> (Option<String>, String) {
    let mut event_name = None;
    let mut data_lines = Vec::new();
    for line in block.lines() {
        let line = line.trim_end_matches('\r');
        if let Some(rest) = line.strip_prefix("event:") {
            event_name = Some(rest.trim().to_string());
        } else if let Some(rest) = line.strip_prefix("data:") {
            data_lines.push(rest.trim_start().to_string());
        }
    }
    (event_name, data_lines.join("\n"))
}

#[tokio::test]
async fn sse_handshake_and_message_delivery_work_end_to_end() {
    let addr = spawn_mcp_server(10).await;

    let (status, _, health) = send_http(addr, "GET", "/health", &[], None).await;
    assert_eq!(status, 200);
    assert_eq!(health["status"], "ok");
    assert_eq!(health["active_sessions"], 0);

    let (mut sse_reader, chunked) = open_sse_stream(addr).await;
    let mut sse_buf = String::new();

    let (ev_name, endpoint_path) = read_sse_event(&mut sse_reader, chunked, &mut sse_buf).await;
    assert_eq!(ev_name.as_deref(), Some("endpoint"));
    assert!(endpoint_path.starts_with("/mcp/messages?sessionId="));

    let (status, _, health_active) = send_http(addr, "GET", "/health", &[], None).await;
    assert_eq!(status, 200);
    assert_eq!(health_active["active_sessions"], 1);

    let req_payload = json!({
        "jsonrpc": "2.0",
        "id": 7,
        "method": "tools/list"
    })
    .to_string();

    let (status, _, post_body) =
        send_http(addr, "POST", &endpoint_path, &[], Some(&req_payload)).await;
    assert_eq!(status, 202);
    assert_eq!(post_body["id"], 7);

    let (ev_name, msg_data) = read_sse_event(&mut sse_reader, chunked, &mut sse_buf).await;
    assert_eq!(ev_name.as_deref(), Some("message"));
    let sse_json: Value = serde_json::from_str(&msg_data).unwrap();
    assert_eq!(sse_json["id"], 7);
    assert_eq!(sse_json["result"]["tools"].as_array().unwrap().len(), 4);
}

#[tokio::test]
async fn stateless_post_error_handling_and_rate_limiting() {
    let addr = spawn_mcp_server(1).await;

    // Direct stateless POST without sessionId -> 200 OK
    let ok_req = json!({
        "jsonrpc": "2.0",
        "id": 1,
        "method": "ping"
    })
    .to_string();
    let (status, _, body) = send_http(
        addr,
        "POST",
        "/mcp/messages",
        &[("X-MCP-Client-Id", "agent-a")],
        Some(&ok_req),
    )
    .await;
    assert_eq!(status, 200);
    assert_eq!(body["result"], json!({}));

    // Second request exceeds quota -> 429 + Retry-After header + -32029 error
    let (status, headers, body) = send_http(
        addr,
        "POST",
        "/mcp/messages",
        &[("X-MCP-Client-Id", "agent-a")],
        Some(&ok_req),
    )
    .await;
    assert_eq!(status, 429);
    assert!(headers.to_ascii_lowercase().contains("retry-after: 2"));
    assert_eq!(body["error"]["code"], -32029);

    // Invalid JSON -> 400 + PARSE_ERROR
    let (status, _, body) =
        send_http(addr, "POST", "/mcp/messages", &[], Some("{not-json")).await;
    assert_eq!(status, 400);
    assert_eq!(body["error"]["code"], PARSE_ERROR);

    // Unknown sessionId -> 404
    let (status, _, _) = send_http(
        addr,
        "POST",
        "/mcp/messages?sessionId=does-not-exist",
        &[],
        Some(&ok_req),
    )
    .await;
    assert_eq!(status, 404);
}
