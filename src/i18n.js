const strings = JSON.parse(document.getElementById('i18n').textContent);

export const locale = document.documentElement.lang;

/**

 * Translates a key and fills its {placeholders}.
 *
 * @param {string} key
 * @param {Object<string, string|number>} params
 * @returns {string}
 */
export function t(key, params = {}) {
    return (strings[key] ?? key).replace(/\{(\w+)\}/g, (match, name) => params[name] ?? match);
}
export const phrases = Object.fromEntries(Object.entries(strings)
    .filter(([key]) => key.startsWith('cm.'))
    .map(([key, value]) => [key.slice(3), value]));