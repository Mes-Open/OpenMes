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
 * - `latest` is the view the server last answered with. Every successful
 *   response updates it — the `success` event, because a response for the
 *   same address (a reload, or a switch that lands on the page already open)
 *   replaces the history entry and fires no `navigate`.
 * - A restored page is a `navigate` with no visit in flight. If its `viewAs`
 *   differs from `latest`, the view-dependent props of the page are reloaded.
 * - A switch made here is announced to other tabs over localStorage; a tab
 *   showing another view reloads the same props.
 * - One reload at a time: a reload asked for while one runs follows it, so an
 *   older answer can never land after a newer one.
 *
 * Module-level state on purpose: the bar unmounts when the layout changes
 * (admin ↔ operator screens), and the restored page mounts a fresh one.
 */
const STORAGE_KEY = 'openmes.viewAs';
const VIEW_PROPS = ['viewAs', 'auth'];

let installed = false;
let latest = null;
let shown = null;
let visits = 0;
let refreshing = false;
let refreshAgain = false;

function refresh() {
    if (refreshing) {
        refreshAgain = true;
        return;
    }
    refreshing = true;
    router.reload({
        only: VIEW_PROPS,
        onFinish: () => {
            refreshing = false;
            if (refreshAgain) {
                refreshAgain = false;
                refresh();
            }
        },
    });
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

    // Counted, not a flag: visits can overlap (a reload while a switch is still
    // on its way), and the first to finish must not mark the other as done.
    router.on('start', () => {
        visits += 1;
    });
    router.on('finish', () => {
        visits = Math.max(0, visits - 1);
    });

    router.on('success', (event) => {
        const view = event.detail.page?.props?.viewAs ?? null;
        shown = view;
        if (view) latest = view;
    });

    // With no visit in flight, a navigate is a page restored from history.
    // (A popstate listener cannot tell: Inertia's restore settles, and fires
    // navigate, before the browser runs any other popstate listener.)
    router.on('navigate', (event) => {
        if (visits > 0) return;
        const view = event.detail.page?.props?.viewAs ?? null;
        shown = view;
        if (view && latest && view !== latest) refresh();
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

/**
 * Switch the view and tell the other tabs. Always asks the server, even for the
 * highlighted view, so a stale bar can never leave the administrator stuck.
 */
export function switchView(view) {
    router.post('/view-as', { view }, {
        onSuccess: (page) => broadcast(page?.props?.viewAs ?? view),
    });
}
