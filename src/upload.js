import { t } from './i18n.js';
const element = (id) => document.getElementById(id);

/**
 * Connects the upload dialog and file dropping.
 *
 * @param {{session: {token: () => string, renew: Function}, notify: Function, targetFolder: () => string, onUploaded: (path: string) => void}} options
 * @returns {() => void} Opens the dialog for the selected folder.
 */
export function setupUpload({ session, notify, targetFolder, onUploaded }) {
    const dialog = element('upload-dialog');
    const input = element('upload-input');
    const maxBytes = Number(dialog.dataset.maxBytes);
    const extensions = dialog.dataset.extensions.split(',');
    const zipBytes = Number(dialog.dataset.zipBytes);
    let items = [];
    let path = '';
    let running = false;
    let xhr = null;

    const setStatus = (item, text, failed = false) => {
        item.status.textContent = text;
        item.row.classList.toggle('failed', failed);
    };

    const update = () => {
        const valid = items.filter((item) => !item.invalid);
        const total = valid.reduce((sum, item) => sum + Math.max(item.file.size, 1), 0);
        const sent = valid.reduce((sum, item) => sum + Math.max(item.file.size, 1) * item.bar.value, 0);
        const done = valid.filter((item) => item.done).length;

        element('upload-total').value = total ? sent / total : 0;
        element('upload-summary').textContent = items.length ? t('upload_progress', { done, total: valid.length }) : '';

        element('upload-start').disabled = running || done === valid.length;
        dialog.querySelector('[data-close]').textContent = t(running ? 'cancel' : 'close');
        input.disabled = running;
    };

    const add = (files) => {
        for (const file of running ? [] : files) {
            if (items.some((item) => item.file.name === file.name)) {
                continue;
            }

            const row = document.createElement('li');
            const name = document.createElement('span');
            const status = document.createElement('small');
            const bar = document.createElement('progress');
            const extension = file.name.split('.').pop().toLowerCase();
            const archive = zipBytes > 0 && extension === 'zip' && !extensions.includes('zip');
            const allowed = archive || extensions.includes(extension);
            const invalid = !allowed || file.size > (archive ? zipBytes : maxBytes);

            const item = { file, row, status, bar, invalid, archive, done: false };

            name.textContent = file.name;
            bar.value = 0;
            row.append(name, status, bar);
            element('upload-list').append(row);
            items.push(item);

            const size = t('size_kb', { size: Math.ceil(file.size / 1024) });

            const ready = archive ? `${size} — ${t('will_extract')}` : size;

            setStatus(item, invalid ? t(allowed ? 'too_large' : 'type_not_allowed') : ready, invalid);
        }

        update();
    };


    const readBase64 = (blob) => new Promise((resolve, reject) => {
        const reader = new FileReader();

        reader.onload = () => resolve(reader.result.split(',')[1] ?? '');
        reader.onerror = () => reject(new Error(t('read_failed')));
        reader.readAsDataURL(blob);
    });

    const send = (item, content) => new Promise((resolve, reject) => {
        xhr = new XMLHttpRequest();
        xhr.open('POST', location.pathname);
        xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.setRequestHeader('X-CSRF-Token', session.token());
        xhr.responseType = 'json';

        xhr.upload.onprogress = ({ loaded, total, lengthComputable }) => {
            if (lengthComputable) {
                item.bar.value = loaded / total;
                setStatus(item, loaded < total ? `${Math.round((loaded / total) * 100)}%` : t('saving'));
                update();
            }
        };
        xhr.onload = () => {
            if (xhr.status === 401 && xhr.response?.expired) {
                const { error, totp } = xhr.response;

                session.renew(totp).then(
                    () => send(item, content).then(resolve, reject),
                    () => reject(new Error(error)),
                );
            } else if (xhr.status === 200 && xhr.response && !xhr.response.error) {
                resolve();
            } else {
                reject(new Error(xhr.response?.error ?? t('unexpected_response')));
            }
        };
        xhr.onerror = () => reject(new Error(t('network_error')));
        xhr.onabort = () => reject(new Error(t('cancelled')));

        xhr.send(JSON.stringify({ action: item.archive ? 'extract' : 'upload', path, name: item.file.name, content }));
    });

    const start = async () => {
        const batch = items;
        const target = path;
        const cancelled = () => batch !== items || !dialog.open;
        let uploaded = 0;

        running = true;
        update();

        for (const item of batch.filter((entry) => !entry.invalid && !entry.done)) {
            try {
                const content = await readBase64(item.file);

                if (cancelled()) {
                    break;
                }

                await send(item, content);
                item.done = true;
                item.bar.value = 1;
                uploaded += 1;
                setStatus(item, t('uploaded'));
            } catch (error) {
                item.bar.value = 0;
                setStatus(item, error.message, true);
            }

            if (cancelled()) {
                break;

            }

            update();
        }

        if (batch === items) {
            running = false;
            update();
        }

        if (uploaded) {
            onUploaded(target);
            notify(t('files_uploaded', { count: uploaded }));
        }
    };

    const open = (files = []) => {
        items = [];
        running = false;
        path = targetFolder();
        element('upload-list').replaceChildren();
        element('upload-target').textContent = `/${path}`;
        dialog.showModal();
        add(files);
    };

    input.addEventListener('change', () => {
        add(input.files);
        input.value = '';
    });
    element('upload-start').addEventListener('click', start);
    dialog.addEventListener('close', () => xhr?.abort());


    for (const type of ['dragover', 'drop']) {
        addEventListener(type, (event) => {
            if (!event.dataTransfer.types.includes('Files')) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            const allowed = !document.querySelector('[data-action="upload"]').hidden;
            const blocked = !allowed || document.querySelector('dialog[open]:not(#upload-dialog)');

            event.dataTransfer.dropEffect = blocked ? 'none' : 'copy';

            if (type !== 'drop' || blocked) {
                return;
            }

            if (dialog.open) {
                add(event.dataTransfer.files);
            } else {
                open([...event.dataTransfer.files]);
            }
        }, { capture: true });
    }

    return () => open();
}