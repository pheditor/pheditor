import { EditorView } from '@codemirror/view';
import { languageFor } from './languages.js';
import { t } from './i18n.js';
import * as drafts from './drafts.js';
import { settings } from './settings.js';

const element = (id) => document.getElementById(id);
const maxTabs = 12;
const maxLoaded = 5;
const imagePattern = /\.(png|jpe?g|gif|webp|bmp|ico)$/i;
const checkInterval = 30000;

/**
 * Manages the open files; all tabs share one editor view and only recent or unsaved ones keep their state.
 *
 * @param {{view: EditorView, createState: Function, display: Function, request: Function, notify: Function, ask: Function, confirmDiscard: Function, onChange: (path: string) => void}} options
 */
export function setupTabs({ view, createState, display, request, notify, ask, confirmDiscard, compare, onChange }) {
    let tabs = [];

    let active = null;
    let wanted = '';
    let clock = 0;

    const documentOf = (tab) => (tab === active ? view.state.doc : tab.state.doc);
    const isDirty = (tab) => tab.state !== null && (tab.encoding !== tab.savedEncoding || !documentOf(tab).eq(tab.saved));
    const mark = (tab) => {
        tab.node?.classList.toggle('dirty', isDirty(tab));
        tab.node?.classList.toggle('preview', tab.preview);
        tab.node?.classList.toggle('invalid', Boolean(tab.invalid));
    };
    const pin = (tab) => {
        tab.preview = false;
        mark(tab);
    };
    const persist = (tab) => {
        clearTimeout(tab.draftTimer);
        tab.draftTimer = 0;


        if (tab.state === null || tab.binary) {
            return;
        }

        if (isDirty(tab)) {
            drafts.write(tab.path, { text: documentOf(tab).toString(), hash: tab.hash, encoding: tab.encoding, time: Date.now() });
        } else {
            drafts.remove(tab.path);
        }
    };
    const schedule = (tab) => {
        clearTimeout(tab.draftTimer);
        tab.draftTimer = setTimeout(() => persist(tab), 800);
    };

    const labelOf = (tab) => {
        const parts = tab.path.split('/');
        const name = parts.pop();
        const repeated = tabs.some((other) => other !== tab && other.path.split('/').pop() === name);

        return repeated && parts.length ? `${name} — ${parts.at(-1)}` : name;
    };

    const createTab = (tab) => {
        const item = document.createElement('div');
        const open = document.createElement('button');
        const closer = document.createElement('button');

        item.className = 'tab';
        open.type = closer.type = 'button';
        open.setAttribute('role', 'tab');
        open.title = `/${tab.path}`;
        open.dir = 'auto';
        closer.className = 'close';
        closer.title = `${t('close_tab')} (Alt+W)`;
        closer.setAttribute('aria-label', t('close_file', { path: tab.path }));

        open.addEventListener('click', () => show(tab));
        open.addEventListener('dblclick', () => pin(tab));
        closer.addEventListener('click', () => close(tab));
        item.addEventListener('auxclick', (event) => {
            if (event.button === 1) {
                event.preventDefault();

                close(tab);
            }
        });
        item.addEventListener('mousedown', (event) => {

            if (event.button === 1) {
                event.preventDefault();
            }
        });
        item.append(open, closer);

        return item;
    };

    const render = () => {
        const strip = element('tabs');
        const nodes = tabs.map((tab) => {
            tab.node ??= createTab(tab);

            const open = tab.node.firstChild;
            const label = labelOf(tab);

            if (open.textContent !== label) {
                open.textContent = label;
            }

            tab.node.classList.toggle('active', tab === active);
            open.setAttribute('aria-selected', String(tab === active));
            mark(tab);

            return tab.node;
        });

        if (nodes.length !== strip.children.length || nodes.some((node, index) => strip.children[index] !== node)) {
            strip.replaceChildren(...nodes);
        }

        active?.node.scrollIntoView({ block: 'nearest', inline: 'nearest' });

    };

    const status = () => {
        const path = active?.path ?? '';

        element('path').textContent = `/${path}`;
        const image = active?.image;
        const kind = active?.forced ? t(active.binary ? 'binary' : 'text') : languageFor(path).name;

        element('language').textContent = image ? t('image') : kind;
        element('reopen').disabled = element('close').disabled = !active;
        element('save').disabled = !active || Boolean(image);
        element('history').disabled = !active || active.forced;
        element('encoding').value = active?.binary ? '' : (active?.encoding ?? 'utf8');
        element('encoding').disabled = !active || active.binary || Boolean(image);
        element('editor').hidden = Boolean(image);
        element('preview').hidden = !image;

        if (image) {
            element('preview-image').src = image;
        } else {
            element('preview-image').removeAttribute('src');
        }
        onChange(path);
    };

    const load = async (path, force = false) => {
        if (imagePattern.test(path)) {
            return request('image', { path });
        }


        const result = await request('open', { path, force });

        if (!result.confirm) {
            return result;
        }

        const { large, binary, size } = result.confirm;
        const title = large ? (binary ? 'open_large_binary_title' : 'open_large_title') : 'open_binary_title';
        const warning = t('open_warning', { path: `/${path}`, size: (size / 1048576).toFixed(2) });
        const accepted = await ask({
            title: t(title),
            message: binary ? `${warning} ${t('binary_warning')}` : warning,
            accept: t('open_anyway'),

        });

        return accepted ? request('open', { path, force: true }) : null;
    };
    const pending = new Map();

    const loadOnce = (path) => {
        if (!pending.has(path)) {
            pending.set(path, load(path).finally(() => pending.delete(path)));
        }

        return pending.get(path);
    };
    const build = (tab, { content, hash, binary = false, forced, encoding, type }) => {
        tab.image = type ? `data:${type};base64,${content}` : null;

        const raw = binary ? atob(content) : content;
        const text = type ? '' : raw;

        tab.encoding = tab.savedEncoding = encoding ?? 'utf8';

        tab.hash = hash;
        tab.binary = binary;
        tab.forced = forced || Boolean(type);
        tab.eol = !binary && text.includes('\r\n') ? '\r\n' : '\n';

        tab.state = createState(text, type ? '' : tab.path, { plain: tab.forced, binary });
        tab.saved = tab.state.doc;
        tab.scroll = null;
    };

    const unload = (tab) => {
        tab.position = tab.state.selection.main.head;
        tab.state = tab.saved = tab.scroll = tab.image = null;
    };

    const restore = (tab, result, position) => {
        build(tab, result);

        const anchor = Math.min(position, tab.state.doc.length);

        tab.state = tab.state.update({ selection: { anchor } }).state;
        tab.scroll = EditorView.scrollIntoView(anchor, { y: 'center' });
    };
    const external = async (tab = active, force = false, passive = false) => {
        const busy = () => tab !== active || document.querySelector('dialog[open]');

        if (!tab || tab.image || tab.state === null || tab.saving || tab.checking || busy()) {
            return;
        }

        tab.checking = true;

        try {
            const { hash } = await request('check', { path: tab.path }, { passive });

            if (hash === tab.hash || (!force && hash === tab.dismissed)) {

                return;
            }

            if (passive && isDirty(tab)) {
                if (hash !== tab.announced && !busy()) {
                    tab.announced = hash;
                    notify(t('external_pending', { path: `/${tab.path}` }), true);
                }

                return;
            }

            const result = await request('open', { path: tab.path, force: tab.forced }, { passive });

            if (busy() || result.hash === tab.hash || (passive && isDirty(tab))) {
                return;
            }

            if (result.confirm || (isDirty(tab) && (tab.binary || result.binary))) {
                tab.dismissed = hash;
                notify(t('file_changed'), true);

                return;
            }

            if (!isDirty(tab)) {
                restore(tab, result, view.state.selection.main.head);
                display(tab.state, tab.scroll);
                mark(tab);
                status();
                notify(t('external_reloaded', { path: `/${tab.path}` }));

                return;
            }

            const merged = await compare(tab.path, result.content, view.state.doc);

            if (!merged || tab !== active) {
                tab.dismissed = result.hash;

                return;
            }


            if (tab.encoding === tab.savedEncoding) {
                tab.encoding = result.encoding;
            }

            tab.savedEncoding = result.encoding;
            tab.hash = result.hash;
            tab.eol = result.content.includes('\r\n') ? '\r\n' : '\n';
            tab.saved = view.state.toText(result.content);
            view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: merged } });
            persist(tab);
            mark(tab);
            status();
        } catch (error) {
            if (!passive) {
                notify(error.message, true);
            }
        } finally {
            tab.checking = false;
        }
    };

    const recover = async (tab) => {
        const draft = drafts.read(tab.path);

        if (!draft || tab.binary || tab !== active) {
            return;
        }

        if (draft.text === view.state.doc.toString() && draft.encoding === tab.encoding) {
            drafts.remove(tab.path);

            return;
        }


        const accepted = await ask({
            title: t('draft_title'),
            message: t('draft_message', { path: `/${tab.path}`, time: new Date(draft.time).toLocaleString() }),
            accept: t('draft_restore'),
        });

        if (!accepted || tab !== active) {
            return;
        }

        const stale = draft.hash !== tab.hash;

        tab.encoding = draft.encoding;
        tab.preview = false;
        view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: draft.text } });
        mark(tab);
        status();

        if (stale) {
            tab.hash = draft.hash;
            await external(tab, true);
        }
    };
    const release = () => {
        tabs.filter((tab) => tab !== active && tab.state !== null && !isDirty(tab))
            .sort((a, b) => b.used - a.used)
            .slice(maxLoaded - 1)
            .forEach(unload);
    };

    const activate = async (tab) => {
        if (tab.state === null) {
            const result = await load(tab.path, tab.forced);

            if (!result) {
                return;
            }

            if (tab.state === null) {
                restore(tab, result, tab.position);
            }
        }

        if (wanted !== tab.path || !tabs.includes(tab)) {
            return;
        }


        const switched = active !== tab;
        const visited = tab.used > 0;

        if (switched) {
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

        if (switched && visited) {
            external(tab);
        }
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

        closing.forEach((tab) => {
            clearTimeout(tab.draftTimer);
            tab.draftTimer = 0;

            if (isDirty(tab)) {
                drafts.remove(tab.path);
            }
        });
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

    const add = (path, result, pinned) => {
        const replaced = pinned ? undefined : tabs.find((item) => item.preview && !isDirty(item));

        if (!replaced && tabs.length >= maxTabs) {
            const [oldest] = tabs.filter((item) => item !== active && !isDirty(item)).sort((a, b) => a.used - b.used);

            if (!oldest) {
                notify(t('too_many_tabs'), true);

                return false;
            }

            tabs.splice(tabs.indexOf(oldest), 1);
        }

        const tab = { path, used: 0, position: 0, preview: !pinned };


        build(tab, result);

        if (replaced) {
            tabs.splice(tabs.indexOf(replaced), 1, tab);
        } else {
            tabs.splice(tabs.indexOf(active) + 1 || tabs.length, 0, tab);
        }

        return true;
    };

    const open = async (path, pinned = false) => {
        const find = () => tabs.find((item) => item.path === path);

        wanted = path;

        try {
            const fresh = !find();


            if (fresh) {
                const result = await loadOnce(path);

                if (!result || wanted !== path || (!find() && !add(path, result, pinned))) {
                    return false;
                }
            }

            const tab = find();

            if (pinned) {
                tab.preview = false;
            }

            await activate(tab);

            if (fresh) {
                await recover(tab);
            }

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
            const result = await load(tab.path, tab.forced);

            if (result && tab === active) {
                clearTimeout(tab.draftTimer);
                tab.draftTimer = 0;
                drafts.remove(tab.path);
                build(tab, result);
                display(tab.state);
                mark(tab);
                status();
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
        let conflict = false;
        tab.saving = true;

        try {
            let content = doc.sliceString(0, doc.length, tab.eol);

            if (tab.binary) {
                if (/[^\x00-\xFF]/.test(content)) {
                    throw new Error(t('single_byte_only'));
                }

                content = btoa(content);
            }

            const data = { path: tab.path, content, hash: tab.hash, force: tab.forced, binary: tab.binary, encoding: tab.encoding };

            tab.hash = (await request('save', data)).hash;
            tab.saved = doc;
            tab.savedEncoding = data.encoding;
            persist(tab);
            mark(tab);
            notify(t('file_saved'));
        } catch (error) {
            conflict = error.message === t('file_changed');
            notify(error.message, true);
        } finally {
            tab.saving = false;
        }


        if (conflict) {
            await external(tab, true);
        }
    };

    const sync = async (paths) => {
        for (const tab of tabs.filter((item) => paths.includes(item.path))) {
            try {
                const result = tab === active ? await load(tab.path, tab.forced) : null;

                if (tab.state === null || isDirty(tab)) {
                    continue;
                }

                if (tab !== active) {
                    unload(tab);
                    mark(tab);
                } else if (result) {
                    restore(tab, result, view.state.selection.main.head);
                    display(tab.state, tab.scroll);
                    mark(tab);
                }
            } catch (error) {
                notify(error.message, true);
            }
        }
    };
    document.addEventListener('pheditor:change', () => {
        if (!active) {
            return;
        }

        if (isDirty(active)) {
            active.preview = false;
        }

        mark(active);
        schedule(active);
    });
    document.addEventListener('pheditor:lint', ({ detail }) => {
        const affected = detail === null ? tabs : tabs.filter((tab) => tab === active);

        affected.forEach((tab) => {
            tab.invalid = Boolean(detail);
            mark(tab);
        });
    });
    element('encoding').addEventListener('change', ({ target }) => {
        if (!active) {
            return;
        }

        active.encoding = target.value;
        active.preview = false;
        mark(active);
        schedule(active);

        view.focus();
    });
    const flush = () => tabs.filter((tab) => tab.draftTimer).forEach(persist);

    addEventListener('pagehide', flush);
    addEventListener('focus', () => external());
    document.addEventListener('visibilitychange', () => (document.hidden ? flush() : external()));
    setInterval(() => {
        if (settings().autoCheck && !document.hidden) {
            external(active, false, true);
        }
    }, checkInterval);
    blank();

    return {
        recoverDrafts: async () => {
            for (const path of drafts.paths()) {
                await open(path, true);
            }
        },
        open,

        close,
        reload,
        save,
        remove,
        sync,

        dirty: (path) => tabs.some((tab) => tab.path === path && isDirty(tab)),
        isPreview: (path) => tabs.some((tab) => tab.path === path && tab.preview),
        current: () => active?.path ?? '',
        hasUnsaved: () => tabs.some(isDirty),
        affected: (path) => tabs.filter((tab) => tab.path === path || tab.path.startsWith(`${path}/`)),
        discard: (closing) => (closing.some(isDirty) ? confirmDiscard() : Promise.resolve(true)),
        select: (index) => tabs[index] && show(tabs[index]),
        cycle: (step) => tabs.length > 1 && show(tabs[(tabs.indexOf(active) + step + tabs.length) % tabs.length]),
    };
}