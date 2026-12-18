import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    fetchAuthStatus,
    fetchEpisodes,
    fetchStats,
    loginWithToken,
    logoutAuth,
    resolveEpisode,
    retriageEpisode,
} from '../api/triageApi';

function mockJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

describe('triageApi', () => {
    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('builds episode query params while omitting status=all', async () => {
        const fetchSpy = vi
            .spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(mockJsonResponse({ episodes: [] }));

        const result = await fetchEpisodes({
            status: 'all',
            service_name: 'checkout-api',
            limit: 25,
        });

        expect(result).toEqual([]);
        expect(fetchSpy).toHaveBeenCalledWith(
            '/api/episodes?service_name=checkout-api&limit=25',
            expect.objectContaining({ credentials: 'same-origin' }),
        );
    });

    it('posts resolve payload with optional postmortem fields', async () => {
        const payload = {
            mitigation_pr_url: 'https://github.com/acme/repo/pull/9',
            save_as_postmortem: true,
            postmortem: {
                title: 'Pool Exhaustion',
                symptoms: 'Timeout on DB checkout',
                root_cause: 'Pool max lowered to 2',
                resolution: 'Restored max to 20',
            },
        };

        const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
            mockJsonResponse({
                episode: { id: 'ep-1', status: 'resolved' },
                postmortem: { id: 'pm-1', embedded: true },
                postmortem_embedded: true,
                embedding_warning: null,
            }),
        );

        const res = await resolveEpisode('ep-1', payload);

        expect(res.postmortem_embedded).toBe(true);
        expect(fetchSpy).toHaveBeenCalledWith(
            '/api/episodes/ep-1/resolve',
            expect.objectContaining({
                method: 'POST',
                credentials: 'same-origin',
                body: JSON.stringify(payload),
            }),
        );
    });

    it('calls retriage, stats, and auth endpoints cleanly', async () => {
        const fetchSpy = vi
            .spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(
                mockJsonResponse({ episode: { id: 'ep-1', status: 'triaging' }, queued: true, llm_driver: 'qwen' }, 202),
            )
            .mockResolvedValueOnce(
                mockJsonResponse({ auth_enabled: true, authenticated: false, method: 'none', identity: null, token_enabled: true, sso_enabled: false }),
            )
            .mockResolvedValueOnce(
                mockJsonResponse({ auth_enabled: true, authenticated: true, method: 'cookie', identity: 'session-token', token_enabled: true, sso_enabled: false }),
            )
            .mockResolvedValueOnce(
                mockJsonResponse({ auth_enabled: true, authenticated: false, method: 'none', identity: null, token_enabled: true, sso_enabled: false }),
            )
            .mockResolvedValueOnce(
                mockJsonResponse({ total_episodes: 1, notification_channels: ['slack'] }),
            );

        const triage = await retriageEpisode('ep-1');
        expect(triage.queued).toBe(true);

        const status = await fetchAuthStatus();
        expect(status.auth_enabled).toBe(true);

        const loggedIn = await loginWithToken('secret');
        expect(loggedIn.authenticated).toBe(true);

        const loggedOut = await logoutAuth();
        expect(loggedOut.authenticated).toBe(false);

        const stats = await fetchStats();
        expect(stats.notification_channels).toEqual(['slack']);
        expect(fetchSpy).toHaveBeenCalledTimes(5);
    });

    it('extracts backend JSON error messages on failure', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
            mockJsonResponse({ error: 'Invalid access token.' }, 401),
        );

        await expect(loginWithToken('bad')).rejects.toThrow('Invalid access token.');
    });
});
