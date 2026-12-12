// General-purpose utility helpers

/** Truncate a string to maxLength, appending '…' if cut. */
export function truncate(str: string, maxLength: number): string {
  return str.length > maxLength ? str.slice(0, maxLength) + '…' : str;
}

/** Sleep for a given number of milliseconds. */
export function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

/** Pick specific keys from an object. */
export function pick<T extends object, K extends keyof T>(obj: T, keys: K[]): Pick<T, K> {
  return keys.reduce((acc, key) => ({ ...acc, [key]: obj[key] }), {} as Pick<T, K>);
}

/** Generate an order number prefix (e.g. "#ORD-20240101-001"). */
export function buildOrderRef(id: number): string {
  return `#ORD-${id.toString().padStart(6, '0')}`;
}
