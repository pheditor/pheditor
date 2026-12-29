import { languageFor } from './languages.js';
import { setupUpload } from './upload.js';
import { setupHistory } from './history.js';
import { setupTerminal } from './terminal.js';

const element = (id) => document.getElementById(id);

/**
 * Connects the file tree, menu actions and dialogs to the editor.
 *
 * @param {{view: import('@codemirror/view').EditorView, createState: Function, extensions: Function, onOpen: Function}} options
 */
export function startFiles({ view, createState, extensions, onOpen }) {
    const { token } = document.querySelector('.workspace').dataset;
    let file = null;
    let selected = { path: '', folder: true };
    const expanded = new Set();
    let saved = view.state.doc;
    let saving = false;
    let toastTimer;

    const isDirty = () => file !== null && !view.state.doc.eq(saved);
    const markDirty = () => element('tab').classList.toggle('dirty', isDirty());

    const notify = (message, failed = false) => {
        element('toast').textContent = message;
        element('toast').classList.toggle('error', failed);
        element('toast').hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => (element('toast').hidden = true), 4000);
    };

    const request = async (action, data) => {
        const response = await fetch(location.pathname, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
            body: JSON.stringify({ action, ...data }),

        });
        const result = await response.json().catch(() => ({ error: 'Unexpected server response.' }));

        if (!response.ok || result.error) {
            throw new Error(result.error);
        }

        return result;
    };

    const confirmDiscard = () => {
        const dialog = element('discard-dialog');

        if (!isDirty()) {
            return Promise.resolve(true);
        }

        dialog.returnValue = '';
        dialog.showModal();

        return new Promise((resolve) => {
            dialog.addEventListener('close', () => resolve(dialog.returnValue === 'discard'), { once: true });
        });
    };
    /**
     * Shows a confirmation dialog, or a text prompt when a value is given.
     *
     * @param {{title: string, accept: string, message?: string, value?: string, destructive?: boolean}} options
     * @returns {Promise<string|boolean|null>} The entered text or true when accepted, null when cancelled.
     */
    const ask = ({ title, accept, message = '', value = null, destructive = false }) => {
        const dialog = element('ask-dialog');
        const input = element('ask-input');
        const isPrompt = value !== null;


        element('ask-title').textContent = title;
        element('ask-message').textContent = message;
        element('ask-message').hidden = message === '';
        element('ask-accept').textContent = accept;
        element('ask-accept').classList.toggle('destructive', destructive);
        input.hidden = input.disabled = !isPrompt;
        input.value = value ?? '';
        dialog.returnValue = '';
        dialog.showModal();

        if (isPrompt) {
            input.focus();
            input.select();
        } else {
            dialog.querySelector('[data-close]').focus();
        }

        return new Promise((resolve) => {
            dialog.addEventListener('close', () => {
                const accepted = dialog.returnValue === 'ok';

                resolve(accepted ? (isPrompt ? input.value : true) : null);
            }, { once: true });
        });
    };
    const parentOf = (path) => path.slice(0, Math.max(path.lastIndexOf('/'), 0));

    const select = (entry, button = element('root')) => {

        selected = entry;
        document.querySelector('.files [aria-current]')?.removeAttribute('aria-current');
        button.setAttribute('aria-current', 'true');
        document.querySelectorAll('[data-action="rename"], [data-action="delete"]').forEach((action) => {
            action.disabled = entry.path === '';
        });
    };

    const show = (path, content = '', hash = '') => {
        file = path ? { path, hash, eol: content.includes('\r\n') ? '\r\n' : '\n' } : null;
        view.setState(createState(content, path));
        saved = view.state.doc;
        element('tab').textContent = path.split('/').pop() || 'No file';
        element('path').textContent = `/${path}`;
        element('language').textContent = languageFor(path).name;
        element('history').disabled = element('reopen').disabled = element('close').disabled = element('save').disabled = !file;
        markDirty();
    };

    const load = async (path) => {
        try {
            const { content, hash } = await request('open', { path });

            show(path, content, hash);
            onOpen();
            view.focus();
        } catch (error) {
            notify(error.message, true);
        }
    };

    const save = async () => {
        if (saving || !isDirty()) {
            return;
        }

        const target = file;
        const { doc } = view.state;
        saving = true;

        try {
            const content = doc.sliceString(0, doc.length, target.eol);

            target.hash = (await request('save', { path: target.path, content, hash: target.hash })).hash;

            if (file === target) {
                saved = doc;

                markDirty();
            }

            notify('File saved.');
        } catch (error) {
            notify(error.message, true);
        } finally {
            saving = false;
        }
    };

    const filter = () => {
        const query = element('search').value.trim().toLowerCase();

        [...element('tree').querySelectorAll('li')].reverse().forEach((item) => {
            const matches = item.firstChild.textContent.toLowerCase().includes(query);

            item.hidden = !matches && !item.querySelector('li:not([hidden])');
        });
    };
    const renderDirectory = async (list, path) => {
        try {
            const { entries } = await request('list', { path });

            list.replaceChildren(...entries.map((entry) => {
                const item = document.createElement('li');
                const button = document.createElement('button');

                button.type = 'button';
                button.className = `ghost ${entry.folder ? 'folder' : 'file'}`;
                button.textContent = entry.name;
                item.append(button);

                const expand = () => {
                    const children = document.createElement('ul');

                    item.append(children);
                    expanded.add(entry.path);
                    renderDirectory(children, entry.path);
                };

                button.addEventListener('click', async () => {
                    select(entry, button);


                    if (!entry.folder) {
                        if (await confirmDiscard()) {
                            load(entry.path);
                        }
                    } else if (item.lastChild !== button) {
                        item.lastChild.remove();
                        expanded.delete(entry.path);
                    } else {
                        expand();
                    }
                });
                button.addEventListener('contextmenu', (event) => {
                    event.preventDefault();
                    select(entry, button);
                    element('file-menu').showPopover();
                });

                if (entry.path === selected.path) {
                    button.setAttribute('aria-current', 'true');
                }

                if (entry.folder && expanded.has(entry.path)) {
                    expand();
                }

                return item;
            }));
            filter();
        } catch (error) {
            notify(error.message, true);
        }
    };


    const refresh = () => renderDirectory(element('tree'), '');

    const manage = async (action) => {
        const { path, folder } = selected;
        const changes = action === 'rename' || action === 'delete';
        const data = { path: changes || folder ? path : parentOf(path) };

        if (action === 'delete') {
            const confirmed = await ask({
                title: folder ? 'Delete folder?' : 'Delete file?',
                message: path,

                accept: 'Delete',
                destructive: true,
            });

            if (!confirmed) {
                return;
            }
        } else {
            const dialogs = {
                create: { title: 'New file', accept: 'Create', value: 'new-file.php' },
                mkdir: { title: 'New directory', accept: 'Create', value: 'new-dir' },
                rename: { title: 'Rename', accept: 'Rename', value: path.split('/').pop() },
            };

            data.name = await ask(dialogs[action]);

            if (!data.name) {
                return;
            }
        }

        const affectsOpen = changes && file !== null && (file.path === path || file.path.startsWith(`${path}/`));

        if (affectsOpen && !(await confirmDiscard())) {
            return;
        }

        try {
            await request(action, data);

            if (affectsOpen) {

                show('');
            }

            if (changes) {
                select({ path: '', folder: true });
            } else {
                expanded.add(data.path);
            }

            refresh();

            if (action === 'create' && await confirmDiscard()) {
                load(`${data.path}/${data.name}`.replace(/^\//, ''));
            }
        } catch (error) {
            notify(error.message, true);
        }
    };


    element('save').addEventListener('click', save);
    element('refresh').addEventListener('click', () => renderDirectory(element('tree'), ''));
    element('reopen').addEventListener('click', async () => {
        if (await confirmDiscard()) {
            load(file.path);
        }
    });
    element('close').addEventListener('click', async () => {
        if (await confirmDiscard()) {
            show('');
        }
    });
    document.querySelectorAll('[data-action]').forEach((button) => {
        const { action } = button.dataset;


        button.addEventListener('click', () => (action === 'upload' ? openUpload() : manage(action)));
    });
    document.querySelectorAll('dialog [data-close]').forEach((button) => {
        button.addEventListener('click', () => button.closest('dialog').close());
    });

    element('root').addEventListener('click', () => select({ path: '', folder: true }));

    const openUpload = setupUpload({
        token,
        notify,
        targetFolder: () => (selected.folder ? selected.path : parentOf(selected.path)),
        onUploaded: (path) => {
            expanded.add(path);
            refresh();
        },
    });
    const openHistory = setupHistory({ view, request, notify, extensions });
    setupTerminal({ request });

    element('history').addEventListener('click', () => openHistory(file.path));

    element('search').addEventListener('input', filter);

    element('password').addEventListener('click', () => {
        const dialog = element('password-dialog');

        dialog.returnValue = '';
        dialog.querySelector('form').reset();
        dialog.showModal();
    });

    element('password-dialog').addEventListener('close', async ({ target }) => {
        if (target.returnValue !== 'change') {

            return;
        }

        const data = Object.fromEntries(new FormData(target.querySelector('form')));

        if (data.password !== data.confirmation) {
            notify('The passwords do not match.', true);

            return;
        }

        try {
            await request('password', data);
            notify('Password changed.');
        } catch (error) {
            notify(error.message, true);
        }
    });

    document.addEventListener('keydown', (event) => {
        const menu = element('file-menu');
        const button = menu.querySelector(`[data-key="${event.code}"]`);

        if (menu.matches(':popover-open') && !event.ctrlKey && !event.metaKey && button && !button.disabled && !button.hidden) {
            event.preventDefault();
            button.click();
        }
    });

    document.addEventListener('pheditor:change', markDirty);
    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && !event.altKey && event.code === 'KeyS') {
            event.preventDefault();
            if (!document.querySelector('dialog[open]')) {

                save();
            }

        }
    });

    element('logout-dialog').addEventListener('submit', (event) => {
        if (event.submitter.value === 'logout') {
            saved = view.state.doc;
        }
    });
    addEventListener('beforeunload', (event) => {
        if (isDirty()) {
            event.preventDefault();
        }
    });

    show('');
    select(selected);
    renderDirectory(element('tree'), '');
}