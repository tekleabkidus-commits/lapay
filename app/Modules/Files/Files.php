<?php

declare(strict_types=1);

namespace App\Modules\Files;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** Private pictures and documents. Nobody sees a file before it was checked; pictures are drawn again so nothing can hide inside. */
final class Files
{
    private const PICTURES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public static function disk(): Filesystem
    {
        return Storage::disk((string) config('lalapay.media.disk'));
    }

    /** @param 'DEPOSIT_PROOF'|'PAYOUT_PROOF'|'FUNDING_PROOF'|'EVIDENCE'|'BRANDING' $class */
    public function store(UploadedFile $file, string $class, string $ownerRealm, ?int $ownerId): object
    {
        Tx::assertOutside('Storing a file');
        if (! $file->isValid() || $file->getSize() > (int) config('lalapay.media.max_bytes') || $file->getSize() === 0) {
            throw DomainError::validation(['file' => 'SIZE']);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $pdf = $mime === 'application/pdf' && $class !== 'BRANDING';
        if (! isset(self::PICTURES[$mime]) && ! $pdf) {
            throw DomainError::validation(['file' => 'TYPE']);
        }
        $digest = (string) hash_file('sha256', $file->getRealPath());
        $body = $pdf ? (string) file_get_contents($file->getRealPath()) : $this->redraw($file->getRealPath(), $mime);
        $mime = $pdf ? $mime : ($mime === 'image/jpeg' ? 'image/jpeg' : 'image/png');
        $ref = Ref::make('FL');
        $key = 't'.Ctx::tenant().'/'.strtolower($class).'/'.date('Y/m').'/'.$ref.'.'.($pdf ? 'pdf' : self::PICTURES[$mime]);
        if (! self::disk()->put($key, $body)) {
            throw DomainError::because('SERVICE_UNAVAILABLE', 'file storage');
        }

        return Tx::run(static function () use ($ref, $class, $ownerRealm, $ownerId, $key, $file, $mime, $body, $digest): object {
            $id = T::insert('files', ['public_ref' => $ref, 'class' => $class, 'owner_realm' => $ownerRealm, 'owner_id' => $ownerId, 'object_key' => $key,
                'original_name' => mb_substr((string) preg_replace('/[^\p{L}\p{N}._ -]/u', '', $file->getClientOriginalName()), 0, 120), 'mime' => $mime, 'size_bytes' => strlen($body), 'digest' => $digest]);
            Outbox::emit('file.stored', 'FILE', $id);

            return T::find('files', $id);
        });
    }

    /** A file the same person uploaded for this purpose; returns its id. */
    public static function owned(?string $ref, string $class, string $ownerRealm, ?int $ownerId, string $field = 'proof_upload_id'): ?int
    {
        if ($ref === null) {
            return null;
        }
        $f = T::q('files')->where(['public_ref' => $ref, 'class' => $class, 'owner_realm' => $ownerRealm, 'owner_id' => $ownerId])->first();
        if ($f === null || in_array($f->status, ['QUARANTINED', 'PURGED'], true)) {
            throw DomainError::validation([$field => 'UNKNOWN']);
        }

        return (int) $f->id;
    }

    /**
     * @param  list<string>|null  $refs
     * @return list<string> only references that exist
     */
    public static function evidence(?array $refs): array
    {
        $refs = array_values(array_unique($refs ?? []));
        if ($refs !== [] && T::q('files')->whereIn('public_ref', $refs)->where('class', 'EVIDENCE')->whereIn('status', ['PENDING', 'AVAILABLE'])->count() !== count($refs)) {
            throw DomainError::validation(['evidence' => 'UNKNOWN']);
        }

        return $refs;
    }

    /** @return array{ref: string, status: string, mime: string, name: ?string}|null */
    public static function wire(?int $id): ?array
    {
        $f = $id === null ? null : T::q('files')->where('id', $id)->first();

        return $f === null ? null : ['ref' => $f->public_ref, 'status' => $f->status, 'mime' => $f->mime, 'name' => $f->original_name];
    }

    public function show(string $ref, bool $audit = true): Response
    {
        $f = T::byRef('files', $ref, 'public_ref');
        if ($f->status !== 'AVAILABLE') {
            throw DomainError::because('PROCESSING_IN_PROGRESS', 'the file is being checked');
        }
        if ($audit) {
            Trail::audit('file.viewed', 'files', (int) $f->id, null, ['ref' => $ref, 'class' => $f->class]);
        }

        return self::stream($f);
    }

    public static function stream(object $f): Response
    {
        $inline = str_starts_with($f->mime, 'image/');

        return response(self::disk()->get($f->object_key), 200, ['Content-Type' => $f->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=300',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$f->public_ref.'.'.pathinfo($f->object_key, PATHINFO_EXTENSION).'"']);
    }

    /** Logos are public by nature; everything else never gets such an address. */
    public static function publicUrl(string $ref): string
    {
        return '/brand/'.$ref;
    }

    private function redraw(string $path, string $mime): string
    {
        $size = @getimagesize($path);
        if ($size === false || $size[0] * $size[1] > 40_000_000) {
            throw DomainError::validation(['file' => 'PICTURE']);
        }
        $image = @imagecreatefromstring((string) file_get_contents($path));
        if ($image === false) {
            throw DomainError::validation(['file' => 'PICTURE']);
        }
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $turn = [3 => 180, 6 => -90, 8 => 90][(int) ((@exif_read_data($path) ?: [])['Orientation'] ?? 1)] ?? 0;
            $image = $turn === 0 ? $image : (imagerotate($image, $turn, 0) ?: $image);
        }
        if (max(imagesx($image), imagesy($image)) > 2400) {
            $scale = 2400 / max(imagesx($image), imagesy($image));
            $image = imagescale($image, max(1, (int) (imagesx($image) * $scale)), max(1, (int) (imagesy($image) * $scale))) ?: $image;
        }
        ob_start();
        if ($mime === 'image/jpeg') {
            imagejpeg($image, null, 85);
        } else {
            imagesavealpha($image, true);
            imagepng($image);
        }

        return (string) ob_get_clean();
    }
}
