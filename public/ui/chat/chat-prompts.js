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
        title: 'Prasówka (Polska + Świat zachodni)',
        text: [
            'Przygotuj poranny przegląd wiadomości po polsku.',
            '',
            'Źródła polskie: Gazeta Wyborcza, Rzeczpospolita, Onet, WP.pl.',
            'Źródła zagraniczne: CNN, BBC, Fox News, ABC News.',
            '',
            'Zadanie:',
            '1. Znajdź najważniejsze wiadomości z ostatnich 24 godzin (lub od poprzedniego przeglądu).',
            '2. Znajdź artykuły zagranicznych mediów dotyczące Polski.',
            '3. Wybierz tylko istotne zmiany. Pomiń powtórzenia i wiadomości, które już były w poprzednich przeglądach.',
            '',
            'Format (użyj tylko sekcji, które mają treść):',
            '- Najważniejsze w Polsce',
            '- Polska w mediach zagranicznych',
            '- Świat',
            '',
            'Dla każdego punktu podaj:',
            '- co się zmieniło,',
            '- dlaczego jest to istotne,',
            '- link do konkretnego artykułu (nie wymyślaj adresów URL).',
            '',
            'Zasady:',
            '- Łącz relacje o tym samym wydarzeniu z różnych źródeł.',
            '- Jeśli któregoś źródła nie da się sprawdzić, zaznacz, że pokrycie jest niepełne.',
            '- Jeśli nie pojawiło się nic istotnie nowego, napisz jedno krótkie zdanie, że nic się nie zmieniło, i nie rozwijaj raportu.',
            '- Uwaga na strony główne serwisów zagranicznych (często puste dla botów): korzystaj wyłącznie z konkretnych artykułów i głębszych działów (np. /world, /news/world, /international).',
            '- Odpowiedź w całości po polsku, zwięźle.',
            '',
            'Zapytania WWW:',
            '- najważniejsze wiadomości Polska dzisiaj site:wyborcza.pl OR site:rp.pl OR site:onet.pl OR site:wp.pl',
            '- Poland news latest site:bbc.com OR site:cnn.com OR site:foxnews.com OR site:abcnews.go.com',
            '- world breaking news latest site:bbc.com/news',
            '- world breaking news latest site:cnn.com OR site:abcnews.go.com',
            '- world breaking news latest site:foxnews.com',
        ].join('\n'),
    },
];

export function extractSearchQueriesFromPrompt(text, maxQueries = 5) {
    const raw = String(text || '');
    const lines = raw.split(/\r?\n/);
    const queries = [];
    let inSection = false;
    for (const line of lines) {
        const trimmed = line.trim();
        if (!inSection) {
            if (/^zapytania\s+www\s*:/i.test(trimmed)) {
                inSection = true;
            }
            continue;
        }
        if (trimmed === '') {
            if (queries.length > 0) {
                break;
            }
            continue;
        }
        const match = trimmed.match(/^(?:[-•*]|\d+[.)])\s+(.+)$/);
        if (!match) {
            if (queries.length > 0) {
                break;
            }
            continue;
        }
        const query = match[1].trim();
        if (query !== '' && !queries.includes(query)) {
            queries.push(query);
            if (queries.length >= maxQueries) {
                break;
            }
        }
    }
    return queries;
}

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
        const cleanText = String(text || '').trim().slice(0, 8000);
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

    update(id, title, text) {
        const cleanTitle = String(title || '').trim().slice(0, 80);
        const cleanText = String(text || '').trim().slice(0, 8000);
        if (!cleanTitle || !cleanText) {
            return null;
        }
        let updated = null;
        const next = this.list().map((item) => {
            if (item.id !== id) {
                return item;
            }
            updated = {
                id: item.id,
                title: cleanTitle,
                text: cleanText,
            };
            return updated;
        });
        if (!updated) {
            return null;
        }
        this.saveAll(next);
        return updated;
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

        const titleInput = dom.createElement('input');
        titleInput.type = 'text';
        titleInput.className = 'saved-prompt-title saved-prompt-input';
        titleInput.maxLength = 80;
        titleInput.value = item.title;
        titleInput.setAttribute('aria-label', 'Nazwa promptu');

        const bodyInput = dom.createElement('textarea');
        bodyInput.className = 'saved-prompt-text saved-prompt-textarea';
        bodyInput.maxLength = 8000;
        bodyInput.rows = 5;
        bodyInput.value = item.text;
        bodyInput.setAttribute('aria-label', 'Treść promptu');

        const currentItem = () => ({
            ...item,
            title: String(titleInput.value ?? item.title).trim() || item.title,
            text: String(bodyInput.value ?? item.text).trim() || item.text,
        });

        const actions = dom.createElement('div');
        actions.className = 'saved-prompt-actions';

        const sendBtn = dom.createElement('button');
        sendBtn.type = 'button';
        sendBtn.className = 'btn btn-silver btn-sm';
        sendBtn.dataset.action = 'send';
        sendBtn.textContent = 'Wyślij';
        sendBtn.addEventListener('click', () => handlers.onSend?.(currentItem()));

        const useBtn = dom.createElement('button');
        useBtn.type = 'button';
        useBtn.className = 'btn btn-sm';
        useBtn.dataset.action = 'use';
        useBtn.textContent = 'Wstaw';
        useBtn.addEventListener('click', () => handlers.onUse?.(currentItem()));

        const saveBtn = dom.createElement('button');
        saveBtn.type = 'button';
        saveBtn.className = 'btn btn-sm';
        saveBtn.dataset.action = 'save';
        saveBtn.textContent = 'Zapisz';
        saveBtn.addEventListener('click', () => handlers.onSave?.(item, titleInput.value, bodyInput.value));

        const delBtn = dom.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'btn-ghost';
        delBtn.dataset.action = 'delete';
        delBtn.textContent = 'Usuń';
        delBtn.addEventListener('click', () => handlers.onDelete?.(item));

        actions.append(sendBtn, useBtn, saveBtn, delBtn);
        card.append(titleInput, bodyInput, actions);
        list.append(card);
    }

    container.append(list);
    return container;
}
