/* School website prototype - interactions and motion, shared by every theme. No dependencies.
   Themes hook in through data attributes and state classes only:
   [data-header].is-scrolled, [data-menu], .reveal/.curtain/.split + .is-in, [data-count],
   [data-parallax], [data-slider]/[data-slide]/[data-dot][aria-current], [data-tabs],
   [data-accordion], [data-map], [data-form], [data-progress], [data-to-top]. */
(() => {
    const doc = document.documentElement;
    doc.classList.remove('no-js');
    const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ---------- header shadow, reading progress, back-to-top ---------- */
    const header = document.querySelector('[data-header]');
    const onScroll = () => {
        const y = scrollY;
        header?.classList.toggle('is-scrolled', y > 8);
        const bar = document.querySelector('[data-progress]');
        if (bar) bar.style.transform = `scaleX(${y / Math.max(1, doc.scrollHeight - innerHeight)})`;
        const top = document.querySelector('[data-to-top]');
        if (top) top.classList.toggle('translate-y-24', y < 600);
    };
    addEventListener('scroll', onScroll, { passive: true });
    onScroll();

    /* ---------- mobile menu ---------- */
    const menu = document.querySelector('[data-menu]');
    const toggles = document.querySelectorAll('[data-menu-toggle]');
    const setMenu = (open) => {
        if (!menu) return;
        menu.classList.toggle('translate-x-full', !open);
        menu.setAttribute('aria-hidden', String(!open));
        document.body.classList.toggle('menu-open', open);
        document.body.classList.toggle('overflow-hidden', open);
        toggles.forEach((t) => t.setAttribute('aria-expanded', String(open)));
        if (open) menu.querySelector('a, button')?.focus();
    };
    toggles.forEach((t) => t.addEventListener('click', () => setMenu(menu.classList.contains('translate-x-full'))));
    menu?.querySelectorAll('a').forEach((a) => a.addEventListener('click', () => setMenu(false)));
    addEventListener('keydown', (e) => { if (e.key === 'Escape') setMenu(false); });

    /* ---------- split headlines into words ---------- */
    document.querySelectorAll('[data-split]').forEach((el) => {
        let i = 0;
        const walk = (node) => {
            [...node.childNodes].forEach((n) => {
                if (n.nodeType === 3) {
                    const frag = document.createDocumentFragment();
                    n.textContent.split(/(\s+)/).forEach((part) => {
                        if (!part) return;
                        if (/^\s+$/.test(part)) { frag.append(' '); return; }
                        const w = document.createElement('span');
                        w.className = 'w';
                        const inner = document.createElement('span');
                        inner.style.setProperty('--i', i++);
                        inner.textContent = part;
                        w.append(inner);
                        frag.append(w);
                    });
                    n.replaceWith(frag);
                } else if (n.nodeType === 1 && n.tagName !== 'BR') {
                    walk(n);
                }
            });
        };
        el.setAttribute('aria-label', el.textContent.trim().replace(/\s+/g, ' '));
        walk(el);
        el.querySelectorAll('.w').forEach((w) => w.setAttribute('aria-hidden', 'true'));
        el.classList.add('split');
    });

    /* ---------- scroll reveal ---------- */
    document.querySelectorAll('[data-stagger]').forEach((group) => {
        const step = Number(group.dataset.stagger) || 90;
        [...group.children].forEach((c, n) => {
            c.classList.add('reveal');
            c.style.setProperty('--d', `${n * step}ms`);
        });
    });
    if (reduced || !('IntersectionObserver' in window)) {
        document.querySelectorAll('.reveal, .curtain, .split, .line-grow').forEach((el) => el.classList.add('is-in'));
    } else {
        const io = new IntersectionObserver((entries) => {
            entries.forEach((e) => {
                if (!e.isIntersecting) return;
                e.target.classList.add('is-in');
                e.target.querySelectorAll?.(':scope > .reveal').forEach((c) => c.classList.add('is-in'));
                io.unobserve(e.target);
            });
        }, { threshold: 0.15, rootMargin: '0px 0px -40px 0px' });
        document.querySelectorAll('.reveal, .curtain, .split, .line-grow, [data-stagger]').forEach((el) => io.observe(el));
    }

    /* ---------- counters ---------- */
    const counters = document.querySelectorAll('[data-count]');
    const runCounter = (el) => {
        const end = Number(el.dataset.count);
        const suffix = el.dataset.suffix || '';
        const fmt = new Intl.NumberFormat('en-IN');
        if (reduced) { el.textContent = fmt.format(end) + suffix; return; }
        const dur = 1600;
        const t0 = performance.now();
        const tick = (t) => {
            const p = Math.min(1, (t - t0) / dur);
            const eased = 1 - Math.pow(1 - p, 3);
            el.textContent = fmt.format(Math.round(end * eased)) + suffix;
            if (p < 1) requestAnimationFrame(tick);
        };
        requestAnimationFrame(tick);
    };
    if ('IntersectionObserver' in window) {
        const co = new IntersectionObserver((entries) => entries.forEach((e) => {
            if (e.isIntersecting) { runCounter(e.target); co.unobserve(e.target); }
        }), { threshold: 0.6 });
        counters.forEach((c) => co.observe(c));
    } else counters.forEach(runCounter);

    /* ---------- subtle parallax on hero / feature photos ---------- */
    const para = [...document.querySelectorAll('[data-parallax]')];
    if (para.length && !reduced) {
        let ticking = false;
        const update = () => {
            para.forEach((el) => {
                const r = el.parentElement.getBoundingClientRect();
                if (r.bottom < 0 || r.top > innerHeight) return;
                const speed = Number(el.dataset.parallax) || 0.12;
                const room = r.height * 0.14; // the wrapper is 30% taller than its section
                const shift = Math.max(-room, Math.min(room, (r.top + r.height / 2 - innerHeight / 2) * -speed));
                el.style.transform = `translate3d(0, ${shift}px, 0)`;
            });
            ticking = false;
        };
        addEventListener('scroll', () => { if (!ticking) { requestAnimationFrame(update); ticking = true; } }, { passive: true });
        update();
    }

    /* ---------- testimonials ---------- */
    document.querySelectorAll('[data-slider]').forEach((slider) => {
        const slides = [...slider.querySelectorAll('[data-slide]')];
        const dots = [...slider.querySelectorAll('[data-dot]')];
        let cur = 0;
        let timer;
        const show = (n) => {
            cur = (n + slides.length) % slides.length;
            slides.forEach((s, i) => {
                const on = i === cur;
                s.classList.toggle('opacity-0', !on);
                s.classList.toggle('translate-y-4', !on);
                s.classList.toggle('pointer-events-none', !on);
                s.setAttribute('aria-hidden', String(!on));
            });
            dots.forEach((d, i) => d.setAttribute('aria-current', String(i === cur)));
        };
        const start = () => { if (!reduced) timer = setInterval(() => show(cur + 1), 6000); };
        const stop = () => clearInterval(timer);
        dots.forEach((d, i) => d.addEventListener('click', () => { stop(); show(i); start(); }));
        slider.querySelector('[data-prev]')?.addEventListener('click', () => { stop(); show(cur - 1); start(); });
        slider.querySelector('[data-next]')?.addEventListener('click', () => { stop(); show(cur + 1); start(); });
        slider.addEventListener('mouseenter', stop);
        slider.addEventListener('mouseleave', start);
        show(0);
        start();
    });

    /* ---------- tabs (about page timeline eras / contact departments) ---------- */
    document.querySelectorAll('[data-tabs]').forEach((tabs) => {
        const buttons = [...tabs.querySelectorAll('[role="tab"]')];
        const panels = [...tabs.querySelectorAll('[role="tabpanel"]')];
        const select = (b) => {
            buttons.forEach((x) => {
                const on = x === b;
                x.setAttribute('aria-selected', String(on));
                x.tabIndex = on ? 0 : -1;
            });
            panels.forEach((p) => {
                const on = p.id === b.getAttribute('aria-controls');
                p.hidden = !on;
                if (on) { p.classList.remove('is-in'); requestAnimationFrame(() => p.classList.add('is-in')); }
            });
        };
        buttons.forEach((b, i) => {
            b.addEventListener('click', () => select(b));
            b.addEventListener('keydown', (e) => {
                const d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
                if (!d) return;
                const nb = buttons[(i + d + buttons.length) % buttons.length];
                nb.focus();
                select(nb);
            });
        });
    });

    /* ---------- accordion (FAQ) ---------- */
    document.querySelectorAll('[data-accordion] details').forEach((d) => {
        d.addEventListener('toggle', () => {
            if (!d.open) return;
            d.parentElement.querySelectorAll('details[open]').forEach((o) => { if (o !== d) o.open = false; });
        });
    });

    /* ---------- map: load the embed only when asked ---------- */
    document.querySelectorAll('[data-map]').forEach((box) => {
        box.querySelector('button')?.addEventListener('click', () => {
            const f = document.createElement('iframe');
            f.src = box.dataset.map;
            f.title = 'School location on Google Maps';
            f.loading = 'lazy';
            f.referrerPolicy = 'no-referrer-when-downgrade';
            f.className = 'absolute inset-0 h-full w-full border-0';
            box.replaceChildren(f);
        });
    });

    /* ---------- contact / enquiry form ---------- */
    document.querySelectorAll('[data-form]').forEach((form) => {
        const rules = {
            name: (v) => v.trim().length >= 2 || 'Please enter your name.',
            phone: (v) => /^(\+91[\s-]?)?[6-9]\d{4}[\s-]?\d{5}$/.test(v.trim()) || 'Enter a 10-digit Indian mobile number.',
            email: (v) => !v.trim() || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim()) || 'Enter a valid email address.',
            subject: (v) => !!v || 'Choose what this is about.',
            message: (v) => v.trim().length >= 10 || 'Tell us a little more (at least 10 characters).',
            consent: (_, el) => el.checked || 'Please agree so we can contact you.',
        };
        const check = (el) => {
            const rule = rules[el.name];
            if (!rule) return true;
            const res = rule(el.value, el);
            const ok = res === true;
            el.setAttribute('aria-invalid', String(!ok));
            const err = form.querySelector(`[data-error-for="${el.name}"]`);
            if (err) { err.textContent = ok ? '' : res; err.classList.toggle('hidden', ok); }
            return ok;
        };
        form.querySelectorAll('input, select, textarea').forEach((el) => {
            el.addEventListener('blur', () => { if (el.value || el.type === 'checkbox') check(el); });
            el.addEventListener('input', () => { if (el.getAttribute('aria-invalid') === 'true') check(el); });
        });
        const counter = form.querySelector('[data-char-count]');
        const msg = form.querySelector('[name="message"]');
        msg?.addEventListener('input', () => { if (counter) counter.textContent = `${msg.value.length} / 600`; });

        form.addEventListener('submit', (e) => {
            e.preventDefault();
            if (form.querySelector('[name="website"]')?.value) return; // honeypot
            const fields = [...form.querySelectorAll('input, select, textarea')];
            const bad = fields.filter((el) => !check(el));
            if (bad.length) { bad[0].focus(); return; }
            const btn = form.querySelector('[type="submit"]');
            btn.disabled = true;
            btn.querySelector('[data-label]').textContent = 'Sending…';
            // Prototype: no backend yet. In the app this posts to the enquiry inbox (M26 / M27).
            setTimeout(() => {
                form.hidden = true;
                const done = document.querySelector(form.dataset.form);
                if (done) { done.hidden = false; done.classList.add('is-in'); done.focus(); }
            }, 900);
        });
    });

    /* ---------- announcement bar ---------- */
    document.querySelectorAll('[data-announce]').forEach((bar) => {
        bar.querySelector('[data-announce-close]')?.addEventListener('click', () => bar.remove());
    });

    /* ---------- popup notice: once per session, or never again if the visitor asks ---------- */
    document.querySelectorAll('[data-popup]').forEach((pop) => {
        const key = `popup:${pop.dataset.popup}`;
        const store = (s) => { try { return s(); } catch { return null; } };
        if (store(() => localStorage.getItem(key)) || store(() => sessionStorage.getItem(key))) return;
        const dialog = pop.querySelector('[role="dialog"]');
        let last = null;
        const focusables = () => [...dialog.querySelectorAll('a[href], button, input, [tabindex]:not([tabindex="-1"])')];
        const onKey = (e) => {
            if (e.key === 'Escape') close();
            if (e.key !== 'Tab') return;
            const f = focusables(), first = f[0], end = f[f.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); end.focus(); }
            else if (!e.shiftKey && document.activeElement === end) { e.preventDefault(); first.focus(); }
        };
        const open = () => {
            last = document.activeElement;
            pop.hidden = false;
            document.body.classList.add('overflow-hidden');
            requestAnimationFrame(() => pop.classList.add('is-open'));
            pop.querySelector('[data-popup-close]')?.focus();
            addEventListener('keydown', onKey);
        };
        const close = () => {
            store(() => sessionStorage.setItem(key, '1'));
            if (pop.querySelector('[data-popup-never]')?.checked) store(() => localStorage.setItem(key, '1'));
            pop.classList.remove('is-open');
            document.body.classList.remove('overflow-hidden');
            removeEventListener('keydown', onKey);
            setTimeout(() => { pop.hidden = true; last?.focus?.(); }, reduced ? 0 : 300);
        };
        pop.querySelectorAll('[data-popup-close]').forEach((b) => b.addEventListener('click', close));
        pop.addEventListener('click', (e) => { if (e.target === pop) close(); });
        setTimeout(open, Number(pop.dataset.popupDelay) || 800);
    });

    /* ---------- footer year ---------- */
    document.querySelectorAll('[data-year]').forEach((el) => { el.textContent = new Date().getFullYear(); });
})();
