/**
 * VENDORED from the Drupal module js/placeholders.js — identical logic.
 * Only the settings source differs: WordPress supplies
 * window.pennOnetrustPlaceholders where Drupal uses drupalSettings.
 * Keep in sync when the Drupal script changes.
 */

(function () {
  'use strict';

  var DEFAULTS = {
    enabled: false,
    suppressed: false,
    category: 'C0004',
    heading: 'Content blocked by cookie preferences',
    message: 'Update your cookie preferences to view this embedded content.',
    buttonLabel: 'Manage cookie preferences'
  };

  function settings() {
    var configured = window.pennOnetrustPlaceholders || {};
    return Object.assign({}, DEFAULTS, configured);
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function activeGroups(eventGroups) {
    if (Array.isArray(eventGroups)) {
      return eventGroups;
    }
    return String(window.OnetrustActiveGroups || window.OptanonActiveGroups || '')
      .split(',')
      .filter(Boolean);
  }

  function hasConsent(category, eventGroups) {
    return activeGroups(eventGroups).indexOf(category) !== -1;
  }

  function categoryFromElement(element) {
    var category = element.getAttribute('data-onetrust-category');
    if (category) {
      return category;
    }
    var match = String(element.className || '').match(/\boptanon-category-(C\d{4})\b/i);
    return match ? match[1].toUpperCase() : settings().category;
  }

  function isUtilityIframe(iframe) {
    var width = iframe.getAttribute('width');
    var height = iframe.getAttribute('height');
    var style = String(iframe.getAttribute('style') || '').toLowerCase();

    return iframe.hidden ||
      iframe.getAttribute('aria-hidden') === 'true' ||
      (width === '0' && height === '0') ||
      style.indexOf('display:none') !== -1 ||
      style.indexOf('display: none') !== -1 ||
      style.indexOf('visibility:hidden') !== -1 ||
      style.indexOf('visibility: hidden') !== -1;
  }

  function isBlockedIframe(iframe) {
    return iframe.matches('iframe[data-src][class*="optanon-category-"]') &&
      !iframe.closest('[data-penn-onetrust-placeholder="true"]') &&
      !isUtilityIframe(iframe);
  }

  function buildMessage(config) {
    var message = document.createElement('div');
    message.className = 'penn-onetrust-placeholder__message';
    message.setAttribute('role', 'status');
    message.innerHTML = ''
      + '<p class="penn-onetrust-placeholder__heading">' + escapeHtml(config.heading) + '</p>'
      + '<p class="penn-onetrust-placeholder__text">' + escapeHtml(config.message) + '</p>'
      + '<button type="button" class="penn-onetrust-placeholder__button" data-penn-onetrust-preferences>'
      + escapeHtml(config.buttonLabel)
      + '</button>';
    return message;
  }

  function decorateBlockedIframes() {
    var config = settings();
    if (!config.enabled || config.suppressed) {
      return;
    }

    document.querySelectorAll('iframe[data-src][class*="optanon-category-"]').forEach(function (iframe) {
      if (!isBlockedIframe(iframe)) {
        return;
      }

      var wrapper = document.createElement('div');
      wrapper.className = 'penn-onetrust-placeholder';
      wrapper.setAttribute('data-penn-onetrust-placeholder', 'true');
      wrapper.setAttribute('data-penn-onetrust-runtime', 'true');
      wrapper.setAttribute('data-onetrust-category', categoryFromElement(iframe));

      iframe.parentNode.insertBefore(wrapper, iframe);
      wrapper.appendChild(buildMessage(config));
      wrapper.appendChild(iframe);
    });
  }

  function updatePlaceholders(eventGroups) {
    decorateBlockedIframes();

    document.querySelectorAll('[data-penn-onetrust-placeholder="true"]').forEach(function (wrapper) {
      var category = wrapper.getAttribute('data-onetrust-category') || 'C0004';
      // When the banner is suppressed (non-production host), OneTrust never
      // loads and can never grant consent: load everything so the site under
      // test behaves as fully consented.
      var consented = settings().suppressed || hasConsent(category, eventGroups);
      var message = wrapper.querySelector('.penn-onetrust-placeholder__message');
      var iframe = wrapper.querySelector('iframe[data-src]');

      wrapper.classList.toggle('is-consented', consented);
      if (message) {
        message.hidden = consented;
      }
      if (!iframe) {
        return;
      }
      if (consented && iframe.getAttribute('src') !== iframe.getAttribute('data-src')) {
        iframe.setAttribute('src', iframe.getAttribute('data-src'));
      }
      if (!consented && iframe.getAttribute('src') === iframe.getAttribute('data-src')) {
        iframe.removeAttribute('src');
      }
    });
  }

  function openPreferences() {
    if (window.OneTrust && typeof window.OneTrust.ToggleInfoDisplay === 'function') {
      window.OneTrust.ToggleInfoDisplay();
      return;
    }
    if (window.Optanon && typeof window.Optanon.ToggleInfoDisplay === 'function') {
      window.Optanon.ToggleInfoDisplay();
    }
  }

  document.addEventListener('click', function (event) {
    if (event.target.closest('[data-penn-onetrust-preferences]')) {
      event.preventDefault();
      openPreferences();
    }
  });

  window.addEventListener('OneTrustGroupsUpdated', function (event) {
    updatePlaceholders(event.detail);
  });
  window.addEventListener('OTConsentApplied', function () {
    updatePlaceholders();
  });

  if (window.MutationObserver) {
    new MutationObserver(function () {
      updatePlaceholders();
    }).observe(document.documentElement, {
      childList: true,
      subtree: true
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      updatePlaceholders();
    });
  }
  else {
    updatePlaceholders();
  }
})();
