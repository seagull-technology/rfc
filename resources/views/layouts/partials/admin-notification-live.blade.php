<script nonce="{{ $cspNonce ?? '' }}">
    (() => {
        const bell = document.querySelector('[data-notification-trigger][data-summary-url]');
        if (!bell) return;

        const badge = bell.querySelector('[data-notification-count]');
        const list = bell.closest('.dropdown').querySelector('.all-notification');
        const sidebarLinks = document.querySelectorAll('[data-sidebar-link]');
        const interval = 15000;
        let timer, current, lastItems;
        let delay = interval;
        let stopped = false;
        let reading = false;

        function setUnread(count) {
            badge.textContent = count > 99 ? '99+' : String(count);
            badge.classList.toggle('d-none', !count);
        }

        function updateSidebar(counts) {
            sidebarLinks.forEach(link => {
                const key = link.dataset.sidebarLink;
                const count = counts[key];
                if (!Number.isInteger(count)) return;

                let pill = link.querySelector('[data-sidebar-counter]');
                if (!count) {
                    pill?.remove();
                    return;
                }
                if (!pill) {
                    pill = document.createElement('span');
                    const color = ['applications', 'scouting_requests'].includes(key) ? 'primary' : 'danger';
                    pill.className = 'badge bg-' + color + ' rounded-pill admin-sidebar-counter';
                    pill.dataset.sidebarCounter = key;
                    link.append(pill);
                }
                pill.setAttribute('aria-live', 'polite');
                if (pill.textContent !== String(count)) pill.textContent = String(count);
            });
        }

        function stop() {
            stopped = true;
            setUnread(0);
            sidebarLinks.forEach(link => link.querySelector('[data-sidebar-counter]')?.remove());
            list.replaceChildren();
        }

        function schedule() {
            clearTimeout(timer);
            if (!stopped && !document.hidden) timer = setTimeout(refresh, delay);
        }

        async function refresh(opened = false) {
            if (document.hidden || stopped || reading) return;
            clearTimeout(timer);
            current?.abort();
            const request = current = new AbortController();
            const timeout = setTimeout(() => request.abort(), 10000);
            const options = {
                signal: request.signal, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            };

            try {
                const response = await fetch(bell.dataset.summaryUrl, options);
                if (current !== request) return;
                if ([401, 403, 419].includes(response.status)) return stop();
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (current !== request) return;
                if (data.viewer !== bell.dataset.viewer) return stop();

                updateSidebar(data);
                setUnread(data.unread);
                if (data.items !== lastItems) {
                    // The server renders the same escaped Blade partial as the initial page.
                    const focus = list.contains(document.activeElement) ? document.activeElement.href : null;
                    list.innerHTML = lastItems = data.items;
                    if (focus) Array.from(list.querySelectorAll('a')).find(a => a.href === focus)?.focus({ preventScroll: true });
                }
                delay = interval;

                // Background refreshes, including those while the menu is open, never mark alerts read.
                if (!opened || !data.unread || document.hidden || bell.getAttribute('aria-expanded') !== 'true') return;
                reading = true;
                const result = await fetch(bell.dataset.readUrl, {
                    ...options, method: 'POST',
                    headers: {
                        ...options.headers,
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'X-Unread-Count': String(data.unread),
                    },
                });
                if ([401, 403, 419].includes(result.status)) return stop();
                if (result.status === 409) {
                    delay = 0;
                    return;
                }
                if (!result.ok) throw new Error();
                const remaining = (await result.json()).unread_count;
                setUnread(remaining);
                if (remaining === 0) updateSidebar({ contact_center: 0 });
                else delay = 0;
            } catch {
                // Retain the last good state during a short outage.
                if (current === request) delay = Math.min(Math.max(delay, interval) * 2, 60000);
            } finally {
                clearTimeout(timeout);
                if (current === request) {
                    reading = false;
                    current = null;
                    schedule();
                }
            }
        }

        bell.addEventListener('shown.bs.dropdown', () => refresh(true));
        document.addEventListener('visibilitychange', () => document.hidden ? clearTimeout(timer) : refresh());
        window.addEventListener('online', () => refresh());
        window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
        schedule();
    })();
</script>
