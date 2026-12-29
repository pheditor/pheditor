import { setupUpload } from './upload.js';
import { setupHistory } from './history.js';
import { setupTerminal } from './terminal.js';
import { setupTabs } from './tabs.js';
import { setupQuickOpen } from './quickopen.js';

const element = (id) => document.getElementById(id);

/**
 * Connects the file tree, menu actions and dialogs to the editor.
 *
 * @param {{view: import('@codemirror/view').EditorView, createState: Function, display: Function, extensions: Function, onOpen: Function}} options
 * @returns {Object<string, Function>} The commands used by the keyboard shortcuts.
 */
export function startFiles({ view, createState, display, extensions, onOpen }) {
    const { token } = document.querySelector('.workspace').dataset;
    let selected = { path: '', folder: true };
    const expanded = new Set();
    let leaving = false;
    let toastTimer;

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


    const select = (entry) => {
        const button = entry.path === ''
            ? element('root')
            : [...element('tree').querySelectorAll('button')].find((item) => item.dataset.path === entry.path);

        selected = entry;
        document.querySelector('.files [aria-current]')?.removeAttribute('aria-current');
        button?.setAttribute('aria-current', 'true');
        document.querySelectorAll('[data-action="rename"], [data-action="delete"]').forEach((action) => {
            action.disabled = entry.path === '';
        });
    };

    const tabs = setupTabs({
        view,
        createState,
        display,
        request,
        notify,
        confirmDiscard,
        onChange: (path) => path && select({ path, folder: false }),
    });

    const openFile = async (path) => {
        if (await tabs.open(path)) {
            onOpen();
            view.focus();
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
                button.dataset.path = entry.path;
                item.append(button);

                const expand = () => {
                    const children = document.createElement('ul');

                    item.append(children);
                    expanded.add(entry.path);
                    renderDirectory(children, entry.path);
                };

                button.addEventListener('click', () => {
                    select(entry);


                    if (!entry.folder) {
                        openFile(entry.path);
                    } else if (item.lastChild !== button) {
                        item.lastChild.remove();
                        expanded.delete(entry.path);
                    } else {
                        expand();
                    }
                });
                button.addEventListener('contextmenu', (event) => {
                    event.preventDefault();
                    select(entry);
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

        const affected = changes ? tabs.affected(path) : [];


        if (!(await tabs.discard(affected))) {
            return;
        }

        try {
            await request(action, data);

            const reopen = action === 'rename' && !folder && tabs.current() === path;

            if (changes) {
                tabs.remove(affected);
                select({ path: '', folder: true });
            } else {
                expanded.add(data.path);
            }

            refresh();

            if (action === 'create') {
                openFile(`${data.path}/${data.name}`.replace(/^\//, ''));
            } else if (reopen) {
                openFile(`${parentOf(path)}/${data.name}`.replace(/^\//, ''));
            }
        } catch (error) {
            notify(error.message, true);
        }
    };

    const trigger = (action) => {
        const button = document.querySelector(`[data-action="${action}"]`);


        if (!button.hidden && !button.disabled) {
            button.click();
        }
    };

    element('save').addEventListener('click', tabs.save);
    element('reopen').addEventListener('click', tabs.reload);
    element('close').addEventListener('click', () => tabs.close());
    element('refresh').addEventListener('click', refresh);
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
    const quickOpen = setupQuickOpen({ request, notify, open: openFile });
    setupTerminal({ request });


    element('goto-file').addEventListener('click', quickOpen);
    element('history').addEventListener('click', () => openHistory(tabs.current()));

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

        if (menu.matches(':popover-open') && !event.ctrlKey && !event.metaKey && !event.altKey && button && !button.disabled && !button.hidden) {
            event.preventDefault();
            button.click();
        }
    });

    element('logout-dialog').addEventListener('submit', (event) => {
        leaving = event.submitter.value === 'logout';
    });
    addEventListener('beforeunload', (event) => {
        if (!leaving && tabs.hasUnsaved()) {
            event.preventDefault();
        }
    });

    select(selected);
    refresh();

    return {
        quickOpen,
        save: tabs.save,
        closeTab: () => tabs.close(),
        selectTab: tabs.select,
        cycleTab: tabs.cycle,
        renameSelected: () => trigger('rename'),

        deleteSelected: () => trigger('delete'),
    };
}