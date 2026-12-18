use std::net::SocketAddr;

use opentelemetry_proto::tonic::collector::logs::v1::ExportLogsServiceRequest as ProtoLogsRequest;
use opentelemetry_proto::tonic::collector::logs::v1::logs_service_client::LogsServiceClient;
use opentelemetry_proto::tonic::collector::trace::v1::ExportTraceServiceRequest as ProtoTraceRequest;
use opentelemetry_proto::tonic::collector::trace::v1::trace_service_client::TraceServiceClient;
use opentelemetry_proto::tonic::common::v1::any_value::Value as ProtoValue;
use opentelemetry_proto::tonic::common::v1::{AnyValue, KeyValue};
use opentelemetry_proto::tonic::logs::v1::{LogRecord, ResourceLogs, ScopeLogs};
use opentelemetry_proto::tonic::resource::v1::Resource;
use opentelemetry_proto::tonic::trace::v1::status::StatusCode;
use opentelemetry_proto::tonic::trace::v1::{ResourceSpans, ScopeSpans, Span, Status};
use prost::Message;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::watch;

use ingest_mcp::grpc;
use ingest_mcp::http;
use ingest_mcp::otlp::{self, Severity};
use ingest_mcp::otlp_proto;
use ingest_mcp::stream::{self, IngestSender};

fn kv_str(key: &str, value: &str) -> KeyValue {
    KeyValue {
        key: key.to_string(),
        value: Some(AnyValue {
            value: Some(ProtoValue::StringValue(value.to_string())),
        }),
        ..Default::default()
    }
}

fn sample_proto_logs() -> ProtoLogsRequest {
    ProtoLogsRequest {
        resource_logs: vec![ResourceLogs {
            resource: Some(Resource {
                attributes: vec![kv_str("service.name", "checkout-api")],
                ..Default::default()
            }),
            scope_logs: vec![ScopeLogs {
                log_records: vec![
                    LogRecord {
                        time_unix_nano: 1_700_000_000_000_000_000,
                        severity_number: 17,
                        severity_text: "ERROR".to_string(),
                        body: Some(AnyValue {
                            value: Some(ProtoValue::StringValue(
                                "DB connection pool exhausted".to_string(),
                            )),
                        }),
                        attributes: vec![kv_str(
                            "exception.stacktrace",
                            "PoolAcquireTimeoutError\n    at Pool.acquire (pool.php:4)",
                        )],
                        trace_id: vec![0xab; 16],
                        span_id: vec![0xcd; 8],
                        ..Default::default()
                    },
                    LogRecord {
                        severity_number: 9,
                        severity_text: "INFO".to_string(),
                        body: Some(AnyValue {
                            value: Some(ProtoValue::StringValue("healthy".to_string())),
                        }),
                        ..Default::default()
                    },
                ],
                ..Default::default()
            }],
            ..Default::default()
        }],
    }
}

fn sample_proto_traces() -> ProtoTraceRequest {
    ProtoTraceRequest {
        resource_spans: vec![ResourceSpans {
            resource: Some(Resource {
                attributes: vec![kv_str("service.name", "payment-svc")],
                ..Default::default()
            }),
            scope_spans: vec![ScopeSpans {
                spans: vec![
                    Span {
                        trace_id: vec![0x12; 16],
                        span_id: vec![0x34; 8],
                        name: "POST /charge".to_string(),
                        start_time_unix_nano: 1_000_000_000,
                        end_time_unix_nano: 3_500_000_000,
                        status: Some(Status {
                            code: StatusCode::Ok as i32,
                            message: String::new(),
                        }),
                        ..Default::default()
                    },
                    Span {
                        trace_id: vec![0x56; 16],
                        span_id: vec![0x78; 8],
                        name: "POST /refund".to_string(),
                        start_time_unix_nano: 1_000_000_000,
                        end_time_unix_nano: 1_100_000_000,
                        status: Some(Status {
                            code: StatusCode::Error as i32,
                            message: "gateway 502".to_string(),
                        }),
                        ..Default::default()
                    },
                ],
                ..Default::default()
            }],
            ..Default::default()
        }],
    }
}

async fn spawn_http_server(sender: IngestSender) -> SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    tokio::spawn(async move {
        axum::serve(listener, http::build_router(sender))
            .await
            .unwrap();
    });
    addr
}

async fn send_proto_http(
    addr: SocketAddr,
    path: &str,
    body: &[u8],
) -> (u16, Vec<(String, String)>, Vec<u8>) {
    let mut stream = TcpStream::connect(addr).await.unwrap();
    let request_head = format!(
        "POST {path} HTTP/1.1\r\nHost: {addr}\r\nContent-Type: application/x-protobuf\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
        body.len()
    );

    stream.write_all(request_head.as_bytes()).await.unwrap();
    stream.write_all(body).await.unwrap();
    stream.flush().await.unwrap();

    let mut raw = Vec::new();
    stream.read_to_end(&mut raw).await.unwrap();

    let sep = raw.windows(4).position(|w| w == b"\r\n\r\n").unwrap();
    let head_str = std::str::from_utf8(&raw[..sep]).unwrap();
    let mut lines = head_str.lines();
    let status: u16 = lines
        .next()
        .unwrap()
        .split_whitespace()
        .nth(1)
        .unwrap()
        .parse()
        .unwrap();
    let headers = lines
        .filter_map(|line| {
            line.split_once(':')
                .map(|(k, v)| (k.trim().to_ascii_lowercase(), v.trim().to_string()))
        })
        .collect();

    (status, headers, raw[sep + 4..].to_vec())
}

