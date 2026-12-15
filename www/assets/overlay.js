'use strict';

(() => {
    const overlay = document.querySelector('#overlay');
    const overrides = JSON.parse(overlay.dataset.settings);
    const sections = [...overlay.querySelectorAll('[data-section]')].map((section) => ({
        section,
        label: section.querySelector('.overlay-label'),
        names: section.querySelector('.overlay-names'),
        entries: new Map(),
    }));
    const properties = {
        font: ['--overlay-font', ''],
        size: ['--overlay-size', 'px'],
        color: ['--overlay-color', ''],
        weight: ['--overlay-weight', ''],
        align: ['--overlay-align', ''],
        stroke: ['--overlay-stroke', 'px'],
        strokeColor: ['--overlay-stroke-color', ''],
        shadow: ['--overlay-shadow', ''],
        gap: ['--overlay-gap', 'px'],
        fade: ['--overlay-fade', 'ms'],
    };
    let version = -1;

    function renderNames(view, names) {
        const entries = new Map();
        const counts = new Map();
        const added = [];
        for (const [index, name] of names.entries()) {
            const count = (counts.get(name) ?? 0) + 1;
            counts.set(name, count);
            const key = count + ':' + name;
            let node = view.entries.get(key);
            if (!node) {
                node = document.createElement('span');
                node.className = 'overlay-name';
                node.textContent = name;
                added.push(node);
            }
            entries.set(key, node);
            const current = view.names.children[index] ?? null;
            if (current !== node) view.names.insertBefore(node, current);
        }
        for (const [key, node] of view.entries) {
            if (!entries.has(key)) node.remove();
        }
        view.entries = entries;
        view.section.hidden = names.length === 0;
        if (added.length && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            const time = getComputedStyle(overlay).getPropertyValue('--overlay-fade').trim();
            const duration = parseFloat(time) * (time.endsWith('ms') ? 1 : 1000);
            if (duration > 0 && Number.isFinite(duration)) {
                for (const node of added) {
                    node.animate([{ opacity: 0 }, { opacity: 1 }], { duration, easing: 'ease-out' });
                }
            }
        }
    }

    iidx.poll('api.php', 750, (state) => {
        if (version === state.version) return;
        version = state.version;
        const settings = { ...state.settings, ...overrides };
        overlay.dataset.layout = settings.layout ?? 'row';
        for (const [key, [property, unit]] of Object.entries(properties)) {
            if (settings[key] !== undefined) {
                overlay.style.setProperty(property, settings[key] + unit);
            } else {
                overlay.style.removeProperty(property);
            }
        }
        if (settings.align) {
            overlay.style.setProperty('--overlay-pack', {
                left: 'flex-start', center: 'center', right: 'flex-end',
            }[settings.align]);
        } else {
            overlay.style.removeProperty('--overlay-pack');
        }
        for (const view of sections) {
            const key = view.section.dataset.section;
            const name = state.slots[key];
            view.label.hidden = settings.labels !== 'on';
            renderNames(view, key === 'waiting' ? state.waiting : (name ? [name] : []));
        }
    }, () => {
        // Keep the current composition visible while the next poll retries.
    });
})();
