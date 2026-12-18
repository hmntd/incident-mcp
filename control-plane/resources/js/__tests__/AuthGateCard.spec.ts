import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AuthGateCard from '../components/organisms/AuthGateCard.vue';

describe('AuthGateCard', () => {
    it('submits trimmed bearer token when entered', async () => {
        const wrapper = mount(AuthGateCard, {
            props: {
                tokenEnabled: true,
                ssoEnabled: false,
                loading: false,
                error: null,
            },
        });

        const submitButton = wrapper.find('button[type="submit"]');
        expect(submitButton.attributes('disabled')).toBeDefined();

        const input = wrapper.find('input[type="password"]');
        await input.setValue('  my-control-plane-token  ');

        expect(submitButton.attributes('disabled')).toBeUndefined();
        await wrapper.find('form').trigger('submit');

        expect(wrapper.emitted('submitToken')).toEqual([['my-control-plane-token']]);
    });

    it('displays error message and SSO-only instructions when token login is disabled', () => {
        const wrapper = mount(AuthGateCard, {
            props: {
                tokenEnabled: false,
                ssoEnabled: true,
                loading: false,
                error: 'Invalid access token.',
            },
        });

        expect(wrapper.text()).toContain('Invalid access token.');
        expect(wrapper.text()).toContain('SSO reverse proxy');
        expect(wrapper.find('form').exists()).toBe(false);
    });
});
