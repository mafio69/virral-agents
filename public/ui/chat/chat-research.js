import { describeSearchFilters } from './chat-search.js';

const empty = () => ({ results: [], sources: [], actions: [], lists: [] });
const FETCH_REASONS = {
    dns_failed: 'nie znaleziono adresu',
    private_address: 'adres prywatny lub lokalny',
    timeout: 'przekroczony czas',
    connection_failed: 'brak połączenia',
    http_blocked: 'strona odmówiła dostępu',
    http_not_found: 'strona nie istnieje',
    http_error: 'błąd serwera strony',
    redirect: 'nieprawidłowe przekierowanie',
    too_many_redirects: 'zbyt wiele przekierowań',
    redirect_loop: 'pętla przekierowań',
    insecure_redirect: 'przekierowanie z HTTPS na HTTP',
    unsupported_type: 'nieobsługiwany format (np. PDF)',
    unsupported_encoding: 'nieobsługiwana kompresja',
    too_large: 'strona zbyt duża',
    charset_error: 'nieczytelne kodowanie znaków',
    empty_content: 'brak tekstu (strona wymaga JavaScript)',
};
export const fetchReasonText = reason => FETCH_REASONS[reason] || reason || '';
const withReason = (text, reason) => reason ? `${text}: ${fetchReasonText(reason)}` : text;
const node = (tag, text, className = '') => {
    const el = document.createElement(tag);
    if (text !== undefined) {
        el.textContent = text;
    }
    if (className) {
        el.className = className;
    }
    return el;
};

const MAX_EXTRA_QUERIES = 4;

/** Durable server state; result replacement never clears the selected source shelf. */
export class ResearchPanel {
    constructor(api, { query, search, body, summary, addQueryButton = null, extraQueriesContainer = null, filters = null, modeControl = null, onBusy = () => {}, onNotice = () => {}, onResume = () => {}, onAgent = () => {}, onActivity = () => {}, onContinue = () => {}, onContinuationChange = () => {}, onState = () => {}, continueControl = null, newPromptControl = null, newChatControl = null, onNewPrompt = () => {}, onNewChat = () => {}, continueLabel = 'Kontynuuj z wybranymi stronami', canContinue = () => true }) {
        Object.assign(this, { api, query, search, body, summary, addQueryButton, extraQueriesContainer, filters, modeControl, onBusy, onNotice, onResume, onAgent, onActivity, onContinue, onContinuationChange, onState, continueControl, newPromptControl, newChatControl, onNewPrompt, onNewChat, continueLabel, canContinue });
        this.scope = null;
        this.version = 0;
        this.busy = false;
        this.ready = false;
        this.state = empty();
        this.resume = false;
        this.continuing = false;
        this.continuationStage = '';
        this.continueButton = null;
        this.refreshQueued = false;
        this.bulkApproval = null;
        this.extraInputs = [];
        continueControl?.addEventListener('click', () => this.continueWithSources());
        newPromptControl?.addEventListener('click', () => {
            if (this.ready && !this.busy && !this.continuing && this.state.sources.length) {
                this.onNewPrompt();
            }
        });
        newChatControl?.addEventListener('click', () => {
            if (this.ready && !this.busy && !this.continuing && this.state.sources.length) {
                void this.onNewChat();
            }
        });
        addQueryButton?.addEventListener('click', () => {
            const inputEl = this.addQueryField('');
            inputEl?.focus();
        });
        query.addEventListener('input', () => this.updateButton());
        search.addEventListener('click', () => {
            if (!this.canSearch()) {
                return;
            }
            const queries = this.collectQueries();
            if (queries.length === 0) {
                return;
            }
            // Filters travel as tokens; the backend composes the final query string.
            const filters = this.filters ? this.filters.collect() : {};
            if (filters === null) {
                // Invalid filter input was flagged inline; nothing leaves the browser.
                this.onNotice('Popraw filtr „Strona” — podaj domenę, np. wikipedia.org.');
                return;
            }
            void this.proposeQueries(queries, filters);
        });
        this.render();
    }

