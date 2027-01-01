import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

/** Kurdish and Arabic digits typed in a form (resources/zanix/zanix-erp.js) reach the screen's own state, not only the page. */
test('digits typed as ١٢٣ or ۱۲۳ become 123 and React still sees a change', () => {
    class Input {
        #v = '';
        type = 'text';
        selectionStart = 0;
        selectionEnd = 0;
        get value() { return this.#v; }
        set value(v) { this.#v = v; }
        attributes = [];
        hasAttribute(name) { return this.attributes.includes(name); }
        setSelectionRange() {}
    }
    class TextArea extends Input {}
    let onInput;
    const document = { addEventListener: (name, fn) => { if (name === 'input') onInput ??= fn; }, documentElement: { getAttribute: () => null, classList: { contains: () => false } } };
    const context = { document, HTMLInputElement: Input, HTMLTextAreaElement: TextArea, Object, String };
    context.window = context;
    vm.runInNewContext(readFileSync(new URL('../../resources/zanix/zanix-erp.js', import.meta.url), 'utf8'), context);

    for (const typed of ['١٢٣', '۱۲۳']) {
        const el = new Input();
        // As React does: its own setter on the field remembers what was set through it.
        let seen = '';
        Object.defineProperty(el, 'value', {
            get: () => Reflect.get(Input.prototype, 'value', el),
            set: (v) => { seen = v; Reflect.set(Input.prototype, 'value', v, el); },
        });
        Reflect.set(Input.prototype, 'value', typed, el); // the browser, as the user types
        onInput({ target: el });
        assert.equal(el.value, '123');
        assert.notEqual(seen, el.value, 'React compares the two: equal means "nothing changed"');
    }

    // Another system's password (a customer's private details) stays as it was typed.
    const secret = new TextArea();
    secret.attributes.push('data-as-typed');
    secret.value = 'p٣ss';
    onInput({ target: secret });
    assert.equal(secret.value, 'p٣ss');
});
