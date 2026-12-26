import { describe, expect, it } from 'vitest';
import { SELECTED, createRequest, formErrors } from './apiKeyRequest';

const form = { name: ' Odoo ', selected: ['erp:orders:import'], moduleValues: { module_enterprise_site_id: 3 } };

describe('createRequest', () => {
    it('sends selected permissions and module fields to the scoped keys', () => {
        expect(createRequest({ ...form, access: SELECTED })).toEqual({
            kind: 'key',
            url: '/settings/api-keys',
            body: { name: 'Odoo', scopes: ['erp:orders:import'], module_enterprise_site_id: 3 },
        });
    });

    it('never sends ticked permissions along with a key that acts as the user', () => {
        expect(createRequest({ ...form, access: 'read-only' })).toEqual({
            kind: 'token',
            url: '/settings/api-tokens',
            body: { name: 'Odoo', scope: 'read-only' },
        });
    });
});

describe('formErrors', () => {
    it('puts each message under its part of the form', () => {
        expect(formErrors({
            name: ['Name is required.'],
            'scopes.1': ['The selected permission is invalid.'],
            module_enterprise_site_id: ['Pick a site.'],
            module_other: ['Not on this form.'],
        }, ['module_enterprise_site_id'])).toEqual({
            name: 'Name is required.',
            access: undefined,
            permissions: 'The selected permission is invalid.',
            module_enterprise_site_id: 'Pick a site.',
        });
    });

    it('does not show an access error as a permission error', () => {
        expect(formErrors({ scope: ['Pick the access.'] })).toMatchObject({ access: 'Pick the access.', permissions: undefined });
    });
});
