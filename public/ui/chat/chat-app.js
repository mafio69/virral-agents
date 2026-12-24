import { ChatPreferences } from './chat-preferences.js?v=20261013-6';
import { enhanceModelPicker } from './chat-model-picker.js?v=20261015-picker';
import { ChatApi } from './chat-api.js?v=20261215-audit-e4';
import { ChatController, handleComposerKey } from './chat-controller.js?v=20261215-audit-e4';
import { mountSearchDog } from './chat-search-dog.js?v=20261016-sniffing';
import { ResearchModal } from './chat-research-modal.js?v=20261122-compact-modal';
import { ResearchPanel, continueResearch } from './chat-research.js?v=20261211-multi-search-3';
import { SearchFilters } from './chat-search-filters.js?v=20261102-filters';
import { MarkdownRenderer } from './chat-markdown.js?v=20261013-6';
import { prepareImage, isInlineImage, appendMessageImages } from './chat-images.js?v=20261015-images';
import { appendMessageUsage } from './chat-usage.js?v=20261027-usage';
import { appendMessageTools, createApprovalCard, renderAuditEntries, renderAgentResources, sumSessionTokens } from './chat-tools.js?v=20261208-my-agents-9';
import { SavedPromptsStore, renderSavedPrompts, extractSearchQueriesFromPrompt } from './chat-prompts.js?v=20261213-research-1';
import { renderMemoryEntries } from './chat-memory.js?v=20261208-my-agents-6';

const pageMode = (document.body?.dataset?.mode === 'agent' || document.body?.dataset?.mode === 'agents') ? 'agent' : 'chat';
let cachedAgentResources = null;

function applySavedTheme() {
    const toggle = document.getElementById('theme-toggle');
    let dark = false;
    try {
        dark = localStorage.getItem('virral_theme') === 'dark';
    } catch {
        dark = false;
    }
    if (dark) {
        document.body.dataset.theme = 'dark';
    } else {
        delete document.body.dataset.theme;
    }
    if (toggle) {
        toggle.textContent = dark ? 'Jasne tło' : 'Ciemne tło';
        toggle.setAttribute('aria-pressed', String(dark));
    }
}
applySavedTheme();
document.getElementById('theme-toggle')?.addEventListener('click', () => {
    const nextDark = document.body.dataset.theme !== 'dark';
    try {
        if (nextDark) {
            localStorage.setItem('virral_theme', 'dark');
        } else {
            localStorage.removeItem('virral_theme');
        }
    } catch {
        // Ignore storage errors.
    }
    applySavedTheme();
});

document.querySelectorAll('[data-mode-lore]').forEach((button) => {
    button.addEventListener('click', () => {
        const isLore = document.body.dataset.mode === 'lore';
        const baseMode = pageMode === 'agent' ? 'agents' : 'chat';
        document.body.dataset.mode = isLore ? baseMode : 'lore';
        document.querySelectorAll('.mode-tabs .mode-tab').forEach((tab) => {
            if (isLore) {
                const isCurrent = tab.getAttribute('href') === (pageMode === 'agent' ? '/agents' : '/chat');
                if (isCurrent) {
                    tab.setAttribute('aria-current', 'page');
                } else {
                    tab.removeAttribute('aria-current');
                }
            } else if (tab === button) {
                tab.setAttribute('aria-current', 'page');
            } else {
                tab.removeAttribute('aria-current');
            }
        });
    });
});
let agentResourcesLoaded = false;
let lastPermsMeasuredWidth = 0;
let permsResizeRaf = 0;

let preparingImage = false;
let researchPanel;
let researchBusy = false;
let researchContinuation = false;
let researchActivity = 'idle';

const byId = id => document.getElementById(id);
const app = byId('app'), sidebar = byId('sidebar'), list = byId('chat-list');
const thread = byId('thread'), messages = byId('chat-messages');
const input = byId('chat-input'), send = byId('send-button'), model = byId('chat-model');
const connection = byId('chat-connection');
const researchModal = new ResearchModal({
    dialog: byId('research-dialog'), openButtons: [byId('research-open'), byId('research-open-side')],
    closeButton: byId('research-close'), count: byId('research-count'), extraCounts: [byId('research-open-count')], sourceList: byId('research-source-list'),
    clearButton: byId('research-clear-side'),
    onClear: () => {
        void researchPanel?.clear();
    },
});

function setSearchPanelOpen(open) {
    const panel = byId('search-panel');
    const toggle = byId('search-toggle');
    if (!panel || !toggle) {
        return;
    }
    panel.hidden = !open;
    toggle.setAttribute('aria-expanded', String(open));
    if (!open) {
        const morePanel = byId('search-more-panel');
        const moreToggle = byId('search-more');
        if (morePanel) {
            morePanel.hidden = true;
        }
        if (moreToggle) {
            moreToggle.setAttribute('aria-expanded', 'false');
        }
    }
}

function hideSearchUx() {
    setSearchPanelOpen(false);
    researchModal.close();
}
const status = byId('chat-status'), mobile = matchMedia('(max-width: 860px)');
const markdown = new MarkdownRenderer();
const searchDog = mountSearchDog(byId('search-dog'));
const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text !== undefined) {
        node.textContent = text;
    }
    return node;
};
const icon = name => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const use = document.createElementNS(svg.namespaceURI, 'use');
    svg.setAttribute('class', 'mark');
    svg.setAttribute('aria-hidden', 'true');
    use.setAttribute('href', '#' + name);
    svg.append(use);
    return svg;
};

