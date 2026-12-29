import { EditorView } from '@codemirror/view';
import { languageFor } from './languages.js';

const element = (id) => document.getElementById(id);
const maxTabs = 12;
const maxLoaded = 5;

/**
 * Manages the open files; all tabs share one editor view and only recent or unsaved ones keep their state.
 *
 * @param {{view: EditorView, createState: Function, display: Function, request: Function, notify: Function, confirmDiscard: Function, onChange: (path: string) => void}} options
 */
export function setupTabs({ view, createState, display, request, notify, confirmDiscard, onChange }) {
    let tabs = [];

    let active = null;
    let wanted = '';
    let clock = 0;

    const documentOf = (tab) => (tab === active ? view.state.doc : tab.state.doc);
    const isDirty = (tab) => tab.state !== null && !documentOf(tab).eq(tab.saved);
    const mark = (tab) => tab.node?.classList.toggle('dirty', isDirty(tab));

    const labelOf = (tab) => {
        const parts = tab.path.split('/');
        const name = parts.pop();
        const repeated = tabs.some((other) => other !== tab && other.path.split('/').pop() === name);

        return repeated && parts.length ? `${name} — ${parts.at(-1)}` : name;
    };

    const render = () => {
        element('tabs').replaceChildren(...tabs.map((tab) => {
            const item = document.createElement('div');
            const open = document.createElement('button');
            const closer = document.createElement('button');

            item.className = `tab${tab === active ? ' active' : ''}`;
            open.type = closer.type = 'button';
            open.setAttribute('role', 'tab');
            open.setAttribute('aria-selected', String(tab === active));
            open.title = `/${tab.path}`;
            open.dir = 'auto';
            open.textContent = labelOf(tab);
            closer.className = 'close';
            closer.title = 'Close (Alt+W)';
            closer.setAttribute('aria-label', `Close ${tab.path}`);


            open.addEventListener('click', () => show(tab));
            closer.addEventListener('click', () => close(tab));
            item.addEventListener('auxclick', (event) => {
                if (event.button === 1) {
                    event.preventDefault();
                    close(tab);
                }
            });

            item.append(open, closer);
            tab.node = item;
            mark(tab);

            return item;
        }));

        active?.node.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    };

    const status = () => {
        const path = active?.path ?? '';

        element('path').textContent = `/${path}`;
        element('language').textContent = languageFor(path).name;
        element('history').disabled = element('reopen').disabled = element('close').disabled = element('save').disabled = !active;
        onChange(path);
    };

    const build = (tab, { content, hash }) => {
        tab.hash = hash;
        tab.eol = content.includes('\r\n') ? '\r\n' : '\n';

        tab.state = createState(content, tab.path);
        tab.saved = tab.state.doc;
        tab.scroll = null;
    };

    const release = () => {
        tabs.filter((tab) => tab !== active && tab.state !== null && !isDirty(tab))
            .sort((a, b) => b.used - a.used)
            .slice(maxLoaded - 1)
            .forEach((tab) => {
                tab.position = tab.state.selection.main.head;
                tab.state = tab.saved = tab.scroll = null;
            });
    };

    const activate = async (tab) => {
        if (tab.state === null) {
            const result = await request('open', { path: tab.path });

            if (tab.state === null) {
                build(tab, result);

                const anchor = Math.min(tab.position, tab.state.doc.length);

                tab.state = tab.state.update({ selection: { anchor } }).state;
                tab.scroll = EditorView.scrollIntoView(anchor, { y: 'center' });
            }
        }

        if (wanted !== tab.path || !tabs.includes(tab)) {
            return;
        }


        if (active !== tab) {
            if (active) {
                active.state = view.state;
                active.scroll = view.scrollSnapshot();
            }

            active = tab;
            display(tab.state, tab.scroll);
        }

        tab.used = ++clock;
        release();
        render();
        status();
    };

    const show = async (tab) => {
        wanted = tab.path;

        try {
            await activate(tab);
        } catch (error) {
            notify(error.message, true);
        }
    };

    const blank = () => {
        active = null;
        wanted = '';
        display(createState());
        render();

        status();
    };

    const remove = (closing) => {
        const index = tabs.indexOf(active);

        tabs = tabs.filter((tab) => !closing.includes(tab));

        if (!closing.includes(active)) {
            render();

            return;
        }

        blank();

        const next = tabs[Math.min(index, tabs.length - 1)];

        if (next) {
            show(next);
        }
    };

    const close = async (tab = active) => {
        if (!tab) {
            return;
        }

        if (isDirty(tab)) {
            await show(tab);

            if (!(await confirmDiscard())) {

                return;
            }
        }

        remove([tab]);
    };

    const open = async (path) => {
        wanted = path;

        try {
            let tab = tabs.find((item) => item.path === path);

            if (!tab) {
                const result = await request('open', { path });

                if (wanted !== path) {
                    return false;
                }

                if (tabs.length >= maxTabs) {
                    const [oldest] = tabs.filter((item) => item !== active && !isDirty(item)).sort((a, b) => a.used - b.used);

                    if (!oldest) {
                        notify('Too many unsaved tabs. Save or close one first.', true);

                        return false;
                    }

                    tabs.splice(tabs.indexOf(oldest), 1);
                }


                tab = { path, used: 0, position: 0 };
                build(tab, result);
                tabs.splice(tabs.indexOf(active) + 1 || tabs.length, 0, tab);
            }

            await activate(tab);

            return true;
        } catch (error) {
            notify(error.message, true);

            return false;
        }
    };

    const reload = async () => {
        const tab = active;

        if (!tab || (isDirty(tab) && !(await confirmDiscard()))) {
            return;
        }

        try {
            const result = await request('open', { path: tab.path });

            if (tab === active) {
                build(tab, result);
                display(tab.state);
                mark(tab);
            }
        } catch (error) {
            notify(error.message, true);

        }
    };

    const save = async () => {
        const tab = active;

        if (!tab || tab.saving || !isDirty(tab)) {
            return;
        }

        const { doc } = view.state;
        tab.saving = true;

        try {
            const content = doc.sliceString(0, doc.length, tab.eol);

            tab.hash = (await request('save', { path: tab.path, content, hash: tab.hash })).hash;
            tab.saved = doc;
            mark(tab);
            notify('File saved.');
        } catch (error) {
            notify(error.message, true);
        } finally {
            tab.saving = false;
        }
    };

    document.addEventListener('pheditor:change', () => active && mark(active));
    blank();

    return {
        open,

        close,
        reload,
        save,
        remove,
        current: () => active?.path ?? '',
        hasUnsaved: () => tabs.some(isDirty),
        affected: (path) => tabs.filter((tab) => tab.path === path || tab.path.startsWith(`${path}/`)),
        discard: (closing) => (closing.some(isDirty) ? confirmDiscard() : Promise.resolve(true)),
        select: (index) => tabs[index] && show(tabs[index]),
        cycle: (step) => tabs.length > 1 && show(tabs[(tabs.indexOf(active) + step + tabs.length) % tabs.length]),
    };
}