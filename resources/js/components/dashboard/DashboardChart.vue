<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { DashboardChartPoint } from '@/types/dashboard';

type Props = { points: DashboardChartPoint[]; kind: 'collections' | 'volume'; grouping: string };
type ApexChartInstance = { render: () => Promise<void>; updateOptions: (options: Record<string, unknown>) => Promise<void>; destroy: () => void };
type ApexChartConstructor = new (element: HTMLElement, options: Record<string, unknown>) => ApexChartInstance;
declare global { interface Window { ApexCharts?: ApexChartConstructor } }

const props = defineProps<Props>();
const element = ref<HTMLElement | null>(null);
let chart: ApexChartInstance | null = null;
let scriptPromise: Promise<void> | null = null;

function loadApexCharts(): Promise<void> {
    if (window.ApexCharts) return Promise.resolve();
    if (scriptPromise) return scriptPromise;
    scriptPromise = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = '/assets/spark/libs/apexcharts/apexcharts.min.js';
        script.onload = () => resolve();
        script.onerror = () => reject(new Error('Chart library is unavailable.'));
        document.head.append(script);
    });
    return scriptPromise;
}

function options(): Record<string, unknown> {
    const isCollections = props.kind === 'collections';
    const points = props.points;
    const labels = points.map((point) => point.label);
    const values = points.map((point) => Number(point.amount));
    const counts = points.map((point) => point.transaction_count);

    return {
        chart: { type: isCollections ? 'area' : 'bar', height: 285, toolbar: { show: false }, fontFamily: 'inherit', animations: { enabled: false } },
        colors: [isCollections ? '#267245' : '#B4F105'],
        series: [{ name: isCollections ? 'Collections (KES)' : 'Transactions', data: isCollections ? values : counts }],
        xaxis: { categories: labels, labels: { rotate: -45, hideOverlappingLabels: true, trim: true }, tooltip: { enabled: false } },
        yaxis: { labels: { formatter: (value: number) => isCollections ? new Intl.NumberFormat('en-KE', { maximumFractionDigits: 0 }).format(value) : `${Math.round(value)}` }, title: { text: isCollections ? 'KES' : 'Transactions' } },
        dataLabels: { enabled: false },
        stroke: { curve: 'smooth', width: isCollections ? 3 : 0 },
        fill: { type: 'gradient', gradient: { opacityFrom: isCollections ? 0.28 : 1, opacityTo: isCollections ? 0.02 : 1 } },
        plotOptions: { bar: { borderRadius: 3, columnWidth: '58%' } },
        grid: { borderColor: '#e8eee9', strokeDashArray: 4 },
        tooltip: { shared: false, x: { formatter: (_value: number, context: { dataPointIndex: number }) => points[context.dataPointIndex]?.tooltip_label ?? '' }, y: { formatter: (value: number) => isCollections ? `KES ${new Intl.NumberFormat('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value)}` : `${Math.round(value)} transactions` } },
        noData: { text: 'No data for this period' },
    };
}

async function render(): Promise<void> {
    if (!element.value) return;
    try {
        await loadApexCharts();
        if (!element.value || !window.ApexCharts) return;
        if (chart) {
            await chart.updateOptions(options());
            return;
        }
        chart = new window.ApexCharts(element.value, options());
        await chart.render();
    } catch {
        if (element.value) element.value.textContent = 'Chart could not be loaded.';
    }
}

onMounted(() => { void render(); });
watch(() => [props.points, props.kind], () => { void render(); }, { deep: true });
onBeforeUnmount(() => { chart?.destroy(); chart = null; });
</script>

<template><div ref="element" class="dashboard-apex-chart" :aria-label="kind === 'collections' ? `Collections trend by ${grouping}` : `Transaction volume by ${grouping}`"></div></template>

<style scoped>
.dashboard-apex-chart { min-height: 285px; }
</style>
