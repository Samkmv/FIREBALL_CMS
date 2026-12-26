(function () {
    const root = document.querySelector('[data-admin-analytics]');
    if (!root) {
        return;
    }

    let payload = {};
    try {
        payload = JSON.parse(root.getAttribute('data-admin-analytics-payload') || '{}');
    } catch (error) {
        payload = {};
    }

    let i18n = {};
    try {
        i18n = JSON.parse(root.getAttribute('data-admin-analytics-i18n') || '{}');
    } catch (error) {
        i18n = {};
    }

    const charts = {};
    const rangeStorageKey = 'fireball.admin.analytics.range';
    const availableRanges = Object.keys(payload.traffic || {});
    let activeRange = readStoredRange();

    function readStoredRange() {
        try {
            const storedRange = window.localStorage.getItem(rangeStorageKey) || '7';
            return availableRanges.includes(storedRange) ? storedRange : '7';
        } catch (error) {
            return '7';
        }
    }

    function storeRange(range) {
        try {
            window.localStorage.setItem(rangeStorageKey, range);
        } catch (error) {
            // Analytics preferences remain optional when storage is unavailable.
        }
    }

    function cssVar(name, fallback) {
        const value = getComputedStyle(root).getPropertyValue(name).trim();
        return value || fallback;
    }

    function palette() {
        return {
            line: cssVar('--chart-line', '#2563eb'),
            grid: cssVar('--chart-grid', 'rgba(108, 114, 127, .22)'),
            text: cssVar('--chart-text', '#4e5562'),
            tooltipBg: cssVar('--chart-tooltip-bg', '#ffffff'),
            tooltipText: cssVar('--chart-tooltip-text', '#181d25'),
            series: [
                cssVar('--chart-primary', '#2563eb'),
                cssVar('--chart-secondary', '#0f766e'),
                cssVar('--chart-accent-1', '#f59e0b'),
                cssVar('--chart-accent-2', '#dc3545'),
                cssVar('--chart-accent-3', '#6f42c1'),
                cssVar('--chart-accent-4', '#20c997'),
                cssVar('--chart-accent-5', '#0ea5e9'),
                cssVar('--chart-accent-6', '#84cc16'),
                cssVar('--chart-accent-7', '#e11d48'),
                cssVar('--chart-accent-8', '#64748b')
            ]
        };
    }

    function seriesRows(rows) {
        rows = Array.isArray(rows) ? rows : [];
        return {
            labels: rows.map((row) => String(row.label || i18n.unknown || 'Not determined')),
            values: rows.map((row) => Number(row.total || 0))
        };
    }

    function renderTraffic(range) {
        const requestedRange = String(range || '7');
        activeRange = availableRanges.includes(requestedRange) ? requestedRange : '7';
        const target = root.querySelector('[data-analytics-chart="traffic"]');
        const data = payload.traffic && payload.traffic[activeRange] ? payload.traffic[activeRange] : { labels: [], values: [] };
        syncRangeUi(data);
        renderChart('traffic', target, {
            type: 'line',
            labels: data.labels || [],
            values: data.values || [],
            label: i18n.visits || 'Visits'
        });
    }

    function syncRangeUi(data) {
        const activeButton = root.querySelector(`[data-analytics-range="${activeRange}"]`);
        root.querySelectorAll('[data-analytics-range]').forEach((button) => {
            const isActive = button === activeButton;
            button.classList.toggle('active', isActive);
            button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });

        const label = activeButton ? activeButton.textContent.trim() : activeRange;
        const labelTarget = root.querySelector('[data-analytics-range-label]');
        const toggle = root.querySelector('[data-analytics-range-toggle]');
        const totalTarget = root.querySelector('[data-analytics-range-total]');
        const total = (Array.isArray(data.values) ? data.values : [])
            .reduce((sum, value) => sum + Number(value || 0), 0);

        if (labelTarget) {
            labelTarget.textContent = label;
        }
        if (toggle) {
            toggle.setAttribute('aria-label', `${i18n.visits || 'Visits'}: ${label}`);
        }
        if (totalTarget) {
            totalTarget.textContent = new Intl.NumberFormat(document.documentElement.lang || undefined).format(total);
        }

        root.dataset.analyticsActiveRange = activeRange;
    }

    function renderSources() {
        const target = root.querySelector('[data-analytics-chart="sources"]');
        const data = seriesRows(payload.sources || []);
        renderChart('sources', target, {
            type: 'donut',
            labels: data.labels,
            values: data.values,
            label: i18n.sources || 'Sources'
        });
    }

    function renderDevices() {
        const target = root.querySelector('[data-analytics-chart="devices"]');
        const data = seriesRows(payload.devices || []);
        renderChart('devices', target, {
            type: 'donut',
            labels: data.labels,
            values: data.values,
            label: i18n.devices || 'Devices'
        });
    }

    function renderCountries() {
        const target = root.querySelector('[data-analytics-chart="countries"]');
        const data = seriesRows(payload.countries || []);
        renderChart('countries', target, {
            type: 'pie',
            labels: data.labels,
            values: data.values,
            label: i18n.countries || 'Countries'
        });
    }

    const utmSelect = root.querySelector('[data-utm-range]');
    const numberFormat = new Intl.NumberFormat(document.documentElement.lang || undefined);

    function renderUtm() {
        const range = utmSelect?.value || root.dataset.utmInitialRange || '7';
        const data = payload.utm?.[range];
        const target = root.querySelector('[data-analytics-chart="utm"]');
        if (!data || !target) return;

        renderChart('utm', target, {
            type: 'line',
            labels: data.labels,
            series: [
                { label: i18n.utmEntries, values: data.entries },
                { label: i18n.utmFollowups, values: data.followups }
            ]
        });

        const details = root.querySelector('[data-utm-details]');
        if (details) {
            const url = new URL(details.href);
            url.searchParams.set('period', range);
            details.href = url.href;
        }
        if (!data.summary) return;

        root.querySelectorAll('[data-utm-metric]').forEach((metric) => {
            metric.textContent = numberFormat.format(data.summary[metric.dataset.utmMetric] || 0);
        });
        const list = root.querySelector('[data-utm-sources]');
        if (!list || !details) return;

        const sources = data.sources || [];
        const empty = root.querySelector('[data-utm-sources-empty]');
        if (empty) empty.hidden = sources.length > 0;
        list.replaceChildren(...sources.map((source) => {
            const item = document.createElement('li');
            const label = document.createElement('a');
            const url = new URL(details.href);
            url.searchParams.set(source.label ? 'utm_source' : 'missing[]', source.label || 'utm_source');
            label.href = url.href;
            label.textContent = source.label || i18n.utmMissing;
            const figure = document.createElement('span');
            const share = data.summary.entries > 0 ? source.entries / data.summary.entries : 0;
            const percentage = new Intl.NumberFormat(document.documentElement.lang || undefined, {
                style: 'percent', maximumFractionDigits: 1
            }).format(share);
            figure.textContent = `${numberFormat.format(source.entries)} · ${percentage}`;
            item.append(label, figure);
            return item;
        }));
    }

    function renderChart(key, target, config) {
        if (!target) {
            return;
        }

        if (charts[key] && typeof charts[key].destroy === 'function') {
            charts[key].destroy();
            delete charts[key];
        }

        target.innerHTML = '';
        target.classList.toggle('admin-analytics-chart--circular', config.type !== 'line');

        if (config.type !== 'line' && !hasChartData(config.values)) {
            renderChartMessage(target, i18n.empty || i18n.unavailable || 'No data.');
            return;
        }

        if (window.Chart) {
            charts[key] = renderChartJs(target, config);
            return;
        }

        if (window.ApexCharts) {
            charts[key] = renderApex(target, config);
            return;
        }

        renderChartMessage(target, i18n.unavailable || 'Chart is unavailable.');
    }

    function hasChartData(values) {
        return Array.isArray(values) && values.some((value) => Number(value || 0) > 0);
    }

    function renderChartMessage(target, text) {
        const message = document.createElement('div');
        message.className = 'text-body-secondary py-5 text-center';
        message.textContent = text;
        target.appendChild(message);
    }

    function chartPlot(target, isLine) {
        if (isLine) return target;
        const plot = document.createElement('div');
        plot.className = 'admin-analytics-plot';
        target.appendChild(plot);
        return plot;
    }

    function renderLegend(target, config, colors, toggle) {
        const legend = document.createElement('ul');
        legend.className = 'admin-analytics-legend';
        config.labels.forEach((label, index) => {
            const item = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            button.setAttribute('aria-pressed', 'true');
            const swatch = document.createElement('span');
            swatch.className = 'admin-analytics-legend-swatch';
            swatch.style.backgroundColor = colors[index % colors.length];
            swatch.setAttribute('aria-hidden', 'true');
            const text = document.createElement('span');
            text.className = 'admin-analytics-legend-label';
            text.textContent = label;
            button.append(swatch, text);
            button.addEventListener('click', () => {
                button.setAttribute('aria-pressed', toggle(index) ? 'true' : 'false');
            });
            item.appendChild(button);
            legend.appendChild(item);
        });
        target.appendChild(legend);
    }

    function renderApex(target, config) {
        const theme = palette();
        const isLine = config.type === 'line';
        const isPie = config.type === 'pie';
        const plot = chartPlot(target, isLine);
        const options = isLine
            ? {
                chart: {
                    type: 'area',
                    height: plot.clientHeight || 290,
                    parentHeightOffset: 0,
                    toolbar: { show: false },
                    foreColor: theme.text
                },
                series: config.series ? config.series.map(({ label, values }) => ({ name: label, data: values }))
                    : [{ name: config.label, data: config.values }],
                xaxis: {
                    categories: config.labels,
                    labels: { style: { colors: theme.text } },
                    axisBorder: { color: theme.grid },
                    axisTicks: { color: theme.grid }
                },
                yaxis: {
                    labels: { style: { colors: theme.text } }
                },
                colors: config.series ? theme.series : [theme.line],
                stroke: { curve: config.series ? 'straight' : 'smooth', width: 3, colors: config.series ? theme.series : [theme.line] },
                fill: { type: 'solid', opacity: config.series ? 0.08 : 0.18, colors: config.series ? theme.series : [theme.line] },
                markers: { colors: config.series ? theme.series : [theme.line], strokeColors: theme.tooltipBg },
                legend: { show: Boolean(config.series), position: 'bottom' },
                dataLabels: { enabled: false },
                grid: { borderColor: theme.grid },
                tooltip: { theme: document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light' }
            }
            : {
                chart: {
                    type: isPie ? 'pie' : 'donut',
                    height: plot.clientHeight || 220,
                    parentHeightOffset: 0,
                    foreColor: theme.text
                },
                series: config.values,
                labels: config.labels,
                colors: theme.series,
                legend: {
                    show: false,
                    labels: { colors: theme.text }
                },
                dataLabels: {
                    enabled: true,
                    style: { colors: [theme.tooltipText] },
                    dropShadow: { enabled: false }
                },
                stroke: { colors: [theme.tooltipBg] },
                tooltip: { theme: document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light' }
            };

        const chart = new window.ApexCharts(plot, options);
        chart.render();
        if (!isLine) {
            // The bundled Apex compatibility adapter delegates to Chart.js and ignores legend.show.
            const nativeChart = chart.chart;
            if (nativeChart?.options?.plugins?.legend) {
                nativeChart.options.plugins.legend.display = false;
                nativeChart.update('none');
            }
            const hidden = new Set();
            renderLegend(target, config, theme.series, (index) => {
                if (nativeChart?.toggleDataVisibility) {
                    nativeChart.toggleDataVisibility(index);
                    nativeChart.update();
                    return nativeChart.getDataVisibility(index);
                }
                chart.toggleSeries(config.labels[index]);
                if (hidden.has(index)) hidden.delete(index); else hidden.add(index);
                return !hidden.has(index);
            });
        }
        return chart;
    }

    function renderChartJs(target, config) {
        const theme = palette();
        const isLine = config.type === 'line';
        const isPie = config.type === 'pie';
        const plot = chartPlot(target, isLine);
        const canvas = document.createElement('canvas');
        plot.appendChild(canvas);
        const context = canvas.getContext('2d');
        let lineFill = colorWithAlpha(theme.line, 0.12);

        if (isLine && context) {
            const gradient = context.createLinearGradient(0, 0, 0, Math.max(target.clientHeight || 320, 240));
            gradient.addColorStop(0, colorWithAlpha(theme.line, 0.34));
            gradient.addColorStop(0.7, colorWithAlpha(theme.line, 0.08));
            gradient.addColorStop(1, colorWithAlpha(theme.line, 0));
            lineFill = gradient;
        }

        const chart = new window.Chart(canvas, {
            type: isLine ? 'line' : (isPie ? 'pie' : 'doughnut'),
            data: {
                labels: config.labels,
                datasets: config.series ? config.series.map(({ label, values }, index) => ({
                    label,
                    data: values,
                    borderColor: theme.series[index],
                    backgroundColor: theme.series[index],
                    borderWidth: 2,
                    borderDash: index === 1 ? [5, 3] : [],
                    pointRadius: config.labels.length > 30 ? 0 : 2,
                    pointHoverRadius: 5
                })) : [{
                    label: config.label,
                    data: config.values,
                    borderColor: isLine ? theme.line : theme.series,
                    backgroundColor: isLine ? lineFill : theme.series,
                    borderWidth: isLine ? 3 : 2,
                    pointRadius: isLine ? 3 : 0,
                    pointHoverRadius: isLine ? 6 : 0,
                    pointBackgroundColor: theme.tooltipBg,
                    pointBorderColor: theme.line,
                    pointBorderWidth: 2,
                    pointHoverBackgroundColor: theme.line,
                    pointHoverBorderColor: theme.tooltipText,
                    tension: 0.38,
                    fill: isLine
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                layout: {
                    padding: { top: 4, right: 8, bottom: 0, left: 4 }
                },
                plugins: {
                    legend: {
                        display: Boolean(config.series),
                        position: 'bottom',
                        labels: {
                            color: theme.text,
                            usePointStyle: true,
                            pointStyle: 'circle',
                            padding: 18
                        }
                    },
                    tooltip: {
                        backgroundColor: theme.tooltipBg,
                        titleColor: theme.tooltipText,
                        bodyColor: theme.tooltipText,
                        borderColor: theme.grid,
                        borderWidth: 1,
                        padding: 12,
                        displayColors: !isLine || Boolean(config.series),
                        cornerRadius: 10
                    }
                },
                scales: isLine
                    ? {
                        x: {
                            border: { display: false },
                            grid: {
                                color: colorWithAlpha(theme.text, 0.08),
                                drawTicks: false
                            },
                            ticks: {
                                color: theme.text,
                                padding: 10,
                                maxRotation: 0,
                                autoSkip: true,
                                callback: function (value) {
                                    return formatChartDate(this.getLabelForValue(value));
                                }
                            }
                        },
                        y: {
                            beginAtZero: true,
                            border: { display: false },
                            grid: {
                                color: colorWithAlpha(theme.text, 0.1),
                                drawTicks: false
                            },
                            ticks: {
                                color: theme.text,
                                padding: 10,
                                precision: 0
                            }
                        }
                    }
                    : {}
            }
        });

        if (!isLine) {
            renderLegend(target, config, theme.series, (index) => {
                chart.toggleDataVisibility(index);
                chart.update();
                return chart.getDataVisibility(index);
            });
        }
        return { destroy: () => chart.destroy() };
    }

    function formatChartDate(value) {
        const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
        return match ? `${match[3]}.${match[2]}` : value;
    }

    function colorWithAlpha(color, alpha) {
        if (color.startsWith('#') && (color.length === 7 || color.length === 4)) {
            const hex = color.length === 4
                ? color.slice(1).split('').map((item) => item + item).join('')
                : color.slice(1);
            const value = parseInt(hex, 16);
            const red = (value >> 16) & 255;
            const green = (value >> 8) & 255;
            const blue = value & 255;
            return `rgba(${red}, ${green}, ${blue}, ${alpha})`;
        }

        return color;
    }

    function renderAll() {
        renderTraffic(activeRange);
        renderSources();
        renderDevices();
        renderCountries();
        renderUtm();
    }

    utmSelect?.addEventListener('change', renderUtm);
    root.querySelectorAll('[data-analytics-range]').forEach((button) => {
        button.addEventListener('click', () => {
            const range = button.getAttribute('data-analytics-range') || '7';
            storeRange(range);
            renderTraffic(range);
        });
    });

    new MutationObserver(renderAll).observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['data-bs-theme']
    });

    renderAll();
})();
