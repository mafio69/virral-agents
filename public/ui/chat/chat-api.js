const AI_ERRORS = {
    provider_timeout: 'Model przekroczył limit czasu odpowiedzi. Możesz ponowić po zakończeniu poprzedniej próby.',
    catalogue_unavailable: 'Przepraszamy, nie udało się pobrać katalogu modeli. Pracujemy nad przywróceniem pełnej dostępności — spróbuj ponownie za chwilę.',
    missing_configuration: 'Przepraszamy, wybrany dostawca AI jest obecnie niedostępny. Pracujemy nad jak najszybszym usunięciem problemu.',
    provider_auth: 'Przepraszamy, połączenie z dostawcą AI jest obecnie niedostępne. Pracujemy nad jak najszybszym usunięciem problemu.',
    model_unavailable: 'Wybrany model nie jest obecnie dostępny. Rozpocznij nową rozmowę z dostępnym modelem.',
    provider_limit: 'Dostawca AI zgłasza chwilowy limit zapytań. Spróbuj ponownie za chwilę.',
    connection_failed: 'Przepraszamy, nie udało się połączyć z dostawcą AI. Pracujemy nad jak najszybszym usunięciem problemu — spróbuj ponownie za chwilę.',
    invalid_response: 'Przepraszamy, dostawca AI nie zwrócił poprawnej odpowiedzi. Spróbuj ponownie za chwilę.',
    output_limit: 'Model osiągnął limit długości odpowiedzi (output_limit). Poproś o krótsze podsumowanie albo podziel zadanie na etapy.',
    content_blocked: 'Dostawca AI zablokował odpowiedź ze względów bezpieczeństwa treści.',
    provider_bad_request: 'Dostawca AI odrzucił żądanie (błąd formatu zapytania). Spróbuj rozpocząć nową rozmowę lub zmienić model.',
};
export function aiFailureMessage(error) {
    return Object.hasOwn(AI_ERRORS, error?.reason) ? AI_ERRORS[error.reason] : '';
}

export class ChatApiError extends Error {
    constructor(message, status = 0, reason = '') {
        super(message);
        this.name = 'ChatApiError';
        this.status = status;
        this.reason = reason;
    }
}

/**
 * Transport for the existing Slim chat endpoints.
 * Credentials are supplied by the application; this module never logs them.
 */
export class ChatApi {
    constructor({ fetcher = (...args) => globalThis.fetch(...args), getSession = () => '', baseUrl = '/api' } = {}) {
        this.fetcher = fetcher;
        this.getSession = getSession;
        this.baseUrl = baseUrl;
    }

    async request(method, path, payload) {
        const headers = { Accept: 'application/json' };
        const session = this.getSession();
        if (session) {
            headers.Authorization = 'Bearer ' + session;
        }
        if (payload !== undefined) {
            headers['Content-Type'] = 'application/json';
        }

        let response;
        try {
            response = await this.fetcher(this.baseUrl + path, {
                method,
                headers,
                credentials: 'same-origin',
                ...(payload !== undefined ? { body: JSON.stringify(payload) } : {}),
            });
        } catch {
            throw new ChatApiError('Nie udało się połączyć z aplikacją.', 0, 'app_unreachable');
        }

        if (!response.ok) {
            const message = response.status === 401
                ? 'Zaloguj się, aby korzystać z czatu.'
                : 'Aplikacja nie mogła wykonać tej operacji.';
            // Error bodies can contain provider diagnostics; never expose them in the UI.
            const reason = response.headers?.get?.('X-AI-Error') || (response.status === 504 ? 'provider_timeout' : '');
            throw new ChatApiError(aiFailureMessage({ reason }) || message, response.status, reason);
        }

        try {
            return await response.json();
        } catch {
            throw new ChatApiError('Aplikacja zwróciła nieprawidłową odpowiedź.', response.status, 'invalid_app_response');
        }
    }

    async listChats(mode = '') {
        const suffix = mode === 'chat' || mode === 'agent' ? '?mode=' + encodeURIComponent(mode) : '';
        const chats = await this.request('GET', '/chats' + suffix);
        if (!Array.isArray(chats)) {
            throw new ChatApiError('Nieprawidłowa lista rozmów.');
        }
        return chats;
    }

    async listConnections(mode = '') {
        const suffix = mode === 'agent' ? '?mode=agent' : '';
        const connections = await this.request('GET', '/ai-connections' + suffix);
        if (!Array.isArray(connections)) {
            throw new ChatApiError('Nieprawidłowa lista połączeń.');
        }
        return connections;
    }

    async listModels(connection) {
        const models = await this.request('GET', '/ai-models' + (connection ? '?connection=' + encodeURIComponent(connection) : ''));
        if (!Array.isArray(models)) {
            throw new ChatApiError('Nieprawidłowa lista modeli.');
        }
        return models;
    }

    async getChat(id) {
        const chat = await this.request('GET', '/chats/' + this.chatId(id));
        if (!chat || !Number.isInteger(chat.id) || !Array.isArray(chat.messages)) {
            throw new ChatApiError('Nieprawidłowa odpowiedź rozmowy.');
        }
        return chat;
    }

    async createChat({ title, model, mode } = {}) {
        const chat = await this.request('POST', '/chats', {
            title,
            ...(model ? { model } : {}),
            ...(mode === 'agent' ? { mode: 'agent' } : {}),
        });
        if (!chat || !Number.isInteger(chat.id)) {
            throw new ChatApiError('Nie udało się utworzyć rozmowy.');
        }
        return chat;
    }

