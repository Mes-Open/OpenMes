import { __, formatDateTime } from './i18n';

/**
 * What is known of the running build (#248), as one line:
 * "OpenMES v0.29.3 · commit 8f90f82… · built 11.12.2026 15:34". The commit and
 * the date are left out when the image was built without them.
 */
export function buildSummary(version, build) {
    return [
        `OpenMES ${version}`,
        build?.commit ? __('commit :sha', { sha: build.commit }) : null,
        build?.built_at ? __('built :date', { date: formatDateTime(build.built_at) }) : null,
    ].filter(Boolean).join(' · ');
}
