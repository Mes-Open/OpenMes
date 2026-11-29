import { Head } from '@inertiajs/react';
import AppLayout from '../../../layouts/AppLayout';
import PageTrail from '../../../components/PageTrail';
import ResourceForm from '../../../components/ResourceForm';
import { processSegmentFields, processSegmentInitial } from './fields';
import { __ } from '../../../lib/i18n';

export default function ProcessSegmentEdit({ segment, formOptions }) {
    const detailHref = `/admin/process-segments/${segment.id}`;

    return (
        <>
            <Head title={`${__('Edit')} ${segment.name}`} />
            <PageTrail append={[{ label: segment.name, href: detailHref }, { label: __('Edit') }]} />
            <div className="w-full px-4 py-5 sm:px-6 sm:py-6">
                <ResourceForm
                    action={detailHref}
                    method="put"
                    title={__('Edit Process Segment')}
                    fields={processSegmentFields(formOptions)}
                    initial={processSegmentInitial(segment)}
                    submitLabel={__('Save Changes')}
                    cancelHref={detailHref}
                />
            </div>
        </>
    );
}

ProcessSegmentEdit.layout = (page) => <AppLayout>{page}</AppLayout>;
