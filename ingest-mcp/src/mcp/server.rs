use serde_json::{Map, Value, json};

use crate::mcp::protocol::{
    INTERNAL_ERROR, INVALID_PARAMS, INVALID_REQUEST, JSONRPC_VERSION, JsonRpcRequest,
    JsonRpcResponse, MCP_PROTOCOL_VERSION, METHOD_NOT_FOUND, RATE_LIMITED, tool_definitions,
    tool_text_result,
};
use crate::mcp::rate_limit::RateLimiter;
use crate::mcp::store::{EpisodeFilter, McpStore};

#[derive(Debug, Clone)]
pub enum HandleOutcome {
    Response(JsonRpcResponse),
    RateLimited(JsonRpcResponse, u64),
    Notification,
}

pub struct McpServer<S, L> {
    store: S,
    rate_limiter: L,
}

impl<S, L> McpServer<S, L>
where
    S: McpStore,
    L: RateLimiter,
{
    pub fn new(store: S, rate_limiter: L) -> Self {
        Self {
            store,
            rate_limiter,
        }
    }

    pub async fn handle_request(&self, client_id: &str, req: JsonRpcRequest) -> HandleOutcome {
        let Some(id) = req.id else {
            return HandleOutcome::Notification;
        };

        if req.jsonrpc != JSONRPC_VERSION {
            return HandleOutcome::Response(JsonRpcResponse::err(
                id,
                INVALID_REQUEST,
                "jsonrpc must be \"2.0\"",
                None,
            ));
        }

        match self.rate_limiter.check(client_id).await {
            Ok(decision) if !decision.allowed => {
                return HandleOutcome::RateLimited(
                    JsonRpcResponse::err(
                        id,
                        RATE_LIMITED,
                        "Rate limit exceeded",
                        Some(json!({ "retry_after_ms": decision.retry_after_ms })),
                    ),
                    decision.retry_after_ms,
                );
            }
            Ok(_) => {}
            Err(err) => {
                tracing::warn!(
                    error = %err,
                    client_id = %client_id,
                    "mcp rate limiter unavailable; failing open"
                );
            }
        }

        let response = match req.method.as_str() {
            "initialize" => JsonRpcResponse::ok(
                id,
                json!({
                    "protocolVersion": MCP_PROTOCOL_VERSION,
                    "capabilities": {
                        "tools": {}
                    },
                    "serverInfo": {
                        "name": "incident-mcp",
                        "version": env!("CARGO_PKG_VERSION"),
                    }
                }),
            ),
            "ping" => JsonRpcResponse::ok(id, json!({})),
            "tools/list" => JsonRpcResponse::ok(
                id,
                json!({
                    "tools": tool_definitions()
                }),
            ),
            "tools/call" => self.handle_tool_call(id, req.params).await,
            unknown => JsonRpcResponse::err(
                id,
                METHOD_NOT_FOUND,
                format!("Method not found: {unknown}"),
                None,
            ),
        };

        HandleOutcome::Response(response)
    }

    async fn handle_tool_call(&self, id: Value, params: Option<Value>) -> JsonRpcResponse {
        let Some(Value::Object(map)) = params else {
            return JsonRpcResponse::err(id, INVALID_PARAMS, "params must be an object", None);
        };

        let Some(name) = map.get("name").and_then(Value::as_str).map(str::trim) else {
            return JsonRpcResponse::err(id, INVALID_PARAMS, "missing tool name", None);
        };

        let args = match map.get("arguments") {
            None | Some(Value::Null) => Map::new(),
            Some(Value::Object(obj)) => obj.clone(),
            Some(_) => {
                return JsonRpcResponse::err(
                    id,
                    INVALID_PARAMS,
                    "arguments must be an object",
                    None,
                );
            }
        };

        match name {
            "list_incident_episodes" => self.call_list_incident_episodes(id, &args).await,
            "inspect_trace_waterfall" => self.call_inspect_trace_waterfall(id, &args).await,
            "find_suspect_commits" => self.call_find_suspect_commits(id, &args).await,
            "search_similar_incidents" => self.call_search_similar_incidents(id, &args).await,
            unknown => JsonRpcResponse::err(
                id,
                INVALID_PARAMS,
                format!("Unknown tool: {unknown}"),
                None,
            ),
        }
    }

    async fn call_list_incident_episodes(
        &self,
        id: Value,
        args: &Map<String, Value>,
    ) -> JsonRpcResponse {
        let status = match optional_string(args, "status") {
            Ok(val) => val,
            Err(msg) => return JsonRpcResponse::err(id, INVALID_PARAMS, msg, None),
        };
        let service_name = match optional_string(args, "service_name") {
            Ok(val) => val,
            Err(msg) => return JsonRpcResponse::err(id, INVALID_PARAMS, msg, None),
        };
        let limit = match optional_clamped_i64(args, "limit", 20, 1, 100) {
            Ok(val) => val,
            Err(msg) => return JsonRpcResponse::err(id, INVALID_PARAMS, msg, None),
        };

        match self
            .store
            .list_incident_episodes(EpisodeFilter {
                status,
                service_name,
                limit,
            })
            .await
        {
            Ok(episodes) => JsonRpcResponse::ok(
                id,
                tool_text_result(&json!({ "episodes": episodes }), false),
            ),
            Err(err) => store_error_response(id, err),
        }
    }

    async fn call_inspect_trace_waterfall(
        &self,
        id: Value,
        args: &Map<String, Value>,
    ) -> JsonRpcResponse {
        let trace_id = match required_string(args, "trace_id") {
            Ok(val) => val,
            Err(msg) => return JsonRpcResponse::err(id, INVALID_PARAMS, msg, None),
        };

        match self.store.inspect_trace_waterfall(&trace_id).await {
            Ok(events) => JsonRpcResponse::ok(
                id,
                tool_text_result(
                    &json!({
                        "trace_id": trace_id,
                        "events": events,
                    }),
                    false,
                ),
            ),
            Err(err) => store_error_response(id, err),
        }
    }

    async fn call_find_suspect_commits(
        &self,
        id: Value,
        args: &Map<String, Value>,
    ) -> JsonRpcResponse {
        let service_name = match required_string(args, "service_name") {
            Ok(val) => val,
            Err(msg) => return JsonRpcResponse::err(id, INVALID_PARAMS, msg, None),
        };
        let since_minutes = match optional_clamped_i64(args, "since_minutes", 120, 1, 43_200) {
            Ok(val) => val,
            Err(msg) => return JsonRpcResponse::err(id, INVALID_PARAMS, msg, None),
        };

        match self
            .store
            .find_suspect_commits(&service_name, since_minutes)
            .await
        {
            Ok(commits) => JsonRpcResponse::ok(
                id,
                tool_text_result(
                    &json!({
                        "service_name": service_name,
                        "since_minutes": since_minutes,
                        "commits": commits,
                    }),
                    false,
                ),
            ),
            Err(err) => store_error_response(id, err),
        }
    }

    async fn call_search_similar_incidents(
        &self,
        id: Value,
        args: &Map<String, Value>,
    ) -> JsonRpcResponse {
        let query_text = match required_string(args, "query_text") {
            Ok(val) => val,
            Err(msg) => return JsonRpcResponse::err(id, INVALID_PARAMS, msg, None),
        };
        let limit = match optional_clamped_i64(args, "limit", 5, 1, 50) {
            Ok(val) => val,
            Err(msg) => return JsonRpcResponse::err(id, INVALID_PARAMS, msg, None),
        };

        match self.store.search_similar_incidents(&query_text, limit).await {
            Ok(postmortems) => JsonRpcResponse::ok(
                id,
                tool_text_result(
                    &json!({
                        "query_text": query_text,
                        "postmortems": postmortems,
                    }),
                    false,
                ),
            ),
            Err(err) => store_error_response(id, err),
        }
    }
}

