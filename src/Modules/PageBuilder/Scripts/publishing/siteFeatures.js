// Serialized into generated site.js. Keep these functions independent of the editor.
export function startThemeSwitch(doc, persist = true) {
    const theme = doc.querySelector('[data-site-theme-switch]');
    if (!theme) return;
    const view = doc.defaultView;
    const html = doc.documentElement;
    const preference = view.matchMedia('(prefers-color-scheme: dark)');
    const mode = () => {
        const value = html.dataset.siteTheme || html.dataset.siteMode;
        return value === 'dark' || (value === 'system' && preference.matches) ? 'dark' : 'light';
    };
    const choices = [...theme.querySelectorAll('[data-theme-choice]')];
    const toggle = !choices.length;
    const set = value => {
        if (['light','dark','system'].includes(value)) html.dataset.siteTheme = value;
        theme.dataset.themeIcon = toggle && mode() === 'dark' ? 'light' : toggle ? 'dark' : mode();
        if (toggle) {
            theme.setAttribute('aria-label', mode() === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
            theme.title = theme.getAttribute('aria-label');
        }
        for (const choice of choices) choice.setAttribute('aria-pressed', String(choice.dataset.themeChoice === (html.dataset.siteTheme || html.dataset.siteMode)));
    };
    let saved;
    if (persist) {
        try { saved = view.localStorage.getItem('fm-site-color'); } catch {}
    }
    set(saved);
    preference.addEventListener('change',() => set());
    theme.hidden = false;
    function choose(value) {
        set(value);
        if (persist) {
            try { view.localStorage.setItem('fm-site-color',value); } catch {}
        }
    }
    if (toggle) theme.addEventListener('click', () => choose(mode() === 'dark' ? 'light' : 'dark'));
    else {
        const trigger = theme.querySelector('[data-theme-trigger]');
        const panel = theme.querySelector('.siteThemeChoices');
        if (!trigger || !panel) return;
        const usePopover = typeof panel.showPopover === 'function';
        panel.id ||= 'site-color-options';
        trigger.setAttribute('aria-controls',panel.id);
        const isOpen = () => usePopover ? panel.matches(':popover-open') : !panel.hidden;
        if (!usePopover) panel.hidden = true;

        function place() {
            const button = trigger.getBoundingClientRect();
            const width = doc.documentElement.clientWidth;
            const height = doc.documentElement.clientHeight;
            const panelWidth = panel.offsetWidth;
            const panelHeight = panel.offsetHeight;
            const gap = 8;
            const left = html.dir === 'rtl' ? button.left : button.right - panelWidth;
            const below = button.bottom + gap;
            const above = button.top - panelHeight - gap;
            const top = below + panelHeight <= height - gap || above < gap ? below : above;
            panel.style.left = Math.max(gap,Math.min(left,width - panelWidth - gap)) + 'px';
            panel.style.top = Math.max(gap,Math.min(top,height - panelHeight - gap)) + 'px';
        }
        function close(restoreFocus = false) {
            if (!isOpen()) return;
            if (usePopover) panel.hidePopover();
            else panel.hidden = true;
            trigger.setAttribute('aria-expanded','false');
            if (restoreFocus) trigger.focus({preventScroll:true});
        }
        trigger.addEventListener('click', () => {
            if (isOpen()) { close(); return; }
            if (usePopover) panel.showPopover();
            else panel.hidden = false;
            place();
            trigger.setAttribute('aria-expanded','true');
        });
        if (usePopover) panel.addEventListener('toggle', () => trigger.setAttribute('aria-expanded',String(isOpen())));
        let queued = false;
        function followTrigger() {
            if (queued || !isOpen()) return;
            queued = true;
            view.requestAnimationFrame(() => {
                queued = false;
                if (!isOpen()) return;
                const rect = trigger.getBoundingClientRect();
                if (!rect.width || rect.bottom <= 0 || rect.top >= html.clientHeight) close();
                else place();
            });
        }
        view.addEventListener('resize',followTrigger);
        view.addEventListener('scroll',followTrigger,{passive:true});
        for (const choice of choices) choice.addEventListener('click', () => {
            choose(choice.dataset.themeChoice);
            close(true);
        });
        theme.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || !isOpen()) return;
            event.preventDefault();
            event.stopPropagation();
            close(true);
        });
        if (!usePopover) doc.addEventListener('click', event => { if (!theme.contains(event.target)) close(); });
    }
}

export function startEmbeds(doc) {
    for (const button of doc.querySelectorAll('button[data-embed-frame]')) {
        button.hidden = false;
        button.addEventListener('click', () => {
            let url;
            try { url = new URL(button.dataset.embedFrame); } catch { return; }
            if (!['https://www.youtube-nocookie.com','https://www.instagram.com','https://platform.twitter.com'].includes(url.origin)) return;
            const frame = doc.createElement('iframe');
            frame.title = button.textContent;
            frame.referrerPolicy = 'strict-origin-when-cross-origin';
            frame.setAttribute('sandbox','allow-scripts allow-same-origin allow-popups allow-presentation');
            if (url.hostname === 'www.youtube-nocookie.com') {
                frame.allow = 'encrypted-media; picture-in-picture; fullscreen';
                frame.allowFullscreen = true;
            }
            frame.setAttribute('data-media-pending','');
            const ready = () => frame.removeAttribute('data-media-pending');
            frame.addEventListener('load',ready,{once:true});
            frame.addEventListener('error',ready,{once:true});
            frame.src = url.href;
            button.parentElement.replaceChildren(frame);
            frame.focus();
        },{once:true});
    }
}

