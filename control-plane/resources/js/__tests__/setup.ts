import PrimeVue from 'primevue/config';
import { config } from '@vue/test-utils';
import { vi } from 'vitest';
import { IncidentPreset } from '../theme/incidentPreset';

if (typeof window !== 'undefined' && typeof window.matchMedia !== 'function') {
    Object.defineProperty(window, 'matchMedia', {
        writable: true,
        value: vi.fn().mockImplementation((query: string) => ({
            matches: false,
            media: query,
            onchange: null,
            addListener: vi.fn(),
            removeListener: vi.fn(),
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            dispatchEvent: vi.fn(),
        })),
    });
}

config.global.plugins = [
    [
        PrimeVue,
        {
            theme: {
                preset: IncidentPreset,
                options: {
                    darkModeSelector: '.dark',
                },
            },
        },
    ],
];
