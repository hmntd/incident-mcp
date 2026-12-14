use std::future::Future;
use std::time::{SystemTime, UNIX_EPOCH};

use tokio::sync::Mutex;

const TOKEN_BUCKET_LUA: &str = r#"
local key = KEYS[1]
local capacity = tonumber(ARGV[1])
local refill_per_ms = tonumber(ARGV[2]) / 1000.0
local now_ms = tonumber(ARGV[3])
local ttl_sec = tonumber(ARGV[4])

local data = redis.call('HMGET', key, 'tokens', 'last_refill_ms')
local tokens = tonumber(data[1])
local last_refill_ms = tonumber(data[2])

if tokens == nil or last_refill_ms == nil then
    tokens = capacity
    last_refill_ms = now_ms
else
    local elapsed_ms = math.max(0, now_ms - last_refill_ms)
    tokens = math.min(capacity, tokens + (elapsed_ms * refill_per_ms))
    last_refill_ms = now_ms
end

local allowed = 0
local retry_after_ms = 0
if tokens >= 1.0 then
    tokens = tokens - 1.0
    allowed = 1
else
    local deficit = 1.0 - tokens
    retry_after_ms = math.ceil(deficit / refill_per_ms)
end

redis.call('HSET', key, 'tokens', tostring(tokens), 'last_refill_ms', tostring(last_refill_ms))
redis.call('EXPIRE', key, ttl_sec)

return { allowed, math.floor(tokens), retry_after_ms }
"#;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct RateLimitDecision {
    pub allowed: bool,
    pub remaining: u32,
    pub retry_after_ms: u64,
}

pub fn rate_limit_key(client_id: &str) -> String {
    format!("mcp:rate:{client_id}")
}

pub trait RateLimiter: Send + Sync {
    fn check(
        &self,
        client_id: &str,
    ) -> impl Future<Output = Result<RateLimitDecision, String>> + Send;
}

pub struct RedisTokenBucketLimiter {
    client: redis::Client,
    capacity: u32,
    refill_per_sec: f64,
    conn: Mutex<Option<redis::aio::MultiplexedConnection>>,
}

impl RedisTokenBucketLimiter {
    pub fn new(client: redis::Client, capacity: u32, refill_per_sec: f64) -> Self {
        Self {
            client,
            capacity,
            refill_per_sec,
            conn: Mutex::new(None),
        }
    }

    async fn get_connection(&self) -> Result<redis::aio::MultiplexedConnection, redis::RedisError> {
        let mut guard = self.conn.lock().await;
        if let Some(conn) = guard.as_ref() {
            return Ok(conn.clone());
        }
        let conn = self.client.get_multiplexed_async_connection().await?;
        *guard = Some(conn.clone());
        Ok(conn)
    }

    async fn reset_connection(&self) {
        let mut guard = self.conn.lock().await;
        *guard = None;
    }

    fn ttl_seconds(&self) -> u64 {
        let refill_window = (f64::from(self.capacity) / self.refill_per_sec) * 2.0;
        if !refill_window.is_finite() || refill_window < 60.0 {
            60
        } else {
            refill_window.ceil() as u64
        }
    }
}

impl RateLimiter for RedisTokenBucketLimiter {
    async fn check(&self, client_id: &str) -> Result<RateLimitDecision, String> {
        let mut conn = self.get_connection().await.map_err(|e| e.to_string())?;
        let key = rate_limit_key(client_id);
        let now_ms = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map(|d| d.as_millis() as u64)
            .unwrap_or(0);
        let ttl_sec = self.ttl_seconds();

        let res: Result<(i64, i64, i64), redis::RedisError> = redis::cmd("EVAL")
            .arg(TOKEN_BUCKET_LUA)
            .arg(1)
            .arg(&key)
            .arg(self.capacity)
            .arg(self.refill_per_sec)
            .arg(now_ms)
            .arg(ttl_sec)
            .query_async(&mut conn)
            .await;

        match res {
            Ok((allowed, remaining, retry_after_ms)) => Ok(RateLimitDecision {
                allowed: allowed == 1,
                remaining: remaining.max(0) as u32,
                retry_after_ms: retry_after_ms.max(0) as u64,
            }),
            Err(err) => {
                self.reset_connection().await;
                Err(err.to_string())
            }
        }
    }
}
