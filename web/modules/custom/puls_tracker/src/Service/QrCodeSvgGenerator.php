<?php

declare(strict_types=1);

namespace Drupal\puls_tracker\Service;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Генератор векторных SVG QR-кодов стандарта ISO/IEC 18004 на базе chillerlan/php-qrcode.
 */
final class QrCodeSvgGenerator {

  /**
   * Возвращает готовый SVG-документ QR-кода для указанного URL с явным белым фоном.
   */
  public function generateSvg(string $data): string {
    $options = new QROptions([
      'outputInterface' => QRMarkupSVG::class,
      'eccLevel' => EccLevel::M,
      'outputBase64' => FALSE,
      'addQuietzone' => TRUE,
      'quietzoneSize' => 2,
      'drawLightModules' => FALSE,
      'connectPaths' => TRUE,
      'svgAddXmlHeader' => FALSE,
      'svgUseFillAttributes' => TRUE,
      'bgColor' => '#ffffff',
    ]);

    $svg = (string) (new QRCode($options))->render($data);
    // Добавляем белую подложку и явные размеры 200x200 для надёжного рендера в <img>.
    $svg = preg_replace(
      '/<svg([^>]*)viewBox="([^"]+)"([^>]*)>/',
      '<svg$1viewBox="$2" width="200" height="200"$3><rect width="100%" height="100%" fill="#ffffff"/>',
      $svg,
      1
    ) ?? $svg;

    return $svg;
  }

}
