export const MEMORY_CATEGORY_LABELS = {
    preference: 'Preferencja',
    fact: 'Fakt',
    rule: 'Zasada',
    project: 'Projekt',
};

export function renderMemoryEntries(container, items, handlers = {}, dom = document) {
    container.replaceChildren();
    if (!Array.isArray(items) || items.length === 0) {
        const empty = dom.createElement('p');
        empty.className = 'audit-empty';
        empty.textContent = 'Brak zapisanych wpisów pamięci. Dodaj preferencje, fakty lub zasady powyżej — agent w /agents uwzględni je automatycznie.';
        container.append(empty);
        return container;
    }

    const list = dom.createElement('div');
    list.className = 'saved-prompts-list';

    for (const item of items) {
        const card = dom.createElement('article');
        card.className = 'saved-prompt-card';
        card.dataset.memoryId = String(item.id);

        const head = dom.createElement('div');
        head.className = 'agent-approval-head';

        const title = dom.createElement('strong');
        title.className = 'saved-prompt-title';
        title.textContent = item.title;

        const badge = dom.createElement('span');
        badge.className = 'audit-badge';
        badge.textContent = MEMORY_CATEGORY_LABELS[item.category] || 'Fakt';

        head.append(title, badge);

        const body = dom.createElement('p');
        body.className = 'saved-prompt-text';
        body.textContent = item.content;

        const actions = dom.createElement('div');
        actions.className = 'saved-prompt-actions';

        const editBtn = dom.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'btn btn-sm';
        editBtn.dataset.action = 'edit';
        editBtn.textContent = 'Edytuj';
        editBtn.addEventListener('click', () => handlers.onEdit?.(item));

        const delBtn = dom.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'btn-ghost';
        delBtn.dataset.action = 'delete';
        delBtn.textContent = 'Usuń';
        delBtn.addEventListener('click', () => handlers.onDelete?.(item));

        actions.append(editBtn, delBtn);
        card.append(head, body, actions);
        list.append(card);
    }

    container.append(list);
    return container;
}