    addQueryField(initialValue = '') {
        if (!this.extraQueriesContainer || this.extraInputs.length >= MAX_EXTRA_QUERIES) {
            return null;
        }
        const row = node('div', undefined, 'search-extra-row');
        const inputEl = document.createElement('input');
        inputEl.type = 'text';
        inputEl.maxLength = 1000;
        inputEl.className = 'search-extra-input';
        inputEl.placeholder = `Dodatkowe zapytanie WWW (${this.extraInputs.length + 2}/${MAX_EXTRA_QUERIES + 1})`;
        inputEl.autocomplete = 'off';
        inputEl.value = String(initialValue || '');
        inputEl.disabled = this.scope === null || this.busy;
        inputEl.addEventListener('input', () => this.updateButton());

        const removeBtn = node('button', '×', 'btn btn-icon search-remove-query');
        removeBtn.type = 'button';
        removeBtn.title = 'Usuń zapytanie';
        removeBtn.setAttribute('aria-label', 'Usuń zapytanie');
        removeBtn.addEventListener('click', () => {
            this.extraInputs = this.extraInputs.filter(item => item !== inputEl);
            row.remove();
            this.updateButton();
        });

        row.append(inputEl, removeBtn);
        this.extraQueriesContainer.append(row);
        this.extraInputs.push(inputEl);
        this.updateButton();
        return inputEl;
    }

    clearExtraQueryFields() {
        this.extraInputs = [];
        if (this.extraQueriesContainer) {
            this.extraQueriesContainer.replaceChildren();
        }
    }

    setQueries(queries) {
        const clean = Array.isArray(queries)
            ? queries.map(q => String(q || '').trim()).filter(q => q !== '').slice(0, MAX_EXTRA_QUERIES + 1)
            : [];
        this.clearExtraQueryFields();
        this.query.value = clean[0] || '';
        for (let i = 1; i < clean.length; i++) {
            this.addQueryField(clean[i]);
        }
        this.updateButton();
    }

    collectQueries() {
        const raw = [this.query.value, ...this.extraInputs.map(el => el.value)];
        const result = [];
        for (const item of raw) {
            const trimmed = String(item || '').trim();
            if (trimmed !== '' && !result.includes(trimmed)) {
                result.push(trimmed);
            }
        }
        return result;
    }

    async proposeQueries(queries, filters) {
        const version = this.version;
        let proposed = 0;
        for (const text of queries) {
            if (version !== this.version) {
                return;
            }
            const request = {
                kind: 'search',
                query: text,
                ...filters,
                ...(this.modeControl?.checked ? { mode: 'ephemeral' } : {}),
            };
            const ok = await this.run('propose', { request });
            if (!ok) {
                return;
            }
            proposed++;
        }
        if (proposed > 1) {
            this.onNotice(`Dodano ${proposed} zapytania do kolejki zgód. Zatwierdź pojedynczo lub kliknij „Zezwól wszystkim”.`);
        } else if (proposed === 1) {
            this.onNotice('Sprawdź dokładne zapytanie poniżej i wybierz Allow lub Deny.');
        }
    }

    canSearch() {
        if (this.scope === null || !this.ready || this.busy || this.continuing) {
            return false;
        }
        const queries = this.collectQueries();
        if (queries.length === 0) {
            return false;
        }
        const encoder = new TextEncoder();
        return queries.every(q => encoder.encode(q).length <= 1000);
    }
    hasContent() {
        return Boolean(
            this.state.results.length
            || this.state.sources.length
            || this.state.actions.length
            || (Array.isArray(this.state.lists) && this.state.lists.length)
        );
    }
    async clear() {
        if (!this.ready || this.busy || this.continuing || this.scope === null || !this.hasContent()) {
            return false;
        }
        this.bulkApproval = null;
        this.resume = false;
        return await this.run('clear');
    }
    updateButton() {
        this.search.disabled = !this.canSearch();
        this.query.disabled = this.scope === null || this.busy;
        for (const extraInput of this.extraInputs) {
            extraInput.disabled = this.scope === null || this.busy;
        }
        if (this.addQueryButton) {
            this.addQueryButton.disabled = this.scope === null || this.busy || this.extraInputs.length >= MAX_EXTRA_QUERIES;
        }
        if (this.modeControl) {
            this.modeControl.disabled = this.scope === null || this.busy;
        }
        this.filters?.setEnabled(this.scope === null || this.busy);
        const hasSelection = this.ready && !this.busy && !this.continuing && this.scope !== null && this.state.sources.length > 0;
        if (this.continueButton) {
            this.continueButton.disabled = !hasSelection || !this.canContinue();
            this.continueButton.setAttribute('aria-busy', String(this.continuing));
            this.continueButton.textContent = this.continuing
                ? this.continuationStage === 'ai' ? 'AI przygotowuje odpowiedź…' : 'Pobieram wybrane strony…'
                : this.continueLabel;
        }
        if (this.newPromptControl) {
            this.newPromptControl.disabled = !hasSelection || !this.canContinue();
        }
        if (this.newChatControl) {
            this.newChatControl.disabled = !hasSelection;
        }
    }

