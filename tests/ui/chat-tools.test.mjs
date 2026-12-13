import test from 'node:test';
import assert from 'node:assert/strict';
import {
    formatToolChip,
    appendMessageTools,
    createApprovalCard,
    renderAuditEntries,
    sumSessionTokens,
    renderAgentResources,
} from '../../public/ui/chat/chat-tools.js';
import {
    DEFAULT_AGENT_PROMPTS,
    SavedPromptsStore,
    renderSavedPrompts,
    extractSearchQueriesFromPrompt,
} from '../../public/ui/chat/chat-prompts.js';
import {
    MEMORY_CATEGORY_LABELS,
    renderMemoryEntries,
} from '../../public/ui/chat/chat-memory.js';

class MockElement {
    constructor(tag) {
        this.tag = tag;
        this.className = '';
        this.textContent = '';
        this.children = [];
        this.dataset = {};
        this.attributes = {};
        this.listeners = {};
        this.style = {};
        this.disabled = false;
        this.hidden = false;
        this.type = '';
        this.title = '';
    }
    append(...nodes) {
        for (const node of nodes) {
            this.children.push(node);
        }
    }
    replaceChildren(...nodes) {
        this.children = [];
        this.append(...nodes);
    }
    setAttribute(name, value) {
        this.attributes[name] = value;
    }
    addEventListener(event, handler) {
        this.listeners[event] = handler;
    }
    findAll(predicate, out = []) {
        if (predicate(this)) {
            out.push(this);
        }
        for (const child of this.children) {
            if (child instanceof MockElement) {
                child.findAll(predicate, out);
            }
        }
        return out;
    }
}

const mockDom = {
    createElement: tag => new MockElement(tag),
};

test('formatToolChip formats tool name, error and denied suffixes', () => {
    assert.equal(formatToolChip({ name: 'todoist_find_tasks', status: 'ok' }), 'Użyto narzędzia: todoist_find_tasks');
    assert.equal(formatToolChip({ name: 'todoist_find_tasks', status: 'error' }), 'Użyto narzędzia: todoist_find_tasks (błąd)');
    assert.equal(formatToolChip({ name: 'todoist_add_task', status: 'denied' }), 'Użyto narzędzia: todoist_add_task (odrzucono)');
    assert.equal(formatToolChip(null), null);
    assert.equal(formatToolChip({ name: '   ' }), null);
});

test('appendMessageTools renders span.msg-tool chip and collapses repeated tool calls', () => {
    const actions = new MockElement('div');
    const message = {
        role: 'assistant',
        content: 'Masz 2 zadania.',
        tools: [
            { name: 'todoist_find_tasks', status: 'ok' },
            { name: 'todoist_find_tasks', status: 'ok' },
        ],
    };

    const nodes = appendMessageTools(actions, message, mockDom);

    assert.equal(nodes.length, 1);
    assert.equal(actions.children.length, 1);
    assert.equal(actions.children[0].tag, 'span');
    assert.equal(actions.children[0].className, 'msg-tool');
    assert.equal(actions.children[0].textContent, 'Użyto narzędzia: todoist_find_tasks ×2');
});

test('appendMessageTools appends nothing when tools are absent or empty', () => {
    const actions = new MockElement('div');
    assert.deepEqual(appendMessageTools(actions, { role: 'assistant', content: 'Cześć' }, mockDom), []);
    assert.deepEqual(appendMessageTools(actions, { role: 'assistant', content: 'Cześć', tools: [] }, mockDom), []);
    assert.equal(actions.children.length, 0);
});

