import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import EpisodesTable from '../components/organisms/EpisodesTable.vue';

describe('EpisodesTable', () => {
    it('renders full OTLP & Git quickstart empty state when no filters are active', async () => {
        const wrapper = mount(EpisodesTable, {
            props: {
                episodes: [],
                loading: false,
                episodeTokenBudget: 15000,
                hasActiveFilters: false,
                llmConfigured: false,
            },
        });

        expect(wrapper.text()).toContain('Ready for telemetry');
        expect(wrapper.text()).toContain('OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4317');
        expect(wrapper.text()).toContain('/api/webhooks/github');
        expect(wrapper.text()).toContain('./simulator/run.sh');

        const guideBtn = wrapper
            .findAll('button')
            .find((b) => b.text().includes('Setup Guide · Connect LLM'));
        await guideBtn?.trigger('click');

        expect(wrapper.emitted('openSetupGuide')).toHaveLength(1);
    });

    it('renders compact message when filters match zero episodes', () => {
        const wrapper = mount(EpisodesTable, {
            props: {
                episodes: [],
                loading: false,
                episodeTokenBudget: 15000,
                hasActiveFilters: true,
                llmConfigured: true,
            },
        });

        expect(wrapper.text()).toContain('No incident episodes match this filter.');
        expect(wrapper.text()).not.toContain('Ready for telemetry');
    });
});
