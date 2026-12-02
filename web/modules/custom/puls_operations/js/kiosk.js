/**
 * @file
 * Клиентское поведение хаба /screens, PIN-привязки /tv и автообновления инфоэкранов /sc/*.
 */
((Drupal, once) => {
  'use strict';

  /**
   * Поллинг привязки по PIN на экране /tv.
   */
  Drupal.behaviors.pulsTvPair = {
    attach(context) {
      once('puls-tv-pair', '[data-puls-tv-pair]', context).forEach((el) => {
        const pollUrl = el.getAttribute('data-poll-url') || '/api/puls/tv/poll';
        const deviceId = el.getAttribute('data-device-id') || '';
        const statusEl = el.querySelector('[data-puls-tv-status]');

        const tick = async () => {
          try {
            const sep = pollUrl.includes('?') ? '&' : '?';
            const resp = await fetch(`${pollUrl}${sep}device=${encodeURIComponent(deviceId)}`, {
              credentials: 'same-origin',
            });
            if (!resp.ok) {
              return;
            }
            const data = await resp.json();
            if (data.status === 'paired' && data.redirect) {
              if (statusEl) {
                statusEl.textContent = 'Устройство привязано! Переключение на инфоэкран...';
              }
              window.location.href = data.redirect;
            } else if (data.status === 'expired') {
              if (statusEl) {
                statusEl.textContent = 'PIN-код устарел. Обновляем код...';
              }
              window.location.reload();
            }
          } catch {
            // При временной потере сети продолжаем опрос.
          }
        };

        window.setInterval(tick, 3000);
      });
    },
  };

  /**
   * Автообновление данных цехового табло /sc/prod по JSON и периодическая перезагрузка /sc/sm.
   */
  Drupal.behaviors.pulsScreenRefresh = {
    attach(context) {
      once('puls-screen-refresh', '[data-puls-screen-refresh]', context).forEach((el) => {
        const dataUrl = el.getAttribute('data-puls-screen-refresh') || '';
        const seconds = Number(el.getAttribute('data-refresh-seconds') || '60');
        const intervalMs = Math.max(15, seconds) * 1000;

        if (!dataUrl) {
          window.setInterval(() => window.location.reload(), intervalMs);
          return;
        }

        const refresh = async () => {
          try {
            const resp = await fetch(dataUrl, { credentials: 'same-origin' });
            if (resp.status === 403) {
              window.location.href = '/tv';
              return;
            }
            if (!resp.ok) {
              return;
            }
            const json = await resp.json();
            const data = json.data || {};
            const load = data.load || {};

            const simpleMap = {
              month_label: data.month_label,
              today: data.today,
              yesterday: data.yesterday,
              current_range: data.current_range,
              updated: data.updated,
              source_label: data.source_label,
              ...load,
            };

            Object.entries(simpleMap).forEach(([key, val]) => {
              if (val === undefined || val === null) {
                return;
              }
              el.querySelectorAll(`[data-puls-field="${key}"]`).forEach((node) => {
                node.textContent = String(val);
              });
            });

            const bar = el.querySelector('[data-puls-progress-bar]');
            if (bar && load.completion_pct !== undefined) {
              const pct = Math.max(0, Math.min(100, Number(load.completion_pct) || 0));
              bar.style.width = `${pct}%`;
            }
          } catch {
            // При сбое связи сохраняем текущие показания до следующего цикла.
          }
        };

        window.setInterval(refresh, intervalMs);
      });
    },
  };

  /**
   * Переключение светлой и тёмной темы киоск-экрана с перерисовкой графиков ECharts.
   */
  Drupal.behaviors.pulsKioskTheme = {
    attach(context) {
      const storageKey = 'puls_kiosk_theme';

      const applyTheme = (root, theme) => {
        const nextTheme = theme === 'light' ? 'light' : 'dark';
        root.setAttribute('data-theme', nextTheme);

        const toggle = root.querySelector('[data-puls-kiosk-theme-toggle]');
        const label = root.querySelector('[data-puls-kiosk-theme-label]');
        if (toggle) {
          toggle.setAttribute('aria-pressed', nextTheme === 'dark' ? 'true' : 'false');
        }
        if (label) {
          label.textContent = nextTheme === 'dark' ? 'Светлая тема' : 'Тёмная тема';
        }

        // После смены CSS-токенов перерисовываем графики ECharts, чтобы обновились цвета осей и сетки.
        if (Drupal.base11Charts) {
          window.requestAnimationFrame(() => {
            root.querySelectorAll('.b11-chart[data-b11-chart-config]').forEach((chartEl) => {
              const raw = chartEl.getAttribute('data-b11-chart-config');
              if (!raw) {
                return;
              }
              try {
                Drupal.base11Charts.reload(chartEl, JSON.parse(raw));
              } catch {
                // Игнорируем некорректную JSON-конфигурацию.
              }
            });
          });
        }
      };

      once('puls-kiosk-theme-init', '[data-puls-kiosk-root]', context).forEach((root) => {
        let saved = 'dark';
        try {
          const val = window.localStorage.getItem(storageKey);
          if (val === 'light' || val === 'dark') {
            saved = val;
          }
        } catch {
          // Хранилище может быть недоступно в приватном режиме.
        }
        applyTheme(root, saved);

        const btn = root.querySelector('[data-puls-kiosk-theme-toggle]');
        if (btn) {
          btn.addEventListener('click', () => {
            const current = root.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
            const next = current === 'dark' ? 'light' : 'dark';
            try {
              window.localStorage.setItem(storageKey, next);
            } catch {
              // Игнорируем ошибку записи.
            }
            applyTheme(root, next);
          });
        }
      });
    },
  };

  /**
   * Копирование сгенерированной ссылки в буфер обмена в каталоге /screens.
   */
  Drupal.behaviors.pulsCopyKioskUrl = {
    attach(context) {
      once('puls-copy-kiosk-url', '[data-puls-copy-url]', context).forEach((btn) => {
        btn.addEventListener('click', async () => {
          const url = btn.getAttribute('data-puls-copy-url') || '';
          if (!url) {
            return;
          }
          const orig = btn.textContent;
          try {
            await navigator.clipboard.writeText(url);
            btn.textContent = 'Скопировано!';
            window.setTimeout(() => {
              btn.textContent = orig;
            }, 2000);
          } catch {
            window.prompt('Скопируйте защищённую ссылку вручную:', url);
          }
        });
      });
    },
  };
})(Drupal, once);
