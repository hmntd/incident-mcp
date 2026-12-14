use serde::{Deserialize, Deserializer, Serialize, Serializer};
use serde_json::{Map, Value};
use sqlx::types::chrono::{DateTime, Utc};
use xxhash_rust::xxh3::xxh3_64;

pub const LATENCY_BREACH_THRESHOLD_MS: f64 = 2000.0;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Severity {
    Error,
    Fatal,
    LatencyBreach,
}

impl Severity {
    pub fn as_str(&self) -> &'static str {
        match self {
            Severity::Error => "ERROR",
            Severity::Fatal => "FATAL",
            Severity::LatencyBreach => "LATENCY_BREACH",
        }
    }
}

impl Serialize for Severity {
    fn serialize<S>(&self, serializer: S) -> Result<S::Ok, S::Error>
    where
        S: Serializer,
    {
        serializer.serialize_str(self.as_str())
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct TelemetryEvent {
    #[serde(serialize_with = "serialize_datetime_rfc3339")]
    pub time: DateTime<Utc>,
    pub trace_id: String,
    pub span_id: String,
    pub service_name: String,
    pub severity: Severity,
    pub fingerprint: String,
    pub message: String,
    pub stack_trace: Option<String>,
    pub duration_ms: Option<f64>,
    pub attributes: Value,
}

fn serialize_datetime_rfc3339<S>(dt: &DateTime<Utc>, serializer: S) -> Result<S::Ok, S::Error>
where
    S: Serializer,
{
    serializer.serialize_str(&dt.to_rfc3339())
}

// ============================================================================
// OTLP/HTTP JSON Request Models
// ============================================================================

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct ExportLogsServiceRequest {
    pub resource_logs: Vec<ResourceLogs>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct ResourceLogs {
    pub resource: Option<Resource>,
    pub scope_logs: Vec<ScopeLogs>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct ScopeLogs {
    pub scope: Option<InstrumentationScope>,
    pub log_records: Vec<LogRecord>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct LogRecord {
    #[serde(deserialize_with = "deserialize_opt_u64")]
    pub time_unix_nano: Option<u64>,
    #[serde(deserialize_with = "deserialize_opt_u64")]
    pub observed_time_unix_nano: Option<u64>,
    pub severity_number: Option<i32>,
    pub severity_text: Option<String>,
    pub body: Option<AnyValue>,
    pub attributes: Vec<KeyValue>,
    pub trace_id: String,
    pub span_id: String,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct ExportTraceServiceRequest {
    pub resource_spans: Vec<ResourceSpans>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct ResourceSpans {
    pub resource: Option<Resource>,
    pub scope_spans: Vec<ScopeSpans>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct ScopeSpans {
    pub scope: Option<InstrumentationScope>,
    pub spans: Vec<Span>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct Span {
    pub trace_id: String,
    pub span_id: String,
    pub name: String,
    #[serde(deserialize_with = "deserialize_opt_u64")]
    pub start_time_unix_nano: Option<u64>,
    #[serde(deserialize_with = "deserialize_opt_u64")]
    pub end_time_unix_nano: Option<u64>,
    pub attributes: Vec<KeyValue>,
    pub events: Vec<SpanEvent>,
    pub status: Option<SpanStatus>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct SpanEvent {
    #[serde(deserialize_with = "deserialize_opt_u64")]
    pub time_unix_nano: Option<u64>,
    pub name: String,
    pub attributes: Vec<KeyValue>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct SpanStatus {
    pub code: Option<Value>,
    pub message: Option<String>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct Resource {
    pub attributes: Vec<KeyValue>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct InstrumentationScope {
    pub name: Option<String>,
    pub version: Option<String>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct KeyValue {
    pub key: String,
    pub value: Option<AnyValue>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct AnyValue {
    pub string_value: Option<String>,
    pub bool_value: Option<bool>,
    pub int_value: Option<Value>,
    pub double_value: Option<f64>,
    pub array_value: Option<ArrayValue>,
    pub kvlist_value: Option<KeyValueList>,
    pub bytes_value: Option<String>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct ArrayValue {
    pub values: Vec<AnyValue>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct KeyValueList {
    pub values: Vec<KeyValue>,
}

impl AnyValue {
    pub fn to_json_value(&self) -> Value {
        if let Some(s) = &self.string_value {
            return Value::String(s.clone());
        }
        if let Some(b) = self.bool_value {
            return Value::Bool(b);
        }
        if let Some(v) = &self.int_value {
            match v {
                Value::Number(n) => return Value::Number(n.clone()),
                Value::String(s) => {
                    if let Ok(parsed) = s.parse::<i64>() {
                        return Value::Number(parsed.into());
                    }
                    return Value::String(s.clone());
                }
                other => return other.clone(),
            }
        }
        if let Some(d) = self.double_value {
            if let Some(num) = serde_json::Number::from_f64(d) {
                return Value::Number(num);
            }
            return Value::Null;
        }
        if let Some(arr) = &self.array_value {
            return Value::Array(arr.values.iter().map(AnyValue::to_json_value).collect());
        }
        if let Some(kv) = &self.kvlist_value {
            return Value::Object(attrs_to_map(&kv.values));
        }
        if let Some(bytes) = &self.bytes_value {
            return Value::String(bytes.clone());
        }
        Value::Null
    }

    pub fn as_string(&self) -> Option<String> {
        if let Some(s) = &self.string_value {
            return Some(s.clone());
        }
        if let Some(b) = self.bool_value {
            return Some(b.to_string());
        }
        if let Some(v) = &self.int_value {
            return match v {
                Value::Number(n) => Some(n.to_string()),
                Value::String(s) => Some(s.clone()),
                other => Some(other.to_string()),
            };
        }
        if let Some(d) = self.double_value {
            return Some(d.to_string());
        }
        if let Some(bytes) = &self.bytes_value {
            return Some(bytes.clone());
        }
        if self.array_value.is_some() || self.kvlist_value.is_some() {
            return Some(self.to_json_value().to_string());
        }
        None
    }
}

fn deserialize_opt_u64<'de, D>(deserializer: D) -> Result<Option<u64>, D::Error>
where
    D: Deserializer<'de>,
{
    let opt = Option::<Value>::deserialize(deserializer)?;
    match opt {
        None | Some(Value::Null) => Ok(None),
        Some(Value::Number(n)) => n
            .as_u64()
            .ok_or_else(|| serde::de::Error::custom("expected unsigned 64-bit integer"))
            .map(Some),
        Some(Value::String(s)) => {
            if s.is_empty() {
                Ok(None)
            } else {
                s.parse::<u64>()
                    .map(Some)
                    .map_err(|_| serde::de::Error::custom("invalid u64 timestamp string"))
            }
        }
        Some(_) => Err(serde::de::Error::custom(
            "expected integer or string for unix nano timestamp",
        )),
    }
}

// ============================================================================
// Parsing & Filtering
// ============================================================================

pub fn parse_logs(req: ExportLogsServiceRequest) -> (Vec<TelemetryEvent>, usize) {
    let mut accepted = Vec::new();
    let mut filtered = 0usize;

    for rl in req.resource_logs {
        let resource_attrs = rl
            .resource
            .as_ref()
            .map(|r| attrs_to_map(&r.attributes))
            .unwrap_or_default();

        for sl in rl.scope_logs {
            for record in sl.log_records {
                let Some(severity) = classify_log_severity(
                    record.severity_number,
                    record.severity_text.as_deref(),
                ) else {
                    filtered += 1;
                    continue;
                };

                let record_attrs = attrs_to_map(&record.attributes);
                let service_name = extract_service_name(&resource_attrs, &record_attrs);

                let time = nanos_to_datetime(
                    record
                        .time_unix_nano
                        .filter(|&n| n > 0)
                        .or_else(|| record.observed_time_unix_nano.filter(|&n| n > 0)),
                );

                let message = record
                    .body
                    .as_ref()
                    .and_then(AnyValue::as_string)
                    .filter(|s| !s.is_empty())
                    .or_else(|| get_nonempty_str(&record_attrs, "exception.message"))
                    .unwrap_or_default();

                let stack_trace = extract_stack_trace(&record_attrs);
                let duration_ms = get_f64(&record_attrs, "duration_ms");
                let fingerprint =
                    compute_fingerprint(&service_name, stack_trace.as_deref(), &message);

                accepted.push(TelemetryEvent {
                    time,
                    trace_id: truncate_chars(&record.trace_id, 32),
                    span_id: truncate_chars(&record.span_id, 16),
                    service_name,
                    severity,
                    fingerprint,
                    message,
                    stack_trace,
                    duration_ms,
                    attributes: Value::Object(record_attrs),
                });
            }
        }
    }

    (accepted, filtered)
}

pub fn parse_traces(req: ExportTraceServiceRequest) -> (Vec<TelemetryEvent>, usize) {
    let mut accepted = Vec::new();
    let mut filtered = 0usize;

    for rs in req.resource_spans {
        let resource_attrs = rs
            .resource
            .as_ref()
            .map(|r| attrs_to_map(&r.attributes))
            .unwrap_or_default();

        for ss in rs.scope_spans {
            for span in ss.spans {
                let mut span_attrs = attrs_to_map(&span.attributes);
                let service_name = extract_service_name(&resource_attrs, &span_attrs);

                let duration_ms = match (span.start_time_unix_nano, span.end_time_unix_nano) {
                    (Some(start), Some(end)) if end > start => {
                        Some((end - start) as f64 / 1_000_000.0)
                    }
                    _ => get_f64(&span_attrs, "duration_ms"),
                };

                let exc_info = extract_exception_from_events(&span.events);
                let status_error = span.status.as_ref().is_some_and(is_status_error);
                let attr_error = is_attr_error(&span_attrs);
                let is_error = status_error || exc_info.is_some() || attr_error;

                let severity = if is_error {
                    if get_nonempty_str(&span_attrs, "severity")
                        .as_deref()
                        .is_some_and(is_fatal_label)
                    {
                        Severity::Fatal
                    } else {
                        Severity::Error
                    }
                } else if duration_ms.is_some_and(|d| d > LATENCY_BREACH_THRESHOLD_MS) {
                    Severity::LatencyBreach
                } else {
                    filtered += 1;
                    continue;
                };

                let status_message = span
                    .status
                    .as_ref()
                    .and_then(|s| s.message.as_ref())
                    .map(|s| s.trim().to_string())
                    .filter(|s| !s.is_empty());

                let exc_message = exc_info.as_ref().and_then(|e| e.formatted_message());
                let message = status_message
                    .or(exc_message)
                    .unwrap_or_else(|| span.name.clone());

                let stack_trace = exc_info
                    .and_then(|e| e.stack_trace)
                    .or_else(|| extract_stack_trace(&span_attrs));

                let time = nanos_to_datetime(
                    span.end_time_unix_nano
                        .filter(|&n| n > 0)
                        .or_else(|| span.start_time_unix_nano.filter(|&n| n > 0)),
                );

                if !span.name.is_empty() && !span_attrs.contains_key("span.name") {
                    span_attrs.insert("span.name".to_string(), Value::String(span.name.clone()));
                }

                let fingerprint =
                    compute_fingerprint(&service_name, stack_trace.as_deref(), &message);

                accepted.push(TelemetryEvent {
                    time,
                    trace_id: truncate_chars(&span.trace_id, 32),
                    span_id: truncate_chars(&span.span_id, 16),
                    service_name,
                    severity,
                    fingerprint,
                    message,
                    stack_trace,
                    duration_ms,
                    attributes: Value::Object(span_attrs),
                });
            }
        }
    }

    (accepted, filtered)
}

fn classify_log_severity(
    severity_number: Option<i32>,
    severity_text: Option<&str>,
) -> Option<Severity> {
    if let Some(num) = severity_number {
        if num >= 21 {
            return Some(Severity::Fatal);
        }
        if (17..=20).contains(&num) {
            return Some(Severity::Error);
        }
    }

    if let Some(text) = severity_text {
        let upper = text.trim().to_ascii_uppercase();
        if is_fatal_label(&upper) {
            return Some(Severity::Fatal);
        }
        if upper.starts_with("ERROR") || upper.starts_with("ERR") {
            return Some(Severity::Error);
        }
    }

    None
}

fn is_fatal_label(label: &str) -> bool {
    let upper = label.trim().to_ascii_uppercase();
    upper.starts_with("FATAL")
        || upper.starts_with("CRITICAL")
        || upper.starts_with("EMERGENCY")
        || upper.starts_with("ALERT")
}

fn is_status_error(status: &SpanStatus) -> bool {
    match &status.code {
        Some(Value::Number(n)) => n.as_i64() == Some(2),
        Some(Value::String(s)) => {
            let upper = s.trim().to_ascii_uppercase();
            upper == "STATUS_CODE_ERROR" || upper == "ERROR"
        }
        _ => false,
    }
}

fn is_attr_error(attrs: &Map<String, Value>) -> bool {
    if let Some(Value::String(s)) = attrs.get("otel.status_code") {
        if s.trim().eq_ignore_ascii_case("ERROR") {
            return true;
        }
    }
    match attrs.get("error") {
        Some(Value::Bool(true)) => true,
        Some(Value::String(s)) => s.trim().eq_ignore_ascii_case("true"),
        _ => false,
    }
}

struct ExceptionInfo {
    exc_type: Option<String>,
    message: Option<String>,
    stack_trace: Option<String>,
}

impl ExceptionInfo {
    fn formatted_message(&self) -> Option<String> {
        match (&self.exc_type, &self.message) {
            (Some(ty), Some(msg)) if !ty.is_empty() && !msg.is_empty() => {
                Some(format!("{ty}: {msg}"))
            }
            (_, Some(msg)) if !msg.is_empty() => Some(msg.clone()),
            (Some(ty), _) if !ty.is_empty() => Some(ty.clone()),
            _ => None,
        }
    }
}

fn extract_exception_from_events(events: &[SpanEvent]) -> Option<ExceptionInfo> {
    let mut fallback: Option<ExceptionInfo> = None;

    for event in events {
        let attrs = attrs_to_map(&event.attributes);
        let exc_type = get_nonempty_str(&attrs, "exception.type");
        let message = get_nonempty_str(&attrs, "exception.message");
        let stack_trace = extract_stack_trace(&attrs);

        let is_exception_event = event.name.eq_ignore_ascii_case("exception")
            || stack_trace.is_some()
            || message.is_some()
            || exc_type.is_some();

        if !is_exception_event {
            continue;
        }

        let info = ExceptionInfo {
            exc_type,
            message,
            stack_trace,
        };

        if event.name.eq_ignore_ascii_case("exception") {
            return Some(info);
        }
        if fallback.is_none() {
            fallback = Some(info);
        }
    }

    fallback
}

fn attrs_to_map(kvs: &[KeyValue]) -> Map<String, Value> {
    let mut map = Map::new();
    for kv in kvs {
        if kv.key.is_empty() {
            continue;
        }
        let val = kv
            .value
            .as_ref()
            .map(AnyValue::to_json_value)
            .unwrap_or(Value::Null);
        map.insert(kv.key.clone(), val);
    }
    map
}

fn extract_service_name(resource_attrs: &Map<String, Value>, item_attrs: &Map<String, Value>) -> String {
    let raw = get_nonempty_str(resource_attrs, "service.name")
        .or_else(|| get_nonempty_str(item_attrs, "service.name"))
        .unwrap_or_else(|| "unknown-service".to_string());
    truncate_chars(&raw, 128)
}

fn extract_stack_trace(attrs: &Map<String, Value>) -> Option<String> {
    const KEYS: [&str; 4] = [
        "exception.stacktrace",
        "stack_trace",
        "stacktrace",
        "error.stack",
    ];
    for key in KEYS {
        if let Some(val) = get_nonempty_str(attrs, key) {
            return Some(val);
        }
    }
    None
}

fn get_nonempty_str(map: &Map<String, Value>, key: &str) -> Option<String> {
    match map.get(key) {
        Some(Value::String(s)) => {
            let trimmed = s.trim();
            if trimmed.is_empty() {
                None
            } else {
                Some(s.clone())
            }
        }
        _ => None,
    }
}

fn get_f64(map: &Map<String, Value>, key: &str) -> Option<f64> {
    match map.get(key) {
        Some(Value::Number(n)) => n.as_f64(),
        Some(Value::String(s)) => s.trim().parse::<f64>().ok(),
        _ => None,
    }
}

fn nanos_to_datetime(nanos: Option<u64>) -> DateTime<Utc> {
    match nanos {
        Some(ns) if ns > 0 => match i64::try_from(ns) {
            Ok(signed_ns) => DateTime::from_timestamp_nanos(signed_ns),
            Err(_) => Utc::now(),
        },
        _ => Utc::now(),
    }
}

// ============================================================================
// Deterministic Fingerprinting & Normalization
// ============================================================================

pub fn compute_fingerprint(
    service_name: &str,
    stack_trace: Option<&str>,
    fallback_message: &str,
) -> String {
    let normalized = normalize_top_stack_frame(stack_trace, fallback_message);
    let mut input = String::with_capacity(service_name.len() + 1 + normalized.len());
    input.push_str(service_name);
    input.push('\0');
    input.push_str(&normalized);
    let hash = xxh3_64(input.as_bytes());
    format!("{hash:016x}")
}

fn normalize_top_stack_frame(stack_trace: Option<&str>, fallback_message: &str) -> String {
    let raw_line = stack_trace
        .and_then(|st| {
            let lines: Vec<&str> = st
                .lines()
                .map(str::trim)
                .filter(|line| !line.is_empty())
                .collect();
            lines
                .iter()
                .copied()
                .find(|line| looks_like_stack_frame(line))
                .or_else(|| lines.first().copied())
                .map(str::to_string)
        })
        .unwrap_or_else(|| fallback_message.trim().to_string());

    normalize_dynamic_tokens(&raw_line)
}

fn looks_like_stack_frame(line: &str) -> bool {
    line.starts_with("at ")
        || line.starts_with("File ")
        || line.starts_with('#')
        || line.starts_with("in ")
        || [
            ".rs:", ".py", ".js:", ".ts:", ".go:", ".java:", ".php:", ".rb:",
        ]
        .iter()
        .any(|marker| line.contains(marker))
}

fn normalize_dynamic_tokens(input: &str) -> String {
    let mut out = String::with_capacity(input.len());
    let mut first = true;

    for token in input.split_whitespace() {
        if !first {
            out.push(' ');
        }
        first = false;
        out.push_str(&replace_hex_and_uuid_substrings(token));
    }

    out
}

fn replace_hex_and_uuid_substrings(token: &str) -> String {
    let bytes = token.as_bytes();
    let mut out = String::with_capacity(token.len());
    let mut i = 0;

    while i < bytes.len() {
        // Check UUID pattern: 8-4-4-4-12 hex chars at a non-alphanumeric boundary
        if i + 36 <= bytes.len() && is_uuid_at(&bytes[i..i + 36]) {
            let prev_ok = i == 0 || !bytes[i - 1].is_ascii_alphanumeric();
            let next_ok = i + 36 == bytes.len() || !bytes[i + 36].is_ascii_alphanumeric();
            if prev_ok && next_ok {
                out.push_str("<UUID>");
                i += 36;
                continue;
            }
        }

        // Check 0x[0-9a-fA-F]+ hex pointer pattern
        if i + 2 < bytes.len()
            && bytes[i] == b'0'
            && (bytes[i + 1] == b'x' || bytes[i + 1] == b'X')
            && bytes[i + 2].is_ascii_hexdigit()
        {
            let prev_ok = i == 0 || !bytes[i - 1].is_ascii_alphanumeric();
            if prev_ok {
                let mut end = i + 2;
                while end < bytes.len() && bytes[end].is_ascii_hexdigit() {
                    end += 1;
                }
                out.push_str("0x<HEX>");
                i = end;
                continue;
            }
        }

        // Advance by one valid UTF-8 char
        let ch = token[i..].chars().next().unwrap();
        out.push(ch);
        i += ch.len_utf8();
    }

    out
}

fn is_uuid_at(slice: &[u8]) -> bool {
    if slice.len() != 36 {
        return false;
    }
    for (idx, &b) in slice.iter().enumerate() {
        match idx {
            8 | 13 | 18 | 23 => {
                if b != b'-' {
                    return false;
                }
            }
            _ => {
                if !b.is_ascii_hexdigit() {
                    return false;
                }
            }
        }
    }
    true
}

pub fn truncate_chars(s: &str, max_chars: usize) -> String {
    if s.chars().count() <= max_chars {
        return s.to_string();
    }
    s.chars().take(max_chars).collect()
}
