/**
 * The line of extra fields under the product name in the operator's grouped
 * table. It follows the columns the operator keeps visible in the table view
 * (a column hidden there is hidden here too), and it skips yes/no flags: a
 * bare "true" under a product name tells the operator nothing.
 */

/** The order's own (extra_data) columns the operator has not hidden. */
export function detailColumnsFor(allColumns, visibility) {
    return allColumns.filter((c) => c.source === 'extra_data' && visibility?.[c.key] !== false);
}

/** "Customer: X · Colour: blue": the visible values, booleans left out. */
export function detailLine(wo, columns, formatValue) {
    return columns
        .filter((c) => typeof wo.extra_data?.[c.key] !== 'boolean')
        .map((c) => formatValue(wo.extra_data?.[c.key]))
        .filter(Boolean)
        .join(' · ');
}
