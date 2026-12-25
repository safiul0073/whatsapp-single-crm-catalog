import ApexCharts from 'apexcharts';
import { getChartTheme } from './charts.js';

const ACCENT = '#1faa53';

function chartOptions(config, width) {
    const theme = getChartTheme();
    const isDark = document.documentElement.classList.contains('dark');
    const isLine = config.type === 'line';
    const count = (value) => Math.round(value).toLocaleString();
    const money = (value) => `${config.currency} ${Number(value).toLocaleString(undefined, { minimumFractionDigits: config.precision, maximumFractionDigits: config.precision })}`;
    const compact = (value) => Number(value).toLocaleString(undefined, { notation: 'compact', maximumFractionDigits: 1 });
    const highest = Math.max(0, ...config.series.flatMap((series) => series.data));

    if (config.horizontal) {
        const shorten = (label) => (typeof label === 'string' && label.length > 20 ? `${label.slice(0, 19)}…` : label);

        return {
            chart: { type: 'bar', height: 190, fontFamily: 'Inter, sans-serif', toolbar: { show: false }, background: 'transparent' },
            series: config.series,
            colors: [ACCENT],
            plotOptions: { bar: { horizontal: true, barHeight: `${Math.min(60, config.labels.length * 12)}%`, borderRadius: 4, borderRadiusApplication: 'end', dataLabels: { position: 'top' } } },
            dataLabels: { enabled: true, formatter: count, textAnchor: 'start', offsetX: 16, style: { colors: [theme.text], fontSize: '12px' } },
            grid: { show: false, padding: { top: -12, bottom: -4, left: 4, right: 40 } },
            tooltip: { theme: isDark ? 'dark' : 'light', y: { formatter: count } },
            xaxis: { categories: config.labels, axisBorder: { show: false }, axisTicks: { show: false }, labels: { show: false } },
            // The spare width past the longest bar keeps its count readable.
            yaxis: { min: 0, max: highest * 1.2, labels: { maxWidth: 160, formatter: shorten, style: { colors: theme.text, fontSize: '12px' } } },
        };
    }

    return {
        chart: { type: config.type, height: 190, fontFamily: 'Inter, sans-serif', toolbar: { show: false }, zoom: { enabled: false }, background: 'transparent' },
        series: config.series,
        // The comparison series is muted and dashed so it never relies on color alone.
        colors: isLine ? [ACCENT, theme.text] : [ACCENT],
        stroke: isLine ? { curve: 'straight', width: 2, dashArray: [0, 5] } : { show: false },
        markers: { size: isLine && config.labels.length === 1 ? 5 : 0, hover: { size: 5 } },
        plotOptions: { bar: { columnWidth: config.labels.length > 10 ? '65%' : '30%', borderRadius: 4, borderRadiusApplication: 'end' } },
        dataLabels: { enabled: false },
        grid: { borderColor: theme.grid, strokeDashArray: 4, padding: { top: -12, bottom: -4, left: 4, right: 4 } },
        legend: { show: isLine, position: 'top', horizontalAlign: 'left', labels: { colors: theme.text } },
        tooltip: { theme: isDark ? 'dark' : 'light', shared: true, intersect: false, y: { formatter: config.currency ? money : count } },
        xaxis: {
            categories: config.labels,
            axisBorder: { show: false },
            axisTicks: { show: false },
            tickAmount: Math.min(Math.max(2, Math.floor(width / 110)), config.labels.length),
            tickPlacement: 'on',
            tooltip: { enabled: false },
            labels: { rotate: 0, hideOverlappingLabels: true, style: { colors: theme.text, fontSize: '11px' } },
        },
        yaxis: {
            min: 0,
            max: highest === 0 ? 4 : undefined,
            forceNiceScale: true,
            decimalsInFloat: 0,
            stepSize: !config.currency && highest > 0 && highest <= 5 ? 1 : undefined,
            labels: { formatter: config.currency ? compact : count, style: { colors: theme.text } },
        },
    };
}

document.addEventListener('DOMContentLoaded', () => {
    'use strict';

    const charts = [...document.querySelectorAll('[data-store-chart]')].map((element) => {
        const config = JSON.parse(element.dataset.storeChart);
        const chart = new ApexCharts(element, chartOptions(config, element.clientWidth));
        chart.render();

        return { chart, config, element };
    });

    if (charts.length) {
        let wasDark = document.documentElement.classList.contains('dark');
        new MutationObserver(() => {
            const isDark = document.documentElement.classList.contains('dark');
            if (isDark !== wasDark) {
                wasDark = isDark;
                charts.forEach(({ chart, config, element }) => chart.updateOptions(chartOptions(config, element.clientWidth)));
            }
        }).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    }
});
