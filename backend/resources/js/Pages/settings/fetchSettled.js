/**
 * Runs `fetchList` until nothing changed on the page while it was on its way.
 *
 * A list asked for before a change and answered after it would undo that change
 * on screen: drop a key just created, or bring back one just deleted.
 * `changeCount` returns a number that grows with every saved change.
 */
export async function fetchSettled(fetchList, changeCount) {
    for (;;) {
        const before = changeCount();
        const list = await fetchList();
        if (changeCount() === before) return list;
    }
}
