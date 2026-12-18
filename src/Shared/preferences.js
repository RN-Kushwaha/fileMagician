/** Browser-local tool preferences. Invalid or unavailable storage uses defaults. */
export function preference(key, fallback) {
    try { const value = localStorage.getItem('fileMagician.' + key); return value === null ? fallback : value; }
    catch { return fallback; }
}
export function setPreference(key, value) {
    try { localStorage.setItem('fileMagician.' + key, String(value)); return true; }
    catch { return false; }
}
