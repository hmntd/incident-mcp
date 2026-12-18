use std::fmt::Write as _;

use opentelemetry_proto::tonic::collector::logs::v1::{
    ExportLogsServiceRequest as ProtoExportLogsRequest,
    ExportLogsServiceResponse as ProtoExportLogsResponse,
};
use opentelemetry_proto::tonic::collector::trace::v1::{
    ExportTraceServiceRequest as ProtoExportTraceRequest,
    ExportTraceServiceResponse as ProtoExportTraceResponse,
};
use opentelemetry_proto::tonic::common::v1::any_value::Value as ProtoAnyValueKind;
use opentelemetry_proto::tonic::common::v1::{
    AnyValue as ProtoAnyValue, InstrumentationScope as ProtoScope, KeyValue as ProtoKeyValue,
};
use opentelemetry_proto::tonic::logs::v1::LogRecord as ProtoLogRecord;
use opentelemetry_proto::tonic::resource::v1::Resource as ProtoResource;
use opentelemetry_proto::tonic::trace::v1::Span as ProtoSpan;
use prost::Message;
use serde_json::Value;

use crate::otlp::{
    AnyValue, ArrayValue, ExportLogsServiceRequest, ExportTraceServiceRequest,
    InstrumentationScope, KeyValue, KeyValueList, LogRecord, Resource, ResourceLogs, ResourceSpans,
    ScopeLogs, ScopeSpans, Span, SpanEvent, SpanStatus,
};

pub fn decode_logs_proto(bytes: &[u8]) -> Result<ExportLogsServiceRequest, prost::DecodeError> {
    let proto = ProtoExportLogsRequest::decode(bytes)?;
    Ok(from_proto_logs(proto))
}

pub fn decode_traces_proto(bytes: &[u8]) -> Result<ExportTraceServiceRequest, prost::DecodeError> {
    let proto = ProtoExportTraceRequest::decode(bytes)?;
    Ok(from_proto_traces(proto))
}

pub fn encode_logs_response_proto() -> Vec<u8> {
    ProtoExportLogsResponse::default().encode_to_vec()
}

pub fn encode_traces_response_proto() -> Vec<u8> {
    ProtoExportTraceResponse::default().encode_to_vec()
}

pub fn from_proto_logs(req: ProtoExportLogsRequest) -> ExportLogsServiceRequest {
    ExportLogsServiceRequest {
        resource_logs: req
            .resource_logs
            .into_iter()
            .map(|rl| ResourceLogs {
                resource: rl.resource.map(convert_resource),
                scope_logs: rl
                    .scope_logs
                    .into_iter()
                    .map(|sl| ScopeLogs {
                        scope: sl.scope.map(convert_scope),
                        log_records: sl.log_records.into_iter().map(convert_log_record).collect(),
                    })
                    .collect(),
            })
            .collect(),
    }
}

pub fn from_proto_traces(req: ProtoExportTraceRequest) -> ExportTraceServiceRequest {
    ExportTraceServiceRequest {
        resource_spans: req
            .resource_spans
            .into_iter()
            .map(|rs| ResourceSpans {
                resource: rs.resource.map(convert_resource),
                scope_spans: rs
                    .scope_spans
                    .into_iter()
                    .map(|ss| ScopeSpans {
                        scope: ss.scope.map(convert_scope),
                        spans: ss.spans.into_iter().map(convert_span).collect(),
                    })
                    .collect(),
            })
            .collect(),
    }
}

fn convert_log_record(record: ProtoLogRecord) -> LogRecord {
    LogRecord {
        time_unix_nano: (record.time_unix_nano > 0).then_some(record.time_unix_nano),
        observed_time_unix_nano: (record.observed_time_unix_nano > 0)
            .then_some(record.observed_time_unix_nano),
        severity_number: (record.severity_number != 0).then_some(record.severity_number),
        severity_text: (!record.severity_text.is_empty()).then_some(record.severity_text),
        body: record.body.map(convert_any_value),
        attributes: convert_kvs(record.attributes),
        trace_id: bytes_to_hex(&record.trace_id),
        span_id: bytes_to_hex(&record.span_id),
    }
}

fn convert_span(span: ProtoSpan) -> Span {
    Span {
        trace_id: bytes_to_hex(&span.trace_id),
        span_id: bytes_to_hex(&span.span_id),
        name: span.name,
        start_time_unix_nano: (span.start_time_unix_nano > 0).then_some(span.start_time_unix_nano),
        end_time_unix_nano: (span.end_time_unix_nano > 0).then_some(span.end_time_unix_nano),
        attributes: convert_kvs(span.attributes),
        events: span
            .events
            .into_iter()
            .map(|ev| SpanEvent {
                time_unix_nano: (ev.time_unix_nano > 0).then_some(ev.time_unix_nano),
                name: ev.name,
                attributes: convert_kvs(ev.attributes),
            })
            .collect(),
        status: span.status.map(|st| SpanStatus {
            code: Some(Value::Number(st.code.into())),
            message: (!st.message.is_empty()).then_some(st.message),
        }),
    }
}

fn convert_resource(res: ProtoResource) -> Resource {
    Resource {
        attributes: convert_kvs(res.attributes),
    }
}

fn convert_scope(scope: ProtoScope) -> InstrumentationScope {
    InstrumentationScope {
        name: (!scope.name.is_empty()).then_some(scope.name),
        version: (!scope.version.is_empty()).then_some(scope.version),
    }
}

fn convert_kvs(kvs: Vec<ProtoKeyValue>) -> Vec<KeyValue> {
    kvs.into_iter()
        .map(|kv| KeyValue {
            key: kv.key,
            value: kv.value.map(convert_any_value),
        })
        .collect()
}

fn convert_any_value(val: ProtoAnyValue) -> AnyValue {
    let mut out = AnyValue::default();
    match val.value {
        Some(ProtoAnyValueKind::StringValue(s)) => out.string_value = Some(s),
        Some(ProtoAnyValueKind::BoolValue(b)) => out.bool_value = Some(b),
        Some(ProtoAnyValueKind::IntValue(i)) => out.int_value = Some(Value::Number(i.into())),
        Some(ProtoAnyValueKind::DoubleValue(d)) => out.double_value = Some(d),
        Some(ProtoAnyValueKind::ArrayValue(arr)) => {
            out.array_value = Some(ArrayValue {
                values: arr.values.into_iter().map(convert_any_value).collect(),
            });
        }
        Some(ProtoAnyValueKind::KvlistValue(kv)) => {
            out.kvlist_value = Some(KeyValueList {
                values: convert_kvs(kv.values),
            });
        }
        Some(ProtoAnyValueKind::BytesValue(bytes)) => out.bytes_value = Some(bytes_to_hex(&bytes)),
        Some(ProtoAnyValueKind::StringValueStrindex(_)) | None => {}
    }
    out
}

fn bytes_to_hex(bytes: &[u8]) -> String {
    if bytes.is_empty() || bytes.iter().all(|&b| b == 0) {
        return String::new();
    }
    let mut hex = String::with_capacity(bytes.len() * 2);
    for &b in bytes {
        let _ = write!(hex, "{b:02x}");
    }
    hex
}