    async fetchSelectedSources() {
        if (!this.ready || this.busy || this.scope === null || !this.state.sources.length) {
            return false;
        }
        const version = this.version;
        // Approves fetching only the source URLs visible in this selection.
        const approved = new Set(this.state.sources.map(source => source.url));
        if (this.state.sources.some(source => source.page.status === 'unread')) {
            if (!await this.run('prepare', {}) || version !== this.version) {
                return false;
            }
        }
        const fetches = this.pendingFetches().filter(action => approved.has(action.request.url));
        for (const action of fetches) {
            if (version !== this.version) {
                return false;
            }
            if (!this.state.sources.some(source => source.url === action.request.url)) {
                continue;
            }
            if (!await this.run('decide', { id: action.id, allow: true }) || version !== this.version) {
                return false;
            }
        }
        return version === this.version;
    }

    async continueWithSources() {
        if (!this.ready || this.busy || this.continuing || this.scope === null || !this.state.sources.length || !this.canContinue()) {
            return;
        }
        this.continuing = true;
        this.continuationStage = 'fetch';
        this.onContinuationChange(true);
        this.resume = false;
        this.onActivity('searching');
        this.render();
        try {
            const approved = new Set(this.state.sources.map(source => source.url));
            const needsFetch = this.state.sources.some(source => source.page.status === 'unread')
                || this.pendingFetches().some(action => approved.has(action.request.url));
            if (needsFetch && !await this.fetchSelectedSources()) {
                return;
            }
            this.continuationStage = 'ai';
            this.updateButton();
            this.onActivity('done');
            await this.onContinue();
        } finally {
            this.continuing = false;
            this.continuationStage = '';
            this.onContinuationChange(false);
            this.onActivity('idle');
            this.render();
        }
    }

    async setScope(scope) {
        if (scope === this.scope) {
            return;
        }
        const version = ++this.version;
        this.scope = scope;
        this.bulkApproval = null;
        this.resume = false;
        this.ready = false;
        this.state = empty();
        this.render();
        if (scope === null) {
            return;
        }
        this.busy = true;
        this.onBusy(true);
        try {
            const state = await this.api.research('state', scope);
            if (version !== this.version) {
                return;
            }
            this.state = state;
            this.ready = true;
        } catch { if (version === this.version) this.onNotice('Nie udało się wczytać źródeł. Spróbuj ponownie przyciskiem Odśwież listę.', true); }
        finally { if (version === this.version) { this.busy = false; this.onBusy(false); this.render();
            if (this.refreshQueued) { this.refreshQueued = false; await this.refresh(); }
        } }
    }

    async refresh() {
        if (this.busy) { this.refreshQueued = true; return false; }
        if (this.scope === null) {
            return false;
        }
        const scope = this.scope;
        this.scope = null;
        await this.setScope(scope);
        return this.ready;
    }

    /** After an AI reply: a web operation requested by the model opens the consent view like a manual search. */
    async refreshAfterReply() {
        const ready = await this.refresh();
        if (ready && this.state.actions.some(action => action.status === 'pending')) {
            this.onNotice('AI prosi o zgodę — szczegóły w panelu źródeł.');
        }
        return ready;
    }

