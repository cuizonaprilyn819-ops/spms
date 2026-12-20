import Alpine from 'alpinejs';

const login = document.querySelector('[data-spms-login]');
if (login) {
    // Browsers can restore the sign-in page from the back/forward cache.
    window.addEventListener('pagehide', () => login.reset());
    window.addEventListener('pageshow', event => {
        if (event.persisted) login.reset();
    });
}

window.Alpine = Alpine;
Alpine.start();
