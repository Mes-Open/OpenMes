import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({ listeners: {}, reload: null }));
vi.mock('@inertiajs/react', () => ({
    router: {
        on: (type, cb) => {
            (inertia.listeners[type] ??= []).push(cb);
            return () => {};
        },
        reload: (...args) => inertia.reload(...args),
    },
}));

const fire = (type, detail = {}) => (inertia.listeners[type] ?? []).forEach((cb) => cb({ detail }));
// A visit (link, redirect, reload): start → navigate → finish.
const navigate = (viewAs) => {
    fire('start');
    fire('navigate', { page: { props: { viewAs } } });
    fire('finish');
};
// Back / Forward: Inertia restores the page from history without a visit.
const back = (viewAs) => fire('navigate', { page: { props: { viewAs } } });
const otherTab = (view) => {
    const event = new Event('storage');
    event.key = 'openmes.viewAs';
    event.newValue = JSON.stringify({ view, at: Date.now() });
    window.dispatchEvent(event);
};

describe('viewAsSync', () => {
    let useViewAsSync;
    let stored;

    beforeEach(async () => {
        vi.resetModules();
        inertia.listeners = {};
        inertia.reload = vi.fn();
        stored = {};
        globalThis.window = new EventTarget();
        globalThis.localStorage = { setItem: (k, v) => { stored[k] = v; } };
        ({ useViewAsSync } = await import('./viewAsSync'));
    });

    afterEach(() => {
        delete globalThis.window;
        delete globalThis.localStorage;
    });

    it('reloads the view props when Back restores a page from another view', () => {
        useViewAsSync('admin');
        navigate('supervisor'); // switched: the server answered with the supervisor view
        back('admin'); // the restored page still says admin

        expect(inertia.reload).toHaveBeenCalledWith({ only: ['viewAs', 'auth'] });
    });

    it('leaves a restored page alone when the view has not changed', () => {
        useViewAsSync('admin');
        navigate('admin');
        back('admin');

        expect(inertia.reload).not.toHaveBeenCalled();
    });

    it('tells other tabs about a switch', () => {
        useViewAsSync('admin');
        navigate('operator');

        expect(JSON.parse(stored['openmes.viewAs']).view).toBe('operator');
    });

    it('reloads a tab whose bar shows a view switched away in another tab', () => {
        useViewAsSync('admin');
        otherTab('supervisor');

        expect(inertia.reload).toHaveBeenCalledTimes(1);
    });

    it('does nothing for users without the switcher', () => {
        useViewAsSync(null);
        navigate(null);
        back(null);
        otherTab('supervisor');

        expect(inertia.reload).not.toHaveBeenCalled();
    });
});
