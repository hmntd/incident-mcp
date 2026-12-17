import { computed, onMounted, onUnmounted, ref } from 'vue';

export type RouteView =
    | { name: 'dashboard' }
    | { name: 'episode'; id: string };

function parseLocation(pathname: string): RouteView {
    const match = pathname.match(/^\/episodes\/([^/]+)\/?$/);
    if (match) {
        return { name: 'episode', id: decodeURIComponent(match[1]) };
    }
    return { name: 'dashboard' };
}

export function useRouter() {
    const pathname = ref(window.location.pathname);

    const route = computed<RouteView>(() => parseLocation(pathname.value));

    const navigate = (to: string): void => {
        if (window.location.pathname === to) {
            return;
        }
        window.history.pushState({}, '', to);
        pathname.value = to;
        window.scrollTo({ top: 0, behavior: 'instant' as ScrollBehavior });
    };

    const goDashboard = (): void => navigate('/');
    const goEpisode = (id: string): void => navigate(`/episodes/${encodeURIComponent(id)}`);

    const onPopState = (): void => {
        pathname.value = window.location.pathname;
    };

    onMounted(() => {
        window.addEventListener('popstate', onPopState);
    });

    onUnmounted(() => {
        window.removeEventListener('popstate', onPopState);
    });

    return {
        route,
        navigate,
        goDashboard,
        goEpisode,
    };
}
