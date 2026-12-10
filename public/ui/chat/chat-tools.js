export function formatToolChip(entry) {
    if (!entry || typeof entry.name !== 'string' || entry.name.trim() === '') {
        return null;
    }
    const name = entry.name.trim();
    const suffix = entry.status === 'error'
        ? ' (błąd)'
        : entry.status === 'denied'
            ? ' (odrzucono)'
            : '';
    return `Użyto narzędzia: ${name}${suffix}`;
}

export function appendMessageTools(actions, message, dom = document) {
    const tools = Array.isArray(message?.tools) ? message.tools : [];
    if (tools.length === 0) {
        return [];
    }
    const counts = new Map();
    const order = [];
    for (const entry of tools) {
        const label = formatToolChip(entry);
        if (!label) {
            continue;
        }
        if (!counts.has(label)) {
            order.push(label);
            counts.set(label, 1);
        } else {
            counts.set(label, counts.get(label) + 1);
        }
    }
    const nodes = [];
    for (const label of order) {
        const count = counts.get(label);
        const node = dom.createElement('span');
        node.className = 'msg-tool';
        node.textContent = count > 1 ? `${label} ×${count}` : label;
        actions.append(node);
        nodes.push(node);
    }
    if (message?.tainted === true) {
        const shield = dom.createElement('span');
        shield.className = 'msg-taint';
        shield.textContent = 'Tryb tylko do odczytu (wczytano zewnętrzną treść)';
        actions.append(shield);
        nodes.push(shield);
    }
    return nodes;
}

const DECISION_LABELS = {
    allow: 'Allow',
    deny: 'Deny',
    auto: 'Auto',
    blocked: 'Zablokowano',
};

const PARAM_LABELS = {
    content: 'Treść',
    description: 'Opis',
    due_string: 'Termin',
    priority: 'Priorytet',
    filter: 'Filtr',
    limit: 'Limit',
    domain: 'Domena HA',
    service: 'Usługa HA',
    entity_id: 'Encja HA',
    brightness_pct: 'Jasność (%)',
    white: 'Tryb bieli (0–255)',
    color_temp_kelvin: 'Temperatura barwowa (K)',
    category: 'Kategoria',
    title: 'Tytuł',
};

const HA_SCENE_EFFECTS = {
    'scene.nocne_tv': 'Scena „Nocne Tv” — przełącza światła w salonie oraz steruje Apple TV i zasilaniem gniazdka telewizora.',
    'scene.salon_tv_off': 'Scena „Tv off” — wyłącza strefę TV: światła, Apple TV oraz odcina zasilanie gniazdka telewizora.',
    'scene.salon_tv_show': 'Scena „Tv on” — włącza strefę TV: światła, Apple TV oraz włącza zasilanie gniazdka telewizora.',
};

