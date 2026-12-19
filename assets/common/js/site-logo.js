(() => {
    const meta = document.querySelector('meta[name="site-logo"]');
    if (!meta) return;

    const defaultLogo = /^\/(?:favicon\.ico|assets\/cache\/site-logo-[a-f0-9]{64}\.(?:jpg|png|gif|webp|bmp|ico))$/i;
    const update = image => {
        const source = image.getAttribute('src');
        if (!source) return;
        try {
            const url = new URL(source, location.href);
            if (url.origin === location.origin && defaultLogo.test(url.pathname) && source !== meta.content) {
                image.setAttribute('src', meta.content);
            }
        } catch (_) {
            return;
        }
    };
    const scan = node => {
        if (node.nodeType !== Node.ELEMENT_NODE) return;
        if (node.matches('img[src]')) update(node);
        node.querySelectorAll('img[src]').forEach(update);
    };
    scan(document.documentElement);
    new MutationObserver(records => {
        records.forEach(record => {
            if (record.type === 'attributes') update(record.target);
            else record.addedNodes.forEach(scan);
        });
    }).observe(document.documentElement, {subtree: true, childList: true, attributes: true, attributeFilter: ['src']});
})();