test('createApprovalCard renders tool parameters and dispatches Allow/Deny decision', async () => {
    const calls = [];
    const card = createApprovalCard(
        {
            id: 42,
            tool_name: 'todoist_add_task',
            risk: 'write',
            status: 'waiting_approval',
            arguments: { content: 'Kupić kawę jutro', due_string: 'jutro' },
        },
        async (id, decision) => {
            calls.push({ id, decision });
        },
        mockDom,
    );

    assert.ok(card);
    assert.equal(card.dataset.approvalId, '42');
    const dds = card.findAll(el => el.tag === 'dd').map(el => el.textContent);
    assert.deepEqual(dds, ['Kupić kawę jutro', 'jutro']);

    const allowBtn = card.findAll(el => el.tag === 'button' && el.dataset.decision === 'allow')[0];
    const denyBtn = card.findAll(el => el.tag === 'button' && el.dataset.decision === 'deny')[0];
    assert.ok(allowBtn);
    assert.ok(denyBtn);

    allowBtn.listeners.click();
    await new Promise(resolve => setTimeout(resolve, 0));

    assert.deepEqual(calls, [{ id: 42, decision: 'allow' }]);
    assert.equal(allowBtn.disabled, true);
    assert.equal(denyBtn.disabled, true);
});

test('renderAuditEntries renders empty state and audit rows', () => {
    const container = new MockElement('div');
    renderAuditEntries(container, [], mockDom);
    assert.equal(container.children[0].textContent, 'Brak zapisanych akcji agenta.');

    renderAuditEntries(container, [
        {
            created_at: '2026-12-08 00:10:00',
            tool_name: 'todoist_add_task',
            decision: 'allow',
            status: 'ok',
            arguments: { content: 'Kupić kawę' },
        },
        {
            created_at: '2026-12-08 00:11:00',
            tool_name: 'todoist_add_task',
            decision: 'deny',
            status: 'denied',
            arguments: { content: 'Anulowane' },
        },
    ], mockDom);

    const rows = container.findAll(el => el.tag === 'tr');
    assert.equal(rows.length, 3); // header + 2 entries
    const badges = container.findAll(el => el.className.includes('audit-badge')).map(el => el.textContent);
    assert.deepEqual(badges, ['Allow', 'Deny']);
});

test('sumSessionTokens and renderAgentResources display daily budget, writes and tool permissions', () => {
    const total = sumSessionTokens([
        { role: 'assistant', usage: { prompt_tokens: 1000, completion_tokens: 250 } },
        { role: 'assistant', usage: { prompt_tokens: 500, completion_tokens: 100 } },
    ]);
    assert.equal(total, 1850);

    const bar = new MockElement('div');
    const perms = new MockElement('div');
    renderAgentResources(
        bar,
        perms,
        {
            tokens_today: 120000,
            daily_token_budget: 150000,
            writes_today: 3,
            daily_write_limit: 15,
            tools: [
                { name: 'todoist_find_tasks', risk: 'read', description: 'Odczyt' },
                { name: 'todoist_add_task', risk: 'write', description: 'Zapis' },
            ],
        },
        total,
        mockDom,
    );

    assert.equal(bar.dataset.level, 'warn');
    const pills = bar.findAll(el => el.className === 'agent-res-pill').map(el => el.textContent);
    assert.equal(pills.length, 3);
    assert.ok(pills[1].includes('(80%)'));
    assert.equal(pills[2], 'Zapisy dziś: 3 / 15');

    const permChips = perms.findAll(el => el.className.includes('agent-perm-chip')).map(el => el.textContent);
    assert.deepEqual(permChips, [
        'todoist_find_tasks (READ · Auto)',
        'todoist_add_task (WRITE · ASK)',
    ]);
});

test('createApprovalCard renders Polish Home Assistant labels for ha_call_service', () => {
    const card = createApprovalCard(
        {
            id: 77,
            tool_name: 'ha_call_service',
            risk: 'write',
            status: 'waiting_approval',
            arguments: { domain: 'light', service: 'turn_on', entity_id: 'light.salon', brightness_pct: 80 },
        },
        async () => {},
        mockDom,
    );

    assert.ok(card);
    const dts = card.findAll(el => el.tag === 'dt').map(el => el.textContent);
    const dds = card.findAll(el => el.tag === 'dd').map(el => el.textContent);
    assert.deepEqual(dts, ['Domena HA', 'Usługa HA', 'Encja HA', 'Jasność (%)']);
    assert.deepEqual(dds, ['light', 'turn_on', 'light.salon', '80']);
});

