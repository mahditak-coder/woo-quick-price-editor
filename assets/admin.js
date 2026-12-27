(function () {
    'use strict';

    var config = window.WCQPE_ADMIN || {};

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var submitter = event.submitter || null;
        var message = (submitter && submitter.getAttribute('data-confirm')) || form.getAttribute('data-confirm') || '';
        if (message && !window.confirm(message)) {
            event.preventDefault();
            return;
        }
        if (form.dataset.wcqpeSubmitting === '1') {
            event.preventDefault();
            return;
        }
        // Quick editor: send only rows whose inputs differ from the loaded values.
        // This also keeps the request below PHP max_input_vars for many variations.
        if (form.hasAttribute('data-wcqpe-quick-form')) {
            form.querySelectorAll('tbody tr').forEach(function (row) {
                var priceInputs = row.querySelectorAll('input[data-wcqpe-orig]');
                if (!priceInputs.length) {
                    return;
                }
                var changed = false;
                priceInputs.forEach(function (input) {
                    if (input.value.trim() !== (input.getAttribute('data-wcqpe-orig') || '').trim()) {
                        changed = true;
                    }
                });
                row.querySelectorAll('input, select, textarea').forEach(function (field) {
                    field.disabled = !changed;
                });
            });
        }
        form.dataset.wcqpeSubmitting = '1';
    });

    window.addEventListener('pageshow', function () {
        document.querySelectorAll('form[data-wcqpe-submitting]').forEach(function (form) {
            form.dataset.wcqpeSubmitting = '';
        });
    });

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target instanceof HTMLInputElement && target.hasAttribute('data-wcqpe-check-all')) {
            var scope = target.closest('form') || target.closest('table') || document;
            scope.querySelectorAll('input[data-wcqpe-row-check]').forEach(function (box) {
                box.checked = target.checked;
            });
        }
    });

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML;
    }

    function parseIds(value) {
        var ids = [];
        String(value || '').split(/[\s,،;]+/u).forEach(function (part) {
            var trimmed = part.trim();
            if (/^\d+$/.test(trimmed)) {
                var id = parseInt(trimmed, 10);
                if (id > 0 && ids.indexOf(id) === -1) {
                    ids.push(id);
                }
            }
        });
        return ids;
    }

    function initSearch(input) {
        var form = input.closest('form');
        if (!form) {
            return;
        }
        var results = form.querySelector('[data-wcqpe-search-results]');
        var textarea = form.querySelector('textarea[name="product_ids_raw"]');
        if (!results || !textarea) {
            return;
        }
        var timer = null;
        var controller = null;

        function hide() {
            results.hidden = true;
            results.innerHTML = '';
        }

        function addId(id) {
            var ids = parseIds(textarea.value);
            if (ids.indexOf(id) === -1) {
                ids.push(id);
            }
            textarea.value = ids.join(',');
        }

        input.addEventListener('input', function () {
            var term = input.value.trim();
            window.clearTimeout(timer);
            if (term.length < 2) {
                hide();
                return;
            }
            timer = window.setTimeout(function () {
                if (controller) {
                    controller.abort();
                }
                controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
                var params = new URLSearchParams();
                params.append('action', 'wcqpe_product_search');
                params.append('nonce', config.searchNonce || '');
                params.append('term', term);
                fetch(config.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                    body: params.toString(),
                    signal: controller ? controller.signal : undefined
                }).then(function (response) {
                    return response.json();
                }).then(function (payload) {
                    if (!payload || !payload.success || !payload.data || !Array.isArray(payload.data.items)) {
                        hide();
                        return;
                    }
                    var items = payload.data.items;
                    if (!items.length) {
                        results.innerHTML = '<div class="wcqpe-search-empty">' + escapeHtml(config.noResults || '') + '</div>';
                        results.hidden = false;
                        return;
                    }
                    var html = '';
                    items.forEach(function (item) {
                        var meta = '#' + escapeHtml(item.id) + ' · ' + escapeHtml(item.type || '');
                        if (item.regular_price) {
                            meta += ' · ' + escapeHtml(item.regular_price);
                        }
                        html += '<button type="button" class="wcqpe-search-add" data-wcqpe-add-id="' + escapeHtml(item.id) + '"><span>' + escapeHtml(item.title) + '</span><span class="wcqpe-result-meta">' + meta + ' — ' + escapeHtml(config.addLabel || '') + '</span></button>';
                    });
                    results.innerHTML = html;
                    results.hidden = false;
                }).catch(function (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    hide();
                });
            }, 250);
        });

        results.addEventListener('click', function (event) {
            var button = event.target instanceof Element ? event.target.closest('[data-wcqpe-add-id]') : null;
            if (button) {
                event.preventDefault();
                var id = parseInt(button.getAttribute('data-wcqpe-add-id') || '0', 10);
                if (id > 0) {
                    addId(id);
                }
                hide();
            }
        });

        document.addEventListener('click', function (event) {
            if (!results.hidden && !results.contains(event.target) && event.target !== input) {
                hide();
            }
        });
    }

    function initOperationPolling(panel) {
        var id = parseInt(panel.getAttribute('data-wcqpe-operation-id') || '0', 10);
        if (id <= 0) {
            return;
        }
        var statusText = panel.querySelector('[data-wcqpe-operation-status-text]');
        var lastStatus = statusText ? statusText.textContent : '';
        var timer = null;

        function stop() {
            if (timer) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        function poll() {
            var params = new URLSearchParams();
            params.append('action', 'wcqpe_operation_status');
            params.append('nonce', config.statusNonce || '');
            params.append('operation_id', String(id));
            fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                body: params.toString()
            }).then(function (response) {
                return response.json();
            }).then(function (payload) {
                if (!payload || !payload.success || !payload.data) {
                    stop();
                    return;
                }
                var data = payload.data;
                if (statusText && data.status_label) {
                    statusText.textContent = data.status_label;
                }
                if (data.terminal) {
                    stop();
                    window.location.reload();
                    return;
                }
                if (lastStatus && data.status_label && data.status_label !== lastStatus) {
                    lastStatus = data.status_label;
                }
            }).catch(function () {
                stop();
            });
        }

        timer = window.setInterval(poll, 5000);
    }

    function faToEnDigits(value) {
        return String(value || '').replace(/[۰-۹]/g, function (d) {
            return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
        }).replace(/[٠-٩]/g, function (d) {
            return String('٠١٢٣٤٥٦٧٨٩'.indexOf(d));
        });
    }

    function pad2(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function toJalali(date) {
        try {
            var parts = new Intl.DateTimeFormat('en-US-u-ca-persian-nu-latn', {year: 'numeric', month: 'numeric', day: 'numeric'}).formatToParts(date);
            var out = {y: 0, m: 0, d: 0};
            parts.forEach(function (part) {
                if (part.type === 'year') { out.y = parseInt(faToEnDigits(part.value).replace(/[^0-9]/g, ''), 10); }
                if (part.type === 'month') { out.m = parseInt(faToEnDigits(part.value).replace(/[^0-9]/g, ''), 10); }
                if (part.type === 'day') { out.d = parseInt(faToEnDigits(part.value).replace(/[^0-9]/g, ''), 10); }
            });
            return out;
        } catch (e) {
            return null;
        }
    }

    function jalaliToDate(jy, jm, jd) {
        var probe = new Date(Date.UTC(jy + 621, 2, 20 + (jm - 1) * 30 + (jd - 1)));
        var start = probe.getTime() - 40 * 86400000;
        var end = probe.getTime() + 40 * 86400000;
        while (start <= end) {
            var mid = Math.floor((start + end) / 2);
            var midDate = new Date(mid);
            var j = toJalali(midDate);
            if (!j) {
                return null;
            }
            if (j.y === jy && j.m === jm && j.d === jd) {
                return midDate;
            }
            if (j.y < jy || (j.y === jy && (j.m < jm || (j.m === jm && j.d < jd)))) {
                start = mid + 86400000;
            } else {
                end = mid - 86400000;
            }
        }
        return null;
    }

    function jalaliMonthLength(jy, jm) {
        if (jm <= 6) {
            return 31;
        }
        if (jm <= 11) {
            return 30;
        }
        var start = toJalali(new Date(Date.UTC(jy + 621, 2, 20)));
        var next = jalaliToDate(jy + 1, 1, 1);
        var first = jalaliToDate(jy, 1, 1);
        if (first && next) {
            return Math.round((next.getTime() - first.getTime()) / 86400000) > 365 ? 30 : 29;
        }
        return start ? 29 : 30;
    }

    function startWeekday(jy, jm) {
        var d = jalaliToDate(jy, jm, 1);
        if (!d) {
            return 0;
        }
        return (d.getUTCDay() + 1) % 7;
    }

    var activePopover = null;

    function closePopover() {
        if (activePopover) {
            activePopover.remove();
            activePopover = null;
        }
    }

    function openJalaliCalendar(input) {
        if (activePopover && activePopover.getAttribute('data-for') === input.id) {
            closePopover();
            return;
        }
        closePopover();
        var now = toJalali(new Date());
        if (!now) {
            return;
        }
        var current = {y: now.y, m: now.m};
        var value = faToEnDigits(input.value || '').trim();
        var match = value.match(/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})$/);
        if (match && parseInt(match[1], 10) > 1200 && parseInt(match[1], 10) < 1600) {
            current.y = parseInt(match[1], 10);
            current.m = parseInt(match[2], 10);
        }
        var popover = document.createElement('div');
        popover.className = 'wcqpe-cal-popover';
        popover.setAttribute('data-for', input.id);
        popover.setAttribute('dir', 'rtl');

        function render() {
            var months = config.jalaliMonths || [];
            var weekdays = config.jalaliWeekdays || [];
            var days = jalaliMonthLength(current.y, current.m);
            var offset = startWeekday(current.y, current.m);
            var html = '<div class="wcqpe-cal-head">';
            html += '<button type="button" class="button-link" data-cal-nav="prev" aria-label="' + escapeHtml(config.jalaliPrev || '') + '">&rsaquo;</button>';
            html += '<strong>' + escapeHtml((months[current.m - 1] || '') + ' ' + current.y) + '</strong>';
            html += '<button type="button" class="button-link" data-cal-nav="next" aria-label="' + escapeHtml(config.jalaliNext || '') + '">&lsaquo;</button>';
            html += '</div><div class="wcqpe-cal-grid">';
            weekdays.forEach(function (day) {
                html += '<span class="wcqpe-cal-wd">' + escapeHtml(day) + '</span>';
            });
            for (var i = 0; i < offset; i++) {
                html += '<span></span>';
            }
            for (var d = 1; d <= days; d++) {
                html += '<button type="button" class="wcqpe-cal-day" data-cal-day="' + d + '">' + d + '</button>';
            }
            html += '</div><div class="wcqpe-cal-foot"><button type="button" class="button button-small" data-cal-today="1">' + escapeHtml(config.jalaliToday || '') + '</button></div>';
            popover.innerHTML = html;
        }

        popover.addEventListener('click', function (event) {
            var target = event.target instanceof Element ? event.target : null;
            if (!target) {
                return;
            }
            var nav = target.closest('[data-cal-nav]');
            if (nav) {
                event.preventDefault();
                if (nav.getAttribute('data-cal-nav') === 'next') {
                    current.m++;
                    if (current.m > 12) { current.m = 1; current.y++; }
                } else {
                    current.m--;
                    if (current.m < 1) { current.m = 12; current.y--; }
                }
                render();
                return;
            }
            var day = target.closest('[data-cal-day]');
            if (day) {
                event.preventDefault();
                input.value = current.y + '/' + pad2(current.m) + '/' + pad2(parseInt(day.getAttribute('data-cal-day') || '1', 10));
                input.dispatchEvent(new Event('change', {bubbles: true}));
                closePopover();
                input.focus();
                return;
            }
            if (target.closest('[data-cal-today]')) {
                event.preventDefault();
                var today = toJalali(new Date());
                if (today) {
                    current.y = today.y;
                    current.m = today.m;
                    render();
                    input.value = today.y + '/' + pad2(today.m) + '/' + pad2(today.d);
                    input.dispatchEvent(new Event('change', {bubbles: true}));
                    closePopover();
                }
            }
        });
        render();
        document.body.appendChild(popover);
        var rect = input.getBoundingClientRect();
        popover.style.position = 'absolute';
        popover.style.top = (rect.bottom + window.scrollY + 4) + 'px';
        popover.style.right = Math.max(8, document.documentElement.clientWidth - rect.right) + 'px';
        activePopover = popover;
    }

    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        var btn = target.closest('[data-wcqpe-jalali-btn]');
        if (btn) {
            event.preventDefault();
            var input = document.getElementById(btn.getAttribute('data-wcqpe-jalali-btn') || '');
            if (input) {
                openJalaliCalendar(input);
            }
            return;
        }
        if (activePopover && !activePopover.contains(target)) {
            closePopover();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closePopover();
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('input[data-wcqpe-search]').forEach(initSearch);
        document.querySelectorAll('[data-wcqpe-operation-id][data-wcqpe-operation-active="1"]').forEach(initOperationPolling);
    });
})();
