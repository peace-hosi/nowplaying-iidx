'use strict';

window.iidx = (() => {
    async function request(url, options = {}) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 6500);
        try {
            const response = await fetch(url, {
                cache: 'no-store', credentials: 'same-origin', ...options, signal: controller.signal,
            });
            const body = await response.json();
            return { status: response.status, ok: response.ok, ...body };
        } finally {
            clearTimeout(timer);
        }
    }

    function poll(url, interval, receive, failed) {
        async function tick() {
            try {
                const result = await request(url);
                if (result.ok && result.state) {
                    receive(result.state);
                } else if (failed(result.status) === false) {
                    return;
                }
            } catch {
                failed(0);
            }
            setTimeout(tick, interval);
        }
        tick();
    }

    return { request, poll };
})();
