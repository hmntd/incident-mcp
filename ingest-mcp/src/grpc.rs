use opentelemetry_proto::tonic::collector::logs::v1::logs_service_server::{
    LogsService, LogsServiceServer,
};
use opentelemetry_proto::tonic::collector::logs::v1::{
    ExportLogsServiceRequest, ExportLogsServiceResponse,
};
use opentelemetry_proto::tonic::collector::trace::v1::trace_service_server::{
    TraceService, TraceServiceServer,
};
use opentelemetry_proto::tonic::collector::trace::v1::{
    ExportTraceServiceRequest, ExportTraceServiceResponse,
};
use tokio::net::TcpListener;
use tokio::sync::watch;
use tokio_stream::wrappers::TcpListenerStream;
use tonic::{Request, Response, Status, transport::Server};

use crate::otlp::{self, TelemetryEvent};
use crate::otlp_proto;
use crate::stream::{EnqueueError, IngestSender};

#[derive(Clone)]
pub struct OtlpGrpcService {
    sender: IngestSender,
}

impl OtlpGrpcService {
    pub fn new(sender: IngestSender) -> Self {
        Self { sender }
    }

    #[allow(clippy::result_large_err)]
    fn enqueue(&self, events: Vec<TelemetryEvent>) -> Result<(), Status> {
        match self.sender.try_enqueue_batch(events) {
            Ok(_) => Ok(()),
            Err(EnqueueError::Full { accepted, dropped }) => {
                tracing::warn!(
                    accepted,
                    dropped,
                    "bounded ingestion channel full on gRPC OTLP; returning resource_exhausted"
                );
                Err(Status::resource_exhausted(format!(
                    "ingestion queue full (accepted={accepted}, dropped={dropped})"
                )))
            }
            Err(EnqueueError::Closed) => {
                tracing::error!("ingestion worker channel closed on gRPC OTLP");
                Err(Status::unavailable("ingestion worker unavailable"))
            }
        }
    }
}

#[tonic::async_trait]
impl LogsService for OtlpGrpcService {
    async fn export(
        &self,
        request: Request<ExportLogsServiceRequest>,
    ) -> Result<Response<ExportLogsServiceResponse>, Status> {
        let converted = otlp_proto::from_proto_logs(request.into_inner());
        let (events, _) = otlp::parse_logs(converted);
        self.enqueue(events)?;

        Ok(Response::new(ExportLogsServiceResponse::default()))
    }
}

#[tonic::async_trait]
impl TraceService for OtlpGrpcService {
    async fn export(
        &self,
        request: Request<ExportTraceServiceRequest>,
    ) -> Result<Response<ExportTraceServiceResponse>, Status> {
        let converted = otlp_proto::from_proto_traces(request.into_inner());
        let (events, _) = otlp::parse_traces(converted);
        self.enqueue(events)?;

        Ok(Response::new(ExportTraceServiceResponse::default()))
    }
}

pub async fn serve_grpc(
    listener: TcpListener,
    sender: IngestSender,
    mut shutdown: watch::Receiver<bool>,
) -> Result<(), tonic::transport::Error> {
    let service = OtlpGrpcService::new(sender);

    Server::builder()
        .add_service(LogsServiceServer::new(service.clone()))
        .add_service(TraceServiceServer::new(service))
        .serve_with_incoming_shutdown(TcpListenerStream::new(listener), async move {
            let _ = shutdown.changed().await;
        })
        .await
}
