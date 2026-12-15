import { aiFailureMessage } from './chat-api.js?v=20261215-audit-e4';
import { isInlineImage } from './chat-images.js?v=20261013-6';

function deliveryFailureDetail(error) {
    if (error?.reason === 'invalid_app_response') {
        return ' Aplikacja zwróciła odpowiedź w nieoczekiwanym formacie.';
    }
    if (error?.status === 400 || error?.status === 422) {
        return ' Wiadomość nie spełnia wymagań (np. jest za długa lub brak wymaganych pól).';
    }
    if (error?.status >= 500) {
        return ' Przepraszamy, wystąpił chwilowy problem po naszej stronie — pracujemy nad jego jak najszybszym usunięciem.';
    }
    return ' Błąd połączenia z aplikacją.';
}

const DELIVERY_POLL_DELAYS_MS = [2500, 4000, 6000];

/**
 * Conversation state independent of the graphic design and the HTTP transport.
 * The view subscribes to updates and calls these methods for user actions.
 */
export class ChatController {
    constructor(api, onChange = () => {}, preferences = { read: () => ({ connection: '', models: {} }), save: () => {} }, initialConnections = [], chatMode = '') {
        this.api = api;
        this.preferences = preferences;
        this.chatMode = chatMode === 'chat' || chatMode === 'agent' ? chatMode : '';
        this.modelsVersion = 0;
        this.onChange = onChange;
        this.selectionVersion = 0;
        this.uncertainDelivery = null;
        this.pollTimer = null;
        this.pollAttempt = 0;
        this.pollDelaysMs = DELIVERY_POLL_DELAYS_MS;
        this.pollingDelivery = false;
        this.state = {
            chats: [], models: [], connections: initialConnections, selectedConnection: this.preferredConnection(initialConnections)?.id || '', modelsLoading: false, activeChat: null, messages: [], draft: '', images: [], textAttachment: null,
            selectedModel: '', authenticated: null, loading: false, busy: false,
            pendingMessage: null, retryMessageId: null, error: '', notice: '', deliveryUncertain: false, searchActivity: 'idle',
        };
    }

    preferredConnection(connections) {
        const remembered = this.preferences.read().connection;
        return connections.find(item => item.id === remembered)
            || connections.find(item => item.id === 'google') || connections[0];
    }

    update(changes) {
        this.state = { ...this.state, ...changes };
        this.onChange(this.state);
    }

    async load() {
        this.update({ loading: true, error: '' });
        const chats = (this.chatMode ? this.api.listChats(this.chatMode) : this.api.listChats()).then(items => {
            this.update({ chats: items, authenticated: true, loading: false });
        }).catch(error => {
            this.update({
                authenticated: error.status === 401 ? false : null,
                loading: false,
                error: error.status === 401 ? '' : 'Nie udało się wczytać historii rozmów.',
            });
        });
        const connections = (this.chatMode === 'agent' ? this.api.listConnections('agent') : this.api.listConnections()).then(async items => {
            const prepared = items.filter(item => typeof item.id === 'string' && typeof item.name === 'string');
            this.update({ connections: prepared });
            const selected = this.preferredConnection(prepared);
            if (selected) {
                await this.selectConnection(selected.id);
            }
            else {
                this.update({ notice: 'Brak przygotowanych połączeń AI.' });
            }
        }).catch(async () => {
            const selected = this.preferredConnection(this.state.connections);
            if (selected) {
                await this.selectConnection(selected.id);
            }
            else {
                this.update({ notice: 'Nie udało się pobrać połączeń AI. Odśwież stronę.' });
            }
        });
        await Promise.all([chats, connections]);
    }

    async selectConnection(connection, { forHistory = false } = {}) {
        if (this.state.busy || (this.state.activeChat && !forHistory)
            || !this.state.connections.some(item => item.id === connection)) {
            return false;
        }
        const version = ++this.modelsVersion;
        const remembered = this.preferences.read().models[connection];
        this.update({ selectedConnection: connection, models: [], selectedModel: forHistory ? this.state.activeChat.model : '',
            modelsLoading: true, images: forHistory ? this.state.images : [], notice: '' });
        try {
            const items = await this.api.listModels(connection);
            if (version !== this.modelsVersion) {
                return false;
            }
            const models = items.filter(item => typeof item.id === 'string' && item.id !== '');
            // Self-updating aliases keep the default model usable; catalog order starts with deprecated names.
            const defaultModel = models.find(item => /-flash-latest$/.test(item.id))?.id || models[0]?.id || '';
            const selected = forHistory ? this.state.activeChat?.model
                : models.find(item => item.id === remembered)?.id || defaultModel;
            this.update({ models, selectedModel: selected || '', modelsLoading: false,
                notice: models.length ? models.every(item => item.configured === false) ? 'Katalog pobrany. Aby rozmawiać, skonfiguruj dostęp do wybranego dostawcy.' : '' : 'To połączenie nie ma skonfigurowanych modeli.' });
            // Only an explicit user choice is remembered; auto-defaults (e.g. a deprecated
            // catalog entry) must never overwrite a working preference.
            if (!forHistory && remembered && selected === remembered) {
                this.preferences.save(connection, selected);
            }
            return true;
        } catch (error) {
            if (version !== this.modelsVersion) {
                return false;
            }
            this.update({ modelsLoading: false, notice: aiFailureMessage(error) || 'Nie udało się pobrać modeli tego połączenia. Wybierz połączenie ponownie.' });
            return false;
        }
    }

