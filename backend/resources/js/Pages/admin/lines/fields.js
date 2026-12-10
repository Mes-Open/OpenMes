import { __, transChoice } from '../../../lib/i18n';
import { moduleFormFields, moduleFormInitial } from '../../../lib/moduleFields';

/** Where an installed module hangs its own fields on this form (HookRegistry). */
export const LINE_FIELDS_HOOK = 'display.admin.lines.form.fields';

/**
 * @param {number|null} stationCount  workstations on the line being edited, shown
 *                                    as a hint next to the parallel-orders field
 */
export function lineFields(warehouses = [], hooks = {}, stationCount = null) {
    return [
        { name: 'code', label: __('Code'), required: true },
        { name: 'name', label: __('Name'), required: true },
        {
            name: 'warehouse_id', label: __('Stock location'), type: 'select',
            help: __('Consumption booked on this line is deducted from this location.'),
            options: [
                { value: '', label: __('— None —') },
                ...warehouses.map((w) => ({ value: String(w.id), label: w.name })),
            ],
        },
        {
            name: 'planning_efficiency_pct', label: __('Planning efficiency (%)'), type: 'number', min: 1, max: 100, step: 0.5,
            help: __('Share of shift capacity (after scheduled maintenance) that planning may load. 100 = no derating. Not the same as OEE.'),
        },
        {
            name: 'max_parallel_orders', label: __('Parallel work orders'), type: 'number', min: 1, max: 100, step: 1,
            help: [
                __('How many work orders the line can run at the same time. The planner flags an overlap only when more orders than this share a moment. 1 = one order at a time.'),
                stationCount != null ? transChoice('This line has :count workstation.|This line has :count workstations.', stationCount) : null,
            ].filter(Boolean).join(' '),
        },
        ...moduleFormFields(hooks, LINE_FIELDS_HOOK),
        { name: 'description', label: __('Description'), type: 'textarea' },
        { name: 'is_active', label: __('Active'), type: 'checkbox' },
    ];
}

/**
 * A record as form values, and with no record an empty form.
 *
 * One definition shared by Create.jsx, Edit.jsx and the list's create/edit
 * drawer, so the three can't drift on what a blank field is or how a stored
 * value is coerced for the input that shows it.
 */
export function lineInitial(record, hooks = {}, options = {}) {
    const modules = moduleFormInitial(record, hooks, LINE_FIELDS_HOOK, options);
    if (!record) {
        return { code: '', name: '', warehouse_id: '', planning_efficiency_pct: '100', max_parallel_orders: '1', description: '', is_active: true, ...modules };
    }

    return {
        ...modules,
        code: record.code ?? '',
        name: record.name ?? '',
        warehouse_id: record.warehouse_id != null ? String(record.warehouse_id) : '',
        planning_efficiency_pct: record.planning_efficiency_pct != null ? String(Number(record.planning_efficiency_pct)) : '100',
        max_parallel_orders: record.max_parallel_orders != null ? String(record.max_parallel_orders) : '1',
        description: record.description ?? '',
        is_active: !!record.is_active,
        custom_fields: record.custom_fields ?? {},
    };
}