export function startLazyMedia(doc) {
    const view = doc.defaultView;
    function pending(media, event) {
        if (media.hasAttribute('data-media-pending')) return;
        media.setAttribute('data-media-pending','');
        const ready = () => {
            media.removeAttribute('data-media-pending');
            media.style.removeProperty('--media-placeholder');
            media.removeEventListener(event,ready);
            media.removeEventListener('error',ready);
        };
        media.addEventListener(event,ready);
        media.addEventListener('error',ready);
    }
    const images = doc.querySelectorAll('img[loading], img[data-image-placeholder]');
    const placeholders = [];
    function showPlaceholder(image) {
        const path = image.dataset.imagePlaceholder;
        if (!image.complete && /^img\/responsive\/[0-9]+-blur\.webp$/.test(path)) {
            image.style.setProperty('--media-placeholder','url("' + path + '")');
        }
    }
    for (const image of images) {
        if (!image.complete) pending(image,'load');
        if (!image.dataset.imagePlaceholder || image.complete) continue;
        if (image.loading === 'lazy') placeholders.push(image);
        else showPlaceholder(image);
    }
    const deferred = doc.querySelectorAll('video[data-lazy-video], [data-map-src]');
    const start = media => {
        if (media.matches('img')) {
            showPlaceholder(media);
        } else if (media.matches('video')) {
            media.preload = 'metadata';
        } else {
            let url;
            try { url = new URL(media.dataset.mapSrc); } catch {}
            if (url?.origin !== 'https://www.openstreetmap.org' || url.pathname !== '/export/embed.html' || url.username || url.password) {
                media.remove();
                return;
            }
            const frame = doc.createElement('iframe');
            frame.className = 'siteMap';
            frame.title = 'Location map';
            frame.referrerPolicy = 'no-referrer';
            frame.setAttribute('sandbox','allow-scripts allow-same-origin');
            pending(frame,'load');
            frame.src = url.href;
            media.replaceWith(frame);
        }
    };
    const observer = (deferred.length || placeholders.length) && view.IntersectionObserver && new view.IntersectionObserver(entries => {
        for (const {target, isIntersecting} of entries) {
            if (!isIntersecting) continue;
            observer.unobserve(target);
            start(target);
        }
    }, {rootMargin:'250px'});
    for (const media of deferred) {
        if (media.matches('video')) {
            if (!media.readyState && !media.error) pending(media,'loadedmetadata');
        } else {
            pending(media,'load');
        }
        if (observer) observer.observe(media);
        else start(media);
    }
    for (const image of placeholders) {
        if (observer) observer.observe(image);
        else showPlaceholder(image);
    }
}

