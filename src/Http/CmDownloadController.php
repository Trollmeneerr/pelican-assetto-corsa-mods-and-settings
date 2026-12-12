<?php

namespace AcManager\Http;

use AcManager\Services\CmLinks;
use AcManager\Services\S3Content;
use AcManager\Support\ZipStream;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;

/**
 * Public Content Manager downloads through the panel.
 *
 * A car, skin, track or weather is sent as a zip that is put together while it downloads, straight from the
 * loose files in the bucket (nothing is built or stored). An archive that already sits in the bucket next to
 * the folder (cars/<id>.zip) is passed on as it is, with resume support.
 *
 * Only items listed in the server's last scan can be fetched, and only with the server's secret token.
 */
class CmDownloadController extends Controller
{
    /** /ac-content/{uuid}/{token}/{kind}/{file} with kind cars, tracks or weather */
    public function item(Request $request, string $uuid, string $token, string $kind, string $file)
    {
        [$id, $ext] = self::splitName($file);

        return $this->send($request, $uuid, $token, $kind, $id, null, $ext);
    }

    /** /ac-content/{uuid}/{token}/skins/{car}/{file} */
    public function skin(Request $request, string $uuid, string $token, string $car, string $file)
    {
        [$skin, $ext] = self::splitName($file);

        return $this->send($request, $uuid, $token, 'cars', $car, $skin, $ext);
    }

    private function send(Request $request, string $uuid, string $token, string $kind, string $id, ?string $skin, string $ext)
    {
        $links = CmLinks::for(strtolower($uuid));
        $expected = $links->savedToken();
        abort_unless($expected !== '' && hash_equals($expected, $token) && $links->isEnabled(), 404);

        $s3 = S3Content::fromConfig();
        abort_unless($s3->configured() && in_array($kind, S3Content::KINDS, true) && S3Content::validId($id) && ($skin === null || S3Content::validId($skin)), 404);

        $served = (array) ($links->state()['served'] ?? []);
        if (! in_array(CmLinks::servedKey($kind, $id, $skin), $served, true)) {
            // Links written by the old version ended in "-<fingerprint>"; keep them working until the server restarts.
            $legacyId = $skin === null ? (string) preg_replace('/-[0-9a-f]{12}$/', '', $id) : $id;
            $legacySkin = $skin === null ? null : (string) preg_replace('/-[0-9a-f]{12}$/', '', $skin);
            abort_unless(($legacyId !== $id || $legacySkin !== $skin) && in_array(CmLinks::servedKey($kind, $legacyId, $legacySkin), $served, true), 404);
            [$id, $skin] = [$legacyId, $legacySkin];
        }

        // CM often asks HEAD then GET: list the item once for both.
        $item = Cache::remember('acm:cm-item:' . sha1($s3->bucket() . "\0" . $s3->prefix() . "\0" . $kind . "\0" . $id), 60, fn () => $s3->item($kind, $id, false));
        $files = $skin === null ? $item['files'] : CmLinks::skinFiles($item['files'], $skin);

        if ($files === [] && $skin === null && $item['archive'] !== null) {
            return $this->passThrough($request, $s3, $item['archive'], $id);
        }
        abort_if($files === [] || $ext !== 'zip', 404);

        $base = $skin === null ? 'content/' . $kind . '/' . $id . '/' : 'content/cars/' . $id . '/skins/' . $skin . '/';
        $zip = new ZipStream(array_map(fn ($f) => ['name' => $base . $f['rel'], 'size' => $f['size'], 'source' => $f['key']], $files));
        $headers = [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $zip->length(),
            'Content-Disposition' => 'attachment; filename="' . self::asciiName(($skin ?? $id) . '.zip') . '"',
            'Accept-Ranges' => 'none',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',
        ];
        if ($request->isMethod('HEAD')) {
            return response('', 200, $headers);
        }

        return response()->stream(function () use ($zip, $s3) {
            set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            try {
                $zip->stream(
                    fn (string $key) => $s3->client()->getObject(['Bucket' => $s3->bucket(), 'Key' => $key, '@http' => ['stream' => true]])['Body'],
                    function (string $bytes) {
                        echo $bytes;
                        flush();

                        return ! connection_aborted();
                    },
                );
            } catch (\Throwable $e) {
                report($e);   // headers are already sent: the client sees a short download and can retry
            }
        }, 200, $headers);
    }

    /** Sends an archive object from the bucket as it is. Supports Range requests so CM can resume. */
    private function passThrough(Request $request, S3Content $s3, array $archive, string $id)
    {
        $size = (int) $archive['size'];
        $ext = strtolower(pathinfo($archive['key'], PATHINFO_EXTENSION));
        $start = 0;
        $end = $size - 1;
        $status = 200;
        if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) $request->header('Range', ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {
                $start = max(0, $size - (int) $m[2]);
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $end : min($end, (int) $m[2]);
            }
            if ($start > $end || $start >= $size) {
                return response('', 416, ['Content-Range' => 'bytes */' . $size]);
            }
            $status = 206;
        }

        $args = ['Bucket' => $s3->bucket(), 'Key' => $archive['key'], '@http' => ['stream' => true]];
        if ($status === 206) {
            $args['Range'] = 'bytes=' . $start . '-' . $end;
        }
        $headers = [
            'Content-Type' => match ($ext) {
                '7z' => 'application/x-7z-compressed',
                'rar' => 'application/vnd.rar',
                default => 'application/zip',
            },
            'Content-Length' => (string) ($end - $start + 1),
            'Content-Disposition' => 'attachment; filename="' . self::asciiName($id . '.' . $ext) . '"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
        }
        if ($request->isMethod('HEAD')) {
            return response('', $status, $headers);
        }

        return response()->stream(function () use ($s3, $args) {
            set_time_limit(0);
            $body = $s3->client()->getObject($args)['Body'];
            while (! $body->eof()) {
                echo $body->read(1024 * 1024);
                flush();
                if (connection_aborted()) {
                    break;
                }
            }
        }, $status, $headers);
    }

    /** "my car.zip" => ["my car", "zip"] */
    private static function splitName(string $file): array
    {
        $dot = strrpos($file, '.');
        abort_if($dot === false || $dot === 0, 404);

        return [substr($file, 0, $dot), strtolower(substr($file, $dot + 1))];
    }

    private static function asciiName(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?? 'download.zip';
    }
}
