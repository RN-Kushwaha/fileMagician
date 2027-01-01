/** Browser-local tool preferences. Invalid or unavailable storage uses defaults. */
export function preference(key, fallback) {
    try { const value = localStorage.getItem('fileMagician.' + key); return value === null ? fallback : value; }
    catch { return fallback; }
}
export function setPreference(key, value) {
    try { writeLocalPreference('fileMagician.' + key, value); return true; }
    catch { return false; }
}

/** Keep mounted views in sync along with other tabs. */
export function writeLocalPreference(key, value) {
    const newValue = String(value);
    localStorage.setItem(key, newValue);
    window.dispatchEvent(new StorageEvent('storage', {key, newValue}));
}

// Scope update checks to this installation when several share an origin.
export const dailyUpdatesKey = () => 'dailyUpdates.' + document.body.dataset.routeBase;
export const dailyUpdatesEnabled = () => preference(dailyUpdatesKey(), '1') !== '0';
