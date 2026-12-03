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