fn store_error_response(id: Value, err: String) -> JsonRpcResponse {
    tracing::error!(error = %err, "mcp tool database query failed");
    let _ = INTERNAL_ERROR;
    JsonRpcResponse::ok(id, tool_text_result(&json!({ "error": err }), true))
}

fn required_string(args: &Map<String, Value>, key: &str) -> Result<String, String> {
    match args.get(key) {
        Some(Value::String(s)) => {
            let trimmed = s.trim();
            if trimmed.is_empty() {
                Err(format!("{key} must not be empty"))
            } else {
                Ok(trimmed.to_string())
            }
        }
        Some(_) => Err(format!("{key} must be a string")),
        None => Err(format!("missing required parameter: {key}")),
    }
}

fn optional_string(args: &Map<String, Value>, key: &str) -> Result<Option<String>, String> {
    match args.get(key) {
        None | Some(Value::Null) => Ok(None),
        Some(Value::String(s)) => {
            let trimmed = s.trim();
            if trimmed.is_empty() {
                Ok(None)
            } else {
                Ok(Some(trimmed.to_string()))
            }
        }
        Some(_) => Err(format!("{key} must be a string")),
    }
}

fn optional_clamped_i64(
    args: &Map<String, Value>,
    key: &str,
    default: i64,
    min: i64,
    max: i64,
) -> Result<i64, String> {
    match args.get(key) {
        None | Some(Value::Null) => Ok(default),
        Some(Value::Number(n)) => n
            .as_i64()
            .map(|v| v.clamp(min, max))
            .ok_or_else(|| format!("{key} must be an integer")),
        Some(_) => Err(format!("{key} must be an integer")),
    }
}
