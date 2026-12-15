// The server sends every amount as an integer number of nanodollars
// (1 USD = 1,000,000,000), so nothing is rounded before it gets here.
const NANOS_PER_DOLLAR = 1_000_000_000;

/**
 * The exact amount, every significant digit: "$0.3818875".
 * Used wherever money has actually moved.
 */
export function formatUsd(nanos: number): string {
    const sign = nanos < 0 ? '-' : '';
    const absolute = Math.abs(nanos);
    const dollars = Math.trunc(absolute / NANOS_PER_DOLLAR);

    // Nine decimals, minus trailing zeros, but always at least cents.
    const decimals = String(absolute % NANOS_PER_DOLLAR)
        .padStart(9, '0')
        .replace(/0{1,7}$/, '');

    return `${sign}$${dollars.toLocaleString('en-US')}.${decimals}`;
}

/**
 * Always four decimals: "$0.4126", "$0.1050".
 * Used for estimates and balances, where a glance matters more than the last digit.
 */
export function formatUsdRounded(nanos: number): string {
    return (nanos / NANOS_PER_DOLLAR).toLocaleString('en-US', {
        style: 'currency',
        currency: 'USD',
        minimumFractionDigits: 4,
        maximumFractionDigits: 4,
    });
}
