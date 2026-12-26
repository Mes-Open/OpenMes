import { describe, expect, it, vi } from 'vitest';
import { fetchSettled } from './fetchSettled';

describe('fetchSettled', () => {
    it('returns the first answer when nothing changed meanwhile', async () => {
        const fetchList = vi.fn(async () => ['a']);

        expect(await fetchSettled(fetchList, () => 0)).toEqual(['a']);
        expect(fetchList).toHaveBeenCalledTimes(1);
    });

    it('discards an answer older than a change made while waiting for it', async () => {
        let changes = 0;
        const fetchList = vi.fn()
            .mockImplementationOnce(async () => {
                changes += 1; // a key is created while the list is on its way
                return ['old'];
            })
            .mockImplementationOnce(async () => ['new', 'old']);

        expect(await fetchSettled(fetchList, () => changes)).toEqual(['new', 'old']);
        expect(fetchList).toHaveBeenCalledTimes(2);
    });

    it('passes a failed request on to the caller', async () => {
        await expect(fetchSettled(async () => { throw new Error('down'); }, () => 0)).rejects.toThrow('down');
    });
});
