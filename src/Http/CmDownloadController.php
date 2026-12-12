<?php

namespace AcManager\Http;

use AcManager\Services\CmLinks;
use AcManager\Services\S3Content;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Public download of a built Content Manager zip through the panel, for setups whose storage is not
 * reachable from the internet. Only zips listed in the server's last scan can be fetched, and only with
 * the server's secret token. Supports Range requests so CM can resume.
 */
class CmDownloadController extends Controller
{
    public function __invoke(Request $request, string $uuid, string $token, string $path)
    {
        $links = CmLinks::for($uuid);
        $expected = is_file($links->dir() . '/token') ? $links->token() : '';
        abort_unless($expected !== '' && hash_equals($expected, $token) && $links->isEnabled(), 404);

        $s3 = S3Content::fromConfig();
        abort_unless($s3->configured(), 404);
        $key = $s3->packagesPrefix() . $path;
        abort_unless(S3Content::safeRelative($path) && in_array($key, (array) ($links->state()['served'] ?? []), true), 404);

        try {
            $head = $s3->client()->headObject(['Bucket' => $s3->bucket(), 'Key' => $key]);
        } catch (\Throwable) {
            abort(404);
        }
        $size = (int) $head['ContentLength'];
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

        $args = ['Bucket' => $s3->bucket(), 'Key' => $key, '@http' => ['stream' => true]];
        if ($status === 206) {
            $args['Range'] = 'bytes=' . $start . '-' . $end;
        }
        $headers = [
            'Content-Type' => match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                '7z' => 'application/x-7z-compressed',
                'rar' => 'application/vnd.rar',
                default => 'application/zip',
            },
            'Content-Length' => (string) ($end - $start + 1),
            'Content-Disposition' => 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($path)) . '"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
        }
        if ($request->isMethod('HEAD')) {
            return response('', $status, $headers);
        }

        return response()->stream(function () use ($s3, $args) {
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
}
