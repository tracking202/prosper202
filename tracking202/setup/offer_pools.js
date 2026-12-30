(() => {
    'use strict';
    const form = document.getElementById('offer-pools');
    const catalog = JSON.parse(document.getElementById('pool-catalog').textContent);
    const policy = JSON.parse(form.elements.policy.value);
    const savedPools = new Set(policy.pools);
    const pools = form.querySelector('#pool-list');
    const rules = form.querySelector('#rule-list');
    const picker = form.elements.pool;
    const plans = catalog.plans.map(plan => [plan, plan]);
    const choices = field => Object.values(catalog[field]).map(row =>
        [Number(row.id), row.name + ' #' + row.id + (row.sku ? ' · ' + row.sku : '')]);
    const campaigns = choices('campaigns');
    const products = choices('products');
    const categories = choices('categories');
    const key = value => value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^[^a-z]+|-+$/g, '').slice(0, 40);
    const el = (parent, tag, cls, text) => {
        const element = document.createElement(tag);
        if (cls) element.className = cls;
        if (text !== undefined) element.textContent = text;
        parent.appendChild(element);
        return element;
    };
    function changed() {
        const result = form.querySelector('#draft-result');
        if (result) result.hidden = true;
        const status = form.querySelector('#pool-status');
        status.classList.remove('text-danger');
        status.textContent = 'Unsaved changes. Preview a customer before saving.';
    }
    const details = (parent, title, open = false) => {
        const section = el(parent, 'details', 'border rounded p-3 mb-2');
        section.open = open;
        el(section, 'summary', 'fw-semibold', title).style.overflowWrap = 'anywhere';
        return section;
    };
    const grid = parent => {
        const row = el(parent, 'div', 'd-grid gap-3 mt-3');
        row.style.gridTemplateColumns = 'repeat(auto-fit,minmax(min(100%,240px),1fr))';
        return row;
    };
    function field(parent, obj, name, title, options = {}) {
        const label = el(parent, 'label', 'd-block');
        label.style.minWidth = '0';
        el(label, 'span', 'd-block mb-1 fw-medium', title);
        const input = el(label, options.items ? 'select' : (options.lines ? 'textarea' : 'input'),
            options.items ? 'form-select' : 'form-control');
        if (options.items) {
            for (const [value, text] of options.items) input.add(new Option(text, value));
            if (!options.items.some(([v]) => v === obj[name])) {
                input.add(new Option('Unavailable · ' + obj[name], obj[name]));
            }
        } else if (options.lines) {
            input.rows = 2;
        } else if (options.max !== undefined) {
            input.type = 'number';
            input.min = options.min ?? 0;
            input.max = options.max;
            input.required = true;
        } else {
            input.maxLength = options.length ?? 255;
        }
        if (options.hint) el(label, 'small', 'form-text', options.hint);
        if (options.required) input.required = true;
        input.value = options.lines ? obj[name].join('\n') : obj[name];
        input.addEventListener('input', () => {
            obj[name] = options.lines ? input.value.split('\n').map(s => s.trim()).filter(Boolean)
                : (input.type === 'number' || options.number ? Number(input.value) : input.value.trim());
            input.setCustomValidity('');
            changed();
        });
        return input;
    }
    // Checkboxes work with touch and keyboard. Search hides rows without changing membership.
    function checks(parent, obj, name, title, options, hint) {
        const box = details(parent, '');
        const summary = box.querySelector('summary');
        const update = () => { summary.textContent = title + ' (' + obj[name].length + ')'; };
        update();
        if (hint) el(box, 'p', 'form-text', hint);
        const all = new Map(options);
        for (const id of obj[name]) {
            if (!all.has(id)) all.set(id, 'Unavailable · ' + id);
        }
        if (!all.size) el(box, 'span', 'form-text', 'No choices yet.');
        if (all.size > 7) {
            const search = el(box, 'input', 'form-control form-control-sm mt-2');
            search.type = 'search';
            search.placeholder = 'Filter ' + title.toLowerCase();
            search.setAttribute('aria-label', search.placeholder);
            search.oninput = () => {
                for (const label of list.children) {
                    label.hidden = !label.textContent.toLowerCase().includes(search.value.toLowerCase());
                }
            };
        }
        const list = el(box, 'div', 'mt-2');
        list.style.cssText = 'max-height:14rem;overflow:auto;overflow-wrap:anywhere';
        for (const [id, text] of all) {
            const label = el(list, 'label', 'py-1');
            label.style.display = 'block';
            const input = el(label, 'input', 'form-check-input me-2');
            input.type = 'checkbox';
            input.checked = obj[name].includes(id);
            label.append(document.createTextNode(text));
            input.onchange = () => {
                obj[name] = input.checked ? [...obj[name], id] : obj[name].filter(v => v !== id);
                changed();
                update();
            };
        }
    }
    function removeButton(parent, label, action) {
        const button = el(parent, 'button', 'btn btn-sm btn-outline-danger mt-3', label);
        button.type = 'button';
        button.onclick = () => {
            if (!window.confirm(label + ' from this draft?')) return;
            action();
            changed();
            render();
        };
    }
    function syncLinks() {
        if (picker) {
            const selected = picker.value || picker.dataset.selected;
            delete picker.dataset.selected;
            picker.replaceChildren(new Option('Infer from customer history', ''));
            for (const p of policy.pools) {
                if (p.id) picker.add(new Option(p.name || p.id, p.id));
            }
            picker.value = policy.pools.some(p => p.id === selected) ? selected : '';
        }
        for (const [index, pool] of policy.pools.entries()) {
            const slot = pools.children[index].querySelector('.pool-links');
            slot.replaceChildren();
            checks(slot, pool, 'allow', 'Allow offers from', policy.pools
                .filter(p => p !== pool && p.id).map(p => [p.id, p.name || p.id]),
                'Only direct connections apply. Leave empty to keep this pool isolated.');
        }
    }
    function renderPool(pool, open) {
        const panel = details(pools, '', open);
        const title = () => {
            panel.querySelector('summary').textContent = (pool.name || 'New pool') + ' · ' +
                (pool.paused ? 'Paused' : pool.mode) + ' · ' + (pool.id || 'Choose a key');
        };
        title();
        const header = grid(panel);
        const name = field(header, pool, 'name', 'Pool name', {required: true});
        name.pattern = '.*\\S.*';
        const id = field(header, pool, 'id', 'Pool key', {
            required: true, length: 40, hint: 'Stable key for the API and delivery history.'
        });
        id.pattern = '[a-z][a-z0-9_\\-]{0,39}';
        id.readOnly = savedPools.has(pool);
        const checkKey = () => id.setCustomValidity(policy.pools.some(p => p !== pool && p.id === id.value)
            ? 'Choose a unique pool key.' : '');
        let previousId = pool.id;
        const updateId = () => {
            if (previousId && previousId !== pool.id && !policy.pools.some(p => p.id === previousId)) {
                for (const p of policy.pools) p.allow = p.allow.map(k => k === previousId ? pool.id : k).filter(Boolean);
            }
            previousId = pool.id;
            checkKey();
            title();
            syncLinks();
        };
        name.addEventListener('input', () => {
            if (!id.readOnly && !id.dataset.edited && (!previousId || id.dataset.generated)) {
                id.dataset.generated = 'yes';
                id.value = pool.id = key(name.value);
                updateId();
            }
            title();
        });
        name.addEventListener('change', syncLinks);
        id.addEventListener('input', () => { id.dataset.edited = 'yes'; updateId(); });
        const mode = field(header, pool, 'mode', 'Selection mode', {
            items: [['hybrid','Hybrid'], ['automatic','Automatic'], ['manual','Manual']],
            hint: 'Automatic uses evidence. Manual uses priorities above zero. Hybrid combines them.'
        });
        mode.addEventListener('input', title);
        const limits = grid(panel);
        field(limits, pool, 'limit', 'Max deliveries per offer', {max: 100, hint: 'Enter 0 for unlimited.'});
        field(limits, pool, 'days', 'Rolling window in days', {min: 1, max: 365});
        const label = el(limits, 'label', 'align-self-center');
        const pause = el(label, 'input', 'form-check-input me-2');
        pause.type = 'checkbox';
        pause.checked = pool.paused;
        pause.onchange = () => { pool.paused = pause.checked; changed(); title(); };
        label.append(document.createTextNode('Pause this pool'));
        el(panel, 'h3', 'h6 mt-4', 'Assign directly');
        checks(panel, pool, 'campaigns', 'Campaigns', campaigns);
        checks(panel, pool, 'products', 'Products', products);
        const auto = details(panel, 'Automatic membership');
        el(auto, 'p', 'form-text', 'Any match adds membership. A linked product, SKU or plan also includes its campaign.');
        checks(auto, pool, 'categories', 'Campaign categories', categories);
        const inputs = grid(auto);
        field(inputs, pool, 'domains', 'Exact site hostnames', {lines: true, hint: 'One per line, e.g. shop.example.com'});
        field(inputs, pool, 'skus', 'Exact SKUs', {lines: true, hint: 'One per line, case sensitive.'});
        field(inputs, pool, 'plans', 'Exact plan names', {lines: true, hint: 'One per line, including lifetime plans.'});
        if (plans.length) {
            const known = el(auto, 'select', 'form-select mt-2');
            known.setAttribute('aria-label', 'Add a known subscription plan');
            known.add(new Option('Add a known subscription plan…', ''));
            for (const [value] of plans) known.add(new Option(value, value));
            known.onchange = () => {
                const textarea = inputs.querySelectorAll('textarea')[2];
                if (known.value && !pool.plans.includes(known.value)) {
                    pool.plans.push(known.value);
                    textarea.value = pool.plans.join('\n');
                    changed();
                }
                known.value = '';
            };
        }
        el(panel, 'h3', 'h6 mt-4', 'Cross-selling and exclusions');
        el(panel, 'div', 'pool-links');
        checks(panel, pool, 'exclude', 'Never recommend', campaigns, 'Overrides direct and automatic assignments.');
        removeButton(panel, 'Remove pool', () => {
            policy.pools = policy.pools.filter(p => p !== pool);
            for (const p of policy.pools) p.allow = p.allow.filter(k => k !== pool.id);
        });
    }
    function renderRule(rule, open) {
        const panel = details(rules, '', open);
        const top = grid(panel);
        const campaign = field(top, rule, 'campaign', 'Campaign', {items: campaigns, number: true});
        const kind = field(top, rule, 'kind', 'Offer type', {
            items: [['standard','Standard'], ['upgrade','Upgrade'], ['downgrade','Downgrade'], ['context','Context only']]
        });
        const title = () => {
            panel.querySelector('summary').textContent = campaign.selectedOptions[0].textContent +
                ' · ' + kind.selectedOptions[0].textContent + ' · Priority ' + rule.priority;
        };
        field(top, rule, 'priority', 'Priority', {max: 100, hint: '0–100. Higher priorities rank first in manual mode.'});
        field(top, rule, 'margin', 'Estimated margin (%)', {max: 100});
        title();
        panel.addEventListener('input', title);
        const links = grid(panel);
        field(links, rule, 'product', 'Product sold', {items: [[0, 'None'], ...products], number: true});
        field(links, rule, 'sku', 'SKU sold');
        field(links, rule, 'plan', 'Subscription plan sold').setAttribute('list', 'offer-plan-list');
        el(panel, 'p', 'form-text', 'A match on any linked item prevents pitching it again. Upgrades and downgrades require a starting item.');
        const refs = [ ...campaigns.map(([id, text]) => ['campaign:' + id, 'Campaign · ' + text]),
            ...products.map(([id, text]) => ['product:' + id, 'Product · ' + text]),
            ...plans.map(([id, text]) => ['plan:' + id, 'Plan · ' + text]) ];
        checks(panel, rule, 'requires', 'Must own all', refs);
        checks(panel, rule, 'excludes', 'Block if owned', refs);
        removeButton(panel, 'Remove rule', () => { policy.offers = policy.offers.filter(o => o !== rule); });
    }
    function render(newItem) {
        pools.replaceChildren();
        rules.replaceChildren();
        for (const pool of policy.pools) renderPool(pool, pool === newItem);
        for (const rule of policy.offers) renderRule(rule, rule === newItem);
        if (!policy.pools.length) el(pools, 'p', 'form-text', 'Add one pool for each business or audience.');
        if (!policy.offers.length) el(rules, 'p', 'form-text', 'No campaign overrides yet.');
        syncLinks();
        form.querySelector('#add-rule').disabled = policy.offers.length >= campaigns.length;
        if (newItem) {
            const section = (policy.pools.includes(newItem) ? pools : rules).lastElementChild;
            section.querySelector('input,select').focus();
            changed();
        }
    }
    form.querySelector('#add-pool').onclick = () => {
        const p = {name:'', id:'', mode:'hybrid', limit:3, days:21, campaigns:[], products:[], categories:[],
            domains:[], skus:[], plans:[], exclude:[], allow:[], paused:false};
        policy.pools.push(p);
        render(p);
    };
    form.querySelector('#add-rule').onclick = () => {
        const campaign = campaigns.find(([id]) => !policy.offers.some(o => o.campaign === id));
        if (!campaign) return;
        const rule = {campaign:campaign[0], kind:'standard', priority:0, margin:100, product:0,
            plan:'', sku:'', requires:[], excludes:[]};
        policy.offers.push(rule);
        render(rule);
    };
    form.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.tagName === 'INPUT') event.preventDefault();
    });
    form.addEventListener('invalid', event => {
        for (let p = event.target; p !== form; p = p.parentElement) {
            if (p.tagName === 'DETAILS') p.open = true;
        }
    }, true);
    form.addEventListener('submit', event => {
        const error = message => {
            event.preventDefault();
            const status = form.querySelector('#pool-status');
            status.textContent = message;
            status.setAttribute('role', 'alert');
            status.classList.add('text-danger');
            status.scrollIntoView({block: 'center'});
        };
        for (const pool of policy.pools) {
            const ids = policy.pools.map(p => p.id);
            if (pool.allow.some(id => !ids.includes(id) || id === pool.id)) {
                return error('Check the cross-selling connections for ' + pool.name + '.');
            }
            if (pool.domains.some(d => d.length > 253 || d.split('.').some(part =>
                !/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(part)))) {
                return error('Enter an exact hostname without a scheme or path in ' + pool.name + '.');
            }
        }
        for (const rule of policy.offers) {
            const label = 'Campaign #' + rule.campaign;
            if (policy.offers.some(other => other !== rule && other.campaign === rule.campaign)) {
                return error(label + ' appears in two rules. Combine them into one.');
            }
            if (['upgrade','downgrade'].includes(rule.kind) && !rule.requires.length) {
                return error(label + ' needs a starting item under “Must own all”.');
            }
            if (rule.requires.some(k => rule.excludes.includes(k)) ||
                [...rule.requires, ...rule.excludes].includes('campaign:' + rule.campaign)) {
                return error('Check the prerequisites and exclusions for ' + label + '.');
            }
        }
        if (!event.submitter || (event.submitter.value === 'save' && !policy.pools.length &&
            !window.confirm('Saving no pools turns off all next-offer recommendations. Continue?'))) {
            event.preventDefault();
            return;
        }
        form.elements.policy.value = JSON.stringify(policy);
    });
    const suggestions = el(form, 'datalist');
    suggestions.id = 'offer-plan-list';
    for (const [name] of plans) suggestions.append(new Option(name, name));
    render();
    for (const button of form.querySelectorAll('button[name=action]')) button.disabled = false;
})();
