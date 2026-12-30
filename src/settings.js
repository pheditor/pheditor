const storageKey = 'pheditor.settings';
const fontSizes = [11, 12, 13, 14, 15, 16, 18, 20, 22, 24];
const defaultFontSize = 13;
const element = (id) => document.getElementById(id);
let values = stored();

/**
 * @returns {{fontSize: number, lineWrap: boolean, autoCheck: boolean}} The preferences of this browser.
 */
export function settings() {
    return values;
}

/**
 * @returns {{fontSize: number, lineWrap: boolean, autoCheck: boolean}} The saved preferences with defaults applied.
 */
function stored() {
    let saved = null;

    try {
        saved = JSON.parse(localStorage.getItem(storageKey));
    } catch {}

    return {
        fontSize: fontSizes.includes(saved?.fontSize) ? saved.fontSize : defaultFontSize,
        lineWrap: saved?.lineWrap !== false,
        autoCheck: saved?.autoCheck !== false,
    };
}

/**

 * Applies the preferences to the page and announces them to the editor.
 */
function apply() {
    document.documentElement.style.setProperty('--editor-font-size', `${values.fontSize}px`);
    document.dispatchEvent(new Event('pheditor:settings'));
}

/**
 * Connects the settings dialog.
 */
export function setupSettings() {
    const fontSize = element('setting-font-size');
    const lineWrap = element('setting-line-wrap');
    const autoCheck = element('setting-auto-check');

    const show = () => {
        fontSize.value = String(values.fontSize);
        lineWrap.checked = values.lineWrap;
        autoCheck.checked = values.autoCheck;
    };

    fontSize.replaceChildren(...fontSizes.map((size) => new Option(`${size} px`, size)));

    element('settings').addEventListener('click', () => {
        show();
        element('settings-dialog').showModal();
    });
    element('settings-dialog').addEventListener('change', () => {
        values = { fontSize: Number(fontSize.value), lineWrap: lineWrap.checked, autoCheck: autoCheck.checked };
        apply();

        try {

            localStorage.setItem(storageKey, JSON.stringify(values));
        } catch {}
    });
    addEventListener('storage', (event) => {
        if (event.key === storageKey) {
            values = stored();
            show();
            apply();
        }
    });
    apply();
}