/**
 * @file
 * Интерактивные поведения BI-виджетов Пульс:
 * - переключение режимов «График / Таблица» с ресайзом ECharts;
 * - переключение звёздочки «Избранное»;
 * - модальный редактор примечаний к отчёту;
 * - модальная таблица ручного ввода с поддержкой вставки диапазонов из Excel (Ctrl+C -> Ctrl+V).
 */

((Drupal, drupalSettings, once) => {
  'use strict';

  function getCsrfToken() {
    return (drupalSettings.pulsWidgets && drupalSettings.pulsWidgets.csrfToken) || '';
  }

  function encodeWidgetId(widgetId) {
    return encodeURIComponent(widgetId);
  }

  function formatNumberDisplay(val) {
    if (val === null || val === undefined || val === '' || Number.isNaN(Number(val))) {
      return '';
    }
    return new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 }).format(Number(val));
  }

  function parseNumericInput(raw) {
    if (raw === null || raw === undefined) {
      return null;
    }
    let str = String(raw).replace(/[\s\u00A0\u202F₽]+/g, '').trim();
    if (str === '' || str === '-' || str === '—') {
      return null;
    }
    str = str.replace(/[−–]/g, '-').replace(/,/g, '.');
    const dotParts = str.split('.');
    if (dotParts.length > 2) {
      const dec = dotParts.pop();
      str = `${dotParts.join('')}.${dec}`;
    }
    const num = Number(str);
    return Number.isFinite(num) ? num : null;
  }

  function openNativeDialog(dialog) {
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

  function closeNativeDialog(dialog) {
    if (!dialog) {
      return;
    }
    if (typeof dialog.close === 'function' && dialog.open) {
      dialog.close();
    } else {
      dialog.removeAttribute('open');
    }
  }

  function setStatus(el, text, isError = false) {
    if (!el) {
      return;
    }
    if (!text) {
      el.hidden = true;
      el.textContent = '';
      el.classList.remove('is-error', 'is-success');
      return;
    }
    el.hidden = false;
    el.textContent = text;
    el.classList.toggle('is-error', isError);
    el.classList.toggle('is-success', !isError);
  }

  // --- Переключатель режима «График / Таблица» и кнопка «Избранное» -------
  Drupal.behaviors.pulsWidgetCards = {
    attach(context) {
      once('puls-widget-card', '[data-puls-widget]', context).forEach((card) => {
        const widgetId = card.getAttribute('data-widget-id') || '';

        card.querySelectorAll('[data-puls-mode-btn]').forEach((btn) => {
          btn.addEventListener('click', () => {
            const targetMode = btn.getAttribute('data-puls-mode-btn');
            card.querySelectorAll('[data-puls-mode-btn]').forEach((b) => {
              b.classList.toggle('is-active', b === btn);
            });
            card.querySelectorAll('[data-puls-pane]').forEach((pane) => {
              pane.hidden = pane.getAttribute('data-puls-pane') !== targetMode;
            });
            if (targetMode === 'chart' && Drupal.base11Charts) {
              window.requestAnimationFrame(() => {
                Drupal.base11Charts.resizeAll();
              });
            }
          });
        });

        const favBtn = card.querySelector('[data-puls-favorite-btn]');
        if (favBtn && widgetId) {
          favBtn.addEventListener('click', async () => {
            favBtn.disabled = true;
            try {
              const resp = await fetch(`/api/puls/widget/${encodeWidgetId(widgetId)}/favorite`, {
                method: 'POST',
                headers: {
                  'X-CSRF-Token': getCsrfToken(),
                  'Content-Type': 'application/json',
                },
                body: '{}',
              });
              const data = await resp.json();
              if (resp.ok && data.status === 'ok') {
                const active = Boolean(data.is_favorite);
                favBtn.classList.toggle('is-active', active);
                favBtn.setAttribute('aria-pressed', active ? 'true' : 'false');

                // На странице Сводки при снятии звёздочки сразу убираем карточку с экрана.
                if (!active) {
                  const favSection = card.closest('[data-puls-favorites-section]');
                  if (favSection) {
                    card.remove();
                    const gridWrap = favSection.querySelector('[data-puls-favorites-grid]');
                    const emptyBox = favSection.querySelector('[data-puls-favorites-empty]');
                    const hasCards = favSection.querySelectorAll('[data-puls-widget]').length > 0;
                    if (gridWrap) {
                      gridWrap.hidden = !hasCards;
                    }
                    if (emptyBox) {
                      emptyBox.hidden = hasCards;
                    }
                    if (Drupal.base11Charts) {
                      window.requestAnimationFrame(() => Drupal.base11Charts.resizeAll());
                    }
                  }
                }
              }
            } finally {
              favBtn.disabled = false;
            }
          });
        }

        const expandBtn = card.querySelector('[data-puls-expand-btn]');
        if (expandBtn && widgetId) {
          const storageKey = `puls_widget_wide_${widgetId}`;
          const applyExpandState = (expanded, persist = false) => {
            card.classList.toggle('is-expanded', expanded);
            expandBtn.classList.toggle('is-active', expanded);
            expandBtn.setAttribute('aria-pressed', expanded ? 'true' : 'false');
            const label = expanded ? 'Свернуть до половины ширины' : 'Развернуть на всю ширину';
            expandBtn.setAttribute('title', label);
            expandBtn.setAttribute('aria-label', label);

            if (persist) {
              try {
                window.localStorage.setItem(storageKey, expanded ? '1' : '0');
              } catch {
                // Игнорируем ограничения localStorage.
              }
            }

            if (Drupal.base11Charts) {
              window.requestAnimationFrame(() => {
                Drupal.base11Charts.resizeAll();
              });
              window.setTimeout(() => {
                Drupal.base11Charts.resizeAll();
              }, 150);
            }
          };

          try {
            if (window.localStorage.getItem(storageKey) === '1') {
              applyExpandState(true, false);
            }
          } catch {
            // Игнорируем ограничения localStorage.
          }

          expandBtn.addEventListener('click', () => {
            applyExpandState(!card.classList.contains('is-expanded'), true);
          });
        }
      });
    },
  };

  // --- Модальный редактор примечаний к виджету ----------------------------
  Drupal.behaviors.pulsWidgetNotes = {
    attach(context) {
      const dialog = document.getElementById('puls-note-dialog');
      if (!dialog) {
        return;
      }

      const form = dialog.querySelector('[data-puls-note-form]');
      const titleEl = dialog.querySelector('[data-puls-note-title]');
      const metaEl = dialog.querySelector('[data-puls-note-meta]');
      const inputEl = dialog.querySelector('[data-puls-note-input]');
      const statusEl = dialog.querySelector('[data-puls-note-status]');
      const saveBtn = dialog.querySelector('[data-puls-note-save]');

      let activeCard = null;

      once('puls-note-dialog-bind', '#puls-note-dialog', document).forEach(() => {
        form.addEventListener('submit', async (event) => {
          event.preventDefault();
          if (!activeCard) {
            return;
          }

          const widgetId = activeCard.getAttribute('data-widget-id');
          const companyId = Number(activeCard.getAttribute('data-company-id') || 0);
          const periodDate = activeCard.getAttribute('data-period-date') || '';

          saveBtn.disabled = true;
          setStatus(statusEl, 'Сохранение примечания...');

          try {
            const resp = await fetch(`/api/puls/widget/${encodeWidgetId(widgetId)}/note`, {
              method: 'POST',
              headers: {
                'X-CSRF-Token': getCsrfToken(),
                'Content-Type': 'application/json',
              },
              body: JSON.stringify({
                company_id: companyId,
                period_date: periodDate,
                text: inputEl.value,
              }),
            });
            const data = await resp.json();
            if (!resp.ok || data.status !== 'ok') {
              setStatus(statusEl, data.message || 'Не удалось сохранить примечание.', true);
              return;
            }

            const noteBox = activeCard.querySelector('[data-puls-note-box]');
            const noteContent = activeCard.querySelector('[data-puls-note-content]');
            if (noteBox && noteContent) {
              if (data.summary_html) {
                noteContent.innerHTML = data.summary_html;
                noteBox.hidden = false;
              } else {
                noteContent.innerHTML = '';
                noteBox.hidden = true;
              }
            }
            closeNativeDialog(dialog);
          } catch (err) {
            setStatus(statusEl, 'Ошибка сети при сохранении примечания.', true);
          } finally {
            saveBtn.disabled = false;
          }
        });
      });

      once('puls-note-trigger', '[data-puls-note-open]', context).forEach((btn) => {
        btn.addEventListener('click', async () => {
          const card = btn.closest('[data-puls-widget]');
          if (!card) {
            return;
          }
          activeCard = card;
          const widgetId = card.getAttribute('data-widget-id');
          const companyId = card.getAttribute('data-company-id');
          const periodDate = card.getAttribute('data-period-date');
          const title = card.getAttribute('data-widget-title') || widgetId;

          titleEl.textContent = `Примечание: ${title}`;
          metaEl.textContent = `Отчётный срез: ${periodDate}`;
          inputEl.value = '';
          setStatus(statusEl, 'Загрузка текущего текста...');
          openNativeDialog(dialog);

          try {
            const url = `/api/puls/widget/${encodeWidgetId(widgetId)}/note?company=${encodeURIComponent(companyId)}&period_date=${encodeURIComponent(periodDate)}`;
            const resp = await fetch(url);
            const data = await resp.json();
            if (resp.ok && data.status === 'ok') {
              inputEl.value = data.summary_text || '';
              if (data.author_name && data.updated_at) {
                metaEl.textContent = `Срез: ${periodDate} • Обновлено: ${data.author_name} (${data.updated_at})`;
              }
              setStatus(statusEl, '');
              inputEl.focus();
            } else {
              setStatus(statusEl, data.message || 'Ошибка загрузки примечания.', true);
            }
          } catch (err) {
            setStatus(statusEl, 'Ошибка сети при загрузке примечания.', true);
          }
        });
      });
    },
  };

  // --- Модальная таблица ручного ввода с вставкой из Excel -----------------
  Drupal.behaviors.pulsManualGrid = {
    attach(context) {
      const dialog = document.getElementById('puls-manual-dialog');
      if (!dialog) {
        return;
      }

      const form = dialog.querySelector('[data-puls-manual-form]');
      const titleEl = dialog.querySelector('[data-puls-manual-title]');
      const instrEl = dialog.querySelector('[data-puls-manual-instructions]');
      const modeBar = dialog.querySelector('[data-puls-manual-mode-bar]');
      const modeBtns = dialog.querySelectorAll('[data-puls-editor-mode]');
      const panes = dialog.querySelectorAll('[data-puls-manual-pane]');
      const gridToolbar = dialog.querySelector('[data-puls-grid-toolbar]');
      const gridAddSelect = dialog.querySelector('[data-puls-grid-add-select]');
      const gridAddBtn = dialog.querySelector('[data-puls-grid-add-btn]');
      const gridCopyPrevBtn = dialog.querySelector('[data-puls-grid-copy-prev]');
      const gridShowAllBtn = dialog.querySelector('[data-puls-grid-show-all]');
      const gridClearBtn = dialog.querySelector('[data-puls-grid-clear]');
      const headEl = dialog.querySelector('[data-puls-manual-head]');
      const bodyEl = dialog.querySelector('[data-puls-manual-body]');
      const footEl = dialog.querySelector('[data-puls-manual-foot]');
      const pasteZone = dialog.querySelector('[data-puls-sheet-paste-zone]');
      const copyPrevBtn = dialog.querySelector('[data-puls-sheet-copy-prev]');
      const addRowBtn = dialog.querySelector('[data-puls-sheet-add-row]');
      const addColBtn = dialog.querySelector('[data-puls-sheet-add-col]');
      const clearSheetBtn = dialog.querySelector('[data-puls-sheet-clear]');
      const sheetHeadEl = dialog.querySelector('[data-puls-sheet-head]');
      const sheetBodyEl = dialog.querySelector('[data-puls-sheet-body]');
      const statusEl = dialog.querySelector('[data-puls-manual-status]');
      const saveBtn = dialog.querySelector('[data-puls-manual-save]');

      let currentContext = null;
      let currentSchema = null;
      let activeEditorMode = 'grid';
      let previousSheetTemplate = null;
      let sheetState = createEmptySheetState();
      let isDynamicGrid = false;
      const visibleGridRowKeys = new Set();
      const initialFilledGridRowKeys = new Set();
      const gridValuesMap = new Map();
      const gridRowByKey = new Map();

      function createEmptySheetState() {
        return {
          corner: '',
          headers: ['Направление 1', 'Направление 2'],
          rows: [],
        };
      }

      function cloneSheetState(src) {
        return {
          corner: String(src?.corner || ''),
          headers: Array.isArray(src?.headers) ? src.headers.map((h) => String(h)) : ['Колонка 1'],
          rows: Array.isArray(src?.rows)
            ? src.rows.map((r) => ({
                label: String(r?.label || ''),
                style: String(r?.style || 'normal'),
                span_value: r?.span_value !== undefined ? String(r.span_value) : '',
                cells: Array.isArray(r?.cells) ? r.cells.map((c) => String(c)) : [],
              }))
            : [],
        };
      }

      function cleanCellText(raw) {
        return String(raw ?? '')
          .replace(/\u00A0/g, ' ')
          .replace(/[\r\n\t]+/g, ' ')
          .replace(/\s+/g, ' ')
          .trim();
      }

      function normalizeSheetCellInput(raw) {
        const cleaned = cleanCellText(raw);
        if (!cleaned) {
          return '';
        }
        const hasPct = cleaned.includes('%');
        const stripped = cleaned.replace(/[\s\u00A0\u202F%]+/g, '');
        let numStr = stripped.replace(/[−–]/g, '-').replace(/,/g, '.');
        const dotParts = numStr.split('.');
        if (dotParts.length > 2) {
          const dec = dotParts.pop();
          numStr = `${dotParts.join('')}.${dec}`;
        }
        if (numStr !== '' && numStr !== '-' && Number.isFinite(Number(numStr))) {
          return hasPct ? `${numStr}%` : numStr;
        }
        return cleaned;
      }

      function parseExcelStyles(doc) {
        const boldClasses = new Set();
        const italicClasses = new Set();
        doc.querySelectorAll('style').forEach((styleEl) => {
          const css = styleEl.textContent || '';
          const ruleRe = /([^{}]+)\{([^}]*)\}/g;
          let match;
          while ((match = ruleRe.exec(css)) !== null) {
            const selectors = match[1].split(',');
            const body = match[2];
            const isBold = /font-weight\s*:\s*(bold|[6-9]00)/i.test(body);
            const isItalic = /font-style\s*:\s*italic/i.test(body);
            if (!isBold && !isItalic) {
              continue;
            }
            selectors.forEach((sel) => {
              const clsMatches = sel.match(/\.([A-Za-z0-9_-]+)/g);
              if (!clsMatches) {
                return;
              }
              clsMatches.forEach((c) => {
                const name = c.slice(1);
                if (isBold) {
                  boldClasses.add(name);
                }
                if (isItalic) {
                  italicClasses.add(name);
                }
              });
            });
          }
        });
        return { boldClasses, italicClasses };
      }

      function inspectCellFormatting(cellEl, styles) {
        const inlineStyle = cellEl.getAttribute('style') || '';
        const classes = Array.from(cellEl.classList || []);
        const isBold =
          cellEl.tagName === 'TH' ||
          /font-weight\s*:\s*(bold|[6-9]00)/i.test(inlineStyle) ||
          classes.some((c) => styles.boldClasses.has(c)) ||
          Boolean(cellEl.querySelector('b, strong'));
        const isItalic =
          /font-style\s*:\s*italic/i.test(inlineStyle) ||
          classes.some((c) => styles.italicClasses.has(c)) ||
          Boolean(cellEl.querySelector('i, em'));
        return { isBold, isItalic };
      }

      function extractRawMatrixFromHtml(html) {
        const doc = new window.DOMParser().parseFromString(html, 'text/html');
        const table = doc.querySelector('table');
        if (!table) {
          return null;
        }
        const styles = parseExcelStyles(doc);
        const matrix = [];
        const occupied = [];

        table.querySelectorAll('tr').forEach((tr, rIdx) => {
          if (!matrix[rIdx]) {
            matrix[rIdx] = [];
          }
          if (!occupied[rIdx]) {
            occupied[rIdx] = [];
          }
          let cIdx = 0;

          tr.querySelectorAll('th, td').forEach((cellEl) => {
            while (occupied[rIdx][cIdx]) {
              cIdx++;
            }
            const colSpan = Math.max(1, Number(cellEl.getAttribute('colspan') || 1));
            const rowSpan = Math.max(1, Number(cellEl.getAttribute('rowspan') || 1));
            const fmt = inspectCellFormatting(cellEl, styles);
            const text = cleanCellText(cellEl.textContent || '');

            for (let r = 0; r < rowSpan; r++) {
              if (!matrix[rIdx + r]) {
                matrix[rIdx + r] = [];
              }
              if (!occupied[rIdx + r]) {
                occupied[rIdx + r] = [];
              }
              for (let c = 0; c < colSpan; c++) {
                occupied[rIdx + r][cIdx + c] = true;
                matrix[rIdx + r][cIdx + c] = {
                  text: r === 0 && c === 0 ? text : '',
                  colSpan: r === 0 && c === 0 ? colSpan : 1,
                  spanned: r !== 0 || c !== 0,
                  isBold: fmt.isBold,
                  isItalic: fmt.isItalic,
                };
              }
            }
            cIdx += colSpan;
          });
        });

        return matrix.length > 0 ? matrix : null;
      }

      function extractRawMatrixFromTsv(text) {
        const lines = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n').split('\n');
        while (lines.length > 0 && lines[lines.length - 1] === '') {
          lines.pop();
        }
        if (lines.length === 0) {
          return null;
        }
        return lines.map((line) =>
          line.split('\t').map((cell) => ({
            text: cleanCellText(cell),
            colSpan: 1,
            spanned: false,
            isBold: false,
            isItalic: false,
          })),
        );
      }

      function buildSheetFromRawMatrix(rawMatrix) {
        if (!Array.isArray(rawMatrix) || rawMatrix.length === 0) {
          return null;
        }

        const isRowEmpty = (row) => !row || row.every((c) => !c || cleanCellText(c.text) === '');
        let start = 0;
        let end = rawMatrix.length - 1;
        while (start <= end && isRowEmpty(rawMatrix[start])) {
          start++;
        }
        while (end >= start && isRowEmpty(rawMatrix[end])) {
          end--;
        }
        if (start > end) {
          return null;
        }

        const sliced = rawMatrix.slice(start, end + 1);
        let maxCol = 0;
        sliced.forEach((row) => {
          row.forEach((cell, idx) => {
            if (cell && cleanCellText(cell.text) !== '' && idx > maxCol) {
              maxCol = idx;
            }
          });
        });

        const totalCols = Math.min(30, Math.max(2, maxCol + 1));
        const headerRow = sliced[0] || [];
        const corner = cleanCellText(headerRow[0]?.text || '');
        const headers = [];
        for (let c = 1; c < totalCols; c++) {
          const hText = cleanCellText(headerRow[c]?.text || '');
          headers.push(hText || `Колонка ${c}`);
        }
        const dataCols = headers.length;

        const rows = [];
        sliced.slice(1, 151).forEach((rawRow) => {
          if (isRowEmpty(rawRow)) {
            rows.push({ label: '', style: 'divider', cells: [] });
            return;
          }

          const labelCell = rawRow[0] || { text: '', isBold: false, isItalic: false };
          const label = cleanCellText(labelCell.text);
          const dataSlice = [];
          for (let c = 1; c <= dataCols; c++) {
            dataSlice.push(rawRow[c] || { text: '', colSpan: 1, spanned: false, isBold: false, isItalic: false });
          }

          const nonEmptyData = dataSlice.filter((c) => cleanCellText(c.text) !== '');
          const hasBigColspan = dataSlice.some((c) => (c.colSpan || 1) >= Math.max(2, dataCols - 1));
          const isItogoRow = /^итого\b/i.test(label) && nonEmptyData.length === 1;

          if ((hasBigColspan && nonEmptyData.length <= 1) || isItogoRow) {
            rows.push({
              label,
              style: 'total_span',
              span_value: nonEmptyData[0] ? normalizeSheetCellInput(nonEmptyData[0].text) : '',
              cells: [],
            });
            return;
          }

          if (label !== '' && nonEmptyData.length === 0) {
            rows.push({ label, style: 'section', cells: [] });
            return;
          }

          const pctCount = nonEmptyData.filter((c) => cleanCellText(c.text).includes('%')).length;
          const boldCount = nonEmptyData.filter((c) => c.isBold).length;
          const italicCount = nonEmptyData.filter((c) => c.isItalic).length;

          let style = 'normal';
          if (
            label.includes('%') ||
            labelCell.isItalic ||
            (nonEmptyData.length > 0 && (italicCount > nonEmptyData.length / 2 || pctCount > nonEmptyData.length / 2))
          ) {
            style = 'percent';
          } else if (labelCell.isBold || (nonEmptyData.length > 0 && boldCount >= Math.ceil(nonEmptyData.length / 2))) {
            style = 'bold';
          }

          rows.push({
            label,
            style,
            cells: dataSlice.map((c) => normalizeSheetCellInput(c.text)),
          });
        });

        return { corner, headers, rows };
      }

      function parseExcelClipboard(clipboardData) {
        if (!clipboardData) {
          return null;
        }
        const html = clipboardData.getData('text/html') || '';
        if (html && /<table/i.test(html)) {
          const rawHtml = extractRawMatrixFromHtml(html);
          const parsedHtml = buildSheetFromRawMatrix(rawHtml);
          if (parsedHtml) {
            return parsedHtml;
          }
        }
        const plain = clipboardData.getData('text') || '';
        if (!plain) {
          return null;
        }
        return buildSheetFromRawMatrix(extractRawMatrixFromTsv(plain));
      }

      function setEditorMode(mode) {
        activeEditorMode = mode === 'sheet' ? 'sheet' : 'grid';
        dialog.classList.toggle('puls-dialog--sheet', activeEditorMode === 'sheet');

        modeBtns.forEach((btn) => {
          const isCurrent = btn.getAttribute('data-puls-editor-mode') === activeEditorMode;
          btn.classList.toggle('is-active', isCurrent);
          btn.setAttribute('aria-pressed', isCurrent ? 'true' : 'false');
        });

        panes.forEach((pane) => {
          pane.hidden = pane.getAttribute('data-puls-manual-pane') !== activeEditorMode;
        });

        if (activeEditorMode === 'sheet') {
          instrEl.textContent =
            'Выделите таблицу целиком в Excel (вместе с шапкой и итогами) → Ctrl+C → кликните в блок вставки и нажмите Ctrl+V, либо скопируйте структуру прошлого месяца.';
        } else {
          instrEl.textContent = (currentSchema && currentSchema.instructions) || '';
        }
      }

      function renderSheetEditor() {
        if (!sheetHeadEl || !sheetBodyEl) {
          return;
        }
        const headers = sheetState.headers || [];
        const rows = sheetState.rows || [];
        const colCount = headers.length;

        const headColsHtml = headers
          .map(
            (h, cIdx) => `<th>
              <div class="puls-sheet-editor__th-wrap">
                <input
                  type="text"
                  class="form-text puls-sheet-editor__header-input"
                  value="${Drupal.checkPlain(h)}"
                  data-puls-sheet-header="${cIdx}"
                  placeholder="Колонка ${cIdx + 1}"
                >
                <button
                  type="button"
                  class="button button--outline button--sm puls-sheet-editor__del-btn"
                  data-puls-sheet-del-col="${cIdx}"
                  title="Удалить колонку"
                  ${colCount <= 1 ? 'disabled' : ''}
                >&times;</button>
              </div>
            </th>`,
          )
          .join('');

        sheetHeadEl.innerHTML = `<tr>
          <th>
            <input
              type="text"
              class="form-text puls-sheet-editor__header-input"
              value="${Drupal.checkPlain(sheetState.corner || '')}"
              data-puls-sheet-corner
              placeholder="Заголовок (напр. Сентябрь 2026г.)"
            >
          </th>
          ${headColsHtml}
          <th>Тип строки</th>
          <th></th>
        </tr>`;

        if (rows.length === 0) {
          sheetBodyEl.innerHTML = `<tr>
            <td colspan="${colCount + 3}" class="puls-sheet-editor__empty">
              Строки не добавлены. Вставьте таблицу из Excel выше или нажмите «+ Строка».
            </td>
          </tr>`;
          return;
        }

        const styleOptions = [
          ['normal', 'Обычная'],
          ['bold', 'Жирная (итог)'],
          ['section', 'Подзаголовок'],
          ['percent', 'Процент (%)'],
          ['total_span', 'Сквозной итог'],
          ['divider', 'Разделитель'],
        ];

        const bodyHtml = rows
          .map((row, rIdx) => {
            const style = row.style || 'normal';
            const selectHtml = `<select class="form-select puls-sheet-editor__style" data-puls-sheet-style="${rIdx}">
              ${styleOptions
                .map(
                  ([val, text]) =>
                    `<option value="${val}"${val === style ? ' selected' : ''}>${Drupal.checkPlain(text)}</option>`,
                )
                .join('')}
            </select>`;
            const delBtn = `<button type="button" class="button button--outline button--sm puls-sheet-editor__del-btn" data-puls-sheet-del-row="${rIdx}" title="Удалить строку">&times;</button>`;

            if (style === 'divider') {
              return `<tr class="is-divider-row">
                <td colspan="${colCount + 1}" class="puls-sheet-editor__muted">— Пустая строка-разделитель —</td>
                <td>${selectHtml}</td>
                <td>${delBtn}</td>
              </tr>`;
            }

            const labelInput = `<input
              type="text"
              class="form-text puls-sheet-editor__label-input"
              value="${Drupal.checkPlain(row.label || '')}"
              data-puls-sheet-label="${rIdx}"
              placeholder="Название статьи"
            >`;

            if (style === 'section') {
              return `<tr class="is-section-row">
                <td>${labelInput}</td>
                <td colspan="${colCount}" class="puls-sheet-editor__muted">Подзаголовок блока (без числовых ячеек)</td>
                <td>${selectHtml}</td>
                <td>${delBtn}</td>
              </tr>`;
            }

            if (style === 'total_span') {
              return `<tr class="is-total-span-row">
                <td>${labelInput}</td>
                <td colspan="${colCount}">
                  <input
                    type="text"
                    inputmode="decimal"
                    class="form-text puls-sheet-editor__input puls-sheet-editor__input--span"
                    value="${Drupal.checkPlain(row.span_value || '')}"
                    data-puls-sheet-span="${rIdx}"
                    placeholder="Общее значение по строке"
                  >
                </td>
                <td>${selectHtml}</td>
                <td>${delBtn}</td>
              </tr>`;
            }

            const cells = Array.isArray(row.cells) ? row.cells : [];
            const cellsHtml = headers
              .map(
                (_h, cIdx) => `<td>
                  <input
                    type="text"
                    inputmode="decimal"
                    class="form-text puls-sheet-editor__input"
                    value="${Drupal.checkPlain(cells[cIdx] ?? '')}"
                    data-puls-sheet-cell
                    data-row-idx="${rIdx}"
                    data-col-idx="${cIdx}"
                  >
                </td>`,
              )
              .join('');

            return `<tr class="is-style-${Drupal.checkPlain(style)}">
              <td>${labelInput}</td>
              ${cellsHtml}
              <td>${selectHtml}</td>
              <td>${delBtn}</td>
            </tr>`;
          })
          .join('');

        sheetBodyEl.innerHTML = bodyHtml;
      }

      function updateColumnTotals() {
        if (!currentSchema || !footEl || currentSchema.show_totals === false) {
          return;
        }
        const cols = currentSchema.columns || [];
        const sums = {};
        cols.forEach((col) => {
          sums[col.key] = 0;
        });

        bodyEl.querySelectorAll('[data-puls-grid-cell]').forEach((cellEl) => {
          const colKey = cellEl.getAttribute('data-col-key');
          const rawVal = cellEl.tagName === 'INPUT' ? cellEl.value : cellEl.getAttribute('data-raw-value');
          const num = parseNumericInput(rawVal);
          if (num !== null && Object.prototype.hasOwnProperty.call(sums, colKey)) {
            sums[colKey] += num;
          }
        });

        cols.forEach((col) => {
          const target = footEl.querySelector(`[data-puls-total-col="${col.key}"]`);
          if (target) {
            target.textContent = formatNumberDisplay(Math.round(sums[col.key] * 100) / 100) || '0';
          }
        });
      }

      function addGridRowWithAncestors(rowKey) {
        let curr = rowKey;
        const guard = new Set();
        while (curr && gridRowByKey.has(curr) && !guard.has(curr)) {
          guard.add(curr);
          visibleGridRowKeys.add(curr);
          curr = gridRowByKey.get(curr).parent_key || '';
        }
      }

      function renderGridAddSelect() {
        if (!gridAddSelect || !currentSchema) {
          return;
        }
        const available = (currentSchema.rows || []).filter((row) => !visibleGridRowKeys.has(row.row_key));
        if (available.length === 0) {
          gridAddSelect.innerHTML = '<option value="">Все статьи справочника уже добавлены</option>';
          gridAddSelect.disabled = true;
          if (gridAddBtn) {
            gridAddBtn.disabled = true;
          }
          return;
        }

        gridAddSelect.disabled = false;
        if (gridAddBtn) {
          gridAddBtn.disabled = false;
        }
        gridAddSelect.innerHTML = available
          .map((row) => {
            const prefix = row.indent > 0 ? '— '.repeat(row.indent) : '';
            return `<option value="${Drupal.checkPlain(row.row_key)}">${Drupal.checkPlain(prefix + row.label)}</option>`;
          })
          .join('');
      }

      function renderGridTable() {
        if (!currentSchema) {
          return;
        }
        const cols = currentSchema.columns || [];
        const allRows = currentSchema.rows || [];
        const displayRows = isDynamicGrid ? allRows.filter((row) => visibleGridRowKeys.has(row.row_key)) : allRows;

        const headCells = ['<th>Период / Показатель</th>'];
        cols.forEach((col) => {
          headCells.push(`<th class="puls-num">${Drupal.checkPlain(col.label)}</th>`);
        });
        if (isDynamicGrid) {
          headCells.push('<th class="puls-manual-grid__actions-col"></th>');
        }
        headEl.innerHTML = `<tr>${headCells.join('')}</tr>`;

        if (isDynamicGrid && displayRows.length === 0) {
          bodyEl.innerHTML = `<tr>
            <td colspan="${cols.length + 2}" class="puls-manual-grid__empty">
              Показатели за этот период не добавлены. Нажмите «Взять состав…» или выберите показатель из списка выше.
            </td>
          </tr>`;
        } else {
          const bodyHtml = displayRows
            .map((row, rIdx) => {
              const rowVals = gridValuesMap.get(row.row_key) || {};
              const cellsHtml = cols.map((col, cIdx) => {
                const rawVal = Object.prototype.hasOwnProperty.call(rowVals, col.key)
                  ? rowVals[col.key]
                  : row.values?.[col.key];
                if (col.editable) {
                  const displayVal = rawVal !== null && rawVal !== undefined && rawVal !== '' ? String(rawVal) : '';
                  return `<td class="puls-num">
                    <input
                      type="text"
                      inputmode="decimal"
                      class="form-text puls-manual-grid__input"
                      value="${Drupal.checkPlain(displayVal)}"
                      data-puls-grid-cell
                      data-row-idx="${rIdx}"
                      data-col-idx="${cIdx}"
                      data-row-key="${Drupal.checkPlain(row.row_key)}"
                      data-col-key="${Drupal.checkPlain(col.key)}"
                    >
                  </td>`;
                }
                return `<td class="puls-num puls-manual-grid__readonly" data-puls-grid-cell data-col-key="${Drupal.checkPlain(col.key)}" data-raw-value="${rawVal ?? ''}">${formatNumberDisplay(rawVal) || '—'}</td>`;
              });

              const indent = Number(row.indent || 0);
              const thClass = indent > 0 ? ' class="is-child-label"' : '';
              const thStyle = indent > 0 ? ` style="padding-left: calc(.75rem + ${indent * 1.15}rem)"` : '';
              const rowClass = row.is_group ? ' class="is-group-row"' : '';
              const delCell = isDynamicGrid
                ? `<td class="puls-manual-grid__actions-col"><button type="button" class="button button--outline button--sm puls-sheet-editor__del-btn" data-puls-grid-del-row="${Drupal.checkPlain(row.row_key)}" title="Убрать показатель из периода">&times;</button></td>`
                : '';

              return `<tr${rowClass}><th${thClass}${thStyle}>${Drupal.checkPlain(row.label)}</th>${cellsHtml.join('')}${delCell}</tr>`;
            })
            .join('');
          bodyEl.innerHTML = bodyHtml;
        }

        if (currentSchema.show_totals === false) {
          footEl.innerHTML = '';
        } else {
          const footCells = ['<th>Итого</th>'];
          cols.forEach((col) => {
            footCells.push(`<th class="puls-num" data-puls-total-col="${Drupal.checkPlain(col.key)}">0</th>`);
          });
          if (isDynamicGrid) {
            footCells.push('<th></th>');
          }
          footEl.innerHTML = `<tr>${footCells.join('')}</tr>`;
          updateColumnTotals();
        }

        if (isDynamicGrid) {
          renderGridAddSelect();
        }
      }

      function renderGrid(schema) {
        currentSchema = schema;
        isDynamicGrid = Boolean(schema.dynamic_rows);
        visibleGridRowKeys.clear();
        initialFilledGridRowKeys.clear();
        gridValuesMap.clear();
        gridRowByKey.clear();

        const cols = schema.columns || [];
        (schema.rows || []).forEach((row) => {
          gridRowByKey.set(row.row_key, row);
          const vals = {};
          let hasAnyValue = false;
          cols.forEach((col) => {
            const rawVal = row.values ? row.values[col.key] : null;
            const strVal = rawVal !== null && rawVal !== undefined && rawVal !== '' ? String(rawVal) : '';
            vals[col.key] = strVal;
            if (strVal !== '') {
              hasAnyValue = true;
            }
          });
          gridValuesMap.set(row.row_key, vals);
          if (hasAnyValue) {
            initialFilledGridRowKeys.add(row.row_key);
          }
          if (!isDynamicGrid || row.initial_visible) {
            visibleGridRowKeys.add(row.row_key);
          }
        });

        if (gridToolbar) {
          gridToolbar.hidden = !isDynamicGrid;
        }
        if (gridCopyPrevBtn) {
          const prevKeys = Array.isArray(schema.previous_row_keys) ? schema.previous_row_keys : [];
          gridCopyPrevBtn.hidden = !isDynamicGrid || prevKeys.length === 0;
          if (prevKeys.length > 0) {
            gridCopyPrevBtn.textContent = `Взять состав (${schema.previous_period_label || 'прошлый период'})`;
          }
        }

        renderGridTable();
      }

      once('puls-manual-dialog-bind', '#puls-manual-dialog', document).forEach(() => {
        modeBtns.forEach((btn) => {
          btn.addEventListener('click', () => {
            setEditorMode(btn.getAttribute('data-puls-editor-mode'));
          });
        });

        if (pasteZone) {
          pasteZone.addEventListener('paste', (event) => {
            const parsed = parseExcelClipboard(event.clipboardData || window.clipboardData);
            if (!parsed) {
              setStatus(statusEl, 'Не удалось распознать таблицу в буфере обмена.', true);
              return;
            }
            event.preventDefault();
            sheetState = parsed;
            renderSheetEditor();
            setStatus(
              statusEl,
              `Распознано: ${parsed.headers.length} колонок, ${parsed.rows.length} строк. Проверьте таблицу и нажмите «Сохранить данные».`,
            );
          });
        }

        if (copyPrevBtn) {
          copyPrevBtn.addEventListener('click', () => {
            if (!previousSheetTemplate) {
              return;
            }
            sheetState = cloneSheetState(previousSheetTemplate);
            renderSheetEditor();
            setStatus(statusEl, 'Структура скопирована из прошлого периода. Введите или вставьте числа.');
          });
        }

        if (addRowBtn) {
          addRowBtn.addEventListener('click', () => {
            sheetState.rows.push({
              label: '',
              style: 'normal',
              cells: new Array(sheetState.headers.length).fill(''),
            });
            renderSheetEditor();
          });
        }

        if (addColBtn) {
          addColBtn.addEventListener('click', () => {
            if (sheetState.headers.length >= 30) {
              setStatus(statusEl, 'Достигнут лимит в 30 колонок.', true);
              return;
            }
            sheetState.headers.push(`Колонка ${sheetState.headers.length + 1}`);
            sheetState.rows.forEach((r) => {
              if (!['divider', 'section', 'total_span'].includes(r.style)) {
                r.cells = Array.isArray(r.cells) ? r.cells : [];
                r.cells.push('');
              }
            });
            renderSheetEditor();
          });
        }

        if (clearSheetBtn) {
          clearSheetBtn.addEventListener('click', () => {
            sheetState = createEmptySheetState();
            renderSheetEditor();
            setStatus(statusEl, 'Таблица очищена. Нажмите «Сохранить данные», чтобы удалить матрицу за этот месяц.');
          });
        }

        if (sheetHeadEl) {
          sheetHeadEl.addEventListener('input', (event) => {
            const target = event.target;
            if (target.hasAttribute('data-puls-sheet-corner')) {
              sheetState.corner = target.value;
            } else if (target.hasAttribute('data-puls-sheet-header')) {
              const cIdx = Number(target.getAttribute('data-puls-sheet-header'));
              sheetState.headers[cIdx] = target.value;
            }
          });

          sheetHeadEl.addEventListener('click', (event) => {
            const delBtn = event.target.closest('[data-puls-sheet-del-col]');
            if (!delBtn || sheetState.headers.length <= 1) {
              return;
            }
            const cIdx = Number(delBtn.getAttribute('data-puls-sheet-del-col'));
            sheetState.headers.splice(cIdx, 1);
            sheetState.rows.forEach((r) => {
              if (Array.isArray(r.cells)) {
                r.cells.splice(cIdx, 1);
              }
            });
            renderSheetEditor();
          });
        }

        if (sheetBodyEl) {
          sheetBodyEl.addEventListener('input', (event) => {
            const target = event.target;
            if (target.hasAttribute('data-puls-sheet-label')) {
              const rIdx = Number(target.getAttribute('data-puls-sheet-label'));
              if (sheetState.rows[rIdx]) {
                sheetState.rows[rIdx].label = target.value;
              }
            } else if (target.hasAttribute('data-puls-sheet-span')) {
              const rIdx = Number(target.getAttribute('data-puls-sheet-span'));
              if (sheetState.rows[rIdx]) {
                sheetState.rows[rIdx].span_value = target.value;
              }
            } else if (target.hasAttribute('data-puls-sheet-cell')) {
              const rIdx = Number(target.getAttribute('data-row-idx'));
              const cIdx = Number(target.getAttribute('data-col-idx'));
              if (sheetState.rows[rIdx]) {
                sheetState.rows[rIdx].cells = Array.isArray(sheetState.rows[rIdx].cells) ? sheetState.rows[rIdx].cells : [];
                sheetState.rows[rIdx].cells[cIdx] = target.value;
              }
            }
          });

          sheetBodyEl.addEventListener('change', (event) => {
            const select = event.target.closest('[data-puls-sheet-style]');
            if (!select) {
              return;
            }
            const rIdx = Number(select.getAttribute('data-puls-sheet-style'));
            const row = sheetState.rows[rIdx];
            if (!row) {
              return;
            }
            const nextStyle = select.value;
            const prevStyle = row.style || 'normal';
            row.style = nextStyle;

            if (nextStyle === 'total_span') {
              const firstNonEmpty = (row.cells || []).find((v) => String(v).trim() !== '') || '';
              row.span_value = row.span_value || firstNonEmpty;
              row.cells = [];
            } else if (nextStyle === 'section' || nextStyle === 'divider') {
              row.cells = [];
            } else {
              const cells = Array.isArray(row.cells) ? row.cells.slice(0, sheetState.headers.length) : [];
              while (cells.length < sheetState.headers.length) {
                cells.push('');
              }
              if (prevStyle === 'total_span' && row.span_value && cells[0] === '') {
                cells[0] = row.span_value;
              }
              row.cells = cells;
            }
            renderSheetEditor();
          });

          sheetBodyEl.addEventListener('click', (event) => {
            const delBtn = event.target.closest('[data-puls-sheet-del-row]');
            if (!delBtn) {
              return;
            }
            const rIdx = Number(delBtn.getAttribute('data-puls-sheet-del-row'));
            sheetState.rows.splice(rIdx, 1);
            renderSheetEditor();
          });

          // Вставка диапазона из Excel в ячейки уже созданной произвольной таблицы.
          sheetBodyEl.addEventListener('paste', (event) => {
            const activeInput = event.target.closest('input[data-puls-sheet-cell]');
            if (!activeInput) {
              return;
            }
            const text = (event.clipboardData || window.clipboardData)?.getData('text');
            if (!text || (!text.includes('\t') && !text.includes('\n') && !text.includes('\r'))) {
              return;
            }
            event.preventDefault();
            const startRow = Number(activeInput.getAttribute('data-row-idx'));
            const startCol = Number(activeInput.getAttribute('data-col-idx'));
            const lines = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n').split('\n');
            if (lines.length > 0 && lines[lines.length - 1] === '') {
              lines.pop();
            }

            let filled = 0;
            lines.forEach((line, rOffset) => {
              const row = sheetState.rows[startRow + rOffset];
              if (!row || ['divider', 'section', 'total_span'].includes(row.style)) {
                return;
              }
              row.cells = Array.isArray(row.cells) ? row.cells : [];
              line.split('\t').forEach((val, cOffset) => {
                const targetCol = startCol + cOffset;
                if (targetCol < sheetState.headers.length) {
                  const normalized = normalizeSheetCellInput(val);
                  row.cells[targetCol] = normalized;
                  const input = sheetBodyEl.querySelector(
                    `input[data-puls-sheet-cell][data-row-idx="${startRow + rOffset}"][data-col-idx="${targetCol}"]`,
                  );
                  if (input) {
                    input.value = normalized;
                  }
                  filled++;
                }
              });
            });

            setStatus(statusEl, `Заполнено ячеек из буфера Excel: ${filled}. Не забудьте нажать «Сохранить данные».`);
          });
        }

        if (gridAddBtn && gridAddSelect) {
          gridAddBtn.addEventListener('click', () => {
            const rowKey = gridAddSelect.value;
            if (!rowKey || !isDynamicGrid) {
              return;
            }
            addGridRowWithAncestors(rowKey);
            renderGridTable();
            const firstInput = bodyEl.querySelector(`input[data-puls-grid-cell][data-row-key="${CSS.escape(rowKey)}"]`);
            if (firstInput) {
              firstInput.focus();
            }
          });
        }

        if (gridCopyPrevBtn) {
          gridCopyPrevBtn.addEventListener('click', () => {
            if (!currentSchema || !isDynamicGrid) {
              return;
            }
            const prevKeys = Array.isArray(currentSchema.previous_row_keys) ? currentSchema.previous_row_keys : [];
            if (prevKeys.length === 0) {
              return;
            }
            prevKeys.forEach((rk) => addGridRowWithAncestors(rk));
            renderGridTable();
            setStatus(
              statusEl,
              `Добавлен состав показателей (${currentSchema.previous_period_label || 'прошлый период'}). Введите или вставьте числа из Excel.`,
            );
          });
        }

        if (gridShowAllBtn) {
          gridShowAllBtn.addEventListener('click', () => {
            if (!currentSchema || !isDynamicGrid) {
              return;
            }
            (currentSchema.rows || []).forEach((row) => visibleGridRowKeys.add(row.row_key));
            renderGridTable();
          });
        }

        if (gridClearBtn) {
          gridClearBtn.addEventListener('click', () => {
            if (!isDynamicGrid) {
              return;
            }
            visibleGridRowKeys.clear();
            gridValuesMap.forEach((vals) => {
              Object.keys(vals).forEach((k) => {
                vals[k] = '';
              });
            });
            renderGridTable();
            setStatus(statusEl, 'Таблица очищена. Нажмите «Сохранить данные», чтобы удалить показатели за этот период.');
          });
        }

        bodyEl.addEventListener('input', (event) => {
          const input = event.target.closest('input[data-puls-grid-cell]');
          if (input) {
            const rKey = input.getAttribute('data-row-key');
            const cKey = input.getAttribute('data-col-key');
            if (rKey && cKey) {
              const vals = gridValuesMap.get(rKey) || {};
              vals[cKey] = input.value;
              gridValuesMap.set(rKey, vals);
            }
          }
          updateColumnTotals();
        });

        bodyEl.addEventListener('click', (event) => {
          const delBtn = event.target.closest('[data-puls-grid-del-row]');
          if (!delBtn || !isDynamicGrid) {
            return;
          }
          const rowKey = delBtn.getAttribute('data-puls-grid-del-row');
          if (!rowKey) {
            return;
          }
          visibleGridRowKeys.delete(rowKey);
          const vals = gridValuesMap.get(rowKey);
          if (vals) {
            Object.keys(vals).forEach((k) => {
              vals[k] = '';
            });
          }
          renderGridTable();
        });

        // Интеллектуальная вставка прямоугольных диапазонов из буфера Excel (Ctrl+C -> Ctrl+V).
        bodyEl.addEventListener('paste', (event) => {
          const activeInput = event.target.closest('input[data-puls-grid-cell]');
          if (!activeInput) {
            return;
          }

          const text = (event.clipboardData || window.clipboardData)?.getData('text');
          if (!text || (!text.includes('\t') && !text.includes('\n') && !text.includes('\r'))) {
            return;
          }

          event.preventDefault();
          const startRow = Number(activeInput.getAttribute('data-row-idx'));
          const startCol = Number(activeInput.getAttribute('data-col-idx'));

          const lines = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n').split('\n');
          if (lines.length > 0 && lines[lines.length - 1] === '') {
            lines.pop();
          }

          lines.forEach((line, rOffset) => {
            const values = line.split('\t');
            values.forEach((val, cOffset) => {
              const target = bodyEl.querySelector(
                `input[data-row-idx="${startRow + rOffset}"][data-col-idx="${startCol + cOffset}"]`,
              );
              if (target) {
                const parsed = parseNumericInput(val);
                const nextVal = parsed !== null ? String(parsed) : '';
                target.value = nextVal;
                const rKey = target.getAttribute('data-row-key');
                const cKey = target.getAttribute('data-col-key');
                if (rKey && cKey) {
                  const vals = gridValuesMap.get(rKey) || {};
                  vals[cKey] = nextVal;
                  gridValuesMap.set(rKey, vals);
                }
              }
            });
          });

          updateColumnTotals();
          setStatus(statusEl, `Вставлено строк из буфера Excel: ${lines.length}. Не забудьте нажать «Сохранить данные».`);
        });

        form.addEventListener('submit', async (event) => {
          event.preventDefault();
          if (!currentContext) {
            return;
          }

          let requestPayload;
          if (activeEditorMode === 'sheet') {
            requestPayload = {
              company_id: currentContext.companyId,
              year: currentContext.year,
              month: currentContext.month,
              mode: 'sheet',
              sheet: sheetState,
            };
          } else {
            const cells = [];
            bodyEl.querySelectorAll('input[data-puls-grid-cell]').forEach((input) => {
              cells.push({
                row_key: input.getAttribute('data-row-key'),
                col_key: input.getAttribute('data-col-key'),
                value: input.value,
              });
            });
            // Для удалённых пользователем ранее заполненных строк отправляем пустые значения на очистку в БД.
            if (isDynamicGrid && currentSchema) {
              const editableCols = (currentSchema.columns || []).filter((c) => c.editable);
              initialFilledGridRowKeys.forEach((rowKey) => {
                if (!visibleGridRowKeys.has(rowKey)) {
                  editableCols.forEach((col) => {
                    cells.push({
                      row_key: rowKey,
                      col_key: col.key,
                      value: '',
                    });
                  });
                }
              });
            }
            requestPayload = {
              company_id: currentContext.companyId,
              year: currentContext.year,
              month: currentContext.month,
              mode: 'grid',
              cells,
            };
          }

          saveBtn.disabled = true;
          setStatus(statusEl, 'Сохранение данных в БД...');

          try {
            const resp = await fetch(`/api/puls/widget/${encodeWidgetId(currentContext.widgetId)}/manual-grid`, {
              method: 'POST',
              headers: {
                'X-CSRF-Token': getCsrfToken(),
                'Content-Type': 'application/json',
              },
              body: JSON.stringify(requestPayload),
            });
            const data = await resp.json();
            if (!resp.ok || data.status !== 'ok') {
              setStatus(statusEl, data.message || 'Не удалось сохранить данные.', true);
              saveBtn.disabled = false;
              return;
            }

            setStatus(statusEl, `Сохранено записей: ${data.updated}. Обновление отчёта...`);
            window.location.reload();
          } catch (err) {
            setStatus(statusEl, 'Ошибка сети при сохранении таблицы.', true);
            saveBtn.disabled = false;
          }
        });
      });

      once('puls-manual-trigger', '[data-puls-manual-open]', context).forEach((btn) => {
        btn.addEventListener('click', async () => {
          const card = btn.closest('[data-puls-widget]');
          if (!card) {
            return;
          }
          currentContext = {
            widgetId: card.getAttribute('data-widget-id'),
            companyId: Number(card.getAttribute('data-company-id') || 0),
            year: Number(card.getAttribute('data-year') || 0),
            month: Number(card.getAttribute('data-month') || 0),
            title: card.getAttribute('data-widget-title') || '',
          };

          titleEl.textContent = `Ввод данных: ${currentContext.title}`;
          instrEl.textContent = '';
          headEl.innerHTML = '';
          bodyEl.innerHTML = '';
          footEl.innerHTML = '';
          if (sheetHeadEl) {
            sheetHeadEl.innerHTML = '';
          }
          if (sheetBodyEl) {
            sheetBodyEl.innerHTML = '';
          }
          if (modeBar) {
            modeBar.hidden = true;
          }
          if (gridToolbar) {
            gridToolbar.hidden = true;
          }
          if (gridCopyPrevBtn) {
            gridCopyPrevBtn.hidden = true;
          }
          if (copyPrevBtn) {
            copyPrevBtn.hidden = true;
          }
          isDynamicGrid = false;
          visibleGridRowKeys.clear();
          initialFilledGridRowKeys.clear();
          gridValuesMap.clear();
          gridRowByKey.clear();
          previousSheetTemplate = null;
          sheetState = createEmptySheetState();
          setEditorMode('grid');
          saveBtn.disabled = false;
          setStatus(statusEl, 'Загрузка таблицы...');
          openNativeDialog(dialog);

          try {
            const url = `/api/puls/widget/${encodeWidgetId(currentContext.widgetId)}/manual-grid?company=${encodeURIComponent(currentContext.companyId)}&year=${encodeURIComponent(currentContext.year)}&month=${encodeURIComponent(currentContext.month)}`;
            const resp = await fetch(url);
            const data = await resp.json();
            if (resp.ok && data.status === 'ok' && data.schema) {
              if (data.schema.title) {
                titleEl.textContent = data.schema.title;
              }
              renderGrid(data.schema);

              if (data.schema.supports_sheet && data.schema.sheet_config && modeBar) {
                const cfg = data.schema.sheet_config;
                modeBar.hidden = false;
                previousSheetTemplate = cfg.previous_sheet || null;
                if (copyPrevBtn) {
                  copyPrevBtn.hidden = !previousSheetTemplate;
                  if (previousSheetTemplate && previousSheetTemplate.period_date) {
                    copyPrevBtn.textContent = `Взять структуру за ${previousSheetTemplate.period_date.slice(0, 7)}`;
                  }
                }
                sheetState = cfg.sheet ? cloneSheetState(cfg.sheet) : createEmptySheetState();
                renderSheetEditor();
                setEditorMode(cfg.active_mode || 'grid');
              } else {
                setEditorMode('grid');
              }

              setStatus(statusEl, '');
            } else {
              setStatus(statusEl, data.message || 'Ошибка загрузки формы ввода.', true);
            }
          } catch (err) {
            setStatus(statusEl, 'Ошибка сети при загрузке формы ввода.', true);
          }
        });
      });
    },
  };
})(Drupal, drupalSettings, once);
