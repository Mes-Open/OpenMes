const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

/**
 * Runs `task` at once, then again no sooner than `gapMs` after it finished.
 * Calls in between are combined into one run, so the last one always counts. A
 * task that fails, or takes longer than `maxMs`, counts as finished.
 */
export function createSpacedRunner(task, gapMs, maxMs = 60000) {
    let busy = false;
    let again = false;
    let stopped = false;
    let timer = null;

    const start = async () => {
        busy = true;
        again = false;
        try {
            await Promise.race([task(), wait(maxMs)]);
        } catch {
            // Run again when asked to, as after any other run.
        }
        if (stopped) return;
        timer = setTimeout(() => {
            busy = false;
            if (again) start();
        }, gapMs);
    };

    return {
        run() {
            if (stopped) return;
            if (busy) again = true;
            else start();
        },
        stop() {
            stopped = true;
            clearTimeout(timer);
        },
    };
}
