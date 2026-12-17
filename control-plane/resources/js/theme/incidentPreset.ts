import { definePreset } from '@primeuix/themes';
import Aura from '@primeuix/themes/aura';

export const IncidentPreset = definePreset(Aura, {
    semantic: {
        primary: {
            50: '{emerald.50}',
            100: '{emerald.100}',
            200: '{emerald.200}',
            300: '{emerald.300}',
            400: '{emerald.400}',
            500: '{emerald.500}',
            600: '{emerald.600}',
            700: '{emerald.700}',
            800: '{emerald.800}',
            900: '{emerald.900}',
            950: '{emerald.950}',
        },
        colorScheme: {
            dark: {
                surface: {
                    0: '#ffffff',
                    50: '#fafafa',
                    100: '#f4f4f5',
                    200: '#e4e4e7',
                    300: '#d4d4d8',
                    400: '#a1a1aa',
                    500: '#71717a',
                    600: '#52525b',
                    700: '#3f3f46',
                    800: '#27272a',
                    900: '#0a0a0a',
                    950: '#000000',
                },
                text: {
                    color: '#f4f4f5',
                    hoverColor: '#ffffff',
                    mutedColor: '#a1a1aa',
                    hoverMutedColor: '#e4e4e7',
                },
                content: {
                    background: '#0a0a0a',
                    hoverBackground: '#141417',
                    borderColor: '#27272a',
                    color: '#ededed',
                    hoverColor: '#ffffff',
                },
                formField: {
                    background: '#000000',
                    disabledBackground: '#09090b',
                    filledBackground: '#0a0a0a',
                    borderColor: '#27272a',
                    hoverBorderColor: '#3f3f46',
                    focusBorderColor: '#10b981',
                    color: '#f4f4f5',
                    placeholderColor: '#71717a',
                },
            },
        },
    },
    components: {
        tabs: {
            colorScheme: {
                dark: {
                    tab: {
                        color: '#a1a1aa',
                        hoverColor: '#ffffff',
                        hoverBackground: '#18181b',
                        activeColor: '#34d399',
                    },
                },
            },
        },
    },
});
