import { __ } from '../../../lib/i18n';

const capitalize = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : '');

/** A stored segment type ('production') as its translated label. */
export const segmentTypeLabel = (type) => __(capitalize(type));

/** Field descriptors for Create.jsx, Edit.jsx and the drawers on the list and detail pages. */
export function processSegmentFields({ workstationTypes = [], skills = [], segmentTypes = [] } = {}) {
    return [
        { name: 'code', label: __('Code'), required: true, maxLength: 50 },
        { name: 'name', label: __('Name'), required: true, maxLength: 255 },
        { name: 'description', label: __('Description'), type: 'textarea' },
        {
            name: 'segment_type',
            label: __('Segment Type'),
            type: 'select',
            required: true,
            options: segmentTypes.map((t) => ({ value: t, label: segmentTypeLabel(t) })),
        },
        {
            name: 'workstation_type_id',
            label: __('Workstation Type'),
            type: 'select',
            options: [{ value: '', label: __('— None —') }, ...workstationTypes.map((w) => ({ value: w.id, label: w.name }))],
        },
        { name: 'estimated_duration_minutes', label: __('Estimated Duration (minutes)'), type: 'number', min: 0, step: 0.001 },
        { name: 'required_operators', label: __('Required Operators'), type: 'number', required: true, min: 1, max: 50 },
        { name: 'standard_instruction', label: __('Standard instruction'), type: 'textarea' },
        {
            name: 'required_skill_ids',
            label: __('Required skills'),
            type: 'checkbox-group',
            options: skills.map((s) => ({ value: Number(s.id), label: s.name })),
            help: skills.length === 0 ? __('No skills defined.') : undefined,
        },
        { name: 'parameters_raw', label: __('Parameters (JSON)'), type: 'textarea' },
        { name: 'is_active', label: __('Active'), type: 'checkbox' },
    ];
}

/**
 * A record as form values, and with no record an empty form.
 *
 * Needs the full record the controller's `formRecord()` sends. A synced list row
 * is not enough: the collection carries neither the instruction nor the
 * parameters, so saving a form filled from one would blank both.
 */
export function processSegmentInitial(record) {
    return {
        code: record?.code ?? '',
        name: record?.name ?? '',
        description: record?.description ?? '',
        segment_type: record?.segment_type ?? 'production',
        workstation_type_id: record?.workstation_type_id ?? '',
        estimated_duration_minutes: record?.estimated_duration_minutes ?? '',
        required_operators: record?.required_operators ?? 1,
        standard_instruction: record?.standard_instruction ?? '',
        required_skill_ids: (record?.required_skill_ids ?? []).map(Number),
        parameters_raw: record?.parameters ? JSON.stringify(record.parameters, null, 2) : '',
        is_active: record ? !!record.is_active : true,
    };
}
