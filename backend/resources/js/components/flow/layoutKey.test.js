import { describe, expect, it } from 'vitest';
import { layoutKey } from './layoutKey';

// The routing graph re-flows (dropping what the user dragged) when this key
// changes, and keeps dragged steps when it does not.
describe('layoutKey', () => {
    const steps = { 1: { x: 0, y: 0 }, 2: { x: 240, y: 0 } };

    it('stays the same for a refresh that lays everything out the same', () => {
        const again = { 2: { x: 240, y: 0, width: 200 }, 1: { x: 0, y: 0 } };
        expect(layoutKey(again)).toBe(layoutKey(steps));
    });

    it("changes when only a module's own node moves", () => {
        const before = { ...steps, 'in-7': { x: 0, y: 120 } };
        const after = { ...steps, 'in-7': { x: 0, y: 160 } };
        expect(layoutKey(after)).not.toBe(layoutKey(before));
    });

    it('changes when a module adds or drops a node', () => {
        expect(layoutKey({ ...steps, 'in-7': { x: 0, y: 120 } })).not.toBe(layoutKey(steps));
    });

    it('changes when a step moves', () => {
        expect(layoutKey({ ...steps, 2: { x: 260, y: 0 } })).not.toBe(layoutKey(steps));
    });

    it('treats no layout as empty', () => {
        expect(layoutKey(undefined)).toBe('[]');
    });
});
