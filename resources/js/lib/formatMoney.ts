export function formatMoney(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') return '—';

    const [wholePart = '0', fractionPart = ''] = value.split('.');
    const negative = wholePart.startsWith('-');
    const unsignedWhole = negative ? wholePart.slice(1) : wholePart;
    const groupedWhole = unsignedWhole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const fraction = fractionPart.padEnd(2, '0').slice(0, 2);

    return `${negative ? '-' : ''}${groupedWhole}.${fraction}`;
}
