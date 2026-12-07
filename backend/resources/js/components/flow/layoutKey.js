/**
 * Where every node of a graph layout sits, as one comparable string: steps and
 * a module's own nodes alike, in a stable order. Two layouts with the same key
 * put every node in the same place.
 *
 * @param {Record<string, {x: number, y: number}>} positions
 * @returns {string}
 */
export function layoutKey(positions) {
    return JSON.stringify(Object.keys(positions ?? {}).sort().map((id) => [id, positions[id]?.x ?? null, positions[id]?.y ?? null]));
}