function setSidebar(open) {
    app.dataset.sidebar = open ? 'open' : 'closed';
    sidebar.inert = !open;
    document.querySelectorAll('button[data-toggle-sidebar]').forEach(button => {
        button.setAttribute('aria-expanded', String(open));
    });
}

function autosize() {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 300) + 'px';
}

function messageNode(message) {
    if (message.kind && message.kind !== 'message') {
        return element('p', 'msg-chip', message.content);
    }
    const assistant = message.role === 'assistant';
    const article = element('article', 'msg ' + (assistant ? 'ai' : 'user'));
    const body = element('div', 'body');
    const prose = element('div', 'prose');
    markdown.renderInto(prose, message.content);
    appendMessageImages(body, message);
    body.append(prose);
    if (assistant) {
        const avatar = element('div', 'avatar');
        avatar.append(icon('i-mark'));
        const actions = element('div', 'msg-actions');
        appendMessageTools(actions, message);
        appendMessageUsage(actions, message);
        const copy = element('button', 'btn-ghost', 'Kopiuj');
        copy.type = 'button';
        copy.setAttribute('aria-label', 'Kopiuj odpowiedź');
        copy.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(message.content);
                copy.textContent = 'Skopiowano';
            } catch {
                copy.textContent = 'Zaznacz tekst i skopiuj';
            }
        });
        actions.append(copy);
        if (message.pending_approval) {
            const card = createApprovalCard(message.pending_approval, handleApprovalDecision);
            if (card) {
                body.append(card);
            }
        }
        body.append(actions);
        article.append(avatar);
    }
    article.append(body);
    return article;
}

