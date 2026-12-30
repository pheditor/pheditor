import qrcode from 'qrcode-generator';
import { t } from './i18n.js';

const element = (id) => document.getElementById(id);

/**
 * Connects downloading, moving, copying, the trash, the activity log and two-factor authentication.
 *
 * @param {{request: Function, notify: Function, ask: Function, tabs: Object, selected: () => {path: string, folder: boolean}, onChanged: (moved: boolean) => void}} options
 */
export function setupExtras({ request, notify, ask, tabs, selected, onChanged }) {
    const guard = (task) => async (...args) => {
        try {
            await task(...args);
        } catch (error) {

            notify(error.message, true);
        }
    };
    const formatTime = (time) => new Date(time * 1000).toLocaleString();

    const row = (text, ...buttons) => {
        const item = document.createElement('li');
        const label = document.createElement('span');

        label.textContent = text;
        item.append(label, ...buttons);

        return item;
    };

    const button = (text, run) => {
        const node = document.createElement('button');

        node.type = 'button';
        node.textContent = text;
        node.addEventListener('click', guard(run));

        return node;
    };

    const download = async () => {
        const { name, content } = await request('download', { path: selected().path });
        const bytes = Uint8Array.from(atob(content), (character) => character.charCodeAt(0));
        const link = document.createElement('a');

        link.href = URL.createObjectURL(new Blob([bytes]));
        link.download = name;

        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };

    const transfer = async (action) => {
        const { path, folder } = selected();

        if (!path) {
            return;
        }

        const move = action === 'move';
        const suggestion = folder ? `${path}-copy` : path.replace(/(\.[^./]*)?$/, '-copy$1');
        const target = await ask({
            title: t(move ? 'move' : 'copy'),
            accept: t(move ? 'move' : 'copy'),
            message: t('new_path'),
            value: move ? path : suggestion,
        });

        if (!target || target === path) {
            return;
        }

        const affected = move ? tabs.affected(path) : [];

        if (!(await tabs.discard(affected))) {
            return;
        }

        await request(action, { path, target });
        tabs.remove(affected);

        onChanged(move);
    };
    const changeMode = async () => {
        const { path } = selected();
        const { mode } = await request('mode', { path });
        const value = await ask({ title: t('permissions'), accept: t('change'), message: `/${path}`, value: mode });

        if (!value || value === mode) {
            return;

        }

        await request('chmod', { path, mode: value });
        notify(t('permissions_changed'));
    };

    const showTrash = async () => {
        const { entries } = await request('trash', {});

        element('trash-status').textContent = entries.length ? '' : t('trash_empty');
        element('trash-list').replaceChildren(...entries.map(({ id, path, time }) => row(
            `/${path} (${formatTime(time)})`,
            button(t('restore'), async () => {
                await request('restore', { id });
                notify(t('file_restored'));
                onChanged(false);

                await showTrash();
            }),
            button(t('delete_forever'), async () => {
                if (await ask({ title: t('delete_forever_title'), message: path, accept: t('delete'), destructive: true })) {
                    await request('purge', { id });
                    await showTrash();
                }
            }),
        )));

        if (!element('trash-dialog').open) {
            element('trash-dialog').showModal();
        }
    };

    const showActivity = async () => {
        const { entries } = await request('activity', {});

        element('activity-list').replaceChildren(...entries.map(({ time, event, detail, ip }) => (

            row(`${formatTime(time)} · ${t(`event_${event}`)} · ${detail} · ${ip}`)
        )));
        element('activity-dialog').showModal();
    };

    let step = '';

    const showStep = (next, message, submit = '') => {
        step = next;
        element('tfa-message').textContent = message;
        element('tfa-password').hidden = !['start', 'disable'].includes(next);
        element('tfa-code').hidden = !['confirm', 'disable'].includes(next);
        element('tfa-qr').hidden = element('tfa-secret').hidden = next !== 'confirm';
        element('tfa-recovery').hidden = next !== 'done';
        element('tfa-submit').hidden = submit === '';
        element('tfa-submit').textContent = submit;
    };

    const showTwoFactor = async () => {
        const { enabled } = await request('2fa', { step: 'status' });

        element('tfa-form').reset();

        if (enabled) {
            showStep('disable', t('tfa_enabled_hint'), t('disable'));
        } else {
            showStep('start', t('tfa_start_hint'), t('continue'));
        }

        element('tfa-dialog').showModal();
    };


    const submitTwoFactor = async () => {
        const password = element('tfa-password').value;
        const code = element('tfa-code').value;
        const result = await request('2fa', { step, password, code });

        if (step === 'start') {
            const qr = qrcode(0, 'M');

            qr.addData(result.uri);
            qr.make();
            element('tfa-qr').src = qr.createDataURL(4);
            element('tfa-secret').textContent = result.secret;
            showStep('confirm', t('tfa_scan_hint'), t('enable'));
        } else if (step === 'confirm') {
            element('tfa-recovery').textContent = result.recovery.join('\n');
            showStep('done', t('tfa_done'));
        } else {
            element('tfa-dialog').close();
            notify(t('tfa_disabled'));
        }
    };

    element('download').addEventListener('click', guard(download));
    element('move').addEventListener('click', guard(() => transfer('move')));
    element('copy').addEventListener('click', guard(() => transfer('copy')));
    element('chmod').addEventListener('click', guard(changeMode));
    element('trash').addEventListener('click', guard(showTrash));
    element('activity').addEventListener('click', guard(showActivity));
    element('two-factor').addEventListener('click', guard(showTwoFactor));
    element('tfa-form').addEventListener('submit', (event) => {
        event.preventDefault();
        guard(submitTwoFactor)();
    });

}