const STORAGE_KEY = 'virral_agent_prompts_v1';

export const DEFAULT_AGENT_PROMPTS = [
    {
        id: 'default-morning-brief',
        title: 'Poranny przegląd (Kalendarz + Gmail + Todoist)',
        text: 'Zrób zestawienie wydarzeń z kalendarza do końca tygodnia roboczego (lub na 3 dni do przodu), omów dzisiejszą pocztę z Gmaila według priorytetów (P1–P3) i wypisz moje zadania na dziś w Todoist. Podziel odpowiedź na działy i dla każdego działu przygotuj co najmniej jeden obrazek.',
    },
    {
        id: 'default-mail-triage',
        title: 'Pilna poczta Gmail (P1–P3)',
        text: 'Sprawdź ostatnie maile z Gmaila o priorytecie co najmniej P3 (urzędy gov.pl/ZUS/US, ludzie, płatności i kończące się subskrypcje) i przygotuj zwięzłe podsumowanie. Podziel je na działy i dla każdego działu przygotuj co najmniej jeden obrazek.',
    },
    {
        id: 'default-news-brief',
        title: 'Przegląd wiadomości (Polska + Europa + Świat)',
        text: 'Sprawdź najnowsze wiadomości z kraju, Europy, świata zachodniego i reszty świata. Podziel przegląd na działy i dla każdego działu przygotuj co najmniej jeden obrazek.',
    },
];

export class SavedPromptsStore {
    constructor(storage = null) {
        this.storage = storage || (typeof localStorage !== 'undefined' ? localStorage : null);
        this.memory = null;
    }

    list() {
        if (this.memory !== null) {
            return [...this.memory];
        }
        try {
            const raw = this.storage?.getItem(STORAGE_KEY);
            if (!raw) {
                return [...DEFAULT_AGENT_PROMPTS];
            }
            const parsed = JSON.parse(raw);
            if (!Array.isArray(parsed)) {
                return [...DEFAULT_AGENT_PROMPTS];
            }
            return parsed.filter(item => item && typeof item.id === 'string' && typeof item.title === 'string' && typeof item.text === 'string');
        } catch {
            return [...DEFAULT_AGENT_PROMPTS];
        }
    }

    saveAll(items) {
        this.memory = [...items];
        try {
            this.storage?.setItem(STORAGE_KEY, JSON.stringify(items));
        } catch {
            // Storage may be blocked; keep in memory for the current session.
        }
    }

    add(title, text) {
        const cleanTitle = String(title || '').trim().slice(0, 80);
        const cleanText = String(text || '').trim().slice(0, 2000);
        if (!cleanTitle || !cleanText) {
            return null;
        }
        const entry = {
            id: 'prompt-' + Date.now() + '-' + Math.random().toString(36).slice(2, 7),
            title: cleanTitle,
            text: cleanText,
        };
        const next = [entry, ...this.list()];
        this.saveAll(next);
        return entry;
    }

    remove(id) {
        const next = this.list().filter(item => item.id !== id);
        this.saveAll(next);
        return next;
    }
}

export function renderSavedPrompts(container, prompts, handlers = {}, dom = document) {
    container.replaceChildren();
    if (!Array.isArray(prompts) || prompts.length === 0) {
        const empty = dom.createElement('p');
        empty.className = 'audit-empty';
        empty.textContent = 'Brak zapisanych promptów. Dodaj swój pierwszy prompt powyżej.';
        container.append(empty);
        return container;
    }

    const list = dom.createElement('div');
    list.className = 'saved-prompts-list';

    for (const item of prompts) {
        const card = dom.createElement('article');
        card.className = 'saved-prompt-card';
        card.dataset.promptId = item.id;

        const title = dom.createElement('strong');
        title.className = 'saved-prompt-title';
        title.textContent = item.title;

        const body = dom.createElement('p');
        body.className = 'saved-prompt-text';
        body.textContent = item.text;

        const actions = dom.createElement('div');
        actions.className = 'saved-prompt-actions';

        const sendBtn = dom.createElement('button');
        sendBtn.type = 'button';
        sendBtn.className = 'btn btn-silver btn-sm';
        sendBtn.dataset.action = 'send';
        sendBtn.textContent = 'Wyślij';
        sendBtn.addEventListener('click', () => handlers.onSend?.(item));

        const useBtn = dom.createElement('button');
        useBtn.type = 'button';
        useBtn.className = 'btn btn-sm';
        useBtn.dataset.action = 'use';
        useBtn.textContent = 'Wstaw';
        useBtn.addEventListener('click', () => handlers.onUse?.(item));

        const delBtn = dom.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'btn-ghost';
        delBtn.dataset.action = 'delete';
        delBtn.textContent = 'Usuń';
        delBtn.addEventListener('click', () => handlers.onDelete?.(item));

        actions.append(sendBtn, useBtn, delBtn);
        card.append(title, body, actions);
        list.append(card);
    }

    container.append(list);
    return container;
}