let renderedMessages, renderedPending, renderedBusy, renderedChats, renderedChatId;
let renderedModels, renderedModel, renderedImages, renderedTextAttachment, renderedConnections, renderedConnection, renderedModelsLoading;
let redirectingToLanding = false;
function render(state) {
    if (state.authenticated === false) {
        app.dataset.state = 'loggedout';
        if (!redirectingToLanding) {
            redirectingToLanding = true;
            const nextPath = pageMode === 'agent' ? '/agents' : '/chat';
            window.location.replace('/?next=' + encodeURIComponent(nextPath));
        }
        return;
    }
    const blocked = preparingImage || researchBusy || researchContinuation || state.busy || state.loading || state.authenticated !== true;
    const currentId = state.activeChat?.id;
    app.dataset.state = state.authenticated === false ? 'loggedout' : state.busy ? 'pending'
        : !state.messages.length && !state.pendingMessage ? 'empty' : 'chat';
    byId('chat-title').textContent = state.activeChat?.title || 'Nowa rozmowa';
    const confirmedModel = !state.modelsLoading && state.authenticated === true
        ? state.models.find(item => item.id === (state.activeChat?.model || state.selectedModel)) : null;
    const modelLabel = byId('composer-model');
    modelLabel.hidden = !confirmedModel;
    modelLabel.textContent = confirmedModel ? `Model: ${confirmedModel.name || confirmedModel.id}` : '';
    input.disabled = preparingImage || researchContinuation || state.busy || state.loading;
    if (input.value !== state.draft) {
        input.value = state.draft;
        autosize();
    }
    send.disabled = blocked || state.modelsLoading || (!state.activeChat && !state.selectedModel) || state.deliveryUncertain || (!state.draft.trim() && !state.images.length && !state.textAttachment);
    researchPanel?.setScope(state.authenticated === true ? currentId || 0 : null);
    if (researchPanel) {
        researchPanel.updateButton();
        researchPanel.search.disabled ||= preparingImage || state.busy || state.loading;
        byId('research-clear-side').disabled = preparingImage || researchContinuation || researchBusy || state.busy || state.loading || !researchPanel.hasContent();
    }
    const rawActivity = state.authenticated === true
        ? (researchBusy ? researchActivity : state.searchActivity !== 'idle' ? state.searchActivity : researchActivity)
        : 'idle';
    const dogActivity = !researchBusy && !state.busy && rawActivity === 'done' ? 'idle' : rawActivity;
    searchDog.update(dogActivity);
    const supportsImages = controller.canAttachImage();
    byId('attach-image').disabled = blocked || state.deliveryUncertain;
    byId('attach-image').title = supportsImages
        ? 'Dodaj obraz (PNG/JPEG/WebP) lub plik tekstowy'
        : 'Dodaj plik tekstowy (wybrany model nie obsługuje obrazów)';
    send.setAttribute('aria-busy', String(state.busy));
    connection.disabled = researchContinuation || researchBusy || state.busy || state.loading || Boolean(state.activeChat) || !state.connections.length;
    model.disabled = researchContinuation || researchBusy || state.busy || state.modelsLoading || Boolean(state.activeChat) || !state.models.length;
    connection.title = state.activeChat ? 'Aby zmienić połączenie, rozpocznij nową rozmowę.' : 'Wybierz dostawcę AI';
    model.title = state.activeChat ? 'Aby zmienić model, rozpocznij nową rozmowę.' : 'Model nowej rozmowy';
    byId('new-chat').disabled = researchContinuation || researchBusy || state.busy;
    byId('research-mode').disabled = researchContinuation || researchBusy || state.busy;
    const searchToggle = byId('search-toggle');
    if (searchToggle) {
        searchToggle.disabled = blocked;
    }
    const auditOpen = byId('agent-audit-open');
    if (auditOpen) {
        auditOpen.disabled = state.authenticated !== true || state.loading;
    }
    const promptsOpen = byId('agent-prompts-open');
    if (promptsOpen) {
        promptsOpen.disabled = state.authenticated !== true || state.loading;
    }

    const statusText = state.busy ? state.searchActivity === 'searching' ? 'Szukam źródeł i przygotowuję odpowiedź…' : 'Model przygotowuje odpowiedź…'
        : state.loading ? 'Wczytywanie rozmów…' : state.modelsLoading ? 'Pobieranie modeli…' : [state.error, state.notice].filter(Boolean).join(' ');
    status.replaceChildren();
    if (statusText) {
        status.append(element('span', '', statusText));
    }
    status.dataset.kind = state.error ? 'error' : state.busy || state.loading ? 'busy' : '';
    if (!state.modelsLoading && !state.models.length && state.selectedConnection && !state.activeChat) {
        const retry = element('button', 'btn btn-sm', 'Pobierz modele');
        retry.type = 'button';
        retry.addEventListener('click', () => controller.selectConnection(state.selectedConnection));
        status.append(retry);
    }
    if (state.retryMessageId && !state.busy && !state.deliveryUncertain) {
        const retry = element('button', 'btn btn-sm', 'Ponów');
        retry.type = 'button';
        retry.addEventListener('click', async () => { await controller.retryReply(); await researchPanel.refreshAfterReply(); });
        status.append(retry);
    }
    if (state.deliveryUncertain && !state.busy) {
        const check = element('button', 'btn btn-sm', 'Sprawdź zapis');
        check.type = 'button';
        check.addEventListener('click', () => controller.checkDelivery());
        status.append(check);
    }
    status.hidden = status.childNodes.length === 0;

    if (renderedChats !== state.chats || renderedChatId !== currentId) {
        list.replaceChildren(element('h2', 'group-label', 'Rozmowy'));
        const items = element('ul');
        state.chats.forEach(chat => {
            if (!Number.isInteger(chat.id) || chat.id <= 0) {
                return;
            }
            const item = element('li');
            const button = element('button', 'chat-item');
            button.type = 'button';
            button.dataset.chatId = String(chat.id);
            button.append(element('span', '', chat.title || 'Rozmowa'));
            if (chat.id === currentId) {
                button.setAttribute('aria-current', 'true');
            }
            button.addEventListener('click', async () => {
                if (await controller.openChat(chat.id) && mobile.matches) {
                    setSidebar(false);
                }
            });
            item.append(button);
            items.append(item);
        });
        list.append(items);
        renderedChats = state.chats;
        renderedChatId = currentId;
    }
    list.querySelectorAll('button').forEach(button => { button.disabled = state.busy || researchBusy; });

    if (renderedConnections !== state.connections || renderedConnection !== state.selectedConnection) {
        connection.replaceChildren(...state.connections.map(item => new Option(item.name, item.id)));
        if (!state.connections.length) {
            connection.append(new Option('Wczytywanie połączeń…', ''));
        }
        connection.value = state.selectedConnection;
        renderedConnections = state.connections;
        renderedConnection = state.selectedConnection;
    }
    if (renderedModels !== state.models || renderedModel !== state.selectedModel || renderedModelsLoading !== state.modelsLoading) {
        model.replaceChildren();
        state.models.forEach(item => {
            const label = (item.name || item.id) + (item.generates_images ? ' · generowanie obrazów' : item.supports_images ? ' · tekst i obrazy' : '');
            const option = new Option(label, item.id);
            option.title = item.description || '';
            model.append(option);
        });
        if (state.activeChat && state.selectedModel && !state.models.some(item => item.id === state.selectedModel)) {
            model.append(new Option('Model zapisanej rozmowy — niedostępny', state.selectedModel));
        }
        if (!model.options.length) {
            model.append(new Option(state.modelsLoading ? 'Pobieranie modeli…' : 'Brak dostępnych modeli', ''));
        }
        model.value = state.selectedModel;
        renderedModels = state.models;
        renderedModel = state.selectedModel;
        renderedModelsLoading = state.modelsLoading;
    }

    if (renderedImages !== state.images || renderedTextAttachment !== state.textAttachment) {
        const preview = byId('image-preview');
        preview.replaceChildren();
        if (state.images.length && isInlineImage(state.images[0])) {
            const item = element('div', 'attachment-item');
            const picture = element('img');
            picture.src = state.images[0];
            picture.alt = 'Podgląd obrazu do analizy';
            const remove = element('button', 'btn btn-sm', 'Usuń obraz');
            remove.type = 'button';
            remove.addEventListener('click', () => controller.removeImage());
            item.append(picture, element('span', '', 'Obraz gotowy do analizy'), remove);
            preview.append(item);
        }
        if (state.textAttachment) {
            const item = element('div', 'attachment-item');
            const info = element('span', '', `Plik: ${state.textAttachment.name} (${state.textAttachment.content.length} zn.)`);
            const remove = element('button', 'btn btn-sm', 'Usuń plik');
            remove.type = 'button';
            remove.addEventListener('click', () => controller.removeTextAttachment());
            item.append(info, remove);
            preview.append(item);
        }
        renderedImages = state.images;
        renderedTextAttachment = state.textAttachment;
    }
    byId('image-preview').querySelectorAll('button').forEach(button => { button.disabled = blocked || state.deliveryUncertain; });

    if (renderedMessages !== state.messages || renderedPending !== state.pendingMessage || renderedBusy !== state.busy) {
        const nearBottom = messages.scrollHeight - messages.scrollTop - messages.clientHeight < 100;
        const changedChat = renderedMessages !== state.messages;
        thread.replaceChildren(...state.messages.map(messageNode));
        const activePending = state.activeChat?.pendingApproval;
        if (activePending && activePending.status === 'waiting_approval'
            && !state.messages.some(item => item.pending_approval?.id === activePending.id)) {
            const card = createApprovalCard(activePending, handleApprovalDecision);
            if (card) {
                thread.append(card);
            }
        }
        if (state.pendingMessage) {
            thread.append(messageNode(state.pendingMessage));
        }
        if (state.busy) {
            thread.append(element('p', 'pending-reply', 'Oczekiwanie na odpowiedź…'));
        }
        renderedMessages = state.messages;
        renderedPending = state.pendingMessage;
        renderedBusy = state.busy;
        const taintBanner = byId('agent-taint-banner');
        if (taintBanner) {
            taintBanner.hidden = !state.messages.some(item => item?.tainted === true);
        }
        if (nearBottom || changedChat || state.pendingMessage) {
            requestAnimationFrame(() => messages.scrollTo({ top: messages.scrollHeight }));
        }
        if (pageMode === 'agent' && state.authenticated === true && !state.busy) {
            agentResourcesLoaded = true;
            void refreshAgentResources(state.messages);
        }
    }
    if (pageMode === 'agent' && state.authenticated === true && !agentResourcesLoaded) {
        agentResourcesLoaded = true;
        void refreshAgentResources(state.messages);
    }
}

