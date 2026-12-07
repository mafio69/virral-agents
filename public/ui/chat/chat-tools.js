export function formatToolChip(entry) {
    if (!entry || typeof entry.name !== 'string' || entry.name.trim() === '') {
        return null;
    }
    const name = entry.name.trim();
    const suffix = entry.status === 'error' ? ' (błąd)' : '';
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
    return nodes;
}