    setDraft(draft) {
        if (!this.state.busy) {
            this.update({ draft });
        }
    }

    canAttachImage() {
        const id = this.state.activeChat?.model || this.state.selectedModel || this.state.models.find(model => model.is_default)?.id;
        return this.state.models.some(model => model.id === id && model.supports_images === true);
    }

    setImage(image) {
        if (this.state.busy || this.state.loading || this.state.deliveryUncertain
            || this.state.authenticated !== true || !this.canAttachImage() || !isInlineImage(image)) {
            return false;
        }
        this.update({ images: [image], error: '' });
        return true;
    }

    removeImage() {
        if (!this.state.busy && !this.state.deliveryUncertain) {
            this.update({ images: [] });
        }
    }

    setTextAttachment(attachment) {
        if (this.state.busy || this.state.loading || this.state.deliveryUncertain
            || this.state.authenticated !== true || !attachment
            || typeof attachment.name !== 'string' || typeof attachment.content !== 'string') {
            return false;
        }
        const name = attachment.name.trim();
        const content = attachment.content;
        if (!name || !content.trim() || content.includes('\0')
            || content.length > 12000 || new TextEncoder().encode(content).length > 12000) {
            return false;
        }
        this.update({ textAttachment: { name, content }, error: '' });
        return true;
    }

    removeTextAttachment() {
        if (!this.state.busy && !this.state.deliveryUncertain) {
            this.update({ textAttachment: null });
        }
    }

    selectModel(model) {
        if (!this.state.activeChat && !this.state.busy && !this.state.modelsLoading
            && this.state.models.some(item => item.id === model)) {
            this.update({ selectedModel: model, images: [], error: '' });
            this.preferences.save(this.state.selectedConnection, model);
        }
    }

    clearDeliveryPoll() {
        if (this.pollTimer !== null) {
            clearTimeout(this.pollTimer);
            this.pollTimer = null;
        }
        this.pollAttempt = 0;
    }

    scheduleDeliveryPoll() {
        if (this.pollTimer !== null || !this.uncertainDelivery || !this.state.activeChat) {
            return;
        }
        const delays = Array.isArray(this.pollDelaysMs) && this.pollDelaysMs.length > 0
            ? this.pollDelaysMs
            : DELIVERY_POLL_DELAYS_MS;
        const delay = delays[Math.min(this.pollAttempt, delays.length - 1)];
        this.pollAttempt++;
        const version = this.selectionVersion;
        const timer = setTimeout(() => {
            this.pollTimer = null;
            if (version !== this.selectionVersion || !this.uncertainDelivery || !this.state.activeChat || this.state.busy || this.pollingDelivery) {
                return;
            }
            void this.pollDeliveryNow();
        }, delay);
        if (typeof timer?.unref === 'function') {
            timer.unref();
        }
        this.pollTimer = timer;
    }

    async pollDeliveryNow() {
        if (!this.uncertainDelivery || !this.state.activeChat || this.state.busy || this.pollingDelivery) {
            return false;
        }
        this.pollingDelivery = true;
        try {
            return await this.reconcileDelivery();
        } finally {
            this.pollingDelivery = false;
        }
    }

    newChat() {
        if (this.state.busy) {
            return false;
        }
        this.selectionVersion++;
        this.clearDeliveryPoll();
        this.uncertainDelivery = null;
        this.update({
            activeChat: null, messages: [], draft: '', images: [], textAttachment: null, loading: false, searchActivity: 'idle',
            pendingMessage: null, retryMessageId: null, error: '', notice: '', deliveryUncertain: false,
        });
        const connection = this.preferredConnection(this.state.connections)?.id;
        if (connection) {
            void this.selectConnection(connection);
        }
        return true;
    }

