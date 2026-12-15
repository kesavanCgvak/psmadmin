(function () {
    function cssVar(name, fallback) {
        var value = window.getComputedStyle(document.body).getPropertyValue(name);
        value = value && value.trim();
        return value || fallback;
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function extractConfirmMessage(code) {
        var match = String(code || '').match(/confirm\(\s*(['"])([\s\S]*?)\1\s*\)/);
        if (!match) {
            return 'Are you sure you want to continue?';
        }
        return match[2].replace(/\\n/g, '\n').replace(/\\'/g, "'").replace(/\\"/g, '"');
    }

    window.psmConfirm = function (message, onYes, onNo) {
        var text = String(message || 'Are you sure you want to continue?');
        if (typeof Swal === 'undefined') {
            if (window.confirm(text)) {
                if (onYes) onYes();
            } else if (onNo) {
                onNo();
            }
            return;
        }

        Swal.fire({
            title: 'Please confirm',
            text: text,
            icon: 'warning',
            showCancelButton: true,
            focusCancel: true,
            reverseButtons: true,
            confirmButtonText: 'Continue',
            cancelButtonText: 'Cancel',
            confirmButtonColor: cssVar('--psm-primary', '#1d4ed8'),
            cancelButtonColor: '#64748b'
        }).then(function (result) {
            if (result && (result.isConfirmed || result.value)) {
                if (onYes) onYes();
            } else if (onNo) {
                onNo();
            }
        });
    };

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || !form.getAttribute || form.dataset.psmConfirmed === '1') {
            return;
        }
        var code = form.getAttribute('onsubmit') || '';
        if (code.indexOf('confirm(') === -1) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        window.psmConfirm(extractConfirmMessage(code), function () {
            form.dataset.psmConfirmed = '1';
            HTMLFormElement.prototype.submit.call(form);
        });
    }, true);

    document.addEventListener('click', function (event) {
        var el = event.target && event.target.closest ? event.target.closest('[onclick]') : null;
        if (!el) {
            return;
        }
        var code = el.getAttribute('onclick') || '';
        if (code.indexOf('confirm(') === -1) {
            return;
        }
        if (el.dataset.psmConfirmed === '1') {
            el.dataset.psmConfirmed = '';
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        window.psmConfirm(extractConfirmMessage(code), function () {
            el.dataset.psmConfirmed = '1';
            var original = window.confirm;
            window.confirm = function () { return true; };
            el.click();
            window.confirm = original;
        });
    }, true);

    function linkText(link) {
        if (!link) {
            return '';
        }
        var label = link.querySelector('p');
        var source = label || link;
        var text = '';
        source.childNodes.forEach(function (node) {
            if (node.nodeType === Node.TEXT_NODE) {
                text += node.textContent;
            }
        });
        text = text.trim();
        return text || source.textContent.replace(/\s+/g, ' ').trim();
    }

    function renderBreadcrumbs() {
        var nav = document.querySelector('.psm-breadcrumbs');
        if (!nav || nav.childElementCount) {
            return;
        }
        var items = [];
        var home = document.querySelector('.nav-sidebar a.nav-link[href*="dashboard"]');
        if (home) {
            items.push({ text: 'Home', href: home.getAttribute('href') });
        }
        var active = document.querySelector('.nav-sidebar .nav-treeview .nav-link.active')
            || document.querySelector('.nav-sidebar > .nav-item > .nav-link.active');
        if (active) {
            var tree = active.closest('.has-treeview');
            if (tree) {
                var parentText = linkText(tree.querySelector(':scope > a.nav-link'));
                if (parentText) {
                    items.push({ text: parentText });
                }
            }
            var activeText = linkText(active);
            if (activeText && (!items.length || items[items.length - 1].text !== activeText)) {
                items.push({ text: activeText });
            }
        }
        var heading = document.querySelector('.content-header h1');
        if (heading) {
            var title = heading.textContent.replace(/\s+/g, ' ').trim();
            if (title && (!items.length || items[items.length - 1].text !== title)) {
                items.push({ text: title });
            }
        }
        if (!items.length) {
            return;
        }
        nav.innerHTML = items.map(function (item, index) {
            var last = index === items.length - 1;
            var label = escapeHtml(item.text);
            var piece = (!last && item.href)
                ? '<a href="' + escapeHtml(item.href) + '">' + label + '</a>'
                : '<span' + (last ? ' aria-current="page"' : '') + '>' + label + '</span>';
            return piece;
        }).join('<span class="psm-crumb-sep" aria-hidden="true">/</span>');
    }

    function markRequiredFields() {
        document.querySelectorAll('input[required], select[required], textarea[required]').forEach(function (field) {
            var label = field.id ? document.querySelector('label[for="' + field.id + '"]') : null;
            if (!label && field.closest('.form-group')) {
                label = field.closest('.form-group').querySelector('label');
            }
            if (label) {
                label.classList.add('psm-required');
            }
        });
    }

    function actionButtonLabel(btn) {
        var existing = btn.getAttribute('aria-label') || btn.getAttribute('title');
        if (existing) {
            return existing;
        }
        var icon = btn.querySelector('i');
        if (!icon) {
            return '';
        }
        var names = [
            ['fa-eye', 'View'],
            ['fa-edit', 'Edit'],
            ['fa-pen', 'Edit'],
            ['fa-pencil-alt', 'Edit'],
            ['fa-trash-alt', 'Delete'],
            ['fa-trash', 'Delete'],
            ['fa-copy', 'Clone'],
            ['fa-robot', 'AI Enrichment'],
            ['fa-code-branch', 'Merge']
        ];
        for (var i = 0; i < names.length; i++) {
            if (icon.classList.contains(names[i][0])) {
                return names[i][1];
            }
        }
        return '';
    }

    function isIconOnlyButton(btn) {
        var clone = btn.cloneNode(true);
        clone.querySelectorAll('i, svg').forEach(function (icon) {
            icon.remove();
        });
        return clone.textContent.replace(/\s+/g, '') === '';
    }

    function labelActionButton(btn) {
        var label = actionButtonLabel(btn);
        if (!label) {
            return;
        }
        if (!btn.getAttribute('aria-label')) {
            btn.setAttribute('aria-label', label);
        }
        if (!btn.getAttribute('title')) {
            btn.setAttribute('title', label);
        }
    }

    function enhanceRowActions(root) {
        var scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('table .btn-group, .dtr-details .btn-group, .dtr-data .btn-group').forEach(function (group) {
            if (group.closest('.psm-filter-shell')) {
                return;
            }
            var buttons = group.querySelectorAll('.btn');
            if (!buttons.length) {
                return;
            }
            var iconOnly = true;
            buttons.forEach(function (btn) {
                if (!isIconOnlyButton(btn)) {
                    iconOnly = false;
                }
            });
            if (!iconOnly) {
                return;
            }
            group.classList.add('psm-row-actions');
            buttons.forEach(labelActionButton);
        });
        scope.querySelectorAll('table td > a.btn, table td > button.btn, .dtr-data > a.btn, .dtr-data > button.btn').forEach(function (btn) {
            if (btn.closest('.btn-group') || btn.closest('.psm-filter-shell') || !isIconOnlyButton(btn)) {
                return;
            }
            btn.classList.add('psm-row-action');
            labelActionButton(btn);
        });
        enableTooltips();
    }

    function enableTooltips() {
        if (!window.jQuery || !jQuery.fn.tooltip) {
            return;
        }
        jQuery('[title]').each(function () {
            var $el = jQuery(this);
            if (!$el.attr('title') || $el.data('bs.tooltip')) {
                return;
            }
            $el.tooltip({ container: 'body', trigger: 'hover', boundary: 'window' });
        });
    }

    function restyleCharts() {
        if (typeof Chart === 'undefined' || !Chart.instances) {
            return;
        }
        var muted = cssVar('--psm-text-muted', '#64748b');
        var grid = cssVar('--psm-border', '#e6edf7');
        var text = cssVar('--psm-text', '#0f172a');
        var surface = cssVar('--psm-surface', '#ffffff');
        Object.keys(Chart.instances).forEach(function (key) {
            var chart = Chart.instances[key];
            if (!chart || !chart.options) {
                return;
            }
            if (chart.options.legend && chart.options.legend.labels) {
                chart.options.legend.labels.fontColor = text;
            }
            if (chart.options.scales) {
                ['xAxes', 'yAxes'].forEach(function (axisName) {
                    (chart.options.scales[axisName] || []).forEach(function (axis) {
                        if (axis.ticks) {
                            axis.ticks.fontColor = muted;
                        }
                        if (axis.gridLines) {
                            axis.gridLines.color = grid;
                            axis.gridLines.zeroLineColor = grid;
                        }
                    });
                });
            }
            (chart.data.datasets || []).forEach(function (dataset) {
                if (chart.config && chart.config.type === 'doughnut') {
                    dataset.borderColor = surface;
                }
            });
            chart.update();
        });
    }

    function openMenuSearch(event) {
        event.preventDefault();
        var body = document.body;
        var closed = body.classList.contains('sidebar-collapse')
            || (window.innerWidth < 992 && !body.classList.contains('sidebar-open'));
        if (closed) {
            var toggler = document.querySelector('[data-widget="pushmenu"]');
            if (toggler) {
                toggler.click();
            }
        }
        window.setTimeout(function () {
            var input = document.getElementById('psm-sidebar-search');
            if (input) {
                input.focus();
            }
        }, closed ? 280 : 0);
    }

    function isFilterMobile() {
        return window.matchMedia('(max-width: 991.98px)').matches;
    }

    function countActiveFilters(shell) {
        var count = 0;
        shell.querySelectorAll('input, select, textarea').forEach(function (field) {
            if (field.closest('.psm-filter-shell__header') || field.closest('.select2-container')) {
                return;
            }
            var type = (field.type || '').toLowerCase();
            if (type === 'hidden' || type === 'submit' || type === 'button' || type === 'reset' || type === 'image') {
                return;
            }
            if (type === 'checkbox' || type === 'radio') {
                if (field.checked) {
                    count += 1;
                }
                return;
            }
            var value = String(field.value || '').trim().toLowerCase();
            if (!value || value === 'all') {
                return;
            }
            count += 1;
        });
        return count;
    }

    function updateFilterCount(shell) {
        var badge = shell.querySelector('.psm-filter-shell__badge');
        if (!badge) {
            return;
        }
        var count = countActiveFilters(shell);
        if (count > 0) {
            badge.hidden = false;
            badge.textContent = count + ' Active';
        } else {
            badge.hidden = true;
            badge.textContent = '';
        }
    }

    function syncFilterShell(shell) {
        var button = shell.querySelector('.psm-filter-shell__toggle');
        var panel = shell.querySelector('.psm-filter-shell__body');
        var expanded = !isFilterMobile() || shell.classList.contains('is-open');
        if (button) {
            button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        }
        if (panel) {
            panel.setAttribute('aria-hidden', expanded ? 'false' : 'true');
            if (expanded) {
                panel.removeAttribute('inert');
            } else {
                panel.setAttribute('inert', '');
            }
        }
        if (!isFilterMobile()) {
            shell.classList.add('is-settled');
        }
        updateFilterCount(shell);
    }

    function setFilterOpen(shell, open) {
        shell.classList.toggle('is-open', open);
        if (open) {
            window.setTimeout(function () {
                if (shell.classList.contains('is-open')) {
                    shell.classList.add('is-settled');
                }
            }, 230);
        } else {
            shell.classList.remove('is-settled');
        }
        syncFilterShell(shell);
    }

    function closeFilterShell(shell) {
        setFilterOpen(shell, false);
    }

    function filterControlCount(shell) {
        var count = 0;
        shell.querySelectorAll('input, select, textarea').forEach(function (field) {
            if (field.closest('.psm-filter-shell__header') || field.closest('.select2-container')) {
                return;
            }
            var type = (field.type || '').toLowerCase();
            if (type === 'hidden' || type === 'submit' || type === 'button' || type === 'reset' || type === 'image') {
                return;
            }
            count += 1;
        });
        return count;
    }

    function initFilterShells() {
        document.querySelectorAll('.psm-filter-shell').forEach(syncFilterShell);
    }

    if (!window.psmFilterShellsBound) {
        window.psmFilterShellsBound = true;
        document.addEventListener('click', function (event) {
            var toggle = event.target.closest('.psm-filter-shell__toggle');
            if (toggle) {
                var shell = toggle.closest('.psm-filter-shell');
                if (!shell || !isFilterMobile()) {
                    return;
                }
                setFilterOpen(shell, !shell.classList.contains('is-open'));
                return;
            }
            var shell = event.target.closest('.psm-filter-shell');
            if (shell) {
                window.setTimeout(function () {
                    updateFilterCount(shell);
                }, 0);
            }
        });
        document.addEventListener('input', function (event) {
            var shell = event.target.closest && event.target.closest('.psm-filter-shell');
            if (shell) {
                updateFilterCount(shell);
            }
        });
        document.addEventListener('change', function (event) {
            var shell = event.target.closest && event.target.closest('.psm-filter-shell');
            if (!shell) {
                return;
            }
            updateFilterCount(shell);
            var appliesImmediately = !shell.querySelector('button[type="submit"], input[type="submit"]')
                && filterControlCount(shell) <= 1;
            if (appliesImmediately && isFilterMobile()) {
                closeFilterShell(shell);
            }
        });
        document.addEventListener('submit', function (event) {
            var shell = event.target.closest && event.target.closest('.psm-filter-shell');
            if (shell && isFilterMobile()) {
                closeFilterShell(shell);
            }
        }, true);
        window.addEventListener('resize', function () {
            document.querySelectorAll('.psm-filter-shell').forEach(syncFilterShell);
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        renderBreadcrumbs();
        markRequiredFields();
        enableTooltips();
        enhanceRowActions();
        initFilterShells();
        window.setTimeout(initFilterShells, 800);
        document.querySelectorAll('a.psm-open-menu-search').forEach(function (link) {
            link.setAttribute('aria-label', 'Search navigation');
            link.addEventListener('click', openMenuSearch);
        });
        document.addEventListener('click', function (event) {
            if (event.target.closest('.adminlte-darkmode-widget')) {
                window.setTimeout(restyleCharts, 30);
            }
        });
        if (window.jQuery) {
            jQuery(document).on('init.dt draw.dt responsive-display.dt', function (event, settings) {
                var table = settings && settings.nTable ? settings.nTable : document;
                enhanceRowActions(table);
            });
        }
    });
})();
