<?php
declare(strict_types=1);

/**
 * Turns a photo or scan of a signature on paper into a clean transparent PNG: the paper becomes see-through, the ink keeps its colour,
 * the picture is cropped to the writing and scaled to at most 600 px, ready to be placed on a certificate or record of fumigation.
 */
final class ApSignatureImage
{
    public const MAX_BYTES = 8 * 1048576;
    private const WORK_SIDE = 900;      // large photos are shrunk to this before the pixel pass
    private const OUT_SIDE = 600;
    private const PAD = 6;

    /** @throws InvalidArgumentException when the file is not a readable image or shows no writing */
    public static function fromPhoto(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Choose a photo or scan under 8 MB.');
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 40000000) {
            throw new InvalidArgumentException('Only JPEG, PNG or WebP pictures can be used for a signature.');
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) { throw new InvalidArgumentException('The picture could not be read.'); }
        $w = imagesx($src); $h = imagesy($src);
        if (max($w, $h) > self::WORK_SIDE) {
            $k = self::WORK_SIDE / max($w, $h);
            $small = imagescale($src, max(1, (int)round($w * $k)), max(1, (int)round($h * $k)));
            if ($small !== false) { $src = $small; $w = imagesx($src); $h = imagesy($src); }
        }
        // Paper brightness: the typical (upper) brightness of the picture, so a shadow or a grey scan still reads as paper.
        $hist = array_fill(0, 256, 0);
        $lum = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($src, $x, $y);
                $a = ($c >> 24) & 0x7F;
                $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                $l = (int)round(0.299 * $r + 0.587 * $g + 0.114 * $b);
                if ($a > 100) { $l = 255; }   // already transparent: counts as paper
                $lum[$y * $w + $x] = $l;
                $hist[$l]++;
            }
        }
        $total = $w * $h; $acc = 0; $paper = 255;
        for ($i = 0; $i < 256; $i++) { $acc += $hist[$i]; if ($acc >= $total * 0.6) { $paper = $i; break; } }   // 60th percentile and up is paper
        $paper = max(150, min(255, $paper));
        $paper = (int)max($paper, array_search(max($hist), $hist, true));
        $range = max(40, $paper - 90);   // ink at 90 levels below the paper is fully opaque
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        $minX = $w; $minY = $h; $maxX = -1; $maxY = -1; $inkPx = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $d = $paper - 18 - $lum[$y * $w + $x];      // darker than the paper by more than a little
                if ($d <= 0) { continue; }
                $alpha = (int)min(255, round($d / $range * 255));
                if ($alpha < 24) { continue; }
                $c = imagecolorat($src, $x, $y);
                $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                // Pull the ink a little darker so a faint pen still prints well.
                $r = (int)($r * 0.7); $g = (int)($g * 0.7); $b = (int)($b * 0.7);
                imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, $r, $g, $b, max(0, min(127, 127 - (int)round($alpha * 127 / 255)))));
                if ($alpha > 90) {
                    $inkPx++;
                    if ($x < $minX) { $minX = $x; } if ($x > $maxX) { $maxX = $x; }
                    if ($y < $minY) { $minY = $y; } if ($y > $maxY) { $maxY = $y; }
                }
            }
        }
        if ($inkPx < 60 || $maxX < 0) {
            throw new InvalidArgumentException('No writing was found. Sign with a dark pen on plain white paper, in good light, and fill the picture.');
        }
        $minX = max(0, $minX - self::PAD); $minY = max(0, $minY - self::PAD);
        $maxX = min($w - 1, $maxX + self::PAD); $maxY = min($h - 1, $maxY + self::PAD);
        $crop = imagecrop($out, ['x' => $minX, 'y' => $minY, 'width' => $maxX - $minX + 1, 'height' => $maxY - $minY + 1]);
        if ($crop === false) { throw new InvalidArgumentException('The picture could not be processed.'); }
        imagealphablending($crop, false);
        imagesavealpha($crop, true);
        $cw = imagesx($crop); $ch = imagesy($crop);
        if (max($cw, $ch) > self::OUT_SIDE) {
            $k = self::OUT_SIDE / max($cw, $ch);
            $s = imagescale($crop, max(1, (int)round($cw * $k)), max(1, (int)round($ch * $k)));
            if ($s !== false) { imagealphablending($s, false); imagesavealpha($s, true); $crop = $s; }
        }
        ob_start();
        imagepng($crop, null, 9);
        return (string)ob_get_clean();
    }
}