    async openChat(id) {
        if (this.state.busy || this.state.authenticated !== true) {
            return false;
        }
        const version = ++this.selectionVersion;
        this.clearDeliveryPoll();
        this.update({ loading: true, error: '' });
        try {
            const chat = await this.api.getChat(id);
            if (version !== this.selectionVersion) {
                return false;
            }
            const last = chat.messages.at(-1);
            const running = last?.role === 'user' && last.reply_status === 'running';
            this.uncertainDelivery = running ? { content: last.content, images: last.images || [], previousIds: new Set(chat.messages.slice(0, -1).map(message => message.id)) } : null;
            this.update({
                activeChat: chat, messages: chat.messages, selectedModel: chat.model || '',
                draft: '', images: [], textAttachment: null, loading: false, deliveryUncertain: running, retryMessageId: this.retryableMessage(chat.messages),
                notice: running ? 'Serwer kończy przygotowywać odpowiedź — odbieram wynik…' : '', searchActivity: 'idle',
            });
            if (running) {
                this.scheduleDeliveryPoll();
            }
            const namespace = chat.model?.split(':', 1)[0];
            const connection = namespace === 'db' ? 'zai'
                : this.state.connections.some(item => item.id === namespace) ? namespace : 'ovh';
            await this.selectConnection(connection, { forHistory: true });
            return true;
        } catch (error) {
            if (version !== this.selectionVersion) {
                return false;
            }
            this.update({
                loading: false,
                authenticated: error.status === 401 ? false : this.state.authenticated,
                error: error.status === 401 ? '' : 'Nie udało się otworzyć rozmowy.',
            });
            return false;
        }
    }

    async send(search = null, research = false) {
        const draftText = this.state.draft.trim();
        const attachment = this.state.textAttachment;
        const attachmentBlock = attachment
            ? `Załączony plik: ${attachment.name}\n\`\`\`\n${attachment.content}\n\`\`\``
            : '';
        const composed = [draftText, attachmentBlock].filter(Boolean).join('\n\n');
        const content = composed
            || (search?.approved === true && typeof search.query === 'string' ? search.query.trim() : '');
        const images = this.state.images;
        if ((!content && !images.length) || this.state.busy || this.state.loading
            || this.state.deliveryUncertain || this.state.authenticated !== true || this.state.modelsLoading) {
            return false;
        }

        if (content.length > 16000 || new TextEncoder().encode(content).length > 16000) {
            this.update({ error: 'Wiadomość jest za długa (maksymalnie 16 000 znaków).' });
            return false;
        }
        if (!this.state.activeChat && !this.state.selectedModel) {
            this.update({ error: 'Wybierz połączenie z dostępnym modelem.' });
            return false;
        }
        if (images.length && !this.canAttachImage()) {
            this.update({ error: 'Wybierz model obsługujący obrazy.' });
            return false;
        }
        const previousIds = new Set(this.state.messages.map(message => message.id));
        let messageRequestStarted = false;
        this.update({ busy: true, error: '', notice: '', retryMessageId: null, pendingMessage: { role: 'user', content, images }, searchActivity: search ? 'searching' : 'idle' });
        try {
            if (!this.state.activeChat) {
                const titleSource = draftText || attachment?.name || content || 'Analiza obrazu';
                const title = Array.from(titleSource.split(/\r?\n/, 1)[0]).slice(0, 72).join('');
                const chat = await this.api.createChat({
                    title,
                    model: this.state.selectedModel,
                    ...(this.chatMode === 'agent' ? { mode: 'agent' } : {}),
                });
                this.update({
                    activeChat: chat,
                    selectedModel: chat.model || this.state.selectedModel,
                    chats: [chat, ...this.state.chats.filter(item => item.id !== chat.id)],
                });
            }
            messageRequestStarted = true;
            const messages = await this.api.sendMessage(this.state.activeChat.id, content, images, ...(research ? [search, true] : search ? [search] : []));
            this.update({ messages: [...this.state.messages, ...messages], draft: '', images: [], textAttachment: null, pendingMessage: null, searchActivity: search ? 'done' : 'idle' });
            return true;
        } catch (error) {
            this.update({
                pendingMessage: null,
                searchActivity: search ? 'error' : 'idle',
                authenticated: error.status === 401 ? false : this.state.authenticated,
                error: error.status === 401 ? '' : aiFailureMessage(error) || 'Nie udało się odebrać odpowiedzi.' + deliveryFailureDetail(error) + ' Treść wiadomości została zachowana.',
            });
            if (messageRequestStarted && error.status !== 401) {
                // The backend saves the user message before contacting AI.
                // Read its actual state before permitting a second POST.
                this.uncertainDelivery = { content, images, previousIds };
                await this.reconcileDelivery();
            }
            return false;
        } finally {
            this.update({ busy: false });
        }
    }

