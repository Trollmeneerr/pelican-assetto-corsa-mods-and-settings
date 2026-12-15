<?php

namespace AcManager\Support;

use AcManager\Services\S3Content;
use App\Traits\EnvironmentWriterTrait;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;

/**
 * The plugin's admin settings: where the AC content bucket is.
 *
 * The admin enters the endpoint, the bucket and a key; region, URL style and the content folder are detected
 * on save. Values are stored in the panel's .env (ACM_S3_*). The secret never goes back to the browser.
 */
final class CmSettings
{
    use EnvironmentWriterTrait;

    private const ENV = [
        'endpoint' => 'ACM_S3_ENDPOINT',
        'lan_endpoint' => 'ACM_S3_LAN_ENDPOINT',
        'use_lan' => 'ACM_S3_USE_LAN',
        'lan_panel_url' => 'ACM_LAN_PANEL_URL',
        'bucket' => 'ACM_S3_BUCKET',
        'key' => 'ACM_S3_KEY',
        'secret' => 'ACM_S3_SECRET',
        'region' => 'ACM_S3_REGION',
        'path_style' => 'ACM_S3_PATH_STYLE',
        'prefix' => 'ACM_S3_PREFIX',
    ];

    private const BOOLEANS = ['path_style', 'use_lan'];

    /** Only for tests: replaces the .env writer and the network. */
    public static ?\Closure $envWriter = null;

    public static ?\Closure $httpHandler = null;

    public static function form(): array
    {
        return [
            Text::make('Players who are missing a car, skin, track or weather can download it from Content Manager, straight from your bucket. Enter where your Assetto Corsa content is; the plugin finds the rest. Then turn links on per server on its "Download links" page.'),
            Text::make(fn () => self::status()),
            TextInput::make('endpoint')->label('Endpoint')
                ->placeholder('https://s3.example.com')
                ->helperText('Address of your S3 storage (RustFS, MinIO, R2, ...). Leave empty for AWS S3.')
                ->maxLength(255)
                ->regex('#^(https?://)?[A-Za-z0-9.\-\[\]:]+(:\d+)?(/[A-Za-z0-9._-]*)*/?$#'),
            TextInput::make('lan_endpoint')->label('Endpoint on your local network (optional)')
                ->placeholder('http://192.168.1.10:9000')
                ->helperText('The same storage, reached directly over your own network.')
                ->maxLength(255)
                ->regex('#^(https?://)?[A-Za-z0-9.\-\[\]:]+(:\d+)?/?$#'),
            Toggle::make('use_lan')->label('Connect to the storage over the local network')
                ->helperText('On: the panel uses the local address. Off: it uses the endpoint above. Both stay saved, so you can switch at any time.'),
            TextInput::make('lan_panel_url')->label('Panel address on your local network (optional)')
                ->placeholder('http://192.168.1.10:8080')
                ->helperText('Lets you switch single cars, tracks and weather to a local download link on the "AC Content" page. Only players on your network can use those links.')
                ->maxLength(255)
                ->regex('#^(https?://)?[A-Za-z0-9.\-\[\]:]+(:\d+)?/?$#'),
            TextInput::make('bucket')->label('Bucket')
                ->placeholder('assetto-corsa')
                ->helperText('The bucket with your content folder (cars/, tracks/, weather/, directly or inside content/).')
                ->required()
                ->maxLength(63)->regex('/^[A-Za-z0-9][A-Za-z0-9._-]{1,62}$/'),
            TextInput::make('key')->label('Access key')
                ->autocomplete('off')->maxLength(200)->regex('/^\S*$/')
                ->helperText('A key that can read the bucket (and write it, so new mods are added to it). A storage username works too.')
                ->required(),
            TextInput::make('secret')->label('Secret key')
                ->password()->revealable()->autocomplete('new-password')
                ->placeholder(fn () => self::cfg('secret') !== '' ? 'saved, leave empty to keep' : '')
                ->maxLength(200)->regex('/^[^\s"]*$/')->notRegex('/\$\{/'),
        ];
    }

    public static function data(): array
    {
        return [
            'endpoint' => self::cfg('endpoint'),
            'lan_endpoint' => self::cfg('lan_endpoint'),
            'use_lan' => (bool) config('assetto-corsa-manager.s3.use_lan', false),
            'lan_panel_url' => self::cfg('lan_panel_url'),
            'bucket' => self::cfg('bucket'),
            'key' => self::cfg('key'),
            'secret' => '',
        ];
    }