test('appendMessageTools renders read-only taint shield chip when message.tainted is true', () => {
    const actions = new MockElement('div');
    const nodes = appendMessageTools(
        actions,
        {
            role: 'assistant',
            content: 'Podsumowanie maila.',
            tools: [{ name: 'mail_read', status: 'ok' }],
            tainted: true,
        },
        mockDom,
    );

    assert.equal(nodes.length, 2);
    assert.equal(actions.children[1].className, 'msg-taint');
    assert.equal(actions.children[1].textContent, 'Tryb tylko do odczytu (wczytano zewnętrzną treść)');
});

test('SavedPromptsStore persists added and removed prompts with default fallback', () => {
    const map = new Map();
    const fakeStorage = {
        getItem: key => (map.has(key) ? map.get(key) : null),
        setItem: (key, val) => map.set(key, String(val)),
    };

    const store = new SavedPromptsStore(fakeStorage);
    assert.equal(store.list().length, DEFAULT_AGENT_PROMPTS.length);

    const added = store.add('Przegląd tygodnia', 'Zrób zestawienie kalendarza na 3 dni i poczty z dzisiaj.');
    assert.ok(added);
    assert.equal(store.list().length, DEFAULT_AGENT_PROMPTS.length + 1);
    assert.equal(store.list()[0].title, 'Przegląd tygodnia');

    const reloaded = new SavedPromptsStore(fakeStorage);
    assert.equal(reloaded.list()[0].title, 'Przegląd tygodnia');

    const edited = reloaded.update(added.id, 'Przegląd tygodnia v2', 'Nowa treść promptu.');
    assert.ok(edited);
    assert.equal(reloaded.list()[0].title, 'Przegląd tygodnia v2');
    assert.equal(reloaded.list()[0].text, 'Nowa treść promptu.');

    reloaded.remove(added.id);
    assert.equal(reloaded.list().length, DEFAULT_AGENT_PROMPTS.length);
});

test('renderSavedPrompts renders editable inputs and send, use, save and delete buttons', () => {
    const container = new MockElement('div');
    const calls = [];
    const prompt = { id: 'p1', title: 'Poranny przegląd', text: 'Sprawdź kalendarz i Gmail.' };

    renderSavedPrompts(container, [prompt], {
        onSend: item => calls.push(['send', item.id]),
        onUse: item => calls.push(['use', item.id]),
        onSave: (item, title, text) => calls.push(['save', item.id, title, text]),
        onDelete: item => calls.push(['delete', item.id]),
    }, mockDom);

    const titleInput = container.findAll(el => el.tag === 'input')[0];
    const bodyInput = container.findAll(el => el.tag === 'textarea')[0];
    assert.equal(titleInput.value, 'Poranny przegląd');
    assert.equal(bodyInput.value, 'Sprawdź kalendarz i Gmail.');
    titleInput.value = 'Poranny przegląd 2';
    bodyInput.value = 'Zaktualizowany tekst promptu.';

    const sendBtn = container.findAll(el => el.tag === 'button' && el.dataset.action === 'send')[0];
    const useBtn = container.findAll(el => el.tag === 'button' && el.dataset.action === 'use')[0];
    const saveBtn = container.findAll(el => el.tag === 'button' && el.dataset.action === 'save')[0];
    const delBtn = container.findAll(el => el.tag === 'button' && el.dataset.action === 'delete')[0];

    sendBtn.listeners.click();
    useBtn.listeners.click();
    saveBtn.listeners.click();
    delBtn.listeners.click();

    assert.deepEqual(calls, [
        ['send', 'p1'],
        ['use', 'p1'],
        ['save', 'p1', 'Poranny przegląd 2', 'Zaktualizowany tekst promptu.'],
        ['delete', 'p1'],
    ]);
});

