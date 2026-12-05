<?php

namespace App\Services\Receipts;

/**
 * Fotka dokladu z mobilu → rozumne veľký JPEG.
 *
 * Fotky z telefónu majú bežne 5–10 MB a 12+ Mpx; na čítanie textu stačí
 * zlomok. Zmenšená sa lacnejšie posiela modelu aj ukladá. Zároveň sa obrázok
 * otočí podľa EXIF (telefón drží orientáciu len v metadátach) a metadáta
 * vrátane polohy sa zahodia.
 */
class ReceiptImage
{
    /** Dlhšia strana po zmenšení — dlhý bloček ostáva čitateľný. */
    protected const MAX_SIDE = 2400;

    /** Väčší obrázok by sa pri rozbalení nezmestil do pamäte. */
    protected const MAX_PIXELS = 60_000_000;

    /**
     * @return string obsah JPEG súboru
     *
     * @throws ReceiptExtractionException keď sa obrázok nedá načítať
     */
    public function toJpeg(string $path): string
    {
        $size = @getimagesize($path);
        if (! $size || $size[0] < 1 || $size[1] < 1) {
            throw new ReceiptExtractionException('Obrázok sa nepodarilo načítať. Nahraj fotku ako JPG, PNG alebo WebP.');
        }
        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw new ReceiptExtractionException('Fotka je príliš veľká. Odfoť doklad v bežnom rozlíšení.');
        }

        // rozbalený 24 Mpx obrázok má okolo 100 MB — viac než bežný limit skriptu
        ini_set('memory_limit', '768M');

        $image = @imagecreatefromstring((string) file_get_contents($path));
        if (! $image) {
            throw new ReceiptExtractionException('Obrázok sa nepodarilo načítať. Nahraj fotku ako JPG, PNG alebo WebP.');
        }

        $image = $this->upright($image, $path, $size[2]);

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_SIDE / max($width, $height));

        $canvas = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        // priehľadné PNG na biele pozadie, nie čierne
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $width, $height);

        ob_start();
        imagejpeg($canvas, null, 85);

        return (string) ob_get_clean();
    }

    /** Otočí obrázok podľa EXIF orientácie (len JPEG ju má). */
    protected function upright(\GdImage $image, string $path, int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $image;
        }

        $angle = match ((int) (@exif_read_data($path)['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $angle !== 0 ? (imagerotate($image, $angle, 0) ?: $image) : $image;
    }
}
