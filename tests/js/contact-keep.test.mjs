// Tests for src/resources/assets/js/contact-keep.js with a minimal DOM.
// The script runs via node:vm with the globals it uses in the browser.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SCRIPT = readFileSync(
  new URL('../../src/resources/assets/js/contact-keep.js', import.meta.url),
  'utf8'
);
const ORIGIN = 'https://example.test';

function storageFrom(entries = {}) {
  const map = new Map(Object.entries(entries));
  return {
    map,
    getItem: (key) => (map.has(key) ? map.get(key) : null),
    setItem: (key, value) => {
      map.set(key, String(value));
    },
    removeItem: (key) => {
      map.delete(key);
    }
  };
}

function throwingStorage() {
  const fail = () => {
    throw new Error('SecurityError');
  };
  return { getItem: fail, setItem: fail, removeItem: fail };
}

function formWith({ action, fields, values = {} }) {
  const names = ['name', 'email', 'message', 'captcha_id', 'captcha_answer'];
  const elements = new Map(
    names.map((name) => [name, { name, value: values[name] ?? '' }])
  );
  const listeners = [];
  const attributes = new Map([['data-contact-form', '']]);
  if (fields !== undefined) {
    attributes.set('data-contact-fields', fields);
  }
  return {
    action: new URL(action, ORIGIN).href,
    elements: {
      namedItem: (name) => elements.get(name) ?? null
    },
    field: (name) => elements.get(name),
    getAttribute: (name) => (attributes.has(name) ? attributes.get(name) : null),
    hasAttribute: (name) => attributes.has(name),
    addEventListener: (type, listener) => {
      if (type === 'input') {
        listeners.push(listener);
      }
    },
    type(name, value) {
      elements.get(name).value = value;
      listeners.forEach((listener) => listener({ type: 'input', target: elements.get(name) }));
    }
  };
}

function run({ form = null, done = false, pathname = '/', storage }) {
  const document = {
    querySelector(selector) {
      if (selector === 'form[data-contact-form]') {
        return form;
      }
      if (selector === '[data-contact-done]') {
        return done ? {} : null;
      }
      return null;
    }
  };
  const location = { href: ORIGIN + pathname, pathname };
  const window = {};
  Object.defineProperty(window, 'sessionStorage', {
    get() {
      if (storage === 'blocked') {
        throw new Error('SecurityError');
      }
      return storage;
    }
  });
  const context = vm.createContext({
    window,
    document,
    location,
    URL,
    get sessionStorage() {
      return window.sessionStorage;
    }
  });
  vm.runInContext(SCRIPT, context);
  return context;
}

test('saved values fill empty fields', () => {
  const storage = storageFrom({
    'contact-form:/sub/contact': JSON.stringify({
      name: 'Erika',
      email: 'erika@example.com',
      message: 'Guten Tag'
    })
  });
  const form = formWith({
    action: '/sub/contact',
    fields: 'name email message'
  });

  run({ form, pathname: '/sub/contact', storage });

  assert.equal(form.field('name').value, 'Erika');
  assert.equal(form.field('email').value, 'erika@example.com');
  assert.equal(form.field('message').value, 'Guten Tag');
});

test('a value set by the server stays', () => {
  const storage = storageFrom({
    'contact-form:/contact': JSON.stringify({
      name: 'Gespeichert',
      email: 'alt@example.com'
    })
  });
  const form = formWith({
    action: '/contact?lang=de',
    fields: 'name email message',
    values: { name: 'Vom Server' }
  });

  run({ form, pathname: '/contact', storage });

  assert.equal(form.field('name').value, 'Vom Server');
  assert.equal(form.field('email').value, 'alt@example.com');
  assert.equal(form.field('message').value, '');
});

test('input saves the named schema fields, never the captcha', () => {
  const storage = storageFrom();
  const form = formWith({
    action: '/kontakt/?lang=de',
    fields: 'name email message captcha_id captcha_answer',
    values: { captcha_id: 'abc_123' }
  });

  run({ form, pathname: '/kontakt/', storage });
  form.type('name', 'Max');
  form.type('captcha_answer', 'geheim');
  form.type('message', 'Hallo');

  assert.deepEqual([...storage.map.keys()], ['contact-form:/kontakt/']);
  assert.deepEqual(JSON.parse(storage.map.get('contact-form:/kontakt/')), {
    name: 'Max',
    email: '',
    message: 'Hallo'
  });
});

test('the confirmation page removes only its own entry', () => {
  const storage = storageFrom({
    'contact-form:/sub/contact': '{"name":"Max"}',
    'contact-form:/other': '{"name":"Erika"}',
    unrelated: 'x'
  });

  run({ done: true, pathname: '/sub/contact', storage });

  assert.deepEqual([...storage.map.keys()].sort(), [
    'contact-form:/other',
    'unrelated'
  ]);
});

test('throwing sessionStorage breaks neither loading nor input', () => {
  for (const storage of ['blocked', throwingStorage()]) {
    const form = formWith({
      action: '/contact',
      fields: 'name email message'
    });

    assert.doesNotThrow(() => run({ form, done: true, pathname: '/contact', storage }));
    assert.doesNotThrow(() => form.type('name', 'Max'));
    assert.equal(form.field('name').value, 'Max');
  }
});

test('a broken entry throws nothing and leaves the fields empty', () => {
  for (const saved of ['{kein json', '["Max"]', 'null', '"Max"', '42']) {
    const storage = storageFrom({ 'contact-form:/contact': saved });
    const form = formWith({
      action: '/contact',
      fields: 'name email message'
    });

    assert.doesNotThrow(() => run({ form, pathname: '/contact', storage }));
    assert.equal(form.field('name').value, '');
    assert.equal(form.field('email').value, '');
    assert.equal(form.field('message').value, '');
  }
});

test('without markers the script does nothing', () => {
  const storage = storageFrom({ 'contact-form:/': '{"name":"Max"}' });
  const form = formWith({ action: '/', values: {} });

  run({ form, pathname: '/', storage });
  form.type('name', 'Erika');

  assert.deepEqual([...storage.map.entries()], [
    ['contact-form:/', '{"name":"Max"}']
  ]);
});
