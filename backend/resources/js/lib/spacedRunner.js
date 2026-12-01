/**
 * Runs `task` at once, then at most once every `gapMs`. Calls in between are
 * combined into one run at the end of the gap, so the last one always counts.
 */
export function createSpacedRunner(task, gapMs) {
    let timer = null;
    let again = false;

    const start = () => {
        again = false;
        timer = setTimeout(() => {
            timer = null;
            if (again) start();
        }, gapMs);
        task();
    };

    return {
        run() {
            if (timer === null) start();
            else again = true;
        },
        stop() {
            clearTimeout(timer);
            timer = null;
        },
    };
}
