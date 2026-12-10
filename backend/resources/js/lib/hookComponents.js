/**
 * Which component a display hook contribution names.
 *
 * Like a page (lib/pageResolver.js), it comes from a module that was present
 * when the app was built, or from one installed afterwards, which registered it
 * at runtime (packages/module/module.js). When both have it, the one in this
 * build wins.
 *
 * @param {unknown} name    'ext:Example/LinePicker', for the module's
 *                          resources/js/Components/Example/LinePicker.jsx
 * @param {object} built    a glob of such files, by path
 * @param {object} runtime  those registered at runtime, by name
 */
export function findHookComponent(name, built = {}, runtime = {}) {
    if (typeof name !== 'string' || ! name.startsWith('ext:')) {
        return null;
    }

    const id = name.slice(4);
    const path = Object.keys(built).find((key) => key.endsWith(`/resources/js/Components/${id}.jsx`));
    const module = path ? built[path] : Object.hasOwn(runtime, id) ? runtime[id] : null;

    return module?.default ?? null;
}
