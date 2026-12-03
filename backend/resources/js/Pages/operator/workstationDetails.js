/**
 * Column choices on the operator station, and the line of extra fields under
 * the product name in its grouped table. The line follows the columns the
 * operator keeps visible in the table view (a column hidden there is hidden
 * here too), and it skips yes/no flags: a bare "true" under a product name
 * tells the operator nothing.
 */

/**
 * Which columns are on, from what the browser saved. The saved value is
 * `{ visible, seen }`: the keys switched on, and every key the operator could
 * see at the time. A key not in `seen` (a field the orders started carrying
 * later) takes its column's default instead of counting as switched off.
 * The older form, a bare list of visible keys, cannot tell those apart, so a
 * key missing from it stays off, as it always did.
 */
export function readColumnVisibility(saved, allColumns) {
    const visible = Array.isArray(saved) ? saved : saved?.visible;
    if (!Array.isArray(visible)) {
        return Object.fromEntries(allColumns.filter((c) => !c.default).map((c) => [c.key, false]));
    }
    const seen = Array.isArray(saved?.seen) ? saved.seen : null;
    return Object.fromEntries(allColumns.map((c) => [
        c.key,
        visible.includes(c.key) || (seen !== null && !seen.includes(c.key) && Boolean(c.default)),
    ]));
}

/** What to save for a visibility map: see readColumnVisibility(). */
export function columnVisibilityToSave(visibility, allColumns) {
    return {
        visible: allColumns.filter((c) => visibility[c.key] !== false).map((c) => c.key),
        seen: allColumns.map((c) => c.key),
    };
}

/** The order's own (extra_data) columns the operator has not hidden. */
export function detailColumnsFor(allColumns, visibility) {
    return allColumns.filter((c) => c.source === 'extra_data' && visibility?.[c.key] !== false);
}

const isFlag = (v) => typeof v === 'boolean' || (typeof v === 'string' && /^(true|false)$/i.test(v.trim()));

/** "ACME · blue": the visible values, yes/no flags left out. */
export function detailLine(wo, columns, formatValue) {
    return columns
        .filter((c) => !isFlag(wo.extra_data?.[c.key]))
        .map((c) => formatValue(wo.extra_data?.[c.key]))
        .filter(Boolean)
        .join(' · ');
}
