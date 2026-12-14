use std::net::SocketAddr;

use serde_json::Value;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

use ingest_mcp::http;
use ingest_mcp::stream::{self, IngestSender};

async fn spawn_test_server(sender: IngestSender) -> SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0")
        .await
        .expect("bind ephemeral port");
    let addr = listener.local_addr().unwrap();
    let router = http::build_router(sender);

    tokio::spawn(async move {
        axum::serve(listener, router).await.unwrap();
    });

    addr
}

async fn send_http_request(
    addr: SocketAddr,
    method: &str,
    path: &str,
    body: Option<&str>,
) -> (u16, Value) {
    let mut stream = TcpStream::connect(addr)
        .await
        .expect("connect to test server");

    let body_bytes = body.unwrap_or("").as_bytes();
    let request = if body.is_some() {
        format!(
            "{method} {path} HTTP/1.1\r\nHost: {addr}\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
            body_bytes.len()
        )
    } else {
        format!("{method} {path} HTTP/1.1\r\nHost: {addr}\r\nConnection: close\r\n\r\n")
    };

    stream.write_all(request.as_bytes()).await.unwrap();
    if !body_bytes.is_empty() {
        stream.write_all(body_bytes).await.unwrap();
    }
    stream.flush().await.unwrap();

    let mut raw = Vec::new();
    stream.read_to_end(&mut raw).await.unwrap();

    let header_end = raw
        .windows(4)
        .position(|w| w == b"\r\n\r\n")
        .expect("HTTP header separator");
    let head = std::str::from_utf8(&raw[..header_end]).unwrap();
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
    (status, json_body)
}

#[tokio::test]
async fn health_and_otlp_endpoints_report_depth_and_accept_events() {
    let (sender, mut rx) = stream::channel(16);
    let addr = spawn_test_server(sender).await;

    let (status, body) = send_http_request(addr, "GET", "/health", None).await;
    assert_eq!(status, 200);
    assert_eq!(body["status"], "ok");
    assert_eq!(body["queue_capacity"], 16);
    assert_eq!(body["queue_depth"], 0);

    let logs_payload = r#"{
        "resourceLogs": [{
            "resource": {
                "attributes": [{"key": "service.name", "value": {"stringValue": "checkout-api"}}]
            },
            "scopeLogs": [{
                "logRecords": [
                    {"severityNumber": 9, "severityText": "INFO", "body": {"stringValue": "ok"}},
                    {"severityNumber": 17, "severityText": "ERROR", "body": {"stringValue": "db down"}}
                ]
            }]
        }]
    }"#;

    let (status, body) = send_http_request(addr, "POST", "/v1/logs", Some(logs_payload)).await;
    assert_eq!(status, 200);
    assert_eq!(body["accepted"], 1);
    assert_eq!(body["filtered"], 1);

    let traces_payload = r#"{
        "resourceSpans": [{
            "resource": {
                "attributes": [{"key": "service.name", "value": {"stringValue": "payment-svc"}}]
            },
            "scopeSpans": [{
                "spans": [{
                    "traceId": "t1",
                    "spanId": "s1",
                    "name": "POST /charge",
                    "startTimeUnixNano": "1000000000",
                    "endTimeUnixNano": "3500000000",
                    "status": {"code": 1}
                }]
            }]
        }]
    }"#;

    let (status, body) = send_http_request(addr, "POST", "/v1/traces", Some(traces_payload)).await;
    assert_eq!(status, 200);
    assert_eq!(body["accepted"], 1);
    assert_eq!(body["filtered"], 0);

    let (status, body) = send_http_request(addr, "GET", "/health", None).await;
    assert_eq!(status, 200);
    assert_eq!(body["queue_depth"], 2);

    let ev1 = rx.recv().await.unwrap();
    let ev2 = rx.recv().await.unwrap();
    assert_eq!(ev1.service_name, "checkout-api");
    assert_eq!(ev2.service_name, "payment-svc");
}

#[tokio::test]
async fn full_bounded_channel_returns_429_and_closed_channel_returns_503() {
    let (sender, rx) = stream::channel(1);
    let addr = spawn_test_server(sender).await;

    let two_logs = r#"{
        "resourceLogs": [{
            "resource": {
                "attributes": [{"key": "service.name", "value": {"stringValue": "edge-gw"}}]
            },
            "scopeLogs": [{
                "logRecords": [
                    {"severityNumber": 17, "body": {"stringValue": "err 1"}},
                    {"severityNumber": 17, "body": {"stringValue": "err 2"}}
                ]
            }]
        }]
    }"#;

    let (status, body) = send_http_request(addr, "POST", "/v1/logs", Some(two_logs)).await;
    assert_eq!(status, 429);
    assert_eq!(body["error"], "ingestion queue full");
    assert_eq!(body["accepted"], 1);
    assert_eq!(body["dropped"], 1);

    drop(rx);

    let one_log = r#"{
        "resourceLogs": [{
            "resource": {
                "attributes": [{"key": "service.name", "value": {"stringValue": "edge-gw"}}]
            },
            "scopeLogs": [{
                "logRecords": [
                    {"severityNumber": 17, "body": {"stringValue": "err 3"}}
                ]
            }]
        }]
    }"#;

    let (status, body) = send_http_request(addr, "POST", "/v1/logs", Some(one_log)).await;
    assert_eq!(status, 503);
    assert_eq!(body["error"], "ingestion worker unavailable");
}
