use std::sync::{Arc, Mutex};

use serde_json::json;
use sqlx::types::chrono::Utc;

use ingest_mcp::otlp::{Severity, TelemetryEvent};
use ingest_mcp::stream::{
    self, AnomalyPublisher, EnqueueError, IngestionWorker, TelemetryRepository,
    should_publish_anomaly,
};

fn sample_event(fingerprint: &str) -> TelemetryEvent {
    TelemetryEvent {
        time: Utc::now(),
        trace_id: "0123456789abcdef0123456789abcdef".to_string(),
        span_id: "0123456789abcdef".to_string(),
        service_name: "checkout-api".to_string(),
        severity: Severity::Error,
        fingerprint: fingerprint.to_string(),
        message: "boom".to_string(),
        stack_trace: Some("at Pool.acquire (/app/db.ts:42)".to_string()),
        duration_ms: None,
        attributes: json!({}),
    }
}

struct MockRepo {
    fail: bool,
    recorded: Arc<Mutex<Vec<String>>>,
}

impl TelemetryRepository for MockRepo {
    async fn insert(&self, event: &TelemetryEvent) -> Result<(), String> {
        if self.fail {
            return Err("simulated postgres outage".to_string());
        }
        self.recorded
            .lock()
            .unwrap()
            .push(event.fingerprint.clone());
        Ok(())
    }
}

struct MockPublisher {
    published: Arc<Mutex<Vec<String>>>,
}

impl AnomalyPublisher for MockPublisher {
    async fn record_and_publish(
        &mut self,
        event: &TelemetryEvent,
    ) -> Result<Option<String>, String> {
        self.published
            .lock()
            .unwrap()
            .push(event.fingerprint.clone());
        Ok(Some("1-0".to_string()))
    }
}

#[test]
fn anomaly_thresholds_match_1_50_500() {
    assert!(should_publish_anomaly(1));
    assert!(should_publish_anomaly(50));
    assert!(should_publish_anomaly(500));

    for non_trigger in [0, 2, 49, 51, 499, 501, 1000] {
        assert!(
            !should_publish_anomaly(non_trigger),
            "unexpected trigger for count {non_trigger}"
        );
    }
}

#[test]
fn ingest_sender_tracks_depth_and_handles_full_and_closed() {
    let (sender, rx) = stream::channel(2);
    assert_eq!(sender.capacity(), 2);
    assert_eq!(sender.depth(), 0);

    assert_eq!(sender.try_enqueue_batch(vec![sample_event("fp1")]), Ok(1));
    assert_eq!(sender.depth(), 1);

    assert_eq!(
        sender.try_enqueue_batch(vec![sample_event("fp2"), sample_event("fp3")]),
        Err(EnqueueError::Full {
            accepted: 1,
            dropped: 1,
        })
    );
    assert_eq!(sender.depth(), 2);

    drop(rx);
    assert_eq!(
        sender.try_enqueue_batch(vec![sample_event("fp4")]),
        Err(EnqueueError::Closed)
    );
}

#[tokio::test]
async fn worker_processes_events_and_continues_when_repo_fails() {
    let (sender, rx) = stream::channel(8);
    let recorded = Arc::new(Mutex::new(Vec::new()));
    let published = Arc::new(Mutex::new(Vec::new()));

    let worker = IngestionWorker::new(
        MockRepo {
            fail: true,
            recorded: Arc::clone(&recorded),
        },
        MockPublisher {
            published: Arc::clone(&published),
        },
    );

    let handle = tokio::spawn(worker.run(rx));

    assert_eq!(
        sender.try_enqueue_batch(vec![sample_event("fp-a"), sample_event("fp-b")]),
        Ok(2)
    );
    drop(sender);

    handle.await.expect("worker finished cleanly");

    assert!(recorded.lock().unwrap().is_empty());
    assert_eq!(*published.lock().unwrap(), vec!["fp-a", "fp-b"]);
}