const controller = new ChatController(new ChatApi({
    getSession: () => {
        try { return localStorage.getItem('token') || ''; } catch { return ''; }
    },
}), render, new ChatPreferences(), Array.from(connection.options)
    .filter(option => option.value).map(option => ({ id: option.value, name: option.textContent })), pageMode);

setSidebar(!mobile.matches);
mobile.addEventListener('change', () => setSidebar(!mobile.matches));
document.addEventListener('click', event => {
    if (event.target.closest('[data-toggle-sidebar]')) {
        setSidebar(app.dataset.sidebar !== 'open');
    }
    const suggestion = event.target.closest('[data-suggest]');
    if (suggestion && !input.disabled) {
        controller.setDraft(suggestion.dataset.suggest);
        autosize();
        loadPromptSearchQueries(suggestion.dataset.suggest);
        input.focus();
    }
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && mobile.matches && app.dataset.sidebar === 'open') {
        setSidebar(false);
        document.querySelector('.open-side').focus();
    }
});
byId('new-chat').addEventListener('click', () => {
    if (!controller.newChat()) {
        return;
    }
    if (mobile.matches) {
        setSidebar(false);
    }
    input.focus();
});
connection.addEventListener('change', () => controller.selectConnection(connection.value));
model.addEventListener('change', () => controller.selectModel(model.value));
enhanceModelPicker(model);
input.addEventListener('input', () => { controller.setDraft(input.value); autosize(); });
byId('search-toggle')?.addEventListener('click', () => {
    const panel = byId('search-panel');
    if (!panel) {
        return;
    }
    const nextOpen = panel.hidden;
    setSearchPanelOpen(nextOpen);
    if (nextOpen) {
        byId('search-query')?.focus();
    }
});
async function sendDraft() {
    if (preparingImage || researchBusy || controller.state.busy
        || (!controller.state.draft.trim() && !controller.state.images.length && !controller.state.textAttachment)) {
        return;
    }
    const hasSelectedSources = researchPanel.state.sources.length > 0;
    const allowAiWeb = Boolean(byId('research-mode')?.checked);
    const useResearch = hasSelectedSources || allowAiWeb;
    hideSearchUx();
    if (useResearch) {
        const hasPendingActions = researchPanel.state.actions.some(action => ['pending', 'running'].includes(action.status));
        if (hasPendingActions) {
            researchModal.open();
            return;
        }
        if (hasSelectedSources && researchPanel.state.sources.some(source => source.page.status === 'unread')) {
            researchContinuation = true;
            researchActivity = 'searching';
            render(controller.state);
            let fetched = false;
            try {
                fetched = await researchPanel.fetchSelectedSources();
            } finally {
                researchContinuation = false;
                researchActivity = 'idle';
                render(controller.state);
            }
            if (!fetched) {
                return;
            }
        }
        if (!await researchPanel.beforeSend()) {
            researchModal.open();
            return;
        }
    }
    await controller.send(null, useResearch);
    if (useResearch) {
        await researchPanel.refreshAfterReply();
    }
    if (!researchPanel.state.actions.some(action => action.status === 'pending')) {
        hideSearchUx();
    }
    if (!input.disabled) {
        input.focus();
    }
}
input.addEventListener('keydown', event => handleComposerKey(event, sendDraft));
byId('chat-form').addEventListener('submit', event => {
    event.preventDefault();
    sendDraft();
});
researchPanel = new ResearchPanel(controller.api, {
    query: byId('search-query'), search: byId('search-send'), body: byId('research-body'), summary: byId('research-summary'),
    addQueryButton: byId('search-add-query'),
    extraQueriesContainer: byId('search-extra-queries'),
    modeControl: byId('search-ephemeral'),
    filters: new SearchFilters({
        excludeInput: byId('filter-exclude'), excludeChips: byId('chips-exclude'),
        mustInput: byId('filter-must'), mustChips: byId('chips-must'),
        phraseInput: byId('filter-phrase'), siteInput: byId('filter-site'),
        moreToggle: byId('search-more'), morePanel: byId('search-more-panel'),
    }),
    continueControl: byId('research-continue'),
    newPromptControl: byId('research-new-prompt'),
    newChatControl: byId('research-new-chat'),
    continueLabel: 'Kontynuuj',
    onNewPrompt: () => {
        hideSearchUx();
        controller.update({ notice: 'Zaznaczone źródła są podpięte — napisz nowy prompt i wyślij.', error: '' });
        if (!input.disabled) {
            input.focus();
        }
    },
    onNewChat: async () => {
        if (researchBusy || researchContinuation || controller.state.busy) {
            return;
        }
        const sourceScope = researchPanel.scope;
        if (sourceScope > 0) {
            researchBusy = true;
            render(controller.state);
            try {
                await controller.api.research('copyToDraft', sourceScope);
            } catch {
                controller.update({ error: 'Nie udało się przenieść źródeł do nowej sesji.', notice: '' });
                return;
            } finally {
                researchBusy = false;
                render(controller.state);
            }
        }
        if (!controller.newChat()) {
            return;
        }
        hideSearchUx();
        if (mobile.matches) {
            setSidebar(false);
        }
        await researchPanel.refresh();
        controller.update({ notice: 'Wybrane źródła przeniesione do nowej sesji — napisz prompt.', error: '' });
        if (!input.disabled) {
            input.focus();
        }
    },
    onState: state => researchModal.update(state),
    onContinuationChange: busy => {
        if (busy) {
            hideSearchUx();
        }
        researchContinuation = busy;
        render(controller.state);
    },
    onBusy: busy => { researchBusy = busy; render(controller.state); },
    onNotice: (text, error = false) => {
        if (!researchContinuation) {
            researchModal.open();
        }
        controller.update(error ? { error: text, notice: '' } : { notice: text, error: '' });
    },
    onActivity: activity => { researchActivity = activity; render(controller.state); },
    canContinue: () => !preparingImage && !controller.state.busy && !controller.state.loading
        && controller.state.authenticated === true && !controller.state.modelsLoading
        && !controller.state.deliveryUncertain && Boolean(controller.state.activeChat || controller.state.selectedModel),
    onContinue: async () => {
        hideSearchUx();
        const last = controller.state.messages.at(-1);
        const waitingForContinuation = !controller.state.draft.trim()
            && !controller.state.textAttachment
            && controller.state.messages.some(message => message.role === 'user')
            && (!last || last.role === 'user' || last.kind === 'approval_request');
        if (waitingForContinuation) {
            await controller.continueReply();
            await researchPanel.refreshAfterReply();
        } else {
            await continueResearch(controller, () => {}, sendDraft);
        }
        if (!researchPanel.state.actions.some(action => action.status === 'pending')) {
            hideSearchUx();
        }
    },
    onResume: () => sendDraft(),
    onAgent: async () => {
        hideSearchUx();
        if (!await controller.continueReply()) {
            controller.update({ notice: 'Decyzja zapisana. Użyj Kontynuuj, aby ponowić odpowiedź.' });
        }
        await researchPanel.refreshAfterReply();
        if (!researchPanel.state.actions.some(action => action.status === 'pending')) {
            hideSearchUx();
        }
    },
});
render(controller.state);
await controller.load();