    async sendMessage(id, content, images = [], search = null, research = false) {
        const messages = await this.request('POST', '/chats/' + this.chatId(id) + '/messages', { content, ...(images.length ? { images } : {}), ...(search ? { search } : {}), ...(research ? { research: true } : {}) });
        if (!Array.isArray(messages) || messages.length !== 2
            || messages[0]?.role !== 'user' || messages[1]?.role !== 'assistant'
            || messages.some(message => !Number.isInteger(message.id) || typeof message.content !== 'string')) {
            throw new ChatApiError('Nieprawidłowa odpowiedź modelu.', 0, 'invalid_app_response');
        }
        return messages;
    }

    async retryMessage(chatId, messageId) {
        const messages = await this.request('POST', '/chats/' + this.chatId(chatId) + '/messages/' + this.chatId(messageId) + '/retry', {});
        if (!Array.isArray(messages) || messages.length !== 2 || messages[0]?.role !== 'user'
            || messages[0]?.id !== messageId || messages[1]?.role !== 'assistant'
            || messages.some(message => !Number.isInteger(message.id) || typeof message.content !== 'string')) {
            throw new ChatApiError('Nieprawidłowa odpowiedź ponowienia.', 0, 'invalid_app_response');
        }
        return messages;
    }

    async continueMessage(chatId, messageId) {
        const reply = await this.request('POST', '/chats/' + this.chatId(chatId) + '/messages/' + this.chatId(messageId) + '/continue', {});
        if (!reply || reply.role !== 'assistant' || !Number.isInteger(reply.id) || typeof reply.content !== 'string') {
            throw new ChatApiError('Nieprawidłowa odpowiedź kontynuacji.', 0, 'invalid_app_response');
        }
        return reply;
    }

    chatId(id) {
        if (!Number.isInteger(id) || id <= 0) {
            throw new ChatApiError('Nieprawidłowa rozmowa.');
        }
        return id;
    }

    async research(operation, scope, payload) {
        if (!Number.isInteger(scope) || scope < 0) {
            throw new ChatApiError('Nieprawidłowe badanie.');
        }
        const routes = { state: ['GET', ''], propose: ['POST', '/actions'], decide: ['POST', '/decisions'], select: ['PUT', '/sources'], prepare: ['POST', '/prepare'], clear: ['DELETE', ''], copyToDraft: ['POST', '/new-chat'] };
        const route = routes[operation];
        if (!route) {
            throw new ChatApiError('Nieznana operacja badania.');
        }
        const data = await this.request(route[0], '/research' + route[1] + '?chat_id=' + scope, payload);
        if (!data || !Array.isArray(data.results) || !Array.isArray(data.sources) || !Array.isArray(data.actions)) {
            throw new ChatApiError('Nieprawidłowy stan źródeł.');
        }
        return data;
    }

    async decideAgentApproval(approvalId, decision) {
        const id = this.chatId(approvalId);
        const data = await this.request('POST', '/agent/approvals/' + id + '/decision', { decision });
        if (!data || !data.message || typeof data.message.content !== 'string') {
            throw new ChatApiError('Nieprawidłowa odpowiedź decyzji agenta.', 0, 'invalid_app_response');
        }
        return data;
    }

    async getAgentAudit(limit = 50) {
        const safeLimit = Number.isInteger(limit) && limit > 0 ? Math.min(limit, 100) : 50;
        const data = await this.request('GET', '/agent/audit?limit=' + safeLimit);
        if (!data || !Array.isArray(data.entries)) {
            throw new ChatApiError('Nieprawidłowy dziennik akcji agenta.', 0, 'invalid_app_response');
        }
        return data.entries;
    }

    async getAgentResources() {
        const data = await this.request('GET', '/agent/resources');
        if (!data || typeof data.tokens_today !== 'number' || !Array.isArray(data.tools)) {
            throw new ChatApiError('Nieprawidłowe dane zasobów agenta.', 0, 'invalid_app_response');
        }
        return data;
    }

    async addExtraAgentTokens() {
        const data = await this.request('POST', '/agent/budget/add', {});
        if (!data || typeof data.daily_token_budget !== 'number' || !Array.isArray(data.tools)) {
            throw new ChatApiError('Nieprawidłowa odpowiedź zwiększenia limitu tokenów.', 0, 'invalid_app_response');
        }
        return data;
    }

    async getAgentMemory() {
        const data = await this.request('GET', '/agent/memory');
        if (!data || !Array.isArray(data.items)) {
            throw new ChatApiError('Nieprawidłowa lista pamięci agenta.', 0, 'invalid_app_response');
        }
        return data.items;
    }

    async createAgentMemory({ category, title, content }) {
        const data = await this.request('POST', '/agent/memory', { category, title, content });
        if (!data || !data.item || !Number.isInteger(data.item.id)) {
            throw new ChatApiError('Nieprawidłowa odpowiedź zapisu pamięci.', 0, 'invalid_app_response');
        }
        return data.item;
    }

    async updateAgentMemory(id, { category, title, content }) {
        const memoryId = this.chatId(id);
        const data = await this.request('PUT', '/agent/memory/' + memoryId, { category, title, content });
        if (!data || !data.item || !Number.isInteger(data.item.id)) {
            throw new ChatApiError('Nieprawidłowa odpowiedź aktualizacji pamięci.', 0, 'invalid_app_response');
        }
        return data.item;
    }

    async deleteAgentMemory(id) {
        const memoryId = this.chatId(id);
        await this.request('DELETE', '/agent/memory/' + memoryId);
        return true;
    }
}
