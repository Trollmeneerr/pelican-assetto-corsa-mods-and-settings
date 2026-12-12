<?php

namespace AcManager\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\Cache;
use GuzzleHttp\Promise\Utils as Promises;

/** Thin client for the Wings file API of one server. Paths are relative to the server root. */
class WingsClient
{
    private Client $http;

    /** After a network failure the node is treated as down for this long, so pages fail fast instead of waiting on every request. */
    private const DOWN_SECONDS = 60;

    public function __construct(string $baseUri, string $token, private string $uuid, bool $verify = true)
    {
        $downKey = 'acm:node-down:' . md5($baseUri);
        $stack = HandlerStack::create();
        $stack->push(function (callable $handler) use ($downKey) {
            return function ($request, array $options) use ($handler, $downKey) {
                if (Cache::get($downKey)) {
                    return Create::rejectionFor(new ConnectException('The game server node is not responding. Try again in a minute.', $request));
                }

                return $handler($request, $options)->then(null, function ($reason) use ($downKey) {
                    if ($reason instanceof NetworkException) {
                        Cache::put($downKey, true, self::DOWN_SECONDS);
                    }

                    return Create::rejectionFor($reason);
                });
            };
        }, 'acm-node-breaker');

        $this->http = new Client([
            'handler' => $stack,
            'base_uri' => rtrim($baseUri, '/') . '/',
            'verify' => $verify,
            'connect_timeout' => 10,
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
                'User-Agent' => 'AssettoCorsaManager/1.0',
            ],
        ]);
    }

    public static function forServer(\App\Models\Server $server): self
    {
        $node = $server->node;

        return new self($node->getConnectionAddress(), (string) $node->daemon_token, $server->uuid, app()->environment('production'));
    }

    private function url(string $suffix): string
    {
        return "api/servers/{$this->uuid}/$suffix";
    }

    private static function abs(string $path): string
    {
        return '/' . ltrim($path, '/');
    }

    /** @return list<array<string,mixed>> */
    public function list(string $dir): array
    {
        try {
            $r = $this->http->get($this->url('files/list-directory'), ['query' => ['directory' => self::abs($dir)]]);
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return [];
            }
            throw $e;
        }
        $data = json_decode((string) $r->getBody(), true);

        return is_array($data) ? $data : [];
    }

    /** @return list<string> names of sub-directories */
    public function dirs(string $dir): array
    {
        $out = [];
        foreach ($this->list($dir) as $item) {
            if (! self::isFile($item)) {
                $out[] = (string) $item['name'];
            }
        }
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    public static function isFile(array $item): bool
    {
        return (bool) ($item['is_file'] ?? ! ($item['directory'] ?? false));
    }

    public function read(string $file, int $max = 4_000_000): ?string
    {
        try {
            $r = $this->http->get($this->url('files/contents'), [
                'query' => ['file' => self::abs($file)],
                'headers' => ['Accept' => 'text/plain'],
            ]);
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }
            throw $e;
        }
        $body = (string) $r->getBody();

        return strlen($body) > $max ? null : $body;
    }

    public function write(string $file, $body): void
    {
        $this->http->post($this->url('files/write'), [
            'query' => ['file' => self::abs($file)],
            'body' => $body,
            'timeout' => 0,
            'headers' => ['Content-Type' => 'text/plain'],
        ]);
    }

    public function createDirectory(string $root, string $name): void
    {
        try {
            $this->http->post($this->url('files/create-directory'), [
                'json' => ['root' => self::abs($root), 'name' => $name],
            ]);
        } catch (\Throwable) {
            // Directory might already exist
        }
    }

    public function delete(string $root, array $files): void
    {
        $this->http->post($this->url('files/delete'), ['json' => ['root' => self::abs($root), 'files' => array_values($files)]]);
    }

    public function decompress(string $root, string $file): void
    {
        $this->http->post($this->url('files/decompress'), ['json' => ['root' => self::abs($root), 'file' => $file], 'timeout' => 1800]);
    }

    public function power(string $action): void
    {
        $this->http->post($this->url('power'), ['json' => ['action' => $action]]);
    }

    /**
     * @param array<string,string> $files key => path
     * @return array<string,?string> key => contents (null when missing or too large)
     */
    public function readMany(array $files, int $max = 1_000_000): array
    {
        return $this->many($files, function ($path) {
            return $this->http->getAsync($this->url('files/contents'), [
                'query' => ['file' => self::abs($path)],
                'headers' => ['Accept' => 'text/plain'],
            ]);
        }, function ($response) use ($max) {
            $body = (string) $response->getBody();

            return strlen($body) > $max ? null : $body;
        }, null);
    }

    /**
     * @param array<string,string> $dirs key => directory
     * @return array<string,list<array<string,mixed>>>
     */
    public function listMany(array $dirs): array
    {
        return $this->many($dirs, function ($path) {
            return $this->http->getAsync($this->url('files/list-directory'), ['query' => ['directory' => self::abs($path)]]);
        }, function ($response) {
            $data = json_decode((string) $response->getBody(), true);

            return is_array($data) ? $data : [];
        }, []);
    }

    private function many(array $inputs, callable $make, callable $parse, mixed $fallback): array
    {
        $out = [];
        foreach (array_chunk($inputs, 12, true) as $chunk) {
            $promises = [];
            foreach ($chunk as $key => $value) {
                $promises[$key] = $make($value);
            }
            foreach (Promises::settle($promises)->wait() as $key => $result) {
                $out[$key] = ($result['state'] ?? '') === 'fulfilled' ? $parse($result['value']) : $fallback;
            }
        }

        return $out;
    }
}
