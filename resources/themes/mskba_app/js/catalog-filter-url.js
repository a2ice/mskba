// PHP accepts both bracketed array inputs and legacy scalar venue types.
export function removeCatalogFilterParams(source, operations) {
    const url = new URL(source);
    for (const {name, value} of operations) {
        if (typeof name !== 'string' || !name) throw new Error('Invalid removal');
        const entries = [...url.searchParams].filter(([key]) =>
            key === name || (key.startsWith(name + '[') && /^\[\d*\]$/.test(key.slice(name.length))));
        if (value === undefined) {
            for (const [key] of entries) url.searchParams.delete(key);
            continue;
        }
        const remaining = entries.filter(([, item]) => item !== String(value));
        const array = entries.some(([key]) => key !== name);
        for (const [key] of entries) url.searchParams.delete(key);
        for (const [, item] of remaining) url.searchParams.append(array ? name + '[]' : name, item);
    }
    url.searchParams.delete('page');
    url.searchParams.delete('fragment');
    return url;
}
