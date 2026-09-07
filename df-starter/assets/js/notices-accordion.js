/**
 * Accordéon des notices d'admin (DFS_Notices_Accordion).
 *
 * S'exécute après common.js de WordPress, qui a déjà déplacé toutes les
 * notices sous le H1 de la page et ajouté les boutons « Ignorer ». On ramasse
 * les bandeaux de premier niveau, on les range dans un <details> replié et on
 * affiche le nombre de notices en attente dans son en-tête.
 */
(function ($, window, document) {
    'use strict';

    var config      = window.dfsNoticesAccordion || {};
    var i18n        = config.i18n || {};
    var keep        = (config.keepSelectors || []).join(',');
    var STORAGE_KEY = 'dfsNoticesAccordionOpen';

    var NOTICE_SELECTOR = 'div.notice, div.updated, div.error';

    function plural(forms, n) {
        var form = Array.isArray(forms) ? (n === 1 ? forms[0] : forms[1]) : String(forms || '%d');
        return form.replace('%d', n);
    }

    function isHidden(el) {
        if (el.hidden || el.classList.contains('hidden')) {
            return true;
        }
        if (el.style && el.style.display === 'none') {
            return true;
        }
        return false;
    }

    /**
     * Notices de premier niveau (enfant direct de #wpbody-content ou d'un
     * .wrap), visibles, et non exclues par la liste « keep ».
     */
    function collect() {
        var all = document.querySelectorAll(
            '#wpbody-content div.notice, #wpbody-content div.updated, #wpbody-content div.error'
        );

        return Array.prototype.filter.call(all, function (el) {
            var parent = el.parentElement;
            if (!parent) {
                return false;
            }

            var topLevel = parent.id === 'wpbody-content' || parent.classList.contains('wrap');
            if (!topLevel) {
                return false;
            }

            if (keep && el.matches(keep)) {
                return false;
            }

            if (el.closest('.dfs-notices-accordion')) {
                return false;
            }

            if (isHidden(el)) {
                return false;
            }

            return window.getComputedStyle(el).display !== 'none';
        });
    }

    function severity(el) {
        var c = el.classList;
        if (c.contains('notice-error') || c.contains('error')) {
            return 'error';
        }
        if (c.contains('notice-warning')) {
            return 'warning';
        }
        if (c.contains('notice-info')) {
            return 'info';
        }
        return 'other';
    }

    function readState() {
        try {
            return window.localStorage.getItem(STORAGE_KEY) === '1';
        } catch (e) {
            return false;
        }
    }

    function saveState(open) {
        try {
            window.localStorage.setItem(STORAGE_KEY, open ? '1' : '0');
        } catch (e) {
            // Stockage indisponible : l'accordéon repart replié à chaque page.
        }
    }

    function build() {
        var details = document.createElement('details');
        details.className = 'dfs-notices-accordion';
        details.open = readState();

        var summary = document.createElement('summary');
        summary.className = 'dfs-notices-summary';
        summary.innerHTML =
            '<span class="dfs-notices-icon dashicons dashicons-megaphone" aria-hidden="true"></span>' +
            '<span class="dfs-notices-title"></span>' +
            '<span class="dfs-notices-badge"></span>' +
            '<span class="dfs-notices-meta"></span>' +
            '<span class="dfs-notices-chevron dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>';
        summary.querySelector('.dfs-notices-title').textContent = i18n.title || 'Notifications';

        var body = document.createElement('div');
        body.className = 'dfs-notices-body';

        details.appendChild(summary);
        details.appendChild(body);

        return details;
    }

    /**
     * Recalcule le compteur (total + détail par gravité) et la couleur de
     * l'accordéon. Masque l'accordéon quand il ne reste plus rien dedans.
     */
    function refresh(details) {
        var body    = details.querySelector('.dfs-notices-body');
        var summary = details.querySelector('.dfs-notices-summary');
        var items   = Array.prototype.filter.call(body.children, function (el) {
            return el.matches(NOTICE_SELECTOR) && !isHidden(el);
        });

        var counts = { error: 0, warning: 0, info: 0, other: 0 };
        items.forEach(function (el) {
            counts[severity(el)]++;
        });

        var total = items.length;

        details.style.display = total ? '' : 'none';

        details.classList.toggle('dfs-notices-accordion--error', counts.error > 0);
        details.classList.toggle('dfs-notices-accordion--warning', counts.error === 0 && counts.warning > 0);

        details.querySelector('.dfs-notices-badge').textContent = plural(i18n.pending, total);

        var meta = [];
        if (counts.error) {
            meta.push(plural(i18n.errors, counts.error));
        }
        if (counts.warning) {
            meta.push(plural(i18n.warnings, counts.warning));
        }
        if (counts.info) {
            meta.push(plural(i18n.infos, counts.info));
        }
        details.querySelector('.dfs-notices-meta').textContent = meta.join(' · ');

        summary.setAttribute('title', details.open ? (i18n.hide || '') : (i18n.show || ''));
    }

    function init() {
        var notices = collect();
        if (!notices.length) {
            return;
        }

        var details = build();
        var body    = details.querySelector('.dfs-notices-body');

        notices[0].parentNode.insertBefore(details, notices[0]);
        notices.forEach(function (el) {
            body.appendChild(el);
        });

        refresh(details);

        details.addEventListener('toggle', function () {
            saveState(details.open);
            refresh(details);
        });

        if (window.MutationObserver) {
            // Fermeture d'une notice (bouton « Ignorer » de WP, ou masquage par
            // le plugin qui l'a émise) : on met le compteur à jour.
            var observer = new MutationObserver(function () {
                refresh(details);
            });
            observer.observe(body, {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: ['style', 'class', 'hidden']
            });
        }
    }

    // Callback « ready » enregistré après celui de common.js (dépendance
    // déclarée côté PHP) : les notices sont déjà à leur place définitive.
    $(init);
})(jQuery, window, document);
