<?php

namespace AcManager\Support;

use AcManager\Services\S3Content;
use App\Traits\EnvironmentWriterTrait;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

/**
 * The plugin's admin settings: where the AC content bucket is and how players reach the zips.
 * Values are stored in the panel's .env (ACM_S3_*). The secret key never goes back to the browser.
 */
final class CmSettings
{
    use EnvironmentWriterTrait;

    private const ENV = [
        'endpoint' => 'ACM_S3_ENDPOINT',
        'public_url' => 'ACM_S3_PUBLIC_URL',
        'bucket' => 'ACM_S3_BUCKET',
        'region' => 'ACM_S3_REGION',
        'key' => 'ACM_S3_KEY',
        'secret' => 'ACM_S3_SECRET',
        'path_style' => 'ACM_S3_PATH_STYLE',
        'prefix' => 'ACM_S3_PREFIX',
        'packages_prefix' => 'ACM_S3_PACKAGES_PREFIX',
    ];

    public static function form(): array
    {
        return [
            Text::make('Players who are missing a car, skin, track or weather can download it from Content Manager. The plugin reads your Assetto Corsa content from an S3-compatible bucket (AWS S3, MinIO, RustFS, Cloudflare R2, ...), zips what each server uses and links it. Turn it on per server on the "Download links" page.'),
            Section::make('Storage')
                ->columns(2)
                ->schema([
                    TextInput::make('endpoint')->label('Endpoint the panel uses')
                        ->placeholder('http://minio:9000')
                        ->helperText('Leave empty for AWS S3.')
                        ->url()->maxLength(255),
                    TextInput::make('region')->label('Region')->placeholder('us-east-1')->maxLength(40)
                        ->regex('/^[A-Za-z0-9-]*$/'),
                    TextInput::make('bucket')->label('Bucket')->required()->maxLength(63)
                        ->regex('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/'),
                    TextInput::make('prefix')->label('Content folder')
                        ->placeholder('detect automatically')
                        ->helperText('Folder holding cars/, tracks/ and weather/. Empty finds "content/" or the bucket root.')
                        ->maxLength(200)->regex('#^[A-Za-z0-9 _./-]*$#'),
                    TextInput::make('key')->label('Access key')->required()->maxLength(200)
                        ->regex('/^\S+$/'),
                    TextInput::make('secret')->label('Secret key')->password()
                        ->placeholder(fn () => self::cfg('secret') !== '' ? 'saved, leave empty to keep' : '')
                        ->helperText('Use a key that can only read this bucket and write its packages folder.')
                        ->maxLength(200)->regex('/^[^\s"]*$/'),
                    Toggle::make('path_style')->label('Path-style URLs')
                        ->helperText('On for MinIO, RustFS and most self-hosted storage.'),
                ]),
            Section::make('Downloads for players')
                ->columns(2)
                ->schema([
                    TextInput::make('public_url')->label('Public storage URL')
                        ->placeholder('https://s3.example.com/my-bucket')
                        ->helperText('Web address of the bucket itself; players download zips from here. Leave empty to send downloads through the panel instead.')
                        ->url()->maxLength(255),
                    TextInput::make('packages_prefix')->label('Packages folder')
                        ->placeholder('cm-packages/')
                        ->helperText('Where the zips are stored in the bucket.')
                        ->maxLength(100)->regex('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*/?$#'),
                    Toggle::make('public_packages')->label('Make the packages folder publicly downloadable')
                        ->helperText('Adds a bucket policy that lets anyone download files in the packages folder only (no listing). Your other files stay private.')
                        ->columnSpanFull(),
                ]),
        ];
    }

    public static function data(): array
    {
        $data = [];
        foreach (array_keys(self::ENV) as $field) {
            $data[$field] = $field === 'secret' ? '' : self::cfg($field);
        }
        $data['path_style'] = (bool) config('assetto-corsa-manager.s3.path_style', true);
        $data['packages_prefix'] = $data['packages_prefix'] ?: 'cm-packages/';
        $data['region'] = $data['region'] ?: 'us-east-1';
        try {
            $s3 = S3Content::fromConfig();
            $data['public_packages'] = $s3->configured() && $s3->packagesArePublic();
        } catch (\Throwable) {
            $data['public_packages'] = false;
        }

        return $data;
    }

    public static function save(array $data): void
    {
        $values = [];
        foreach (self::ENV as $field => $env) {
            $value = $data[$field] ?? '';
            if ($field === 'secret' && trim((string) $value) === '') {
                continue;   // keep the saved secret
            }
            $value = $field === 'path_style' ? ($value ? 'true' : 'false') : trim((string) $value);
            if (preg_match('/[\r\n]/', $value)) {
                continue;
            }
            $values[$env] = $value;
        }
        (new self)->writeToEnvironment($values);

        // Use the new values in this request too.
        $cfg = (array) config('assetto-corsa-manager.s3', []);
        foreach (self::ENV as $field => $env) {
            if (array_key_exists($env, $values)) {
                $cfg[$field] = $field === 'path_style' ? $values[$env] === 'true' : $values[$env];
            }
        }
        config(['assetto-corsa-manager.s3' => $cfg]);

        try {
            $s3 = new S3Content($cfg);
            $prefix = $s3->prefix();
            $s3->checkWrite();
            $s3->setPackagesPublic((bool) ($data['public_packages'] ?? false));
            Notification::make()->title('Storage connected')
                ->body('Content found in "' . ($prefix === '' ? '/' : $prefix) . '". Turn on links per server on its "Download links" page.')
                ->success()->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Saved, but the storage check failed')
                ->body(mb_substr($e->getMessage(), 0, 400))
                ->danger()->persistent()->send();
        }
    }

    private static function cfg(string $field): string
    {
        return (string) config('assetto-corsa-manager.s3.' . $field, '');
    }
}
