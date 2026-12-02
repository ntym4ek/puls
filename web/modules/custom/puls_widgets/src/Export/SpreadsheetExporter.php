<?php

declare(strict_types=1);

namespace Drupal\puls_widgets\Export;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Генератор нативных таблиц OpenXML (.xlsx) и CSV с кириллицей без сторонних библиотек.
 */
final class SpreadsheetExporter {

  /**
   * Возвращает HTTP-ответ для скачивания .xlsx файла.
   *
   * @param string $filename
   *   Имя файла без расширения или с .xlsx.
   * @param array<int, array{
   *   title?: string,
   *   headers: array<int, string>,
   *   rows: array<int, array{cells: array<int, mixed>, is_group?: bool, indent?: int}>|array<int, array<int, mixed>>,
   *   freeze_header?: bool,
   * }> $sheets
   */
  public function downloadXlsx(string $filename, array $sheets): BinaryFileResponse {
    $tmp_path = $this->createXlsxFile($sheets);
    if (!str_ends_with(mb_strtolower($filename), '.xlsx')) {
      $filename .= '.xlsx';
    }

    $response = new BinaryFileResponse($tmp_path);
    $response->setPrivate();
    $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      $filename,
      preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'report.xlsx',
    );
    $response->deleteFileAfterSend(TRUE);
    return $response;
  }

  /**
   * Возвращает HTTP-ответ для скачивания CSV (UTF-8 BOM, разделитель ';').
   */
  public function downloadCsv(string $filename, array $headers, array $rows): Response {
    if (!str_ends_with(mb_strtolower($filename), '.csv')) {
      $filename .= '.csv';
    }

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, "\xEF\xBB\xBF");
    fputcsv($stream, $headers, ';');
    foreach ($rows as $row) {
      $cells = $row['cells'] ?? $row;
      $line = [];
      foreach ($cells as $cell) {
        $line[] = is_array($cell) ? ($cell['value'] ?? '') : $cell;
      }
      fputcsv($stream, $line, ';');
    }
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);

    $response = new Response($csv ?: '');
    $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
    $disposition = $response->headers->makeDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      $filename,
      preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'report.csv',
    );
    $response->headers->set('Content-Disposition', $disposition);
    return $response;
  }

  /**
   * Создаёт валидный OpenXML-архив .xlsx на диске и возвращает путь к временному файлу.
   */
  public function createXlsxFile(array $sheets): string {
    if ($sheets === []) {
      throw new \InvalidArgumentException('Список листов XLSX не может быть пустым.');
    }

    $tmp = tempnam(sys_get_temp_dir(), 'puls_xlsx_');
    if ($tmp === FALSE) {
      throw new \RuntimeException('Не удалось создать временный файл для экспорта XLSX.');
    }
    $xlsx_path = $tmp . '.xlsx';
    @rename($tmp, $xlsx_path);

    $zip = new \ZipArchive();
    if ($zip->open($xlsx_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== TRUE) {
      throw new \RuntimeException('Не удалось открыть ZIP-архив для записи XLSX.');
    }

    $sheet_entries = [];
    $sheet_content_types = [];
    $workbook_sheets = [];
    $workbook_rels = [];

    foreach (array_values($sheets) as $idx => $sheet) {
      $num = $idx + 1;
      $title = $this->sanitizeSheetTitle((string) ($sheet['title'] ?? ('Лист ' . $num)), $num);
      $sheet_xml = $this->buildWorksheetXml($sheet);
      $zip->addFromString("xl/worksheets/sheet{$num}.xml", $sheet_xml);

      $sheet_content_types[] = '<Override PartName="/xl/worksheets/sheet' . $num . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
      $workbook_sheets[] = '<sheet name="' . $this->escapeXml($title) . '" sheetId="' . $num . '" r:id="rId' . $num . '"/>';
      $workbook_rels[] = '<Relationship Id="rId' . $num . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $num . '.xml"/>';
      $sheet_entries[] = $num;
    }

    $styles_rid = 'rId' . (count($sheet_entries) + 1);
    $workbook_rels[] = '<Relationship Id="' . $styles_rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

    $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml($sheet_content_types));
    $zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
    $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml($workbook_sheets));
    $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml($workbook_rels));
    $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
    $zip->close();

    return $xlsx_path;
  }

  /**
   * Формирует XML листа Excel с автошириной колонок и закреплением шапки.
   */
  private function buildWorksheetXml(array $sheet): string {
    $headers = array_values($sheet['headers'] ?? []);
    $rows = array_values($sheet['rows'] ?? []);
    $freeze = $sheet['freeze_header'] ?? TRUE;

    $col_count = count($headers);
    $col_widths = array_fill(0, max(1, $col_count), 12);
    foreach ($headers as $c_idx => $header_text) {
      $len = mb_strlen((string) $header_text);
      if ($len + 4 > $col_widths[$c_idx]) {
        $col_widths[$c_idx] = min(48, $len + 4);
      }
    }

    $rows_xml = [];
    // Строка 1: заголовок.
    if ($headers !== []) {
      $cells_xml = '';
      foreach ($headers as $c_idx => $header_text) {
        $ref = $this->colLetter($c_idx) . '1';
        $cells_xml .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t xml:space="preserve">'
          . $this->escapeXml((string) $header_text)
          . '</t></is></c>';
      }
      $rows_xml[] = '<row r="1" ht="24" customHeight="1">' . $cells_xml . '</row>';
    }

    $row_num = ($headers !== []) ? 2 : 1;
    $merge_cells = [];
    foreach ($rows as $row) {
      $style = is_array($row) ? (string) ($row['style'] ?? '') : '';
      $is_group = is_array($row) && !empty($row['is_group']);
      $indent = is_array($row) ? (int) ($row['indent'] ?? 0) : 0;
      $cells = (is_array($row) && isset($row['cells'])) ? array_values($row['cells']) : array_values((array) $row);

      if ($style === 'divider') {
        $rows_xml[] = '<row r="' . $row_num . '"/>';
        $row_num++;
        continue;
      }

      if ($style === 'section') {
        $label = (string) ($cells[0] ?? '');
        $cells_xml = '<c r="A' . $row_num . '" s="4" t="inlineStr"><is><t xml:space="preserve">'
          . $this->escapeXml($label)
          . '</t></is></c>';
        for ($c_idx = 1; $c_idx < $col_count; $c_idx++) {
          $cells_xml .= '<c r="' . $this->colLetter($c_idx) . $row_num . '" s="4"/>';
        }
        if ($col_count > 1) {
          $merge_cells[] = 'A' . $row_num . ':' . $this->colLetter($col_count - 1) . $row_num;
        }
        $rows_xml[] = '<row r="' . $row_num . '">' . $cells_xml . '</row>';
        $row_num++;
        continue;
      }

      if ($style === 'total_span') {
        $label = (string) ($cells[0] ?? '');
        $cells_xml = '<c r="A' . $row_num . '" s="4" t="inlineStr"><is><t xml:space="preserve">'
          . $this->escapeXml($label)
          . '</t></is></c>';
        if ($col_count > 1) {
          $cells_xml .= $this->buildCellXml($this->colLetter(1) . $row_num, $row['span_value'] ?? '', TRUE, $col_widths, 1);
          for ($c_idx = 2; $c_idx < $col_count; $c_idx++) {
            $cells_xml .= '<c r="' . $this->colLetter($c_idx) . $row_num . '" s="4"/>';
          }
          if ($col_count > 2) {
            $merge_cells[] = 'B' . $row_num . ':' . $this->colLetter($col_count - 1) . $row_num;
          }
        }
        if ($label !== '') {
          $len = mb_strlen($label) + 3;
          if (!isset($col_widths[0]) || $len > $col_widths[0]) {
            $col_widths[0] = min(52, max(10, $len));
          }
        }
        $rows_xml[] = '<row r="' . $row_num . '">' . $cells_xml . '</row>';
        $row_num++;
        continue;
      }

      $cells_xml = '';
      foreach ($cells as $c_idx => $cell) {
        $ref = $this->colLetter($c_idx) . $row_num;
        if ($c_idx === 0 && $indent > 0 && is_string($cell)) {
          $cell = str_repeat('  ', $indent) . $cell;
        }
        $cells_xml .= $this->buildCellXml($ref, $cell, $is_group, $col_widths, $c_idx);
      }

      $rows_xml[] = '<row r="' . $row_num . '">' . $cells_xml . '</row>';
      $row_num++;
    }

    $cols_xml = '';
    foreach ($col_widths as $c_idx => $width) {
      $c_one = $c_idx + 1;
      $cols_xml .= '<col min="' . $c_one . '" max="' . $c_one . '" width="' . $width . '" customWidth="1"/>';
    }

    $sheet_views = '<sheetViews><sheetView workbookViewId="0">'
      . ($freeze && $headers !== [] ? '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>' : '')
      . '</sheetView></sheetViews>';

    $merge_xml = '';
    if ($merge_cells !== []) {
      $merge_xml = '<mergeCells count="' . count($merge_cells) . '">';
      foreach ($merge_cells as $ref) {
        $merge_xml .= '<mergeCell ref="' . $ref . '"/>';
      }
      $merge_xml .= '</mergeCells>';
    }

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
      . $sheet_views
      . '<cols>' . $cols_xml . '</cols>'
      . '<sheetData>' . implode('', $rows_xml) . '</sheetData>'
      . $merge_xml
      . '</worksheet>';
  }

  /**
   * Формирует XML одной ячейки с учётом типа и обновления ширины колонки.
   *
   * @param array<int, int> $col_widths
   */
  private function buildCellXml(string $ref, mixed $cell, bool $is_group, array &$col_widths, int $c_idx): string {
    $cell_format = NULL;
    $val = $cell;
    if (is_array($cell)) {
      $val = $cell['value'] ?? '';
      $cell_format = $cell['format'] ?? NULL;
    }

    if (is_int($val) || is_float($val)) {
      $style_id = $this->resolveNumericStyle($is_group, $cell_format);
      $num_str = rtrim(rtrim(sprintf('%.4F', (float) $val), '0'), '.');
      if ($num_str === '' || $num_str === '-0') {
        $num_str = '0';
      }
      $len = strlen($num_str) + 4;
      $xml = '<c r="' . $ref . '" s="' . $style_id . '" t="n"><v>' . $num_str . '</v></c>';
    }
    else {
      $str = (string) ($val ?? '');
      $style_id = $is_group ? 4 : 0;
      $len = mb_strlen($str) + 3;
      $xml = '<c r="' . $ref . '" s="' . $style_id . '" t="inlineStr"><is><t xml:space="preserve">'
        . $this->escapeXml($str)
        . '</t></is></c>';
    }

    if (!isset($col_widths[$c_idx]) || $len > $col_widths[$c_idx]) {
      $col_widths[$c_idx] = min(52, max(10, $len));
    }

    return $xml;
  }

  /**
   * Выбирает индекс стиля числа из xl/styles.xml.
   */
  private function resolveNumericStyle(bool $is_group, ?string $format): int {
    if ($format === 'int') {
      return $is_group ? 6 : 3;
    }
    if ($format === 'decimal1') {
      return $is_group ? 5 : 2;
    }
    if ($format === 'decimal2') {
      return $is_group ? 8 : 7;
    }
    return $is_group ? 6 : 3;
  }

  private function buildContentTypesXml(array $sheet_overrides): string {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
      . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
      . '<Default Extension="xml" ContentType="application/xml"/>'
      . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
      . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
      . implode('', $sheet_overrides)
      . '</Types>';
  }

  private function buildRootRelsXml(): string {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
      . '</Relationships>';
  }

  private function buildWorkbookXml(array $workbook_sheets): string {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
      . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
      . '<sheets>' . implode('', $workbook_sheets) . '</sheets>'
      . '</workbook>';
  }

  private function buildWorkbookRelsXml(array $workbook_rels): string {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      . implode('', $workbook_rels)
      . '</Relationships>';
  }

  /**
   * Стили OpenXML:
   * 0 = обычный текст, 1 = заголовок, 2 = 0.0, 3 = #,##0, 4 = группа текст,
   * 5 = группа 0.0, 6 = группа #,##0, 7 = 0.00, 8 = группа 0.00.
   */
  private function buildStylesXml(): string {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
      . '<numFmts count="3">'
      . '<numFmt numFmtId="164" formatCode="#,##0.0"/>'
      . '<numFmt numFmtId="165" formatCode="#,##0"/>'
      . '<numFmt numFmtId="166" formatCode="#,##0.00"/>'
      . '</numFmts>'
      . '<fonts count="2">'
      . '<font><sz val="11"/><name val="Calibri"/><color rgb="FF0F172A"/></font>'
      . '<font><b/><sz val="11"/><name val="Calibri"/><color rgb="FF0F172A"/></font>'
      . '</fonts>'
      . '<fills count="4">'
      . '<fill><patternFill patternType="none"/></fill>'
      . '<fill><patternFill patternType="gray125"/></fill>'
      . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/></patternFill></fill>'
      . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'
      . '</fills>'
      . '<borders count="2">'
      . '<border><left/><right/><top/><bottom/><diagonal/></border>'
      . '<border>'
      . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
      . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
      . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
      . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
      . '</border>'
      . '</borders>'
      . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
      . '<cellXfs count="9">'
      . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" applyBorder="1"/>'
      . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1"><alignment vertical="center" wrapText="1"/></xf>'
      . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" applyNumberFormat="1" applyBorder="1"/>'
      . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" applyNumberFormat="1" applyBorder="1"/>'
      . '<xf numFmtId="0" fontId="1" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1"/>'
      . '<xf numFmtId="164" fontId="1" fillId="3" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'
      . '<xf numFmtId="165" fontId="1" fillId="3" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'
      . '<xf numFmtId="166" fontId="0" fillId="0" borderId="1" applyNumberFormat="1" applyBorder="1"/>'
      . '<xf numFmtId="166" fontId="1" fillId="3" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'
      . '</cellXfs>'
      . '</styleSheet>';
  }

  private function colLetter(int $index): string {
    $index++;
    $letter = '';
    while ($index > 0) {
      $mod = ($index - 1) % 26;
      $letter = chr(65 + $mod) . $letter;
      $index = intdiv($index - $mod - 1, 26);
    }
    return $letter;
  }

  private function sanitizeSheetTitle(string $title, int $num): string {
    $clean = preg_replace('/[\\\\\\/\\?\\*\\:\\[\\]]/u', ' ', trim($title)) ?? ('Лист ' . $num);
    $clean = trim($clean);
    if ($clean === '') {
      $clean = 'Лист ' . $num;
    }
    return mb_substr($clean, 0, 31);
  }

  private function escapeXml(string $value): string {
    $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';
    return htmlspecialchars($cleaned, ENT_XML1 | ENT_QUOTES, 'UTF-8');
  }

}
