const prefix = `pheditor.draft:${location.pathname}:`;
let disabled = false;

/**
 * Keeps unsaved text in the browser; storage errors (quota, private mode) are ignored.
 */
export function read(path) {
    try {
        return JSON.parse(localStorage.getItem(prefix + path));
    } catch {
        return null;
    }
}

export function write(path, draft) {
    if (disabled) {
        return;
    }

    try {
        localStorage.setItem(prefix + path, JSON.stringify(draft));
    } catch {
        // An older draft would be misleading.
        remove(path);
    }
}

export function remove(path) {
    try {
        localStorage.removeItem(prefix + path);
    } catch {}

}

export function paths() {
    try {
        return Object.keys(localStorage).filter((key) => key.startsWith(prefix)).map((key) => key.slice(prefix.length));
    } catch {
        return [];
    }
}

export function clear() {
    disabled = true;
    paths().forEach(remove);
}