#[test]
fn protobuf_logs_produce_same_fingerprint_as_json() {
    let json_req: otlp::ExportLogsServiceRequest = serde_json::from_str(
        r#"{
            "resourceLogs": [{
                "resource": {
                    "attributes": [{"key": "service.name", "value": {"stringValue": "checkout-api"}}]
                },
                "scopeLogs": [{
                    "logRecords": [{
                        "severityNumber": 17,
                        "body": {"stringValue": "DB connection pool exhausted"},
                        "attributes": [{
                            "key": "exception.stacktrace",
                            "value": {"stringValue": "PoolAcquireTimeoutError\n    at Pool.acquire (pool.php:4)"}
                        }]
                    }]
                }]
            }]
        }"#,
    )
    .unwrap();
    let (json_events, _) = otlp::parse_logs(json_req);

    let proto_bytes = sample_proto_logs().encode_to_vec();
    let proto_req = otlp_proto::decode_logs_proto(&proto_bytes).unwrap();
    let (proto_events, filtered) = otlp::parse_logs(proto_req);

    assert_eq!(filtered, 1);
    assert_eq!(proto_events.len(), 1);
    assert_eq!(proto_events[0].fingerprint, json_events[0].fingerprint);
    assert_eq!(proto_events[0].severity, Severity::Error);
    assert_eq!(proto_events[0].trace_id, "abababababababababababababababab");
    assert_eq!(proto_events[0].span_id, "cdcdcdcdcdcdcdcd");
}

#[tokio::test]
async fn http_protobuf_endpoints_accept_valid_and_reject_bad_or_full_queue() {
    let (sender, mut rx) = stream::channel(16);
    let addr = spawn_http_server(sender).await;

    let (status, headers, _) =
        send_proto_http(addr, "/v1/logs", &sample_proto_logs().encode_to_vec()).await;
    assert_eq!(status, 200);
    assert!(
        headers
            .iter()
            .any(|(k, v)| k == "content-type" && v == "application/x-protobuf")
    );

    let (status, _, _) =
        send_proto_http(addr, "/v1/traces", &sample_proto_traces().encode_to_vec()).await;
    assert_eq!(status, 200);

    let log_ev = rx.recv().await.unwrap();
    assert_eq!(log_ev.service_name, "checkout-api");
    let latency_ev = rx.recv().await.unwrap();
    assert_eq!(latency_ev.severity, Severity::LatencyBreach);
    let err_ev = rx.recv().await.unwrap();
    assert_eq!(err_ev.severity, Severity::Error);
    assert_eq!(err_ev.message, "gateway 502");

    // Malformed protobuf bytes -> 400
    let (status, _, _) = send_proto_http(addr, "/v1/logs", &[0xff, 0xff, 0xff]).await;
    assert_eq!(status, 400);

    // Saturated channel -> 429
    let (small_sender, _small_rx) = stream::channel(1);
    let small_addr = spawn_http_server(small_sender).await;
    let two_traces = sample_proto_traces().encode_to_vec();
    let (status, _, _) = send_proto_http(small_addr, "/v1/traces", &two_traces).await;
    assert_eq!(status, 429);
}

#[tokio::test]
async fn grpc_otlp_server_ingests_logs_traces_and_enforces_backpressure() {
    let (sender, mut rx) = stream::channel(16);
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    let (shutdown_tx, shutdown_rx) = watch::channel(false);

    let server_handle = tokio::spawn(async move {
        grpc::serve_grpc(listener, sender, shutdown_rx)
            .await
            .unwrap();
    });

    let endpoint = format!("http://{addr}");
    let mut logs_client = LogsServiceClient::connect(endpoint.clone()).await.unwrap();
    let mut trace_client = TraceServiceClient::connect(endpoint).await.unwrap();

    logs_client.export(sample_proto_logs()).await.unwrap();
    trace_client.export(sample_proto_traces()).await.unwrap();

    let ev1 = rx.recv().await.unwrap();
    assert_eq!(ev1.service_name, "checkout-api");
    let ev2 = rx.recv().await.unwrap();
    assert_eq!(ev2.severity, Severity::LatencyBreach);
    let ev3 = rx.recv().await.unwrap();
    assert_eq!(ev3.severity, Severity::Error);

    let _ = shutdown_tx.send(true);
    server_handle.await.unwrap();

    // Saturated channel returns RESOURCE_EXHAUSTED over gRPC
    let (small_sender, _small_rx) = stream::channel(1);
    let listener2 = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr2 = listener2.local_addr().unwrap();
    let (shutdown_tx2, shutdown_rx2) = watch::channel(false);

    let handle2 = tokio::spawn(async move {
        grpc::serve_grpc(listener2, small_sender, shutdown_rx2)
            .await
            .unwrap();
    });

    let mut trace_client2 = TraceServiceClient::connect(format!("http://{addr2}"))
        .await
        .unwrap();
    let err = trace_client2
        .export(sample_proto_traces())
        .await
        .unwrap_err();
    assert_eq!(err.code(), tonic::Code::ResourceExhausted);

    let _ = shutdown_tx2.send(true);
    handle2.await.unwrap();
}