test('createApprovalCard displays explicit scene effect warning for HA scene.turn_on', () => {
    const card = createApprovalCard(
        {
            id: 88,
            tool_name: 'ha_call_service',
            risk: 'write',
            status: 'waiting_approval',
            arguments: { domain: 'scene', service: 'turn_on', entity_id: 'scene.salon_tv_off' },
        },
        async () => {},
        mockDom,
    );

    assert.ok(card);
    const note = card.findAll(el => el.className === 'agent-approval-scene-note')[0];
    assert.ok(note);
    assert.ok(note.textContent.includes('Tv off'));
    assert.ok(note.textContent.includes('Apple TV'));
    assert.ok(note.textContent.includes('gniazdka telewizora'));
});

test('renderMemoryEntries renders empty state, Polish category badges and edit/delete actions', () => {
    const container = new MockElement('div');
    renderMemoryEntries(container, [], {}, mockDom);
    assert.ok(container.children[0].textContent.includes('Brak zapisanych wpisów pamięci'));

    const calls = [];
    const entry = { id: 12, category: 'preference', title: 'Styl', content: 'Krótko po polsku.' };
    renderMemoryEntries(container, [entry], {
        onEdit: item => calls.push(['edit', item.id]),
        onDelete: item => calls.push(['delete', item.id]),
    }, mockDom);

    const badge = container.findAll(el => el.className === 'audit-badge')[0];
    assert.equal(badge.textContent, MEMORY_CATEGORY_LABELS.preference);

    const editBtn = container.findAll(el => el.tag === 'button' && el.dataset.action === 'edit')[0];
    const delBtn = container.findAll(el => el.tag === 'button' && el.dataset.action === 'delete')[0];
    editBtn.listeners.click();
    delBtn.listeners.click();

    assert.deepEqual(calls, [['edit', 12], ['delete', 12]]);
});

test('renderAgentResources shows approximate daily USD cost pill when provided', () => {
    const bar = new MockElement('div');
    const perms = new MockElement('div');
    renderAgentResources(
        bar,
        perms,
        {
            tokens_today: 50000,
            daily_token_budget: 200000,
            writes_today: 0,
            daily_write_limit: 15,
            estimated_cost_today_usd: 0.115,
            tools: [],
        },
        1200,
        mockDom,
    );

    const pills = bar.findAll(el => el.className === 'agent-res-pill').map(el => el.textContent);
    assert.equal(pills.length, 4);
    assert.equal(pills[3], 'Koszt dziś: ~$0.12');
});

test('extractSearchQueriesFromPrompt parses Zapytania WWW section up to 5 items', () => {
    const sample = [
        'Przygotuj prasówkę.',
        '',
        'Zapytania WWW:',
        '- najważniejsze wiadomości Polska',
        '- Poland news BBC CNN',
        '- world breaking news',
        '',
        'Dodatkowa uwaga.',
    ].join('\n');

    assert.deepEqual(extractSearchQueriesFromPrompt(sample), [
        'najważniejsze wiadomości Polska',
        'Poland news BBC CNN',
        'world breaking news',
    ]);
    assert.deepEqual(extractSearchQueriesFromPrompt('Zwykły prompt bez zapytań.'), []);
});

test('default Prasówka prompt extracts 5 targeted site: queries including BBC, CNN, Fox and ABC', () => {
    const newsPrompt = DEFAULT_AGENT_PROMPTS.find(item => item.id === 'default-news-brief');
    assert.ok(newsPrompt);

    const queries = extractSearchQueriesFromPrompt(newsPrompt.text);
    assert.equal(queries.length, 5);
    const joined = queries.join('\n');
    assert.ok(joined.includes('site:wyborcza.pl'));
    assert.ok(joined.includes('site:bbc.com'));
    assert.ok(joined.includes('site:cnn.com'));
    assert.ok(joined.includes('site:foxnews.com'));
    assert.ok(joined.includes('site:abcnews.go.com'));
});

test('SavedPromptsStore allows long prompts up to 8000 characters without truncating at 2000', () => {
    const store = new SavedPromptsStore({ getItem: () => null, setItem: () => {} });
    const longPrompt = 'A'.repeat(4200);
    const saved = store.add('Długi prompt redakcyjny', longPrompt);
    assert.ok(saved);
    assert.equal(saved.text.length, 4200);
});
