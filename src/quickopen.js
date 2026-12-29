import { t } from './i18n.js';
const element = (id) => document.getElementById(id);
const resultLimit = 50;

/**
 * Ranks how well a path matches a query, lower is better and -1 means no match.
 *
 * @param {string} path
 * @param {string} query
 * @returns {number}
 */
function rank(path, query) {
    const lower = path.toLowerCase();
    const name = lower.slice(lower.lastIndexOf('/') + 1);

    if (name.startsWith(query)) {
        return 0;
    }

    if (name.includes(query)) {

        return 1;
    }

    if (lower.includes(query)) {
        return 2;
    }

    let position = 0;

    for (const character of query) {
        position = lower.indexOf(character, position) + 1;

        if (position === 0) {
            return -1;
        }
    }

    return 3;
}

/**
 * Connects the "go to file" dialog.
 *
 * @param {{request: Function, notify: Function, open: (path: string) => void}} options
 * @returns {() => Promise<void>} Opens the dialog.
 */
export function setupQuickOpen({ request, notify, open }) {
    const dialog = element('quick-dialog');
    const input = element('quick-input');
    const list = element('quick-list');
    const status = element('quick-status');
    let files = [];

    let matches = [];
    let index = 0;
    let truncated = false;

    const highlight = () => {
        [...list.children].forEach((item, position) => item.setAttribute('aria-selected', String(position === index)));
        list.children[index]?.scrollIntoView({ block: 'nearest' });
        input.setAttribute('aria-activedescendant', list.children[index]?.id ?? '');
    };

    const choose = () => {
        const path = matches[index];

        if (path) {
            dialog.close();
            open(path);
        }
    };

    const render = () => {
        const query = input.value.trim().toLowerCase();

        matches = files
            .map((path) => [rank(path, query), path])
            .filter(([score]) => score >= 0)
            .sort((a, b) => a[0] - b[0] || a[1].length - b[1].length)
            .slice(0, resultLimit)
            .map(([, path]) => path);
        index = 0;

        list.replaceChildren(...matches.map((path, position) => {
            const item = document.createElement('li');

            const name = document.createElement('b');
            const folder = document.createElement('small');
            const slash = path.lastIndexOf('/');

            item.id = `quick-item-${position}`;
            item.setAttribute('role', 'option');
            name.dir = folder.dir = 'auto';
            name.textContent = path.slice(slash + 1);
            folder.textContent = path.slice(0, Math.max(slash, 0));
            item.append(name, folder);
            item.addEventListener('click', () => {
                index = position;
                choose();
            });

            return item;
        }));

        status.textContent = matches.length === 0 ? t('no_matching_files') : (truncated ? t('not_all_listed') : '');
        highlight();
    };

    input.addEventListener('input', render);
    input.addEventListener('keydown', (event) => {
        if (event.isComposing) {
            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            choose();
        } else if ((event.key === 'ArrowUp' || event.key === 'ArrowDown') && matches.length) {

            event.preventDefault();
            index = (index + (event.key === 'ArrowUp' ? -1 : 1) + matches.length) % matches.length;
            highlight();
        }
    });
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });
    dialog.addEventListener('close', () => {
        files = [];
        matches = [];
        list.replaceChildren();
    });

    return async () => {
        input.value = '';
        status.textContent = t('loading');
        dialog.showModal();

        try {
            const result = await request('files');

            if (dialog.open) {
                ({ files, truncated } = result);
                render();
            }
        } catch (error) {
            dialog.close();
            notify(error.message, true);
        }

    };
}