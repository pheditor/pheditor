const element = (id) => document.getElementById(id);

/**
 * Keeps the CSRF token and signs in again without reloading the page.
 *
 * @returns {{token: () => string, renew: (totp: boolean) => Promise<void>}}
 */
export function setupSignIn() {
    const dialog = element('signin-dialog');
    const form = dialog.querySelector('form');
    const error = element('signin-error');
    const { code, password } = form.elements;
    let { token } = document.querySelector('.workspace').dataset;
    let pending = null;
    let signedIn = false;

    const showCode = (totp) => {
        code.hidden = code.disabled = !totp;
    };

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        try {
            const response = await fetch(location.pathname, {
                method: 'POST',

                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'login', password: password.value, code: code.value }),
            });
            const result = await response.json();

            if (!result.token) {
                error.textContent = result.error;

                return;
            }

            token = result.token;
            signedIn = true;
            document.querySelectorAll('input[name="token"]').forEach((input) => (input.value = token));
            dialog.close();
        } catch (failure) {
            error.textContent = failure.message;
        }
    });

    const renew = (totp) => (pending ??= new Promise((resolve, reject) => {
        signedIn = false;
        form.reset();
        error.textContent = '';
        showCode(totp);
        dialog.showModal();
        dialog.addEventListener('close', () => {
            pending = null;
            form.reset();
            (signedIn ? resolve : reject)();
        }, { once: true });
    }));


    return { token: () => token, renew };
}