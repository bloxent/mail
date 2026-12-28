<?php

declare(strict_types=1);

namespace Mailx;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Pictures of letters. What is uploaded is read and drawn anew, so nothing but the picture itself is kept. They travel inside the letter:
 * no mail program has to ask the panel for them, so nobody can see who opened what.
 */
final class Pictures
{
    private const int UPLOAD = 8_388_608;

    /** All pictures of one letter together. Big letters are refused by mail servers or land with the junk. */
    private const int TOGETHER = 1_572_864;

    private const int EDGE = 1200;

    /** @return array{id: int, width: int, height: int, size: int} */
    public static function take(?UploadedFile $file): array
    {
        throw_if($file === null || ! $file->isValid() || $file->getSize() > self::UPLOAD, new Refused('picture_big', 422));
        $bytes = (string) file_get_contents($file->getRealPath());
        $is = @getimagesizefromstring($bytes);
        throw_if($is === false || ! in_array($is[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true), new Refused('picture_kind', 422));
        // Asked before it is unpacked: a small file can hold a picture that fills the memory.
        throw_if($is[0] < 1 || $is[1] < 1 || $is[0] * $is[1] > 24_000_000, new Refused('picture_big', 422));
        $image = @imagecreatefromstring($bytes);
        throw_if($image === false, new Refused('picture_kind', 422));
        [$data, $mime, $width, $height] = self::draw($image);
        $hash = hash('sha256', $data);
        DB::table('mailx_pictures')->insertOrIgnore(['hash' => $hash, 'mime' => $mime, 'width' => $width, 'height' => $height, 'size' => strlen($data), 'data' => base64_encode($data), 'at' => time()]);
        $row = DB::table('mailx_pictures')->where('hash', $hash)->first(['id', 'width', 'height', 'size']);

        return ['id' => (int) $row->id, 'width' => (int) $row->width, 'height' => (int) $row->height, 'size' => (int) $row->size];
    }

    /** @return array{string, string, int, int} */
    private static function draw(GdImage $from): array
    {
        [$w, $h] = [imagesx($from), imagesy($from)];
        $scale = min(1, self::EDGE / max($w, $h));
        [$width, $height] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $to = imagecreatetruecolor($width, $height);
        imagealphablending($to, false);
        imagesavealpha($to, true);
        imagefill($to, 0, 0, (int) imagecolorallocatealpha($to, 0, 0, 0, 127));
        imagecopyresampled($to, $from, 0, 0, 0, 0, $width, $height, $w, $h);
        $see = false;
        for ($x = 0; $x < $width && ! $see; $x += max(1, intdiv($width, 60))) {
            for ($y = 0; $y < $height && ! $see; $y += max(1, intdiv($height, 60))) {
                $see = ((imagecolorat($to, $x, $y) >> 24) & 127) > 0;
            }
        }
        // PNG where it is small or see-through, else JPEG: every mail program shows both, not all show WebP.
        ob_start();
        imagepng($to, null, 9);
        $png = (string) ob_get_clean();
        if ($see || strlen($png) < 150_000) {
            return [$png, 'image/png', $width, $height];
        }
        ob_start();
        imagejpeg($to, null, 84);
        $jpeg = (string) ob_get_clean();

        return strlen($jpeg) < strlen($png) ? [$jpeg, 'image/jpeg', $width, $height] : [$png, 'image/png', $width, $height];
    }

    /** @param list<int> $ids */
    public static function fit(array $ids): void
    {
        $look = Look::kept();
        $all = array_unique(array_filter([...$ids, $look['logo']]));
        throw_if(count($all) > 12 || (int) DB::table('mailx_pictures')->whereIn('id', $all)->sum('size') > self::TOGETHER, new Refused('pictures_big', 422));
    }

    public static function find(int $id): ?object
    {
        return DB::table('mailx_pictures')->where('id', $id)->first();
    }

    /** Pictures no letter and no look needs any more, a day after they were uploaded: until then a letter may be in the making. */
    public static function tidy(): void
    {
        $old = DB::table('mailx_pictures')->where('at', '<', time() - 86_400)->pluck('id')->all();
        if ($old === []) {
            return;
        }
        $used = [Look::kept()['logo']];
        foreach (DB::table('mailx_letters')->pluck('doc') as $doc) {
            $used = [...$used, ...Doc::pictures(json_decode((string) $doc, true) + ['blocks' => []])];
        }
        foreach (DB::table('mailx_sendings')->pluck('letters') as $letters) {
            foreach (json_decode((string) $letters, true) ?: [] as $doc) {
                $used = [...$used, ...Doc::pictures($doc)];
            }
        }
        DB::table('mailx_pictures')->whereIn('id', array_diff($old, $used))->delete();
    }
}