export function startSiteFeatures(doc) {
    const view = doc.defaultView;
    const html = doc.documentElement;
    // A custom 404 document can have a base URL pointing at the site root.
    if (doc.querySelector('base[href]')) {
        for (const link of doc.querySelectorAll('.footerTop[href="#"]')) {
            link.href = view.location.href.split('#')[0] + '#';
        }
    }
    function read(key) {
        try { return view.localStorage.getItem(key); } catch { return null; }
    }
    function store(key,value) {
        try { view.localStorage.setItem(key,value); return true; } catch { return false; }
    }
    const privacy = doc.querySelector('[data-site-privacy]');
    if (!privacy) return;
    const {ga,pixel} = privacy.dataset;
    const analytics = privacy.querySelector('[data-allow-analytics]');
    const marketing = privacy.querySelector('[data-allow-marketing]');
    const consentKey = 'fm-site-consent:' + ga + ':' + pixel;
    let choices;
    try { choices = JSON.parse(read(consentKey)); } catch {}
    if (analytics) analytics.checked = choices?.analytics === true;
    if (marketing) marketing.checked = choices?.marketing === true;
    privacy.open = !choices;

    function start(allowed) {
        const load = url => {
            const script = doc.createElement('script');
            script.async = true;
            script.src = url;
            doc.head.append(script);
        };
        if (ga && allowed?.analytics === true && !view.gtag) {
            view.dataLayer ??= [];
            view.gtag = function () { view.dataLayer.push(arguments); };
            view.gtag('consent','default',{
                analytics_storage:'granted', ad_storage:'denied', ad_user_data:'denied', ad_personalization:'denied',
            });
            view.gtag('js',new Date());
            view.gtag('config',ga);
            load('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(ga));
        }
        if (pixel && allowed?.marketing === true && !view.fbq) {
            const queue = function (...args) {
                if (queue.callMethod) queue.callMethod(...args);
                else queue.queue.push(args);
            };
            queue.push = queue;
            queue.loaded = true;
            queue.version = '2.0';
            queue.queue = [];
            view.fbq = view._fbq = queue;
            view.fbq('init',pixel);
            view.fbq('track','PageView');
            load('https://connect.facebook.net/en_US/fbevents.js');
        }
    }
    function save(next) {
        const withdrawn = (choices?.analytics && !next.analytics) || (choices?.marketing && !next.marketing);
        const persisted = store(consentKey,JSON.stringify(next));
        privacy.open = false;
        if (withdrawn) {
            if (choices.analytics && !next.analytics) {
                view['ga-disable-' + ga] = true;
                view.gtag?.('consent','update',{analytics_storage:'denied'});
            }
            if (choices.marketing && !next.marketing) view.fbq?.('consent','revoke');
            if (!persisted) {
                try { view.localStorage.removeItem(consentKey); } catch {}
            }
            // Loading a new document stops any already-installed third-party scripts.
            view.location.reload();
            return;
        }
        choices = next;
        if (persisted) start(choices);
    }
    privacy.querySelector('[data-save-consent]').onclick = () => save({
        analytics:analytics?.checked === true,marketing:marketing?.checked === true,
    });
    privacy.querySelector('[data-decline-consent]').onclick = () => {
        if (analytics) analytics.checked = false;
        if (marketing) marketing.checked = false;
        save({analytics:false,marketing:false});
    };
    start(choices);
}

export function showLiveInsights(doc) {
    const view = doc.defaultView;
    if (!new URLSearchParams(view.location.search).has('page-insights')) return;
    const panel = doc.createElement('aside');
    panel.className = 'siteInsights';
    const title = doc.createElement('strong');
    title.textContent = 'Page insights';
    panel.append(title);
    const line = (label,value) => {
        const node = doc.createElement('p');
        node.textContent = label + ' · ' + value;
        panel.append(node);
        return node;
    };
    const timing = view.performance.getEntriesByType('navigation')[0];
    line('Navigation TTFB',timing?.responseStart > 0 ? Math.round(timing.responseStart) + ' ms' : 'Unavailable');
    line('HTML transfer',timing?.transferSize > 0 ? Math.round(timing.transferSize / 1024) + ' KiB' : 'Cached or unavailable');
    const largest = line('LCP so far','Waiting for a paint');
    const layout = line('CLS so far','0');
    if (view.PerformanceObserver) {
        const observe = (type,callback) => {
            if (view.PerformanceObserver.supportedEntryTypes?.includes(type)) {
                new view.PerformanceObserver(list => callback(list.getEntries())).observe({type,buffered:true});
            }
        };
        observe('largest-contentful-paint',entries => {
            const entry = entries.at(-1);
            if (entry) largest.textContent = 'LCP so far · ' + Math.round(entry.startTime) + ' ms';
        });
        let windowStart, last, sum = 0, maximum = 0;
        observe('layout-shift',entries => {
            for (const entry of entries) {
                if (entry.hadRecentInput) continue;
                if (last === undefined || entry.startTime - last > 1000 || entry.startTime - windowStart > 5000) {
                    windowStart = entry.startTime;
                    sum = 0;
                }
                sum += entry.value;
                last = entry.startTime;
                maximum = Math.max(sum,maximum);
            }
            layout.textContent = 'CLS so far · ' + maximum.toFixed(3);
        });
    }
    const cache = line('Cache TTL','Checking response headers…');
    const target = new URL(view.location.href);
    target.searchParams.delete('page-insights');
    view.fetch(target,{method:'HEAD',credentials:'omit'}).then(response => {
        if (!response.ok) throw new Error();
        const policy = response.headers.get('Cache-Control') ?? '';
        const browser = policy.match(/(?:^|,)\s*max-age\s*=\s*(\d+)/i);
        const shared = policy.match(/(?:^|,)\s*s-maxage\s*=\s*(\d+)/i);
        const age = response.headers.get('Age');
        const ttl = [browser && 'Browser ' + browser[1] + ' s',shared && 'Shared cache ' + shared[1] + ' s'].filter(Boolean);
        cache.textContent = 'Cache TTL · ' + (/\bno-store\b/i.test(policy) ? 'Storage disabled'
            : /\bno-cache\b/i.test(policy) ? 'Revalidates on reuse'
                : ttl.join(' · ') || 'No explicit TTL on the HEAD response') + (age ? ' · Age ' + age + ' s' : '');
    }).catch(() => { cache.textContent = 'Cache TTL · Could not read response headers'; });
    const note = doc.createElement('small');
    note.textContent = 'This visit only. Cache values are from a separate HEAD request.';
    panel.append(note);
    const close = doc.createElement('button');
    close.type = 'button';
    close.textContent = 'Close';
    close.onclick = () => panel.remove();
    panel.insertBefore(close,title);
    doc.body.append(panel);
}
