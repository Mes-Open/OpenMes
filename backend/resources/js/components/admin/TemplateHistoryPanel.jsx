import { useCallback, useEffect, useState } from 'react';
import { Button, InlineAlert, Modal } from '@openmes/ui';
import { __, formatDateTime } from '../../lib/i18n';

/**
 * Change history of a process template, in a drawer on the template page:
 * who changed what and when, newest first, as plain sentences the server builds
 * (TemplateHistoryPresenter). Pages of 50 load on demand ("Load more").
 */
export default function TemplateHistoryPanel({ open, onClose, url }) {
    const [entries, setEntries] = useState([]);
    const [nextPage, setNextPage] = useState(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);

    const load = useCallback(async (page, replace) => {
        setLoading(true);
        setError(null);
        try {
            const response = await fetch(`${url}?page=${page}`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (! response.ok) {
                throw new Error(String(response.status));
            }
            const body = await response.json();
            setEntries((current) => (replace ? body.data : [...current, ...body.data]));
            setNextPage(body.next_page);
        } catch {
            setError(__('The change history could not be loaded.'));
        } finally {
            setLoading(false);
        }
    }, [url]);

    // Fresh on every open: an edit made since the last look shows at the top.
    useEffect(() => {
        if (open) {
            load(1, true);
        }
    }, [open, load]);

    return (
        <Modal open={open} onClose={onClose} side="right" width={480} title={__('Change history')} closeLabel={__('Close')}>
            <div className="flex flex-col gap-4">
                {error && <InlineAlert severity="error" title={error} />}

                {! error && ! loading && entries.length === 0 && (
                    <p className="text-[13px] text-om-muted">{__('No changes recorded yet.')}</p>
                )}

                <ol className="flex flex-col divide-y divide-om-line2">
                    {entries.map((entry) => (
                        <li key={entry.id} className="py-3 first:pt-0">
                            <div className="font-mono text-[11px] text-om-muted">
                                {formatDateTime(entry.at)} · {entry.user}
                            </div>
                            <div className="text-[13px] font-medium text-om-ink mt-0.5">{entry.summary}</div>
                            {entry.context && <div className="text-[12px] text-om-muted">{entry.context}</div>}
                            {entry.changes.length > 0 && (
                                <ul className="mt-1 flex flex-col gap-0.5">
                                    {entry.changes.map((change, i) => (
                                        <li key={i} className="text-[12px] text-om-ink">
                                            <span className="text-om-muted">{change.field}:</span>{' '}
                                            <span className="line-through decoration-om-faint text-om-muted">{change.from ?? '—'}</span>
                                            {' → '}
                                            <span>{change.to ?? '—'}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </li>
                    ))}
                </ol>

                {loading && <p className="text-[12px] text-om-muted">{__('Loading…')}</p>}

                {nextPage && ! loading && (
                    <Button variant="secondary" size="sm" onClick={() => load(nextPage, false)}>
                        {__('Load more')}
                    </Button>
                )}
            </div>
        </Modal>
    );
}
