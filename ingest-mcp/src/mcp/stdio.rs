use std::sync::Arc;

use serde_json::Value;
use tokio::io::{AsyncBufRead, AsyncBufReadExt, AsyncWrite, AsyncWriteExt, BufReader};

use crate::mcp::protocol::{JsonRpcRequest, JsonRpcResponse, PARSE_ERROR};
use crate::mcp::rate_limit::RateLimiter;
use crate::mcp::server::{HandleOutcome, McpServer};
use crate::mcp::store::McpStore;

pub async fn run_stdio_default<S, L>(server: Arc<McpServer<S, L>>) -> std::io::Result<()>
where
    S: McpStore,
    L: RateLimiter,
{
    let stdin = BufReader::new(tokio::io::stdin());
    let stdout = tokio::io::stdout();
    run_stdio(server, stdin, stdout).await
}

pub async fn run_stdio<S, L, R, W>(
    server: Arc<McpServer<S, L>>,
    mut reader: R,
    mut writer: W,
) -> std::io::Result<()>
where
    S: McpStore,
    L: RateLimiter,
    R: AsyncBufRead + Unpin,
    W: AsyncWrite + Unpin,
{
    let mut line = String::new();
    loop {
        line.clear();
        let bytes_read = reader.read_line(&mut line).await?;
        if bytes_read == 0 {
            break;
        }

        let trimmed = line.trim();
        if trimmed.is_empty() {
            continue;
        }

        let response = match serde_json::from_str::<JsonRpcRequest>(trimmed) {
            Ok(req) => match server.handle_request("stdio", req).await {
                HandleOutcome::Response(resp) | HandleOutcome::RateLimited(resp, _) => Some(resp),
                HandleOutcome::Notification => None,
            },
            Err(err) => Some(JsonRpcResponse::err(
                Value::Null,
                PARSE_ERROR,
                format!("Invalid JSON-RPC payload: {err}"),
                None,
            )),
        };

        if let Some(resp) = response {
            let encoded = serde_json::to_string(&resp)
                .map_err(|err| std::io::Error::new(std::io::ErrorKind::InvalidData, err))?;
            writer.write_all(encoded.as_bytes()).await?;
            writer.write_all(b"\n").await?;
            writer.flush().await?;
        }
    }

    Ok(())
}
