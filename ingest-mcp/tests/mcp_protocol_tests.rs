use std::sync::{Arc, Mutex};

use serde_json::{Value, json};

use ingest_mcp::mcp::protocol::{
    INVALID_PARAMS, JsonRpcRequest, MCP_PROTOCOL_VERSION, METHOD_NOT_FOUND, RATE_LIMITED,
};
use ingest_mcp::mcp::rate_limit::{RateLimitDecision, RateLimiter};
use ingest_mcp::mcp::server::{HandleOutcome, McpServer};
use ingest_mcp::mcp::store::{
    CommitDiffRecord, EpisodeFilter, IncidentEpisodeRecord, McpStore, PostmortemMatchRecord,
    TraceEventRecord,
};

#[derive(Default)]
struct MockStore {
    fail: bool,
    last_episode_filter: Mutex<Option<EpisodeFilter>>,
    last_commit_query: Mutex<Option<(String, i64)>>,
    last_search_query: Mutex<Option<(String, i64)>>,
}

impl McpStore for MockStore {
    async fn list_incident_episodes(
        &self,
        filter: EpisodeFilter,
    ) -> Result<Vec<IncidentEpisodeRecord>, String> {
        *self.last_episode_filter.lock().unwrap() = Some(filter);
        if self.fail {
            return Err("postgres timeout".to_string());
        }
        Ok(vec![IncidentEpisodeRecord {
            id: "11111111-1111-1111-1111-111111111111".to_string(),
            service_name: "checkout-api".to_string(),
            fingerprint: "deadbeefcafebabe".to_string(),
            status: "open".to_string(),
            title: "DB pool exhausted".to_string(),
            occurrence_count: 42,
            first_seen_at: "2026-12-14T18:00:00Z".to_string(),
            last_seen_at: "2026-12-14T18:05:00Z".to_string(),
            suspected_commit: None,
            root_cause_report: None,
            mitigation_pr_url: None,
            tokens_consumed: 0,
        }])
    }

    async fn inspect_trace_waterfall(
        &self,
        trace_id: &str,
    ) -> Result<Vec<TraceEventRecord>, String> {
        if self.fail {
            return Err("postgres timeout".to_string());
        }
        Ok(vec![TraceEventRecord {
            time: "2026-12-14T18:01:00Z".to_string(),
            trace_id: trace_id.to_string(),
            span_id: "0123456789abcdef".to_string(),
            service_name: "checkout-api".to_string(),
            severity: "ERROR".to_string(),
            fingerprint: "deadbeefcafebabe".to_string(),
            message: "pool exhausted".to_string(),
            stack_trace: Some("at Pool.acquire (/app/db.ts:42)".to_string()),
            duration_ms: Some(250.0),
            attributes: json!({"db.system": "postgresql"}),
        }])
    }

    async fn find_suspect_commits(
        &self,
        service_name: &str,
        since_minutes: i64,
    ) -> Result<Vec<CommitDiffRecord>, String> {
        *self.last_commit_query.lock().unwrap() = Some((service_name.to_string(), since_minutes));
        if self.fail {
            return Err("postgres timeout".to_string());
        }
        Ok(vec![CommitDiffRecord {
            sha: "abc1234".to_string(),
            repo: "acme/checkout-api".to_string(),
            author: "alice".to_string(),
            message: "adjust pool size".to_string(),
            changed_files: vec!["src/db.ts".to_string()],
            diff_summary: "- max: 20\n+ max: 2".to_string(),
            committed_at: "2026-12-14T17:50:00Z".to_string(),
        }])
    }

