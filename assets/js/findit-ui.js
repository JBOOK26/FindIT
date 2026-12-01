const mobileNavigation = matchMedia('(max-width: 660px)');

for (const navigation of document.querySelectorAll('.topbar > nav')) {
    const header = navigation.parentElement;
    const menu = document.createElement('button');
    navigation.id = 'findit-navigation';
    menu.type = 'button';
    menu.className = 'button-secondary navigation-toggle';
    menu.textContent = 'Menu';
    menu.setAttribute('aria-controls', navigation.id);
    navigation.before(menu);

    function setMenu(open) {
        header.dataset.menu = open ? 'open' : 'closed';
        menu.setAttribute('aria-expanded', String(open));
    }

    function syncNavigation() {
        const focusNeedsRestoring = mobileNavigation.matches
            && navigation.contains(document.activeElement)
            && !document.activeElement.matches('.notification-bell');
        const menuHadFocus = document.activeElement === menu;
        setMenu(false);
        menu.hidden = !mobileNavigation.matches;
        if (focusNeedsRestoring) menu.focus();
        if (!mobileNavigation.matches && menuHadFocus) navigation.querySelector('a')?.focus();
    }

    menu.addEventListener('click', () => setMenu(menu.getAttribute('aria-expanded') !== 'true'));
    header.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && mobileNavigation.matches && header.dataset.menu === 'open') {
            setMenu(false);
            menu.focus();
        }
    });
    mobileNavigation.addEventListener('change', syncNavigation);
    syncNavigation();
}

for (const input of document.querySelectorAll('input[type="password"]')) {
    const wrapper = document.createElement('div');
    wrapper.className = 'password-field';
    input.before(wrapper);
    wrapper.append(input);

    const toggle = document.createElement('button');
    const label = input.labels?.[0]?.textContent.trim().toLowerCase() || 'password';
    const eye = '<path d="M2 12s3.5-6.5 10-6.5S22 12 22 12s-3.5 6.5-10 6.5S2 12 2 12Z"/><circle cx="12" cy="12" r="2.75"/>';
    const eyeOff = '<path d="m3 3 18 18M10.7 5.6c.4-.1.9-.1 1.3-.1 6.5 0 10 6.5 10 6.5a15.5 15.5 0 0 1-3.2 3.8M6.1 7.4A18.2 18.2 0 0 0 2 12s3.5 6.5 10 6.5a11 11 0 0 0 4.6-1M10 10a2.8 2.8 0 0 0 4 4"/>';
    toggle.type = 'button';
    toggle.className = 'button-secondary password-toggle';
    if (input.id) toggle.setAttribute('aria-controls', input.id);
    wrapper.append(toggle);

    function setPasswordVisible(visible) {
        input.type = visible ? 'text' : 'password';
        toggle.setAttribute('aria-label', (visible ? 'Hide ' : 'Show ') + label);
        toggle.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" '
            + 'stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" '
            + 'aria-hidden="true" focusable="false">' + (visible ? eyeOff : eye) + '</svg>';
    }

    setPasswordVisible(false);
    toggle.addEventListener('click', () => setPasswordVisible(input.type === 'password'));
    input.form?.addEventListener('submit', () => setPasswordVisible(false));
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) setPasswordVisible(false);
    });
}


for (const form of document.querySelectorAll('form:has([data-submit-label])')) {
    let pending;
    let originalLabel;

    form.addEventListener('submit', (event) => {
        if (pending) {
            event.preventDefault();
            return;
        }

        const button = event.submitter;
        if (event.defaultPrevented || !button?.dataset.submitLabel) return;

        pending = button;
        originalLabel = button.textContent;
        form.setAttribute('aria-busy', 'true');
        button.textContent = button.dataset.submitLabel;
    });

    window.addEventListener('pageshow', () => {
        if (!pending) return;
        pending.textContent = originalLabel;
        form.removeAttribute('aria-busy');
        pending = undefined;
    });
}
