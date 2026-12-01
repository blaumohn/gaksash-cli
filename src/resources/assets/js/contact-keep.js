/*
 * Keeps contact form input across an accidental reload.
 *
 * Form page: form[data-contact-form] names its schema fields in
 * data-contact-fields (space separated). The script restores saved
 * values into empty fields and saves the named fields on every input
 * event in sessionStorage under "contact-form:" plus the path of the
 * resolved form action. CAPTCHA fields are never saved.
 *
 * Confirmation page: an element [data-contact-done] removes the entry
 * "contact-form:" plus location.pathname.
 *
 * Storage errors and broken entries are ignored; the form stays usable.
 */
(function () {
  'use strict';

  var PREFIX = 'contact-form:';
  var SKIPPED = ['captcha_id', 'captcha_answer'];

  function storage() {
    try {
      return window.sessionStorage || null;
    } catch {
      return null;
    }
  }

  function fieldNames(form) {
    var names = (form.getAttribute('data-contact-fields') || '')
      .split(/\s+/);
    return names.filter(function (name) {
      return name !== '' && SKIPPED.indexOf(name) === -1;
    });
  }

  function fieldOf(form, name) {
    var element = form.elements.namedItem(name);
    return element && typeof element.value === 'string'
      ? element
      : null;
  }

  function readSaved(store, key) {
    try {
      var data = JSON.parse(store.getItem(key));
      if (data && typeof data === 'object' && !Array.isArray(data)) {
        return data;
      }
    } catch {
      return null;
    }
    return null;
  }

  function restore(form, names, store, key) {
    var saved = readSaved(store, key);
    if (saved === null) {
      return;
    }
    names.forEach(function (name) {
      var element = fieldOf(form, name);
      var value = saved[name];
      if (element && element.value === '' && typeof value === 'string') {
        element.value = value;
      }
    });
  }

  function save(form, names, store, key) {
    var data = {};
    names.forEach(function (name) {
      var element = fieldOf(form, name);
      if (element) {
        data[name] = element.value;
      }
    });
    try {
      store.setItem(key, JSON.stringify(data));
    } catch {
      // Storage full or blocked: keep the form usable.
    }
  }

  function keepForm(form) {
    var store = storage();
    if (store === null) {
      return;
    }
    var key = PREFIX + new URL(form.action, location.href).pathname;
    var names = fieldNames(form);
    restore(form, names, store, key);
    form.addEventListener('input', function () {
      save(form, names, store, key);
    });
  }

  function forgetSent() {
    var store = storage();
    if (store === null) {
      return;
    }
    try {
      store.removeItem(PREFIX + location.pathname);
    } catch {
      // Storage blocked: nothing to remove.
    }
  }

  try {
    var form = document.querySelector('form[data-contact-form]');
    if (form && form.hasAttribute('data-contact-fields')) {
      keepForm(form);
    }
    if (document.querySelector('[data-contact-done]')) {
      forgetSent();
    }
  } catch {
    // Never break the page.
  }
})();
