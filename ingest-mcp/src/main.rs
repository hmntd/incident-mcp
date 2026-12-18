use std::sync::Arc;

use tokio::sync::watch;
use tracing_subscriber::EnvFilter;

use ingest_mcp::config::Config;
use ingest_mcp::grpc;
use ingest_mcp::http;
use ingest_mcp::infra;
use ingest_mcp::mcp::rate_limit::RedisTokenBucketLimiter;
use ingest_mcp::mcp::server::McpServer;
use ingest_mcp::mcp::store::PgMcpStore;
use ingest_mcp::mcp::{sse, stdio};
use ingest_mcp::stream::{self, IngestionWorker, PgTelemetryRepository, RedisAnomalyPublisher};

#[tokio::main]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    dotenvy::dotenv().ok();

    let stdio_mode = std::env::args().any(|arg| arg == "--stdio");
    init_tracing(stdio_mode);

    let cfg = Config::from_env()?;
    let pg_pool = infra::connect_postgres(&cfg.database_url, cfg.pg_max_connections).await?;
    let redis_client = infra::create_redis_client(&cfg.redis_url).await?;

    let mcp_server = Arc::new(McpServer::new(
        PgMcpStore::new(pg_pool.clone()),
        RedisTokenBucketLimiter::new(
            redis_client.clone(),
            cfg.mcp_rate_limit_capacity,
            cfg.mcp_rate_limit_refill_per_sec,
        ),
    ));

    if stdio_mode {
        tracing::info!("MCP server starting in stdio mode");
        stdio::run_stdio_default(mcp_server).await?;
        return Ok(());
    }

    let (sender, receiver) = stream::channel(cfg.channel_capacity);
    let worker = IngestionWorker::new(
        PgTelemetryRepository::new(pg_pool),
        RedisAnomalyPublisher::new(redis_client),
    );
    let worker_handle = tokio::spawn(worker.run(receiver));

    let otlp_grpc_listener = tokio::net::TcpListener::bind(&cfg.otlp_grpc_bind_addr).await?;
    let otlp_listener = tokio::net::TcpListener::bind(&cfg.otlp_bind_addr).await?;
    let mcp_listener = tokio::net::TcpListener::bind(&cfg.mcp_bind_addr).await?;

    tracing::info!(
        bind_addr = %cfg.otlp_grpc_bind_addr,
        auth_enabled = cfg.otlp_auth_token.is_some(),
        "OTLP gRPC ingestor listening"
    );
    tracing::info!(
        bind_addr = %cfg.otlp_bind_addr,
        auth_enabled = cfg.otlp_auth_token.is_some(),
        "OTLP HTTP ingestor listening"
    );
    tracing::info!(
        bind_addr = %cfg.mcp_bind_addr,
        auth_enabled = cfg.mcp_auth_token.is_some(),
        "MCP SSE server listening"
    );

    let (shutdown_tx, _) = watch::channel(false);
    tokio::spawn(shutdown_signal(shutdown_tx.clone()));

    let mut otlp_shutdown = shutdown_tx.subscribe();
    let grpc_shutdown = shutdown_tx.subscribe();
    let mut mcp_shutdown = shutdown_tx.subscribe();

    let otlp_serve = axum::serve(
        otlp_listener,
        http::build_router_with_auth(sender.clone(), cfg.otlp_auth_token.clone()),
    )
    .with_graceful_shutdown(async move {
        let _ = otlp_shutdown.changed().await;
    });

    let grpc_serve = grpc::serve_grpc_with_auth(
        otlp_grpc_listener,
        sender,
        cfg.otlp_auth_token,
        grpc_shutdown,
    );

    let mcp_serve = axum::serve(
        mcp_listener,
        sse::build_router_with_auth(mcp_server, cfg.mcp_auth_token),
    )
    .with_graceful_shutdown(async move {
        let _ = mcp_shutdown.changed().await;
    });

    tokio::try_join!(
        async { otlp_serve.await.map_err(Box::<dyn std::error::Error>::from) },
        async { grpc_serve.await.map_err(Box::<dyn std::error::Error>::from) },
        async { mcp_serve.await.map_err(Box::<dyn std::error::Error>::from) },
    )?;

    if let Err(err) = worker_handle.await {
        tracing::error!(error = %err, "ingestion worker task panicked");
    }

    Ok(())
}

fn init_tracing(stdio_mode: bool) {
    let env_filter =
        EnvFilter::try_from_default_env().unwrap_or_else(|_| EnvFilter::new("ingest_mcp=info"));
    if stdio_mode {
        tracing_subscriber::fmt()
            .with_env_filter(env_filter)
            .with_writer(std::io::stderr)
            .init();
    } else {
        tracing_subscriber::fmt().with_env_filter(env_filter).init();
    }
}

async fn shutdown_signal(shutdown_tx: watch::Sender<bool>) {
    if let Err(err) = tokio::signal::ctrl_c().await {
        tracing::error!(error = %err, "failed to listen for shutdown signal");
    }
    tracing::info!("shutdown signal received, draining servers and queue");
    let _ = shutdown_tx.send(true);
}
