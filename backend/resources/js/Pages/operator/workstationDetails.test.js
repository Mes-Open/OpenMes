import { describe, expect, it } from 'vitest';
import { detailColumnsFor, detailLine } from './workstationDetails';

const columns = [
    { key: 'order_no', source: 'field' },
    { key: 'customer', source: 'extra_data' },
    { key: 'colour', source: 'extra_data' },
    { key: 'demo', source: 'extra_data' },
];
const fmt = (v) => (v == null || v === '' ? '' : String(v));

describe('detailColumnsFor', () => {
    it('takes only the order’s own columns', () => {
        expect(detailColumnsFor(columns, {}).map((c) => c.key)).toEqual(['customer', 'colour', 'demo']);
    });

    it('leaves out a column the operator hid in the table view', () => {
        expect(detailColumnsFor(columns, { colour: false }).map((c) => c.key)).toEqual(['customer', 'demo']);
    });
});

describe('detailLine', () => {
    const wo = { extra_data: { customer: 'ACME', colour: 'blue', demo: true } };

    it('joins the visible values', () => {
        expect(detailLine(wo, detailColumnsFor(columns, {}), fmt)).toBe('ACME · blue');
    });

    it('skips yes/no flags, true or false', () => {
        expect(detailLine({ extra_data: { demo: false } }, detailColumnsFor(columns, {}), fmt)).toBe('');
    });

    it('skips empty values and orders without extra data', () => {
        expect(detailLine({ extra_data: { customer: '', colour: 'red' } }, detailColumnsFor(columns, {}), fmt)).toBe('red');
        expect(detailLine({}, detailColumnsFor(columns, {}), fmt)).toBe('');
    });
});