export function createApprovalCard(approval, onDecide, dom = document) {
    if (!approval || !Number.isInteger(approval.id) || approval.status !== 'waiting_approval') {
        return null;
    }

    const card = dom.createElement('section');
    card.className = 'agent-approval-card';
    card.dataset.approvalId = String(approval.id);
    card.setAttribute('aria-label', 'Prośba o zatwierdzenie akcji agenta');

    const head = dom.createElement('div');
    head.className = 'agent-approval-head';

    const title = dom.createElement('strong');
    title.textContent = `Wymagana zgoda: ${approval.tool_name}`;
    head.append(title);

    const badge = dom.createElement('span');
    badge.className = 'audit-badge';
    badge.textContent = String(approval.risk || 'write').toUpperCase();
    head.append(badge);
    card.append(head);

    const params = approval.arguments && typeof approval.arguments === 'object' ? approval.arguments : {};
    const keys = Object.keys(params);
    if (keys.length > 0) {
        const list = dom.createElement('dl');
        list.className = 'agent-approval-params';
        for (const key of keys) {
            const dt = dom.createElement('dt');
            dt.textContent = PARAM_LABELS[key] || key;
            const dd = dom.createElement('dd');
            const value = params[key];
            dd.textContent = typeof value === 'string' ? value : JSON.stringify(value);
            list.append(dt, dd);
        }
        card.append(list);
    }

    if (approval.tool_name === 'ha_call_service' && String(params.domain || '').toLowerCase() === 'scene') {
        const entityKey = String(params.entity_id || '').toLowerCase();
        const notice = dom.createElement('p');
        notice.className = 'agent-approval-scene-note';
        notice.textContent = HA_SCENE_EFFECTS[entityKey]
            || 'Uwaga: ta scena Home Assistant może jednocześnie przełączać wiele urządzeń (w tym zasilanie RTV/gniazdka).';
        card.append(notice);
    }

    const statusLine = dom.createElement('p');
    statusLine.className = 'agent-approval-status';
    statusLine.hidden = true;

    const actions = dom.createElement('div');
    actions.className = 'agent-approval-actions';

    const allowBtn = dom.createElement('button');
    allowBtn.type = 'button';
    allowBtn.className = 'btn btn-silver btn-sm';
    allowBtn.dataset.decision = 'allow';
    allowBtn.textContent = 'Zezwól (Allow)';

    const denyBtn = dom.createElement('button');
    denyBtn.type = 'button';
    denyBtn.className = 'btn btn-sm';
    denyBtn.dataset.decision = 'deny';
    denyBtn.textContent = 'Odrzuć (Deny)';

    const decide = async (decision) => {
        allowBtn.disabled = true;
        denyBtn.disabled = true;
        statusLine.hidden = false;
        statusLine.textContent = decision === 'allow' ? 'Wykonywanie akcji…' : 'Odrzucanie akcji…';
        try {
            await onDecide(approval.id, decision);
            statusLine.textContent = decision === 'allow' ? 'Zatwierdzono (Allow).' : 'Odrzucono (Deny).';
        } catch (error) {
            allowBtn.disabled = false;
            denyBtn.disabled = false;
            statusLine.textContent = error?.message || 'Nie udało się zapisać decyzji.';
        }
    };

    allowBtn.addEventListener('click', () => { void decide('allow'); });
    denyBtn.addEventListener('click', () => { void decide('deny'); });

    actions.append(allowBtn, denyBtn);
    card.append(actions, statusLine);

    return card;
}

export function formatAuditSummary(entry) {
    const args = entry?.arguments && typeof entry.arguments === 'object' ? entry.arguments : {};
    const parts = [];
    for (const [key, value] of Object.entries(args)) {
        const text = typeof value === 'string' ? value : JSON.stringify(value);
        parts.push(`${PARAM_LABELS[key] || key}: ${text}`);
    }
    return parts.join(' · ') || '—';
}

export function renderAuditEntries(container, entries, dom = document) {
    container.replaceChildren();
    if (!Array.isArray(entries) || entries.length === 0) {
        const empty = dom.createElement('p');
        empty.className = 'audit-empty';
        empty.textContent = 'Brak zapisanych akcji agenta.';
        container.append(empty);
        return container;
    }

    const wrap = dom.createElement('div');
    wrap.className = 'table-wrap';
    const table = dom.createElement('table');
    table.className = 'audit-table';

    const thead = dom.createElement('thead');
    const headRow = dom.createElement('tr');
    for (const label of ['Czas', 'Narzędzie', 'Decyzja', 'Wynik', 'Parametry']) {
        const th = dom.createElement('th');
        th.textContent = label;
        headRow.append(th);
    }
    thead.append(headRow);
    table.append(thead);

    const tbody = dom.createElement('tbody');
    for (const entry of entries) {
        const tr = dom.createElement('tr');

        const tdTime = dom.createElement('td');
        tdTime.textContent = String(entry.created_at || '');

        const tdTool = dom.createElement('td');
        const code = dom.createElement('code');
        code.textContent = String(entry.tool_name || '');
        tdTool.append(code);

        const tdDecision = dom.createElement('td');
        const badge = dom.createElement('span');
        const rawDecision = String(entry.decision || '').toLowerCase();
        badge.className = 'audit-badge audit-' + (rawDecision || 'auto');
        badge.textContent = DECISION_LABELS[rawDecision] || rawDecision;
        tdDecision.append(badge);

        const tdStatus = dom.createElement('td');
        tdStatus.textContent = String(entry.status || '');

        const tdDetails = dom.createElement('td');
        tdDetails.textContent = formatAuditSummary(entry);

        tr.append(tdTime, tdTool, tdDecision, tdStatus, tdDetails);
        tbody.append(tr);
    }
    table.append(tbody);
    wrap.append(table);
    container.append(wrap);

    return container;
}

