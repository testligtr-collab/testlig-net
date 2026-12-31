// In-page links (href="#id") that point inside a closed <details> did nothing: the browser
// cannot scroll to hidden content (e.g. "Düzenle" on Yönetim › Kullanıcılar › kullanıcı).
// Open every closed <details> around the target, then scroll to it. Works for clicks and for
// pages opened with a #hash.

export function openDetailsAround(target) {
    let opened = false;
    for (let node = target; node; node = node.parentElement) {
        if (node.tagName === 'DETAILS' && !node.open) {
            node.open = true;
            opened = true;
        }
    }
    return opened;
}

function targetFor(hash, doc) {
    if (!hash || hash.length < 2) {
        return null;
    }
    try {
        return doc.getElementById(decodeURIComponent(hash.slice(1)));
    } catch {
        return null;
    }
}

export function installOpenDetailsTarget(doc = document, win = window) {
    doc.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[href^="#"]') : null;
        if (!link) {
            return;
        }
        const target = targetFor(link.getAttribute('href'), doc);
        if (target && openDetailsAround(target)) {
            event.preventDefault();
            win.history.replaceState(null, '', link.getAttribute('href'));
            target.scrollIntoView({ block: 'start' });
            const focusable = target.matches('a, button, input, select, textarea, summary, [tabindex]') ? target : target.querySelector('summary, input, select, textarea, button');
            focusable?.focus({ preventScroll: true });
        }
    });

    const fromHash = () => {
        const target = targetFor(win.location.hash, doc);
        if (target && openDetailsAround(target)) {
            target.scrollIntoView({ block: 'start' });
        }
    };
    win.addEventListener('hashchange', fromHash);
    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', fromHash, { once: true });
    } else {
        fromHash();
    }
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    installOpenDetailsTarget();
}