byId('attach-image').addEventListener('click', () => byId('image-file').click());
byId('image-file').addEventListener('change', async event => {
    const file = event.target.files[0];
    event.target.value = '';
    if (!file || preparingImage) {
        return;
    }
    const isImage = ['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.type.startsWith('image/');
    if (isImage) {
        if (!controller.canAttachImage()) {
            controller.update({ error: 'Wybrany model nie obsługuje obrazów. Dodaj plik tekstowy albo wybierz model tekst i obrazy.', notice: '' });
            return;
        }
        const version = controller.selectionVersion;
        const selected = controller.state.activeChat?.model || controller.state.selectedModel;
        preparingImage = true;
        controller.update({ notice: 'Przygotowywanie obrazu…', error: '' });
        try {
            const source = await prepareImage(file);
            if (version !== controller.selectionVersion
                || selected !== (controller.state.activeChat?.model || controller.state.selectedModel)) {
                return;
            }
            if (controller.setImage(source)) {
                controller.update({ notice: '' });
            }
        } catch {
            if (version === controller.selectionVersion) {
                controller.update({ error: 'Nie udało się dodać obrazu. Wybierz PNG, JPEG lub WebP do 20 MB.', notice: '' });
            }
        } finally {
            preparingImage = false;
            render(controller.state);
        }
        return;
    }
    if (file.size <= 0 || file.size > 256 * 1024) {
        controller.update({ error: 'Plik tekstowy musi być niepusty i mniejszy niż 256 KB.', notice: '' });
        return;
    }
    const version = controller.selectionVersion;
    preparingImage = true;
    controller.update({ notice: 'Wczytywanie pliku tekstowego…', error: '' });
    try {
        const text = await file.text();
        if (version !== controller.selectionVersion) {
            return;
        }
        if (text.includes('\0')) {
            controller.update({ error: 'Wybrany plik jest binarny. Wybierz obraz (PNG/JPEG/WebP) lub plik tekstowy.', notice: '' });
            return;
        }
        if (text.length > 12000 || new TextEncoder().encode(text).length > 12000) {
            controller.update({ error: 'Plik tekstowy jest za długi (maksymalnie 12 000 bajtów tekstu).', notice: '' });
            return;
        }
        if (controller.setTextAttachment({ name: file.name, content: text })) {
            controller.update({ notice: '' });
        } else {
            controller.update({ error: 'Plik tekstowy jest pusty lub nieprawidłowy.', notice: '' });
        }
    } catch {
        if (version === controller.selectionVersion) {
            controller.update({ error: 'Nie udało się odczytać pliku tekstowego.', notice: '' });
        }
    } finally {
        preparingImage = false;
        render(controller.state);
    }
});

async function handleApprovalDecision(approvalId, decision) {
    const result = await controller.api.decideAgentApproval(approvalId, decision);
    const updatedMessages = controller.state.messages.map(item => (
        item.pending_approval?.id === approvalId
            ? { ...item, pending_approval: { ...item.pending_approval, status: decision === 'allow' ? 'allowed' : 'denied' } }
            : item
    ));
    const nextChat = controller.state.activeChat
        ? { ...controller.state.activeChat, pendingApproval: null }
        : null;
    controller.update({
        activeChat: nextChat,
        messages: [...updatedMessages, result.message],
        error: '',
    });
}

const auditDialog = byId('agent-audit-dialog');
const auditBody = byId('agent-audit-body');
const auditOpenButton = byId('agent-audit-open');
const auditCloseButton = byId('agent-audit-close');
const auditRefreshButton = byId('agent-audit-refresh');

async function loadAgentAudit() {
    if (!auditBody) {
        return;
    }
    auditBody.replaceChildren(element('p', 'audit-empty', 'Wczytywanie dziennika akcji…'));
    try {
        const entries = await controller.api.getAgentAudit(50);
        renderAuditEntries(auditBody, entries);
    } catch (error) {
        auditBody.replaceChildren(element('p', 'audit-empty', error?.message || 'Nie udało się wczytać dziennika akcji.'));
    }
}

if (auditOpenButton && auditDialog) {
    auditOpenButton.addEventListener('click', () => {
        if (!auditDialog.open) {
            auditDialog.showModal();
        }
        void loadAgentAudit();
    });
}
if (auditCloseButton && auditDialog) {
    auditCloseButton.addEventListener('click', () => auditDialog.close());
}
if (auditRefreshButton) {
    auditRefreshButton.addEventListener('click', () => { void loadAgentAudit(); });
}

async function refreshAgentResources(currentMessages = []) {
    const bar = byId('agent-resource-bar');
    const perms = byId('agent-perms-list');
    if (!bar && !perms) {
        return;
    }
    try {
        cachedAgentResources = await controller.api.getAgentResources();
        renderAgentResources(bar, perms, cachedAgentResources, sumSessionTokens(currentMessages));
        syncAgentPermsOverflow(perms);
    } catch {
        if (cachedAgentResources) {
            renderAgentResources(bar, perms, cachedAgentResources, sumSessionTokens(currentMessages));
            syncAgentPermsOverflow(perms);
        }
    }
    void refreshAgentMemoryCount();
}

const budgetAddBtn = byId('agent-budget-add');
if (budgetAddBtn) {
    budgetAddBtn.addEventListener('click', async () => {
        budgetAddBtn.disabled = true;
        try {
            cachedAgentResources = await controller.api.addExtraAgentTokens();
            const perms = byId('agent-perms-list');
            renderAgentResources(byId('agent-resource-bar'), perms, cachedAgentResources, sumSessionTokens(controller.state.messages));
            syncAgentPermsOverflow(perms);
            controller.update({ notice: 'Dodano +50 000 tokenów do Twojego dzisiejszego limitu agenta.', error: '' });
        } catch (error) {
            controller.update({ error: error?.message || 'Nie udało się dodać dodatkowych tokenów.', notice: '' });
        } finally {
            budgetAddBtn.disabled = false;
        }
    });
}

const promptsStore = new SavedPromptsStore();
const promptsDialog = byId('agent-prompts-dialog');
const promptsOpenBtn = byId('agent-prompts-open');
const promptsCloseBtn = byId('agent-prompts-close');
const promptsListEl = byId('agent-prompts-list');
const promptForm = byId('agent-prompt-form');
const promptTitleInput = byId('agent-prompt-title');
const promptTextInput = byId('agent-prompt-text');
const promptMsgEl = byId('agent-prompt-msg');

function loadPromptSearchQueries(promptText) {
    const searchQueries = extractSearchQueriesFromPrompt(promptText);
    if (searchQueries.length > 0 && researchPanel) {
        researchPanel.setQueries(searchQueries);
        const panelEl = byId('search-panel');
        const toggleEl = byId('search-toggle');
        if (panelEl && toggleEl) {
            panelEl.hidden = false;
            toggleEl.setAttribute('aria-expanded', 'true');
        }
        controller.update({
            notice: `Wczytano ${searchQueries.length} zapytań WWW z promptu — kliknij „Szukaj”, aby uruchomić wyszukiwanie.`,
            error: '',
        });
    }
}

function syncSavedPromptsUi() {
    const prompts = promptsStore.list();
    if (promptsListEl) {
        renderSavedPrompts(promptsListEl, prompts, {
            onUse: (item) => {
                controller.setDraft(item.text);
                autosize();
                promptsDialog?.close();
                loadPromptSearchQueries(item.text);
                input.focus();
            },
            onSend: async (item) => {
                promptsDialog?.close();
                controller.setDraft(item.text);
                autosize();
                await sendDraft();
            },
            onSave: (item, nextTitle, nextText) => {
                const saved = promptsStore.update(item.id, nextTitle, nextText);
                if (!saved) {
                    if (promptMsgEl) {
                        promptMsgEl.textContent = 'Nazwa i treść promptu nie mogą być puste.';
                    }
                    return;
                }
                if (promptMsgEl) {
                    promptMsgEl.textContent = `Zapisano zmiany w prompcie „${saved.title}”.`;
                }
                syncSavedPromptsUi();
            },
            onDelete: (item) => {
                promptsStore.remove(item.id);
                syncSavedPromptsUi();
            },
        });
    }
    if (pageMode === 'agent') {
        const suggest = document.querySelector('.empty .suggest');
        if (suggest) {
            suggest.replaceChildren();
            for (const item of prompts.slice(0, 4)) {
                const btn = element('button', 'btn btn-sm', item.title);
                btn.type = 'button';
                btn.dataset.suggest = item.text;
                suggest.append(btn);
            }
        }
    }
}

if (promptsOpenBtn && promptsDialog) {
    promptsOpenBtn.addEventListener('click', () => {
        if (promptMsgEl) {
            promptMsgEl.textContent = '';
        }
        if (promptTextInput && !promptTextInput.value.trim() && input.value.trim()) {
            promptTextInput.value = input.value.trim();
        }
        syncSavedPromptsUi();
        if (!promptsDialog.open) {
            promptsDialog.showModal();
        }
    });
}
if (promptsCloseBtn && promptsDialog) {
    promptsCloseBtn.addEventListener('click', () => promptsDialog.close());
}
if (promptForm && promptTitleInput && promptTextInput) {
    promptForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const saved = promptsStore.add(promptTitleInput.value, promptTextInput.value);
        if (!saved) {
            if (promptMsgEl) {
                promptMsgEl.textContent = 'Wpisz nazwę i treść promptu.';
            }
            return;
        }
        promptTitleInput.value = '';
        promptTextInput.value = '';
        if (promptMsgEl) {
            promptMsgEl.textContent = 'Zapisano prompt.';
        }
        syncSavedPromptsUi();
    });
}
if (pageMode === 'agent') {
    syncSavedPromptsUi();
}

