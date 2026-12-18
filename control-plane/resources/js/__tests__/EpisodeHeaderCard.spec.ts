import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import EpisodeHeaderCard from '../components/organisms/EpisodeHeaderCard.vue';
import type { EpisodeFull, SavedPostmortem } from '../types/triage';

function makeEpisode(overrides: Partial<EpisodeFull> = {}): EpisodeFull {
    return {
        id: '11111111-1111-4111-8111-111111111111',
        service_name: 'checkout-api',
        fingerprint: 'deadbeef00000001',
        status: 'open',
        title: '[ERROR] checkout-api: pool exhausted',
        occurrence_count: 14,
        first_seen_at: '2026-12-18T10:00:00Z',
        last_seen_at: '2026-12-18T10:05:00Z',
        suspected_commit: null,
        mitigation_pr_url: null,
        tokens_consumed: 2500,
        has_report: false,
        patch_verified: false,
        report: null,
        raw_root_cause_report: null,
        ...overrides,
    };
}

describe('EpisodeHeaderCard', () => {
    it('prompts to connect LLM when unconfigured and emits openLlmGuide', async () => {
        const wrapper = mount(EpisodeHeaderCard, {
            props: {
                episode: makeEpisode(),
                episodeTokenBudget: 15000,
                resolving: false,
                llmConfigured: false,
            },
        });

        expect(wrapper.text()).toContain('Connect LLM to Triage');
        const buttons = wrapper.findAll('button');
        const connectBtn = buttons.find((b) => b.text().includes('Connect LLM to Triage'));
        await connectBtn?.trigger('click');

        expect(wrapper.emitted('openLlmGuide')).toHaveLength(1);
    });

    it('emits retriage and openResolveModal when LLM is configured', async () => {
        const wrapper = mount(EpisodeHeaderCard, {
            props: {
                episode: makeEpisode({ has_report: true }),
                episodeTokenBudget: 15000,
                resolving: false,
                llmConfigured: true,
            },
        });

        const buttons = wrapper.findAll('button');
        const retriageBtn = buttons.find((b) => b.text().includes('Re-run Triage'));
        const resolveBtn = buttons.find((b) => b.text().trim() === 'Resolve');

        await retriageBtn?.trigger('click');
        await resolveBtn?.trigger('click');

        expect(wrapper.emitted('retriage')).toHaveLength(1);
        expect(wrapper.emitted('openResolveModal')).toHaveLength(1);
    });

    it('shows vector postmortem tag and Edit Postmortem button when resolved', () => {
        const savedPostmortem: SavedPostmortem = {
            id: 'pm-1',
            episode_id: '11111111-1111-4111-8111-111111111111',
            service_name: 'checkout-api',
            title: 'Pool Exhaustion',
            symptoms: 'Timeout',
            root_cause: 'Lowered pool size',
            resolution: 'Restored pool size',
            embedded: true,
            created_at: '2026-12-18T10:10:00Z',
        };

        const wrapper = mount(EpisodeHeaderCard, {
            props: {
                episode: makeEpisode({ status: 'resolved' }),
                episodeTokenBudget: 15000,
                resolving: false,
                llmConfigured: true,
                savedPostmortem,
            },
        });

        expect(wrapper.text()).toContain('POSTMORTEM · VECTOR');
        expect(wrapper.text()).toContain('Edit Postmortem');
    });
});