    async run(operation, payload) {
        if (this.busy || this.scope === null) {
            return false;
        }
        const scope = this.scope, version = this.version;
        this.busy = true;
        this.onBusy(true);
        this.render();
        try {
            const state = await this.api.research(operation, scope, payload);
            if (version !== this.version) {
                return false;
            }
            this.state = state;
            this.ready = true;
            return true;
        } catch (error) {
            const detail = typeof error?.message === 'string' && error.message.trim() !== ''
                ? ` (${error.message.trim()})`
                : '';
            this.onNotice(`Operacja źródeł nie powiodła się${detail}. Odśwież listę przed ponowną decyzją; niczego nie ponawiam automatycznie.`, true);
            this.resume = false;
            return false;
        } finally {
            if (version === this.version) { this.busy = false; this.onBusy(false); this.render();
                if (this.refreshQueued) { this.refreshQueued = false; await this.refresh(); }
            }
        }
    }

    async beforeSend() {
        if (!this.ready || this.busy) {
            return false;
        }
        if (this.state.sources.some(source => source.page.status === 'unread')) {
            this.resume = true;
            if (!await this.run('prepare', {})) { this.resume = false; return false; }
        }
        const waiting = this.state.actions.some(action => ['pending', 'running'].includes(action.status));
        if (waiting) {
            this.onNotice('Wybierz Allow lub Deny przy oczekujących operacjach. Sam checkbox nie zezwala na pobranie strony.');
        }
        return !waiting;
    }

    async decide(action, allow) {
        if (this.busy) {
            return;
        }
        this.onActivity(allow ? 'searching' : 'idle');
        const ok = await this.run('decide', { id: action.id, allow });
        this.onActivity(ok && allow ? this.state.actions.find(item => item.id === action.id)?.status === 'failed' ? 'error' : 'done' : 'idle');
        if (!ok) {
            return;
        }
        const failed = this.state.actions.find(item => item.id === action.id)?.status === 'failed';
        const waiting = this.state.actions.some(item => ['pending', 'running'].includes(item.status));
        if (failed && action.request.kind === 'search') {
            this.onNotice('Wyszukiwanie nie powiodło się. Sprawdź stan poniżej; ponowienie wymaga nowej zgody.', true);
            return;
        }
        if (this.resume && !waiting) {
            this.resume = false;
            await this.onResume();
            return;
        }
        // A decision on an AI-requested operation answers the pending question automatically
        // once no selected sources remain unread; search results wait for explicit Continue.
        const hasUnread = this.state.sources.some(source => source.page?.status === 'unread');
        if (action.origin === 'ai' && !waiting && !hasUnread) {
            if (failed) {
                this.onNotice('Nie udało się pobrać strony. Odpowiedź powstanie z pozostałych źródeł.');
            }
            await this.onAgent(allow);
            return;
        }
        if (failed) {
            this.onNotice('Nie udało się pobrać strony. Ponowienie pobrania wymaga nowej zgody.');
            return;
        }
        if (allow && action.request.kind === 'search') {
            this.onNotice(this.state.results.length ? 'Wyniki zaznaczone domyślnie (limit 20). Odznacz niepotrzebne.' : 'Brak użytecznych wyników. Sprawdź stan operacji poniżej.');
            return;
        }
        if (!allow) {
            this.onNotice('Odmowa zapisana. Operacja WWW nie została wykonana.');
        }
    }

    pendingFetches() {
        const selected = new Set(this.state.sources.map(source => source.url));
        return this.state.actions.filter(action => action.status === 'pending' && action.request.kind === 'fetch' && selected.has(action.request.url));
    }

    pendingSearches() {
        return this.state.actions.filter(action => action.status === 'pending' && action.request.kind === 'search');
    }

