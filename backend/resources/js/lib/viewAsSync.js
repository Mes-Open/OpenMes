import { router } from '@inertiajs/react';

/**
 * Keeps the administrator's view switcher (ViewAsBar) in step with the server.
 *
 * The active view lives in the session, but a page the browser restores from
 * history (Back / Forward) comes back with the props it had when it was left,
 * and another tab keeps the props it last loaded. Without this, Back after a
 * switch showed "Administrator" while the session was still in the supervisor
 * view, and the next click landed in a view the bar had not shown.
 *
 * `latest` is the view the server last answered with. A restored page whose
 * `viewAs` differs from it, or a switch made in another tab (broadcast over
 * localStorage), reloads just the view-dependent props of the current page.
 * Module-level state on purpose: the bar unmounts when the layout changes
 * (admin ↔ operator screens), and the restored page mounts a fresh one.
 */
const STORAGE_KEY = 'openmes.viewAs';
const VIEW_PROPS = ['viewAs', 'auth'];

let installed = false;
let latest = null;
let shown = null;
let visiting = false;

function refresh() {
    router.reload({ only: VIEW_PROPS });
}

function broadcast(view) {
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify({ view, at: Date.now() }));
    } catch {
        // Storage unavailable (private mode, quota): other tabs catch up on their next visit.
    }
}

function install() {
    if (installed || typeof window === 'undefined') return;
    installed = true;

    // A page restored from history (Back / Forward) arrives as a navigate event
    // with no visit around it; every visit, a reload included, starts first.
    // (A popstate listener cannot tell: Inertia's restore settles, and fires
    // navigate, before the browser runs any other popstate listener.)
    router.on('start', () => {
        visiting = true;
    });
    router.on('finish', () => {
        visiting = false;
    });

    router.on('navigate', (event) => {
        const view = event.detail.page?.props?.viewAs ?? null;
        shown = view;
        if (!view) return;

        if (!visiting) {
            if (latest && view !== latest) refresh();
            return;
        }
        if (latest && view !== latest) broadcast(view);
        latest = view;
    });

    window.addEventListener('storage', (event) => {
        if (event.key !== STORAGE_KEY || !event.newValue) return;
        let view = null;
        try {
            view = JSON.parse(event.newValue)?.view ?? null;
        } catch {
            return;
        }
        if (!view) return;
        latest = view;
        if (shown && shown !== view) refresh();
    });
}

/** Call from the switcher with the view the page was rendered with. */
export function useViewAsSync(viewAs) {
    install();
    shown = viewAs ?? null;
    // The first page of a visit is a fresh server answer.
    if (latest === null && viewAs) latest = viewAs;
}
