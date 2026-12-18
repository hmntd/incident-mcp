use std::fmt;

use crate::stream::DEFAULT_CHANNEL_CAPACITY;

const DEFAULT_GRPC_BIND_ADDR: &str = "0.0.0.0:4317";
const DEFAULT_BIND_ADDR: &str = "0.0.0.0:4318";
const DEFAULT_MCP_BIND_ADDR: &str = "0.0.0.0:4319";
const DEFAULT_PG_MAX_CONNECTIONS: u32 = 16;
const DEFAULT_MCP_RATE_LIMIT_CAPACITY: u32 = 60;
const DEFAULT_MCP_RATE_LIMIT_REFILL_PER_SEC: f64 = 1.0;

#[derive(Debug, Clone, PartialEq)]
pub struct Config {
    pub database_url: String,
    pub redis_url: String,
    pub otlp_grpc_bind_addr: String,
    pub otlp_bind_addr: String,
    pub mcp_bind_addr: String,
    pub pg_max_connections: u32,
    pub channel_capacity: usize,
    pub mcp_rate_limit_capacity: u32,
    pub mcp_rate_limit_refill_per_sec: f64,
    pub otlp_auth_token: Option<String>,
    pub mcp_auth_token: Option<String>,
}

#[derive(Debug, PartialEq, Eq)]
pub enum ConfigError {
    MissingEnv(&'static str),
    InvalidValue { key: &'static str, value: String },
}

impl fmt::Display for ConfigError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            ConfigError::MissingEnv(key) => {
                write!(f, "{key} environment variable is required")
            }
            ConfigError::InvalidValue { key, value } => {
                write!(f, "invalid value for {key}: {value:?}")
            }
        }
    }
}

impl std::error::Error for ConfigError {}

impl Config {
    pub fn from_env() -> Result<Self, ConfigError> {
        Self::from_lookup(|key| std::env::var(key).ok())
    }

    pub fn from_lookup<F>(lookup: F) -> Result<Self, ConfigError>
    where
        F: Fn(&str) -> Option<String>,
    {
        let database_url = required_nonempty(&lookup, "DATABASE_URL")?;
        let redis_url = required_nonempty(&lookup, "REDIS_URL")?;
        let otlp_grpc_bind_addr = optional_nonempty(&lookup, "OTLP_GRPC_BIND_ADDR")
            .unwrap_or_else(|| DEFAULT_GRPC_BIND_ADDR.to_string());
        let otlp_bind_addr = optional_nonempty(&lookup, "OTLP_BIND_ADDR")
            .unwrap_or_else(|| DEFAULT_BIND_ADDR.to_string());
        let mcp_bind_addr = optional_nonempty(&lookup, "MCP_BIND_ADDR")
            .unwrap_or_else(|| DEFAULT_MCP_BIND_ADDR.to_string());
        let pg_max_connections =
            parse_positive(&lookup, "PG_MAX_CONNECTIONS", DEFAULT_PG_MAX_CONNECTIONS)?;
        let channel_capacity =
            parse_positive(&lookup, "INGEST_CHANNEL_CAPACITY", DEFAULT_CHANNEL_CAPACITY)?;
        let mcp_rate_limit_capacity = parse_positive(
            &lookup,
            "MCP_RATE_LIMIT_CAPACITY",
            DEFAULT_MCP_RATE_LIMIT_CAPACITY,
        )?;
        let mcp_rate_limit_refill_per_sec = parse_positive_f64(
            &lookup,
            "MCP_RATE_LIMIT_REFILL_PER_SEC",
            DEFAULT_MCP_RATE_LIMIT_REFILL_PER_SEC,
        )?;
        let otlp_auth_token = optional_nonempty(&lookup, "OTLP_AUTH_TOKEN");
        let mcp_auth_token = optional_nonempty(&lookup, "MCP_AUTH_TOKEN");

        Ok(Self {
            database_url,
            redis_url,
            otlp_grpc_bind_addr,
            otlp_bind_addr,
            mcp_bind_addr,
            pg_max_connections,
            channel_capacity,
            mcp_rate_limit_capacity,
            mcp_rate_limit_refill_per_sec,
            otlp_auth_token,
            mcp_auth_token,
        })
    }
}

fn required_nonempty<F>(lookup: &F, key: &'static str) -> Result<String, ConfigError>
where
    F: Fn(&str) -> Option<String>,
{
    optional_nonempty(lookup, key).ok_or(ConfigError::MissingEnv(key))
}

fn optional_nonempty<F>(lookup: &F, key: &str) -> Option<String>
where
    F: Fn(&str) -> Option<String>,
{
    lookup(key)
        .map(|v| v.trim().to_string())
        .filter(|v| !v.is_empty())
}

fn parse_positive<F, T>(lookup: &F, key: &'static str, default: T) -> Result<T, ConfigError>
where
    F: Fn(&str) -> Option<String>,
    T: std::str::FromStr + PartialEq + From<u8>,
{
    match optional_nonempty(lookup, key) {
        None => Ok(default),
        Some(raw) => {
            let parsed = raw.parse::<T>().map_err(|_| ConfigError::InvalidValue {
                key,
                value: raw.clone(),
            })?;
            if parsed == T::from(0) {
                return Err(ConfigError::InvalidValue { key, value: raw });
            }
            Ok(parsed)
        }
    }
}

fn parse_positive_f64<F>(lookup: &F, key: &'static str, default: f64) -> Result<f64, ConfigError>
where
    F: Fn(&str) -> Option<String>,
{
    match optional_nonempty(lookup, key) {
        None => Ok(default),
        Some(raw) => {
            let parsed = raw.parse::<f64>().map_err(|_| ConfigError::InvalidValue {
                key,
                value: raw.clone(),
            })?;
            if !parsed.is_finite() || parsed <= 0.0 {
                return Err(ConfigError::InvalidValue { key, value: raw });
            }
            Ok(parsed)
        }
    }
}
