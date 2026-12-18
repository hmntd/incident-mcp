use std::collections::HashMap;

use ingest_mcp::config::{Config, ConfigError};
use ingest_mcp::stream::DEFAULT_CHANNEL_CAPACITY;

fn lookup_from(pairs: &[(&str, &str)]) -> impl Fn(&str) -> Option<String> + use<> {
    let map: HashMap<String, String> = pairs
        .iter()
        .map(|(k, v)| ((*k).to_string(), (*v).to_string()))
        .collect();
    move |key| map.get(key).cloned()
}

#[test]
fn missing_required_vars_fail_fast() {
    let only_redis = lookup_from(&[("REDIS_URL", "redis://127.0.0.1:6379")]);
    assert_eq!(
        Config::from_lookup(only_redis),
        Err(ConfigError::MissingEnv("DATABASE_URL"))
    );

    let only_db = lookup_from(&[(
        "DATABASE_URL",
        "postgres://postgres:secret@127.0.0.1:5432/db",
    )]);
    assert_eq!(
        Config::from_lookup(only_db),
        Err(ConfigError::MissingEnv("REDIS_URL"))
    );

    let blank_db = lookup_from(&[
        ("DATABASE_URL", "   "),
        ("REDIS_URL", "redis://127.0.0.1:6379"),
    ]);
    assert_eq!(
        Config::from_lookup(blank_db),
        Err(ConfigError::MissingEnv("DATABASE_URL"))
    );
}

#[test]
fn minimal_env_populates_defaults() {
    let lookup = lookup_from(&[
        (
            "DATABASE_URL",
            "postgres://postgres:secret@127.0.0.1:5432/incident_mcp",
        ),
        ("REDIS_URL", "redis://127.0.0.1:6379"),
    ]);

    let cfg = Config::from_lookup(lookup).expect("valid minimal config");
    assert_eq!(
        cfg.database_url,
        "postgres://postgres:secret@127.0.0.1:5432/incident_mcp"
    );
    assert_eq!(cfg.redis_url, "redis://127.0.0.1:6379");
    assert_eq!(cfg.otlp_grpc_bind_addr, "0.0.0.0:4317");
    assert_eq!(cfg.otlp_bind_addr, "0.0.0.0:4318");
    assert_eq!(cfg.mcp_bind_addr, "0.0.0.0:4319");
    assert_eq!(cfg.pg_max_connections, 16);
    assert_eq!(cfg.channel_capacity, DEFAULT_CHANNEL_CAPACITY);
    assert_eq!(cfg.mcp_rate_limit_capacity, 60);
    assert_eq!(cfg.mcp_rate_limit_refill_per_sec, 1.0);
    assert_eq!(cfg.otlp_auth_token, None);
    assert_eq!(cfg.mcp_auth_token, None);
}

#[test]
fn custom_overrides_and_invalid_numeric_values() {
    let custom = lookup_from(&[
        (
            "DATABASE_URL",
            "postgres://postgres:secret@db:5432/incident_mcp",
        ),
        ("REDIS_URL", "redis://redis:6379"),
        ("OTLP_GRPC_BIND_ADDR", "127.0.0.1:5317"),
        ("OTLP_BIND_ADDR", "127.0.0.1:5318"),
        ("MCP_BIND_ADDR", "127.0.0.1:5319"),
        ("PG_MAX_CONNECTIONS", "32"),
        ("INGEST_CHANNEL_CAPACITY", "8192"),
        ("MCP_RATE_LIMIT_CAPACITY", "120"),
        ("MCP_RATE_LIMIT_REFILL_PER_SEC", "2.5"),
        ("OTLP_AUTH_TOKEN", "  otlp-sample-token "),
        ("MCP_AUTH_TOKEN", "mcp-sample-token"),
    ]);

    let cfg = Config::from_lookup(custom).expect("valid custom config");
    assert_eq!(cfg.otlp_grpc_bind_addr, "127.0.0.1:5317");
    assert_eq!(cfg.otlp_bind_addr, "127.0.0.1:5318");
    assert_eq!(cfg.mcp_bind_addr, "127.0.0.1:5319");
    assert_eq!(cfg.pg_max_connections, 32);
    assert_eq!(cfg.channel_capacity, 8192);
    assert_eq!(cfg.mcp_rate_limit_capacity, 120);
    assert_eq!(cfg.mcp_rate_limit_refill_per_sec, 2.5);
    assert_eq!(cfg.otlp_auth_token.as_deref(), Some("otlp-sample-token"));
    assert_eq!(cfg.mcp_auth_token.as_deref(), Some("mcp-sample-token"));

    let zero_pool = lookup_from(&[
        (
            "DATABASE_URL",
            "postgres://postgres:secret@db:5432/incident_mcp",
        ),
        ("REDIS_URL", "redis://redis:6379"),
        ("PG_MAX_CONNECTIONS", "0"),
    ]);
    assert_eq!(
        Config::from_lookup(zero_pool),
        Err(ConfigError::InvalidValue {
            key: "PG_MAX_CONNECTIONS",
            value: "0".to_string(),
        })
    );

    let zero_rate_cap = lookup_from(&[
        (
            "DATABASE_URL",
            "postgres://postgres:secret@db:5432/incident_mcp",
        ),
        ("REDIS_URL", "redis://redis:6379"),
        ("MCP_RATE_LIMIT_CAPACITY", "0"),
    ]);
    assert_eq!(
        Config::from_lookup(zero_rate_cap),
        Err(ConfigError::InvalidValue {
            key: "MCP_RATE_LIMIT_CAPACITY",
            value: "0".to_string(),
        })
    );

    for invalid_refill in ["0", "-1.0", "NaN", "abc"] {
        let bad_refill = lookup_from(&[
            (
                "DATABASE_URL",
                "postgres://postgres:secret@db:5432/incident_mcp",
            ),
            ("REDIS_URL", "redis://redis:6379"),
            ("MCP_RATE_LIMIT_REFILL_PER_SEC", invalid_refill),
        ]);
        assert_eq!(
            Config::from_lookup(bad_refill),
            Err(ConfigError::InvalidValue {
                key: "MCP_RATE_LIMIT_REFILL_PER_SEC",
                value: invalid_refill.to_string(),
            })
        );
    }

    let non_numeric_cap = lookup_from(&[
        (
            "DATABASE_URL",
            "postgres://postgres:secret@db:5432/incident_mcp",
        ),
        ("REDIS_URL", "redis://redis:6379"),
        ("INGEST_CHANNEL_CAPACITY", "abc"),
    ]);
    assert_eq!(
        Config::from_lookup(non_numeric_cap),
        Err(ConfigError::InvalidValue {
            key: "INGEST_CHANNEL_CAPACITY",
            value: "abc".to_string(),
        })
    );
}
