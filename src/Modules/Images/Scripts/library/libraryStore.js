/* Browser-local design assets shared by the Image Editor and Page Builder. */
export const scope = document.body.dataset.routeBase || '/';
let database;

function openLibrary() {
    database ??= new Promise((resolve, reject) => {
        const request = indexedDB.open('fileMagician.imageIcons', 1);
        request.onupgradeneeded = () => request.result.createObjectStore('libraries');
        request.onsuccess = () => {
            const db = request.result;
            db.onversionchange = () => {
                db.close();
                database = undefined;
            };
            resolve(db);
        };
        request.onerror = () => reject(request.error);
    }).catch(error => {
        database = undefined;
        throw error;
    });
    return database;
}

export async function readIcons() {
    return readItems(scope);
}

export function readPresets() {
    return readItems('presets:' + scope);
}

async function readItems(key) {
    const db = await openLibrary();
    return new Promise((resolve, reject) => {
        const request = db.transaction('libraries').objectStore('libraries').get(key);
        request.onsuccess = () => resolve(request.result ?? []);
        request.onerror = () => reject(request.error);
    });
}

// Read and write in one transaction so separate editor tabs cannot overwrite one another.
export async function updateItems(key, change) {
    const db = await openLibrary();
    return new Promise((resolve, reject) => {
        const transaction = db.transaction('libraries','readwrite');
        const store = transaction.objectStore('libraries');
        const lookup = store.get(key);
        let icons, error;
        lookup.onsuccess = () => {
            try {
                icons = change(lookup.result ?? []);
                store.put(icons,key);
            } catch (reason) {
                error = reason;
                transaction.abort();
            }
        };
        transaction.oncomplete = () => resolve(icons);
        transaction.onabort = () => reject(error ?? transaction.error);
    });
}

