/**
 * SDS System — Application JavaScript
 */

(function() {
    'use strict';

    // ── Sidebar toggle (mobile) ──────────────────────────────
    var sidebar = document.getElementById('sidebar');
    var sidebarToggle = document.getElementById('sidebarToggle');
    var sidebarOverlay = document.getElementById('sidebarOverlay');

    function openSidebar() {
        if (sidebar) sidebar.classList.add('open');
        if (sidebarOverlay) sidebarOverlay.classList.add('open');
        document.body.style.overflow = 'hidden';
    }

    function closeSidebar() {
        if (sidebar) sidebar.classList.remove('open');
        if (sidebarOverlay) sidebarOverlay.classList.remove('open');
        document.body.style.overflow = '';
    }

    if (sidebarToggle) {
        sidebarToggle.addEventListener('click', function() {
            if (sidebar && sidebar.classList.contains('open')) {
                closeSidebar();
            } else {
                openSidebar();
            }
        });
    }

    if (sidebarOverlay) {
        sidebarOverlay.addEventListener('click', closeSidebar);
    }

    // Close sidebar when clicking a link on mobile
    if (sidebar) {
        sidebar.querySelectorAll('.sidebar-menu a').forEach(function(link) {
            link.addEventListener('click', function() {
                if (window.innerWidth <= 900) {
                    closeSidebar();
                }
            });
        });
    }

    // Close sidebar on window resize to desktop
    window.addEventListener('resize', function() {
        if (window.innerWidth > 900) {
            closeSidebar();
        }
    });

    // Scroll the active menu item into view (long menu, short window)
    var nav = document.querySelector('.sidebar-nav');
    var act = nav && nav.querySelector('a.active');
    if (act) {
        var y = act.offsetTop - nav.offsetTop;
        if (y + act.offsetHeight > nav.clientHeight) nav.scrollTop = y - nav.clientHeight / 3;
    }

    // ── Wrap tables for horizontal scrolling on mobile ────
    document.querySelectorAll('.table').forEach(function(table) {
        if (table.parentElement.classList.contains('table-responsive')) return;
        var wrapper = document.createElement('div');
        wrapper.className = 'table-responsive';
        table.parentNode.insertBefore(wrapper, table);
        wrapper.appendChild(table);
    });

    // ── Alerts ──────────────────────────────────────────────
    // Owner, 2026-12-16: "Errors should be shown until they are dismissed."
    // Only success flash messages (data-auto-dismiss, set by
    // flash_messages()) fade out after 5 seconds. Errors, warnings, notes
    // and every in-page alert stay until closed or the page changes.

    // A box hidden when the page loads (inline display:none or the hidden
    // attribute, on the box or a parent) is one the page's own script
    // shows and fills later, maybe more than once (Bulk SDS Publish,
    // Export). Removing it would leave the script writing into a box that
    // is gone, so no x is added here: those pages give their boxes an x
    // that hides the box instead (data-close-hides).
    function hiddenAtLoad(el) {
        for (var n = el; n && n.nodeType === 1; n = n.parentElement) {
            if (n.hidden || (n.style && n.style.display === 'none')) return true;
        }
        return false;
    }

    // Error and warning alerts get a close button (x) when they have none.
    // .alert-static marks a permanent in-page note (e.g. a "cannot be
    // undone" warning, or a box holding a confirmation checkbox): no x.
    document.querySelectorAll('.alert-danger, .alert-warning').forEach(function(alert) {
        if (alert.classList.contains('alert-static')) return;
        if (alert.querySelector('.btn-close') || hiddenAtLoad(alert)) return;
        var btn = document.createElement('button');
        btn.setAttribute('type', 'button');
        btn.className = 'btn-close';
        btn.setAttribute('aria-label', 'Close');
        btn.setAttribute('title', 'Close');
        btn.textContent = '×';
        alert.appendChild(btn);
        alert.classList.add('alert-dismissible');
    });

    document.querySelectorAll('.alert[data-auto-dismiss]').forEach(function(alert) {
        setTimeout(function() {
            alert.style.transition = 'opacity 0.3s';
            alert.style.opacity = '0';
            setTimeout(function() { alert.remove(); }, 300);
        }, 5000);
    });

    // Close button: removes its alert (also for buttons added later). A
    // button with data-close-hides="<id>" hides that element instead, so
    // the page's script can show it again with the next message.
    document.addEventListener('click', function(e) {
        var btn = e.target && e.target.closest ? e.target.closest('.btn-close') : null;
        if (!btn) return;
        var hides = btn.getAttribute('data-close-hides');
        var box = hides ? document.getElementById(hides) : null;
        if (box) {
            box.style.display = 'none';
            return;
        }
        var alert = btn.closest('.alert');
        if (alert) alert.remove();
    });

    // Confirm before delete actions
    document.querySelectorAll('[data-confirm]').forEach(function(el) {
        el.addEventListener('click', function(e) {
            if (!confirm(el.dataset.confirm)) {
                e.preventDefault();
            }
        });
    });

    // CAS number validation on blur
    document.querySelectorAll('input[name^="cas_number"]').forEach(function(input) {
        input.addEventListener('blur', function() {
            var val = input.value.trim();
            if (val === '') return;

            if (!/^\d{2,7}-\d{2}-\d$/.test(val)) {
                input.style.borderColor = '#e74c3c';
                input.title = 'Invalid CAS format. Expected: XXXXXXX-YY-Z';
            } else {
                // Checksum validation
                var parts = val.split('-');
                var digits = parts[0] + parts[1];
                var check = parseInt(parts[2], 10);
                var sum = 0;
                var weight = 1;
                for (var i = digits.length - 1; i >= 0; i--) {
                    sum += parseInt(digits[i], 10) * weight;
                    weight++;
                }
                if (sum % 10 !== check) {
                    input.style.borderColor = '#e67e22';
                    input.title = 'CAS checksum mismatch — verify number';
                } else {
                    input.style.borderColor = '#27ae60';
                    input.title = '';
                }
            }
        });
    });

    // Table sorting: highlight sorted column header
    var params = new URLSearchParams(window.location.search);
    var sortCol = params.get('sort');
    if (sortCol) {
        document.querySelectorAll('th a').forEach(function(a) {
            if (a.href && a.href.includes('sort=' + sortCol)) {
                a.classList.add('is-sorted');
                a.dataset.dir = params.get('dir') === 'desc' ? 'desc' : 'asc';
            }
        });
    }
})();
