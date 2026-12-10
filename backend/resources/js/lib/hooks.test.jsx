import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { Replaceable } from './hooks';

const HOOK = 'display.example.control';
const Core = ({ label }) => <p>core {label}</p>;

const draw = (hooks) => renderToStaticMarkup(<Replaceable name={HOOK} hooks={hooks} as={Core} label="A" />);

// Not covered here: what fails to render. React only catches that in a browser.
describe('Replaceable', () => {
    beforeEach(() => {
        globalThis.__OPENMES_COMPONENTS__ = {
            'Example/First': { default: ({ label, extra }) => <p>first {label} {extra}</p> },
            'Example/Second': { default: () => <p>second</p> },
        };
    });

    afterEach(() => {
        delete globalThis.__OPENMES_COMPONENTS__;
        vi.restoreAllMocks();
    });

    it('is the core control when nothing is contributed', () => {
        expect(draw({})).toBe('<p>core A</p>');
        // An empty PHP array.
        expect(draw([])).toBe('<p>core A</p>');
        expect(draw(undefined)).toBe('<p>core A</p>');
    });

    it('draws the first component it has, with the props of both', () => {
        const hooks = { [HOOK]: [
            { title: 'A card' },
            { component: 'ext:Example/Missing' },
            { component: 'ext:Example/First', props: { extra: 'B', label: 'not this' } },
            { component: 'ext:Example/Second' },
        ] };

        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});

        expect(draw(hooks)).toBe('<p>first A B</p>');
        expect(warn.mock.calls).toEqual([[`Hook component not found: ext:Example/Missing (${HOOK})`]]);
    });

    it('keeps the core control when it has none of the components, and says so once', () => {
        const hooks = { [HOOK]: [{ title: 'A card' }, { component: 'ext:Example/Absent' }] };
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});

        expect(draw(hooks)).toBe('<p>core A</p>');
        expect(draw(hooks)).toBe('<p>core A</p>');
        expect(warn.mock.calls).toEqual([[`Hook component not found: ext:Example/Absent (${HOOK})`]]);
    });
});
