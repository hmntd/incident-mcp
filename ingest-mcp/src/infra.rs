use sqlx::PgPool;
use sqlx::postgres::PgPoolOptions;

pub async fn connect_postgres(
    database_url: &str,
    max_connections: u32,
) -> Result<PgPool, sqlx::Error> {
    PgPoolOptions::new()
        .max_connections(max_connections)
        .connect(database_url)
        .await
}

pub async fn create_redis_client(redis_url: &str) -> Result<redis::Client, redis::RedisError> {
    let client = redis::Client::open(redis_url)?;
    match client.get_multiplexed_async_connection().await {
        Ok(mut conn) => {
            if let Err(err) = redis::cmd("PING").query_async::<String>(&mut conn).await {
                tracing::warn!(error = %err, "initial redis PING failed");
            }
        }
        Err(err) => {
            tracing::warn!(error = %err, "initial redis connection failed; worker will retry");
        }
    }
    Ok(client)
}
