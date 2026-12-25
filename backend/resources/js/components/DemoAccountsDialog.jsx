import { useEffect, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { Modal, Button, InlineAlert } from '@openmes/ui';
import { __ } from '../lib/i18n';

/**
 * Shows, once, the accounts an example company just created and their one-time
 * passwords.
 *
 * The example-company seeders generate a random password per account and flag
 * it for a change at first login (so loading a demo never leaves a usable,
 * publicly-known password behind). That password exists only for the length of
 * the seed run, so it is handed to the administrator here and nowhere else:
 * `flash.demoAccounts` arrives on the one redirect after the install, the
 * dialog captures it into local state so a later partial reload can't resurrect
 * it, and it is never fetched or shown again.
 */
export default function DemoAccountsDialog() {
    const { flash } = usePage().props;
    const [accounts, setAccounts] = useState(null);

    useEffect(() => {
        const incoming = flash?.demoAccounts;
        if (Array.isArray(incoming) && incoming.length > 0) {
            setAccounts(incoming);
        }
    }, [flash]);

    if (!accounts) return null;

    return (
        <Modal
            open
            onClose={() => setAccounts(null)}
            closeLabel={__('Close')}
            title={__('Example accounts created')}
            subtitle={__('Shown once — copy them now')}
            width={560}
            footer={
                <Button variant="primary" onClick={() => setAccounts(null)}>
                    {__('I have saved these')}
                </Button>
            }
        >
            <InlineAlert severity="warning" title={__('These passwords are shown only now')}>
                {__('Each account must set a new password at first sign-in. Save or share these credentials before closing — they cannot be shown again.')}
            </InlineAlert>

            <table className="mt-[14px] w-full border-collapse text-[12.5px]">
                <thead>
                    <tr className="text-left text-om-muted">
                        <th className="border-b border-om-line pb-[6px] font-semibold">{__('Role')}</th>
                        <th className="border-b border-om-line pb-[6px] font-semibold">{__('Username')}</th>
                        <th className="border-b border-om-line pb-[6px] font-semibold">{__('Password')}</th>
                    </tr>
                </thead>
                <tbody>
                    {accounts.map((a) => (
                        <tr key={a.username}>
                            <td className="border-b border-om-line py-[7px] pr-[10px] text-om-muted">{a.role}</td>
                            <td className="border-b border-om-line py-[7px] pr-[10px]">
                                <code className="font-mono text-[12px]">{a.username}</code>
                            </td>
                            <td className="border-b border-om-line py-[7px]">
                                <code className="font-mono text-[12px] text-om-ink">{a.password}</code>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </Modal>
    );
}
