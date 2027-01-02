/** The access that grants picked permissions; the others are ApiTokenScope values. */
export const SELECTED = 'selected';

/**
 * Where a new key is created, and with what. A key with selected permissions
 * belongs to no user (`key`); any other access acts as the signed-in admin
 * (`token`), and a module's extra fields apply only to the former.
 */
export function createRequest({ name, access, selected, moduleValues }) {
    return access === SELECTED
        ? { kind: 'key', url: '/settings/api-keys', body: { name: name.trim(), scopes: selected, ...moduleValues } }
        : { kind: 'token', url: '/settings/api-tokens', body: { name: name.trim(), scope: access } };
}

/** A 422 answer as one message per part of the form. */
export function formErrors(errors = {}, moduleFields = []) {
    const permissions = Object.entries(errors).find(([field]) => /^scopes(\.|$)/.test(field));

    return {
        name: errors.name?.[0],
        access: errors.scope?.[0],
        permissions: permissions?.[1]?.[0],
        // A module's own fields carry their errors under their own keys.
        ...Object.fromEntries(moduleFields.filter((f) => errors[f]?.[0]).map((f) => [f, errors[f][0]])),
    };
}
