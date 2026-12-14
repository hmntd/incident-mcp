use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

pub const JSONRPC_VERSION: &str = "2.0";
pub const MCP_PROTOCOL_VERSION: &str = "2024-11-05";

pub const PARSE_ERROR: i32 = -32700;
pub const INVALID_REQUEST: i32 = -32600;
pub const METHOD_NOT_FOUND: i32 = -32601;
pub const INVALID_PARAMS: i32 = -32602;
pub const INTERNAL_ERROR: i32 = -32603;
pub const RATE_LIMITED: i32 = -32029;

#[derive(Debug, Clone, Deserialize)]
pub struct JsonRpcRequest {
    pub jsonrpc: String,
    #[serde(default)]
    pub id: Option<Value>,
    pub method: String,
    #[serde(default)]
    pub params: Option<Value>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct JsonRpcResponse {
    pub jsonrpc: String,
    pub id: Value,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub result: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub error: Option<JsonRpcError>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct JsonRpcError {
    pub code: i32,
    pub message: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub data: Option<Value>,
}

impl JsonRpcResponse {
    pub fn ok(id: Value, result: Value) -> Self {
        Self {
            jsonrpc: JSONRPC_VERSION.to_string(),
            id,
            result: Some(result),
            error: None,
        }
    }

    pub fn err(
        id: Value,
        code: i32,
        message: impl Into<String>,
        data: Option<Value>,
    ) -> Self {
        Self {
            jsonrpc: JSONRPC_VERSION.to_string(),
            id,
            result: None,
            error: Some(JsonRpcError {
                code,
                message: message.into(),
                data,
            }),
        }
    }
}

pub fn tool_definitions() -> Value {
    json!([
        {
            "name": "list_incident_episodes",
            "description": "Returns active or recent incident episodes from incident_episodes, optionally filtered by status and/or service_name.",
            "inputSchema": {
                "type": "object",
                "properties": {
                    "status": {
                        "type": "string",
                        "description": "Filter by episode status (open, triaging, mitigated, resolved)."
                    },
                    "service_name": {
                        "type": "string",
                        "description": "Filter by exact service name."
                    },
                    "limit": {
                        "type": "integer",
                        "description": "Maximum number of episodes to return (default 20, max 100).",
                        "minimum": 1,
                        "maximum": 100
                    }
                }
            }
        },
        {
            "name": "inspect_trace_waterfall",
            "description": "Returns chronologically ordered spans and error logs from telemetry_events for a given trace_id.",
            "inputSchema": {
                "type": "object",
                "properties": {
                    "trace_id": {
                        "type": "string",
                        "description": "OpenTelemetry trace identifier to inspect."
                    }
                },
                "required": ["trace_id"]
            }
        },
        {
            "name": "find_suspect_commits",
            "description": "Queries commit_diffs around the incident window for commits touching or mentioning a service.",
            "inputSchema": {
                "type": "object",
                "properties": {
                    "service_name": {
                        "type": "string",
                        "description": "Service name to correlate against repo, message, changed_files, and diff_summary."
                    },
                    "since_minutes": {
                        "type": "integer",
                        "description": "Lookback window in minutes (default 120, max 43200).",
                        "minimum": 1,
                        "maximum": 43200
                    }
                },
                "required": ["service_name"]
            }
        },
        {
            "name": "search_similar_incidents",
            "description": "Runs PostgreSQL full-text search (ts_rank) across historical postmortems matching query_text.",
            "inputSchema": {
                "type": "object",
                "properties": {
                    "query_text": {
                        "type": "string",
                        "description": "Natural-language search query describing symptoms, stack frames, or error messages."
                    },
                    "limit": {
                        "type": "integer",
                        "description": "Maximum number of postmortems to return (default 5, max 50).",
                        "minimum": 1,
                        "maximum": 50
                    }
                },
                "required": ["query_text"]
            }
        }
    ])
}

pub fn tool_text_result(payload: &Value, is_error: bool) -> Value {
    let text = serde_json::to_string_pretty(payload).unwrap_or_else(|_| payload.to_string());
    json!({
        "content": [
            {
                "type": "text",
                "text": text,
            }
        ],
        "isError": is_error,
    })
}