    async reconcileDelivery() {
        if (!this.uncertainDelivery || !this.state.activeChat) {
            return true;
        }
        try {
            const chat = await this.api.getChat(this.state.activeChat.id);
            const { content, images, previousIds } = this.uncertainDelivery;
            const matches = message => !previousIds.has(message.id) && message.role === 'user'
                && message.content === content && JSON.stringify(message.images || []) === JSON.stringify(images);
            const saved = chat.messages.some(message =>
                matches(message));
            const answered = saved && chat.messages.some((message, index) =>
                message.role === 'assistant' && chat.messages.slice(0, index).some(previous =>
                    matches(previous)));
            const running = saved && !answered && chat.messages.some(message => matches(message) && message.reply_status === 'running');
            if (!running) {
                this.clearDeliveryPoll();
                this.uncertainDelivery = null;
            }
            this.update({
                activeChat: chat, messages: chat.messages, deliveryUncertain: running,
                retryMessageId: running ? null : this.retryableMessage(chat.messages),
                draft: saved ? '' : this.state.draft,
                images: saved ? [] : this.state.images,
                textAttachment: saved ? null : this.state.textAttachment,
                error: answered || running ? '' : saved ? this.state.error || 'Wiadomość została zapisana, ale model nie odpowiedział.' : this.state.error,
                notice: running ? 'Połączenie zostało przerwane, ale serwer kończy przygotowywać odpowiedź — odbieram wynik…' : answered ? 'Odpowiedź jest już w rozmowie.' : saved
                    ? this.retryableMessage(chat.messages) ? 'Użyj przycisku Ponów.' : 'Nie ma potwierdzonego stanu tej próby. Ponowienie jest niedostępne.' : 'Wiadomość nie została zapisana. Możesz wysłać ją ponownie.',
            });
            if (running) {
                this.scheduleDeliveryPoll();
            }
            return true;
        } catch {
            this.update({
                deliveryUncertain: true,
                notice: 'Sprawdź zapis rozmowy przed ponownym wysłaniem wiadomości.',
            });
            this.scheduleDeliveryPoll();
            return false;
        }
    }

    retryableMessage(messages) {
        const last = messages.at(-1);
        return last?.role === 'user' && last.reply_status === 'failed' ? last.id : null;
    }

    lastUserMessage() {
        return this.state.messages.filter(message => message.role === 'user').at(-1) || null;
    }

    /** Answers the latest question again with current research evidence; no new user message is sent. */
    async continueReply() {
        const target = this.lastUserMessage();
        if (!target || !this.state.activeChat || this.state.busy || this.state.loading
            || this.state.deliveryUncertain || this.state.authenticated !== true) {
            return false;
        }
        this.update({ busy: true, error: '', notice: '', retryMessageId: null, searchActivity: 'searching' });
        try {
            const reply = await this.api.continueMessage(this.state.activeChat.id, target.id);
            this.update({ messages: [...this.state.messages, reply], searchActivity: 'done' });
            return true;
        } catch (error) {
            this.update({
                searchActivity: 'idle',
                authenticated: error.status === 401 ? false : this.state.authenticated,
                error: error.status === 401 ? '' : aiFailureMessage(error) || 'Nie udało się kontynuować odpowiedzi.' + deliveryFailureDetail(error),
            });
            return false;
        } finally {
            this.update({ busy: false });
        }
    }

    async retryReply() {
        const id = this.state.retryMessageId;
        if (!id || this.state.busy || this.state.loading || this.state.deliveryUncertain || this.state.authenticated !== true) {
            return false;
        }
        const target = this.state.messages.find(message => message.id === id);
        if (!target) {
            return false;
        }
        this.update({ busy: true, error: '', notice: '', retryMessageId: null });
        try {
            // Read first: another tab or the slow original request may already have completed.
            const chat = await this.api.getChat(this.state.activeChat.id);
            this.update({ activeChat: chat, messages: chat.messages });
            if (this.retryableMessage(chat.messages) !== id) {
                this.update({ notice: 'Zapis rozmowy został odświeżony. Nie ponowiono wywołania AI.' });
                return false;
            }
            const pair = await this.api.retryMessage(chat.id, id);
            const ids = new Set(pair.map(message => message.id));
            this.update({ messages: [...chat.messages.filter(message => !ids.has(message.id)), ...pair], notice: '' });
            return true;
        } catch (error) {
            this.update({ error: aiFailureMessage(error) || 'Ponowienie odpowiedzi nie powiodło się.', authenticated: error.status === 401 ? false : this.state.authenticated });
            this.uncertainDelivery = { content: target.content, images: target.images || [], previousIds: new Set(this.state.messages.filter(message => message.id !== id).map(message => message.id)) };
            await this.reconcileDelivery();
            return false;
        } finally {
            this.update({ busy: false });
        }
    }

    async checkDelivery() {
        if (this.state.busy) {
            return false;
        }
        this.update({ busy: true });
        try {
            return await this.reconcileDelivery();
        } finally {
            this.update({ busy: false });
        }
    }
}

export function handleComposerKey(event, send) {
    if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) {
        return;
    }
    event.preventDefault();
    if (!event.repeat) {
        send();
    }
}
