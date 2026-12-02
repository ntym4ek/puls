/**
 * @file
 * Клиентские пресеты и быстрое выделение чекбоксов матрицы доступа (puls_core/access-matrix).
 */
((Drupal, once) => {
  'use strict';

  /**
   * Отмечает переданный набор чекбоксов в пределах формы.
   *
   * @param {HTMLFormElement} form
   * @param {string[]|null} widgetIds
   *   Если передан null — отмечает или снимает все чекбоксы виджетов.
   * @param {boolean} checked
   */
  function applyWidgetsSelection(form, widgetIds, checked = true) {
    const allowedSet = widgetIds ? new Set(widgetIds) : null;
    form.querySelectorAll('input[type="checkbox"][data-puls-widget-id]').forEach((cb) => {
      if (allowedSet) {
        cb.checked = allowedSet.has(cb.dataset.pulsWidgetId);
      } else {
        cb.checked = checked;
      }
    });
  }

  Drupal.behaviors.pulsAccessMatrix = {
    attach(context) {
      once('puls-access-presets', '[data-puls-preset-widgets]', context).forEach((btn) => {
        btn.addEventListener('click', (event) => {
          event.preventDefault();
          const form = btn.closest('form');
          if (!form) return;
          try {
            const ids = JSON.parse(btn.getAttribute('data-puls-preset-widgets') || '[]');
            applyWidgetsSelection(form, Array.isArray(ids) ? ids : []);
          } catch {
            // Игнорируем некорректный JSON пресета.
          }
        });
      });

      once('puls-access-toggle-all', '[data-puls-toggle-target]', context).forEach((btn) => {
        btn.addEventListener('click', (event) => {
          event.preventDefault();
          const form = btn.closest('form');
          if (!form) return;
          const target = btn.getAttribute('data-puls-toggle-target');
          const state = btn.getAttribute('data-puls-toggle-state') === '1';

          if (target === 'widgets') {
            applyWidgetsSelection(form, null, state);
          } else if (target === 'companies') {
            form.querySelectorAll('input[type="checkbox"][name^="companies["]').forEach((cb) => {
              cb.checked = state;
            });
          } else if (target === 'users') {
            form.querySelectorAll('input[type="checkbox"][name^="users["]').forEach((cb) => {
              cb.checked = state;
            });
          }
        });
      });
    },
  };
})(Drupal, once);
