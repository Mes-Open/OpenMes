import { describe, expect, it } from 'vitest';

import { findHookComponent } from './hookComponents';

const built = { '../../../modules/Any/resources/js/Components/Example/Picker.jsx': { default: 'built' } };
const runtime = { 'Example/Picker': { default: 'runtime' }, 'Example/Chart': { default: 'chart' }, 'Example/Empty': {} };

describe('findHookComponent', () => {
    it('finds a component in this build', () => {
        expect(findHookComponent('ext:Example/Picker', built)).toBe('built');
    });

    it('finds one a module installed later registered', () => {
        expect(findHookComponent('ext:Example/Chart', built, runtime)).toBe('chart');
    });

    it('prefers the one in this build', () => {
        expect(findHookComponent('ext:Example/Picker', built, runtime)).toBe('built');
    });

    it('is null for a component nothing has', () => {
        expect(findHookComponent('ext:Example/Missing', built, runtime)).toBeNull();
        expect(findHookComponent('ext:Example/Empty', built, runtime)).toBeNull();
        // Not a path, only the end of one; nor something every object has.
        expect(findHookComponent('ext:Picker', built, runtime)).toBeNull();
        expect(findHookComponent('ext:constructor', built, runtime)).toBeNull();
    });

    it('is null when the contribution names none', () => {
        expect(findHookComponent(undefined, built, runtime)).toBeNull();
        expect(findHookComponent('Example/Chart', built, runtime)).toBeNull();
    });
});
