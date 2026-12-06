import test from 'node:test';
import assert from 'node:assert/strict';
import { formatToolChip, appendMessageTools } from '../../public/ui/chat/chat-tools.js';

class MockElement {
    constructor(tag) {
        this.tag = tag;
        this.className = '';
        this.textContent = '';
        this.children = [];
    }
    append(child) {
        this.children.push(child);
    }
}

const mockDom = {
    createElement: tag => new MockElement(tag),
};

test('formatToolChip formats tool name and error suffix', () => {
    assert.equal(formatToolChip({ name: 'todoist_find_tasks', status: 'ok' }), 'Użyto narzędzia: todoist_find_tasks');
    assert.equal(formatToolChip({ name: 'todoist_find_tasks', status: 'error' }), 'Użyto narzędzia: todoist_find_tasks (błąd)');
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