    async decideAllSearches(allow) {
        if (this.busy) {
            return;
        }
        const searches = this.pendingSearches();
        if (searches.length === 0) {
            return;
        }
        const version = this.version;
        this.onActivity(allow ? 'searching' : 'idle');
        let failures = 0;
        for (const action of searches) {
            if (version !== this.version) {
                return;
            }
            if (!this.pendingSearches().some(item => item.id === action.id)) {
                continue;
            }
            const ok = await this.run('decide', { id: action.id, allow });
            if (!ok) {
                this.onActivity('error');
                return;
            }
            if (allow && this.state.actions.find(item => item.id === action.id)?.status === 'failed') {
                failures++;
            }
        }
        this.onActivity(allow ? (failures === searches.length ? 'error' : 'done') : 'idle');
        if (!allow) {
            this.onNotice('Odrzucono wszystkie oczekujące wyszukiwania WWW.');
            return;
        }
        if (failures > 0) {
            this.onNotice(`Zakończono wyszukiwanie (błędy: ${failures}/${searches.length}). Sprawdź listy poniżej.`);
            return;
        }
        this.onNotice('Wszystkie wyszukiwania zakończone — wyniki są w osobnych listach poniżej (limit 20 źródeł).');
    }

    async fetchAll() {
        if (this.busy || !this.bulkApproval) {
            return;
        }
        const approved = this.bulkApproval, version = this.version;
        this.bulkApproval = null;
        this.onActivity('searching');
        let failures = 0;
        for (const action of approved) {
            if (version !== this.version) {
                return;
            }
            if (!this.pendingFetches().some(item => item.id === action.id && item.request.url === action.request.url)) {
                continue;
            }
            if (!await this.run('decide', { id: action.id, allow: true })) {
                this.resume = false;
                this.onActivity('error');
                this.onNotice('Nie można potwierdzić stanu operacji. Odśwież listę przed kontynuacją.', true);
                return;
            }
            if (this.state.actions.find(item => item.id === action.id)?.status === 'failed') {
                failures++;
            }
        }
        this.onActivity('done');
        if (failures) {
            this.onNotice(`Nie udało się pobrać ${failures} stron. Opracowanie może korzystać z pozostałych przeczytanych źródeł.`);
        }
        if (this.resume && !this.state.actions.some(item => ['pending', 'running'].includes(item.status))) {
            this.resume = false;
            await this.onResume();
        }
    }