export function sumSessionTokens(messages) {
    if (!Array.isArray(messages)) {
        return 0;
    }
    let total = 0;
    for (const message of messages) {
        const usage = message?.usage;
        if (!usage || typeof usage !== 'object') {
            continue;
        }
        const prompt = Number.isFinite(usage.prompt_tokens) ? usage.prompt_tokens : 0;
        const completion = Number.isFinite(usage.completion_tokens) ? usage.completion_tokens : 0;
        total += Math.max(0, prompt) + Math.max(0, completion);
    }
    return total;
}

export function renderAgentResources(barContainer, permsContainer, resources, sessionTokens = 0, dom = document) {
    const tokensToday = Number.isFinite(resources?.tokens_today) ? resources.tokens_today : 0;
    const tokenBudget = Number.isFinite(resources?.daily_token_budget) && resources.daily_token_budget > 0
        ? resources.daily_token_budget
        : 150000;
    const writesToday = Number.isFinite(resources?.writes_today) ? resources.writes_today : 0;
    const writeLimit = Number.isFinite(resources?.daily_write_limit) && resources.daily_write_limit > 0
        ? resources.daily_write_limit
        : 15;
    const pct = Math.min(100, Math.round((tokensToday / tokenBudget) * 100));
    const level = pct >= 90 ? 'danger' : pct >= 70 ? 'warn' : 'ok';

    if (barContainer) {
        barContainer.replaceChildren();
        barContainer.dataset.level = level;

        const sessionPill = dom.createElement('span');
        sessionPill.className = 'agent-res-pill';
        sessionPill.textContent = `Sesja: ${sessionTokens.toLocaleString('pl-PL')} tok.`;

        const budgetPill = dom.createElement('span');
        budgetPill.className = 'agent-res-pill';
        budgetPill.textContent = `Dziś: ${tokensToday.toLocaleString('pl-PL')} / ${tokenBudget.toLocaleString('pl-PL')} tok. (${pct}%)`;

        const meter = dom.createElement('span');
        meter.className = 'agent-meter';
        meter.setAttribute('aria-hidden', 'true');
        const fill = dom.createElement('span');
        fill.className = 'agent-meter-fill';
        fill.style.width = `${pct}%`;
        meter.append(fill);

        const writesPill = dom.createElement('span');
        writesPill.className = 'agent-res-pill';
        writesPill.textContent = `Zapisy dziś: ${writesToday} / ${writeLimit}`;

        barContainer.append(sessionPill, budgetPill, meter, writesPill);

        if (Number.isFinite(resources?.estimated_cost_today_usd)) {
            const cost = Math.max(0, Number(resources.estimated_cost_today_usd));
            const formatted = cost > 0 && cost < 0.01 ? cost.toFixed(4) : cost.toFixed(2);
            const costPill = dom.createElement('span');
            costPill.className = 'agent-res-pill';
            costPill.textContent = `Koszt dziś: ~$${formatted}`;
            costPill.title = 'Szacunkowy koszt dzisiejszych zapytań (USD według stawek referencyjnych)';
            barContainer.append(costPill);
        }
    }

    if (permsContainer) {
        permsContainer.replaceChildren();
        const tools = Array.isArray(resources?.tools) ? resources.tools : [];
        if (tools.length === 0) {
            const empty = dom.createElement('span');
            empty.className = 'agent-perm-empty';
            empty.textContent = 'Brak skonfigurowanych uprawnień aplikacji (ustaw klucze w .env).';
            permsContainer.append(empty);
            return;
        }
        for (const tool of tools) {
            const chip = dom.createElement('span');
            const risk = String(tool.risk || 'read').toLowerCase();
            chip.className = 'agent-perm-chip agent-perm-' + risk;
            const riskLabel = risk === 'read' ? 'READ · Auto' : risk.toUpperCase() + ' · ASK';
            chip.textContent = `${tool.name} (${riskLabel})`;
            if (tool.description) {
                chip.title = tool.description;
            }
            permsContainer.append(chip);
        }
    }
}
