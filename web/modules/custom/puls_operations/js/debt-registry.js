/**
 * @file
 * Интерактивные фильтры и вкладки операционных реестров Puls:
 * - быстрые пресет-фильтры строк таблицы по data-атрибутам;
 * - вкладки регистраций СЗР («Действующие / Продления и новые / Расширения»);
 * - подсветка связанных продлений и расширений при выборе базового свидетельства.
 */

((Drupal, once) => {
  'use strict';

  Drupal.behaviors.pulsOperationalFilters = {
    attach(context) {
      // Фильтры строк реестров (ДЗ, Банк, Склад, Регистрации).
      once('puls-reg-filter', '[data-puls-registry]', context).forEach((root) => {
        const rows = root.querySelectorAll('tbody tr[data-filterable], tbody tr[data-row-id]');
        const buttons = root.querySelectorAll('[data-puls-reg-filter]');

        buttons.forEach((btn) => {
          btn.addEventListener('click', () => {
            const mode = btn.getAttribute('data-puls-reg-filter') || 'all';
            buttons.forEach((b) => b.classList.toggle('is-active', b === btn));

            rows.forEach((row) => {
              let visible = true;
              if (mode === 'overdue') {
                visible = row.getAttribute('data-overdue') === '1';
              } else if (mode === 'legal') {
                visible = row.getAttribute('data-legal') === '1';
              } else if (mode.startsWith('acc:')) {
                const targetType = mode.slice(4);
                const rowType = row.getAttribute('data-acc-type') || '';
                visible = rowType === '' || rowType === targetType;
              } else if (mode.startsWith('rem:')) {
                const targetStatus = mode.slice(4);
                visible = row.getAttribute('data-rem-status') === targetStatus || row.getAttribute('data-has-' + targetStatus) === '1';
              } else if (mode.startsWith('alert:')) {
                const targetAlert = mode.slice(6);
                visible = row.getAttribute('data-alert-level') === targetAlert;
              }
              row.classList.toggle('is-puls-filtered-out', !visible);
            });
          });
        });
      });

      // Переключение вкладок в реестре регистраций СЗР.
      once('puls-reg-tabs', '[data-puls-tabs]', context).forEach((container) => {
        const buttons = container.querySelectorAll('[data-puls-tab-btn]');
        const panes = container.querySelectorAll('[data-puls-tab-pane]');

        buttons.forEach((btn) => {
          btn.addEventListener('click', () => {
            const target = btn.getAttribute('data-puls-tab-btn');
            buttons.forEach((b) => {
              const active = b === btn;
              b.classList.toggle('is-active', active);
              b.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panes.forEach((pane) => {
              pane.hidden = pane.getAttribute('data-puls-tab-pane') !== target;
            });
          });
        });
      });
    },
  };
})(Drupal, once);
