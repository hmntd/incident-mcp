import type {
    AuthStatus,
    DashboardStats,
    EpisodeDetailResponse,
    EpisodeSummary,
    ResolveEpisodePayload,
    ResolveEpisodeResponse,
    RetriageEpisodeResponse,
    StatusFilter,
} from '../types/triage';

async function requestJson<T>(url: string, init?: RequestInit): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(init?.headers ?? {}),
        },
        ...init,
    });

    if (!response.ok) {
        let message = `Request failed (${response.status})`;
        try {
            const payload = (await response.json()) as { error?: string; message?: string };
            message = payload.error ?? payload.message ?? message;
        } catch {
            // ignore non-JSON error payloads
        }
        throw new Error(message);
    }

    return (await response.json()) as T;
}

export async function fetchEpisodes(params?: {
    status?: StatusFilter;
    service_name?: string;
    limit?: number;
}): Promise<EpisodeSummary[]> {
    const query = new URLSearchParams();
    if (params?.status && params.status !== 'all') {
        query.set('status', params.status);
    }
    if (params?.service_name) {
        query.set('service_name', params.service_name);
    }
    if (params?.limit) {
        query.set('limit', String(params.limit));
    }

    const qs = query.toString();
    const data = await requestJson<{ episodes: EpisodeSummary[] }>(
        `/api/episodes${qs ? `?${qs}` : ''}`,
    );
    return data.episodes;
}

export async function fetchEpisode(id: string): Promise<EpisodeDetailResponse> {
    return requestJson<EpisodeDetailResponse>(`/api/episodes/${encodeURIComponent(id)}`);
}

export async function resolveEpisode(
    id: string,
    payload: ResolveEpisodePayload = {},
): Promise<ResolveEpisodeResponse> {
    return requestJson<ResolveEpisodeResponse>(
        `/api/episodes/${encodeURIComponent(id)}/resolve`,
        {
            method: 'POST',
            body: JSON.stringify(payload),
        },
    );
}

export async function retriageEpisode(id: string): Promise<RetriageEpisodeResponse> {
    return requestJson<RetriageEpisodeResponse>(
        `/api/episodes/${encodeURIComponent(id)}/triage`,
        {
            method: 'POST',
            body: JSON.stringify({}),
        },
    );
}

export async function fetchStats(): Promise<DashboardStats> {
    return requestJson<DashboardStats>('/api/stats');
}

export async function fetchAuthStatus(): Promise<AuthStatus> {
    return requestJson<AuthStatus>('/api/auth/status');
}

export async function loginWithToken(token: string): Promise<AuthStatus> {
    return requestJson<AuthStatus>('/api/auth/login', {
        method: 'POST',
        body: JSON.stringify({ token }),
    });
}

export async function logoutAuth(): Promise<AuthStatus> {
    return requestJson<AuthStatus>('/api/auth/logout', {
        method: 'POST',
        body: JSON.stringify({}),
    });
}
