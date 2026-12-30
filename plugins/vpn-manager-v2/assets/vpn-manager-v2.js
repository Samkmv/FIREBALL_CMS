(function () {
    'use strict';

    function ready(callback) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback, {once: true});
            return;
        }
        callback();
    }

    function setupPlanNodes(container) {
        var list = container.querySelector('[data-vpn-v2-plan-node-list]');
        var template = container.querySelector('[data-vpn-v2-plan-node-template]');
        var addButton = container.querySelector('[data-vpn-v2-node-add]');
        if (!list || !template || !addButton) {
            return;
        }

        var preset = container.form?.querySelector('[data-vpn-v2-preset-select]');
        if (preset) {
            var presetLink = container.form.querySelector('[data-vpn-v2-preset-link]');
            var updateSource = function () {
                container.hidden = container.disabled = preset.value !== '';
                presetLink.href = presetLink.dataset.base + (preset.value ? '/' + preset.value : '');
            };
            preset.addEventListener('change', updateSource);
            updateSource();
        }

        var nextIndex = parseInt(container.getAttribute('data-next-index') || '0', 10);
        var autoLabel = container.getAttribute('data-flow-auto-label') || 'Automatic';
        var noneLabel = container.getAttribute('data-flow-none-label') || 'No Flow';

        function rebuildFlow(row) {
            var inboundSelect = row.querySelector('[data-vpn-v2-node-inbound]');
            var flowSelect = row.querySelector('[data-vpn-v2-node-flow]');
            if (!inboundSelect || !flowSelect) {
                return;
            }

            var selected = inboundSelect.options[inboundSelect.selectedIndex];
            var allowed = [];
            if (selected && selected.getAttribute('data-allowed-flows')) {
                try {
                    allowed = JSON.parse(selected.getAttribute('data-allowed-flows'));
                } catch (error) {
                    allowed = [];
                }
            }

            var current = flowSelect.value || '__auto__';
            flowSelect.replaceChildren();
            flowSelect.add(new Option(autoLabel, '__auto__'));
            allowed.forEach(function (flow) {
                if (typeof flow === 'string' && flow !== '') {
                    flowSelect.add(new Option(flow, flow));
                }
            });
            flowSelect.add(new Option(noneLabel, '__none__'));

            var supported = Array.prototype.some.call(flowSelect.options, function (option) {
                return option.value === current;
            });
            flowSelect.value = supported ? current : '__auto__';
        }

        function filterInbounds(row) {
            var serverSelect = row.querySelector('[data-vpn-v2-node-server]');
            var inboundSelect = row.querySelector('[data-vpn-v2-node-inbound]');
            if (!serverSelect || !inboundSelect) {
                return;
            }

            var serverId = serverSelect.value;
            var current = inboundSelect.value;
            Array.prototype.forEach.call(inboundSelect.options, function (option) {
                if (option.value === '') {
                    option.hidden = false;
                    option.disabled = false;
                    return;
                }

                var matches = serverId !== '' && option.getAttribute('data-server-id') === serverId;
                var eligible = option.getAttribute('data-eligible') === '1'
                    || (option.defaultSelected && option.value === current);
                option.hidden = !matches;
                option.disabled = !matches || !eligible;
            });

            var currentOption = Array.prototype.find.call(inboundSelect.options, function (option) {
                return option.value === current;
            });
            if (!currentOption || currentOption.disabled || currentOption.hidden) {
                inboundSelect.value = '';
            }
            rebuildFlow(row);
        }

        function setupRow(row) {
            if (row.getAttribute('data-vpn-v2-initialized') === '1') {
                return;
            }
            row.setAttribute('data-vpn-v2-initialized', '1');

            var serverSelect = row.querySelector('[data-vpn-v2-node-server]');
            var inboundSelect = row.querySelector('[data-vpn-v2-node-inbound]');
            var removeButton = row.querySelector('[data-vpn-v2-node-remove]');
            if (serverSelect) {
                serverSelect.addEventListener('change', function () {
                    filterInbounds(row);
                });
            }
            if (inboundSelect) {
                inboundSelect.addEventListener('change', function () {
                    rebuildFlow(row);
                });
            }
            if (removeButton) {
                removeButton.addEventListener('click', function () {
                    row.remove();
                });
            }

            filterInbounds(row);
        }

        Array.prototype.forEach.call(list.querySelectorAll('[data-vpn-v2-plan-node-row]'), setupRow);
        addButton.addEventListener('click', function () {
            var html = template.innerHTML.replaceAll('__INDEX__', String(nextIndex++));
            var wrapper = document.createElement('div');
            wrapper.innerHTML = html.trim();
            var row = wrapper.firstElementChild;
            if (!row) {
                return;
            }
            list.appendChild(row);
            setupRow(row);
        });
    }

    function legacyCopy(value) {
        var textarea = document.createElement('textarea');
        textarea.value = value;
        textarea.readOnly = true;
        textarea.setAttribute('aria-hidden', 'true');
        textarea.style.position = 'fixed';
        textarea.style.top = '0';
        textarea.style.left = '0';
        textarea.style.width = '1px';
        textarea.style.height = '1px';
        textarea.style.opacity = '0';
        textarea.style.fontSize = '16px';
        document.body.appendChild(textarea);
        textarea.focus();
        textarea.select();
        textarea.setSelectionRange(0, textarea.value.length);
        var copied = false;
        try {
            copied = document.execCommand('copy');
        } catch (error) {
            copied = false;
        } finally {
            textarea.remove();
        }

        return copied;
    }

    function copyText(value) {
        return new Promise(function (resolve, reject) {
            if (legacyCopy(value)) {
                resolve();
                return;
            }
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(value).then(resolve).catch(reject);
                return;
            }
            reject(new Error('copy_failed'));
        });
    }

    function setupProfileCopy() {
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-vpn-v2-copy-value]');
            if (!button || button.disabled) {
                return;
            }
            event.preventDefault();
            var value = button.getAttribute('data-vpn-v2-copy-value') || '';
            if (!value) {
                return;
            }
            var label = button.querySelector('[data-vpn-v2-copy-label]');
            var status = button.parentElement ? button.parentElement.querySelector('[data-vpn-v2-copy-status]') : null;
            var original = button.getAttribute('data-vpn-v2-copy-original') || (label ? label.textContent : '');
            button.setAttribute('data-vpn-v2-copy-original', original);
            copyText(value).then(function () {
                var message = button.getAttribute('data-vpn-v2-copy-done') || original;
                if (label) {
                    label.textContent = message;
                }
                if (status) {
                    status.textContent = message;
                }
                window.setTimeout(function () {
                    if (label) {
                        label.textContent = original;
                    }
                }, 1800);
            }).catch(function () {
                var message = button.getAttribute('data-vpn-v2-copy-failed') || '';
                if (status) {
                    status.textContent = message;
                }
                var manual = button.parentElement ? button.parentElement.querySelector('[data-vpn-v2-manual-copy]') : null;
                var input = manual ? manual.querySelector('[data-vpn-v2-copy-input]') : null;
                if (manual) {
                    manual.classList.remove('d-none');
                }
                if (input) {
                    input.focus();
                    input.select();
                    input.setSelectionRange(0, input.value.length);
                }
            });
        });
    }

    function operationAlert(form) {
        return form.closest('main, .container, .container-fluid')?.querySelector('[data-vpn-v2-operation-alert]')
            || document.querySelector('[data-vpn-v2-operation-alert]');
    }

    function showOperationStatus(container, type, message, busy) {
        if (!container) {
            return;
        }
        var alert = document.createElement('div');
        alert.className = 'alert alert-' + type + ' rounded-4 d-flex align-items-start gap-2';
        alert.setAttribute('role', 'status');
        if (busy) {
            var spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm flex-shrink-0 mt-1';
            spinner.setAttribute('aria-hidden', 'true');
            alert.append(spinner);
        }
        var label = document.createElement('span');
        label.textContent = message;
        alert.append(label);
        container.replaceChildren(alert);
    }

    function operationMessage(container, attribute, fallback) {
        return container ? (container.getAttribute(attribute) || fallback) : fallback;
    }

    function operationIsWaiting(data) {
        return ['pending', 'queued', 'running'].indexOf(String(data.status || '')) !== -1;
    }

    function operationResult(container, data, fromPoll) {
        var status = String(data.status || '');
        var busy = operationIsWaiting(data);
        var message = String((fromPoll ? data.status_label : data.message) || data.status_label || status);
        if (Number(data.total_count) > 0) {
            message += ' · ' + Number(data.processed_count || 0) + ' / ' + Number(data.total_count);
        }
        if (data.last_error && ['failed', 'retry', 'cancelled'].indexOf(status) !== -1
            && message.indexOf(String(data.last_error)) === -1) {
            message += ' — ' + String(data.last_error);
        }
        showOperationStatus(container,
            status === 'completed' ? 'success' : (status === 'failed' ? 'danger'
                : (['completed_partial', 'cancelled', 'retry'].indexOf(status) !== -1 ? 'warning' : 'info')),
            message, busy);
    }

    function localOperationUrl(url) {
        var target = new URL(url, window.location.href);
        if (target.origin !== window.location.origin) throw new Error('operation_failed');
        return target.href;
    }

    async function pollOperation(url, container) {
        url = localOperationUrl(url);
        var failures = 0;
        for (var attempt = 0; attempt < 150; attempt++) {
            await new Promise(function (resolve) { window.setTimeout(resolve, 2000); });
            var controller = new AbortController();
            var timeout = window.setTimeout(function () { controller.abort(); }, 15000);
            var data;
            try {
                var response = await fetch(url, {credentials: 'same-origin', cache: 'no-store',
                    headers: {'Accept': 'application/json'}, signal: controller.signal});
                if (!response.ok) throw new Error('operation_failed');
                data = await response.json();
                if (!data.status) throw new Error('operation_failed');
                failures = 0;
            } catch (error) {
                if (++failures >= 3) break;
                continue;
            } finally {
                window.clearTimeout(timeout);
            }
            operationResult(container, data, true);
            // A delayed retry is not a completed operation and must not spin indefinitely.
            if (!operationIsWaiting(data)) return data;
        }
        throw new Error(operationMessage(container, 'data-vpn-v2-operation-unknown',
            'The result is unknown. Check Operations before starting it again.'));
    }

    async function refreshOperationView(container, subscriptionUpdated) {
        var selector = subscriptionUpdated
            ? '[data-vpn-v2-subscription-refresh]'
            : '[data-vpn-v2-operations-table]';
        var regions = Array.from(document.querySelectorAll(selector));
        if (!regions.length) return;
        var controller = new AbortController();
        var timeout = window.setTimeout(function () { controller.abort(); }, 15000);
        try {
            var response = await fetch(window.location.href, {credentials: 'same-origin', cache: 'no-store',
                headers: {'Accept': 'text/html'}, signal: controller.signal});
            if (!response.ok || response.redirected) throw new Error('operation_refresh_failed');
            var page = new DOMParser().parseFromString(await response.text(), 'text/html');
            var nextRegions = Array.from(page.querySelectorAll(selector));
            var replacements = regions.map(function (region) {
                return nextRegions.find(function (next) {
                    return next.dataset.vpnV2SubscriptionRefresh === region.dataset.vpnV2SubscriptionRefresh;
                });
            });
            if (replacements.some(function (next) { return !next; })) throw new Error('operation_refresh_failed');
            regions.forEach(function (region, index) {
                var next = document.importNode(replacements[index], true);
                next.querySelectorAll('[data-vpn-v2-keep-open]').forEach(function (details) {
                    var previous = region.querySelector('#' + details.id);
                    if (previous) details.open = previous.open;
                });
                region.replaceWith(next);
                next.querySelectorAll('[data-vpn-v2-connection-order]').forEach(setupConnectionOrder);
                next.querySelectorAll('[data-vpn-v2-client-inspect]').forEach(setupClientInspection);
                next.querySelectorAll('[data-vpn-v2-client-traffic-refresh]').forEach(setupServerTraffic);
            });
        } catch (error) {
            var notice = document.createElement('div');
            notice.className = 'alert alert-warning rounded-4';
            notice.textContent = operationMessage(container, subscriptionUpdated
                ? 'data-vpn-v2-subscription-refresh-failed' : 'data-vpn-v2-operation-refresh-failed',
                'The result was received, but the table could not be refreshed. Refresh the page manually.');
            if (container) container.append(notice);
        } finally {
            window.clearTimeout(timeout);
        }
    }

    function setupLiveSubscriptionSearch(form) {
        var input = form.elements.q;
        var status = form.elements.status;
        var results = document.querySelector('[data-vpn-v2-search-results]');
        var count = form.querySelector('[data-vpn-v2-search-count]');
        var clear = form.querySelector('[data-vpn-v2-search-clear]');
        var timer;
        var request;
        if (!input || !status || !results || !count || !clear) return;

        function refresh(delay) {
            window.clearTimeout(timer);
            if (request) request.abort();
            timer = window.setTimeout(async function () {
                var controller = new AbortController();
                request = controller;
                var url = new URL(form.action);
                if (input.value.trim()) url.searchParams.set('q', input.value.trim());
                if (status.value) url.searchParams.set('status', status.value);
                results.setAttribute('aria-busy', 'true');
                try {
                    var response = await fetch(url, {credentials: 'same-origin', cache: 'no-store',
                        headers: {'Accept': 'text/html', 'X-VPN-Subscription-Search': '1'}, signal: controller.signal});
                    if (!response.ok || new URL(response.url).pathname !== url.pathname) throw new Error('search_failed');
                    var page = new DOMParser().parseFromString(await response.text(), 'text/html');
                    if (controller.signal.aborted) return;
                    var next = page.querySelector('[data-vpn-v2-search-results]');
                    var nextCount = page.querySelector('[data-vpn-v2-search-count]');
                    if (!next || !nextCount) throw new Error('search_failed');
                    results.replaceChildren.apply(results, Array.from(next.childNodes));
                    count.textContent = nextCount.textContent.trim();
                    clear.hidden = !url.search;
                    document.querySelectorAll('[data-vpn-subscription-status]').forEach(function (link) {
                        if (link.dataset.vpnSubscriptionStatus === status.value) link.setAttribute('aria-current', 'page');
                        else link.removeAttribute('aria-current');
                    });
                    window.history.replaceState(window.history.state, '', url);
                } catch (error) {
                    if (!controller.signal.aborted) count.textContent = form.dataset.searchFailed;
                } finally {
                    if (request === controller) results.removeAttribute('aria-busy');
                }
            }, delay);
        }

        input.addEventListener('input', function (event) {
            if (!event.isComposing) refresh(250);
        });
        input.addEventListener('compositionend', function () { refresh(250); });
        status.addEventListener('change', function () { refresh(0); });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            refresh(0);
        });
    }

    function setupAsyncOperations() {
        var busy = false;
        document.addEventListener('submit', async function (event) {
            var form = event.target.closest('form[data-vpn-v2-async-operation]');
            if (!form) {
                return;
            }
            var usesAdminConfirmation = form.hasAttribute('data-admin-delete-form');
            if (usesAdminConfirmation && form.dataset.deleteConfirmed !== '1') {
                event.preventDefault();
                return;
            }
            event.preventDefault();
            if (busy) return;
            if (usesAdminConfirmation) {
                var modalElement = document.querySelector('[data-admin-delete-modal]');
                var bootstrapApi = typeof bootstrap !== 'undefined' ? bootstrap : (window.bootstrap || null);
                if (modalElement && bootstrapApi && bootstrapApi.Modal) {
                    bootstrapApi.Modal.getOrCreateInstance(modalElement).hide();
                }
            }
            var button = event.submitter || form.querySelector('button[type="submit"]');
            var container = operationAlert(form);
            var body = new FormData(form);
            var controls = Array.from(document.querySelectorAll('form[data-vpn-v2-async-operation] button, [data-vpn-v2-operations-table] button'))
                .map(function (control) { return {element: control, disabled: control.disabled}; });
            var table = document.querySelector('[data-vpn-v2-operations-table]');
            var originalChildren = button ? Array.from(button.childNodes) : [];
            var originalWidth = button ? button.style.minWidth : '';
            var loading = operationMessage(container, 'data-vpn-v2-operation-loading', 'Processing…');
            var refreshSubscription = false;
            var restoreFocus = button === document.activeElement;
            busy = true;
            controls.forEach(function (control) { control.element.disabled = true; });
            if (container) container.setAttribute('aria-busy', 'true');
            if (table) table.setAttribute('aria-busy', 'true');
            if (button) {
                button.style.minWidth = button.getBoundingClientRect().width + 'px';
                button.setAttribute('aria-busy', 'true');
                var spinner = document.createElement('span');
                spinner.className = 'spinner-border spinner-border-sm me-2';
                spinner.setAttribute('aria-hidden', 'true');
                var label = document.createElement('span');
                label.textContent = loading;
                button.replaceChildren(spinner, label);
            }
            showOperationStatus(container, 'info', loading, true);
            try {
                var response = await fetch(localOperationUrl(form.action), {method: 'POST', body: body,
                    credentials: 'same-origin', headers: {'Accept': 'application/json'}});
                var data;
                try { data = await response.json(); } catch (error) { throw new Error(response.ok ? 'operation_unknown' : 'operation_failed'); }
                if (!response.ok) throw new Error(data.error || 'operation_failed');
                if (!data.status) throw new Error('operation_unknown');
                operationResult(container, data, false);
                if (data.progress_url && operationIsWaiting(data)) data = await pollOperation(data.progress_url, container);
                refreshSubscription = form.hasAttribute('data-vpn-v2-sync-subscription') && !operationIsWaiting(data);
            } catch (error) {
                var fallback = operationMessage(
                    container,
                    'data-vpn-v2-operation-failed',
                    'The operation could not be completed.'
                );
                var message = error.message || fallback;
                if (message === 'Failed to fetch' || message === 'operation_failed') {
                    message = message === 'operation_failed' ? fallback : operationMessage(container,
                        'data-vpn-v2-operation-unknown', 'The result is unknown. Check Operations before starting it again.');
                }
                if (message === 'operation_unknown') message = operationMessage(container,
                    'data-vpn-v2-operation-unknown', 'The result is unknown. Check Operations before starting it again.');
                showOperationStatus(container, 'danger', message);
            } finally {
                await refreshOperationView(container, refreshSubscription);
                controls.forEach(function (control) { control.element.disabled = control.disabled; });
                if (button) {
                    button.replaceChildren.apply(button, originalChildren);
                    button.style.minWidth = originalWidth;
                    button.removeAttribute('aria-busy');
                }
                if (container) container.removeAttribute('aria-busy');
                if (table) table.removeAttribute('aria-busy');
                if (refreshSubscription && restoreFocus && document.activeElement === document.body) {
                    document.querySelector('[data-vpn-v2-sync-subscription] button')?.focus({preventScroll: true});
                }
                busy = false;
            }
        });
    }

    function setupConnectionOrder(container) {
        var list = container.querySelector('[data-vpn-v2-connection-order-list]');
        if (!list) {
            return;
        }
        var dragged = null;

        function updateButtons() {
            var items = list.querySelectorAll('[data-vpn-v2-connection-order-item]');
            Array.prototype.forEach.call(items, function (item, index) {
                var position = item.querySelector('[data-vpn-v2-order-position]');
                if (position) {
                    position.textContent = String(index + 1);
                }
                var up = item.querySelector('[data-vpn-v2-order-move="up"]');
                var down = item.querySelector('[data-vpn-v2-order-move="down"]');
                if (up) {
                    up.disabled = index === 0;
                }
                if (down) {
                    down.disabled = index === items.length - 1;
                }
            });
        }

        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-vpn-v2-order-move]');
            var item = button ? button.closest('[data-vpn-v2-connection-order-item]') : null;
            if (!button || !item) {
                return;
            }
            var direction = button.getAttribute('data-vpn-v2-order-move');
            if (direction === 'up' && item.previousElementSibling) {
                list.insertBefore(item, item.previousElementSibling);
            } else if (direction === 'down' && item.nextElementSibling) {
                list.insertBefore(item.nextElementSibling, item);
            }
            updateButtons();
        });

        list.addEventListener('dragstart', function (event) {
            dragged = event.target.closest('[data-vpn-v2-connection-order-item]');
            if (!dragged) {
                return;
            }
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', 'vpn-v2-connection');
            dragged.classList.add('opacity-50');
        });
        list.addEventListener('dragover', function (event) {
            var target = event.target.closest('[data-vpn-v2-connection-order-item]');
            if (!dragged || !target || target === dragged) {
                return;
            }
            event.preventDefault();
            var bounds = target.getBoundingClientRect();
            list.insertBefore(dragged, event.clientY < bounds.top + bounds.height / 2 ? target : target.nextElementSibling);
            updateButtons();
        });
        list.addEventListener('dragend', function () {
            if (dragged) {
                dragged.classList.remove('opacity-50');
            }
            dragged = null;
            updateButtons();
        });

        updateButtons();
    }

    function formatMetricBytes(value, units) {
        if (value === null || value === undefined || value === '') {
            return '—';
        }
        var bytes = Number(value);
        if (!Number.isFinite(bytes) || bytes < 0) {
            return '—';
        }
        var localized = Array.isArray(units);
        units = units || ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        var index = 0;
        while (bytes >= 1024 && index < units.length - 1) {
            bytes /= 1024;
            index++;
        }
        var precision = index === 0 || bytes >= 100 ? 0 : (bytes >= 10 ? 1 : 2);

        var formatted = bytes.toFixed(localized ? (index === 0 ? 0 : 2) : precision);
        if (localized) formatted = formatted.replace(/(\.[0-9]*?)0+$/, '$1').replace(/\.$/, '');
        return formatted + ' ' + units[index];
    }

    function formatUptime(value, labels) {
        if (value === null || value === undefined || value === '') {
            return '—';
        }
        var seconds = Math.max(0, Number(value));
        if (!Number.isFinite(seconds)) {
            return '—';
        }
        var days = Math.floor(seconds / 86400);
        var hours = Math.floor((seconds % 86400) / 3600);
        var minutes = Math.floor((seconds % 3600) / 60);

        return (days > 0 ? days + ' ' + labels.days + ' ' : '')
            + hours + ' ' + labels.hours + ' ' + minutes + ' ' + labels.minutes;
    }

    function setupServerMetrics(container) {
        var cards = Array.prototype.slice.call(container.querySelectorAll('[data-vpn-v2-server-metric-card]'));
        var refresh = container.querySelector('[data-vpn-v2-refresh-metrics]');
        var attention = document.querySelector('[data-vpn-v2-metrics-attention]');
        var loadingLabel = container.getAttribute('data-loading-label') || 'Loading…';
        var errorLabel = container.getAttribute('data-error-label') || 'Metrics unavailable';
        var disabledLabel = container.getAttribute('data-disabled-label') || 'Server disabled';
        var uptimeLabels = {
            days: container.getAttribute('data-days-label') || 'd',
            hours: container.getAttribute('data-hours-label') || 'h',
            minutes: container.getAttribute('data-minutes-label') || 'm'
        };
        var coresLabel = container.getAttribute('data-cores-label') || 'cores';

        function showIssue(card, message) {
            if (!attention) return;
            var item = document.getElementById(card.dataset.issueId);
            if (!item || !attention.contains(item)) return;
            item.querySelector('[data-vpn-v2-panel-issue-message]').textContent = message;
            item.hidden = !message;
            attention.hidden = !attention.querySelector('li:not([hidden])');
        }

        function status(card, value) {
            var badge = card.querySelector('[data-vpn-v2-server-status]');
            if (!badge) return;
            var classes = {online: 'text-bg-success', offline: 'text-bg-danger', error: 'text-bg-warning', disabled: 'text-bg-secondary', unchecked: 'text-bg-light border text-body-secondary'};
            var labelKey = value === 'error' ? 'data-error-status-label' : value === 'disabled' ? 'data-disabled-status-label' : 'data-' + value + '-label';
            badge.className = 'badge rounded-pill ' + classes[value];
            badge.textContent = container.getAttribute(labelKey) || value;
        }

        function clear(card) {
            card.querySelectorAll('[data-vpn-v2-metric]').forEach(function (target) {
                if (/-bar$/.test(target.getAttribute('data-vpn-v2-metric') || '')) {
                    target.style.width = '0%';
                    target.className = 'progress-bar';
                    target.parentElement.setAttribute('aria-valuenow', '0');
                } else {
                    target.textContent = '—';
                }
            });
        }

        function node(card, name) {
            return card.querySelector('[data-vpn-v2-metric="' + name + '"]');
        }

        function text(card, name, value) {
            card.querySelectorAll('[data-vpn-v2-metric="' + name + '"]').forEach(function (target) {
                target.textContent = value;
            });
        }

        function usage(card, key, data) {
            data = data || {};
            var percent = Number(data.percent);
            var valid = data.percent !== null && data.percent !== undefined && Number.isFinite(percent);
            var shown = valid ? Math.max(0, Math.min(100, percent)) : 0;
            text(card, key + '-value', valid ? shown.toFixed(1).replace('.0', '') + '%' : '—');
            text(card, key + '-details', data.current != null && data.total != null
                ? formatMetricBytes(data.current) + ' / ' + formatMetricBytes(data.total)
                : '—');
            var bar = node(card, key + '-bar');
            if (bar) {
                bar.style.width = shown + '%';
                bar.className = 'progress-bar' + (shown >= 90 ? ' bg-danger' : (shown >= 75 ? ' bg-warning' : ''));
                bar.parentElement.setAttribute('aria-valuenow', String(Math.round(shown)));
            }
        }

        function render(card, data) {
            var cpu = data.cpu || {};
            usage(card, 'cpu', {percent: cpu.percent, current: null, total: null});
            var cpuDetails = [];
            if (cpu.cores !== null && cpu.cores !== undefined) {
                cpuDetails.push(String(cpu.cores) + ' ' + coresLabel);
            }
            if (cpu.speed_mhz !== null && cpu.speed_mhz !== undefined) {
                cpuDetails.push(String(cpu.speed_mhz) + ' MHz');
            }
            text(card, 'cpu-details', cpuDetails.length ? cpuDetails.join(' · ') : '—');
            usage(card, 'memory', data.memory);
            usage(card, 'swap', data.swap);
            usage(card, 'disk', data.disk);

            var load = data.load || {};
            var loadValues = [load.one, load.five, load.fifteen].map(function (value) {
                return value === null || value === undefined ? '—' : Number(value).toFixed(2);
            });
            text(card, 'load', loadValues.join(' / '));
            text(card, 'uptime', formatUptime(data.uptime_seconds, uptimeLabels));

            var network = data.network || {};
            var sent = network.up !== null && network.up !== undefined ? network.up : network.sent;
            var received = network.down !== null && network.down !== undefined ? network.down : network.received;
            text(card, 'network', '↑ ' + formatMetricBytes(sent) + ' · ↓ ' + formatMetricBytes(received));
            var connections = data.connections || {};
            text(card, 'connections', (connections.tcp === null || connections.tcp === undefined ? '—' : connections.tcp)
                + ' / ' + (connections.udp === null || connections.udp === undefined ? '—' : connections.udp));
            var xray = data.xray || {};
            text(card, 'xray', (xray.state || 'unknown') + (xray.version ? ' · ' + xray.version : ''));

            var state = card.querySelector('[data-vpn-v2-metric-state]');
            if (state) {
                state.className = 'small text-success';
                state.textContent = data.checked_at || '';
            }
        }

        function load(card, query) {
            var state = card.querySelector('[data-vpn-v2-metric-state]');
            if (card.getAttribute('data-enabled') !== '1') {
                status(card, 'disabled');
                showIssue(card, '');
                if (state) {
                    state.textContent = disabledLabel;
                }
                return Promise.resolve();
            }
            if (!card.dataset.sampled) status(card, 'unchecked');
            if (state && !card.dataset.sampled && query !== 'saved') {
                state.className = 'small text-body-secondary';
                state.textContent = loadingLabel;
            }

            var controller = new AbortController();
            var timeout = window.setTimeout(function () { controller.abort(); }, 20000);

            return fetch(card.dataset.url + '?' + query + '=1', {
                method: 'GET',
                credentials: 'same-origin',
                signal: controller.signal,
                headers: {'Accept': 'application/json'}
            }).then(function (response) {
                return response.json().catch(function () {
                    var invalid = new Error(errorLabel);
                    invalid.serverStatus = response.status >= 502 && response.status <= 504 ? 'offline' : 'error';
                    throw invalid;
                }).then(function (data) {
                    if (!response.ok) {
                        var failure = new Error(data && data.error || errorLabel);
                        failure.serverStatus = response.status === 502 || response.status === 503 || response.status === 504 ? 'offline' : 'error';
                        throw failure;
                    }
                    return data;
                });
            }).then(function (data) {
                if (data && data.unavailable && query === 'saved') return;
                if (!data || typeof data !== 'object' || !data.cpu || !data.memory || data.error) {
                    var invalid = new Error(errorLabel);
                    invalid.serverStatus = 'error';
                    throw invalid;
                }
                render(card, data);
                card.dataset.sampled = '1';
                status(card, data.stale ? 'error' : 'online');
                if (data.stale && state) {
                    state.className = 'small text-warning';
                    state.textContent = [container.dataset.staleLabel, data.checked_at].filter(Boolean).join(' · ');
                }
                showIssue(card, data.stale ? errorLabel : '');
            }).catch(function (error) {
                if (query === 'saved') return;
                if (!card.dataset.sampled) clear(card);
                status(card, error.serverStatus || 'offline');
                var message = error.serverStatus ? error.message || errorLabel : errorLabel;
                showIssue(card, message);
                if (state) {
                    state.className = 'small text-danger';
                    state.textContent = message;
                }
            }).finally(function () { window.clearTimeout(timeout); });
        }

        var busy = false;
        async function loadAll(manual) {
            if (busy) return;
            busy = true;
            if (refresh) refresh.disabled = true;
            try {
                for (var index = 0; index < cards.length; index += 2) {
                    if (document.hidden && !manual) break;
                    await Promise.all(cards.slice(index, index + 2).map(async function (card) {
                        if (!manual) await load(card, 'saved');
                        if (manual || container.dataset.mode !== 'manual') {
                            await load(card, manual ? 'refresh' : 'auto');
                        }
                    }));
                }
            } finally {
                busy = false;
                if (refresh) refresh.disabled = false;
            }
        }

        if (refresh) refresh.addEventListener('click', function () { loadAll(true); });
        loadAll(false);
    }

    function setupServerRecovery(container) {
        var busy = false;
        var progress = container.querySelector('[data-vpn-recovery-progress]');
        var csrf = container.querySelector('input[type="hidden"]');
        var resumeForms = container.querySelectorAll('[data-vpn-recovery-resume]');
        var stopForm = container.querySelector('[data-vpn-recovery-stop]');
        var applyForm = container.querySelector('[data-vpn-recovery-apply]');
        var previewButton = applyForm.querySelector('[data-vpn-recovery-preview-button]');
        var applyButton = applyForm.querySelector('button[type="submit"]');
        var confirmation = applyForm.elements.namedItem('confirmation');
        var previewPanel = container.querySelector('[data-vpn-recovery-preview]');
        var selectionVersion = 0;
        var batchPoll = 0;
        var batchRead = 0;
        var stopRequested = false;
        var statusRows = indexRows('data-vpn-recovery-status');
        var errorRows = indexRows('data-vpn-recovery-error');

        function indexRows(attribute) {
            var rows = new Map();
            container.querySelectorAll('[' + attribute + ']').forEach(function (row) {
                var id = row.getAttribute(attribute);
                if (!rows.has(id)) rows.set(id, []);
                rows.get(id).push(row);
            });
            return rows;
        }

        async function json(url, options) {
            var response = await fetch(url, Object.assign({credentials: 'same-origin', headers: {'Accept': 'application/json'}}, options));
            var data = await response.json();
            if (!response.ok) throw new Error(data.error || container.dataset.failed);
            return data;
        }

        function invalidatePreview() {
            selectionVersion++;
            confirmation.value = '';
            previewPanel.hidden = true;
            applyButton.disabled = true;
        }

        previewButton.addEventListener('click', async function () {
            if (busy || !applyForm.reportValidity()) return;
            invalidatePreview();
            var submittedVersion = selectionVersion;
            busy = true;
            previewButton.disabled = true;
            progress.textContent = '';
            try {
                var data = await json(container.dataset.previewUrl, {method: 'POST', body: new FormData(applyForm)});
                if (selectionVersion !== submittedVersion) return;
                previewPanel.querySelector('[data-vpn-recovery-preview-summary]').textContent = container.dataset.previewSummary
                    .replace('%d', Number(data.subscription_count)).replace('%d', Number(data.moving));
                var rows = previewPanel.querySelector('[data-vpn-recovery-preview-rows]');
                rows.replaceChildren();
                data.rows.forEach(function (row) {
                    var item = document.createElement('li');
                    item.textContent = row.source + ' → ' + (row.destination || container.dataset.previewSkip)
                        + ' · ' + container.dataset.previewPlanCount.replace('%d', Number(row.plan_count));
                    rows.appendChild(item);
                });
                confirmation.value = data.confirmation;
                previewPanel.hidden = false;
                applyButton.disabled = false;
            } catch (error) {
                progress.textContent = error.message || container.dataset.failed;
            } finally {
                busy = false;
                previewButton.disabled = false;
            }
        });
        applyForm.querySelectorAll('select, input[type="checkbox"]').forEach(function (field) {
            field.addEventListener('change', invalidatePreview);
        });

        function showStop(ids) {
            stopForm.dataset.operationIds = JSON.stringify(ids);
            stopForm.hidden = ids.length === 0;
        }

        function operationRequest(id, action) {
            var body = new FormData();
            if (csrf) body.append(csrf.name, csrf.value);
            body.append('operation_id', id);
            if (action) body.append(action, '1');
            return json(container.dataset.processUrl, {method: 'POST', body: body});
        }

        function updateRecoveryRow(id, status, error) {
            (statusRows.get(String(id)) || []).forEach(function (row) {
                if (row.textContent !== status) row.textContent = status;
            });
            (errorRows.get(String(id)) || []).forEach(function (row) {
                if (row.textContent !== (error || '')) row.textContent = error || '';
            });
        }

        function updateBatch(data) {
            var results = data.recovery_results || {};
            (data.subscription_ids || Object.keys(results)).forEach(function (id) {
                var result = results[id] || {};
                var finished = result.status === 'completed' || result.status === 'skipped';
                var status = finished || data.status === 'failed' ? result.status_label : data.status_label;
                if (!finished && data.recovery_stalled) status = container.dataset.batchStalled;
                updateRecoveryRow(id, status || data.status_label, finished ? '' : (result.last_error || data.last_error));
            });
        }

        function updateResumeForms(failures, remaining) {
            resumeForms.forEach(function (form) {
                var nextIds = form.dataset.retry === '1' ? failures : remaining;
                form.dataset.operationIds = JSON.stringify(nextIds);
                form.hidden = nextIds.length === 0;
                form.querySelector('button').disabled = nextIds.length === 0;
            });
            showStop(remaining.concat(failures));
        }

        async function run(ids, retry) {
            var succeeded = 0;
            var failures = [];
            var remaining = [];
            var failureMessage = '';
            if (container.dataset.run) {
                stopRequested = false;
                for (var id of ids) {
                    if (stopRequested) break;
                    var state = await operationRequest(id, retry ? 'retry' : 'continue');
                    for (var slice = 1; state.status === 'pending' && !stopRequested && slice < 20; slice++) {
                        state = await operationRequest(id, 'continue');
                    }
                }
                await watchBatches();
                return;
            }
            for (var index = 0; index < ids.length; index++) {
                progress.textContent = (index + 1) + ' / ' + ids.length;
                try {
                    var data = await operationRequest(ids[index], retry ? 'retry' : '');
                    // Another worker may already own this subscription; wait for its persisted result.
                    for (var poll = 0; data.status === 'running' && poll < 150; poll++) {
                        await new Promise(function (resolve) { window.setTimeout(resolve, 2000); });
                        data = await json(container.dataset.progressBase + ids[index]);
                    }
                    updateRecoveryRow(data.subscription_id, data.status_label || data.status, data.last_error);
                    if (data.status === 'completed') succeeded++;
                    else if (data.status === 'pending' || data.status === 'running') remaining.push(ids[index]);
                    else failures.push(ids[index]);
                } catch (error) {
                    failures.push(ids[index]);
                    failureMessage = error.message || container.dataset.failed;
                }
            }
            progress.textContent = container.dataset.completed.replace('%d', succeeded).replace('%d', ids.length - succeeded);
            if (failureMessage) progress.textContent += ' ' + failureMessage;
            updateResumeForms(failures, remaining);
        }

        async function watchBatches() {
            window.clearTimeout(batchPoll);
            var runId = container.dataset.run;
            var read = ++batchRead;
            try {
                var response = await json(container.dataset.runProgressUrl + '?run=' + encodeURIComponent(runId), {cache: 'no-store'});
                if (read !== batchRead || runId !== container.dataset.run) return;
                var operations = response.operations;
                operations.forEach(updateBatch);
                var totals = operations.reduce(function (acc, row) {
                    acc.processed += Number(row.processed_count || 0);
                    acc.total += Number(row.total_count || 0);
                    if (row.recovery_started_at) acc.started = Math.min(acc.started, row.recovery_started_at);
                    return acc;
                }, {total: 0, processed: 0, started: Infinity});
                var waiting = operations.filter(function (item) { return item.status === 'pending'; });
                var running = operations.filter(function (item) { return item.status === 'running' && !item.recovery_stalled; });
                var stalled = operations.filter(function (item) { return item.recovery_stalled; });
                var failures = operations.filter(function (item) { return ['failed', 'retry'].includes(item.status); });
                var retrying = failures.filter(function (item) { return item.status === 'retry'; });
                var cancelled = operations.filter(function (item) { return item.status === 'cancelled'; });
                function operationIds(items) { return items.map(function (item) { return item.operation_id; }); }
                updateResumeForms(operationIds(failures), operationIds(waiting.concat(stalled)));
                showStop(operationIds(waiting.concat(retrying)));
                var message = container.dataset.batchProgress
                    .replace('%d', totals.processed).replace('%d', totals.total)
                    .replace('%d', waiting.length).replace('%d', running.length)
                    .replace('%d', stalled.length).replace('%d', failures.length).replace('%d', cancelled.length);
                if (waiting.length > 0 && running.length === 0) message += ' ' + container.dataset.batchWaiting;
                if (stalled.length > 0) message += ' ' + container.dataset.batchStalled;
                var elapsed = Date.now() / 1000 - totals.started;
                if (running.length > 0 && totals.processed > 0 && elapsed >= 1) {
                    var perSecond = totals.processed / elapsed;
                    message += ' ' + container.dataset.batchRate
                        .replace('%d', Math.max(1, Math.round(perSecond * 60)))
                        .replace('%d', Math.ceil((totals.total - totals.processed) / perSecond));
                }
                if (progress.textContent !== message) progress.textContent = message;
                if (waiting.length || running.length || stalled.length || retrying.length) {
                    batchPoll = window.setTimeout(watchBatches, 5000);
                }
            } catch (error) {
                if (read !== batchRead) return;
                progress.textContent = error.message || container.dataset.failed;
                batchPoll = window.setTimeout(watchBatches, 10000);
            }
        }

        async function start(form, apply) {
            if (busy) return;
            busy = true;
            var button = form.querySelector('button[type="submit"]');
            button.disabled = true;
            try {
                var ids;
                if (apply) {
                    var body = new FormData(form);
                    invalidatePreview();
                    var data = await json(form.action, {method: 'POST', body: body});
                    ids = data.operation_ids || [];
                    progress.textContent = data.message || '';
                    if (data.queued) {
                        container.dataset.run = data.run_id;
                        await watchBatches();
                        return;
                    }
                } else ids = JSON.parse(form.dataset.operationIds || '[]');
                await run(ids, !apply && form.dataset.retry === '1');
            } catch (error) {
                progress.textContent = error.message || container.dataset.failed;
            } finally {
                busy = false;
                if (apply) button.disabled = !confirmation.value;
                else button.disabled = JSON.parse(form.dataset.operationIds || '[]').length === 0;
            }
        }

        applyForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (confirmation.value) start(event.currentTarget, true);
        });
        resumeForms.forEach(function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                start(form, false);
            });
        });
        stopForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            stopRequested = true;
            var button = stopForm.querySelector('button');
            button.disabled = true;
            try {
                var ids = JSON.parse(stopForm.dataset.operationIds || '[]');
                if (container.dataset.run) {
                    var body = new FormData(stopForm);
                    body.append('run', container.dataset.run);
                    await json(container.dataset.stopUrl, {method: 'POST', body: body});
                } else {
                    for (var id of ids) await operationRequest(id, 'cancel');
                }
                if (container.dataset.run) await watchBatches();
            } catch (error) {
                progress.textContent = error.message || container.dataset.failed;
            } finally {
                button.disabled = false;
            }
        });
        if (container.dataset.run) watchBatches();
    }

    function isTrafficReading(data, section, source) {
        return data && typeof data.checked_at === 'string'
            && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(data.checked_at)
            && Number(data.subscription_id) === Number(section.dataset.subscriptionId)
            && Number(data.connection_id) === Number(source.dataset.connectionId)
            && Number(data.server_id) === Number(source.dataset.serverId)
            && data.traffic && ['upload', 'download', 'total'].every(function (field) {
                return Number.isSafeInteger(data.traffic[field]) && data.traffic[field] >= 0;
            });
    }

    function setupClientInspection(button) {
        var card = button.closest('[data-vpn-v2-client-card]');
        var section = button.closest('[data-vpn-v2-client-information]');
        var result = card.querySelector('[data-vpn-v2-client-result]');
        var fields = card.querySelector('[data-vpn-v2-client-live]');
        var label = button.querySelector('[data-vpn-v2-client-button-label]');
        var originalLabel = label.textContent;
        button.vpnV2Inspect = async function (batchRequest) {
            if (button.disabled || (section.vpnV2TrafficBusy && batchRequest !== true)) return null;
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            label.textContent = button.dataset.loading;
            result.classList.remove('text-danger');
            result.textContent = button.dataset.loading;
            fields.hidden = true;
            fields.replaceChildren();
            var controller = new AbortController();
            var timeout = window.setTimeout(function () { controller.abort(); }, 35000);
            try {
                var response = await fetch(button.dataset.vpnV2ClientInspect, {
                    credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                    headers: {'Accept': 'application/json'}
                });
                var data = await response.json();
                if (!response.ok || !isTrafficReading(data, section, button) || !Array.isArray(data.fields)) {
                    throw new Error(button.dataset.failed);
                }
                data.fields.forEach(function (field) {
                    if (typeof field.label !== 'string' || typeof field.value !== 'string') throw new Error(button.dataset.failed);
                    var term = document.createElement('dt');
                    term.className = 'col-sm-5 text-body-secondary small';
                    term.textContent = field.label;
                    var value = document.createElement('dd');
                    value.className = 'col-sm-7 mb-0 text-break small';
                    value.textContent = field.value;
                    fields.append(term, value);
                });
                fields.hidden = false;
                result.textContent = button.dataset.liveLabel + ' · ' + data.checked_at;
                if (section.vpnV2RecordTraffic) section.vpnV2RecordTraffic(button, data);
                return data;
            } catch (error) {
                fields.hidden = true;
                fields.replaceChildren();
                result.classList.add('text-danger');
                result.textContent = button.dataset.failed;
                if (section.vpnV2RecordTraffic) section.vpnV2RecordTraffic(button, null);
                return null;
            } finally {
                window.clearTimeout(timeout);
                button.disabled = false;
                button.removeAttribute('aria-busy');
                label.textContent = originalLabel;
            }
        };
        button.addEventListener('click', function () { button.vpnV2Inspect(false); });
    }

    function setupServerTraffic(button) {
        var section = button.closest('[data-vpn-v2-client-information]');
        var profile = section.matches('[data-vpn-v2-traffic]');
        var table = profile ? section : section.querySelector('[data-vpn-v2-server-traffic]');
        var units = JSON.parse(table.dataset.units);
        var result = table.querySelector('[data-vpn-v2-server-traffic-result]');
        var sources = Array.from(section.querySelectorAll('[data-vpn-v2-traffic-source]'));
        var allClients = profile ? sources : Array.from(section.querySelectorAll('[data-vpn-v2-client-inspect]'));
        var clients = allClients.filter(function (client) { return !client.disabled; });
        var snapshots = JSON.parse(table.dataset.snapshot);
        var readings = {}, failures = {};
        var addBytes = function (total, value) { return Math.min(Number.MAX_SAFE_INTEGER, total + Math.max(0, Number(value))); };

        function renderTraffic() {
            var used = 0, upload = 0, download = 0, sampleKnown = false;
            var known = false, complete = true, partial = false, failed = false;
            var checkedAt = null, liveCount = 0;
            snapshots.forEach(function (server) {
                var serverClients = allClients.filter(function (client) { return Number(client.dataset.serverId) === server.id; });
                var responses = serverClients.map(function (client) { return readings[client.dataset.connectionId]; }).filter(Boolean);
                var serverFailed = serverClients.some(function (client) { return failures[client.dataset.connectionId]; });
                if (responses.length === server.connections && !serverFailed) {
                    server.used = server.upload = server.download = 0;
                    server.checked_at = null;
                    responses.forEach(function (data) {
                        server.used = addBytes(server.used, data.traffic.total);
                        server.upload = addBytes(server.upload, data.traffic.upload);
                        server.download = addBytes(server.download, data.traffic.download);
                        if (!server.checked_at || data.checked_at < server.checked_at) server.checked_at = data.checked_at;
                    });
                    server.known = server.sample_known = server.live = true;
                    server.partial = server.failed = false;
                    server.missing = 0;
                } else if (responses.length || serverFailed) {
                    // Keep the last full server snapshot. A reachable subtotal
                    // must not replace it or be presented as the complete total.
                    server.partial = true;
                    server.failed = server.failed || serverFailed;
                }
                used = addBytes(used, server.used);
                upload = addBytes(upload, server.upload);
                download = addBytes(download, server.download);
                sampleKnown = sampleKnown || server.sample_known;
                known = known || server.known;
                complete = complete && server.known && server.missing === 0;
                partial = partial || server.partial;
                failed = failed || server.failed;
                if (server.live) liveCount++;
                if (server.checked_at && (!checkedAt || server.checked_at < checkedAt)) checkedAt = server.checked_at;
                table.querySelectorAll('[data-vpn-v2-traffic-value][data-server-id="' + server.id + '"]').forEach(function (value) {
                    var field = value.dataset.vpnV2TrafficValue;
                    value.textContent = (field === 'used' ? server.known : server.sample_known)
                        ? formatMetricBytes(server[field], units) : '—';
                });
                table.querySelectorAll('[data-vpn-v2-traffic-state][data-server-id="' + server.id + '"]').forEach(function (state) {
                    var source = server.live ? table.dataset.liveLabel : table.dataset.savedLabel;
                    state.textContent = source + (server.checked_at ? ' · ' + server.checked_at : '')
                        + (server.failed ? ' · ' + table.dataset.failedLabel : server.partial ? ' · ' + table.dataset.partialLabel : '');
                    state.classList.toggle('text-warning', server.partial);
                });
            });
            var limit = Number(section.dataset.trafficLimit);
            section.querySelector('[data-vpn-v2-usage-value="used"]').textContent = known ? formatMetricBytes(used, units) : '—';
            section.querySelector('[data-vpn-v2-usage-value="remaining"]').textContent = limit <= 0
                ? section.dataset.unlimitedLabel : complete ? formatMetricBytes(Math.max(0, limit - used), units) : '—';
            if (profile) {
                section.querySelector('[data-vpn-v2-usage-value="upload"]').textContent = sampleKnown ? formatMetricBytes(upload, units) : '—';
                section.querySelector('[data-vpn-v2-usage-value="download"]').textContent = sampleKnown ? formatMetricBytes(download, units) : '—';
            }
            var progress = section.querySelector('[data-vpn-v2-usage-progress]');
            var percent = limit > 0 && complete ? Math.min(100, Math.round(used / limit * 1000) / 10) : null;
            var percentLabel = section.querySelector('[data-vpn-v2-usage-percent]');
            if (percentLabel) {
                percentLabel.hidden = percent === null;
                percentLabel.textContent = percent === null ? ''
                    : percentLabel.dataset.vpnV2UsagePercent.replace('%d', String(Math.round(percent))).replace('%%', '%');
            }
            progress.hidden = percent === null;
            progress.classList.toggle('d-none', percent === null);
            progress.setAttribute('aria-valuenow', percent === null ? '0' : String(percent));
            var bar = progress.querySelector('.progress-bar');
            bar.style.width = (percent || 0) + '%';
            bar.classList.toggle('bg-danger', percent >= 100);
            bar.classList.toggle('bg-warning', percent >= 80 && percent < 100);
            bar.classList.toggle('bg-primary', percent < 80);
            var source = liveCount === snapshots.length ? table.dataset.liveLabel
                : liveCount > 0 ? table.dataset.mixedLabel : table.dataset.savedLabel;
            section.querySelector('[data-vpn-v2-usage-checked]').textContent = checkedAt
                ? source + ' · ' + checkedAt : section.dataset.notCheckedLabel;
            var warning = section.querySelector('[data-vpn-v2-usage-warning]');
            warning.hidden = !partial;
            warning.textContent = failed ? section.dataset.failedTrafficLabel : section.dataset.partialTrafficLabel;
            result.classList.toggle('text-warning', partial);
            result.textContent = profile ? '' : partial ? table.dataset.partialLabel : source;
        }

        section.vpnV2RecordTraffic = function (client, data) {
            var id = client.dataset.connectionId;
            if (data) { readings[id] = data; delete failures[id]; }
            else { delete readings[id]; failures[id] = true; }
            if (!section.vpnV2TrafficBusy) renderTraffic();
        };

        async function readTraffic(source) {
            var controller = new AbortController();
            var timeout = window.setTimeout(function () { controller.abort(); }, 20000);
            try {
                var response = await fetch(source.dataset.vpnV2TrafficSource, {
                    credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                    headers: {'Accept': 'application/json'}
                });
                var data = await response.json();
                section.vpnV2RecordTraffic(source, response.ok && isTrafficReading(data, section, source) ? data : null);
            } catch (error) {
                section.vpnV2RecordTraffic(source, null);
            } finally {
                window.clearTimeout(timeout);
            }
        }

        if (!clients.length) { button.disabled = true; return; }
        var originalChildren = Array.from(button.childNodes);
        async function refreshTraffic(trafficOnly) {
            if (button.disabled) return;
            // An individual inspection may still be running. Do not launch a
            // duplicate batch or mistake its disabled button for missing data.
            if (clients.some(function (client) { return client.disabled; })) return;
            button.disabled = true;
            section.vpnV2TrafficBusy = true;
            button.setAttribute('aria-busy', 'true');
            var spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm';
            spinner.setAttribute('aria-hidden', 'true');
            var label = document.createElement('span');
            label.textContent = button.dataset.loading;
            button.replaceChildren(spinner, label);
            result.textContent = button.dataset.loading;
            result.classList.remove('text-danger', 'text-warning');
            readings = {}; failures = {};
            snapshots.forEach(function (server) { server.live = false; });
            try {
                var batch = trafficOnly ? sources : clients;
                // At most two read-only panel requests per page at once.
                for (var index = 0; index < batch.length; index += 2) {
                    await Promise.all(batch.slice(index, index + 2).map(function (client) {
                        return trafficOnly ? readTraffic(client) : client.vpnV2Inspect(true);
                    }));
                }
                renderTraffic();
            } catch (error) {
                result.classList.add('text-danger');
                result.textContent = table.dataset.failedLabel;
            } finally {
                section.vpnV2TrafficBusy = false;
                button.replaceChildren.apply(button, originalChildren);
                button.disabled = false;
                button.removeAttribute('aria-busy');
            }
        }
        button.addEventListener('click', function () { refreshTraffic(profile); });
        if (sources.length && button.dataset.mode !== 'manual' && !document.hidden) {
            refreshTraffic(profile || button.dataset.mode !== 'on_demand');
        }
    }

    function setupOnline(panel) {
        var overview = panel.querySelector('[data-vpn-online-overview]');
        var results = panel.querySelector('[data-vpn-online-results]');
        var search = panel.querySelector('[data-vpn-online-search]');
        var scope = panel.querySelector('[data-vpn-online-scope]');
        var sortSelect = panel.querySelector('[data-vpn-online-sort-select]');
        var direction = panel.querySelector('[data-vpn-online-direction]');
        var refreshButton = panel.querySelector('[data-vpn-online-refresh]');
        var count = panel.querySelector('[data-vpn-online-count]');
        var errorMessage = panel.querySelector('[data-vpn-online-error]');
        var sortKey = 'last_seen';
        var ascending = false;
        var busy = false;
        var stopped = false;
        var request;

        function normalize(value) {
            return String(value || '').normalize('NFKC').toLocaleLowerCase()
                .replace(/[‐‑‒–—−-]/g, '').replace(/\s+/g, ' ').trim();
        }

        function filterAndSort() {
            var words = normalize(search.value).split(' ').filter(Boolean);
            var groups = new Map();
            var matched = new Set();
            results.querySelectorAll('[data-vpn-online-row]').forEach(function (row) {
                var text = normalize(row.dataset.search);
                var visible = (scope.value === 'all' || row.dataset.presence === 'online')
                    && words.every(function (word) { return text.includes(word); });
                row.hidden = !visible;
                row.classList.toggle('d-none', !visible);
                if (visible) matched.add(row.dataset.vpnOnlineRow);
                if (!groups.has(row.parentElement)) groups.set(row.parentElement, []);
                groups.get(row.parentElement).push(row);
            });
            groups.forEach(function (rows, parent) {
                rows.sort(function (left, right) {
                    var a = left.getAttribute('data-sort-' + sortKey) || '';
                    var b = right.getAttribute('data-sort-' + sortKey) || '';
                    if (a === '' && b !== '') return 1;
                    if (a !== '' && b === '') return -1;
                    var order = sortKey === 'subscription' ? Number(a) - Number(b)
                        : a.localeCompare(b, undefined, {numeric: true, sensitivity: 'base'});
                    return (ascending ? order : -order) || Number(left.dataset.vpnOnlineRow) - Number(right.dataset.vpnOnlineRow);
                });
                rows.forEach(function (row) { parent.appendChild(row); });
            });
            results.querySelectorAll('[data-vpn-online-sort]').forEach(function (button) {
                var selected = button.dataset.vpnOnlineSort === sortKey;
                var heading = button.closest('th');
                if (selected) heading.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
                else heading.removeAttribute('aria-sort');
                var icon = button.querySelector('[data-vpn-online-sort-icon]');
                icon.className = ascending ? 'ci-chevron-up' : 'ci-chevron-down';
                icon.hidden = !selected;
            });
            var table = results.querySelector('[data-vpn-online-table]');
            var empty = results.querySelector('[data-vpn-online-empty]');
            if (table) { table.hidden = matched.size === 0; table.classList.toggle('d-none', matched.size === 0); }
            if (empty) { empty.hidden = matched.size !== 0; empty.classList.toggle('d-none', matched.size !== 0); }
            if (table) {
                var label = panel.dataset.countLabel.replace('%d', String(matched.size));
                if (count.textContent !== label) count.textContent = label;
                count.hidden = false;
            }
            var directionLabel = ascending ? direction.dataset.ascending : direction.dataset.descending;
            direction.setAttribute('aria-label', directionLabel);
            direction.title = directionLabel;
            direction.querySelector('i').className = ascending ? 'ci-arrow-up' : 'ci-arrow-down';
            sortSelect.value = sortKey;
        }

        async function refresh(manual) {
            if (busy || stopped || document.hidden) return;
            busy = true;
            refreshButton.disabled = true;
            results.setAttribute('aria-busy', 'true');
            var loading = results.querySelector('[data-vpn-online-loading]');
            if (loading) loading.hidden = false;
            request = new AbortController();
            var timeout = window.setTimeout(function () { request.abort(); }, 30000);
            try {
                var query = manual ? '?refresh=1' : (panel.dataset.mode === 'manual' ? '?saved=1' : '');
                var response = await fetch(panel.dataset.url + query, {credentials: 'same-origin', cache: 'no-store',
                    headers: {'Accept': 'application/json'}, signal: request.signal});
                if (response.redirected || response.status === 401 || response.status === 403) {
                    stopped = true;
                    window.clearInterval(interval);
                }
                if (!response.ok || response.redirected) throw new Error('online_failed');
                var data = await response.json();
                if (typeof data.html !== 'string') throw new Error('online_failed');
                var page = new DOMParser().parseFromString(data.html, 'text/html');
                var summary = page.querySelector('[data-vpn-online-summary]');
                if (!summary || !page.querySelector('[data-vpn-online-table]')) throw new Error('online_failed');
                var currentServers = overview.querySelector('[data-vpn-online-servers]');
                var nextServers = summary.querySelector('[data-vpn-online-servers]');
                var restoreServerFocus = currentServers && currentServers.contains(document.activeElement);
                var focusedSort = results.contains(document.activeElement) ? document.activeElement.dataset.vpnOnlineSort : null;
                if (currentServers && nextServers) nextServers.open = currentServers.open;
                overview.replaceChildren(summary);
                results.replaceChildren.apply(results, Array.from(page.body.childNodes));
                errorMessage.hidden = true;
                filterAndSort();
                if (restoreServerFocus && nextServers) nextServers.querySelector('summary').focus({preventScroll: true});
                if (focusedSort) {
                    results.querySelector('[data-vpn-online-sort="' + focusedSort + '"]')?.focus({preventScroll: true});
                }
            } catch (error) {
                if (!request.signal.aborted || (!stopped && !document.hidden)) {
                    errorMessage.textContent = panel.dataset.failed;
                    errorMessage.hidden = false;
                }
            } finally {
                window.clearTimeout(timeout);
                if (loading) loading.hidden = true;
                refreshButton.disabled = false;
                results.setAttribute('aria-busy', 'false');
                busy = false;
            }
        }

        search.addEventListener('input', filterAndSort);
        scope.addEventListener('change', filterAndSort);
        sortSelect.addEventListener('change', function () {
            sortKey = sortSelect.value;
            ascending = sortKey !== 'last_seen';
            filterAndSort();
        });
        direction.addEventListener('click', function () { ascending = !ascending; filterAndSort(); });
        results.addEventListener('click', function (event) {
            var button = event.target.closest('[data-vpn-online-sort]');
            if (!button) return;
            var key = button.dataset.vpnOnlineSort;
            ascending = key === sortKey ? !ascending : key !== 'last_seen';
            sortKey = key;
            filterAndSort();
        });
        function autoRefresh() { refresh(false); }
        function start() {
            if (panel.dataset.mode !== 'manual' && !document.hidden && interval === null) {
                interval = window.setInterval(autoRefresh, Math.max(10, Number(panel.dataset.ttl) || 10) * 1000);
            }
            autoRefresh();
        }
        refreshButton.addEventListener('click', function () { refresh(true); });
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) {
                window.clearInterval(interval);
                interval = null;
                if (busy && request) request.abort();
            } else {
                start();
            }
        });
        window.addEventListener('pagehide', function () {
            stopped = true;
            window.clearInterval(interval);
            interval = null;
            if (request) request.abort();
        });
        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) return;
            stopped = false;
            start();
        });
        var interval = null;
        filterAndSort();
        start();
    }

    function setupSettingsPanels(form) {
        function openPanel(target) {
            var panel = target && target.closest('.fb-vpn-settings-panel');
            if (panel && form.contains(panel)) panel.open = true;
        }

        function openHash() {
            if (!location.hash) return;
            var target = document.getElementById(location.hash.slice(1));
            openPanel(target);
        }

        form.addEventListener('invalid', function (event) { openPanel(event.target); }, true);
        window.addEventListener('hashchange', openHash);
        openHash();
    }

    function setupDashboardPresence(card) {
        var value = card.querySelector('[data-vpn-online-value]');
        var hint = card.querySelector('[data-vpn-online-hint]');
        function read(saved) {
            return fetch(card.dataset.url + (saved ? '&saved=1' : ''), {credentials: 'same-origin', headers: {Accept: 'application/json'}})
            .then(function (response) {
                if (!response.ok) throw new Error('Presence unavailable');
                return response.json();
            })
            .then(function (data) {
                var state = data.summary;
                if (!state || !Number.isInteger(state.users) || (state.total_servers > 0 && (state.sampled ?? state.checked) === 0)) {
                    throw new Error('Presence unavailable');
                }
                value.textContent = state.users;
                value.classList.remove('is-unavailable');
                hint.textContent = state.unavailable > 0 ? card.dataset.partial.replace('%d', state.unavailable) : (data.updated_at || '');
            })
            .catch(function () {
                if (!saved) hint.textContent = card.dataset.unavailable;
            });
        }
        if (card.dataset.mode) {
            read(true).then(function () {
                if (card.dataset.mode !== 'manual' && !document.hidden) read(false);
            });
        } else {
            read(false);
        }
    }

    function setupInboundObservation(section) {
        var button = section.querySelector('[data-vpn-observation-refresh]');
        var status = section.querySelector('[data-vpn-observation-status]');
        var list = section.querySelector('[data-vpn-observation-list]');
        async function load(manual) {
            if (button.disabled) return;
            button.disabled = true;
            try {
                var response = await fetch(section.dataset.url + (manual ? '?refresh=1' : ''), {credentials: 'same-origin'});
                if (!response.ok) throw new Error('inbound_observation_failed');
                var state = await response.json();
                if (Array.isArray(state.rows)) {
                    list.replaceChildren.apply(list, state.rows.map(function (row) {
                        var item = document.createElement('li');
                        item.textContent = '#' + row.id + ' · ' + row.protocol.toUpperCase() + ' · ' + row.port
                            + ' · ' + (row.enabled ? section.dataset.enabled : section.dataset.disabled);
                        return item;
                    }));
                    list.hidden = state.rows.length === 0;
                    status.textContent = [state.checked_at, state.stale ? section.dataset.stale : '',
                        state.rows.length ? '' : section.dataset.empty].filter(Boolean).join(' · ');
                } else if (manual || state.stale) {
                    status.textContent = section.dataset.error;
                }
            } catch (error) {
                status.textContent = section.dataset.error;
            } finally {
                button.disabled = false;
            }
        }
        button.addEventListener('click', function () { load(true); });
        return load;
    }

    function setupRoutingForm(form) {
        var list = form.querySelector('[data-vpn-route-rules]');
        var template = form.querySelector('[data-vpn-route-template]');
        var add = form.querySelector('[data-vpn-route-add]');
        var next = list.children.length;

        function updateButtons() {
            add.disabled = list.children.length >= 50;
            Array.from(list.children).forEach(function (row, index) {
                row.querySelector('[data-vpn-route-action="up"]').disabled = index === 0;
                row.querySelector('[data-vpn-route-action="down"]').disabled = index === list.children.length - 1;
            });
        }
        add.addEventListener('click', function () {
            if (add.disabled) return;
            var row = template.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[name]').forEach(function (field) {
                field.name = field.name.replace('[NEW]', '[' + next + ']');
            });
            next++;
            list.append(row);
            updateButtons();
            row.querySelector('[name$="[domains]"]').focus();
        });
        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-vpn-route-action]');
            var row = button && button.closest('[data-vpn-route-row]');
            if (!row) return;
            if (button.dataset.vpnRouteAction === 'remove') {
                var nearby = row.nextElementSibling || row.previousElementSibling;
                row.remove();
                (nearby ? nearby.querySelector('[data-vpn-route-action="remove"]') : add).focus();
            } else if (button.dataset.vpnRouteAction === 'up' && row.previousElementSibling) {
                row.previousElementSibling.before(row);
            } else if (button.dataset.vpnRouteAction === 'down' && row.nextElementSibling) {
                row.nextElementSibling.after(row);
            }
            updateButtons();
            if (button.disabled && row.isConnected) row.querySelector('[data-vpn-route-action="remove"]').focus();
        });
        updateButtons();
    }

    function setupGroupPanels(editor) {
        var navigation = editor.querySelector('[data-vpn-group-navigation]');
        var tabs = Array.from(navigation.querySelectorAll('[data-vpn-group-tab]'));
        var select = navigation.querySelector('[data-vpn-group-select]');
        var panels = Array.from(editor.querySelectorAll('[data-vpn-group-panel]'));
        var save = editor.querySelector('[data-vpn-group-save]');
        var form = editor.querySelector('[data-vpn-balancer-form]');
        var panelField = form.elements.ui_panel;
        var activePanel;

        function show(key) {
            if (!panels.some(function (panel) { return panel.dataset.vpnGroupPanel === key; })) return;
            activePanel = key;
            panels.forEach(function (panel) {
                panel.hidden = panel.dataset.vpnGroupPanel !== key;
                panel.setAttribute('role', 'tabpanel');
                panel.setAttribute('aria-labelledby', 'vpn-group-tab-' + panel.dataset.vpnGroupPanel);
            });
            tabs.forEach(function (tab) {
                var current = tab.dataset.vpnGroupTab === key;
                tab.classList.toggle('active', current);
                tab.setAttribute('aria-selected', current ? 'true' : 'false');
                tab.tabIndex = current ? 0 : -1;
            });
            if (save) save.hidden = key === 'external';
            select.value = key;
            panelField.value = key;
        }

        function openLinkedPanel() {
            if (!location.hash) return false;
            var target = document.getElementById(location.hash.slice(1));
            var panel = target && target.closest('[data-vpn-group-panel]');
            if (!panel || !editor.contains(panel)) return false;
            show(panel.dataset.vpnGroupPanel);
            if (target !== panel) requestAnimationFrame(function () { target.scrollIntoView({block: 'nearest'}); });
            return true;
        }

        function activate(key) {
            show(key);
            var active = panels.find(function (panel) { return panel.dataset.vpnGroupPanel === key; });
            history.replaceState(null, '', '#' + active.id);
        }

        tabs.forEach(function (tab, index) {
            tab.addEventListener('click', function () { activate(tab.dataset.vpnGroupTab); });
            tab.addEventListener('keydown', function (event) {
                var next = {ArrowLeft: (index + tabs.length - 1) % tabs.length,
                    ArrowRight: (index + 1) % tabs.length, Home: 0, End: tabs.length - 1}[event.key];
                if (next === undefined) return;
                event.preventDefault();
                activate(tabs[next].dataset.vpnGroupTab);
                tabs[next].focus();
            });
        });
        select.addEventListener('change', function () { activate(select.value); });
        form.addEventListener('invalid', function (event) {
            var panel = event.target.closest('[data-vpn-group-panel]');
            if (panel && panel.dataset.vpnGroupPanel !== activePanel) {
                // Keep the first invalid control visible while the browser focuses it.
                var first = Array.from(form.elements).find(function (field) {
                    return field.willValidate && !field.validity.valid;
                });
                if (first === event.target) show(panel.dataset.vpnGroupPanel);
            }
        }, true);
        window.addEventListener('hashchange', openLinkedPanel);
        navigation.hidden = false;
        if (!openLinkedPanel()) show(editor.dataset.initialPanel);
    }

    function setupBalancerForm(form) {
        var editor = form.querySelector('[data-vpn-balancer-members]');
        var raw = editor.querySelector('[data-vpn-member-raw]');
        var field = raw.querySelector('textarea');
        var choice = editor.querySelector('[data-vpn-member-choice]');
        var add = editor.querySelector('[data-vpn-member-add]');
        var list = editor.querySelector('[data-vpn-member-list]');
        var empty = editor.querySelector('[data-vpn-member-empty]');
        var count = editor.querySelector('[data-vpn-member-count]');
        var template = editor.querySelector('[data-vpn-member-template]');
        var strategy = form.querySelector('[data-vpn-balancer-strategy]');
        var advanced = form.querySelector('[data-vpn-balancer-advanced]');
        var fallbackMode = form.querySelector('[data-vpn-fallback-mode]');
        var fallbackWrap = form.querySelector('[data-vpn-fallback-wrap]');
        var fallbackRaw = form.querySelector('[data-vpn-fallback-raw]');
        var fallback = form.querySelector('[data-vpn-fallback-choice]');
        var fallbackPlaceholder = fallback.options[0].cloneNode(true);
        var fallbackKey = fallback.dataset.current;

        function serialize() {
            field.value = Array.from(list.children, function (row) {
                var cost = row.querySelector('[data-vpn-member-cost]').value;
                return row.dataset.vpnMemberKey + (cost === '' ? '' : ':' + Number(cost));
            }).join('\n');
        }

        function updateAdd() {
            add.disabled = !choice.value || list.children.length >= 100;
        }

        function updateMemberRoles() {
            Array.from(list.children).forEach(function (row, index) {
                var badge = row.querySelector('[data-vpn-member-role]');
                if (!badge) return;
                var primary = strategy.value === 'primaryReserve' && index === 0;
                var checkbox = row.querySelector('[data-vpn-reserve-check]');
                var series = fallbackMode.value === 'series';
                if (checkbox) {
                    var input = checkbox.querySelector('input');
                    checkbox.hidden = !series;
                    input.disabled = !series || primary;
                    if (primary) input.checked = false;
                }
                var reserve = (fallbackMode.value === 'specified' && fallback.value === row.dataset.vpnMemberKey)
                    || (series && checkbox && checkbox.querySelector('input').checked);
                badge.hidden = !reserve && !primary;
                badge.textContent = reserve ? badge.dataset.reserve : primary ? badge.dataset.primary : '';
            });
        }

        function updateFallback() {
            fallbackWrap.hidden = fallbackMode.value !== 'specified';
            fallback.disabled = fallbackWrap.hidden;
            fallback.required = !fallbackWrap.hidden;
            var help = form.querySelector('[data-vpn-series-help]');
            if (help) help.hidden = fallbackMode.value !== 'series';
            updateMemberRoles();
        }

        function updateStrategy() {
            var showCosts = strategy.value === 'leastLoad';
            var priority = strategy.value === 'primaryReserve';
            fallbackMode.querySelector('[value="first"]').disabled = priority;
            if (priority && fallbackMode.value === 'first') {
                fallbackMode.value = 'block';
            }
            if (fallback.options.length > 1) {
                fallback.options[1].disabled = priority;
                if (priority && fallback.selectedIndex === 1) {
                    fallback.value = '';
                    fallbackKey = '';
                }
            }
            updateFallback();
            advanced.hidden = !showCosts;
            advanced.querySelectorAll('input').forEach(function (input) { input.disabled = !showCosts; });
            list.querySelectorAll('[data-vpn-member-weight]').forEach(function (label) {
                label.hidden = !showCosts;
                label.querySelector('input').disabled = !showCosts;
            });
        }

        function refreshRows() {
            var rows = Array.from(list.children);
            var keys = new Set();
            list.hidden = rows.length === 0;
            empty.hidden = rows.length > 0;
            count.textContent = rows.length;
            fallback.replaceChildren(fallbackPlaceholder.cloneNode(true));
            rows.forEach(function (row, index) {
                var key = row.dataset.vpnMemberKey;
                var name = row.querySelector('[data-vpn-member-name]').textContent;
                keys.add(key);
                fallback.add(new Option(name + ' · ' + row.querySelector('[data-vpn-member-kind]').textContent, key));
                row.querySelector('[data-vpn-member-position]').textContent = index + 1;
                row.querySelector('[data-vpn-member-move="-1"]').disabled = index === 0;
                row.querySelector('[data-vpn-member-move="1"]').disabled = index === rows.length - 1;
                row.querySelectorAll('[data-vpn-member-actions] button').forEach(function (button) {
                    button.setAttribute('aria-label', button.title + ' · ' + name);
                });
            });
            fallbackKey = keys.has(fallbackKey) ? fallbackKey : '';
            fallback.value = fallbackKey;
            Array.from(choice.options).forEach(function (option) { option.disabled = keys.has(option.value); });
            if (keys.has(choice.value)) choice.value = '';
            updateAdd();
            updateStrategy();
            serialize();
        }

        add.addEventListener('click', function () {
            var option = choice.selectedOptions[0];
            if (add.disabled || !option || option.disabled || !option.value) return;
            var row = template.content.firstElementChild.cloneNode(true);
            row.dataset.vpnMemberKey = option.value;
            var reserve = row.querySelector('[data-vpn-reserve-check] input');
            if (reserve) reserve.value = option.value;
            row.querySelector('[data-vpn-member-name]').textContent = option.dataset.name;
            row.querySelector('[data-vpn-member-kind]').textContent = option.dataset.kind || option.parentElement.label;
            list.append(row);
            refreshRows();
            choice.focus();
        });
        list.addEventListener('click', function (event) {
            var button = event.target.closest('button');
            var row = button && button.closest('[data-vpn-member-key]');
            if (!row) return;
            if (button.hasAttribute('data-vpn-member-remove')) {
                var adjacent = row.nextElementSibling || row.previousElementSibling;
                row.remove();
                refreshRows();
                (adjacent ? adjacent.querySelector('[data-vpn-member-remove]') : choice).focus();
                return;
            }
            if (button.dataset.vpnMemberMove === '-1' && row.previousElementSibling) {
                row.previousElementSibling.before(row);
            } else if (button.dataset.vpnMemberMove === '1' && row.nextElementSibling) {
                row.nextElementSibling.after(row);
            }
            refreshRows();
            (button.disabled ? row.querySelector('[data-vpn-member-move]:not(:disabled)') || choice : button).focus();
        });
        list.addEventListener('input', serialize);
        choice.addEventListener('change', updateAdd);
        strategy.addEventListener('change', updateStrategy);
        fallbackMode.addEventListener('change', updateFallback);
        list.addEventListener('change', function (event) {
            if (event.target.closest('[data-vpn-reserve-check]')) updateMemberRoles();
        });
        fallback.addEventListener('change', function () { fallbackKey = fallback.value; updateMemberRoles(); });
        form.addEventListener('submit', serialize);
        raw.hidden = true;
        fallbackRaw.hidden = true;
        fallbackRaw.disabled = true;
        fallback.name = fallbackRaw.name;
        fallback.hidden = false;
        editor.querySelector('[data-vpn-member-tools]').hidden = false;
        count.hidden = false;
        refreshRows();
        updateFallback();
    }

    ready(function () {
        document.querySelectorAll('[data-vpn-balancer-position]').forEach(function (control) {
            var input = control.querySelector('input');
            var buttons = control.querySelector('[data-vpn-position-buttons]');
            buttons.querySelectorAll('button').forEach(function (button) {
                button.addEventListener('click', function () {
                    input.stepUp(Number(button.dataset.vpnPositionStep));
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                });
            });
            control.classList.add('is-enhanced');
            buttons.hidden = false;
        });
        document.querySelectorAll('[data-vpn-v2-settings-form]').forEach(setupSettingsPanels);
        document.querySelectorAll('[data-vpn-dashboard-online]').forEach(setupDashboardPresence);
        document.querySelectorAll('[data-vpn-balancer-form]').forEach(setupBalancerForm);
        document.querySelectorAll('[data-vpn-group-editor]').forEach(setupGroupPanels);
        document.querySelectorAll('[data-vpn-route-editor]').forEach(setupRoutingForm);
        document.querySelectorAll('[data-vpn-v2-plan-nodes]').forEach(setupPlanNodes);
        document.querySelectorAll('[data-vpn-v2-connection-order]').forEach(setupConnectionOrder);
        setupProfileCopy();
        setupAsyncOperations();
        document.querySelectorAll('[data-vpn-v2-live-search]').forEach(setupLiveSubscriptionSearch);
        document.querySelectorAll('[data-vpn-recovery]').forEach(setupServerRecovery);
        document.querySelectorAll('[data-vpn-v2-server-metrics]').forEach(setupServerMetrics);
        var inboundLoads = Array.from(document.querySelectorAll('[data-vpn-inbound-observation]'), setupInboundObservation);
        if (!document.hidden) inboundLoads.reduce(function (pending, load) {
            return pending.then(function () { if (!document.hidden) return load(false); });
        }, Promise.resolve());
        document.querySelectorAll('[data-vpn-v2-client-inspect]').forEach(setupClientInspection);
        document.querySelectorAll('[data-vpn-v2-client-traffic-refresh]').forEach(setupServerTraffic);
        document.querySelectorAll('[data-vpn-online]').forEach(setupOnline);
    });
}());