    render() {
        this.updateButton();
        const lists = Array.isArray(this.state.lists) ? this.state.lists : [];
        const pending = this.state.actions.filter(action => action.status === 'pending' && !(this.continuing && action.request.kind === 'fetch' && this.state.sources.some(source => source.url === action.request.url)));
        const approvalOnly = pending.length > 0 && !this.state.sources.length && !this.state.results.length && !lists.length;
        this.summary.textContent = approvalOnly ? 'Zgoda WWW · ASK' : `Źródła (${this.state.sources.length}/20)`;
        this.body.replaceChildren();
        this.continueButton = this.continueControl;
        this.updateButton();
        const refresh = node('button', 'Odśwież listę', 'btn btn-sm research-toolbar-btn');
        refresh.type = 'button'; refresh.disabled = this.busy || this.scope === null;
        refresh.addEventListener('click', () => this.refresh());
        this.body.append(refresh);
        const clear = node('button', 'Usuń wszystkie', 'btn btn-sm research-toolbar-btn');
        clear.type = 'button';
        clear.id = 'research-clear-modal';
        clear.disabled = !this.ready || this.busy || this.continuing || this.scope === null || !this.hasContent();
        clear.addEventListener('click', () => {
            void this.clear();
        });
        this.body.append(clear);
        if (!this.ready) {
            this.body.append(node('p', this.busy ? 'Wczytywanie źródeł…' : 'Zaloguj się, aby zbierać źródła.'));
        }
        if (this.state.sources.length) {
            const button = this.continueControl || node('button', this.continueLabel, 'btn btn-silver btn-sm');
            button.type = 'button';
            if (!this.continueControl) {
                button.addEventListener('click', () => this.continueWithSources());
                this.body.append(button);
                this.body.append(node('p', 'Kliknięcie pobiera zaznaczone strony i przekazuje je AI.'));
            }
            this.continueButton = button;
            this.updateButton();
        }
        const pendingSearches = pending.filter(action => action.request.kind === 'search');
        if (pendingSearches.length >= 2) {
            const bulkRow = node('div', undefined, 'research-approve-all');
            const allowAllBtn = node('button', `Zezwól wszystkim (${pendingSearches.length})`, 'btn btn-silver btn-sm');
            allowAllBtn.type = 'button';
            allowAllBtn.disabled = this.busy;
            allowAllBtn.addEventListener('click', () => {
                void this.decideAllSearches(true);
            });
            const denyAllBtn = node('button', 'Odmów wszystkim', 'btn btn-sm');
            denyAllBtn.type = 'button';
            denyAllBtn.disabled = this.busy;
            denyAllBtn.addEventListener('click', () => {
                void this.decideAllSearches(false);
            });
            bulkRow.append(allowAllBtn, denyAllBtn);
            this.body.append(bulkRow);
        }
        pending.forEach(action => {
            const card = node('section', undefined, 'research-permission');
            const request = action.request;
            card.append(node('strong', `${action.origin === 'ai' ? 'AI prosi o zgodę' : 'Zgoda'}: ${request.kind === 'search' ? 'wyszukanie WWW' : 'pobranie strony'}`));
            card.append(node('p', request.query || request.url, 'research-address'));
            const filterSummary = request.kind === 'search' ? describeSearchFilters(request) : '';
            if (filterSummary) {
                card.append(node('p', filterSummary, 'research-address'));
            }
            card.append(node('p', request.kind === 'search'
                ? 'Zapytanie trafi do wyszukiwarki; wyniki pojawią się tutaj.'
                : 'Jedno żądanie GET bez Twoich cookies.'));
            for (const [allow, label] of [[true, 'Allow — zezwól'], [false, 'Deny — odmów']]) {
                const button = node('button', label, 'btn btn-sm'); button.type = 'button'; button.disabled = this.busy;
                button.addEventListener('click', () => this.decide(action, allow)); card.append(button);
            }
            this.body.append(card);
        });
        this.state.actions.filter(action => ['failed', 'running'].includes(action.status)).slice(-3).forEach(action => {
            this.body.append(node('p', `${action.status === 'failed' ? 'Nie udało się wykonać operacji' : 'Operacja w toku — nie ponawiaj decyzji'}: ${action.request.query || action.request.url}${action.reason ? ' (' + fetchReasonText(action.reason) + ')' : ''}`, 'research-address'));
        });
        if (lists.length) {
            this.body.append(node('h3', 'Listy wyszukiwań'));
            const listedIds = new Set();
            lists.forEach(list => {
                (list.items || []).forEach(item => listedIds.add(item.id));
                this.body.append(this.listNode(list));
            });
            const standaloneSources = this.state.sources.filter(source => !listedIds.has(source.id));
            if (standaloneSources.length) {
                this.body.append(node('h3', 'Pozostałe źródła'));
                standaloneSources.forEach(source => this.body.append(this.earlierSourceNode(source)));
            }
        } else {
            if (this.state.results.length) {
                this.body.append(node('h3', 'Wyniki ostatniego udanego wyszukiwania'));
                this.state.results.forEach(source => this.body.append(this.resultNode(source)));
            }
            const earlierSources = this.state.sources.filter(source => !this.state.results.some(result => result.id === source.id));
            if (earlierSources.length) {
                this.body.append(node('h3', 'Źródła z wcześniejszych wyszukiwań'));
            }
            if (!this.state.sources.length && !approvalOnly) {
                this.body.append(node('p', 'Nowe wyniki będą domyślnie zaznaczone. Wybór pozostaje na liście podczas kolejnych wyszukiwań.'));
            }
            earlierSources.forEach(source => this.body.append(this.earlierSourceNode(source)));
        }
        this.onState(this.state);
    }