const memoryDialog = byId('agent-memory-dialog');
const memoryOpenBtn = byId('agent-memory-open');
const memoryCloseBtn = byId('agent-memory-close');
const memoryCountEl = byId('agent-memory-count');
const memoryListEl = byId('agent-memory-list');
const memoryForm = byId('agent-memory-form');
const memoryCategoryInput = byId('agent-memory-category');
const memoryTitleInput = byId('agent-memory-input-title');
const memoryContentInput = byId('agent-memory-input-content');
const memoryMsgEl = byId('agent-memory-msg');
const memorySubmitBtn = byId('agent-memory-submit');
const memoryCancelEditBtn = byId('agent-memory-cancel-edit');
let editingMemoryId = null;

function setMemoryCount(count) {
    const countEl = byId('agent-memory-count');
    if (countEl) {
        countEl.textContent = String(count);
    }
}

function resetMemoryForm() {
    editingMemoryId = null;
    if (memoryCategoryInput) {
        memoryCategoryInput.value = 'fact';
    }
    if (memoryTitleInput) {
        memoryTitleInput.value = '';
    }
    if (memoryContentInput) {
        memoryContentInput.value = '';
    }
    if (memorySubmitBtn) {
        memorySubmitBtn.textContent = 'Zapisz w pamięci';
    }
    if (memoryCancelEditBtn) {
        memoryCancelEditBtn.hidden = true;
    }
}

