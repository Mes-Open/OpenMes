import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createSpacedRunner } from './spacedRunner';

describe('createSpacedRunner', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('runs at once, and combines the calls that follow into one', () => {
        const task = vi.fn();
        const runner = createSpacedRunner(task, 5000);

        for (let i = 0; i < 10; i += 1) runner.run();
        expect(task).toHaveBeenCalledTimes(1);

        vi.advanceTimersByTime(4999);
        expect(task).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(1);
        expect(task).toHaveBeenCalledTimes(2);

        vi.advanceTimersByTime(60000);
        expect(task).toHaveBeenCalledTimes(2);
        runner.run();
        expect(task).toHaveBeenCalledTimes(3);
    });

    it('keeps the gap while calls keep coming', () => {
        const task = vi.fn();
        const runner = createSpacedRunner(task, 5000);

        for (let ms = 0; ms < 20000; ms += 100) {
            runner.run();
            vi.advanceTimersByTime(100);
        }
        expect(task).toHaveBeenCalledTimes(5); // at 0, 5, 10, 15 and 20 s
    });

    it('goes on after a task that failed', () => {
        const task = vi.fn().mockImplementationOnce(() => { throw new Error('offline'); });
        const runner = createSpacedRunner(task, 5000);

        expect(() => runner.run()).toThrow('offline');
        runner.run();
        vi.advanceTimersByTime(5000);
        expect(task).toHaveBeenCalledTimes(2);
    });

    it('runs nothing once it is stopped', () => {
        const task = vi.fn();
        const runner = createSpacedRunner(task, 5000);

        runner.run();
        runner.run();
        runner.stop();
        vi.advanceTimersByTime(60000);
        expect(task).toHaveBeenCalledTimes(1);
    });
});
