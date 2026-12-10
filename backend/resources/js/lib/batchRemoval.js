import { __, formatDateTime } from './i18n';

/**
 * "Deleted 10 Dec, 22:54 by Olivia Operator" for a batch deleted from the
 * operator's order screen (#478), or null for any other batch. `removed_by` is
 * the user (operator page) or just their name (admin, supervisor, traceability).
 */
export function removedNote(batch) {
    if (! batch?.removed_at) {
        return null;
    }

    const by = typeof batch.removed_by === 'string' ? batch.removed_by : batch.removed_by?.name;

    return __('Deleted :when by :name', {
        when: formatDateTime(new Date(batch.removed_at), { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }),
        name: by ?? '—',
    });
}
