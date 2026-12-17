import { createApp } from 'vue';
import PrimeVue from 'primevue/config';
import 'primeicons/primeicons.css';
import App from './App.vue';
import { IncidentPreset } from './theme/incidentPreset';

const app = createApp(App);

app.use(PrimeVue, {
    theme: {
        preset: IncidentPreset,
        options: {
            darkModeSelector: '.dark',
            cssLayer: {
                name: 'primevue',
                order: 'theme, base, primevue, utilities',
            },
        },
    },
});

app.mount('#app');
