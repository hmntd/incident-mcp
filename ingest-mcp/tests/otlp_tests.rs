use ingest_mcp::otlp::{
    ExportLogsServiceRequest, ExportTraceServiceRequest, Severity, compute_fingerprint, parse_logs,
    parse_traces,
};

#[test]
fn logs_filter_and_extract_both_time_formats() {
    let payload = r#"{
        "resourceLogs": [{
            "resource": {
                "attributes": [{"key": "service.name", "value": {"stringValue": "checkout-api"}}]
            },
            "scopeLogs": [{
                "logRecords": [
                    {
                        "timeUnixNano": "1734192000000000000",
                        "severityNumber": 9,
                        "severityText": "INFO",
                        "body": {"stringValue": "healthy request"},
                        "traceId": "aaaa",
                        "spanId": "bbbb"
                    },
                    {
                        "timeUnixNano": 1734192001000000000,
                        "severityNumber": 17,
                        "severityText": "ERROR",
                        "body": {"stringValue": "pool exhausted"},
                        "traceId": "0123456789abcdef0123456789abcdef",
                        "spanId": "0123456789abcdef",
                        "attributes": [
                            {"key": "exception.stacktrace", "value": {"stringValue": "Error: timeout\n    at Pool.acquire (/app/db.ts:42:9)"}}
                        ]
                    },
                    {
                        "observedTimeUnixNano": "1734192002000000000",
                        "severityText": "FATAL",
                        "body": {"stringValue": "panic in worker"},
                        "traceId": "deadbeef",
                        "spanId": "cafebabe"
                    }
                ]
            }]
        }]
    }"#;

    let req: ExportLogsServiceRequest = serde_json::from_str(payload).unwrap();
    let (events, filtered) = parse_logs(req);

    assert_eq!(filtered, 1);
    assert_eq!(events.len(), 2);

    assert_eq!(events[0].service_name, "checkout-api");
    assert_eq!(events[0].severity, Severity::Error);
    assert_eq!(events[0].message, "pool exhausted");
    assert_eq!(events[0].trace_id, "0123456789abcdef0123456789abcdef");
    assert_eq!(events[0].span_id, "0123456789abcdef");
    assert!(
        events[0]
            .stack_trace
            .as_deref()
            .unwrap()
            .contains("Pool.acquire")
    );
    assert_eq!(events[0].time.timestamp(), 1_734_192_001);

    assert_eq!(events[1].severity, Severity::Fatal);
    assert_eq!(events[1].time.timestamp(), 1_734_192_002);
}

#[test]
fn traces_classify_errors_latency_breaches_and_ok_spans() {
    let payload = r#"{
        "resourceSpans": [{
            "resource": {
                "attributes": [{"key": "service.name", "value": {"stringValue": "payment-svc"}}]
            },
            "scopeSpans": [{
                "spans": [
                    {
                        "traceId": "t1",
                        "spanId": "s1",
                        "name": "GET /health",
                        "startTimeUnixNano": "1000000000",
                        "endTimeUnixNano": "1050000000",
                        "status": {"code": 1}
                    },
                    {
                        "traceId": "t2",
                        "spanId": "s2",
                        "name": "POST /charge",
                        "startTimeUnixNano": "1000000000",
                        "endTimeUnixNano": "3500000000",
                        "status": {"code": 1}
                    },
                    {
                        "traceId": "t3",
                        "spanId": "s3",
                        "name": "POST /refund",
                        "startTimeUnixNano": "1000000000",
                        "endTimeUnixNano": "1200000000",
                        "status": {"code": 2, "message": "upstream 502"},
                        "events": [{
                            "name": "exception",
                            "attributes": [
                                {"key": "exception.type", "value": {"stringValue": "HttpError"}},
                                {"key": "exception.stacktrace", "value": {"stringValue": "at RefundHandler.run (/app/refund.rs:88)"}}
                            ]
                        }]
                    },
                    {
                        "traceId": "t4",
                        "spanId": "s4",
                        "name": "POST /capture",
                        "startTimeUnixNano": 1000000000,
                        "endTimeUnixNano": 1100000000,
                        "status": {"code": "STATUS_CODE_ERROR"}
                    }
                ]
            }]
        }]
    }"#;

    let req: ExportTraceServiceRequest = serde_json::from_str(payload).unwrap();
    let (events, filtered) = parse_traces(req);

    assert_eq!(filtered, 1);
    assert_eq!(events.len(), 3);

    assert_eq!(events[0].severity, Severity::LatencyBreach);
    assert_eq!(events[0].duration_ms, Some(2500.0));
    assert_eq!(events[0].message, "POST /charge");

    assert_eq!(events[1].severity, Severity::Error);
    assert_eq!(events[1].message, "upstream 502");
    assert!(
        events[1]
            .stack_trace
            .as_deref()
            .unwrap()
            .contains("RefundHandler.run")
    );

    assert_eq!(events[2].severity, Severity::Error);
    assert_eq!(events[2].message, "POST /capture");
}

#[test]
fn fingerprinting_is_deterministic_and_normalizes_dynamic_tokens() {
    let st1 = "panic at 0x7fff5fbff8c0 for order 550e8400-e29b-41d4-a716-446655440000\n    at checkout::pay (src/pay.rs:42)";
    let st2 = "panic at 0xdeadbeef0001 for order 123e4567-e89b-12d3-a456-426614174000\n    at checkout::pay (src/pay.rs:42)";

    let fp1 = compute_fingerprint("checkout-api", Some(st1), "fallback");
    let fp2 = compute_fingerprint("checkout-api", Some(st2), "fallback");
    assert_eq!(fp1.len(), 16);
    assert_eq!(fp1, fp2);

    let msg1 = "failed request 550e8400-e29b-41d4-a716-446655440000 ptr 0x1a2b3c";
    let msg2 = "failed request 123e4567-e89b-12d3-a456-426614174000 ptr 0xff00aa";
    assert_eq!(
        compute_fingerprint("checkout-api", None, msg1),
        compute_fingerprint("checkout-api", None, msg2)
    );

    assert_ne!(
        compute_fingerprint("checkout-api", Some(st1), "fallback"),
        compute_fingerprint("billing-api", Some(st1), "fallback")
    );
}
