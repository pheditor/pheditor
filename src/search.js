import { t } from './i18n.js';
const element = (id) => document.getElementById(id);

/**
 * Searches the project and replaces the matches of the selected files, one file per request.
 *
 * @param {{request: Function, notify: Function, ask: Function, tabs: Object<string, Function>, selection: () => string, reveal: Function}} options
 */
export function setupSearch({ request, notify, ask, tabs, selection, reveal }) {
    const panel = element('find-panel');
    const sidebar = element('sidebar');
    const form = element('find-form');
    const query = element('find-query');
    const replacement = element('find-replacement');
    const replaceRow = element('find-replace');
    const applyButton = element('find-apply');
    const status = element('find-status');
    const list = element('find-results');

    const toggles = [...panel.querySelectorAll('[data-option]')];
    let results = [];
    let criteria = null;
    let version = 0;
    let busy = false;

    const update = () => {
        applyButton.disabled = busy || !results.some(({ checkbox }) => checkbox.checked);
    };

    const matchItem = (path, match) => {
        const item = document.createElement('li');
        const button = document.createElement('button');
        const mark = document.createElement('mark');

        button.type = 'button';
        button.className = 'ghost';
        button.dir = 'auto';
        button.title = t('line_title', { line: match.line });
        mark.textContent = match.match;
        button.append(match.before.trimStart().slice(-24), mark, match.after);
        button.addEventListener('click', () => reveal(path, match));
        item.append(button);

        return item;
    };

    const fileItem = (result) => {
        const item = document.createElement('li');
        const label = document.createElement('label');
        const checkbox = document.createElement('input');
        const name = document.createElement('b');

        const count = document.createElement('small');
        const matches = document.createElement('ul');

        checkbox.type = 'checkbox';
        checkbox.checked = true;
        checkbox.hidden = replaceRow.hidden;
        checkbox.addEventListener('change', update);
        result.checkbox = checkbox;
        name.dir = 'auto';
        name.textContent = result.path;
        count.textContent = result.matches.length;
        label.append(checkbox, name, count);
        matches.append(...result.matches.map((match) => matchItem(result.path, match)));
        item.append(label, matches);

        return item;
    };

    const render = () => {
        list.replaceChildren(...results.map(fileItem));
        update();
    };

    const reset = () => {
        version++;
        results = [];
        status.textContent = '';
        render();
    };

    const search = async () => {
        if (busy || query.value === '') {

            return;
        }

        reset();

        const current = version;

        criteria = Object.fromEntries(toggles.map((toggle) => [toggle.dataset.option, toggle.ariaPressed === 'true']));
        criteria.query = query.value;
        status.textContent = t('searching');

        try {
            const response = await request('search', criteria);

            if (current !== version) {
                return;
            }

            results = response.results;

            const total = results.reduce((sum, { matches }) => sum + matches.length, 0);
            const summary = total ? t('matches_summary', { total, files: results.length }) : t('no_results');

            status.textContent = response.truncated ? `${summary} ${t('search_incomplete')}` : summary;
            render();
        } catch (error) {
            if (current === version) {
                status.textContent = '';
                notify(error.message, true);
            }
        }
    };


    const apply = async () => {
        const chosen = results.filter(({ checkbox }) => checkbox.checked);

        if (busy || replaceRow.hidden || !chosen.length) {
            return;
        }

        const text = replacement.value;
        const confirmed = await ask({
            title: t('replace_title'),
            message: t('replace_message', { query: criteria.query, count: chosen.length, text }),
            accept: t('replace'),
            destructive: true,
        });

        if (!confirmed || busy) {
            return;
        }

        const done = [];
        const failed = [];
        let total = 0;

        busy = form.inert = list.inert = true;
        update();
        status.textContent = t('replacing');

        for (const { path, hash } of chosen) {
            if (tabs.dirty(path)) {
                failed.push(t('unsaved_changes', { path }));
                continue;

            }

            try {
                total += (await request('replace', { ...criteria, path, hash, replacement: text })).count;
                done.push(path);
            } catch (error) {
                failed.push(`${path}: ${error.message}`);
            }
        }

        await tabs.sync(done);

        busy = form.inert = list.inert = false;
        results = results.filter(({ path }) => !done.includes(path));
        render();
        status.textContent = [t('replaced_summary', { total, files: done.length }), ...failed].join('\n');
    };

    const open = () => {
        const selected = selection();

        panel.hidden = false;
        sidebar.classList.add('finding');

        if (!sidebar.getClientRects().length) {
            element('sidebar-toggle').click();
        }

        if (!busy && selected && !selected.includes('\n') && selected.length <= 500 && selected !== query.value) {
            query.value = selected;
            reset();
        }


        query.focus();
        query.select();
    };

    const close = () => {
        panel.hidden = true;
        sidebar.classList.remove('finding');
    };

    element('find-open').addEventListener('click', open);
    element('find-close').addEventListener('click', close);
    applyButton.addEventListener('click', apply);
    query.addEventListener('input', reset);
    toggles.forEach((toggle) => {
        toggle.addEventListener('click', () => {
            toggle.ariaPressed = String(toggle.ariaPressed !== 'true');
            reset();
        });
    });
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        search();
    });
    replacement.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            apply();
        }
    });
    panel.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {

            event.preventDefault();
            close();
            element('root').focus();
        }
    });
}