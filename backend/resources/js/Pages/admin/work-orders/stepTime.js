import { __, parseTimestamp } from '../../../lib/i18n';

/**
 * Seconds a finished step took, read from its timestamps; null when either is
 * missing or unreadable. The stored `duration_minutes` is whole minutes, so a
 * step done in a few seconds would otherwise read "0 min".
 */
export function stepSeconds(step) {
    if (!step?.started_at || !step?.completed_at) return null;
    const ms = parseTimestamp(step.completed_at).getTime() - parseTimestamp(step.started_at).getTime();
    return Number.isFinite(ms) && ms >= 0 ? Math.round(ms / 1000) : null;
}

/** "5 s", "3 min 12 s", "1 h 5 min". */
export function formatStepTime(seconds) {
    if (seconds < 60) return __(':n s', { n: seconds });
    const minutes = Math.floor(seconds / 60);
    if (minutes < 60) {
        const rest = seconds % 60;
        return rest ? __(':m min :s s', { m: minutes, s: rest }) : __(':n min', { n: minutes });
    }
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return m ? __(':h h :m min', { h, m }) : __(':h h', { h });
}

/** "est. 5 min", in the same units as the time a step took. */
export function formatEstimate(minutes) {
    return `${__('est.')} ${formatStepTime(Math.round(minutes * 60))}`;
}

/**
 * A finished step's time against its estimate: the label ("3 min 12 s / est.
 * 5 min") and whether it ran over. Null while the step has no duration yet.
 * An estimate of 0 counts as none, so a step is never "over" a missing one.
 */
export function finishedStepTime(step, estimated) {
    const actual = step?.duration_minutes ?? null;
    if (actual == null) return null;
    const seconds = stepSeconds(step);
    const hasEstimate = estimated > 0;
    const overTime = hasEstimate && (seconds != null ? seconds > estimated * 60 : actual > estimated);
    const took = seconds != null ? formatStepTime(seconds) : __(':n min', { n: actual });
    return { label: hasEstimate ? `${took} / ${formatEstimate(estimated)}` : took, overTime };
}