async function refreshAgentMemoryCount() {
    if (pageMode !== 'agent' || !byId('agent-memory-count')) {
        return;
    }
    try {
        const items = await controller.api.getAgentMemory();
        setMemoryCount(items.length);
    } catch {
        // Ignore transient badge refresh errors.
    }
}

async function loadAgentMemory() {
    if (!memoryListEl) {
        return;
    }
    memoryListEl.replaceChildren(element('p', 'audit-empty', 'Wczytywanie pamięci agenta…'));
    try {
        const items = await controller.api.getAgentMemory();
        setMemoryCount(items.length);
        renderMemoryEntries(memoryListEl, items, {
            onEdit: (item) => {
                editingMemoryId = item.id;
                if (memoryCategoryInput) {
                    memoryCategoryInput.value = item.category || 'fact';
                }
                if (memoryTitleInput) {
                    memoryTitleInput.value = item.title || '';
                }
                if (memoryContentInput) {
                    memoryContentInput.value = item.content || '';
                }
                if (memorySubmitBtn) {
                    memorySubmitBtn.textContent = 'Zapisz zmiany';
                }
                if (memoryCancelEditBtn) {
                    memoryCancelEditBtn.hidden = false;
                }
                if (memoryMsgEl) {
                    memoryMsgEl.textContent = 'Edytujesz istniejący wpis pamięci.';
                }
                memoryTitleInput?.focus();
            },
            onDelete: async (item) => {
                try {
                    await controller.api.deleteAgentMemory(item.id);
                    if (editingMemoryId === item.id) {
                        resetMemoryForm();
                    }
                    if (memoryMsgEl) {
                        memoryMsgEl.textContent = 'Usunięto wpis z pamięci.';
                    }
                    await loadAgentMemory();
                } catch (error) {
                    if (memoryMsgEl) {
                        memoryMsgEl.textContent = error?.message || 'Nie udało się usunąć wpisu.';
                    }
                }
            },
        });
    } catch (error) {
        memoryListEl.replaceChildren(element('p', 'audit-empty', error?.message || 'Nie udało się wczytać pamięci agenta.'));
    }
}

