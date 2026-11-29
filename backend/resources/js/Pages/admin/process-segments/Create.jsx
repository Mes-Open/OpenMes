import { Head } from '@inertiajs/react';
import AppLayout from '../../../layouts/AppLayout';
import PageTrail from '../../../components/PageTrail';
import ResourceForm from '../../../components/ResourceForm';
import { processSegmentFields, processSegmentInitial } from './fields';
import { __ } from '../../../lib/i18n';

export default function ProcessSegmentCreate({ formOptions }) {
    return (
        <>
            <Head title={__('New Process Segment')} />
            <PageTrail append={__('New Process Segment')} />
            <div className="w-full px-4 py-5 sm:px-6 sm:py-6">
                <ResourceForm
                    action="/admin/process-segments"
                    method="post"
                    title={__('New Process Segment')}
                    fields={processSegmentFields(formOptions)}
                    initial={processSegmentInitial(null)}
                    submitLabel={__('Create')}
                    cancelHref="/admin/process-segments"
                />
            </div>
        </>
    );
}

ProcessSegmentCreate.layout = (page) => <AppLayout>{page}</AppLayout>;
