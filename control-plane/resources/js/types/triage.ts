export type EpisodeStatus = 'open' | 'triaging' | 'mitigated' | 'resolved';

export type StatusFilter = 'all' | 'active' | EpisodeStatus;

export interface VerificationResult {
    verified: boolean;
    status: 'verified' | 'failed' | 'skipped' | string;
    exit_code: number;
    output: string;
    command: string | null;
}

export interface MatchedPostmortem {
    id: string;
    service_name?: string;
    title: string;
    symptoms: string;
    root_cause: string;
    resolution: string;
    created_at?: string;
    rrf_score?: number;
    vector_rank?: number | null;
    fts_rank?: number | null;
}

export interface MatchedCommit {
    sha: string;
    repo?: string;
    author?: string;
    message?: string;
    diff_summary?: string;
    committed_at?: string;
    rrf_score?: number;
    vector_rank?: number | null;
    fts_rank?: number | null;
}

export interface RootCauseReport {
    summary: string;
    root_cause: string;
    confidence: number | null;
    suspected_commit: string | null;
    remediation_steps: string[];
    suggested_patch: string | null;
    verification?: VerificationResult;
    matched_postmortems?: MatchedPostmortem[];
    matched_commits?: MatchedCommit[];
    model?: string;
    driver?: string;
    triaged_at?: string;
}

export interface EpisodeSummary {
    id: string;
    service_name: string;
    fingerprint: string;
    status: EpisodeStatus | string;
    title: string;
    occurrence_count: number;
    first_seen_at: string | null;
    last_seen_at: string | null;
    suspected_commit: string | null;
    mitigation_pr_url: string | null;
    tokens_consumed: number;
    has_report: boolean;
    patch_verified: boolean;
}

export interface EpisodeFull extends EpisodeSummary {
    report: RootCauseReport | null;
    raw_root_cause_report: string | null;
}

export interface CommitDiffDetail {
    sha: string;
    repo: string;
    author: string;
    message: string;
    changed_files: string[];
    diff_summary: string;
    committed_at: string | null;
}

export interface TelemetryEventItem {
    time: string | null;
    trace_id: string;
    span_id: string;
    service_name: string;
    severity: string;
    fingerprint: string;
    message: string;
    stack_trace: string | null;
    duration_ms: number | null;
    attributes: Record<string, unknown>;
}

export interface SavedPostmortem {
    id: string;
    episode_id: string | null;
    service_name: string;
    title: string;
    symptoms: string;
    root_cause: string;
    resolution: string;
    embedded: boolean;
    created_at: string | null;
}

export interface ResolveEpisodePayload {
    mitigation_pr_url?: string | null;
    save_as_postmortem?: boolean;
    postmortem?: {
        title: string;
        symptoms: string;
        root_cause: string;
        resolution: string;
    };
}

export interface ResolveEpisodeResponse {
    episode: EpisodeSummary;
    postmortem: SavedPostmortem | null;
    postmortem_embedded: boolean;
    embedding_warning: string | null;
}

export interface RetriageEpisodeResponse {
    episode: EpisodeSummary;
    queued: boolean;
    llm_driver: string | null;
}

export interface EpisodeDetailResponse {
    episode: EpisodeFull;
    suspected_commit_diff: CommitDiffDetail | null;
    telemetry: TelemetryEventItem[];
    saved_postmortem: SavedPostmortem | null;
}

export interface AuthStatus {
    auth_enabled: boolean;
    authenticated: boolean;
    method: 'open' | 'sso' | 'bearer' | 'cookie' | 'none' | string;
    identity: string | null;
    token_enabled: boolean;
    sso_enabled: boolean;
}

export interface DashboardStats {
    total_episodes: number;
    open_count: number;
    triaging_count: number;
    mitigated_count: number;
    resolved_count: number;
    total_occurrences: number;
    total_tokens_consumed: number;
    verified_mitigations: number;
    services: string[];
    episode_token_budget: number;
    daily_token_budget: number;
    llm_driver: string | null;
    llm_configured: boolean;
    notification_channels?: string[];
}