    listNode(list) {
        const card = node('section', undefined, 'research-list');
        const head = node('div', undefined, 'research-list-head');
        const toggle = node('label', undefined, 'research-list-toggle');
        const checkbox = node('input');
        checkbox.type = 'checkbox';
        checkbox.checked = Boolean(list.selected);
        checkbox.disabled = this.busy || this.continuing;
        checkbox.setAttribute('aria-label', `Dołącz listę: ${list.query || list.id}`);
        checkbox.addEventListener('change', () => this.run('select', { list_id: list.id, selected: checkbox.checked }));
        const isEphemeral = list.mode === 'ephemeral' && !list.saved;
        toggle.append(
            checkbox,
            node('strong', list.query || 'Wyszukiwanie'),
            node('span', isEphemeral ? 'Doraźna' : 'Zapisana', 'research-list-badge')
        );
        const actions = node('div', undefined, 'research-list-actions');
        if (isEphemeral) {
            const save = node('button', 'Zapisz / Utrwal', 'btn btn-sm');
            save.type = 'button';
            save.disabled = this.busy || this.continuing;
            save.addEventListener('click', () => this.run('select', { list_id: list.id, saved: true }));
            actions.append(save);
        }
        const trash = node('button', '🗑 Usuń', 'btn btn-sm research-list-trash');
        trash.type = 'button';
        trash.disabled = this.busy || this.continuing;
        trash.title = 'Usuń listę wyszukiwania';
        trash.setAttribute('aria-label', `Usuń listę: ${list.query || list.id}`);
        trash.addEventListener('click', () => this.run('select', { list_id: list.id, delete: true }));
        actions.append(trash);
        head.append(toggle, actions);
        card.append(head);
        (list.items || []).forEach(item => card.append(this.resultNode(item)));
        return card;
    }

    earlierSourceNode(source) {
        const row = node('div', undefined, 'research-source');
        const link = node('a', source.title || source.url);
        link.href = source.url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        const labels = {
            unread: 'Czeka na zgodę i pobranie',
            loaded: source.page.truncated ? 'Tekst pobrany (skrócony)' : 'Tekst pobrany',
            denied: 'Odmowa — nie przeczytano',
            failed: withReason('Nie udało się pobrać', source.page.reason),
        };
        row.append(link, node('small', labels[source.page.status] || 'Nie przeczytano'));
        if (['denied', 'failed'].includes(source.page.status)) {
            const retry = node('button', 'Poproś ponownie o pobranie…', 'btn btn-sm');
            retry.type = 'button';
            retry.disabled = this.busy || this.continuing;
            retry.addEventListener('click', () => this.run('propose', { request: { kind: 'fetch', url: source.url } }));
            row.append(retry);
        }
        const remove = node('button', 'Usuń z listy', 'btn btn-sm');
        remove.type = 'button';
        remove.disabled = this.busy || this.continuing;
        remove.addEventListener('click', () => this.run('select', { id: source.id, selected: false }));
        row.append(remove);
        return row;
    }

    resultNode(source) {
        const row = node('label', undefined, 'research-result');
        const checkbox = node('input'); checkbox.type = 'checkbox'; checkbox.checked = this.state.sources.some(item => item.id === source.id); checkbox.disabled = this.busy || this.continuing;
        checkbox.setAttribute('aria-label', `Dodaj źródło: ${source.title || source.url}`);
        checkbox.addEventListener('change', () => this.run('select', { id: source.id, selected: checkbox.checked }));
        const text = node('span'); text.append(node('strong', source.title || source.url), node('small', source.url), node('span', source.snippet));
        const selected = this.state.sources.find(item => item.id === source.id);
        if (selected) {
            text.append(node('small', selected.page.status === 'loaded' ? 'Treść pobrana i zachowana' : selected.page.status === 'failed' ? withReason('Pobranie nie powiodło się', selected.page.reason) : 'Wybrane do opracowania'));
        }
        row.append(checkbox, text); return row;
    }
}

/** Continue the visible research task without requiring a manually typed follow-up. */
export async function continueResearch(controller, enableResearch, sendDraft) {
    enableResearch();
    if (!controller.state.draft.trim()) {
        controller.setDraft(controller.state.messages.some(message => message.role === 'user')
            ? 'Kontynuuj poprzednie zadanie na podstawie wybranych źródeł.'
            : 'Opracuj wybrane źródła, podsumuj najważniejsze informacje i podaj odnośniki.');
    }
    await sendDraft();
}
