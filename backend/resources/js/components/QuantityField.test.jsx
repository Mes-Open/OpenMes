import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, describe, expect, it, vi } from 'vitest';

const page = vi.hoisted(() => ({ props: {} }));
vi.mock('@inertiajs/react', () => ({ usePage: () => page }));

import QuantityField, { QUANTITY_FIELD_HOOK } from './QuantityField';

const draw = () => renderToStaticMarkup(<QuantityField value="5" onChange={() => {}} min="0" aria-label="Good" />);

describe('QuantityField', () => {
    afterEach(() => {
        page.props = {};
        delete globalThis.__OPENMES_COMPONENTS__;
        vi.restoreAllMocks();
    });

    it('is a plain number input when nothing is contributed', () => {
        expect(draw()).toBe('<input type="number" min="0" aria-label="Good" value="5"/>');
    });

    it('draws the first component it has, with the props of both', () => {
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        globalThis.__OPENMES_COMPONENTS__ = {
            'Example/Keypad': { default: ({ value, variant, min, keys }) => <p>{[value, variant, min, keys].join(' ')}</p> },
        };
        page.props = { hooks: { [QUANTITY_FIELD_HOOK]: [
            { component: 'ext:Example/Missing' },
            { component: 'ext:Example/Keypad', props: { keys: 12, value: 'not this' } },
        ] } };

        expect(draw()).toBe('<p>5 compact 0 12</p>');
    });
});