if (memoryOpenBtn && memoryDialog) {
    memoryOpenBtn.addEventListener('click', () => {
        if (memoryMsgEl) {
            memoryMsgEl.textContent = '';
        }
        resetMemoryForm();
        if (!memoryDialog.open) {
            memoryDialog.showModal();
        }
        void loadAgentMemory();
    });
}
if (memoryCloseBtn && memoryDialog) {
    memoryCloseBtn.addEventListener('click', () => memoryDialog.close());
}
if (memoryCancelEditBtn) {
    memoryCancelEditBtn.addEventListener('click', () => {
        resetMemoryForm();
        if (memoryMsgEl) {
            memoryMsgEl.textContent = '';
        }
    });
}
if (memoryForm && memoryTitleInput && memoryContentInput) {
    memoryForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const payload = {
            category: memoryCategoryInput?.value || 'fact',
            title: memoryTitleInput.value.trim(),
            content: memoryContentInput.value.trim(),
        };
        if (!payload.title || !payload.content) {
            if (memoryMsgEl) {
                memoryMsgEl.textContent = 'Wpisz tytuł i treść wpisu pamięci.';
            }
            return;
        }
        try {
            if (editingMemoryId !== null) {
                await controller.api.updateAgentMemory(editingMemoryId, payload);
                if (memoryMsgEl) {
                    memoryMsgEl.textContent = 'Zaktualizowano wpis pamięci.';
                }
            } else {
                await controller.api.createAgentMemory(payload);
                if (memoryMsgEl) {
                    memoryMsgEl.textContent = 'Zapisano w szyfrowanej pamięci.';
                }
            }
            resetMemoryForm();
            await loadAgentMemory();
        } catch (error) {
            if (memoryMsgEl) {
                memoryMsgEl.textContent = error?.message || 'Nie udało się zapisać wpisu pamięci.';
            }
        }
    });
}

function syncAgentPermsOverflow(permsContainer) {
    if (!permsContainer) {
        return;
    }
    const wasExpanded = permsContainer.dataset.expanded === 'true';
    const chips = Array.from(permsContainer.querySelectorAll('.agent-perm-chip'));
    permsContainer.querySelectorAll('.agent-perms-more, .agent-perms-toggle').forEach(node => node.remove());
    if (chips.length === 0) {
        delete permsContainer.dataset.expanded;
        return;
    }
    for (const chip of chips) {
        permsContainer.append(chip);
    }

    const containerWidth = permsContainer.clientWidth;
    if (containerWidth <= 0) {
        return;
    }
    lastPermsMeasuredWidth = containerWidth;

    const firstTopWithoutToggle = chips[0].getBoundingClientRect().top;
    const wrapsWithoutToggle = chips.some(chip => chip.getBoundingClientRect().top > firstTopWithoutToggle + 4);
    if (!wrapsWithoutToggle) {
        delete permsContainer.dataset.expanded;
        return;
    }

    const toggleBtn = document.createElement('button');
    toggleBtn.type = 'button';
    toggleBtn.className = 'agent-perms-toggle';
    toggleBtn.setAttribute('aria-expanded', wasExpanded ? 'true' : 'false');
    const toggleLabel = wasExpanded ? 'Zwiń uprawnienia' : 'Rozwiń pozostałe uprawnienia';
    toggleBtn.setAttribute('aria-label', toggleLabel);
    toggleBtn.title = toggleLabel;
    toggleBtn.innerHTML = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 3.5L10.5 8L6 12.5"/></svg>';

    permsContainer.prepend(toggleBtn);

    const firstLineTop = chips[0].getBoundingClientRect().top;
    const overflowChips = [];
    for (let i = 0; i < chips.length; i++) {
        const chip = chips[i];
        if (i > 0 && chip.getBoundingClientRect().top > firstLineTop + 4) {
            overflowChips.push(chip);
        }
    }

    if (overflowChips.length === 0) {
        toggleBtn.remove();
        delete permsContainer.dataset.expanded;
        return;
    }

    const moreSpan = document.createElement('span');
    moreSpan.className = 'agent-perms-more';
    moreSpan.hidden = !wasExpanded;
    for (const chip of overflowChips) {
        moreSpan.append(chip);
    }

    toggleBtn.addEventListener('click', () => {
        const expanded = toggleBtn.getAttribute('aria-expanded') === 'true';
        const nextExpanded = !expanded;
        moreSpan.hidden = !nextExpanded;
        toggleBtn.setAttribute('aria-expanded', nextExpanded ? 'true' : 'false');
        const nextLabel = nextExpanded ? 'Zwiń uprawnienia' : 'Rozwiń pozostałe uprawnienia';
        toggleBtn.setAttribute('aria-label', nextLabel);
        toggleBtn.title = nextLabel;
        if (nextExpanded) {
            permsContainer.dataset.expanded = 'true';
        } else {
            delete permsContainer.dataset.expanded;
        }
    });

    permsContainer.append(moreSpan);
}

const permsResizeTarget = byId('agent-perms-list');
if (permsResizeTarget && typeof ResizeObserver !== 'undefined') {
    const permsObserver = new ResizeObserver((entries) => {
        const entry = entries[0];
        const nextWidth = entry ? Math.round(entry.contentRect.width) : permsResizeTarget.clientWidth;
        if (nextWidth > 0 && Math.abs(nextWidth - lastPermsMeasuredWidth) >= 2) {
            if (permsResizeRaf) {
                cancelAnimationFrame(permsResizeRaf);
            }
            permsResizeRaf = requestAnimationFrame(() => {
                permsResizeRaf = 0;
                syncAgentPermsOverflow(permsResizeTarget);
            });
        }
    });
    permsObserver.observe(permsResizeTarget);
} else {
    window.addEventListener('resize', () => {
        const perms = byId('agent-perms-list');
        if (perms) {
            syncAgentPermsOverflow(perms);
        }
    });
}
if (permsResizeTarget && document.fonts?.ready) {
    document.fonts.ready.then(() => {
        syncAgentPermsOverflow(permsResizeTarget);
    });
}

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && controller.state.deliveryUncertain && !controller.state.busy) {
        void controller.pollDeliveryNow();
    }
});
