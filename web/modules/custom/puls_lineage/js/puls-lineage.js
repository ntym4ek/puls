//<editor-fold defaultstate="collapsed" desc="Описание: клиентский контроллер модального окна диагностики Data Lineage">
// Назначение: перехватывает клик по кнопкам [data-puls-lineage-open] на карточках и KPI-полосах,
// запрашивает /api/puls/widget/{widget_id}/lineage с текущим контекстом (company, year, month + фильтры URL)
// и рендерит 3 вкладки диагностики (Обзор и источники, Файлы 1С, SQL-трассировка) + копирование Markdown-отчёта.
//</editor-fold>

((Drupal, once) => {
  'use strict';

  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function openDialog(dialog) {
    if (!dialog) {
      return;
    }
    if (typeof dialog.showModal === 'function') {
      if (!dialog.open) {
        dialog.showModal();
      }
    } else {
      dialog.setAttribute('open', 'open');
    }
  }

  function formatSelectors(selectors) {
    if (!selectors) {
      return '';
    }
    const chips = [];
    const labels = {
      metric_code: 'metric_code',
      domain: 'domain',
      flow_dir: 'flow_dir',
      source_system: 'source',
      record_type: 'type',
    };
    Object.keys(labels).forEach((key) => {
      const vals = selectors[key] || [];
      if (vals.length > 0) {
        chips.push(`<span class="puls-lineage__chip"><strong>${labels[key]}:</strong> ${escapeHtml(vals.join(', '))}</span>`);
      }
    });
    return chips.join(' ');
  }

  function originBadgeClass(kind) {
    if (kind === 'manual') {
      return 'puls-lineage__badge--manual';
    }
    if (kind === 'erp') {
      return 'puls-lineage__badge--erp';
    }
    if (kind === 'buh') {
      return 'puls-lineage__badge--buh';
    }
    if (kind === 'cbr') {
      return 'puls-lineage__badge--cbr';
    }
    return '';
  }

  function renderSummary(lineage) {
    const ctx = lineage.context || {};
    const w = lineage.widget || {};
    const reqComp = ctx.requested_company || {};
    const effComps = (ctx.effective_companies || []).map((c) => `${c.name} (${c.code})`).join(', ');
    const cardSource = lineage.card_data_source || null;
    const cardSourceBadge = cardSource && cardSource.tooltip_text
      ? `<span class="puls-lineage__badge ${originBadgeClass(cardSource.kind)}"><strong>Источник на карточке:</strong> ${escapeHtml(cardSource.tooltip_text)}</span>`
      : '';
    const fallbackBadge = ctx.has_fallback
      ? '<span class="puls-lineage__badge puls-lineage__badge--warn">Сработал fallback</span>'
      : '';
    const delegationBlock = ctx.delegation_note
      ? `<div class="puls-lineage__notice">${escapeHtml(ctx.delegation_note)}</div>`
      : '';

    return `
      <div class="puls-lineage__badges">
        <span class="puls-lineage__badge"><strong>Раздел:</strong> ${escapeHtml(w.section_title)} (${escapeHtml(w.section_id)})</span>
        <span class="puls-lineage__badge"><strong>Контекст:</strong> ${escapeHtml(reqComp.name)} (${escapeHtml(reqComp.code)})</span>
        <span class="puls-lineage__badge"><strong>Период:</strong> ${escapeHtml(ctx.period_label)}</span>
        <span class="puls-lineage__badge"><strong>SQL:</strong> ${escapeHtml(ctx.query_count)} (${escapeHtml(ctx.trace_ms)} мс)</span>
        ${effComps ? `<span class="puls-lineage__badge"><strong>БД company_id:</strong> ${escapeHtml(effComps)}</span>` : ''}
        ${cardSourceBadge}
        ${fallbackBadge}
      </div>
      ${delegationBlock}
      ${w.lineage_note ? `<div class="puls-lineage__notice">${escapeHtml(w.lineage_note)}</div>` : ''}
    `;
  }

  function renderBreakdownSection(breakdown) {
    if (!breakdown || !breakdown.length) {
      return '<p class="puls-dialog__hint">В выбранном периоде и контексте строки данных в аналитических витринах не найдены.</p>';
    }

    return `<div class="table-responsive"><table class="table table--compact table--striped puls-lineage__table">
      <thead>
        <tr>
          <th>Часть виджета</th>
          <th>Источник</th>
          <th>Таблица и срез БД</th>
          <th>Откуда пришли данные (импорт 1С / ручной ввод)</th>
          <th class="puls-num">Записей / период</th>
        </tr>
      </thead>
      <tbody>
        ${breakdown.map((item) => {
          const filtersHtml = (item.db_filters || []).map((f) => `<span class="puls-lineage__chip">${escapeHtml(f)}</span>`).join(' ');
          const streams = item.streams || [];
          const streamsHtml = streams.length
            ? `<ul class="puls-lineage__origin-list">${streams.map((st) => {
                const log = st.last_log;
                const logText = log
                  ? `посл. файл: <code>${escapeHtml(log.filename)}</code> (${escapeHtml(log.created_formatted)}, ${escapeHtml(log.status)}, записей: ${escapeHtml(log.records)})`
                  : 'в журнале puls_import_log загрузок пока нет';
                return `<li>
                  <strong>${escapeHtml(st.title)}</strong> (<code>${escapeHtml(st.id)}</code>)
                  <div class="puls-lineage__subtext">Маска: <code>${escapeHtml(st.mask)}</code> · ${escapeHtml(st.handler)}</div>
                  <div class="puls-lineage__subtext">${logText}</div>
                </li>`;
              }).join('')}</ul>`
            : '';

          const dateSpan = item.date_from && item.date_from !== '—'
            ? `${escapeHtml(item.date_from)} – ${escapeHtml(item.date_to)}`
            : '—';
          const updText = item.updated_formatted && item.updated_formatted !== '—'
            ? `<div class="puls-lineage__subtext">обн. ${escapeHtml(item.updated_formatted)}</div>`
            : '';

          return `<tr>
            <td><strong>${escapeHtml(item.part_label)}</strong></td>
            <td><span class="puls-lineage__badge ${originBadgeClass(item.origin_kind)}">${escapeHtml(item.origin_label)}</span></td>
            <td>
              <code>${escapeHtml(item.table)}</code>
              <div>${filtersHtml}</div>
            </td>
            <td>
              <div>${escapeHtml(item.mechanism)}</div>
              ${streamsHtml}
            </td>
            <td class="puls-num tabular-nums">
              <strong>${escapeHtml(item.records_count)}</strong>
              <div class="puls-lineage__subtext">${dateSpan}</div>
              ${updText}
            </td>
          </tr>`;
        }).join('')}
      </tbody>
    </table></div>`;
  }

  function renderOverviewTab(lineage) {
    const breakdown = lineage.source_breakdown || [];
    const chain = lineage.code_chain || [];
    const factTables = lineage.fact_tables || [];
    const dictTables = lineage.dictionary_tables || [];
    const manual = lineage.manual || {};
    const apis = lineage.external_apis || [];

    const chainHtml = chain.length
      ? `<ol class="puls-lineage__chain">${chain.map((node, idx) => `
          <li class="puls-lineage__chain-item">
            <div class="puls-lineage__chain-head">
              <span class="puls-lineage__step">${idx + 1}</span>
              <span class="puls-lineage__role">${escapeHtml(node.role)}</span>
              <code>${escapeHtml(node.short_class)}::${escapeHtml(node.method)}()</code>
              <span class="puls-lineage__loc">${escapeHtml(node.file)}:${escapeHtml(node.line)}</span>
            </div>
            ${node.doc ? `<div class="puls-lineage__doc">${escapeHtml(node.doc)}</div>` : ''}
          </li>`).join('')}</ol>`
      : '<p class="puls-dialog__hint">Цепочка PHP-методов не зафиксировала запросов к аналитическим таблицам БД.</p>';

    const factHtml = factTables.length
      ? `<div class="table-responsive"><table class="table table--compact table--striped puls-lineage__table">
          <thead>
            <tr>
              <th>Витрина / реестр</th>
              <th>Фильтры в SQL</th>
              <th class="puls-num">Запросов</th>
              <th class="puls-num">Строк</th>
              <th>Статус</th>
            </tr>
          </thead>
          <tbody>
            ${factTables.map((t) => {
              const statusCls = t.has_non_empty_result ? 'ok' : 'warn';
              const statusText = t.has_non_empty_result ? 'Есть данные' : 'Пусто (fallback / нет записей)';
              return `<tr>
                <td>
                  <code>${escapeHtml(t.table)}</code>
                  <div class="puls-lineage__subtext">${escapeHtml(t.label)}</div>
                </td>
                <td>${formatSelectors(t.selectors) || '<span class="puls-lineage__subtext">—</span>'}</td>
                <td class="puls-num tabular-nums">${escapeHtml(t.query_count)}</td>
                <td class="puls-num tabular-nums">${escapeHtml(t.total_rows)}</td>
                <td><span class="puls-lineage__badge puls-lineage__badge--${statusCls}">${statusText}</span></td>
              </tr>`;
            }).join('')}
          </tbody>
        </table></div>`
      : '<p class="puls-dialog__hint">Обращения к витринам фактов и реестрам не зафиксированы.</p>';

    const dictHtml = dictTables.length
      ? `<div class="puls-lineage__badges">${dictTables.map((t) => `
          <span class="puls-lineage__badge"><code>${escapeHtml(t.table)}</code> — ${escapeHtml(t.label)} (${escapeHtml(t.query_count)})</span>
        `).join('')}</div>`
      : '<p class="puls-dialog__hint">Справочники через SQL JOIN не подключались.</p>';

    const manualRecords = manual.manual_records || [];
    const manualHtml = `
      <div class="puls-lineage__badges">
        <span class="puls-lineage__badge">Флаг редактируемости: <strong>${manual.editable_flag ? 'Да' : 'Нет'}</strong></span>
        <span class="puls-lineage__badge">Редактор Excel: <strong>${manual.has_grid_schema ? 'Подключён' : 'Нет'}</strong></span>
        ${manual.supports_sheet ? '<span class="puls-lineage__badge puls-lineage__badge--manual">Произвольная таблица Excel (sheet)</span>' : ''}
      </div>
      ${manualRecords.length ? `<ul class="puls-lineage__list">${manualRecords.map((m) => `
        <li>
          <code>${escapeHtml(m.table)}</code>: <strong>${escapeHtml(m.count)}</strong> записей
          ${m.updated_formatted && m.updated_formatted !== '—' ? ` (обновлено ${escapeHtml(m.updated_formatted)})` : ''}
          — ${escapeHtml(m.note)}
        </li>`).join('')}</ul>` : '<p class="puls-dialog__hint">Ручных записей/перекрытий за выбранный год не обнаружено.</p>'}
    `;

    const apisHtml = apis.length
      ? `<div class="puls-lineage__section">
          <h3 class="puls-lineage__section-title">Внешние API</h3>
          <ul class="puls-lineage__list">${apis.map((a) => `
            <li><strong>${escapeHtml(a.name)}</strong> — <code>${escapeHtml(a.endpoint)}</code><div class="puls-lineage__subtext">${escapeHtml(a.note)}</div></li>
          `).join('')}</ul>
        </div>`
      : '';

    return `
      <div class="puls-lineage__section">
        <h3 class="puls-lineage__section-title">Откуда берутся данные по частям виджета</h3>
        ${renderBreakdownSection(breakdown)}
      </div>
      <div class="puls-lineage__section">
        <h3 class="puls-lineage__section-title">Цепочка формирования в коде (PHP)</h3>
        ${chainHtml}
      </div>
      <div class="puls-lineage__section">
        <h3 class="puls-lineage__section-title">Таблицы фактов и реестры БД</h3>
        ${factHtml}
      </div>
      <div class="puls-lineage__section">
        <h3 class="puls-lineage__section-title">Ручной ввод и защита от перезаписи 1С</h3>
        ${manualHtml}
      </div>
      <div class="puls-lineage__section">
        <h3 class="puls-lineage__section-title">Связанные справочники БД</h3>
        ${dictHtml}
      </div>
      ${apisHtml}
    `;
  }

  function renderStreamGroup(title, streams) {
    if (!streams || !streams.length) {
      return '';
    }
    return `
      <div class="puls-lineage__section">
        <h3 class="puls-lineage__section-title">${escapeHtml(title)}</h3>
        <div class="puls-lineage__streams">
          ${streams.map((st) => {
            const logs = st.recent_logs || [];
            const pendingHtml = st.pending_count > 0
              ? `<span class="puls-lineage__badge puls-lineage__badge--warn">В очереди обмена: ${escapeHtml(st.pending_count)} (${escapeHtml((st.pending_files || []).join(', '))})</span>`
              : '<span class="puls-lineage__badge">В очереди обмена: 0</span>';
            const logsHtml = logs.length
              ? `<div class="table-responsive"><table class="table table--compact table--striped puls-lineage__table">
                  <thead>
                    <tr>
                      <th>Файл импорта</th>
                      <th>Дата</th>
                      <th>Статус</th>
                      <th class="puls-num">Записей</th>
                      <th>Архив / сообщение</th>
                    </tr>
                  </thead>
                  <tbody>
                    ${logs.map((l) => {
                      const stCls = l.status === 'success' ? 'ok' : 'error';
                      return `<tr>
                        <td><code>${escapeHtml(l.filename)}</code></td>
                        <td>${escapeHtml(l.created_formatted)}</td>
                        <td><span class="puls-lineage__badge puls-lineage__badge--${stCls}">${escapeHtml(l.status)}</span></td>
                        <td class="puls-num tabular-nums">${escapeHtml(l.records)}</td>
                        <td>
                          ${l.archive_path ? `<code>${escapeHtml(l.archive_path)}</code>` : ''}
                          ${l.message ? `<div class="puls-lineage__subtext">${escapeHtml(l.message)}</div>` : ''}
                        </td>
                      </tr>`;
                    }).join('')}
                  </tbody>
                </table></div>`
              : '<p class="puls-dialog__hint">В журнале puls_import_log ещё нет записей по этому потоку.</p>';

            return `
              <div class="puls-lineage__stream-card">
                <div class="puls-lineage__stream-head">
                  <div>
                    <strong>${escapeHtml(st.title)}</strong>
                    <span class="puls-lineage__badge">${escapeHtml(st.id)}</span>
                    <span class="puls-lineage__badge">${escapeHtml(st.queue)}</span>
                  </div>
                  ${pendingHtml}
                </div>
                <div class="puls-lineage__stream-meta">
                  <span><strong>Маска файла:</strong> <code>${escapeHtml(st.mask)}</code></span>
                  <span><strong>Архив:</strong> <code>${escapeHtml(st.archive)}</code></span>
                  <span><strong>Обработчик:</strong> <code>${escapeHtml(st.handler)}</code></span>
                  <span><strong>Таблицы:</strong> <code>${escapeHtml((st.matched_tables || []).join(', '))}</code></span>
                </div>
                ${logsHtml}
              </div>`;
          }).join('')}
        </div>
      </div>
    `;
  }

  function renderStreamsTab(lineage) {
    const streams = lineage.streams || {};
    const factStreams = streams.fact_streams || [];
    const dictStreams = streams.dictionary_streams || [];
    if (!factStreams.length && !dictStreams.length) {
      return '<p class="puls-dialog__hint">Связанные потоки 1С-импорта не обнаружены — вероятно, виджет работает на ручном вводе из Excel или агрегирует вычисляемые данные.</p>';
    }
    return renderStreamGroup('Основные потоки фактов и реестров (last_queue)', factStreams)
      + renderStreamGroup('Потоки связанных справочников (first_queue)', dictStreams);
  }

  function renderQueriesTab(lineage) {
    const queries = lineage.queries || [];
    if (!queries.length) {
      return '<p class="puls-dialog__hint">SQL-запросы к аналитическим таблицам не перехвачены.</p>';
    }
    return `
      <div class="puls-lineage__queries">
        ${queries.map((q) => {
          const rowsBadge = q.row_count === null
            ? '<span class="puls-lineage__badge">строки: н/д</span>'
            : `<span class="puls-lineage__badge puls-lineage__badge--${q.row_count > 0 ? 'ok' : 'warn'}">строк: ${escapeHtml(q.row_count)}</span>`;
          return `
            <div class="puls-lineage__query-card">
              <div class="puls-lineage__query-head">
                <div>
                  <strong>SQL #${escapeHtml(q.index)}</strong>
                  <code>${escapeHtml((q.primary_tables || []).join(', '))}</code>
                  ${q.joined_tables && q.joined_tables.length ? `<span class="puls-lineage__subtext">+ JOIN ${escapeHtml(q.joined_tables.join(', '))}</span>` : ''}
                </div>
                <div class="puls-lineage__badges">
                  ${rowsBadge}
                  <span class="puls-lineage__badge">${escapeHtml(q.elapsed_ms)} мс</span>
                </div>
              </div>
              <div class="puls-lineage__query-call">${escapeHtml(q.call_chain)}</div>
              <pre class="puls-lineage__sql"><code>${escapeHtml(q.sql)}</code></pre>
            </div>`;
        }).join('')}
      </div>
    `;
  }

  Drupal.behaviors.pulsLineageInspector = {
    attach(context) {
      const dialog = document.getElementById('puls-lineage-dialog');
      if (!dialog) {
        return;
      }

      once('puls-lineage-dialog-init', '#puls-lineage-dialog', context).forEach((dlg) => {
        const tabs = dlg.querySelectorAll('[data-puls-lineage-tab]');
        const panes = dlg.querySelectorAll('[data-puls-lineage-pane]');
        const copyBtn = dlg.querySelector('[data-puls-lineage-copy]');
        const copyStatus = dlg.querySelector('[data-puls-lineage-copy-status]');

        const bodyEl = dlg.querySelector('.b11-dialog__body');
        tabs.forEach((tab) => {
          tab.addEventListener('click', () => {
            const target = tab.getAttribute('data-puls-lineage-tab');
            tabs.forEach((t) => {
              const active = t === tab;
              t.classList.toggle('is-active', active);
              t.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panes.forEach((p) => {
              p.hidden = p.getAttribute('data-puls-lineage-pane') !== target;
            });
            if (bodyEl) {
              bodyEl.scrollTop = 0;
            }
          });
        });

        if (copyBtn) {
          copyBtn.addEventListener('click', async () => {
            const md = dlg.dataset.lineageMarkdown || '';
            if (!md) {
              return;
            }
            try {
              await navigator.clipboard.writeText(md);
              if (copyStatus) {
                copyStatus.textContent = 'Отчёт скопирован в буфер обмена.';
                window.setTimeout(() => {
                  copyStatus.textContent = '';
                }, 2500);
              }
            } catch (e) {
              if (copyStatus) {
                copyStatus.textContent = 'Не удалось скопировать автоматически.';
              }
            }
          });
        }
      });

      once('puls-lineage-triggers', '[data-puls-lineage-open]', context).forEach((btn) => {
        btn.addEventListener('click', async () => {
          const widgetId = btn.getAttribute('data-widget-id') || '';
          if (!widgetId) {
            return;
          }
          const widgetTitle = btn.getAttribute('data-widget-title') || widgetId;
          const companyId = btn.getAttribute('data-company-id') || '';
          const year = btn.getAttribute('data-year') || '';
          const month = btn.getAttribute('data-month') || '';

          const titleEl = dialog.querySelector('[data-puls-lineage-title]');
          const subEl = dialog.querySelector('[data-puls-lineage-subtitle]');
          const loadingEl = dialog.querySelector('[data-puls-lineage-loading]');
          const errorEl = dialog.querySelector('[data-puls-lineage-error]');
          const contentEl = dialog.querySelector('[data-puls-lineage-content]');
          const summaryEl = dialog.querySelector('[data-puls-lineage-summary]');
          const copyBtn = dialog.querySelector('[data-puls-lineage-copy]');
          const copyStatus = dialog.querySelector('[data-puls-lineage-copy-status]');

          if (titleEl) {
            titleEl.textContent = `Источники данных: ${widgetTitle}`;
          }
          if (subEl) {
            subEl.textContent = `ID виджета: ${widgetId}`;
          }
          if (errorEl) {
            errorEl.hidden = true;
            errorEl.textContent = '';
          }
          if (contentEl) {
            contentEl.hidden = true;
          }
          if (loadingEl) {
            loadingEl.hidden = false;
          }
          if (copyBtn) {
            copyBtn.hidden = true;
          }
          if (copyStatus) {
            copyStatus.textContent = '';
          }
          dialog.dataset.lineageMarkdown = '';

          // Сбрасываем активную вкладку на первую и прокрутку тела диалога.
          const bodyEl = dialog.querySelector('.b11-dialog__body');
          if (bodyEl) {
            bodyEl.scrollTop = 0;
          }
          dialog.querySelectorAll('[data-puls-lineage-tab]').forEach((t, idx) => {
            t.classList.toggle('is-active', idx === 0);
            t.setAttribute('aria-selected', idx === 0 ? 'true' : 'false');
          });
          dialog.querySelectorAll('[data-puls-lineage-pane]').forEach((p, idx) => {
            p.hidden = idx !== 0;
          });

          openDialog(dialog);

          // Собираем параметры текущего контекста + дополнительные фильтры из URL (date, nom_id, currency).
          const params = new URLSearchParams(window.location.search);
          if (companyId && Number(companyId) > 0) {
            params.set('company', companyId);
          }
          if (year && Number(year) > 0) {
            params.set('year', year);
          }
          if (month && Number(month) > 0) {
            params.set('month', month);
          }

          try {
            const resp = await fetch(`/api/puls/widget/${encodeURIComponent(widgetId)}/lineage?${params.toString()}`, {
              headers: { Accept: 'application/json' },
            });
            const data = await resp.json();
            if (!resp.ok || data.status !== 'ok' || !data.lineage) {
              throw new Error(data.message || `HTTP ${resp.status}`);
            }

            const lineage = data.lineage;
            if (summaryEl) {
              summaryEl.innerHTML = renderSummary(lineage);
            }
            const overviewPane = dialog.querySelector('[data-puls-lineage-pane="overview"]');
            const streamsPane = dialog.querySelector('[data-puls-lineage-pane="streams"]');
            const queriesPane = dialog.querySelector('[data-puls-lineage-pane="queries"]');
            if (overviewPane) {
              overviewPane.innerHTML = renderOverviewTab(lineage);
            }
            if (streamsPane) {
              streamsPane.innerHTML = renderStreamsTab(lineage);
            }
            if (queriesPane) {
              queriesPane.innerHTML = renderQueriesTab(lineage);
            }

            const tabStreams = dialog.querySelector('[data-puls-lineage-tab="streams"]');
            const tabQueries = dialog.querySelector('[data-puls-lineage-tab="queries"]');
            const totalStreams = ((lineage.streams || {}).fact_streams || []).length + ((lineage.streams || {}).dictionary_streams || []).length;
            if (tabStreams) {
              tabStreams.textContent = `Файлы 1С (${totalStreams})`;
            }
            if (tabQueries) {
              tabQueries.textContent = `SQL-трассировка (${(lineage.queries || []).length})`;
            }

            dialog.dataset.lineageMarkdown = lineage.markdown_report || '';
            if (copyBtn) {
              copyBtn.hidden = !dialog.dataset.lineageMarkdown;
            }
            if (contentEl) {
              contentEl.hidden = false;
            }
          } catch (err) {
            if (errorEl) {
              errorEl.hidden = false;
              errorEl.textContent = err.message || 'Не удалось получить диагностику виджета.';
            }
          } finally {
            if (loadingEl) {
              loadingEl.hidden = true;
            }
          }
        });
      });
    },
  };
})(Drupal, once);
