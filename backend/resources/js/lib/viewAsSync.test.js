import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({ listeners: {}, reload: null, post: null }));
vi.mock('@inertiajs/react', () => ({
    router: {
        on: (type, cb) => {
            (inertia.listeners[type] ??= []).push(cb);
            return () => {};
        },
        reload: (...args) => inertia.reload(...args),
        post: (...args) => inertia.post(...args),
    },
}));

const fire = (type, detail = {}) => (inertia.listeners[type] ?? []).forEach((cb) => cb({ detail }));
const page = (viewAs) => ({ page: { props: { viewAs } } });
// A visit to another address: start → navigate → success → finish.
const visit = (viewAs) => {
    fire('start');
    fire('navigate', page(viewAs));
    fire('success', page(viewAs));
    fire('finish');
};
// Back / Forward: Inertia restores the page from history without a visit.
const back = (viewAs) => fire('navigate', page(viewAs));
const otherTab = (view) => {
    const event = new Event('storage');
    event.key = 'openmes.viewAs';
    event.newValue = JSON.stringify({ view, at: Date.now() });
    window.dispatchEvent(event);
};

describe('viewAsSync', () => {
    let sync;
    let stored;

    beforeEach(async () => {
        vi.resetModules();
        inertia.listeners = {};
        inertia.reload = vi.fn();
        inertia.post = vi.fn();
        stored = {};
        globalThis.window = new EventTarget();
        globalThis.localStorage = { setItem: (k, v) => { stored[k] = v; } };
        sync = await import('./viewAsSync');
    });

    afterEach(() => {
        delete globalThis.window;
        delete globalThis.localStorage;
    });

    it('reloads the view props when Back restores a page from another view', () => {
        sync.useViewAsSync('admin');
        visit('supervisor'); // switched: the server answered with the supervisor view
        back('admin'); // the restored page still says admin

        expect(inertia.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['viewAs', 'auth'] }));
    });

    it('leaves a restored page alone when the view has not changed', () => {
        sync.useViewAsSync('admin');
        visit('admin');
        back('admin');

        expect(inertia.reload).not.toHaveBeenCalled();
    });

    it('tells other tabs about a switch, also one that lands on the page already open', () => {
        sync.useViewAsSync('admin');
        sync.switchView('supervisor');
        const [url, data, options] = inertia.post.mock.calls[0];
        expect([url, data]).toEqual(['/view-as', { view: 'supervisor' }]);

        // Same address: Inertia replaces the history entry and fires no navigate.
        fire('start');
        fire('success', page('supervisor'));
        fire('finish');
        options.onSuccess({ props: { viewAs: 'supervisor' } });

        expect(JSON.parse(stored['openmes.viewAs']).view).toBe('supervisor');
        // The server's answer counts even without a navigate event.
        back('admin');
        expect(inertia.reload).toHaveBeenCalledTimes(1);
    });

    it('does not take a visit for a history restore while another visit is still running', () => {
        sync.useViewAsSync('admin');
        fire('start'); // the switch, on its way
        fire('start'); // a reload, started meanwhile
        fire('finish'); // the reload ends first
        fire('navigate', page('supervisor')); // the switch lands

        expect(inertia.reload).not.toHaveBeenCalled();
    });

    it('reloads a tab whose bar shows a view switched away in another tab', () => {
        sync.useViewAsSync('admin');
        otherTab('supervisor');

        expect(inertia.reload).toHaveBeenCalledTimes(1);
    });

    it('runs one reload at a time and keeps a switch made meanwhile for the next', () => {
        sync.useViewAsSync('admin');
        otherTab('supervisor');
        otherTab('operator'); // arrives while the first reload is running

        expect(inertia.reload).toHaveBeenCalledTimes(1);

        inertia.reload.mock.calls[0][0].onFinish();
        expect(inertia.reload).toHaveBeenCalledTimes(2);

        inertia.reload.mock.calls[1][0].onFinish();
        expect(inertia.reload).toHaveBeenCalledTimes(2);
    });

    it('does nothing for users without the switcher', () => {
        sync.useViewAsSync(null);
        visit(null);
        back(null);
        otherTab('supervisor');

        expect(inertia.reload).not.toHaveBeenCalled();
    });
});
