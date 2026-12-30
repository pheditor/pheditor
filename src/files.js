import { EditorView } from '@codemirror/view';
import { setupUpload } from './upload.js';
import { setupHistory } from './history.js';
import { setupTerminal } from './terminal.js';
import { setupTabs } from './tabs.js';
import { setupQuickOpen } from './quickopen.js';
import { setupSearch } from './search.js';
import { setupExtras } from './extras.js';
import { t } from './i18n.js';
import { setupCompare } from './compare.js';
import * as drafts from './drafts.js';
import { setupSignIn } from './signin.js';
import { setupTreeDrag } from './drag.js';

const element = (id) => document.getElementById(id);

/**
 * Connects the file tree, menu actions and dialogs to the editor.
 *
 * @param {{view: import('@codemirror/view').EditorView, createState: Function, display: Function, extensions: Function, onOpen: Function}} options
 * @returns {Object<string, Function>} The commands used by the keyboard shortcuts.
 */
export function startFiles({ view, createState, display, extensions, onOpen }) {
    const session = setupSignIn();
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


    const request = async (action, data, { passive = false } = {}) => {
        const response = await fetch(location.pathname, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': session.token(), ...(passive && { 'X-Pheditor-Passive': '1' }) },
            body: JSON.stringify({ action, ...data }),
        });
        const result = await response.json().catch(() => ({ error: t('unexpected_response') }));

        if (response.status === 401 && result.expired && !passive) {
            await session.renew(result.totp).catch(() => {
                throw new Error(result.error);
            });

            return request(action, data);
        }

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
        document.querySelectorAll('[data-action="rename"], [data-action="delete"], #move, #copy').forEach((action) => {
            action.disabled = entry.path === '';
        });
    };

    const tabs = setupTabs({
        view,
        createState,
        display,
        request,
        notify,
        ask,
        confirmDiscard,
        compare: setupCompare(extensions),
        onChange: (path) => path && select({ path, folder: false }),
    });

    const openFile = async (path, pinned = false) => {
        if (await tabs.open(path, pinned)) {
            onOpen();

            view.focus();
        }
    };
    const reveal = async (path, { line, before, match }) => {
        await openFile(path);

        const { doc } = view.state;

        if (tabs.current() !== path || line > doc.lines) {
            return;
        }

        const target = doc.line(line);
        const index = target.text.indexOf(before + match);
        const from = index < 0 ? target.from : target.from + index + before.length;

        view.dispatch({
            selection: { anchor: from, head: index < 0 ? from : from + match.length },
            effects: EditorView.scrollIntoView(from, { y: 'center' }),

        });
    };

    const placeMenu = (x, y) => {
        const menu = element('context-menu');

        menu.style.left = `${Math.max(Math.min(x, innerWidth - menu.offsetWidth - 8), 8)}px`;
        menu.style.top = `${Math.max(Math.min(y, innerHeight - menu.offsetHeight - 8), 8)}px`;
    };
    const openContextMenu = (x, y) => {
        const menu = element('context-menu');
        const kind = selected.folder ? 'folder' : 'file';

        menu.dataset.kind = selected.path === '' ? 'root' : kind;
        menu.classList.remove('expanded');
        menu.showPopover();
        placeMenu(x, y);
    };
    const showMenu = ({ buttons, clientX, clientY }) => {
        const show = () => openContextMenu(clientX, clientY);

        if (buttons) {
            addEventListener('pointerup', () => setTimeout(show), { once: true });
        } else {
            show();
        }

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
                button.draggable = !element('move').hidden;
                item.append(button);

                const expand = () => {
                    const children = document.createElement('ul');

                    item.append(children);
                    expanded.add(entry.path);
                    renderDirectory(children, entry.path);
                };

                button.addEventListener('click', () => {
                    select(entry);
                    button.focus();


                    if (!entry.folder) {
                        openFile(entry.path);
                    } else if (item.lastChild !== button) {
                        item.lastChild.remove();
                        expanded.delete(entry.path);
                    } else {
                        expand();
                    }
                });
                button.addEventListener('dblclick', () => {
                    if (!entry.folder) {
                        openFile(entry.path, true);
                    }
                });
                button.addEventListener('contextmenu', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    select(entry);
                    showMenu(event);
                });

                if (entry.path === selected.path) {
                    button.setAttribute('aria-current', 'true');
                }

                if (entry.folder && expanded.has(entry.path)) {
                    expand();
                }

                return item;
            }));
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
                title: t(folder ? 'delete_folder_title' : 'delete_file_title'),
                message: path,
                accept: t('delete'),
                destructive: true,
            });

            if (!confirmed) {
                return;
            }
        } else {
            const dialogs = {
                create: { title: t('new_file'), accept: t('create'), value: 'new-file.php' },
                mkdir: { title: t('new_dir'), accept: t('create'), value: 'new-dir' },
                rename: { title: t('rename'), accept: t('rename'), value: path.split('/').pop() },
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
            const pinned = !tabs.isPreview(path);

            if (changes) {
                tabs.remove(affected);
                select({ path: '', folder: true });
            } else {
                expanded.add(data.path);
            }

            refresh();

            if (action === 'create') {
                openFile(`${data.path}/${data.name}`.replace(/^\//, ''), true);
            } else if (reopen) {
                openFile(`${parentOf(path)}/${data.name}`.replace(/^\//, ''), pinned);
            }
        } catch (error) {
            notify(error.message, true);
        }
    };
    /**
     * Moves a dragged file or folder into another folder after a confirmation.
     *
     * @param {{path: string, folder: boolean}} source
     * @param {string} parent
     */
    const moveEntry = async ({ path }, parent) => {
        const name = path.split('/').pop();
        const target = parent ? `${parent}/${name}` : name;
        const accepted = await ask({
            title: t('move'),
            message: t('move_confirm', { path: `/${path}`, folder: `/${parent}` }),
            accept: t('move'),

        });

        if (!accepted) {
            return;
        }

        const affected = tabs.affected(path);

        if (!(await tabs.discard(affected))) {
            return;
        }

        const current = tabs.current();
        const pinned = !tabs.isPreview(current);
        const reopen = affected.some((tab) => tab.path === current);

        try {
            await request('move', { path, target });
            tabs.remove(affected);

            [...expanded]
                .filter((folder) => folder === path || folder.startsWith(`${path}/`))
                .forEach((folder) => {
                    expanded.delete(folder);
                    expanded.add(target + folder.slice(path.length));
                });

            if (parent) {
                expanded.add(parent);
            }

            select({ path: '', folder: true });

            refresh();

            if (reopen) {
                openFile(target + current.slice(path.length), pinned);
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
    document.querySelector('.files').addEventListener('contextmenu', (event) => {
        event.preventDefault();
        select({ path: '', folder: true });
        showMenu(event);
    });
    element('tree-actions').addEventListener('click', ({ currentTarget }) => {
        const { left, bottom } = currentTarget.getBoundingClientRect();

        openContextMenu(left, bottom);
    });
    element('context-more').addEventListener('click', () => {
        const menu = element('context-menu');

        menu.classList.add('expanded');
        placeMenu(parseFloat(menu.style.left), parseFloat(menu.style.top));
    });

    const openUpload = setupUpload({
        session,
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
    setupSearch({
        request,
        notify,
        ask,
        tabs,
        reveal,
        selection: () => view.state.sliceDoc(view.state.selection.main.from, view.state.selection.main.to),
    });
    setupExtras({
        request,
        notify,
        ask,
        tabs,
        selected: () => selected,
        onChanged: (moved) => {
            if (moved) {
                select({ path: '', folder: true });
            }

            refresh();
        },
    });
    setupTreeDrag({ move: moveEntry });


    element('goto-file').addEventListener('click', quickOpen);
    element('history').addEventListener('click', () => openHistory(tabs.current()));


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
            notify(t('passwords_mismatch'), true);

            return;
        }

        try {
            await request('password', data);
            notify(t('password_changed'));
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

        if (leaving) {
            drafts.clear();
        }
    });
    let modifierHeld = false;
    const trackModifier = ({ ctrlKey, metaKey }) => (modifierHeld = ctrlKey || metaKey);

    addEventListener('keydown', trackModifier, true);
    addEventListener('keyup', trackModifier, true);

    addEventListener('blur', () => (modifierHeld = false));
    addEventListener('beforeunload', (event) => {
        if (!leaving && (modifierHeld || tabs.hasUnsaved())) {
            event.preventDefault();
        }
    });

    select(selected);
    refresh();
    tabs.recoverDrafts();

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