    public static function save(array $data): void
    {
        $secret = trim((string) ($data['secret'] ?? ''));
        $useLan = (bool) ($data['use_lan'] ?? false);
        try {
            [$public] = S3Content::normalizeEndpoint((string) ($data['endpoint'] ?? ''));
            $lan = self::lanAddress((string) ($data['lan_endpoint'] ?? ''));
            $lanPanel = self::lanAddress((string) ($data['lan_panel_url'] ?? ''));
            if ($useLan && $lan === '') {
                throw new \InvalidArgumentException('Fill in the endpoint on your local network, or switch it off.');
            }
            // Only the address in use is checked, so a storage that is down on the other one does not block saving.
            $found = S3Content::detect(
                $useLan ? $lan : (string) ($data['endpoint'] ?? ''),
                (string) ($data['bucket'] ?? ''),
                (string) ($data['key'] ?? ''),
                $secret !== '' ? $secret : self::cfg('secret'),
                self::$httpHandler,
            );
        } catch (\Throwable $e) {
            // Nothing is saved, so a typo never breaks a working setup.
            Notification::make()->title('Not saved: could not read the bucket')
                ->body(mb_substr($e->getMessage(), 0, 500))
                ->danger()->persistent()->send();

            return;
        }

        self::write(['endpoint' => $public, 'lan_endpoint' => $lan, 'use_lan' => $useLan, 'lan_panel_url' => $lanPanel] + $found);
        $count = 0;
        try {
            $count = count((new S3Content($found + (self::$httpHandler ? ['http_handler' => self::$httpHandler] : [])))->folders($found['prefix'] . 'cars/'));
        } catch (\Throwable) {
            // only for the message
        }
        $writable = (new S3Content($found + (self::$httpHandler ? ['http_handler' => self::$httpHandler] : [])))->canWrite();
        Notification::make()->title('Storage connected')
            ->body('Found your content in "' . $found['bucket'] . '/' . $found['prefix'] . '"' . ($count ? ' (' . $count . ' cars)' : '') . '. Now turn on links on a server\'s "Download links" page.'
                . ($writable
                    ? ' New mods uploaded on the Mods page go to this bucket in full, and the server only gets what it needs.'
                    : ' This key can only read: new mods uploaded on the Mods page are installed in full on the server and not added to the bucket.'))
            ->success()->persistent()->send();
    }

    /** A local address as typed, e.g. "192.168.1.10:9000", to a URL. Local services rarely have https, so http is assumed. */
    private static function lanAddress(string $address): string
    {
        $address = trim($address);
        if ($address === '') {
            return '';
        }

        return S3Content::normalizeEndpoint(preg_match('#^https?://#i', $address) ? $address : 'http://' . $address)[0];
    }

    /** Writes the given fields to .env and applies them to this request. */
    private static function write(array $fields): void
    {
        $values = [];
        foreach (self::ENV as $field => $env) {
            if (! array_key_exists($field, $fields)) {
                continue;
            }
            $value = in_array($field, self::BOOLEANS, true) ? ($fields[$field] ? 'true' : 'false') : trim((string) $fields[$field]);
            // .env values are written in double quotes: no line breaks, no quotes, no ${...} interpolation
            if (preg_match('/[\r\n"]/', $value) || str_contains($value, '${')) {
                throw new \InvalidArgumentException('Invalid characters in ' . $field . '.');
            }
            $values[$env] = $value;
        }
        self::$envWriter ? (self::$envWriter)($values) : (new self)->writeToEnvironment($values);

        $cfg = (array) config('assetto-corsa-manager.s3', []);
        foreach (self::ENV as $field => $env) {
            if (array_key_exists($env, $values)) {
                $cfg[$field] = in_array($field, self::BOOLEANS, true) ? $values[$env] === 'true' : $values[$env];
            }
        }
        config(['assetto-corsa-manager.s3' => $cfg]);
    }

    private static function status(): string
    {
        $s3 = S3Content::fromConfig();
        if (! $s3->configured()) {
            return 'Status: not connected yet.';
        }

        $endpoint = S3Content::activeEndpoint((array) config('assetto-corsa-manager.s3', []));

        return 'Status: reading bucket "' . $s3->bucket() . '" at ' . ($endpoint !== '' ? $endpoint : 'AWS S3')
            . (self::cfg('prefix') !== '' ? ', content in "' . self::cfg('prefix') . '"' : '') . '.';
    }

    private static function cfg(string $field): string
    {
        return (string) config('assetto-corsa-manager.s3.' . $field, '');
    }
}
