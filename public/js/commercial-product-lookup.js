(function (root) {
    'use strict';
    const normalize = value => String(value || '').normalize('NFKC').replace(/[\s\u00a0]+/gu, ' ').trim().toLocaleLowerCase();
    let inFlightController = null;
    const queryCache = new Map();

    root.CommercialProductLookup = {
        normalize,
        async search(term, products, kind, mode) {
            const party = document.querySelector(kind === 'sale' ? '[name="customer_id"]' : '[name="supplier_id"]');
            const selectedParty = party?.value || '';
            const trimmedTerm = String(term || '').trim();
            const query = normalize(trimmedTerm);

            // Abort any previous pending search request
            if (inFlightController) {
                inFlightController.abort();
            }
            inFlightController = new AbortController();
            const signal = inFlightController.signal;

            const modeFilter = typeof mode === 'function' ? mode : () => true;
            const localMatches = () => (Array.isArray(products) ? products : [])
                .filter(product => modeFilter(product) && (normalize(product.code).includes(query) || normalize(product.name).includes(query)))
                .map(product => ({...product, match_rank: normalize(product.code) === query ? 0 : (normalize(product.name) === query ? 3 : 4)}));
            const sortMatches = (left, right) => left.match_rank - right.match_rank || String(left.code).localeCompare(String(right.code));
            const visibleMatches = serverMatches => {
                // An ID-only alias refers to all locally projected variants of that product.
                const visible = serverMatches.flatMap(match => {
                    if (match.code || !Array.isArray(products)) return [match];
                    const variants = products.filter(p => String(p.id) === String(match.id));
                    return variants.length ? variants.map(p => ({...p, match_rank: match.match_rank})) : [match];
                }).filter(modeFilter).map(p => normalize(p.code) === query ? {...p, match_rank: 0} : p).sort(sortMatches);
                if (!root.CommercialProductLookup.includeLocalMatches) return visible.slice(0, 50);
                const key = product => JSON.stringify([product.id, product.code]);
                const matches = new Map(localMatches().map(product => [key(product), product]));
                visible.forEach(product => matches.set(key(product), product));
                return [...matches.values()].sort(sortMatches).slice(0, 50);
            };

            // If commercial lookup endpoint is enabled, use server results directly
            if (root.CommercialProductLookup.enabled !== false) {
                const cacheKey = kind + ':' + selectedParty + ':' + query;
                if (queryCache.has(cacheKey)) {
                    const cached = queryCache.get(cacheKey);
                    return visibleMatches(cached);
                }

                try {
                    const params = new URLSearchParams({q: trimmedTerm});
                    if (selectedParty) params.set('party_id', selectedParty);

                    const response = await fetch('/commercial/' + kind + '/search/products?' + params, {
                        headers: {Accept: 'application/json'},
                        signal: signal
                    });

                    if (!response.ok) throw new Error('Product lookup failed.');
                    const resJson = await response.json();
                    const data = resJson?.data || [];

                    // Ignore if party changed in the meantime
                    if (signal.aborted || (party?.value || '') !== selectedParty) return Object.assign([], {stale: true});

                    // Map server data directly, ensuring standard fields
                    const serverMatches = data.map(product => ({
                        ...product,
                        match_rank: product.match_rank !== undefined ? product.match_rank
                            : (normalize(product.code) === query ? 0 : (normalize(product.name) === query ? 3 : 4))
                    })).sort(sortMatches);

                    // Cache up to 100 queries
                    if (queryCache.size > 100) {
                        const firstKey = queryCache.keys().next().value;
                        queryCache.delete(firstKey);
                    }
                    queryCache.set(cacheKey, serverMatches);

                    return visibleMatches(serverMatches);
                } catch (err) {
                    if (signal.aborted || err.name === 'AbortError') return Object.assign([], {stale: true});
                    // A failed request cannot establish that a product is missing.
                    const local = localMatches().sort(sortMatches).slice(0, 50);
                    if (local.length) return local;
                    throw err;
                }
            }

            // Local fallback (when offline or commercial endpoint explicitly disabled)
            return localMatches().sort(sortMatches).slice(0, 50);
        },
        exact(matches, term) {
            if (!Array.isArray(matches) || !matches.length) return null;
            const query = normalize(term);
            const rank = matches[0]?.match_rank;
            const exact = matches.filter(product => product.match_rank === rank && (rank <= 2 || normalize(product.name) === query));
            return exact.length === 1 ? exact[0] : null;
        },
        clearCache() {
            queryCache.clear();
        }
    };
}(window));
