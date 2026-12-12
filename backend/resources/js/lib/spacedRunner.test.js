import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createSpacedRunner } from './spacedRunner';

describe('createSpacedRunner', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    const pass = (ms) => vi.advanceTimersByTimeAsync(ms);

    it('runs at once, and combines the calls that follow into one', async () => {
        const task = vi.fn();
        const runner = createSpacedRunner(task, 5000);

        for (let i = 0; i < 10; i += 1) runner.run();
        expect(task).toHaveBeenCalledTimes(1);

        await pass(4999);
        expect(task).toHaveBeenCalledTimes(1);
        await pass(1);
        expect(task).toHaveBeenCalledTimes(2);

        await pass(60000);
        expect(task).toHaveBeenCalledTimes(2);
        runner.run();
        expect(task).toHaveBeenCalledTimes(3);
    });

    it('counts the gap from the end of a slow run, so runs never overlap', async () => {
        let running = 0;
        let most = 0;
        const task = vi.fn(async () => {
            running += 1;
            most = Math.max(most, running);
            await new Promise((resolve) => { setTimeout(resolve, 7000); });
            running -= 1;
        });
        const runner = createSpacedRunner(task, 5000);

        for (let ms = 0; ms < 30000; ms += 100) {
            runner.run();
            await pass(100);
        }
        expect(most).toBe(1);
        expect(task).toHaveBeenCalledTimes(3); // at 0, 12 and 24 s
    });

    it('goes on after a run that failed or never ended', async () => {
        const task = vi.fn()
            .mockImplementationOnce(() => { throw new Error('offline'); })
            .mockImplementationOnce(() => Promise.reject(new Error('offline')))
            .mockImplementationOnce(() => new Promise(() => {}));
        const runner = createSpacedRunner(task, 5000, 60000);

        runner.run();
        runner.run();
        await pass(5000);
        expect(task).toHaveBeenCalledTimes(2);
        runner.run();
        await pass(5000);
        expect(task).toHaveBeenCalledTimes(3);
        runner.run();
        await pass(64000);
        expect(task).toHaveBeenCalledTimes(3);
        await pass(1000);
        expect(task).toHaveBeenCalledTimes(4);
    });

    it('lets a task that had to wait ask for another try', async () => {
        let busy = true;
        const work = vi.fn();
        const runner = createSpacedRunner(() => (busy ? runner.run() : work()), 5000);

        runner.run();
        await pass(12000); // Tried at 0, 5 and 10 s.
        expect(work).not.toHaveBeenCalled();
        busy = false;
        await pass(60000);
        expect(work).toHaveBeenCalledTimes(1);
    });

    it('flushes at once in place of the run that waits, and waits the gap again after it', async () => {
        const task = vi.fn();
        const runner = createSpacedRunner(task, 5000);

        runner.run();
        runner.run(); // Waits for the gap.
        await pass(2000);
        runner.flush();
        expect(task).toHaveBeenCalledTimes(2);

        // The run that waited was the one flushed.
        await pass(60000);
        expect(task).toHaveBeenCalledTimes(2);

        // With nothing waiting, a flush is a run like any other.
        runner.flush();
        runner.run();
        expect(task).toHaveBeenCalledTimes(3);
        await pass(4999);
        expect(task).toHaveBeenCalledTimes(3);
        await pass(1);
        expect(task).toHaveBeenCalledTimes(4);
    });

    it('combines a flush with a run under way', async () => {
        const task = vi.fn(() => new Promise((resolve) => { setTimeout(resolve, 1000); }));
        const runner = createSpacedRunner(task, 5000);

        runner.run();
        runner.flush();
        expect(task).toHaveBeenCalledTimes(1);
        await pass(5999);
        expect(task).toHaveBeenCalledTimes(1);
        await pass(1);
        expect(task).toHaveBeenCalledTimes(2);
    });

    it('runs nothing once it is stopped', async () => {
        const task = vi.fn();
        const runner = createSpacedRunner(task, 5000);

        runner.run();
        runner.run();
        runner.stop();
        runner.run();
        await pass(60000);
        expect(task).toHaveBeenCalledTimes(1);
    });
});
