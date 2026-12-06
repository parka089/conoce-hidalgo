(() => {
    const style = document.createElement('style');
    style.textContent = `
        .collapse-toggle { flex:none; align-self:flex-start; display:inline-flex; align-items:center; gap:5px; margin-left:auto; padding:5px 10px; border:1px solid #cfdad4; border-radius:4px; color:#0b5d3b; background:#fff; font:inherit; font-size:.62rem; font-weight:800; cursor:pointer; transition:background-color .2s ease,transform .2s ease; }
        .collapse-toggle:hover { background:#e8f5ee; transform:translateY(-1px); }
        .collapse-toggle .chevron { display:inline-block; transition:transform .25s ease; }
        .is-collapsed > :not(.collapse-head) { display:none !important; }
        .is-collapsed > .collapse-head { margin-bottom:0; }
        .is-collapsed .collapse-toggle .chevron { transform:rotate(-90deg); }
    `;
    document.head.appendChild(style);

    const panels = document.querySelectorAll('.audit-panel, .directory, .panel');
    panels.forEach((panel) => {
        const head = [...panel.children].find((child) => child.matches('.audit-heading, .panel-heading, .directory-head'));
        if (!head || head.querySelector('.collapse-toggle')) {
            return;
        }
        head.classList.add('collapse-head');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'collapse-toggle';
        const storageKey = panel.id ? 'collapsed:' + location.pathname + '#' + panel.id : null;

        const render = (collapsed) => {
            panel.classList.toggle('is-collapsed', collapsed);
            button.setAttribute('aria-expanded', String(!collapsed));
            button.innerHTML = '<span class="chevron" aria-hidden="true">▾</span>' + (collapsed ? 'Expandir' : 'Minimizar');
        };

        let saved = false;
        try {
            saved = storageKey !== null && localStorage.getItem(storageKey) === '1';
        } catch (error) {
            saved = false;
        }
        render(saved);

        button.addEventListener('click', () => {
            const collapsed = !panel.classList.contains('is-collapsed');
            render(collapsed);
            try {
                if (storageKey) {
                    localStorage.setItem(storageKey, collapsed ? '1' : '0');
                }
            } catch (error) {
                // El almacenamiento no está disponible; solo no se recuerda el estado.
            }
        });
        head.appendChild(button);
    });

    // Si se llega por un ancla a una sección minimizada, se expande.
    const expandTarget = () => {
        const target = location.hash ? document.getElementById(location.hash.slice(1)) : null;
        if (target && target.classList.contains('is-collapsed')) {
            target.querySelector(':scope > .collapse-head .collapse-toggle')?.click();
        }
    };
    window.addEventListener('hashchange', expandTarget);
    expandTarget();
})();
