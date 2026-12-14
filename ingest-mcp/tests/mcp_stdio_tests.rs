use std::io::Cursor;
use std::sync::Arc;

use serde_json::Value;

use ingest_mcp::mcp::protocol::{MCP_PROTOCOL_VERSION, PARSE_ERROR};
use ingest_mcp::mcp::rate_limit::{RateLimitDecision, RateLimiter};
use ingest_mcp::mcp::server::McpServer;
use ingest_mcp::mcp::stdio;
use ingest_mcp::mcp::store::{
    CommitDiffRecord, EpisodeFilter, IncidentEpisodeRecord, McpStore, PostmortemMatchRecord,
    TraceEventRecord,
};

struct StubStore;

impl McpStore for StubStore {
    async fn list_incident_episodes(
        &self,
        _filter: EpisodeFilter,
    ) -> Result<Vec<IncidentEpisodeRecord>, String> {
        Ok(vec![IncidentEpisodeRecord {
            id: "11111111-1111-1111-1111-111111111111".to_string(),
            service_name: "orders-api".to_string(),
            fingerprint: "cafebabe12345678".to_string(),
            status: "open".to_string(),
            title: "Redis timeout".to_string(),
            occurrence_count: 3,
            first_seen_at: "2026-12-14T18:00:00Z".to_string(),
            last_seen_at: "2026-12-14T18:02:00Z".to_string(),
            suspected_commit: None,
            root_cause_report: None,
            mitigation_pr_url: None,
            tokens_consumed: 0,
        }])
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

struct AllowLimiter;

impl RateLimiter for AllowLimiter {
    async fn check(&self, _client_id: &str) -> Result<RateLimitDecision, String> {
        Ok(RateLimitDecision {
            allowed: true,
            remaining: 60,
            retry_after_ms: 0,
        })
    }
}

#[tokio::test]
async fn stdio_processes_json_rpc_lines_and_skips_notifications() {
    let input = concat!(
        r#"{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}"#,
        "\n",
        r#"{"jsonrpc":"2.0","method":"notifications/initialized"}"#,
        "\n",
        "\n",
        r#"{"jsonrpc":"2.0","id":2,"method":"tools/list"}"#,
        "\n",
        r#"{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_incident_episodes","arguments":{"status":"open"}}}"#,
        "\n",
        "{broken json\n"
    );

    let server = Arc::new(McpServer::new(StubStore, AllowLimiter));
    let reader = Cursor::new(input.as_bytes());
    let mut output = Vec::new();

    stdio::run_stdio(server, reader, &mut output)
        .await
        .expect("stdio loop completes cleanly");

    let text = String::from_utf8(output).unwrap();
    let lines: Vec<&str> = text.lines().collect();
    assert_eq!(lines.len(), 4);

    let r1: Value = serde_json::from_str(lines[0]).unwrap();
    assert_eq!(r1["id"], 1);
    assert_eq!(r1["result"]["protocolVersion"], MCP_PROTOCOL_VERSION);

    let r2: Value = serde_json::from_str(lines[1]).unwrap();
    assert_eq!(r2["id"], 2);
    assert_eq!(r2["result"]["tools"].as_array().unwrap().len(), 4);

    let r3: Value = serde_json::from_str(lines[2]).unwrap();
    assert_eq!(r3["id"], 3);
    assert_eq!(r3["result"]["isError"], false);
    assert!(
        r3["result"]["content"][0]["text"]
            .as_str()
            .unwrap()
            .contains("orders-api")
    );

    let r4: Value = serde_json::from_str(lines[3]).unwrap();
    assert_eq!(r4["id"], Value::Null);
    assert_eq!(r4["error"]["code"], PARSE_ERROR);
}