    async fn search_similar_incidents(
        &self,
        query_text: &str,
        limit: i64,
    ) -> Result<Vec<PostmortemMatchRecord>, String> {
        *self.last_search_query.lock().unwrap() = Some((query_text.to_string(), limit));
        if self.fail {
            return Err("postgres timeout".to_string());
        }
        Ok(vec![PostmortemMatchRecord {
            id: "22222222-2222-2222-2222-222222222222".to_string(),
            episode_id: None,
            service_name: "checkout-api".to_string(),
            title: "Pool saturation under burst".to_string(),
            symptoms: "Timeouts acquiring pg client".to_string(),
            root_cause: "Connection limit lowered".to_string(),
            resolution: "Restored max connections to 20".to_string(),
            created_at: "2026-12-01T10:00:00Z".to_string(),
            rank: 0.75,
        }])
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

struct DenyLimiter;

impl RateLimiter for DenyLimiter {
    async fn check(&self, _client_id: &str) -> Result<RateLimitDecision, String> {
        Ok(RateLimitDecision {
            allowed: false,
            remaining: 0,
            retry_after_ms: 1500,
        })
    }
}

fn rpc(id: Option<Value>, method: &str, params: Option<Value>) -> JsonRpcRequest {
    JsonRpcRequest {
        jsonrpc: "2.0".to_string(),
        id,
        method: method.to_string(),
        params,
    }
}

#[tokio::test]
async fn lifecycle_and_tools_list_return_expected_metadata() {
    let server = McpServer::new(MockStore::default(), AllowAllLimiter);

    match server
        .handle_request("c1", rpc(Some(json!(1)), "initialize", Some(json!({}))))
        .await
    {
        HandleOutcome::Response(resp) => {
            let res = resp.result.unwrap();
            assert_eq!(res["protocolVersion"], MCP_PROTOCOL_VERSION);
            assert_eq!(res["serverInfo"]["name"], "incident-mcp");
        }
        other => panic!("unexpected outcome: {other:?}"),
    }

    match server
        .handle_request("c1", rpc(None, "notifications/initialized", None))
        .await
    {
        HandleOutcome::Notification => {}
        other => panic!("expected notification, got: {other:?}"),
    }

    match server
        .handle_request("c1", rpc(Some(json!(2)), "ping", None))
        .await
    {
        HandleOutcome::Response(resp) => assert_eq!(resp.result, Some(json!({}))),
        other => panic!("unexpected outcome: {other:?}"),
    }

    match server
        .handle_request("c1", rpc(Some(json!(3)), "tools/list", None))
        .await
    {
        HandleOutcome::Response(resp) => {
            let tools = resp.result.unwrap()["tools"].as_array().unwrap().clone();
            let names: Vec<&str> = tools.iter().map(|t| t["name"].as_str().unwrap()).collect();
            assert_eq!(
                names,
                vec![
                    "list_incident_episodes",
                    "inspect_trace_waterfall",
                    "find_suspect_commits",
                    "search_similar_incidents",
                ]
            );
        }
        other => panic!("unexpected outcome: {other:?}"),
    }
}

#[tokio::test]
async fn all_four_tools_execute_clamp_and_validate_params() {
    let store = Arc::new(MockStore::default());
    let server = McpServer::new(MockStoreRef(Arc::clone(&store)), AllowAllLimiter);

    // 1. list_incident_episodes with clamping above 100
    let out = server
        .handle_request(
            "c1",
            rpc(
                Some(json!(10)),
                "tools/call",
                Some(json!({
                    "name": "list_incident_episodes",
                    "arguments": {"status": "open", "service_name": "checkout-api", "limit": 999}
                })),
            ),
        )
        .await;
    let HandleOutcome::Response(resp) = out else {
        panic!("expected response");
    };
    let result = resp.result.unwrap();
    assert_eq!(result["isError"], false);
    assert!(
        result["content"][0]["text"]
            .as_str()
            .unwrap()
            .contains("DB pool exhausted")
    );
    assert_eq!(
        *store.last_episode_filter.lock().unwrap(),
        Some(EpisodeFilter {
            status: Some("open".to_string()),
            service_name: Some("checkout-api".to_string()),
            limit: 100,
        })
    );

    // 2. inspect_trace_waterfall
    let out = server
        .handle_request(
            "c1",
            rpc(
                Some(json!(11)),
                "tools/call",
                Some(json!({
                    "name": "inspect_trace_waterfall",
                    "arguments": {"trace_id": "trace-xyz"}
                })),
            ),
        )
        .await;
    let HandleOutcome::Response(resp) = out else {
        panic!("expected response");
    };
    let result = resp.result.unwrap();
    assert_eq!(result["isError"], false);
    assert!(
        result["content"][0]["text"]
            .as_str()
            .unwrap()
            .contains("trace-xyz")
    );

    // 3. find_suspect_commits with clamping below 1
    let out = server
        .handle_request(
            "c1",
            rpc(
                Some(json!(12)),
                "tools/call",
                Some(json!({
                    "name": "find_suspect_commits",
                    "arguments": {"service_name": "checkout-api", "since_minutes": -5}
                })),
            ),
        )
        .await;
    let HandleOutcome::Response(resp) = out else {
        panic!("expected response");
    };
    assert_eq!(resp.result.unwrap()["isError"], false);
    assert_eq!(
        *store.last_commit_query.lock().unwrap(),
        Some(("checkout-api".to_string(), 1))
    );

    // 4. search_similar_incidents with default limit 5
    let out = server
        .handle_request(
            "c1",
            rpc(
                Some(json!(13)),
                "tools/call",
                Some(json!({
                    "name": "search_similar_incidents",
                    "arguments": {"query_text": "connection pool"}
                })),
            ),
        )
        .await;
    let HandleOutcome::Response(resp) = out else {
        panic!("expected response");
    };
    assert_eq!(resp.result.unwrap()["isError"], false);
    assert_eq!(
        *store.last_search_query.lock().unwrap(),
        Some(("connection pool".to_string(), 5))
    );

    // Missing required parameter -> INVALID_PARAMS
    let out = server
        .handle_request(
            "c1",
            rpc(
                Some(json!(14)),
                "tools/call",
                Some(json!({"name": "inspect_trace_waterfall", "arguments": {}})),
            ),
        )
        .await;
    let HandleOutcome::Response(resp) = out else {
        panic!("expected response");
    };
    assert_eq!(resp.error.unwrap().code, INVALID_PARAMS);

    // Unknown tool -> INVALID_PARAMS
    let out = server
        .handle_request(
            "c1",
            rpc(
                Some(json!(15)),
                "tools/call",
                Some(json!({"name": "nonexistent_tool", "arguments": {}})),
            ),
        )
        .await;
    let HandleOutcome::Response(resp) = out else {
        panic!("expected response");
    };
    assert_eq!(resp.error.unwrap().code, INVALID_PARAMS);

    // Unknown method -> METHOD_NOT_FOUND
    let out = server
        .handle_request("c1", rpc(Some(json!(16)), "resources/list", None))
        .await;
    let HandleOutcome::Response(resp) = out else {
        panic!("expected response");
    };
    assert_eq!(resp.error.unwrap().code, METHOD_NOT_FOUND);
}

#[tokio::test]
async fn store_errors_and_rate_limiter_denials_are_surfaced_cleanly() {
    let failing_server = McpServer::new(
        MockStore {
            fail: true,
            ..Default::default()
        },
        AllowAllLimiter,
    );

    let out = failing_server
        .handle_request(
            "c1",
            rpc(
                Some(json!(20)),
                "tools/call",
                Some(json!({
                    "name": "list_incident_episodes",
                    "arguments": {}
                })),
            ),
        )
        .await;
    let HandleOutcome::Response(resp) = out else {
        panic!("expected response");
    };
    let result = resp.result.unwrap();
    assert_eq!(result["isError"], true);
    assert!(
        result["content"][0]["text"]
            .as_str()
            .unwrap()
            .contains("postgres timeout")
    );

    let limited_server = McpServer::new(MockStore::default(), DenyLimiter);
    let out = limited_server
        .handle_request("noisy-agent", rpc(Some(json!(21)), "tools/list", None))
        .await;
    let HandleOutcome::RateLimited(resp, retry_after_ms) = out else {
        panic!("expected rate limited outcome");
    };
    assert_eq!(retry_after_ms, 1500);
    let err = resp.error.unwrap();
    assert_eq!(err.code, RATE_LIMITED);
    assert_eq!(err.data.unwrap()["retry_after_ms"], 1500);
}

struct MockStoreRef(Arc<MockStore>);

impl McpStore for MockStoreRef {
    async fn list_incident_episodes(
        &self,
        filter: EpisodeFilter,
    ) -> Result<Vec<IncidentEpisodeRecord>, String> {
        self.0.list_incident_episodes(filter).await
    }

    async fn inspect_trace_waterfall(
        &self,
        trace_id: &str,
    ) -> Result<Vec<TraceEventRecord>, String> {
        self.0.inspect_trace_waterfall(trace_id).await
    }

    async fn find_suspect_commits(
        &self,
        service_name: &str,
        since_minutes: i64,
    ) -> Result<Vec<CommitDiffRecord>, String> {
        self.0
            .find_suspect_commits(service_name, since_minutes)
            .await
    }

    async fn search_similar_incidents(
        &self,
        query_text: &str,
        limit: i64,
    ) -> Result<Vec<PostmortemMatchRecord>, String> {
        self.0.search_similar_incidents(query_text, limit).await
    }
}
