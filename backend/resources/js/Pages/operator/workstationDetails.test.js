import { describe, expect, it } from 'vitest';
import { columnVisibilityToSave, detailColumnsFor, detailLine, readColumnVisibility } from './workstationDetails';

const columns = [
    { key: 'order_no', source: 'field', default: true },
    { key: 'priority', source: 'field', default: false },
    { key: 'customer', source: 'extra_data', default: true },
    { key: 'colour', source: 'extra_data', default: true },
    { key: 'demo', source: 'extra_data', default: true },
];
const fmt = (v) => (v == null || v === '' ? '' : String(v));

describe('readColumnVisibility', () => {
    it('falls back to each column’s default when nothing is saved', () => {
        expect(readColumnVisibility(null, columns)).toEqual({ priority: false });
    });

    it('keeps a column the operator switched off off', () => {
        const saved = columnVisibilityToSave({ colour: false, priority: false }, columns);
        expect(readColumnVisibility(saved, columns)).toMatchObject({ colour: false, customer: true, priority: false });
    });

    it('shows a field the orders started carrying after the choice was saved', () => {
        const saved = columnVisibilityToSave({ priority: false }, columns.filter((c) => c.key !== 'customer'));
        expect(readColumnVisibility(saved, columns).customer).toBe(true);
    });

    it('reads the older bare list of visible keys as before', () => {
        expect(readColumnVisibility(['order_no', 'colour'], columns)).toEqual({
            order_no: true, priority: false, customer: false, colour: true, demo: false,
        });
    });
});

describe('detailColumnsFor', () => {
    it('takes only the order’s own columns the operator has not hidden', () => {
        expect(detailColumnsFor(columns, {}).map((c) => c.key)).toEqual(['customer', 'colour', 'demo']);
        expect(detailColumnsFor(columns, { colour: false }).map((c) => c.key)).toEqual(['customer', 'demo']);
    });
});

describe('detailLine', () => {
    const cols = detailColumnsFor(columns, {});

    it('joins the visible values', () => {
        expect(detailLine({ extra_data: { customer: 'ACME', colour: 'blue' } }, cols, fmt)).toBe('ACME · blue');
    });

    it('skips yes/no flags, as booleans or as imported text', () => {
        expect(detailLine({ extra_data: { customer: 'ACME', demo: true } }, cols, fmt)).toBe('ACME');
        expect(detailLine({ extra_data: { demo: false } }, cols, fmt)).toBe('');
        expect(detailLine({ extra_data: { demo: 'TRUE', colour: 'false ' } }, cols, fmt)).toBe('');
    });

    it('skips empty values and orders without extra data', () => {
        expect(detailLine({ extra_data: { customer: '', colour: 'red' } }, cols, fmt)).toBe('red');
        expect(detailLine({}, cols, fmt)).toBe('');
    });
});
