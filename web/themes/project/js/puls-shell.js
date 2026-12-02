/**
 * @file
 * Поведения оболочки аналитического портала Пульс.
 */

((Drupal, once) => {
  'use strict';

  function syncSidebarToggleLabel(dashboard) {
    const isCollapsed = dashboard.classList.contains('is-sidebar-collapsed');
    const label = isCollapsed ? 'Развернуть боковое меню' : 'Свернуть боковое меню';
    dashboard.querySelectorAll('[data-b11-sidebar-collapse]').forEach((btn) => {
      btn.setAttribute('title', label);
      btn.setAttribute('aria-label', label);
    });
  }

  Drupal.behaviors.pulsDashboardShell = {
    attach(context) {
      // Автоотправка верхней формы периода/предприятия при выборе в выпадающем списке.
      once('puls-context-submit', 'select[data-puls-context-submit]', context).forEach((select) => {
        select.addEventListener('change', () => {
          const form = select.closest('form');
          if (form) {
            form.submit();
          }
        });
      });

      // Синхронизация подсказки кнопки сворачивания/разворачивания бокового меню.
      once('puls-sidebar-label-sync', '.b11-dashboard', context).forEach((dashboard) => {
        syncSidebarToggleLabel(dashboard);
        dashboard.addEventListener('b11:layout-change', () => {
          syncSidebarToggleLabel(dashboard);
        });
      });
    },
  };
})(Drupal, once);
