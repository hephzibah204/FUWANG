import './bootstrap';
import './errorHandler';
import './whatsappWidget'; // Inject dynamic WhatsApp widget

// Bootstrap 4.6 compatibility shim for Bootstrap 5 data-bs-* attributes
document.addEventListener('DOMContentLoaded', () => {
    const mapAttr = (bsAttr, bs4Attr) => {
        document.querySelectorAll(`[${bsAttr}]`).forEach((el) => {
            if (!el.hasAttribute(bs4Attr)) {
                el.setAttribute(bs4Attr, el.getAttribute(bsAttr));
            }
        });
    };
    mapAttr('data-bs-toggle', 'data-toggle');
    mapAttr('data-bs-target', 'data-target');
    mapAttr('data-bs-dismiss', 'data-dismiss');

    const backdrop = document.getElementById('sidebarBackdrop');
    if (backdrop) {
        backdrop.addEventListener('click', () => {
            const sidebar = document.getElementById('sidebar');
            const toggle = document.getElementById('sidebarToggle');
            if (sidebar) sidebar.classList.remove('open');
            if (toggle) toggle.setAttribute('aria-expanded', 'false');
            backdrop.classList.remove('show');
        });
    }
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const sidebar = document.getElementById('sidebar');
            const toggle = document.getElementById('sidebarToggle');
            const bd = document.getElementById('sidebarBackdrop');
            if (sidebar && sidebar.classList.contains('open')) {
                sidebar.classList.remove('open');
                if (toggle) toggle.setAttribute('aria-expanded', 'false');
                if (bd) bd.classList.remove('show');
            }
        }
    });
});
