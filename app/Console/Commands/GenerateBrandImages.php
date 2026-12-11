<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Builds the static brand images (social share card + favicons) from the logo.
 * The outputs are committed, so this only needs re-running when the logo changes:
 *   php artisan brand:images --source=/path/to/logo.png
 */
class GenerateBrandImages extends Command
{
    protected $signature = 'brand:images {--source= : Logo file (png/jpg)}
                            {--accent=#F59E0B : Brand colour for the share card}
                            {--name=UNIKOSA}
                            {--subtitle=Unity Ikere Old Students\' Association}
                            {--tagline=Global Alumni Network}';

    protected $description = 'Generate the social share card (og-default.png) and favicons from the logo';

    public function handle(): int
    {
        $source = (string) $this->option('source');
        if (! is_file($source)) {
            $this->error('Give --source=<logo file>.');

            return self::FAILURE;
        }
        $logo = @imagecreatefromstring((string) file_get_contents($source));
        if (! $logo) {
            $this->error('Could not read that image.');

            return self::FAILURE;
        }

        $this->shareCard($logo);
        $this->favicons($logo);

        return self::SUCCESS;
    }

    private function colour($img, string $hex, int $alpha = 0): int
    {
        $hex = ltrim($hex, '#');

        return imagecolorallocatealpha($img, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), $alpha);
    }

    private function shareCard($logo): void
    {
        $w = 1200;
        $h = 630;
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, true);

        $accent = $this->colour($img, (string) $this->option('accent'));
        $white = $this->colour($img, '#FFFFFF');
        $ink = $this->colour($img, '#1F2937');
        imagefilledrectangle($img, 0, 0, $w, $h, $accent);

        // White panel carries the logo, which is drawn on a white background.
        $panel = 470;
        imagefilledrectangle($img, 0, 0, $panel, $h, $white);
        $size = 400;
        $lw = imagesx($logo);
        $lh = imagesy($logo);
        $dh = $size;
        $dw = (int) round($lw * $dh / $lh);
        imagecopyresampled($img, $logo, (int) (($panel - $dw) / 2), (int) (($h - $dh) / 2), 0, 0, $dw, $dh, $lw, $lh);

        $bold = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
        $regular = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
        $x = $panel + 60;
        imagettftext($img, 78, 0, $x, 270, $white, $bold, (string) $this->option('name'));
        imagefilledrectangle($img, $x, 305, $x + 120, 313, $ink);
        $this->wrapped($img, (string) $this->option('subtitle'), 34, $x, 375, $w - $x - 50, $ink, $bold);
        imagettftext($img, 30, 0, $x, 520, $white, $regular, (string) $this->option('tagline'));

        imagepng($img, public_path('images/og-default.png'), 9);
        $this->info('public/images/og-default.png (1200x630)');
    }

    private function wrapped($img, string $text, int $size, int $x, int $y, int $maxWidth, int $colour, string $font): void
    {
        $line = '';
        foreach (explode(' ', $text) as $word) {
            $try = trim($line.' '.$word);
            $box = imagettfbbox($size, 0, $font, $try);
            if (($box[2] - $box[0]) > $maxWidth && $line !== '') {
                imagettftext($img, $size, 0, $x, $y, $colour, $font, $line);
                $y += (int) ($size * 1.5);
                $line = $word;
            } else {
                $line = $try;
            }
        }
        imagettftext($img, $size, 0, $x, $y, $colour, $font, $line);
    }

    private function square($logo, int $px)
    {
        $img = imagecreatetruecolor($px, $px);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        $lw = imagesx($logo);
        $lh = imagesy($logo);
        $scale = ($px * 0.92) / max($lw, $lh);
        $dw = (int) round($lw * $scale);
        $dh = (int) round($lh * $scale);
        imagecopyresampled($img, $logo, (int) (($px - $dw) / 2), (int) (($px - $dh) / 2), 0, 0, $dw, $dh, $lw, $lh);

        return $img;
    }

    private function favicons($logo): void
    {
        $png = [];
        foreach ([16, 32, 48, 180, 192] as $px) {
            ob_start();
            imagepng($this->square($logo, $px), null, 9);
            $png[$px] = ob_get_clean();
        }
        file_put_contents(public_path('icons/favicon-32.png'), $png[32]);
        file_put_contents(public_path('icons/apple-touch-icon.png'), $png[180]);

        // ICO container holding PNG frames (supported by every current browser).
        $sizes = [16, 32, 48];
        $dir = pack('vvv', 0, 1, count($sizes));
        $data = '';
        $offset = 6 + 16 * count($sizes);
        foreach ($sizes as $px) {
            $dir .= pack('CCCCvvVV', $px, $px, 0, 0, 1, 32, strlen($png[$px]), $offset + strlen($data));
            $data .= $png[$px];
        }
        file_put_contents(public_path('favicon.ico'), $dir.$data);
        $this->info('public/favicon.ico, icons/favicon-32.png, icons/apple-touch-icon.png');
    }
}
